<?php
/**
 * The one-time clean-up of old ratings on tickets that are not closed (4.2.3).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Installer;

use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group csat
 */
class StaleCsatCleanupTest extends DbTestCase {

	private function ticket( string $status, ?int $rating = 4, string $type = 'helpdesk_ticket' ): int {
		$id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => $type,
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-csat-cleanup',
				)
			)
		);
		update_post_meta( $id, '_ticket_status', $status );
		if ( null !== $rating ) {
			update_post_meta( $id, '_ticket_csat', $rating );
		}
		return $id;
	}

	private function rows( int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_ticket_csat'", $id ) );
	}

	public function test_cleanup_removes_a_rating_from_an_open_ticket(): void {
		$open = $this->ticket( 'Open' );
		$this->assertTrue( swh_cleanup_stale_csat() );
		$this->assertSame( 0, $this->rows( $open ) );
		$this->assertSame( '', (string) get_post_meta( $open, '_ticket_csat', true ), 'The meta cache agrees.' );
		$this->assertSame( 'Open', get_post_meta( $open, '_ticket_status', true ) );
	}

	public function test_cleanup_keeps_the_rating_of_a_closed_ticket(): void {
		$closed = $this->ticket( 'Closed', 5 );
		$other  = $this->ticket( 'Open', 3, 'post' );
		$this->assertTrue( swh_cleanup_stale_csat() );
		$this->assertSame( 1, $this->rows( $closed ) );
		$this->assertSame( 1, $this->rows( $other ), 'Another post type is never touched.' );
	}

	public function test_cleanup_respects_a_renamed_closed_status(): void {
		swh_set_option( 'general', 'closed_status', 'Done' );
		$done   = $this->ticket( 'Done', 5 );
		$legacy = $this->ticket( 'Closed', 2 );
		$this->assertTrue( swh_cleanup_stale_csat() );
		$this->assertSame( 1, $this->rows( $done ), 'The renamed closed status keeps its rating.' );
		$this->assertSame( 0, $this->rows( $legacy ), 'The old label is no longer closed.' );
	}

	public function test_cleanup_runs_in_batches_and_sets_the_flag_only_when_done(): void {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->ticket( 'Open' );
		}
		$this->assertFalse( swh_cleanup_stale_csat( 2 ), 'A full batch means more may remain.' );
		$this->assertSame( 3, array_sum( array_map( fn( $id ) => $this->rows( $id ), $ids ) ) );
		$this->assertFalse( swh_cleanup_stale_csat( 2 ) );
		$this->assertTrue( swh_cleanup_stale_csat( 2 ), 'A short batch ends the clean-up.' );
		$this->assertSame( 0, array_sum( array_map( fn( $id ) => $this->rows( $id ), $ids ) ) );

		// Through the upgrade routine: the flag appears only after a finished run.
		delete_option( 'swh_csat_cleanup_v1' );
		$this->ticket( 'Open' );
		swh_run_upgrade_routine();
		$this->assertSame( '1', get_option( 'swh_csat_cleanup_v1' ) );
	}

	public function test_a_database_error_leaves_the_flag_unset(): void {
		delete_option( 'swh_csat_cleanup_v1' );
		$open = $this->ticket( 'Open' );
		$fail = static fn( $query ) => str_contains( (string) $query, "c.meta_key = '_ticket_csat'" ) ? 'SELECT nope FROM swh_missing_table' : $query;
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail, PHP_INT_MAX );
		$log = tempnam( sys_get_temp_dir(), 'swh' );
		$old = ini_set( 'error_log', (string) $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Keeps the expected log line out of the test output.
		try {
			swh_run_upgrade_routine();
		} finally {
			remove_filter( 'query', $fail, PHP_INT_MAX );
			$wpdb->suppress_errors( $quiet );
			ini_set( 'error_log', (string) $old ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}
		$logged = (string) file_get_contents( (string) $log );
		unlink( (string) $log );
		$this->assertFalse( get_option( 'swh_csat_cleanup_v1' ) );
		$this->assertSame( 1, $this->rows( $open ), 'Nothing was deleted.' );
		$this->assertStringContainsString( 'satisfaction ratings failed', $logged );
		$this->assertStringNotContainsString( (string) $open, $logged );
	}

	public function test_the_flag_stops_a_second_run(): void {
		delete_option( 'swh_csat_cleanup_v1' );
		swh_run_upgrade_routine();
		$this->assertSame( '1', get_option( 'swh_csat_cleanup_v1' ) );
		$open = $this->ticket( 'Open' );
		swh_run_upgrade_routine();
		$this->assertSame( 1, $this->rows( $open ), 'The flag stops a second run.' );
	}
}
