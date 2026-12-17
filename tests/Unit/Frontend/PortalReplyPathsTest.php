<?php
/**
 * Runs the six portal reply paths (close, reopen, reply; classic POST-back and
 * v2 admin-post) end to end against the real reply helper.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\ReplyPathHarness;
use SWH\Tests\Support\RequestEnded;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';

final class PortalReplyPathsTest extends TestCase {
	use ReplyPathHarness;

	private const TICKET   = 42;
	private const FILE_URL = 'https://example.com/wp-content/uploads/swh-helpdesk/My-File.txt';

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->load_reply_path_files();
		require_once SWH_PLUGIN_DIR . 'frontend/class-portal.php';
		$this->fake_wordpress(
			array(
				self::TICKET => array(
					'_ticket_token'       => 'tok',
					'_ticket_url'         => 'https://example.com/portal/',
					'_ticket_status'      => 'Resolved',
					'_ticket_priority'    => 'Medium',
					'_ticket_email'       => 'client@example.com',
					'_ticket_name'        => 'Cleo',
					'_resolved_timestamp' => 123,
					'_swh_version'        => 5,
				),
			)
		);
		foreach ( array( 'esc_html', 'esc_attr', 'esc_url' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ) ) );
		}
		foreach ( array( 'wp_enqueue_style', 'wp_enqueue_script', 'wp_nonce_field' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => null ) );
		}
		WP_Mock::userFunction( 'wp_create_nonce', array( 'return' => 'n' ) );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$_GET                   = array();
		$_POST                  = array();
		$_FILES                 = array();
	}

	protected function tearDown(): void {
		$_GET   = array();
		$_POST  = array();
		$_FILES = array();
		unset( $_SERVER['HTTP_ACCEPT'] );
		WP_Mock::tearDown();
	}

	/** @param array<string, string> $fields */
	private function classic( array $fields ): string {
		$_GET  = array( 'swh_ticket' => (string) self::TICKET, 'token' => 'tok' );
		$_POST = $fields;
		ob_start();
		try {
			swh_render_client_portal();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	private function v2( string $action, string $body = '' ): RequestEnded {
		$_POST = array(
			'ticket_id'              => (string) self::TICKET,
			'token'                  => 'tok',
			'swh_portal_reply_nonce' => 'n',
			'reply_body'             => $body,
		);
		try {
			( 'swh_handle_portal_v2_' . $action )();
		} catch ( RequestEnded $e ) {
			return $e;
		}
		$this->fail( 'The handler must end the request.' );
	}

	/** Run an action through either portal. */
	private function act( string $portal, string $action, string $body = '', bool $with_file = false ): void {
		if ( 'v2' === $portal ) {
			$_FILES = $with_file ? array( 'attachments' => $this->one_file() ) : array();
			$this->v2( $action, $body );
			return;
		}
		$map    = array(
			'close'  => array( 'swh_user_close_ticket_submit', 'swh_close_nonce', '', '' ),
			'reopen' => array( 'swh_user_reopen_submit', 'swh_reopen_nonce', 'ticket_reopen_text', 'swh_reopen_attachments' ),
			'reply'  => array( 'swh_user_reply_submit', 'swh_reply_nonce', 'ticket_reply_text', 'swh_user_reply_attachments' ),
		);
		$fields = array( $map[ $action ][0] => '1', $map[ $action ][1] => 'n' );
		if ( '' !== $map[ $action ][2] ) {
			$fields[ $map[ $action ][2] ] = $body;
		}
		$_FILES = $with_file ? array( $map[ $action ][3] => $this->one_file() ) : array();
		$this->classic( $fields );
	}

	/** @return array<string, array{string}> */
	public static function portals(): array {
		return array( 'classic' => array( 'classic' ), 'v2' => array( 'v2' ) );
	}

	/** @dataProvider portals */
	public function test_close_inserts_marker_without_unread_or_second_bump( string $portal ): void {
		$this->act( $portal, 'close' );

		$inserts = $this->events_of( 'insert' );
		$this->assertCount( 1, $inserts );
		$this->assertSame( 'TICKET CLOSED BY CLIENT', $inserts[0][2]['comment_content'] );
		$this->assertSame( 'Cleo', $inserts[0][2]['comment_author'] );
		$this->assertSame( 'client@example.com', $inserts[0][2]['comment_author_email'] );

		$replied = $this->events_of( 'replied' );
		$this->assertCount( 1, $replied );
		$this->assertFalse( $replied[0][2], 'Client actions are never staff replies.' );
		$this->assertSame( array( '_is_user_reply' => '1', '_swh_status_marker' => '1' ), $replied[0][3] );

		$this->assertSame( 1, $this->version_bumps( self::TICKET ), 'Only the status change bumps the version.' );
		$this->assertArrayNotHasKey( '_swh_unread', $this->post_meta[ self::TICKET ] );
		$this->assertSame( 'Closed', $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertArrayNotHasKey( '_resolved_timestamp', $this->post_meta[ self::TICKET ] );
		$this->assertLessThan( $this->position( 'insert' ), $this->position( 'post_meta', '_ticket_status' ) );
		$this->assertSame(
			array( 'admin@example.com swh_em_admin_closed_sub', 'client@example.com swh_em_user_closed_sub' ),
			$this->mails()
		);
	}

	/** @dataProvider portals */
	public function test_empty_reopen_inserts_marker_and_marks_unread( string $portal ): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Closed';
		$this->act( $portal, 'reopen' );

		$inserts = $this->events_of( 'insert' );
		$this->assertCount( 1, $inserts );
		$this->assertSame( 'TICKET RE-OPENED BY CLIENT', $inserts[0][2]['comment_content'] );
		$replied = $this->events_of( 'replied' );
		$this->assertCount( 1, $replied );
		$this->assertSame( '1', $replied[0][3]['_swh_status_marker'] ?? null );
		$this->assertSame( 1, $this->version_bumps( self::TICKET ), 'Only the status change bumps the version.' );
		$this->assertSame( '1', $this->post_meta[ self::TICKET ]['_swh_unread'] ?? null );
		$this->assertContains( array( 'delete_transient', 'swh_unread_count' ), $this->events );
		$this->assertSame( 'Open', $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertArrayNotHasKey( '_resolved_timestamp', $this->post_meta[ self::TICKET ] );
		$this->assertLessThan( $this->position( 'insert' ), $this->position( 'post_meta', '_ticket_status' ) );
		$this->assertSame(
			array( 'admin@example.com swh_em_admin_reopen_sub', 'client@example.com swh_em_user_reopen_sub' ),
			$this->mails()
		);
	}

	public function test_classic_reopen_with_text_and_file_is_a_real_reply(): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Closed';
		$this->act( 'classic', 'reopen', 'Tom & Jerry > all', true );

		$inserts = $this->events_of( 'insert' );
		$this->assertSame( "TICKET RE-OPENED: \nTom & Jerry > all", $inserts[0][2]['comment_content'] );
		$replied = $this->events_of( 'replied' );
		$this->assertCount( 1, $replied );
		$this->assertArrayNotHasKey( '_swh_status_marker', $replied[0][3] );
		$this->assertSame( array( self::FILE_URL ), $replied[0][3]['_attachments'] ?? null );
		$mail = $this->events_of( 'mail' )[0];
		$this->assertSame( 'swh_em_admin_reopen_sub', $mail[2] );
		$this->assertStringContainsString( 'message=Tom & Jerry > all', $mail[3] );
		$this->assertStringContainsString( 'swh_file=My-File.txt', $mail[3] );
	}

	public function test_classic_reopen_with_file_only_keeps_its_prefix(): void {
		$this->act( 'classic', 'reopen', '', true );
		$this->assertSame( 'TICKET RE-OPENED: Attached file(s)', $this->events_of( 'insert' )[0][2]['comment_content'] );
		$this->assertArrayNotHasKey( '_swh_status_marker', $this->events_of( 'replied' )[0][3] );
	}

	/** @dataProvider portals */
	public function test_reply_with_attachment_stores_everything_before_the_event( string $portal ): void {
		$this->act( $portal, 'reply', "Tom & Jerry > all\nline two", true );

		$inserts = $this->events_of( 'insert' );
		$this->assertCount( 1, $inserts );
		$this->assertSame( "Tom & Jerry > all\nline two", $inserts[0][2]['comment_content'], 'Client text is stored unchanged.' );
		$replied = $this->events_of( 'replied' );
		$this->assertCount( 1, $replied );
		$this->assertSame(
			array(
				'_is_user_reply'       => '1',
				'_attachments'         => array( self::FILE_URL ),
				'_swh_reply_orignames' => array( self::FILE_URL => 'My File.txt' ),
			),
			$replied[0][3]
		);
		$this->assertSame( '1', $this->post_meta[ self::TICKET ]['_swh_unread'] ?? null );
		$this->assertSame( 2, $this->version_bumps( self::TICKET ), 'One for the status change, one for the reply.' );
		$this->assertSame( 'Open', $this->post_meta[ self::TICKET ]['_ticket_status'], 'A reply re-opens a resolved ticket.' );
		$this->assertArrayNotHasKey( '_resolved_timestamp', $this->post_meta[ self::TICKET ] );
		$this->assertLessThan( $this->position( 'insert' ), $this->position( 'post_meta', '_ticket_status' ) );
		$this->assertSame( array( 'admin@example.com swh_em_admin_reply_sub' ), $this->mails() );
		// The classic email links the file; the v2 email never has.
		$this->assertSame( 'classic' === $portal, str_contains( $this->events_of( 'mail' )[0][3], 'swh_file=' ) );
	}

	/** @dataProvider portals */
	public function test_reply_without_stored_name_or_email_is_still_a_client_reply( string $portal ): void {
		$this->post_meta[ self::TICKET ]['_ticket_email'] = '';
		$this->post_meta[ self::TICKET ]['_ticket_name']  = '';
		$this->act( $portal, 'reply', 'Hello' );
		$this->assertSame( 'Client', $this->events_of( 'insert' )[0][2]['comment_author'] );
		$this->assertSame( '1', $this->events_of( 'replied' )[0][3]['_is_user_reply'] ?? null );
	}

	public function test_classic_reply_failure_shows_an_error_and_still_emails_the_text(): void {
		$this->insert_fails = true;
		$html               = $this->classic(
			array( 'swh_user_reply_submit' => '1', 'swh_reply_nonce' => 'n', 'ticket_reply_text' => 'Important' )
		);
		$this->assertStringContainsString( 'swh-alert-error', $html );
		$this->assertStringNotContainsString( 'swh-alert-success', $html );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
		$this->assertStringContainsString( 'message=Important', $this->events_of( 'mail' )[0][3] );
	}

	public function test_classic_reopen_failure_shows_an_error_and_still_emails_the_text(): void {
		$this->insert_fails = true;
		$html               = $this->classic(
			array( 'swh_user_reopen_submit' => '1', 'swh_reopen_nonce' => 'n', 'ticket_reopen_text' => 'Important' )
		);
		$this->assertStringContainsString( 'swh-alert-error', $html );
		$this->assertStringNotContainsString( 'swh-alert-success', $html );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
		$admin = $this->events_of( 'mail' )[0];
		$this->assertSame( 'swh_em_admin_reopen_sub', $admin[2], 'Staff must still receive the text.' );
		$this->assertStringContainsString( 'message=Important', $admin[3] );
	}

	public function test_v2_reply_failure_returns_500_and_still_emails_the_text(): void {
		$this->insert_fails     = true;
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$end                    = $this->v2( 'reply', 'Important' );
		$this->assertSame( 'json_error', $end->how );
		$this->assertSame( 500, $end->status );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
		$this->assertStringContainsString( 'message=Important', $this->events_of( 'mail' )[0][3] );
	}

	public function test_v2_reply_failure_without_js_shows_an_error_page(): void {
		$this->insert_fails = true;
		$end                = $this->v2( 'reply', 'Important' );
		$this->assertSame( 'die', $end->how );
		$this->assertSame( 500, $end->status );
	}
}
