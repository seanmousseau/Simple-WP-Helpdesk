<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest;

use SWH\Rest\BulkController;
use SWH\Rest\TicketController;
use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock;
use WP_REST_Request;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';

/**
 * The inbox drawer PATCH and the bulk tag action raise the ticket version once per
 * request, and only when a stored value really changed (review of #585).
 */
final class DrawerPatchVersionTest extends TestCase {
	use ReplyPathHarness;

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
	private function patch( array $patch ): void {
		$req = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', $patch );
		( new TicketController() )->update_item( $req );
	}

	public function test_priority_change_bumps_once(): void {
		$this->patch( array( 'priority' => 'High' ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	public function test_same_priority_does_not_bump(): void {
		$this->patch( array( 'priority' => 'Medium' ) );
		$this->assertSame( 0, $this->version_bumps( 42 ) );
	}

	public function test_tags_change_bumps_once_and_same_tags_do_not(): void {
		$this->patch( array( 'tags' => array( 'Billing' ) ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );

		$this->patch( array( 'tags' => array( 'Billing' ) ) );
		$this->assertSame( 1, $this->version_bumps( 42 ), 'The same tags again change nothing.' );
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
		$req = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'priority' => 'High' ) );
		$data = ( new TicketController() )->update_item( $req )->get_data();
		$this->assertSame( 6, $data['version'] );
	}

	private function bulk_tag( array $tags, bool $append = false ): void {
		$req = new WP_REST_Request( 'POST', '/swh/v1/bulk-action' );
		$req->set_param( 'action', 'tag' );
		$req->set_param( 'params', array( 'tags' => $tags, 'append' => $append ) );
		$req->set_param( 'ticket_ids', array( 42 ) );
		$req->set_param( 'version_map', array( 42 => $this->post_meta[42]['_swh_version'] ) );
		( new BulkController() )->bulk_action( $req );
	}

	public function test_bulk_tag_bumps_only_when_the_tags_changed(): void {
		$this->bulk_tag( array( 'Billing' ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );

		$this->bulk_tag( array( 'Billing' ) );
		$this->assertSame( 1, $this->version_bumps( 42 ), 'The same tags again change nothing.' );
	}
}
