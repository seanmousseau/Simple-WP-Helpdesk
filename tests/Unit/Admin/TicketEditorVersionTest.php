<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Admin;

use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock;
use WP_Mock\Tools\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';

/**
 * The admin save moves the ticket version when a stored field changes, so a REST
 * client holding the old version gets a 409 (#565, review of #585).
 */
final class TicketEditorVersionTest extends TestCase {
	use ReplyPathHarness;

	/** Boot the in-memory WordPress with one ticket at version 5. */
	private function boot( array $meta = array() ): void {
		$this->load_reply_path_files();
		WP_Mock::userFunction( 'add_shortcode', array( 'return' => null ) );
		require_once SWH_PLUGIN_DIR . 'admin/class-ticket-editor.php';
		$this->fake_wordpress(
			array(
				80 => $meta + array(
					'_ticket_status'   => 'Open',
					'_ticket_priority' => 'Medium',
					'_ticket_uid'      => 'TKT-0080',
					'_ticket_email'    => 'cleo@example.com',
					'_ticket_name'     => 'Cleo',
					'_swh_version'     => 5,
				),
			)
		);
		WP_Mock::userFunction( 'is_email', array( 'return' => fn( $v ) => false !== strpos( (string) $v, '@' ) ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'add_filter', array( 'return' => true ) );
		$_FILES = array();
	}

	/** @param array<string,string> $post Editor fields. */
	private function admin_save( array $post ): void {
		$_POST = $post + array( 'swh_ticket_nonce' => 'n' );
		$obj   = new \WP_Post( array( 'ID' => 80, 'post_type' => 'helpdesk_ticket', 'post_title' => 'Subject', 'post_status' => 'publish' ) );
		swh_save_ticket_data( 80, $obj, true );
	}

	public function test_priority_change_bumps_version_once(): void {
		$this->boot();

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'High' ) );

		$this->assertSame( 'High', $this->post_meta[80]['_ticket_priority'] );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
		$this->assertSame( 6, $this->post_meta[80]['_swh_version'] );
	}

	/** The requester and CC call is covered too. */
	public function test_requester_change_bumps_version_once(): void {
		$this->boot();

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'ticket_client_email' => 'new@example.com' ) );

		$this->assertSame( 'new@example.com', $this->post_meta[80]['_ticket_email'] );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	public function test_cc_change_bumps_version_once(): void {
		$this->boot();

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'ticket_cc_emails' => 'a@example.com' ) );

		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	/** Status, priority and requester in one save raise the version once, not once per call. */
	public function test_several_changes_bump_once(): void {
		$this->boot();

		$this->admin_save( array( 'ticket_status' => 'Closed', 'ticket_priority' => 'High', 'ticket_client_name' => 'Cleo B', 'ticket_cc_emails' => 'a@example.com' ) );

		$this->assertSame( 1, $this->version_bumps( 80 ) );
		$this->assertSame( 6, $this->post_meta[80]['_swh_version'] );
	}

	/** A status-only save keeps the one bump swh_set_ticket_status() makes. */
	public function test_status_only_change_bumps_once(): void {
		$this->boot();

		$this->admin_save( array( 'ticket_status' => 'Closed', 'ticket_priority' => 'Medium' ) );

		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	/** A save that posts the stored values changes nothing, so the version stays. */
	public function test_save_without_changes_keeps_version(): void {
		$this->boot();

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'ticket_client_name' => 'Cleo', 'ticket_client_email' => 'cleo@example.com' ) );

		$this->assertSame( 0, $this->version_bumps( 80 ) );
		$this->assertSame( 5, $this->post_meta[80]['_swh_version'] );
	}
}
