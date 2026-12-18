<?php
declare(strict_types=1);

namespace SWH\Concurrency;

use function add_post_meta;
use function get_post_meta;
use function wp_cache_delete;

/**
 * Optimistic-concurrency version counter for helpdesk tickets.
 *
 * Wraps _swh_version post meta. Every change is ONE SQL statement, so two
 * requests cannot both pass a check and then both write (#590):
 *
 * - claim() is the compare-and-set: the version moves from the one the caller
 *   saw to the next, or nothing changes.
 * - bump() adds one unconditionally, for mutations that need no check.
 *
 * Every user-visible ticket mutation MUST bump or claim (invariant #18).
 *
 * @package Simple_WP_Helpdesk
 * @since   4.0.0
 */
final class TicketVersion {

	public const META_KEY = '_swh_version';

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
		global $wpdb;
		// Unique add: a row that exists (even one this request's cache cannot see) is kept.
		if ( add_post_meta( $ticket_id, self::META_KEY, 1, true ) ) {
			wp_cache_delete( $ticket_id, 'post_meta' );
			return;
		}
		if ( is_object( $wpdb ) && '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			self::log( 'seed', $ticket_id );
			throw new \RuntimeException( 'Ticket version seed failed.' );
		}
	}

	/**
	 * Moves the version from $expected to $expected + 1 in one statement.
	 *
	 * The WHERE clause holds the expected value, so the decision is the
	 * database's, never a cached read. True when at least one row changed:
	 * wp_postmeta has no unique key, so a duplicate version row (two first
	 * readers can both seed) changes two rows in one winning statement, and
	 * requiring exactly one would make that ticket unclaimable for good.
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
		return $changed >= 1;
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
		if ( $only_if_expected ) {
			$sql = $wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
				$ticket_id,
				self::META_KEY,
				(string) $expected
			);
		} else {
			$sql = $wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = %s",
				$ticket_id,
				self::META_KEY
			);
		}
		$changed = is_string( $sql ) ? $wpdb->query( $sql ) : false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		$failed  = false === $changed || '' !== (string) $wpdb->last_error;
		wp_cache_delete( $ticket_id, 'post_meta' );
		return $failed ? false : (int) $changed;
	}
}
