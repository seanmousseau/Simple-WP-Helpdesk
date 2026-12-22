<?php
/**
 * The inbox views against a real database: every configured open status is listed (#678).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Rest;

/**
 * @group integration
 */
final class InboxViewsTest extends \WP_UnitTestCase {

	private int $me = 0;

	public function set_up(): void {
		parent::set_up();
		$this->me = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->me );
		do_action( 'rest_api_init', rest_get_server() );
	}

	private function ticket( string $status, int $assignee = 0 ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'helpdesk_ticket',
				'post_status' => 'publish',
				'post_title'  => 'CLAUDE-TEST- ' . $status,
			)
		);
		update_post_meta( $id, '_ticket_status', $status );
		update_post_meta( $id, '_ticket_priority', 'High' );
		update_post_meta( $id, '_swh_last_activity_at', time() );
		if ( $assignee ) {
			update_post_meta( $id, '_ticket_assigned_to', (string) $assignee );
		}
		return $id;
	}

	/** @return int[] Ticket IDs of the view, sorted. */
	private function view( string $view ): array {
		$req = new \WP_REST_Request( 'GET', '/swh-admin/v1/tickets' );
		$req->set_param( 'view', $view );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status() );
		$ids = array_column( $res->get_data()['tickets'], 'id' );
		sort( $ids );
		return $ids;
	}

	public function test_unassigned_and_high_priority_list_every_open_status(): void {
		$open = array( $this->ticket( 'Open' ), $this->ticket( 'In Progress' ) );
		$this->ticket( 'Resolved' );
		$this->ticket( 'Closed' );

		$this->assertSame( $open, $this->view( 'unassigned' ), 'unassigned' );
		$this->assertSame( $open, $this->view( 'high_priority' ), 'high_priority' );
	}

	public function test_my_open_lists_every_open_status(): void {
		$mine = array( $this->ticket( 'Open', $this->me ), $this->ticket( 'In Progress', $this->me ) );
		$this->ticket( 'Resolved', $this->me );
		$this->ticket( 'Closed', $this->me );
		$this->ticket( 'Open', self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( $mine, $this->view( 'my_open' ) );
	}

	public function test_renamed_statuses_are_listed(): void {
		swh_set_option( 'general', 'ticket_statuses', 'New, Working, Done, Closed' );
		swh_set_option( 'general', 'resolved_status', 'Done' );
		$open = array( $this->ticket( 'New' ), $this->ticket( 'Working' ) );
		$this->ticket( 'Done' );
		$this->ticket( 'Closed' );

		$this->assertSame( $open, $this->view( 'unassigned' ) );
	}

	public function test_the_reports_open_figure_excludes_what_the_inbox_excludes(): void {
		if ( ! function_exists( 'swh_report_kpi_data_query' ) ) {
			require_once SWH_PLUGIN_DIR . 'admin/class-reporting.php';
		}
		if ( ! function_exists( 'swh_enqueue_reporting_assets' ) ) {
			require_once SWH_PLUGIN_DIR . 'admin/class-reporting-ui.php';
		}
		swh_set_option( 'general', 'ticket_statuses', 'New, Working, Done, Archived' );
		swh_set_option( 'general', 'resolved_status', 'Done' );
		swh_set_option( 'general', 'closed_status', 'Archived' );
		$open = array( $this->ticket( 'New' ), $this->ticket( 'Working' ) );
		$this->ticket( 'Done' );
		$this->ticket( 'Archived' );

		$this->assertSame( $open, $this->view( 'unassigned' ) );

		// A range wide enough to hold every ticket made here.
		$kpi = swh_report_kpi_data_query( gmdate( 'Y-m-d', time() - WEEK_IN_SECONDS ), gmdate( 'Y-m-d', time() + WEEK_IN_SECONDS ) );
		$this->assertSame( count( $open ), $kpi['open'] );

		swh_enqueue_reporting_assets( 'helpdesk_ticket_page_swh-reports' );
		$data = (string) wp_scripts()->get_data( 'swh-reports', 'data' );
		$this->assertSame( 1, preg_match( '/var swhReports = (\{.*\});/', $data, $m ) );
		$this->assertSame( array( 'Done', 'Archived' ), json_decode( $m[1], true )['doneStatuses'] );
	}

	public function test_a_status_view_takes_the_key_of_a_label(): void {
		$this->ticket( 'Open' );
		$working = $this->ticket( 'In Progress' );

		$this->assertSame( array( $working ), $this->view( 'status:in_progress' ) );
	}
}
