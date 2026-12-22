<?php
/**
 * A rating sent while staff reopen the ticket never stays on the reopened ticket (#653).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Csat;

use SWH\Concurrency\TicketTransaction;
use SWH\Concurrency\TicketVersion;
use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group csat
 */
class CsatReopenRaceTest extends DbTestCase {

	/**
	 * Race side: rate the ticket.
	 *
	 * @return array{stored: int}
	 */
	public static function rate( int $ticket_id ): array {
		return array( 'stored' => swh_record_csat( $ticket_id, 5 ) );
	}

	/**
	 * Race side: staff reopen inside the ticket transaction, after a read that fixes the transaction's snapshot.
	 *
	 * @return array{won: bool}
	 */
	public static function reopen( int $ticket_id ): array {
		TicketVersion::forget_claims();
		$outcome = TicketTransaction::run(
			$ticket_id,
			TicketVersion::read( $ticket_id ),
			static function () use ( $ticket_id ) {
				swh_set_ticket_status( $ticket_id, 'Open' );
				usleep( 2000 );
			}
		);
		return array( 'won' => $outcome['won'] );
	}

	public function test_a_rating_never_stays_on_a_reopened_ticket(): void {
		global $wpdb;
		$ticket_id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-csat-reopen-race',
				)
			)
		);
		update_post_meta( $ticket_id, '_ticket_status', 'Closed' );

		$left  = array();
		$check = function () use ( $ticket_id, $wpdb, &$left ) {
			$status = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_ticket_status'", $ticket_id ) );
			$rows   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_ticket_csat'", $ticket_id ) );
			if ( 'Open' === $status && $rows > 0 ) {
				$left[] = $rows;
			}
		};
		$pairs = $this->run_pair(
			self::class . '::rate',
			self::class . '::reopen',
			50,
			function () use ( $ticket_id, $wpdb, $check ) {
				$check(); // What the previous iteration left behind.
				$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $ticket_id, 'meta_key' => '_ticket_csat' ) );
				$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 'Closed' ), array( 'post_id' => $ticket_id, 'meta_key' => '_ticket_status' ) );
				wp_cache_delete( $ticket_id, 'post_meta' );
			},
			array( $ticket_id )
		);
		$check();

		foreach ( $pairs as $i => $pair ) {
			$this->assertArrayHasKey( 'stored', $pair[0], "Iteration $i rating: " . wp_json_encode( $pair[0] ) );
			$this->assertTrue( $pair[1]['won'] ?? false, "Iteration $i reopen: " . wp_json_encode( $pair[1] ) );
		}
		$this->assertSame( array(), $left, 'A reopened ticket kept a rating.' );
	}
}
