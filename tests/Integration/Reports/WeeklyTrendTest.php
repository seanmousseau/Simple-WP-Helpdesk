<?php
/**
 * Weekly trend buckets count the first and last day of each week (#660).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Reports;

use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group reports
 */
class WeeklyTrendTest extends DbTestCase {

	private function ticket( string $created_gmt, ?string $closed_gmt = null ): void {
		global $wpdb;
		$id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'     => 'helpdesk_ticket',
					'post_status'   => 'publish',
					'post_title'    => 'CLAUDE-TEST-weekly-trend',
					'post_date'     => $created_gmt,
					'post_date_gmt' => $created_gmt,
				)
			)
		);
		if ( null !== $closed_gmt ) {
			$defs = swh_get_defaults();
			// Initial-create fixture, so the status is written directly.
			update_post_meta( $id, '_ticket_status', swh_get_option( 'general', 'closed_status', $defs['swh_closed_status'] ) );
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_modified'     => $closed_gmt,
					'post_modified_gmt' => $closed_gmt,
				),
				array( 'ID' => $id )
			);
			clean_post_cache( $id );
		}
	}

	public function test_tickets_on_the_first_and_last_day_of_a_week_are_counted(): void {
		// 2001-03-05 is a Monday; the week is far from any other fixture.
		$this->ticket( '2001-03-05 00:00:00' );
		$this->ticket( '2001-03-07 12:00:00' );
		$this->ticket( '2001-03-11 23:59:59', '2001-03-11 23:59:59' );

		$rows = array_column( swh_report_weekly_trend_query( '2001-03-05', '2001-03-11' ), null, 'week' );

		$this->assertSame( 3, $rows['2001-03-05']['opened'] );
		$this->assertSame( 1, $rows['2001-03-05']['closed'] );
	}
}
