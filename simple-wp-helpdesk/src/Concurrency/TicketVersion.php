<?php
declare(strict_types=1);

namespace SWH\Concurrency;

use function add_post_meta;
use function get_post_meta;
use function wp_cache_delete;

/**
 * Optimistic-concurrency version counter for helpdesk tickets.
 *
 * Wraps _swh_version post meta. Every change is ONE UPDATE (after one plain read of the row; a claim reads
 * once more afterwards to confirm it landed on the lowest row), so two
 * requests cannot both pass a check and then both write (#590):
 *
 * - claim() is the compare-and-set: the version moves from the one the caller
 *   saw to the next, or nothing changes.
 * - bump() adds one unconditionally, for mutations that need no check.
 *
 * A request that won a claim has already raised the version, so the helpers
 * that bump after a write (status change, reply, field snapshot) skip their own
 * bump when claimed() is true: one request raises the version once. A request
 * with no claim counts its own bumps (bumps_so_far()), so it skips a bump only
 * when it already made one itself, never because another process raised the version.
 *
 * Every user-visible ticket mutation MUST bump or claim (invariant #18).
 *
 * @package Simple_WP_Helpdesk
 * @since   4.0.0
 */
final class TicketVersion {

	public const META_KEY = '_swh_version';

	/**
	 * Tickets whose version this request has claimed (the claim already raised it).
	 *
	 * @var array<int,true>
	 */
	private static array $claimed = array();

	/**
	 * How many times this request has raised each ticket's version with bump(), by ticket ID.
	 *
	 * Only a bump whose UPDATE changed a row counts. An unversioned writer compares this count
	 * before and after its own writes: it never reads the version for that, because another
	 * process may raise the version at any moment.
	 *
	 * @var array<int,int>
	 */
	private static array $bumps = array();

	/** True when this request won a claim on the ticket, so it has already raised the version once. */
	public static function claimed( int $ticket_id ): bool {
		return isset( self::$claimed[ $ticket_id ] );
	}

	/** Ends this operation's claim on one ticket, so a later unrelated write to it bumps again. */
	public static function release( int $ticket_id ): void {
		unset( self::$claimed[ $ticket_id ] );
	}

	/** How many bumps this request has made on the ticket (not other processes' bumps, not claims). */
	public static function bumps_so_far( int $ticket_id ): int {
		return self::$bumps[ $ticket_id ] ?? 0;
	}

	/** Forgets this request's claims and bump counts. A real request ends instead; tests and long-running workers call it. */
	public static function forget_claims(): void {
		self::$claimed = array();
		self::$bumps   = array();
	}

	public static function current( int $ticket_id ): int {
		$raw = get_post_meta( $ticket_id, self::META_KEY, true );
		if ( ! is_numeric( $raw ) ) {
			// A ticket from before 4.0, or one created without a row: seed 1.
			try {
				self::seed( $ticket_id );
			} catch ( \RuntimeException $e ) {
				// A read never fails on a seeding error; the next claim or bump reports it.
				return 1;
			}
			$raw = get_post_meta( $ticket_id, self::META_KEY, true );
			if ( ! is_numeric( $raw ) ) {
				return 1;
			}
		}
		// PHPStan: is_numeric() narrows $raw to int|float|string — all safe to cast.
		return max( 1, (int) $raw );
	}

	/**
	 * The stored version, read fresh from the database (never from the post meta cache).
	 *
	 * Seeds a missing row with 1 and repairs a corrupt value, like a claim does. Unlike
	 * current() it throws, so a caller that compares the result cannot mistake a database
	 * error for a stale version.
	 *
	 * @throws \RuntimeException On a database error (already logged by ticket ID).
	 */
	public static function read( int $ticket_id ): int {
		$row = self::ready_row( $ticket_id );
		return null === $row ? 1 : (int) $row['value'];
	}

	/**
	 * Moves the version from $expected to $expected + 1 in one UPDATE (after one plain read of the row, and
	 * followed by one read that confirms the UPDATE landed on the lowest row).
	 *
	 * The WHERE clause holds the expected value, so the decision is the
	 * database's, never a cached read. True when at least one row changed.
	 * Only the canonical (lowest meta_id) row is updated, so at most one does;
	 * the >= 1 test is kept so a ticket can never become unclaimable.
	 * A caller that loses (false) answers 409 and writes nothing.
	 *
	 * @param int      $ticket_id Ticket post ID.
	 * @param int      $expected  The version the caller read.
	 * @param int|null $meta_id The canonical row from prepare_row(), or null to prepare it here.
	 * @param bool     $confirm  False skips the read after the UPDATE: a caller that reads the row itself after its own writes
	 *                           ({@see TicketTransaction::run()}) confirms the claim there, and a loser's de-duplication
	 *                           then runs after its ROLLBACK, never inside the transaction it would be rolled back with.
	 * @return bool True when this call took the version.
	 * @throws \RuntimeException When the database fails: that is not a conflict, so it is never false.
	 */
	public static function claim( int $ticket_id, int $expected, ?int $meta_id = null, bool $confirm = true ): bool {
		if ( null === $meta_id ) {
			$meta_id = self::prepare_row( $ticket_id );
		}
		if ( $meta_id < 1 ) {
			return false; // The row vanished after it was seeded: nothing to take.
		}
		$changed = self::update( $ticket_id, $meta_id, true, $expected );
		if ( false === $changed ) {
			self::log( 'claim', $ticket_id );
			throw new \RuntimeException( 'Ticket version claim failed.' );
		}
		if ( $changed < 1 ) {
			return false;
		}
		if ( ! $confirm ) {
			self::$claimed[ $ticket_id ] = true;
			return true;
		}
		// Two first seedings can leave two rows, and a lower id can commit after a higher one.
		// If the row this claim raised is no longer the lowest, the claim landed on a duplicate: it loses.
		$now = self::locate( $ticket_id );
		if ( null !== $now && $now['id'] !== $meta_id ) {
			// Never delete this row blindly: it may hold a higher version than the lower row that just appeared.
			self::reduce_duplicates( $ticket_id );
			return false;
		}
		// The claim itself raised the version: code that bumps after a write skips it (claimed()).
		self::$claimed[ $ticket_id ] = true;
		return true;
	}

	/**
	 * Makes sure the ticket has exactly one canonical version row and returns its meta_id.
	 *
	 * Seeds a missing row, deletes duplicates (every row above the lowest meta_id) and repairs a
	 * corrupt value. A claim that is given this id skips all of that.
	 *
	 * @return int The canonical meta_id, or 0 when the row vanished right after it was seeded.
	 * @throws \RuntimeException On a database error.
	 */
	public static function prepare_row( int $ticket_id ): int {
		$row = self::ready_row( $ticket_id );
		return null === $row ? 0 : $row['id'];
	}

	/**
	 * Reduces the ticket's duplicate version rows to the lowest, never lowering the version (autocommit; call it outside a transaction).
	 *
	 * For a caller whose claim lost on a duplicate row after it had written: the rows are reconciled once its
	 * transaction is rolled back, so the reduction is not rolled back with it.
	 *
	 * @throws \RuntimeException On a database error, or when the rows keep changing.
	 */
	public static function reconcile( int $ticket_id ): void {
		self::reduce_duplicates( $ticket_id );
	}

	/**
	 * Seeds version 1 for a new helpdesk ticket, whatever created it (hooked to wp_insert_post).
	 *
	 * A row that already exists (a creator that passed meta_input) is kept: the add is unique.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    The post.
	 * @param bool     $update  True when the post already existed.
	 */
	public static function seed_new_ticket( int $post_id, \WP_Post $post, bool $update ): void {
		if ( $update || 'helpdesk_ticket' !== $post->post_type ) {
			return;
		}
		try {
			self::seed( $post_id );
		} catch ( \RuntimeException $e ) {
			// Already logged; the first claim or bump seeds the row again.
			return;
		}
	}

	/**
	 * Adds one to the version, whatever it is, and returns the stored value.
	 * On a database error it logs the ticket ID and returns the unchanged version.
	 */
	public static function bump( int $ticket_id ): int {
		try {
			$row = self::ready_row( $ticket_id );
			if ( null !== $row ) {
				$changed = self::update( $ticket_id, $row['id'], false, 0 );
				if ( false === $changed ) {
					self::log( 'bump', $ticket_id );
				} elseif ( $changed >= 1 ) {
					self::$bumps[ $ticket_id ] = self::bumps_so_far( $ticket_id ) + 1;
				}
			}
		} catch ( \RuntimeException $e ) {
			// Already logged where it was thrown; a bump never throws.
			return self::current( $ticket_id );
		}
		return self::current( $ticket_id );
	}

	/**
	 * Whether the stored version is the one the caller read.
	 *
	 * @throws \RuntimeException On a database error: that is not a mismatch.
	 */
	public static function check( int $ticket_id, int $expected ): bool {
		return self::read( $ticket_id ) === $expected;
	}

	private static function clear_db_error(): void {
		global $wpdb;
		if ( isset( $wpdb ) ) {
			$wpdb->last_error = '';
		}
	}

	/** True when the last database statement left an error. */
	private static function db_failed(): bool {
		global $wpdb;
		return isset( $wpdb ) && '' !== (string) $wpdb->last_error;
	}

	private static function log( string $operation, int $ticket_id ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the only trace of a failed version change. ID only.
		error_log( 'Simple WP Helpdesk: ticket version ' . $operation . ' failed with a database error (ticket ' . $ticket_id . ').' );
	}

	/**
	 * Reads the canonical version row with one plain SELECT, which takes no locks.
	 *
	 * @return array{id:int, value:?string, more:bool}|null The lowest meta_id and its raw value (null for a NULL column); `more` is true when a second row exists (the duplicate-row signal prepare_row() acts on). Null when the ticket has no row.
	 * @throws \RuntimeException On a database error.
	 */
	private static function locate( int $ticket_id ): ?array {
		global $wpdb;
		self::clear_db_error();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 2", $ticket_id, self::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		if ( self::db_failed() || ! is_array( $rows ) ) {
			self::log( 'read', $ticket_id );
			throw new \RuntimeException( 'Ticket version read failed.' );
		}
		if ( array() === $rows ) {
			return null;
		}
		$first = $rows[0];
		if ( ! is_object( $first ) ) {
			self::log( 'read', $ticket_id );
			throw new \RuntimeException( 'Ticket version read failed.' );
		}
		return array(
			'id'    => (int) ( $first->meta_id ?? 0 ),
			'value' => isset( $first->meta_value ) ? (string) $first->meta_value : null,
			'more'  => isset( $rows[1] ),
		);
	}

	/**
	 * The canonical row, seeded when missing and repaired when corrupt: one SELECT on the usual path.
	 *
	 * @return array{id:int, value:?string, more:bool}|null Null only when the row vanished right after it was seeded.
	 * @throws \RuntimeException On a database error.
	 */
	private static function ready_row( int $ticket_id ): ?array {
		$row = self::locate( $ticket_id );
		if ( null === $row ) {
			self::seed( $ticket_id );
			$row = self::locate( $ticket_id );
			if ( null === $row ) {
				return null;
			}
		}
		if ( $row['more'] ) {
			// A seed race left duplicates: keep the lowest meta_id (carrying the highest version), so every process follows one counter.
			self::reduce_duplicates( $ticket_id );
			$row = self::locate( $ticket_id );
			if ( null === $row ) {
				return null;
			}
		}
		if ( ! self::is_canonical( $row['value'] ) ) {
			// '0', '', NULL or text can never equal an expected version of at least 1 and breaks `+ 1`: rewrite it, keeping the number current() shows.
			if ( self::repair( $ticket_id, $row ) >= 1 ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; a corrupt version is worth a trace. ID only, never the value.
				error_log( 'Simple WP Helpdesk: ticket version repair reset a corrupt value (ticket ' . $ticket_id . ').' );
			}
			$row = self::locate( $ticket_id );
			if ( null === $row || ! self::is_canonical( $row['value'] ) ) {
				self::log( 'repair', $ticket_id );
				throw new \RuntimeException( 'Ticket version repair failed.' );
			}
		}
		return $row;
	}

	/**
	 * Reduces the ticket's version rows to the lowest meta_id without ever lowering the version.
	 *
	 * A higher row can already hold a won claim (its seeder committed first, a lower id committed
	 * late), so deleting it blindly would throw that version away. Each try reads every row, first
	 * raises the canonical row to the highest canonical value with a compare-and-set, then deletes
	 * each duplicate only while it still holds the value read (autocommit, no transaction). A guarded
	 * statement that changes nothing means another process wrote meanwhile: read again. After 3
	 * tries it throws, so a caller never uses a ticket whose rows it could not reconcile.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @throws \RuntimeException On a database error, or when the rows keep changing.
	 */
	private static function reduce_duplicates( int $ticket_id ): void {
		global $wpdb;
		for ( $try = 0; $try < 3; $try++ ) {
			self::clear_db_error();
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", $ticket_id, self::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
			if ( self::db_failed() || ! is_array( $rows ) ) {
				self::dedupe_failed( $ticket_id );
			}
			if ( count( $rows ) < 2 ) {
				return;
			}
			$list = array();
			foreach ( $rows as $row ) {
				if ( is_object( $row ) ) {
					$list[] = array(
						'id'    => (int) ( $row->meta_id ?? 0 ),
						'value' => isset( $row->meta_value ) ? (string) $row->meta_value : null,
					);
				}
			}
			$keep  = array_shift( $list );
			$best  = null !== $keep ? self::number_of( $keep['value'] ) : 0;
			$raise = null;
			foreach ( $list as $other ) {
				$number = self::number_of( $other['value'] );
				if ( $number > $best ) {
					$best  = $number;
					$raise = (string) $best;
				}
			}
			$settled = null !== $keep;
			if ( $settled && null !== $raise && 1 > self::guarded_write( $ticket_id, 'UPDATE', $keep['id'], $keep['value'], $raise ) ) {
				$settled = false;
			}
			foreach ( $settled ? $list : array() as $other ) {
				if ( 1 > self::guarded_write( $ticket_id, 'DELETE', $other['id'], $other['value'], '' ) ) {
					$settled = false;
				}
			}
			wp_cache_delete( $ticket_id, 'post_meta' );
			if ( $settled ) {
				return;
			}
		}
		self::dedupe_failed( $ticket_id );
	}

	/**
	 * One UPDATE (to $new) or DELETE of a version row by primary key, only while it still holds $value.
	 *
	 * @param int         $ticket_id Ticket post ID.
	 * @param string      $kind      'UPDATE' or 'DELETE'.
	 * @param int         $meta_id   The row.
	 * @param string|null $value     The value read; null matches a NULL column.
	 * @param string      $target    The value an UPDATE writes (unused by a DELETE).
	 * @return int Rows changed (0: another process wrote first).
	 * @throws \RuntimeException On a database error.
	 */
	private static function guarded_write( int $ticket_id, string $kind, int $meta_id, ?string $value, string $target ): int {
		global $wpdb;
		self::clear_db_error();
		$guard = null === $value ? 'meta_value IS NULL' : $wpdb->prepare( 'meta_value = %s', $value );
		if ( 'UPDATE' === $kind ) {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND ", $target, $meta_id ) . $guard;
		} else {
			$sql = $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d AND ", $meta_id ) . $guard;
		}
		$changed = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( false === $changed || self::db_failed() ) {
			self::dedupe_failed( $ticket_id );
		}
		return (int) $changed;
	}

	/**
	 * Logs the ticket ID and throws: the rows could not be reconciled.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function dedupe_failed( int $ticket_id ): void {
		self::log( 'dedupe', $ticket_id );
		throw new \RuntimeException( 'Ticket version dedupe failed.' );
	}

	/** The number a stored value stands for, as repair() and current() read it: 0 for NULL or text, otherwise at least 1. */
	private static function number_of( ?string $value ): int {
		return null !== $value && is_numeric( trim( $value ) ) ? max( 1, (int) trim( $value ) ) : 0;
	}

	/** True for a stored value of the form a claim can compare and add to: a whole number of 1 or more, no padding. */
	private static function is_canonical( ?string $value ): bool {
		return null !== $value && 1 === preg_match( '/\A[1-9][0-9]*\z/', $value );
	}

	/**
	 * Seeds the version row with 1. add_post_meta() is a unique add, so a row that exists (even one this request's cache cannot see) is kept.
	 *
	 * @throws \RuntimeException When the INSERT fails: add_post_meta() returns false both for "row exists" and for a database error, so the error is read from $wpdb.
	 */
	private static function seed( int $ticket_id ): void {
		// A leftover error from an earlier query must not read as a failed INSERT.
		self::clear_db_error();
		if ( add_post_meta( $ticket_id, self::META_KEY, 1, true ) ) {
			wp_cache_delete( $ticket_id, 'post_meta' );
			return;
		}
		if ( self::db_failed() ) {
			self::log( 'seed', $ticket_id );
			throw new \RuntimeException( 'Ticket version seed failed.' );
		}
	}

	/**
	 * Rewrites a corrupt value, but only while it still holds what was read: another process that wrote first keeps its value.
	 *
	 * A numeric but non-canonical value ('05', '5.5', ' 5') keeps its number, as current() shows it, so the
	 * version never moves backwards; anything else becomes 1.
	 *
	 * @param int                                     $ticket_id Ticket post ID.
	 * @param array{id:int, value:?string, more:bool} $row       The corrupt row.
	 * @return int Rows changed: 0 means another process wrote first.
	 * @throws \RuntimeException On a database error.
	 */
	private static function repair( int $ticket_id, array $row ): int {
		global $wpdb;
		self::clear_db_error();
		$value  = $row['value'];
		$target = null !== $value && is_numeric( trim( $value ) ) ? max( 1, (int) trim( $value ) ) : 1;
		if ( null === $value ) {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND meta_value IS NULL", (string) $target, $row['id'] );
		} else {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND meta_value = %s", (string) $target, $row['id'], $value );
		}
		$changed = is_string( $sql ) ? $wpdb->query( $sql ) : false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$failed  = false === $changed || self::db_failed();
		wp_cache_delete( $ticket_id, 'post_meta' );
		if ( $failed ) {
			self::log( 'repair', $ticket_id );
			throw new \RuntimeException( 'Ticket version repair failed.' );
		}
		return (int) $changed;
	}

	/**
	 * Runs the version UPDATE by primary key and drops the post meta cache.
	 *
	 * The id comes from locate(): a subquery (or derived table) that reads wp_postmeta inside the
	 * UPDATE takes locks on MySQL 8.0, and two concurrent claims on one ticket then deadlock
	 * (ERROR 1213). MariaDB does not. wp_postmeta has no unique key, so a seed race can leave a second
	 * row; updating only the first keeps one counter that cannot drift.
	 *
	 * @return int|false Rows changed, or false on a database error.
	 */
	private static function update( int $ticket_id, int $meta_id, bool $only_if_expected, int $expected ) {
		global $wpdb;
		self::clear_db_error();
		if ( $only_if_expected ) {
			$sql = $wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE meta_id = %d AND meta_value = %s",
				$meta_id,
				(string) $expected
			);
		} else {
			$sql = $wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE meta_id = %d",
				$meta_id
			);
		}
		$changed = is_string( $sql ) ? $wpdb->query( $sql ) : false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$failed  = false === $changed || self::db_failed();
		wp_cache_delete( $ticket_id, 'post_meta' );
		return $failed ? false : (int) $changed;
	}
}
