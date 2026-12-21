<?php
/**
 * The first seeding of `_swh_version` on a real database: new tickets get a row on insert, the cron
 * backfill gives one to every ticket that has none (in batches, idempotently), and duplicate rows
 * are reduced to the lowest.
 *
 * The INSERT ... SELECT must be valid on MySQL 8.0, MariaDB 10.6 and MariaDB 11.4.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Db;

use SWH\Concurrency\TicketVersion;
use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group db
 */
class TicketVersionSeedTest extends DbTestCase {

	private const TITLE = 'CLAUDE-TEST- version seed';

	public function set_up(): void {
		parent::set_up();
		$this->remove_bulk_tickets();
		delete_option( 'swh_version_seeded_v1' );
		wp_clear_scheduled_hook( 'swh_seed_missing_versions' );
		TicketVersion::forget_claims();
	}

	public function tear_down(): void {
		$this->remove_bulk_tickets();
		wp_clear_scheduled_hook( 'swh_seed_missing_versions' );
		parent::tear_down();
	}

	private function remove_bulk_tickets(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_title = %s", self::TITLE ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE post_title = %s", self::TITLE ) );
	}

	/** @return list<int> IDs of tickets inserted straight into the posts table, which fires no hook and so has no version row. */
	private function bulk_tickets( int $count, string $type = 'helpdesk_ticket' ): array {
		global $wpdb;
		$ids = array();
		foreach ( array_chunk( range( 1, $count ), 500 ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $unused ) {
				$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s)', $type, 'publish', self::TITLE, '', '', '' );
			}
			$wpdb->query( "INSERT INTO {$wpdb->posts} (post_type, post_status, post_title, post_content, post_excerpt, to_ping) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared per row above.
		}
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type = %s ORDER BY ID", self::TITLE, $type ) ) );
		$this->assertCount( $count, $ids );
		return $ids;
	}

	private function version_rows( int $id ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $id, TicketVersion::META_KEY ) );
	}

	private function missing(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = %s AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s )", 'helpdesk_ticket', TicketVersion::META_KEY ) );
	}

	public function test_a_new_ticket_gets_version_1_from_any_creator(): void {
		$plain = $this->track_post( self::factory()->post->create( array( 'post_type' => 'helpdesk_ticket', 'post_title' => self::TITLE ) ) );
		$input = $this->track_post( self::factory()->post->create( array( 'post_type' => 'helpdesk_ticket', 'post_title' => self::TITLE, 'meta_input' => array( TicketVersion::META_KEY => 1 ) ) ) );
		$other = $this->track_post( self::factory()->post->create( array( 'post_type' => 'post', 'post_title' => self::TITLE ) ) );

		$this->assertSame( array( '1' ), $this->version_rows( $plain ) );
		$this->assertSame( array( '1' ), $this->version_rows( $input ), 'The row meta_input wrote is kept.' );
		$this->assertSame( array(), $this->version_rows( $other ) );

		wp_update_post( array( 'ID' => $plain, 'post_title' => self::TITLE . ' edited' ) );
		$this->assertSame( array( '1' ), $this->version_rows( $plain ), 'An update adds no row.' );
		wp_update_post( array( 'ID' => $plain, 'post_title' => self::TITLE ) );
	}

	public function test_the_backfill_seeds_only_tickets_without_a_row_in_batches(): void {
		global $wpdb;
		$ids   = $this->bulk_tickets( 2501 );
		$other = $this->bulk_tickets( 1, 'post' );
		// One ticket already has a (higher) version, which the backfill must leave alone.
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $ids[0], 'meta_key' => TicketVersion::META_KEY, 'meta_value' => '7' ) );
		$missing = $this->missing();
		$this->assertGreaterThanOrEqual( 2500, $missing );

		$runs = 0;
		wp_schedule_single_event( time(), 'swh_seed_missing_versions' );
		while ( false !== wp_next_scheduled( 'swh_seed_missing_versions' ) && $runs < 10 ) {
			wp_clear_scheduled_hook( 'swh_seed_missing_versions' ); // WP-Cron removes a single event before it runs it.
			swh_process_seed_missing_versions();
			++$runs;
			$expect_more = $runs < intdiv( $missing, 1000 ) + 1;
			$this->assertSame( $expect_more, false !== wp_next_scheduled( 'swh_seed_missing_versions' ), "After run $runs" );
			$this->assertSame( ! $expect_more ? '1' : false, get_option( 'swh_version_seeded_v1' ), "Flag after run $runs" );
		}
		$this->assertSame( intdiv( $missing, 1000 ) + 1, $runs, 'A last batch that is exactly full needs one more run to find nothing.' );
		$this->assertSame( 0, $this->missing() );
		$this->assertSame( array( '7' ), $this->version_rows( $ids[0] ), 'An existing row is not touched, and no second one is added.' );
		$this->assertSame( array( '1' ), $this->version_rows( $ids[1] ) );
		$this->assertSame( array( '1' ), $this->version_rows( $ids[2500] ) );
		$this->assertSame( array(), $this->version_rows( $other[0] ), 'Other post types get no row.' );
	}

	public function test_a_second_run_changes_nothing(): void {
		$ids = $this->bulk_tickets( 3 );
		$this->assertGreaterThanOrEqual( 3, swh_seed_missing_versions( 1000 ) );
		$this->assertSame( 0, swh_seed_missing_versions( 1000 ), 'Nothing is missing, so nothing is inserted.' );
		foreach ( $ids as $id ) {
			$this->assertSame( array( '1' ), $this->version_rows( $id ) );
		}
	}

	public function test_a_batch_seeds_the_lowest_ids_first_and_stops_at_the_limit(): void {
		$ids = $this->bulk_tickets( 5 );
		// Whatever else is missing is seeded first only if its ID is lower, so make room: seed all but ours.
		swh_seed_missing_versions( 1000 );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN (" . implode( ',', array_map( 'intval', array_slice( $ids, 0, 5 ) ) ) . ')', TicketVersion::META_KEY ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are cast to int.
		$this->assertSame( 2, swh_seed_missing_versions( 2 ) );
		$this->assertSame( array( '1' ), $this->version_rows( $ids[0] ) );
		$this->assertSame( array( '1' ), $this->version_rows( $ids[1] ) );
		$this->assertSame( array(), $this->version_rows( $ids[2] ) );
	}

	public function test_duplicate_rows_are_reduced_to_the_lowest_before_a_claim(): void {
		global $wpdb;
		$id = $this->bulk_tickets( 1 )[0];
		foreach ( array( '3', '9', '4' ) as $value ) {
			$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => TicketVersion::META_KEY, 'meta_value' => $value ) );
		}
		$this->assertFalse( TicketVersion::claim( $id, 3 ), 'The highest version (9) is kept, so 3 is stale.' );
		$this->assertTrue( TicketVersion::claim( $id, 9 ) );
		$this->assertSame( array( '10' ), $this->version_rows( $id ) );
	}

	public function test_a_claim_on_a_row_that_is_no_longer_canonical_loses_and_removes_it(): void {
		global $wpdb;
		$id = $this->bulk_tickets( 1 )[0];
		$base   = 100 + (int) $wpdb->get_var( "SELECT COALESCE( MAX( meta_id ), 0 ) FROM {$wpdb->postmeta}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- No input.
		$lower  = $base;
		$wpdb->insert( $wpdb->postmeta, array( 'meta_id' => $base + 10, 'post_id' => $id, 'meta_key' => TicketVersion::META_KEY, 'meta_value' => '3' ) );
		$this->interleave(
			'/^UPDATE .*postmeta/i',
			function () use ( $id, $lower ): void {
				$mysqli = $this->connection( 'late-duplicate' );
				$mysqli->query( sprintf( "INSERT INTO %s (meta_id, post_id, meta_key, meta_value) VALUES (%d, %d, '%s', '3')", $GLOBALS['wpdb']->postmeta, $lower, $id, TicketVersion::META_KEY ) );
			}
		);
		$this->assertFalse( TicketVersion::claim( $id, 3 ) );
		$this->assertSame( array( '4' ), $this->version_rows( $id ), 'One row, carrying the raised version.' );
	}

	public function test_a_late_lower_row_never_throws_away_a_won_version(): void {
		global $wpdb;
		$id   = $this->bulk_tickets( 1 )[0];
		$base = 100 + (int) $wpdb->get_var( "SELECT COALESCE( MAX( meta_id ), 0 ) FROM {$wpdb->postmeta}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- No input.
		// The higher row won a claim (1 to 2) before the lower row, from a slower seeder, committed with '1'.
		$wpdb->insert( $wpdb->postmeta, array( 'meta_id' => $base + 1, 'post_id' => $id, 'meta_key' => TicketVersion::META_KEY, 'meta_value' => '2' ) );
		$this->interleave(
			'/^SELECT meta_id, meta_value FROM .*postmeta/i',
			function () use ( $id, $base ): void {
				$mysqli = $this->connection( 'late-seed' );
				$mysqli->query( sprintf( "INSERT INTO %s (meta_id, post_id, meta_key, meta_value) VALUES (%d, %d, '%s', '1')", $GLOBALS['wpdb']->postmeta, $base, $id, TicketVersion::META_KEY ) );
			}
		);
		$this->assertFalse( TicketVersion::claim( $id, 1 ), 'The stale reader must lose.' );
		wp_cache_delete( $id, 'post_meta' );
		$this->assertSame( array( '2' ), $this->version_rows( $id ), 'The won version survives, in one row.' );
		$this->assertTrue( TicketVersion::claim( $id, 2 ) );
	}
}
