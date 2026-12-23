<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest;

use SWH\Rest\TicketController;
use SWH\Tests\Support\ReplyPathHarness;
use SWH\Tests\Support\PlainTicketWrites;
use WP_Mock;
use WP_REST_Request;
use WP_REST_Response;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/PlainTicketWrites.php';

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';

final class TicketControllerTest extends TestCase {
	use ReplyPathHarness;
	use PlainTicketWrites;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->use_plain_ticket_writes();
		$this->load_reply_path_files();
	}
	protected function tearDown(): void { WP_Mock::tearDown(); }

	public function test_register_routes_registers_3_routes(): void {
		$calls = array();
		WP_Mock::userFunction( 'register_rest_route', [
			'return' => function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
				return true;
			},
		] );
		( new TicketController() )->register_routes();
		$this->assertCount( 3, $calls );
	}

	public function test_get_item_returns_full_payload(): void {
		WP_Mock::userFunction( 'current_user_can', [ 'return' => true ] );
		WP_Mock::userFunction( 'get_post', [
			'args'   => [ 42 ],
			'return' => (object) [
				'ID' => 42, 'post_title' => 'PDF download broken',
				'post_content' => 'Blank file on click',
				'post_date_gmt' => '2026-05-22 10:00:00',
				'post_type' => 'helpdesk_ticket',
			],
		] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_ticket_status', true ],   'return' => 'in_progress' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_ticket_priority', true ], 'return' => 'high' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_ticket_assigned_to', true ], 'return' => '3' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_swh_unread', true ], 'return' => '' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_ticket_email', true ],    'return' => 'bob@example.com' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_swh_version', true ],     'return' => '4' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_ticket_attachments', true ], 'return' => array() ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_swh_attachment_orignames', true ], 'return' => array() ] );
		WP_Mock::userFunction( 'get_comments', [ 'return' => array() ] );
		WP_Mock::userFunction( 'wp_get_post_terms', [ 'return' => array() ] );

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );

		$response = ( new TicketController() )->get_item( $req );
		$data     = $response->get_data();

		$this->assertSame( 42, $data['id'] );
		$this->assertSame( 4, $data['version'] );
		$this->assertSame( 'in_progress', $data['status'] );
		$this->assertArrayHasKey( 'thread', $data );
		$this->assertArrayHasKey( 'meta', $data );
	}

	public function test_update_item_409_on_version_mismatch(): void {
		$this->fake_ticket_claims( 0 );
		WP_Mock::userFunction( 'current_user_can', [ 'return' => true ] );
		WP_Mock::userFunction( 'get_post', [
			'args'   => [ 42 ],
			'return' => (object) [ 'ID' => 42, 'post_type' => 'helpdesk_ticket', 'post_title' => '', 'post_content' => '', 'post_date_gmt' => '' ],
		] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_swh_version', true ], 'return' => '5' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'return' => '' ] );
		WP_Mock::userFunction( 'get_comments', [ 'return' => array() ] );
		WP_Mock::userFunction( 'wp_get_post_terms', [ 'return' => array() ] );

		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 4 );
		$req->set_param( 'patch', array( 'status' => 'resolved' ) );

		$response = ( new TicketController() )->update_item( $req );
		$this->assertSame( 409, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'version_conflict', $data['error'] );
		$this->assertSame( 5, $data['current']['version'] );
	}

	public function test_update_item_200_on_version_match(): void {
		$this->fake_ticket_claims( 1 );
		WP_Mock::userFunction( 'current_user_can', [ 'return' => true ] );
		WP_Mock::userFunction( 'get_post', [
			'args'   => [ 42 ],
			'return' => (object) [ 'ID' => 42, 'post_type' => 'helpdesk_ticket', 'post_title' => '', 'post_content' => '', 'post_date_gmt' => '' ],
		] );
		WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, '_swh_version', true ], 'return' => '5' ] );
		WP_Mock::userFunction( 'get_post_meta', [ 'return' => '' ] );
		WP_Mock::userFunction( 'get_comments', [ 'return' => array() ] );
		WP_Mock::userFunction( 'wp_get_post_terms', [ 'return' => array() ] );
		// swh_set_ticket_status is a plugin function; allow it to be called
		// (it may or may not be interceptable depending on load order).
		WP_Mock::userFunction( 'swh_set_ticket_status', [ 'return' => null ] );
		// v4.1.0 Phase 3: PATCH path routes through swh_update_ticket_fields().
		WP_Mock::userFunction( 'swh_update_ticket_fields', [ 'return' => [ 'ok' => true, 'errors' => [], 'applied' => [ 'status' ] ] ] );
		WP_Mock::userFunction( 'get_current_user_id', [ 'return' => 1 ] );
		WP_Mock::userFunction( 'update_post_meta', [ 'return' => true ] );

		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'status' => 'resolved' ) );

		$response = ( new TicketController() )->update_item( $req );
		$this->assertSame( 200, $response->get_status() );
	}

	/** The version is claimed in one SQL statement: this database changes $rows rows, and the row exists. */
	private function fake_ticket_claims( int $rows ): void {
		$this->saved_wpdb ??= array( $GLOBALS['wpdb'] ?? null );
		$GLOBALS['wpdb']    = new \SWH\Tests\Support\VersionWpdb( fn(): int => $rows );
		\SWH\Concurrency\TicketVersion::forget_claims();
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $tag, $args ) => $args[0] ) );
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		// The patch is validated against the configured statuses before the version is claimed.
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $default = false ) => 'swh_ticket_statuses' === $key ? 'Open, Resolved, Closed' : $default ) );
	}

	// ── POST /tickets/{id}/reply ─────────────────────────────────────────────

	/** Fake ticket 42 (open, version 5) with a client email. */
	private function fake_ticket(): void {
		$this->fake_wordpress(
			array(
				42 => array(
					'_ticket_status'   => 'Open',
					'_ticket_email'    => 'client@example.com',
					'_ticket_name'     => 'Cleo',
					'_ticket_priority' => 'Medium',
					'_swh_version'     => 5,
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $params Overrides for the request parameters.
	 * @param array<string, mixed> $files  Uploaded files.
	 */
	private function send_reply( array $params, array $files = array() ): WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/swh-admin/v1/tickets/42/reply' );
		foreach ( array_merge( array( 'id' => 42, 'expected_version' => 5, 'body' => '' ), $params ) as $key => $value ) {
			$req->set_param( $key, $value );
		}
		$req->set_file_params( $files );
		return ( new TicketController() )->create_reply( $req );
	}

	public function test_drawer_reply_fires_ticket_replied_once(): void {
		$this->fake_ticket();
		$response = $this->send_reply( array( 'body' => 'Looking into it' ), array( 'attachments' => $this->one_file() ) );

		$this->assertSame( 200, $response->get_status() );
		$replied = $this->events_of( 'replied' );
		$this->assertCount( 1, $replied );
		$this->assertTrue( $replied[0][2], 'Drawer replies are staff replies.' );
		$url = 'https://example.com/wp-content/uploads/swh-helpdesk/My-File.txt';
		$this->assertSame( array( $url ), $replied[0][3]['_attachments'] ?? null, 'Files are stored before the event.' );
		$this->assertSame( array( $url => 'My File.txt' ), $replied[0][3]['_swh_reply_orignames'] ?? null );

		$insert = $this->events_of( 'insert' )[0][2];
		$this->assertSame( 'Looking into it', $insert['comment_content'] );
		$this->assertSame( 7, $insert['user_id'] );
		$this->assertSame( 'Tech', $insert['comment_author'] );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
		$this->assertArrayNotHasKey( '_swh_unread', $this->post_meta[42] );
		$this->assertIsInt( $this->post_meta[42]['_ticket_first_response_at'] ?? null, 'Drawer replies count as a first response.' );
		$this->assertSame( array( 'client@example.com swh_em_user_reply_sub' ), $this->mails() );
		$this->assertStringNotContainsString( 'swh_file=', $this->events_of( 'mail' )[0][3], 'The drawer email has never linked files.' );
	}

	/** One winner for two replies sent with the same version; the loser stores nothing. */
	public function test_two_drawer_replies_with_the_same_expected_version_one_gets_409(): void {
		$this->fake_ticket();
		$GLOBALS['wpdb']->before_query = function (): void {
			$this->assertSame( 200, $this->send_reply( array( 'body' => 'First' ) )->get_status() );
			\SWH\Concurrency\TicketVersion::forget_claims();
		};

		$response = $this->send_reply( array( 'body' => 'Second' ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertCount( 1, $this->events_of( 'insert' ), 'Only the winner stored a reply.' );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	/** A claimed reply raises the version once: the reply helper does not bump again. */
	public function test_a_claimed_reply_with_resolve_raises_the_version_once(): void {
		$this->fake_ticket();
		$this->send_reply( array( 'body' => 'Fixed', 'mark_resolved' => true ) );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
		$this->assertSame( 6, $this->post_meta[42]['_swh_version'] );
	}

	public function test_a_database_error_while_claiming_a_reply_is_a_500_and_stores_nothing(): void {
		$this->fake_ticket();
		$GLOBALS['wpdb']->fails = true;
		$prev_log               = ini_set( 'error_log', '/dev/null' );

		$response = $this->send_reply( array( 'body' => 'Hello' ) );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( array(), $this->events_of( 'insert' ) );
	}

	public function test_drawer_resolve_stores_configured_label_and_resolved_timestamp(): void {
		$this->fake_ticket();
		$response = $this->send_reply( array( 'body' => 'Fixed', 'mark_resolved' => true ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Resolved', $this->post_meta[42]['_ticket_status'] );
		$this->assertIsInt( $this->post_meta[42]['_resolved_timestamp'] ?? null, 'Auto-close needs the timestamp.' );
		$this->assertLessThan( $this->position( 'post_meta', '_ticket_status' ), $this->position( 'insert' ), 'The reply is inserted before the status changes.' );
		$this->assertSame( array( 'client@example.com swh_em_user_resolved_sub' ), $this->mails() );
		$this->assertStringContainsString( 'status=Resolved;message=Fixed', $this->events_of( 'mail' )[0][3] );
	}

	public function test_drawer_resolve_with_empty_body_resolves_without_inserting_reply(): void {
		$this->fake_ticket();
		$response = $this->send_reply( array( 'body' => " \n", 'mark_resolved' => true ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Resolved', $this->post_meta[42]['_ticket_status'] );
		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
		$this->assertSame( array( 'client@example.com swh_em_user_resolved_sub' ), $this->mails() );
	}

	public function test_drawer_empty_reply_without_resolve_returns_400(): void {
		$this->fake_ticket();
		$response = $this->send_reply( array( 'body' => " \n" ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'empty_reply', $response->get_data()['error'] );
		$this->assertSame( array(), $this->events, 'Nothing may be written or sent.' );
	}

	public function test_send_reply_over_the_limit_is_400_reply_too_long_and_does_not_claim_a_version(): void {
		$this->fake_ticket();
		$response = $this->send_reply( array( 'body' => str_repeat( 'a', 65536 ) ), array( 'attachments' => $this->one_file() ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'reply_too_long', $response->get_data()['error'] );
		$this->assertStringContainsString( '64 KB', $response->get_data()['message'] );
		$this->assertSame( 0, $this->version_bumps( 42 ), 'A refused reply must not claim the version (invariant #18).' );
		$this->assertSame( 5, $this->post_meta[42]['_swh_version'] );
		$this->assertSame( array(), $this->events, 'Nothing may be uploaded, written or sent.' );
	}

	public function test_drawer_file_without_text_is_accepted(): void {
		$this->fake_ticket();
		$response = $this->send_reply( array(), array( 'attachments' => $this->one_file() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $this->events_of( 'replied' ) );
	}

	public function test_drawer_internal_note_sends_no_email(): void {
		$this->fake_ticket();
		$response = $this->send_reply( array( 'body' => 'Staff only', 'internal' => true ) );

		$this->assertSame( 200, $response->get_status() );
		$replied = $this->events_of( 'replied' );
		$this->assertCount( 1, $replied );
		$this->assertSame( array( '_is_internal_note' => '1' ), $replied[0][3] );
		$this->assertSame( array(), $this->mails() );
		$this->assertArrayNotHasKey( '_ticket_first_response_at', $this->post_meta[42] );
	}

	public function test_drawer_insert_failure_returns_500_and_changes_nothing(): void {
		$this->fake_ticket();
		$this->insert_fails = true;
		$response           = $this->send_reply( array( 'body' => 'Fixed', 'mark_resolved' => true ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'comment_insert_failed', $response->get_data()['error'] );
		$this->assertSame( array( array( 'post_meta', 42, '_swh_version', 6 ) ), $this->events, 'Only the version claim: no status change, event or email.' );
	}

	public function test_drawer_reply_that_fails_to_insert_deletes_this_requests_uploads_only(): void {
		$this->fake_ticket();
		$this->insert_fails = true;
		$response           = $this->send_reply( array( 'body' => 'Fixed' ), array( 'attachments' => $this->one_file() ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( array( array( 'delete_file', 'My-File.txt' ) ), $this->events_of( 'delete_file' ), 'Only the uploaded file goes.' );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
	}

	public function test_reply_saved_but_resolve_failed_answers_200_with_the_ticket_and_resolve_error(): void {
		$this->fake_ticket();
		$this->options['swh_resolved_status'] = 'Not a status';
		$response                             = $this->send_reply( array( 'body' => 'Fixed', 'mark_resolved' => true ), array( 'attachments' => $this->one_file() ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'resolve_failed', $data['resolve_error']['code'] );
		$this->assertNotSame( '', $data['resolve_error']['message'] );
		$this->assertArrayHasKey( 'id', $data, 'The normal ticket body is still returned.' );
		$this->assertSame( 'Open', $this->post_meta[42]['_ticket_status'] );
		$this->assertSame( array(), $this->events_of( 'delete_file' ), 'A saved reply keeps its uploads.' );
		// The reply is saved and public, so the client still hears about it and never gets the resolved mail.
		$this->assertSame( array( 'client@example.com swh_em_user_reply_sub' ), $this->mails() );
	}

	public function test_resolve_only_failure_without_a_reply_still_answers_500(): void {
		$this->fake_ticket();
		$this->options['swh_resolved_status'] = 'Not a status';
		$response                             = $this->send_reply( array( 'mark_resolved' => true ) );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'resolve_failed', $response->get_data()['error'] );
		$this->assertSame( array( array( 'post_meta', 42, '_swh_version', 6 ) ), $this->events, 'Only the version claim was written.' );
	}

	public function test_patch_answers_200_with_the_ticket_when_a_listener_throws_after_commit(): void {
		$this->fake_wordpress(
			array(
				42 => array(
					'_ticket_status' => 'Open',
					'_swh_version'   => 5,
				),
			)
		);
		$this->options['swh_ticket_statuses'] = 'Open, Closed';
		WP_Mock::userFunction( 'sanitize_key', array( 'return' => static fn( $v ) => strtolower( (string) $v ) ) );
		$this->on_plain_action = static function (): void {
			throw new \LogicException( 'listener failed' );
		};

		$req = new WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'expected_version', 5 );
		$req->set_param( 'patch', array( 'status' => 'Closed' ) );
		$response = ( new TicketController() )->update_item( $req );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 6, $response->get_data()['version'] );
		$this->assertSame( 'Closed', $this->post_meta[42]['_ticket_status'] );
	}
}
