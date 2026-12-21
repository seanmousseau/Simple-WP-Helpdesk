<?php
/**
 * Two processes add a delivery's missing `_swh_webhook_error` row at once (Deliveries::insert_meta_if_absent()).
 *
 * Real InnoDB, real concurrency through DbTestCase::run_pair(). Run on MySQL 8.0, MariaDB 10.6 and MariaDB 11.4.
 * What it guards: a second row, and a deadlock (ERROR 1213) between the two inserters, which an
 * `INSERT ... SELECT ... WHERE NOT EXISTS` can cause under REPEATABLE READ (lessons-learned, 4.2.2 and 4.2.3).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Webhooks;

use SWH\Tests\Integration\Support\DbTestCase;
use SWH\Webhooks\Deliveries;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group webhooks
 */
class InsertIfAbsentTest extends DbTestCase {

	/**
	 * Race side: add the reason row to a queued delivery.
	 *
	 * @param int    $id    Delivery id.
	 * @param string $value Value to store.
	 * @return array{rows: int|false, error: string}
	 */
	private static function add( int $id, string $value ): array {
		global $wpdb;
		$method = new \ReflectionMethod( Deliveries::class, 'insert_meta_if_absent' );
		$method->setAccessible( true );
		$rows = $method->invoke( null, $id, '_swh_webhook_error', $value, 'swh_queued' );
		return array(
			'rows'  => $rows,
			'error' => (string) $wpdb->last_error,
		);
	}

	/** Race side A. */
	public static function add_a( int $id ): array {
		return self::add( $id, 'http_error' );
	}

	/** Race side B. */
	public static function add_b( int $id ): array {
		return self::add( $id, 'subscription_paused' );
	}

	private function rows( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_swh_webhook_error'", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_two_concurrent_inserts_if_absent_leave_one_row_and_no_deadlock(): void {
		global $wpdb;
		$this->skip_unless_innodb( $wpdb->postmeta );
		$this->skip_unless_innodb( $wpdb->posts );
		$id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => Deliveries::POST_TYPE,
					'post_status' => 'swh_queued',
					'post_title'  => 'CLAUDE-TEST- insert if absent',
				)
			)
		);

		$counts = array();
		$rows   = $this->run_pair(
			self::class . '::add_a',
			self::class . '::add_b',
			30,
			function () use ( $id, $wpdb, &$counts ): void {
				$counts[] = $this->rows( $id ); // What the previous iteration left (0 before the first).
				$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => '_swh_webhook_error' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				wp_cache_delete( $id, 'post_meta' );
			},
			array( $id )
		);
		$counts[] = $this->rows( $id );

		foreach ( $rows as $i => $pair ) {
			foreach ( $pair as $side => $result ) {
				$this->assertArrayHasKey( 'rows', $result, "Iteration $i side $side: " . wp_json_encode( $result ) );
				$this->assertStringNotContainsStringIgnoringCase( 'deadlock', $result['error'], "Iteration $i side $side: deadlock" );
				$this->assertNotFalse( $result['rows'], "Iteration $i side $side: database error " . $result['error'] );
			}
			$this->assertSame( 1, $pair[0]['rows'] + $pair[1]['rows'], "Iteration $i: exactly one side inserts" );
		}
		$this->assertSame( array_fill( 0, 30, 1 ), array_slice( $counts, 1 ), 'Every iteration leaves exactly one row.' );
	}
}
