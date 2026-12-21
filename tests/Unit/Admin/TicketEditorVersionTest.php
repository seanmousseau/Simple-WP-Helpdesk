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
		$_FILES = array();
	}

	/**
	 * One editor save, in core's order: the before-update hook, core's own writes,
	 * the plugin's save handler, then the late version hook.
	 *
	 * @param array<string,string> $post  Editor fields.
	 * @param callable|null        $core  What core writes before save_post (title, content, terms).
	 * @param bool                 $nonce Whether the plugin's nonce is posted (false for Quick Edit).
	 */
	private function admin_save( array $post, ?callable $core = null, bool $nonce = true ): void {
		$_POST = $post + array( 'post_ID' => '80' );
		if ( $nonce ) {
			$_POST['swh_ticket_nonce'] = 'n';
		}
		swh_capture_ticket_before_save( 80 );
		if ( null !== $core ) {
			$core();
		}
		$obj = new \WP_Post( array( 'ID' => 80, 'post_type' => 'helpdesk_ticket', 'post_title' => 'Subject', 'post_status' => 'publish' ) );
		swh_save_ticket_data( 80, $obj, true );
		swh_finish_ticket_save( 80 );
	}

	public function tearDown(): void {
		unset( $GLOBALS['swh_ticket_save_state'] );
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	public function test_title_change_bumps_version_once(): void {
		$this->boot();
		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium' ), function (): void {
			$this->inserted[80] = array( 'post_title' => 'A new subject' );
		} );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	public function test_content_change_bumps_version_once(): void {
		$this->boot();
		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium' ), function (): void {
			$this->inserted[80] = array( 'post_content' => 'New description' );
		} );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	public function test_category_change_bumps_version_once(): void {
		$this->boot();
		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium' ), function (): void {
			$this->terms[80] = array( 12 );
		} );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	/** Quick Edit posts no plugin nonce, so swh_save_ticket_data() returns early. */
	public function test_quick_edit_title_change_bumps_version_once(): void {
		$this->boot();
		$this->admin_save( array(), function (): void {
			$this->inserted[80] = array( 'post_title' => 'Renamed in Quick Edit' );
		}, false );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	/** Bulk Edit in the ticket list sends `bulk_edit` and `post[]`, but no `post_ID`. */
	public function test_bulk_edit_bumps_only_the_tickets_it_changed(): void {
		$this->boot();
		$this->post_meta[81] = array( '_swh_version' => 3 ) + $this->post_meta[80];
		$this->terms[81]     = array( 12 );
		$_REQUEST            = array( 'bulk_edit' => 'Update', 'post' => array( '80', '81' ) );

		foreach ( array( 80, 81 ) as $id ) {
			swh_capture_ticket_before_save( $id );
			$this->terms[ $id ] = array( 12 );
			swh_finish_ticket_save( $id );
		}

		$this->assertSame( 1, $this->version_bumps( 80 ) );
		$this->assertSame( 0, $this->version_bumps( 81 ) );
	}

	public function test_bulk_edit_ignores_a_ticket_that_was_not_selected(): void {
		$this->boot();
		$_REQUEST = array( 'bulk_edit' => 'Update', 'post' => array( '81' ) );
		swh_capture_ticket_before_save( 80 );
		$this->inserted[80] = array( 'post_title' => 'Changed by other code' );
		swh_finish_ticket_save( 80 );
		$this->assertSame( 0, $this->version_bumps( 80 ) );
	}

	/** Another plugin saves the ticket again inside save_post: the first values still count. */
	public function test_nested_save_keeps_the_first_values(): void {
		$this->boot();
		$this->admin_save( array(), function (): void {
			$this->inserted[80] = array( 'post_title' => 'A new subject' );
			swh_capture_ticket_before_save( 80 );
			swh_finish_ticket_save( 80 );
		}, false );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	public function test_title_and_status_together_bump_once(): void {
		$this->boot();
		$this->admin_save( array( 'ticket_status' => 'Closed', 'ticket_priority' => 'Medium' ), function (): void {
			$this->inserted[80] = array( 'post_title' => 'Both' );
		} );
		$this->assertSame( 1, $this->version_bumps( 80 ) );
	}

	/** An internal note whose flag cannot be stored is gone, so staff are told after the redirect. */
	public function test_unsaved_internal_note_adds_an_error_to_the_redirect(): void {
		$this->boot();
		$this->comment_meta_fails = fn( string $key ): bool => '_is_internal_note' === $key;
		WP_Mock::expectFilterAdded( 'redirect_post_location', 'swh_add_note_failed_arg', 20 );

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'swh_tech_note_text' => 'Staff only' ) );

		$this->assertSame( 'https://x/edit?swh_note_failed=1', swh_add_note_failed_arg( 'https://x/edit' ) );
	}

	public function test_unsaved_public_reply_adds_an_error_to_the_redirect(): void {
		$this->boot();
		$this->insert_fails = true;
		WP_Mock::expectFilterAdded( 'redirect_post_location', 'swh_add_reply_failed_arg', 20 );

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'swh_tech_reply_text' => 'Hello' ) );

		$this->assertSame( 'https://x/edit?swh_reply_failed=1', swh_add_reply_failed_arg( 'https://x/edit' ) );
	}

	public function test_an_over_long_reply_redirects_with_swh_reply_failed_too_long(): void {
		$this->boot();
		WP_Mock::expectFilterAdded( 'redirect_post_location', 'swh_add_reply_too_long_arg', 20 );

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'swh_tech_reply_text' => str_repeat( 'a', 65536 ) ) );

		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->assertSame( 'https://x/edit?swh_reply_failed=too_long', swh_add_reply_too_long_arg( 'https://x/edit' ) );
	}

	public function test_an_over_long_note_redirects_with_swh_note_failed_too_long(): void {
		$this->boot();
		WP_Mock::expectFilterAdded( 'redirect_post_location', 'swh_add_note_too_long_arg', 20 );

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'swh_tech_note_text' => str_repeat( 'a', 65536 ) ) );

		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->assertSame( 'https://x/edit?swh_note_failed=too_long', swh_add_note_too_long_arg( 'https://x/edit' ) );
	}

	public function test_saved_internal_note_adds_nothing_to_the_redirect(): void {
		$this->boot();
		WP_Mock::expectFilterNotAdded( 'redirect_post_location', 'swh_add_note_failed_arg', 20, 1 );

		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium', 'swh_tech_note_text' => 'Staff only' ) );

		$this->addToAssertionCount( 1 );
	}

	public function test_first_save_of_an_auto_draft_is_not_an_edit(): void {
		$this->boot();
		$this->post_status[80] = 'auto-draft';
		$this->admin_save( array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium' ), function (): void {
			$this->inserted[80] = array( 'post_title' => 'Brand new' );
		} );
		$this->assertSame( 0, $this->version_bumps( 80 ) );
	}

	/** A REST PATCH or merge calls wp_update_post() without the editor's post_ID: nothing is captured. */
	public function test_update_outside_the_editor_is_not_captured(): void {
		$this->boot();
		$_POST = array();
		swh_capture_ticket_before_save( 80 );
		$this->inserted[80] = array( 'post_title' => 'Changed by REST' );
		swh_finish_ticket_save( 80 );
		$this->assertSame( 0, $this->version_bumps( 80 ) );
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
