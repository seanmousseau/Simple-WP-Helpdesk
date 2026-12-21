<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest;

use SWH\Rest\BulkController;
use SWH\Rest\TicketController;
use SWH\Tests\Support\PlainTicketWrites;
use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock;
use WP_REST_Request;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';
require_once dirname( __DIR__, 2 ) . '/Support/PlainTicketWrites.php';

/**
 * The inbox drawer PATCH and the bulk tag action raise the ticket version once per
 * request, and only when a stored value really changed (review of #585).
 */
final class DrawerPatchVersionTest extends TestCase {
	use ReplyPathHarness;
	use PlainTicketWrites;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->load_reply_path_files();
		$this->fake_wordpress(
			array(
				42 => array(
					'_ticket_status'   => 'Open',
					'_ticket_priority' => 'Medium',
					'_ticket_email'    => 'client@example.com',
					'_swh_version'     => 5,
				),
			)
		);
		$this->options['swh_ticket_statuses']   = 'Open, In Progress, Resolved, Closed';
		$this->options['swh_ticket_priorities'] = 'Low, Medium, High, Urgent';
		WP_Mock::userFunction( 'sanitize_key', array( 'return' => fn( $v ) => strtolower( (string) $v ) ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** @param array<string,mixed> $patch Drawer patch. */
	private function patch( array $patch ): \WP_REST_Response {
		$req = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', $this->post_meta[42]['_swh_version'] );
		$req->set_param( 'patch', $patch );
		$response = ( new TicketController() )->update_item( $req );
		$this->assertSame( 200, $response->get_status(), 'A version conflict would hide what this test checks.' );
		return $response;
	}

	public function test_priority_change_bumps_once(): void {
		$this->patch( array( 'priority' => 'High' ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	/** The drawer always sends a version, so the patch is a claim: one raise, even for the value already stored. */
	public function test_same_priority_with_a_version_still_claims_once(): void {
		$this->patch( array( 'priority' => 'Medium' ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	public function test_tags_change_bumps_once(): void {
		$this->patch( array( 'tags' => array( 'Billing' ) ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	public function test_priority_and_tags_in_one_patch_bump_once(): void {
		$this->patch( array( 'priority' => 'High', 'tags' => array( 'Billing' ) ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	public function test_status_and_tags_in_one_patch_bump_once(): void {
		$this->patch( array( 'status' => 'Closed', 'tags' => array( 'Billing' ) ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	public function test_mark_read_alone_does_not_bump(): void {
		$this->patch( array( 'mark_read' => true ) );
		$this->assertSame( 0, $this->version_bumps( 42 ) );
	}

	public function test_response_carries_the_current_version(): void {
		$data = $this->patch( array( 'priority' => 'High' ) )->get_data();
		$this->assertSame( 6, $data['version'] );
	}

	public function test_two_drawer_patches_with_the_same_expected_version_one_gets_409(): void {
		$GLOBALS['wpdb']->before_query = function (): void {
			$this->as_another_request( fn() => $this->patch( array( 'priority' => 'Low' ) ) ); // The other request wins version 5.
		};
		$req = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'priority' => 'High' ) );

		$response = ( new TicketController() )->update_item( $req );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'version_conflict', $response->get_data()['error'] );
		$this->assertSame( 'Low', $this->post_meta[42]['_ticket_priority'] );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	public function test_a_refused_drawer_patch_never_moves_the_version(): void {
		$req = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'priority' => 'Nope' ) );

		$response = ( new TicketController() )->update_item( $req );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNotSame( '', (string) ( $response->get_data()['message'] ?? '' ), 'The inbox shows this message.' );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
		$this->assertSame( 5, $this->post_meta[42]['_swh_version'] );
		$this->patch( array( 'priority' => 'High' ) ); // The next, valid writer still wins version 5.
		$this->assertSame( 6, $this->post_meta[42]['_swh_version'] );
	}

	public function test_a_database_error_while_claiming_is_a_500_not_a_409(): void {
		$GLOBALS['wpdb']->fails = true;
		$req                    = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'priority' => 'High' ) );
		$prev_log = ini_set( 'error_log', '/dev/null' );

		$response = ( new TicketController() )->update_item( $req );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'Medium', $this->post_meta[42]['_ticket_priority'] );
	}

	public function test_a_mark_read_only_patch_with_a_database_error_reading_the_version_is_a_500(): void {
		$GLOBALS['wpdb']->fails = true;
		$req                    = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'mark_read' => true ) );
		$prev_log = ini_set( 'error_log', '/dev/null' );

		$response = ( new TicketController() )->update_item( $req );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'version_unavailable', $response->get_data()['error'] );
	}

	/** A write that throws still ends the claim: the next unversioned write to the ticket raises the version again. */
	public function test_the_claim_is_released_after_a_drawer_patch_even_when_the_write_throws(): void {
		$this->set_terms_throws = new \LogicException( 'terms failed' );
		$req                    = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'tags' => array( 'Billing' ) ) );

		try {
			( new TicketController() )->update_item( $req );
			$this->fail( 'The exception reaches the caller.' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'terms failed', $e->getMessage() );
		}

		$this->assertFalse( \SWH\Concurrency\TicketVersion::claimed( 42 ), 'run() released the claim.' );
		$raised = $this->post_meta[42]['_swh_version'];
		swh_set_ticket_status( 42, 'Closed' );
		$this->assertSame( $raised + 1, $this->post_meta[42]['_swh_version'], 'A later write bumps again.' );
	}

	/** The reply path keeps its own claim and release (it cannot run inside the transaction). */
	public function test_the_claim_is_released_after_a_drawer_reply(): void {
		$req = new WP_REST_Request( 'POST', '/swh-admin/v1/tickets/42/reply' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'body', 'We are looking into it.' );

		$response = ( new TicketController() )->create_reply( $req );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( \SWH\Concurrency\TicketVersion::claimed( 42 ) );
		$raised = $this->post_meta[42]['_swh_version'];
		swh_set_ticket_status( 42, 'Closed' );
		$this->assertSame( $raised + 1, $this->post_meta[42]['_swh_version'], 'A later write bumps again.' );
	}

	private function bulk_tag( array $tags, bool $append = false ): void {
		$req = new WP_REST_Request( 'POST', '/swh/v1/bulk-action' );
		$req->set_param( 'action', 'tag' );
		$req->set_param( 'params', array( 'tags' => $tags, 'append' => $append ) );
		$req->set_param( 'ticket_ids', array( 42 ) );
		$req->set_param( 'version_map', array( 42 => $this->post_meta[42]['_swh_version'] ) );
		( new BulkController() )->bulk_action( $req );
	}

	public function test_bulk_tag_claims_and_bumps_once(): void {
		$this->bulk_tag( array( 'Billing' ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}
}
