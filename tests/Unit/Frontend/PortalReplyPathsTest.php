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
		$this->new_request();
		array_map( 'unlink', (array) glob( sys_get_temp_dir() . '/swh-helpdesk/*.txt' ) );
		WP_Mock::tearDown();
	}

	/** @param array<string, string> $fields */
	private function classic( array $fields ): string {
		$this->new_request();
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

	private function v2( string $action, string $body = '', bool $spam = false ): RequestEnded {
		$this->new_request();
		$_POST = array(
			'ticket_id'              => (string) self::TICKET,
			'token'                  => 'tok',
			'swh_portal_reply_nonce' => 'n',
			'reply_body'             => $body,
			'swh_website_url_hp'     => $spam ? 'x' : '',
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
		// Both portals save the reply first and then re-open the ticket (#50, #599).
		$this->assertGreaterThan( $this->position( 'insert' ), $this->position( 'post_meta', '_ticket_status' ) );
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

	/** A reply that is not saved must not leave a resolved ticket re-opened (#50). */
	public function test_v2_failed_reply_keeps_the_ticket_resolved(): void {
		$this->insert_fails     = true;
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_FILES                 = array( 'attachments' => $this->one_file() );
		$end                    = $this->v2( 'reply', '' );
		$this->assertSame( 500, $end->status );
		$this->assertSame( 'Resolved', $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertSame( 123, $this->post_meta[ self::TICKET ]['_resolved_timestamp'] );
		$this->assertSame( 5, $this->post_meta[ self::TICKET ]['_swh_version'] );
		$this->assertSame( array(), $this->events_of( 'action' ), 'No status, reopened or replied event.' );
	}

	/** @return array<string, array{string}> */
	public static function reply_portals(): array {
		return array( 'classic' => array( 'classic' ), 'v2' => array( 'v2' ) );
	}

	/**
	 * Another request closes the ticket after this one read "Resolved": the reply must not reopen it (#599).
	 *
	 * @dataProvider reply_portals
	 */
	public function test_a_reply_does_not_reopen_a_ticket_that_was_closed_meanwhile( string $portal ): void {
		$this->on_meta_cache_clear = function ( $id ): void {
			$this->post_meta[ $id ]['_ticket_status'] = 'Closed';
		};
		$this->act( $portal, 'reply', 'Hello' );
		$this->assertSame( 'Closed', $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertSame( 123, $this->post_meta[ self::TICKET ]['_resolved_timestamp'] );
	}

	/** @dataProvider reply_portals */
	public function test_a_reply_still_reopens_a_ticket_that_stays_resolved( string $portal ): void {
		$this->act( $portal, 'reply', 'Hello' );
		$this->assertNotSame( 'Resolved', $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertArrayNotHasKey( '_resolved_timestamp', $this->post_meta[ self::TICKET ] );
	}

	public function test_v2_reply_failure_without_js_shows_an_error_page(): void {
		$this->insert_fails = true;
		$end                = $this->v2( 'reply', 'Important' );
		$this->assertSame( 'die', $end->how );
		$this->assertSame( 500, $end->status );
	}

	// ---------- A request that saves nothing never looks like success ---------- //

	/**
	 * Files in the shape of `$_FILES`, one entry per [ name, size, PHP error ].
	 *
	 * @param array<int, array{0: string, 1?: int, 2?: int}> $files
	 * @return array<string, array<int, mixed>>
	 */
	private function files( array $files ): array {
		$out = array( 'name' => array(), 'type' => array(), 'tmp_name' => array(), 'error' => array(), 'size' => array() );
		foreach ( $files as $f ) {
			$out['name'][]     = $f[0];
			$out['type'][]     = 'text/plain';
			$out['tmp_name'][] = '/tmp/phpXXXX';
			$out['size'][]     = $f[1] ?? 100;
			$out['error'][]    = $f[2] ?? 0;
		}
		return $out;
	}

	/** Send a reply through either portal and return what the client is told. */
	private function reply( string $portal, string $body, array $files = array(), bool $spam = false ): string {
		$_FILES = array();
		if ( 'classic' === $portal ) {
			$_FILES = array() === $files ? array() : array( 'swh_user_reply_attachments' => $this->files( $files ) );
			return $this->classic( array( 'swh_user_reply_submit' => '1', 'swh_reply_nonce' => 'n', 'ticket_reply_text' => $body, 'swh_website_url_hp' => $spam ? 'x' : '' ) );
		}
		$_FILES = array() === $files ? array() : array( 'attachments' => $this->files( $files ) );
		$end    = $this->v2( 'reply', $body, $spam );
		return $end->how . ' ' . $end->status . ' ' . ( is_string( $end->payload ) ? $end->payload : (string) json_encode( $end->payload ) );
	}

	private function assert_nothing_happened(): void {
		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
		$this->assertSame( array(), $this->mails() );
		$this->assertSame( 'Resolved', $this->post_meta[ self::TICKET ]['_ticket_status'], 'A refused reply must not re-open the ticket.' );
	}

	/** Decision 9: a Closed ticket takes no reply. The box is hidden, and a posted reply is refused, not turned into a reopen. */
	public function test_v2_reply_to_a_closed_ticket_is_refused_with_409_and_saves_nothing(): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Closed';
		$_SERVER['HTTP_ACCEPT']                            = 'application/json';
		$_FILES                                            = array( 'attachments' => $this->one_file() );
		$end                                               = $this->v2( 'reply', 'Hello' );

		$this->assertSame( 'json_error', $end->how );
		$this->assertSame( 409, $end->status );
		$this->assertSame( 'This ticket is closed. Reopen it to send a reply.', $end->payload['message'] );
		$this->assertSame( array(), $this->events_of( 'upload' ), 'The files must not be stored.' );
		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->assertSame( array(), $this->mails() );
		$this->assertSame( 'Closed', $this->post_meta[ self::TICKET ]['_ticket_status'], 'A reply does not reopen a Closed ticket.' );

		// The lock was released: reopening works at once (reopen has its own key, so check the reply key through a Resolved reply).
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Resolved';
		$_FILES                                            = array();
		$this->v2( 'reply', 'Now it is open' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
	}

	public function test_v2_reply_to_a_resolved_ticket_still_reopens(): void {
		$this->v2( 'reply', 'Still broken' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
		$this->assertNotSame( 'Resolved', $this->post_meta[ self::TICKET ]['_ticket_status'] );
	}

	public function test_classic_reply_to_a_closed_ticket_is_refused(): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'closed';
		$_FILES                                            = array( 'swh_user_reply_attachments' => $this->one_file() );
		$html                                              = $this->classic( array( 'swh_user_reply_submit' => '1', 'swh_reply_nonce' => 'n', 'ticket_reply_text' => 'Hello' ) );

		$this->assertStringContainsString( 'This ticket is closed. Reopen it to send a reply.', $html );
		$this->assertSame( array(), $this->events_of( 'upload' ) );
		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->assertSame( array(), $this->mails() );
		$this->assertSame( 'closed', $this->post_meta[ self::TICKET ]['_ticket_status'] );
	}

	public function test_closed_ticket_renders_reopen_notice_not_composer(): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Closed';
		$html                                              = $this->classic( array() );

		$this->assertStringContainsString( 'swh-portal-v2-closed', $html );
		$this->assertStringContainsString( 'This ticket is closed.', $html );
		$this->assertStringContainsString( 'value="swh_portal_reopen"', $html );
		$this->assertStringContainsString( 'name="ticket_id"', $html );
		$this->assertStringContainsString( 'name="token"', $html );
		$this->assertStringNotContainsString( 'swh-portal-v2-composer"', $html );
		$this->assertStringNotContainsString( 'name="reply_body"', $html );
	}

	public function test_open_ticket_renders_composer_not_closed_notice(): void {
		$html = $this->classic( array() );

		$this->assertStringContainsString( 'swh-portal-v2-composer', $html );
		$this->assertStringNotContainsString( 'swh-portal-v2-closed', $html );
	}

	/** Over the limit: nothing is uploaded, saved or emailed, and the client can send a shorter reply at once. */
	public function test_v2_reply_over_the_limit_is_400_and_emails_nothing(): void {
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_FILES                 = array( 'attachments' => $this->one_file() );
		$end                    = $this->v2( 'reply', str_repeat( 'a', 65536 ) );

		$this->assertSame( 'json_error', $end->how );
		$this->assertSame( 400, $end->status );
		$this->assertSame( 'Your reply is too long. The limit is 64 KB.', $end->payload['message'] );
		$this->assertSame( array(), $this->events_of( 'upload' ), 'The files must not be stored.' );
		$this->assert_nothing_happened();

		// The rate-limit key was released, so a shorter reply goes through.
		$_FILES = array();
		$this->v2( 'reply', 'Short' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
	}

	/** The stored line starts with "TICKET RE-OPENED:", so the check counts it: 65 520 bytes of text are already too many. */
	public function test_classic_reopen_over_the_limit_keeps_the_ticket_closed_and_releases_the_lock(): void {
		$_FILES = array( 'swh_reopen_attachments' => $this->one_file() );
		$html   = $this->classic( array( 'swh_user_reopen_submit' => '1', 'swh_reopen_nonce' => 'n', 'ticket_reopen_text' => str_repeat( 'a', 65520 ) ) );

		$this->assertStringContainsString( 'Your reply is too long. The limit is 64 KB.', $html );
		$this->assertStringNotContainsString( 're-opened, but', $html );
		$this->assertSame( array(), $this->events_of( 'upload' ), 'The files must not be stored.' );
		$this->assert_nothing_happened();
		$this->assertArrayHasKey( '_resolved_timestamp', $this->post_meta[ self::TICKET ] );

		// The lock was released, so a shorter message reopens the ticket at once.
		$_FILES = array();
		$this->classic( array( 'swh_user_reopen_submit' => '1', 'swh_reopen_nonce' => 'n', 'ticket_reopen_text' => 'Still broken' ) );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
		$this->assertNotSame( 'Resolved', $this->post_meta[ self::TICKET ]['_ticket_status'] );
	}

	public function test_v2_file_without_text_is_saved(): void {
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_FILES                 = array( 'attachments' => $this->one_file() );
		$end                    = $this->v2( 'reply' );

		$this->assertSame( 'json_success', $end->how );
		$this->assertSame( 'Attached file(s)', $end->payload['body'] );
		$this->assertSame( '', $end->payload['notice'] );
		$this->assertSame( 'Attached file(s)', $this->events_of( 'insert' )[0][2]['comment_content'] );
		$this->assertSame( array( self::FILE_URL ), $this->events_of( 'replied' )[0][3]['_attachments'] ?? null );
		$this->assertStringContainsString( 'message=Attached file(s)', $this->events_of( 'mail' )[0][3] );
	}

	public function test_v2_reply_success_json_includes_the_saved_files(): void {
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_FILES                 = array( 'attachments' => $this->one_file() );
		$end                    = $this->v2( 'reply', 'Here it is' );

		$this->assertSame( 'json_success', $end->how );
		$this->assertCount( 1, $end->payload['files'] );
		$this->assertSame( 'My File.txt', $end->payload['files'][0]['name'] );
		$this->assertStringContainsString( 'swh_file=My-File.txt', $end->payload['files'][0]['url'] );
		$this->assertStringContainsString( 'token=tok', $end->payload['files'][0]['url'] );
		$this->assertStringNotContainsString( 'wp-content/uploads', $end->payload['files'][0]['url'] );
	}

	public function test_v2_reply_without_files_returns_an_empty_file_list(): void {
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$end                    = $this->v2( 'reply', 'No file' );

		$this->assertSame( array(), $end->payload['files'] );
	}

	/** @return array<string, array{string, array<int, array{0: string, 1?: int, 2?: int}>, bool, int, string}> */
	public static function refused_replies(): array {
		$mb = 1048576;
		return array(
			'empty'            => array( '', array(), false, 400, 'Please type a message or attach a file.' ),
			'only spaces'      => array( '   ', array(), false, 400, 'Please type a message or attach a file.' ),
			'spam'             => array( 'Buy now', array(), true, 403, 'Anti-spam verification failed. Please try again.' ),
			'file too large'   => array( '', array( array( 'a.txt', 6 * $mb ) ), false, 400, 'exceeds the 5MB size limit' ),
			'over PHP limit'   => array( '', array( array( 'a.txt', 0, UPLOAD_ERR_INI_SIZE ) ), false, 400, 'MB size limit' ),
			'file type'        => array( '', array( array( 'a.exe' ) ), false, 400, 'Allowed types: JPG, PNG, GIF, PDF, DOC, DOCX, TXT.' ),
			'over 64 KB'       => array( str_repeat( 'a', 65536 ), array(), false, 400, 'Your reply is too long. The limit is 64 KB.' ),
		);
	}

	/**
	 * @dataProvider refused_replies
	 * @param array<int, array{0: string, 1?: int, 2?: int}> $files
	 */
	public function test_v2_refused_reply_is_an_error_for_the_script( string $body, array $files, bool $spam, int $status, string $message ): void {
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_FILES                 = array() === $files ? array() : array( 'attachments' => $this->files( $files ) );
		$end                    = $this->v2( 'reply', $body, $spam );
		$this->assertSame( 'json_error', $end->how );
		$this->assertSame( $status, $end->status );
		$this->assertStringContainsString( $message, $end->payload['message'] );
		$this->assert_nothing_happened();
	}

	/**
	 * @dataProvider refused_replies
	 * @param array<int, array{0: string, 1?: int, 2?: int}> $files
	 */
	public function test_v2_refused_reply_is_an_error_page_without_the_script( string $body, array $files, bool $spam, int $status, string $message ): void {
		$_FILES = array() === $files ? array() : array( 'attachments' => $this->files( $files ) );
		$end    = $this->v2( 'reply', $body, $spam );
		$this->assertSame( 'die', $end->how, 'A redirect to the portal looks like success.' );
		$this->assertSame( $status, $end->status );
		$this->assertStringContainsString( $message, $end->payload );
		$this->assertStringContainsString( 'swh_ticket=42', $end->link );
		$this->assert_nothing_happened();
	}

	/**
	 * @dataProvider refused_replies
	 * @param array<int, array{0: string, 1?: int, 2?: int}> $files
	 */
	public function test_classic_refused_reply_shows_an_error( string $body, array $files, bool $spam, int $status, string $message ): void {
		unset( $status );
		$html = $this->reply( 'classic', $body, $files, $spam );
		$this->assertStringContainsString( 'swh-alert-error" role="alert"', $html );
		$this->assertStringContainsString( $message, $html );
		$this->assertStringNotContainsString( 'swh-alert-success', $html );
		$this->assert_nothing_happened();
	}

	/** @return array<string, array{string, string, array<int, array{0: string, 1?: int, 2?: int}>, bool}> */
	public static function refused_replies_by_portal(): array {
		$out = array();
		foreach ( array( 'classic', 'v2' ) as $portal ) {
			foreach ( self::refused_replies() as $name => $case ) {
				$out[ "$portal, $name" ] = array( $portal, $case[0], $case[1], $case[2] );
			}
		}
		return $out;
	}

	/**
	 * @dataProvider refused_replies_by_portal
	 * @param array<int, array{0: string, 1?: int, 2?: int}> $files
	 */
	public function test_refused_reply_does_not_use_up_the_lock( string $portal, string $body, array $files, bool $spam ): void {
		$this->reply( $portal, $body, $files, $spam );
		$this->reply( $portal, 'Second try' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
	}

	public function test_v2_second_reply_within_30_seconds_is_an_error(): void {
		$this->v2( 'reply', 'First' );
		$page                   = $this->v2( 'reply', 'Second' );
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$json                   = $this->v2( 'reply', 'Third' );

		$this->assertSame( array( 'die', 429, 'Please wait a moment before submitting again.' ), array( $page->how, $page->status, $page->payload ) );
		$this->assertSame( array( 'json_error', 429 ), array( $json->how, $json->status ) );
		$this->assertSame( 'Please wait a moment before submitting again.', $json->payload['message'] );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
		$this->assertCount( 1, $this->mails() );
	}

	/** @dataProvider portals */
	public function test_successful_reply_locks_for_30_seconds_and_a_blocked_request_keeps_the_lock( string $portal ): void {
		$this->reply( $portal, 'First' );
		$locks = array_filter( $this->options, fn( $k ) => str_starts_with( $k, 'swh_rl_' ), ARRAY_FILTER_USE_KEY );
		$this->assertCount( 1, $locks );
		$this->assertEqualsWithDelta( time() + 30, reset( $locks ), 2 );

		foreach ( array( '', 'Second', 'Third' ) as $body ) {
			$this->assertStringContainsString( 'Please wait a moment', $this->reply( $portal, $body ) );
		}
		$this->assertCount( 1, $this->events_of( 'insert' ) );
	}

	/** @return array<string, array{string, string}> */
	public static function failing_saves(): array {
		return array(
			'classic reply'  => array( 'classic', 'reply' ),
			'v2 reply'       => array( 'v2', 'reply' ),
			'classic reopen' => array( 'classic', 'reopen' ),
		);
	}

	/** @dataProvider failing_saves */
	public function test_failed_save_can_be_sent_again_at_once( string $portal, string $action ): void {
		$this->insert_fails = true;
		$this->act( $portal, $action, 'Important' );
		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->insert_fails = false;
		$this->act( $portal, $action, 'Important' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
		$this->act( $portal, $action, 'Again' );
		$this->assertCount( 1, $this->events_of( 'insert' ), 'The saved message locks as usual.' );
	}

	/** @dataProvider failing_saves */
	public function test_saves_that_fail_on_purpose_do_not_flood_the_mailbox( string $portal, string $action ): void {
		$this->insert_fails = true;
		for ( $i = 0; $i < 4; $i++ ) {
			$this->act( $portal, $action, "Try $i" );
		}
		$admin = array_filter( $this->mails(), fn( $m ) => str_starts_with( $m, 'admin@' ) );
		$this->assertCount( 1, $admin );
		$this->assertLessThanOrEqual( 1, count( $this->mails() ) - count( $admin ), 'At most one email to the client.' );
	}

	/** @dataProvider failing_saves */
	public function test_lock_is_held_until_the_save_has_failed( string $portal, string $action ): void {
		$locked             = null;
		$this->insert_fails = function () use ( &$locked ): bool {
			$locked = array() !== array_filter( array_keys( $this->options ), fn( $k ) => str_starts_with( $k, 'swh_rl_' ) );
			return true;
		};
		$this->act( $portal, $action, 'Important' );
		$this->assertTrue( $locked, 'Without the lock, parallel attempts would be unlimited.' );
	}

	public function test_v2_removes_the_files_of_an_unsaved_reply(): void {
		$this->insert_fails = true;
		$this->act( 'v2', 'reply', 'Important', true );
		$this->assertCount( 1, $this->events_of( 'upload' ) );
		$this->assertSame( array( array( 'delete_file', 'My-File.txt' ) ), $this->events_of( 'delete_file' ), 'The v2 email has no file links.' );
	}

	public function test_classic_unsaved_reply_emails_text_without_file_links_and_deletes_the_files(): void {
		$this->insert_fails = true;
		$this->act( 'classic', 'reply', 'Important', true );
		$body = $this->events_of( 'mail' )[0][3];
		$this->assertStringContainsString( 'message=Important', $body );
		$this->assertStringNotContainsString( 'swh_file=', $body, 'The files are removed, so no link may point to them.' );
		$this->assertSame( array( array( 'delete_file', 'My-File.txt' ) ), $this->events_of( 'delete_file' ) );
	}

	public function test_classic_unsaved_reopen_message_deletes_the_files(): void {
		$this->insert_fails = true;
		$this->act( 'classic', 'reopen', 'Important', true );
		$body = $this->events_of( 'mail' )[0][3];
		$this->assertStringContainsString( 'message=Important', $body );
		$this->assertStringNotContainsString( 'swh_file=', $body );
		$this->assertSame( array( array( 'delete_file', 'My-File.txt' ) ), $this->events_of( 'delete_file' ) );
	}

	public function test_classic_removes_unsaved_files_when_the_email_fails(): void {
		$this->insert_fails = true;
		$this->mail_fails   = true;
		$this->act( 'classic', 'reply', 'Important', true );
		$this->assertCount( 1, $this->events_of( 'delete_file' ) );
	}

	public function test_a_file_only_reply_that_cannot_link_its_file_is_an_error_and_files_are_removed(): void {
		$this->comment_meta_fails = fn( string $key ): bool => '_attachments' === $key;
		$_SERVER['HTTP_ACCEPT']   = 'application/json';
		$_FILES                   = array( 'attachments' => $this->one_file() );
		$end                      = $this->v2( 'reply', '' );
		$this->assertSame( 'json_error', $end->how );
		$this->assertSame( 500, $end->status );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
		$this->assertCount( 1, $this->events_of( 'delete_comment' ), 'The comment without its file is removed.' );
		$this->assertSame( array( array( 'delete_file', 'My-File.txt' ) ), $this->events_of( 'delete_file' ) );
	}

	/** @dataProvider portals */
	public function test_saved_files_are_never_removed( string $portal ): void {
		$this->act( $portal, 'reply', 'Saved', true );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
		$this->assertSame( array(), $this->events_of( 'delete_file' ) );
	}

	/** @return array<string, array{array<int, array{0: string, 1?: int, 2?: int}>, string, int}> */
	public static function partly_refused_files(): array {
		$many = array_map( fn( $i ) => array( "f$i.txt" ), range( 1, 7 ) );
		return array(
			'size'      => array( array( array( 'ok.txt' ), array( 'big.txt', 6 * 1048576 ) ), '1 file was not uploaded because it exceeds the 5MB size limit.', 1 ),
			'count'     => array( $many, '2 files were not uploaded because the limit is 5 files per message.', 5 ),
			'type'      => array( array( array( 'ok.txt' ), array( 'a.exe' ) ), '1 file could not be uploaded. Allowed types: JPG, PNG, GIF, PDF, DOC, DOCX, TXT.', 1 ),
		);
	}

	/**
	 * @dataProvider partly_refused_files
	 * @param array<int, array{0: string, 1?: int, 2?: int}> $files
	 */
	public function test_client_is_told_which_limit_applied( array $files, string $message, int $saved ): void {
		foreach ( array( 'classic', 'page', 'json' ) as $caller ) {
			$this->options = array_filter( $this->options, fn( $k ) => ! str_starts_with( $k, 'swh_rl_' ), ARRAY_FILTER_USE_KEY );
			$this->events  = array();
			unset( $_SERVER['HTTP_ACCEPT'] );
			if ( 'classic' === $caller ) {
				$html = $this->reply( 'classic', 'Text', $files );
				$this->assertStringContainsString( 'swh-alert-success', $html );
				$this->assertStringContainsString( 'swh-alert-warning" role="status">' . $message, $html );
			} elseif ( 'page' === $caller ) {
				$this->assertSame( 'die 200 Your reply was sent. ' . $message, $this->reply( 'v2', 'Text', $files ) );
			} else {
				$_SERVER['HTTP_ACCEPT'] = 'application/json';
				$_FILES                 = array( 'attachments' => $this->files( $files ) );
				$end                    = $this->v2( 'reply', 'Text' );
				$this->assertSame( 'json_success', $end->how );
				$this->assertSame( 'Your reply was sent. ' . $message, $end->payload['notice'] );
			}
			$this->assertCount( $saved, $this->events_of( 'replied' )[0][3]['_attachments'] );
		}
	}

	/** @return array<string, array{string, string, string}> */
	public static function v2_status_actions(): array {
		return array(
			'close'  => array( 'close', 'Closed', 'Open' ),
			'reopen' => array( 'reopen', 'Open', 'Closed' ),
		);
	}

	/** @dataProvider v2_status_actions */
	public function test_v2_blocked_close_or_reopen_is_an_error_unless_already_done( string $action, string $done, string $other ): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = $other;
		$this->assertSame( 'redirect', $this->v2( $action )->how );
		$this->assertSame( $done, $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertSame( 'redirect', $this->v2( $action )->how, 'A double click: the ticket already has the status.' );

		$this->post_meta[ self::TICKET ]['_ticket_status'] = $other;
		$end = $this->v2( $action );
		$this->assertSame( array( 'die', 429, 'Please wait a moment before submitting again.' ), array( $end->how, $end->status, $end->payload ) );
		$this->assertSame( $other, $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
	}

	/** @dataProvider v2_status_actions */
	public function test_v2_close_and_reopen_with_the_honeypot_filled_are_refused_and_release_the_lock( string $action, string $done, string $other ): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = $other;
		$end = $this->v2( $action, '', true );
		$this->assertSame( array( 'die', 403, 'Anti-spam verification failed. Please try again.' ), array( $end->how, $end->status, $end->payload ) );
		$this->assertSame( $other, $this->post_meta[ self::TICKET ]['_ticket_status'], 'A refused request changes nothing.' );
		$this->assertSame( array(), $this->events_of( 'insert' ) );
		$this->assertSame( array(), $this->mails() );

		$this->assertSame( 'redirect', $this->v2( $action )->how, 'The lock was released, so a real request goes through at once.' );
		$this->assertSame( $done, $this->post_meta[ self::TICKET ]['_ticket_status'] );
	}

	public function test_v2_close_on_a_closed_ticket_is_refused(): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Closed';
		$end = $this->v2( 'close' );
		$this->assertSame( array( 'die', 403, 'This ticket is already closed.' ), array( $end->how, $end->status, $end->payload ) );
		$this->assertSame( array(), $this->events_of( 'insert' ), 'No second CLOSED marker.' );
		$this->assertSame( array(), $this->mails() );

		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Open';
		$this->assertSame( 'redirect', $this->v2( 'close' )->how, 'The refusal released the lock.' );
	}

	public function test_v2_reopen_on_an_open_ticket_is_refused(): void {
		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Open';
		$end = $this->v2( 'reopen' );
		$this->assertSame( array( 'die', 403, 'This ticket is not closed.' ), array( $end->how, $end->status, $end->payload ) );
		$this->assertSame( 'Open', $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assertSame( array(), $this->events_of( 'insert' ), 'No RE-OPENED marker.' );
		$this->assertSame( array(), $this->mails() );

		$this->post_meta[ self::TICKET ]['_ticket_status'] = 'Closed';
		$this->assertSame( 'redirect', $this->v2( 'reopen' )->how, 'The refusal released the lock.' );
		$this->assertNotSame( 'Closed', $this->post_meta[ self::TICKET ]['_ticket_status'] );
	}

	/** Pins the expiry check (already present) on close and reopen, beside the reply path. */
	public function test_v2_close_and_reopen_with_an_expired_link_are_refused(): void {
		$this->post_meta[ self::TICKET ]['_ticket_token_created'] = time() - 100 * 86400;
		foreach ( array( 'close', 'reopen' ) as $action ) {
			$end = $this->v2( $action );
			$this->assertSame( array( 'die', 403, 'This link has expired. Please request a new link.' ), array( $end->how, $end->status, $end->payload ) );
		}
		$this->assertSame( 'Resolved', $this->post_meta[ self::TICKET ]['_ticket_status'] );
		$this->assert_nothing_happened();
	}

	public function test_classic_form_without_a_valid_nonce_shows_an_error_and_keeps_no_lock(): void {
		$html = $this->classic( array( 'swh_user_reply_submit' => '1', 'ticket_reply_text' => 'Important' ) );
		$this->assertStringContainsString( 'nothing was sent', $html );
		$this->assert_nothing_happened();
		$this->reply( 'classic', 'Important' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
	}

	public function test_v2_invalid_token_is_json_for_the_script(): void {
		$_SERVER['HTTP_ACCEPT']                           = 'application/json';
		$this->post_meta[ self::TICKET ]['_ticket_token'] = 'other';
		$end = $this->v2( 'reply', 'Hello' );
		$this->assertSame( array( 'json_error', 403, 'Invalid request.' ), array( $end->how, $end->status, $end->payload['message'] ) );
		$this->assert_nothing_happened();
	}

	/** @return array<string, array{string}> */
	public static function v2_actions(): array {
		return array( 'reply' => array( 'reply' ), 'close' => array( 'close' ), 'reopen' => array( 'reopen' ) );
	}

	/** @dataProvider v2_actions */
	public function test_v2_expired_link_is_refused_for_every_action( string $action ): void {
		$this->post_meta[ self::TICKET ]['_ticket_token_created'] = time() - 100 * 86400;
		$end = $this->v2( $action, 'Hello' );
		$this->assertSame( array( 'die', 403, 'This link has expired. Please request a new link.' ), array( $end->how, $end->status, $end->payload ) );
		$this->assertSame( 'Resolved', $this->post_meta[ self::TICKET ]['_ticket_status'], 'Nothing changed.' );
		$this->assert_nothing_happened();
	}

	// ---------- Portal replies need no CAPTCHA: neither portal page shows one ---------- //

	/** @return array<string, array{string, string, string}> */
	public static function captcha_methods_by_portal(): array {
		$out = array();
		foreach ( array( 'classic', 'v2' ) as $portal ) {
			$out[ "$portal, reCAPTCHA v2" ]         = array( $portal, 'recaptcha', 'v2' );
			$out[ "$portal, reCAPTCHA Enterprise" ] = array( $portal, 'recaptcha', 'enterprise' );
			$out[ "$portal, Turnstile" ]            = array( $portal, 'turnstile', 'v2' );
		}
		return $out;
	}

	/** @dataProvider captcha_methods_by_portal */
	public function test_reply_is_saved_without_asking_the_captcha_provider( string $portal, string $method, string $type ): void {
		$this->options['swh_settings_tools']       = array( 'spam_method' => $method );
		$this->options['swh_recaptcha_type']       = $type;
		$this->options['swh_recaptcha_project_id'] = 'project';
		$this->options['swh_recaptcha_api_key']    = 'key';

		$this->reply( $portal, 'Hello' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
		$this->assertSame( array(), $this->events_of( 'http' ) );

		$this->assertStringContainsString( 'Please wait a moment', $this->reply( $portal, 'Again' ), 'The rate limit still applies.' );
		$this->assertCount( 1, $this->events_of( 'insert' ) );
	}

	/** @dataProvider portals */
	public function test_reply_with_a_filled_honeypot_is_rejected( string $portal ): void {
		$this->options['swh_settings_tools'] = array( 'spam_method' => 'honeypot' );
		$this->assertStringContainsString( 'Anti-spam verification failed', $this->reply( $portal, 'Buy now', array(), true ) );
		$this->assert_nothing_happened();
	}
}
