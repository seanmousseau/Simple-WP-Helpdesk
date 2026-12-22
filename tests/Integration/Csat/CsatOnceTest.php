<?php
/**
 * A closed ticket is rated once per closure, even when two ratings arrive together.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Csat;

use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group csat
 */
class CsatOnceTest extends DbTestCase {

	private function ticket( string $title ): int {
		return $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-' . $title,
				)
			)
		);
	}

	/**
	 * Rows stored under _ticket_csat, read around the object cache.
	 */
	private function rows( int $ticket_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_ticket_csat'", $ticket_id ) );
	}

	/**
	 * Race side: rate 4 and count how often the hook fired in this process.
	 *
	 * @param int $ticket_id Ticket id.
	 * @return array{stored: int, fired: int}
	 */
	public static function rate_four( int $ticket_id ): array {
		return self::rate( $ticket_id, 4 );
	}

	/**
	 * Race side: rate 2.
	 *
	 * @param int $ticket_id Ticket id.
	 * @return array{stored: int, fired: int}
	 */
	public static function rate_two( int $ticket_id ): array {
		return self::rate( $ticket_id, 2 );
	}

	/**
	 * @param int $ticket_id Ticket id.
	 * @param int $rating    Rating.
	 * @return array{stored: int, fired: int}
	 */
	private static function rate( int $ticket_id, int $rating ): array {
		$fired = 0;
		add_action(
			'swh_csat_submitted',
			static function () use ( &$fired ) {
				++$fired;
			}
		);
		return array(
			'stored' => swh_record_csat( $ticket_id, $rating ),
			'fired'  => $fired,
		);
	}

	public function test_two_first_ratings_at_once_store_one_row_and_fire_one_hook(): void {
		global $wpdb;
		$ticket_id = $this->ticket( 'csat-race' );
		update_post_meta( $ticket_id, '_ticket_status', 'Closed' );

		$counts = array();
		$rows   = $this->run_pair(
			self::class . '::rate_four',
			self::class . '::rate_two',
			20,
			function () use ( $ticket_id, $wpdb, &$counts ) {
				$counts[] = $this->rows( $ticket_id ); // What the previous iteration left behind (0 before the first).
				$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $ticket_id, 'meta_key' => '_ticket_csat' ) );
				wp_cache_delete( $ticket_id, 'post_meta' );
			},
			array( $ticket_id )
		);

		foreach ( $rows as $i => $pair ) {
			$this->assertArrayHasKey( 'stored', $pair[0], "Iteration $i side A: " . wp_json_encode( $pair[0] ) );
			$this->assertArrayHasKey( 'stored', $pair[1], "Iteration $i side B: " . wp_json_encode( $pair[1] ) );
			$this->assertSame( 1, ( 0 === $pair[0]['stored'] ? 1 : 0 ) + ( 0 === $pair[1]['stored'] ? 1 : 0 ), "Iteration $i: exactly one side stores" );
			$this->assertSame( 1, $pair[0]['fired'] + $pair[1]['fired'], "Iteration $i: the hook fires once" );
		}
		$counts[] = $this->rows( $ticket_id );
		$this->assertSame( array_fill( 0, 21, 1 ), array_merge( array( 1 ), array_slice( $counts, 1 ) ), 'Every iteration leaves exactly one _ticket_csat row.' );
	}

	public function test_the_rating_is_final_until_the_ticket_is_reopened(): void {
		$ticket_id = $this->ticket( 'csat-reopen' );
		update_post_meta( $ticket_id, '_ticket_status', 'Closed' );

		$this->assertSame( 0, swh_record_csat( $ticket_id, 5 ), 'The first rating is stored.' );
		$this->assertSame( 5, swh_record_csat( $ticket_id, 1 ), 'The second is refused and names the stored rating.' );
		$this->assertSame( '5', (string) get_post_meta( $ticket_id, '_ticket_csat', true ) );

		swh_set_ticket_status( $ticket_id, 'Open' );
		$this->assertSame( '', (string) get_post_meta( $ticket_id, '_ticket_csat', true ), 'Reopening clears the rating.' );
		swh_set_ticket_status( $ticket_id, 'Closed' );

		$this->assertSame( 0, swh_record_csat( $ticket_id, 2 ), 'The next closure can be rated.' );
		$this->assertSame( '2', (string) get_post_meta( $ticket_id, '_ticket_csat', true ) );
		$this->assertSame( 1, $this->rows( $ticket_id ) );
	}

	public function test_a_held_lock_stores_nothing(): void {
		global $wpdb;
		$ticket_id = $this->ticket( 'csat-lock' );
		update_post_meta( $ticket_id, '_ticket_status', 'Closed' );
		$holder    = $this->connection( 'holder' );
		$name      = $wpdb->prefix . 'swh_csat_' . $ticket_id;
		$holder->query( "SELECT GET_LOCK('" . $holder->real_escape_string( $name ) . "', 0)" );

		$log    = ini_set( 'error_log', '/dev/null' );
		$start  = microtime( true );
		$result = swh_record_csat( $ticket_id, 4 );
		ini_set( 'error_log', (string) $log );

		$this->assertSame( SWH_CSAT_BUSY, $result );
		$this->assertSame( 0, $this->rows( $ticket_id ), 'No row without the lock.' );
		$this->assertGreaterThan( 4.0, microtime( true ) - $start, 'It waited for the lock first.' );
	}

	public function test_a_merged_rated_ticket_is_counted_once(): void {
		require_once SWH_PLUGIN_DIR . 'admin/class-reporting.php'; // Loaded only for admin requests.
		$source = $this->ticket( 'csat-merge-source' );
		$target = $this->ticket( 'csat-merge-target' );
		foreach ( array( $source, $target ) as $id ) {
			update_post_meta( $id, '_ticket_status', 'Closed' );
			update_post_meta( $id, '_ticket_uid', 'CLAUDE-TEST-' . $id );
			update_post_meta( $id, '_ticket_email', 'claude-test@example.com' );
			update_post_meta( $id, '_ticket_name', 'CLAUDE-TEST' );
		}
		update_post_meta( $source, '_ticket_csat', 4 );
		update_post_meta( $target, '_ticket_csat', 5 );
		$start = gmdate( 'Y-m-d', time() - 86400 );
		$end   = gmdate( 'Y-m-d', time() + 86400 );
		$this->assertSame( 2, swh_report_csat_query( $start, $end )['count'], 'Before the merge both rated tickets count.' );

		$this->assertTrue( swh_merge_tickets( $source, $target ) );

		$tile = swh_report_csat_query( $start, $end );
		$this->assertSame( 1, $tile['count'], 'The merged-away ticket no longer counts.' );
		$this->assertSame( 5.0, $tile['avg_rating'] );
		$this->assertSame( '5', (string) get_post_meta( $target, '_ticket_csat', true ), 'The source rating is not copied to the target.' );
		$this->assertSame( '4', (string) get_post_meta( $source, '_ticket_csat', true ), 'The source keeps its own rating.' );
	}
}
