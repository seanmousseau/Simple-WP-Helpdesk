<?php
declare(strict_types=1);

namespace SWH\Concurrency;

use function add_post_meta;
use function get_post_meta;
use function wp_cache_delete;

/**
 * Optimistic-concurrency version counter for helpdesk tickets.
 *
 * Wraps _swh_version post meta. Every change is ONE UPDATE (after one plain read of the row), so two
 * requests cannot both pass a check and then both write (#590):
 *
 * - claim() is the compare-and-set: the version moves from the one the caller
 *   saw to the next, or nothing changes.
 * - bump() adds one unconditionally, for mutations that need no check.
 *
 * A request that won a claim has already raised the version, so the helpers
 * that bump after a write (status change, reply, field snapshot) skip their own
 * bump when claimed() is true: one request raises the version once.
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

	/** True when this request won a claim on the ticket, so it has already raised the version once. */
	public static function claimed( int $ticket_id ): bool {
		return isset( self::$claimed[ $ticket_id ] );
	}

	/** Ends this operation's claim on one ticket, so a later unrelated write to it bumps again. */
	public static function release( int $ticket_id ): void {
		unset( self::$claimed[ $ticket_id ] );
	}

	/** Forgets this request's claims. A real request ends instead; tests and long-running workers call it. */
	public static function forget_claims(): void {
		self::$claimed = array();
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
	 * Moves the version from $expected to $expected + 1 in one UPDATE (after one plain read of the row).
	 *
	 * The WHERE clause holds the expected value, so the decision is the
	 * database's, never a cached read. True when at least one row changed.
	 * Only the canonical (lowest meta_id) row is updated, so at most one does;
	 * the >= 1 test is kept so a ticket can never become unclaimable.
	 * A caller that loses (false) answers 409 and writes nothing.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @param int $expected  The version the caller read.
	 * @return bool True when this call took the version.
	 * @throws \RuntimeException When the database fails: that is not a conflict, so it is never false.
	 */
	public static function claim( int $ticket_id, int $expected ): bool {
		$row = self::ready_row( $ticket_id );
		if ( null === $row ) {
			return false; // The row vanished after it was seeded: nothing to take.
		}
		$changed = self::update( $ticket_id, $row['id'], true, $expected );
		if ( false === $changed ) {
			self::log( 'claim', $ticket_id );
			throw new \RuntimeException( 'Ticket version claim failed.' );
		}
		if ( $changed < 1 ) {
			return false;
		}
		// The claim itself raised the version: code that bumps after a write skips it (claimed()).
		self::$claimed[ $ticket_id ] = true;
		return true;
	}

	/**
	 * Adds one to the version, whatever it is, and returns the stored value.
	 * On a database error it logs the ticket ID and returns the unchanged version.
	 */
	public static function bump( int $ticket_id ): int {
		try {
			$row = self::ready_row( $ticket_id );
			if ( null !== $row && false === self::update( $ticket_id, $row['id'], false, 0 ) ) {
				self::log( 'bump', $ticket_id );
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
	 * @return array{id:int, value:string, more:bool}|null The lowest meta_id and its value; `more` is true when a second row exists. Null when the ticket has no row.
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
			'value' => (string) ( $first->meta_value ?? '' ),
			'more'  => isset( $rows[1] ),
		);
	}

	/**
	 * The canonical row, seeded when missing and repaired when corrupt: one SELECT on the usual path.
	 *
	 * @return array{id:int, value:string, more:bool}|null Null only when the row vanished right after it was seeded.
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
		if ( 1 !== preg_match( '/\A[1-9][0-9]*\z/', $row['value'] ) ) {
			// '0', '' or text can never equal an expected version of at least 1 and breaks `+ 1`: reset it to 1.
			self::repair( $ticket_id, $row );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; a corrupt version is worth a trace. ID only, never the value.
			error_log( 'Simple WP Helpdesk: ticket version repair reset a corrupt value (ticket ' . $ticket_id . ').' );
			$row = self::locate( $ticket_id );
			if ( null === $row || 1 !== preg_match( '/\A[1-9][0-9]*\z/', $row['value'] ) ) {
				self::log( 'repair', $ticket_id );
				throw new \RuntimeException( 'Ticket version repair failed.' );
			}
		}
		return $row;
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
	 * Resets a corrupt value to 1, but only while it still holds what was read: another process that wrote first keeps its value.
	 *
	 * @param int                                    $ticket_id Ticket post ID.
	 * @param array{id:int, value:string, more:bool} $row       The corrupt row.
	 * @throws \RuntimeException On a database error.
	 */
	private static function repair( int $ticket_id, array $row ): void {
		global $wpdb;
		self::clear_db_error();
		$sql     = $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = '1' WHERE meta_id = %d AND meta_value = %s", $row['id'], $row['value'] );
		$changed = is_string( $sql ) ? $wpdb->query( $sql ) : false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$failed  = false === $changed || self::db_failed();
		wp_cache_delete( $ticket_id, 'post_meta' );
		if ( $failed ) {
			self::log( 'repair', $ticket_id );
			throw new \RuntimeException( 'Ticket version repair failed.' );
		}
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
