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
	 * @return array{won: bool, log: string}
	 */
	public static function reopen( int $ticket_id ): array {
		TicketVersion::forget_claims();
		$log      = (string) tempnam( sys_get_temp_dir(), 'CLAUDE-TEST-csat-' );
		$previous = (string) ini_set( 'error_log', $log );
		$outcome = TicketTransaction::run(
			$ticket_id,
			TicketVersion::read( $ticket_id ),
			static function () use ( $ticket_id ) {
				swh_set_ticket_status( $ticket_id, 'Open' );
				usleep( 2000 );
			}
		);
		ini_set( 'error_log', $previous );
		$logged = (string) file_get_contents( $log );
		unlink( $log );
		return array(
			'won' => $outcome['won'],
			'log' => $logged,
		);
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
			// Stored before the reopen began, or refused because the ticket was open by then. Never busy or failed.
			$this->assertContains( $pair[0]['stored'] ?? null, array( 0, SWH_CSAT_NOT_CLOSED ), "Iteration $i rating: " . wp_json_encode( $pair[0] ) );
			$this->assertTrue( $pair[1]['won'] ?? false, "Iteration $i reopen: " . wp_json_encode( $pair[1] ) );
			$this->assertStringNotContainsString( 'could not take the rating lock while reopening', $pair[1]['log'], "Iteration $i" );
		}
		$this->assertSame( array(), $left, 'A reopened ticket kept a rating.' );
	}

	public function test_the_reopen_takes_the_rating_lock_before_the_status_write(): void {
		global $wpdb;
		$ticket_id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-csat-lock-order',
				)
			)
		);
		update_post_meta( $ticket_id, '_ticket_status', 'Closed' );
		$seen = array();
		$spy  = function ( $query ) use ( $wpdb, &$seen ) {
			if ( false !== strpos( $query, 'GET_LOCK' ) && false !== strpos( $query, 'swh_csat_' ) ) {
				$seen[] = 'lock';
			} elseif ( 0 === strpos( $query, "UPDATE `{$wpdb->postmeta}`" ) && false !== strpos( $query, "'Open'" ) ) {
				$seen[] = 'status';
			}
			return $query;
		};
		add_filter( 'query', $spy );

		swh_set_ticket_status( $ticket_id, 'Open' );
		remove_filter( 'query', $spy );

		$this->assertSame( array( 'lock', 'status' ), $seen );
	}
}
