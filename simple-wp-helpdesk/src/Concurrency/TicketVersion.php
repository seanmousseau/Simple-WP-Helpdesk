<?php
declare(strict_types=1);

namespace SWH\Concurrency;

use function add_post_meta;
use function get_post_meta;
use function wp_cache_delete;

/**
 * Optimistic-concurrency version counter for helpdesk tickets.
 *
 * Wraps _swh_version post meta. Every change is ONE UPDATE (after a plain read of the row id), so two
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
				self::ensure_row( $ticket_id );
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
	 * Seeds the version row with 1 when it is missing. Never overwrites a row.
	 *
	 * @throws \RuntimeException When the INSERT fails: add_post_meta() returns false both for "row exists" and for a database error, so the error is read from $wpdb.
	 */
	public static function ensure_row( int $ticket_id ): void {
		// A leftover error from an earlier query must not read as a failed INSERT.
		self::clear_db_error();
		// Unique add: a row that exists (even one this request's cache cannot see) is kept.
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
	 * Moves the version from $expected to $expected + 1 in one UPDATE (after a plain read of the row id).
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
		self::ensure_row( $ticket_id );
		$changed = self::update( $ticket_id, true, $expected );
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
			self::ensure_row( $ticket_id );
			if ( false === self::update( $ticket_id, false, 0 ) ) {
				self::log( 'bump', $ticket_id );
			}
		} catch ( \RuntimeException $e ) {
			// Already logged by ensure_row(); a bump never throws.
			return self::current( $ticket_id );
		}
		return self::current( $ticket_id );
	}

	public static function check( int $ticket_id, int $expected ): bool {
		return self::current( $ticket_id ) === $expected;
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
	 * Runs the version UPDATE and drops the post meta cache.
	 *
	 * @return int|false Rows changed, or false on a database error.
	 */
	private static function update( int $ticket_id, bool $only_if_expected, int $expected ) {
		global $wpdb;
		// One canonical row: the lowest meta_id for the ticket. wp_postmeta has no unique key, so a
		// seed race can leave a second row; updating only the first keeps one counter that cannot
		// drift. The id is read first and the UPDATE goes by primary key: a subquery (or derived
		// table) that reads wp_postmeta inside the UPDATE takes locks on MySQL 8.0, and two
		// concurrent claims on one ticket then deadlock (ERROR 1213). MariaDB does not.
		$meta_id = self::canonical_row_id( $ticket_id );
		if ( false === $meta_id ) {
			return false;
		}
		if ( null === $meta_id ) {
			return 0; // No version row: nothing to change.
		}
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

	/**
	 * Reads the id of the canonical version row with a plain SELECT, which takes no locks.
	 *
	 * @return int|null|false The lowest meta_id, null when the ticket has no row, false on a database error.
	 */
	private static function canonical_row_id( int $ticket_id ) {
		global $wpdb;
		self::clear_db_error();
		$meta_id = $wpdb->get_var( $wpdb->prepare( "SELECT MIN( meta_id ) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $ticket_id, self::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		if ( self::db_failed() ) {
			return false;
		}
		return null === $meta_id ? null : (int) $meta_id;
	}
}
