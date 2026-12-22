<?php
/**
 * The inbound email reply goes through swh_insert_helpdesk_reply(), with its files (#383, v4.3.0).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Reply;

use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group reply
 */
class InboundReplyTest extends DbTestCase {

	private const NOTE_HEADER = '[Some attached files were not added to this reply:]';

	/** @var list<array<string, mixed>> What wp_mail() was asked to send. */
	private array $mails = array();

	private string $previous_error_log = '';

	/** @var list<string> Uploaded files that were there before the test. */
	private array $before = array();

	public function set_up(): void {
		parent::set_up();
		// Refused files are logged; keep that out of the test output.
		$this->previous_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' );
		update_option( 'swh_inbound_secret', 'CLAUDE-TEST-secret' );
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		$this->before = $this->uploaded();
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log );
		array_map( 'wp_delete_file', $this->new_files() );
		parent::tear_down();
	}

	/** @return list<string> */
	private function uploaded(): array {
		return array_values( (array) preg_grep( '/\.(txt|png)$/', (array) glob( wp_get_upload_dir()['basedir'] . '/swh-helpdesk/*' ) ) );
	}

	/** @return list<string> */
	private function new_files(): array {
		return array_values( array_diff( $this->uploaded(), $this->before ) );
	}

	private function ticket(): int {
		$id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-inbound-baseline',
				)
			)
		);
		update_post_meta( $id, '_ticket_uid', 'TKT-7002' );
		update_post_meta( $id, '_ticket_email', 'cleo@example.com' );
		update_post_meta( $id, '_ticket_name', 'CLAUDE-TEST-owner' );
		update_post_meta( $id, '_ticket_status', 'Open' );
		update_post_meta( $id, '_ticket_token', 'CLAUDE-TEST-token' );
		return $id;
	}

	/**
	 * @param array<string, mixed> $params Overrides of a text-only post.
	 * @return array<string, mixed>
	 */
	private function receive( array $params, string $secret = 'CLAUDE-TEST-secret' ): array {
		$request = new \WP_REST_Request( 'POST', '/swh/v1/inbound-email' );
		$request->set_header( 'Authorization', 'Bearer ' . $secret );
		$params += array(
			'subject'    => 'Re: [TKT-7002] Help',
			'sender'     => 'Cleo CLAUDE-TEST <cleo@example.com>',
			'body-plain' => 'See the files.',
		);
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = swh_handle_inbound_email( $request );
		return is_wp_error( $response ) ? array( 'wp_error' => $response->get_error_code() ) : $response->get_data();
	}

	/** @return array{filename: string, content: string} */
	private function file( string $name, string $bytes = 'CLAUDE-TEST notes' ): array {
		return array(
			'filename' => $name,
			'content'  => base64_encode( $bytes ),
		);
	}

	private function reply( int $ticket_id ): \WP_Comment {
		$comments = get_comments( array( 'post_id' => $ticket_id, 'type' => 'helpdesk_reply' ) );
		$this->assertCount( 1, $comments );
		return $comments[0];
	}

	public function test_an_address_in_the_display_name_does_not_pass_as_the_sender(): void {
		$ticket = $this->ticket();

		foreach ( array( '"cleo@example.com" <eve@example.com>', '"<cleo@example.com>" eve@example.com', 'Cleo <cle o@example.com>', 'eve@example.com, <cleo@example.com>', 'eve@example.com, Cleo <cleo@example.com>', '(") eve@example.com, (") <cleo@example.com>' ) as $from ) {
			$this->assertSame( 'sender_mismatch', $this->receive( array( 'sender' => $from ) )['error'] ?? '', $from );
		}
		$this->assertCount( 0, get_comments( array( 'post_id' => $ticket, 'type' => 'helpdesk_reply' ) ) );
	}

	public function test_text_only_post_is_unchanged_from_4_2_3(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/inbound-4.2.3-baseline.json' ), true );
		$ticket  = $this->ticket();

		$response = $this->receive( $fixture['params'] );

		foreach ( $fixture['response'] as $key => $value ) {
			$this->assertSame( $value, $response[ $key ], $key );
		}
		$comment = $this->reply( $ticket );
		foreach ( $fixture['comment'] as $field => $value ) {
			$this->assertSame( $value, $comment->$field, $field );
		}
		$this->assertSame( $fixture['comment_meta'], array_map( fn( $v ) => $v[0], get_comment_meta( (int) $comment->comment_ID ) ) );
		$this->assertSame( $fixture['ticket_unread'], get_post_meta( $ticket, '_swh_unread', true ) );
		$this->assertCount( $fixture['mail_count'], $this->mails );
		$this->assertSame( $fixture['mail']['to'], $this->mails[0]['to'] );
		$this->assertSame( $fixture['mail']['subject'], $this->mails[0]['subject'] );
		$this->assertSame( str_replace( '{ticket}', (string) $ticket, $fixture['mail']['message'] ), $this->mails[0]['message'] );
		$this->assertNotSame( '', get_post_meta( $ticket, '_swh_last_activity_at', true ) );
	}

	public function test_files_are_stored_before_the_reply_and_the_replied_hook_sees_them(): void {
		$ticket = $this->ticket();
		$seen   = array();
		add_action(
			'swh_ticket_replied',
			function ( $ticket_id, $comment_id ) use ( &$seen ) {
				foreach ( (array) get_comment_meta( $comment_id, '_attachments', true ) as $url ) {
					$seen[ $url ] = is_file( wp_get_upload_dir()['basedir'] . '/swh-helpdesk/' . basename( $url ) );
				}
			},
			10,
			2
		);

		$this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ) ) ) );

		$comment = $this->reply( $ticket );
		$urls    = get_comment_meta( (int) $comment->comment_ID, '_attachments', true );
		$this->assertCount( 1, $urls );
		$this->assertSame( array( $urls[0] => true ), $seen );
		$this->assertSame( array( $urls[0] => 'CLAUDE-TEST-a.txt' ), get_comment_meta( (int) $comment->comment_ID, '_swh_reply_orignames', true ) );
		$this->assertSame( 'See the files.', $comment->comment_content );
		// What swh_serve_file() decides for the holder of the ticket's link.
		wp_set_current_user( 0 );
		$this->assertSame( 200, swh_resolve_file_request( $ticket, basename( $urls[0] ), 'CLAUDE-TEST-token' )['status'] );
		$this->assertSame( 403, swh_resolve_file_request( $ticket, basename( $urls[0] ), 'wrong' )['status'] );
	}

	public function test_a_failed_reply_insert_discards_stored_files(): void {
		global $wpdb;
		$ticket = $this->ticket();
		$stored = 0;
		$break  = function ( $query ) use ( $wpdb, &$stored ) {
			if ( 0 !== strpos( $query, "INSERT INTO `{$wpdb->comments}`" ) ) {
				return $query;
			}
			$stored = count( $this->new_files() );
			return '';
		};
		add_filter( 'query', $break );

		$response = $this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ) ) ) );
		remove_filter( 'query', $break );

		$this->assertSame( array( 'success' => false, 'error' => 'comment_insert_failed' ), $response );
		$this->assertSame( 1, $stored, 'The file was stored before the insert.' );
		$this->assertSame( array(), $this->new_files() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_a_throw_before_the_reply_is_saved_discards_stored_files(): void {
		$this->ticket();
		add_filter(
			'query',
			function ( $query ) {
				global $wpdb;
				if ( 0 === strpos( $query, "INSERT INTO `{$wpdb->comments}`" ) ) {
					throw new \RuntimeException( 'CLAUDE-TEST insert' );
				}
				return $query;
			}
		);

		try {
			$this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ) ) ) );
			$this->fail( 'The exception propagates.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array(), $this->new_files() );
		}
	}

	/**
	 * Posts to a resolved ticket with one file while $hook throws, and checks that everything still happened.
	 */
	private function assert_post_succeeds_although( string $hook ): void {
		$ticket = $this->ticket();
		update_post_meta( $ticket, '_ticket_status', 'Closed' );
		$log = (string) wp_tempnam( 'CLAUDE-TEST-log' );
		ini_set( 'error_log', $log );
		add_action(
			$hook,
			function () {
				throw new \RuntimeException( 'CLAUDE-TEST listener' );
			}
		);

		$response = $this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ) ) ) );
		$logged   = (string) file_get_contents( $log );
		wp_delete_file( $log );

		$this->assertSame( array( 'success' => true, 'attachments_saved' => 1, 'attachments_refused' => 0 ), $response );
		$comment = $this->reply( $ticket );
		$this->assertCount( 1, $this->new_files() );
		$this->assertCount( 1, (array) get_comment_meta( (int) $comment->comment_ID, '_attachments', true ) );
		$this->assertSame( '1', get_comment_meta( (int) $comment->comment_ID, '_is_user_reply', true ) );
		$this->assertSame( 'Open', get_post_meta( $ticket, '_ticket_status', true ) );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'RuntimeException: CLAUDE-TEST listener', $logged );
		$this->assertStringNotContainsString( 'See the files.', $logged );
	}

	public function test_a_throwing_replied_listener_still_succeeds_with_one_reply(): void {
		$this->assert_post_succeeds_although( 'swh_ticket_replied' );
	}

	public function test_a_throwing_insert_comment_listener_still_succeeds_with_one_reply(): void {
		$this->assert_post_succeeds_although( 'wp_insert_comment' );
	}

	public function test_a_throwing_reopen_listener_does_not_stop_the_staff_email(): void {
		$this->assert_post_succeeds_although( 'swh_ticket_reopened' );
	}

	public function test_a_throwing_mail_step_does_not_fail_the_request(): void {
		$ticket = $this->ticket();
		update_post_meta( $ticket, '_ticket_status', 'Closed' );
		add_filter(
			'pre_wp_mail',
			function () {
				throw new \RuntimeException( 'CLAUDE-TEST mail' );
			},
			5
		);

		$this->assertTrue( $this->receive( array() )['success'] );
		$this->reply( $ticket );
		$this->assertSame( 'Open', get_post_meta( $ticket, '_ticket_status', true ) );
	}

	public function test_files_are_kept_when_the_saved_reply_cannot_be_checked(): void {
		global $wpdb;
		$this->ticket();
		$threw = false;
		add_filter(
			'query',
			$break = function ( $query ) use ( $wpdb, &$threw ) {
				if ( 0 === strpos( $query, "INSERT INTO `{$wpdb->comments}`" ) ) {
					$threw = true;
					throw new \RuntimeException( 'CLAUDE-TEST insert' );
				}
				// The check for the file fails too.
				return $threw && false !== strpos( $query, "'_ticket_attachments'" ) ? 'CLAUDE-TEST broken' : $query;
			}
		);
		$wpdb->suppress_errors( true );

		try {
			$this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ) ) ) );
			$this->fail( 'Before the save the exception propagates.' );
		} catch ( \RuntimeException $e ) {
			$this->assertCount( 1, $this->new_files() );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( false );
		}
	}

	public function test_a_throw_while_storing_discards_the_files_already_stored(): void {
		$this->ticket();
		$calls = 0;
		add_filter(
			'wp_handle_sideload_prefilter',
			function ( $file ) use ( &$calls ) {
				if ( 2 === ++$calls ) {
					throw new \RuntimeException( 'CLAUDE-TEST store' );
				}
				return $file;
			}
		);

		try {
			$this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ), $this->file( 'CLAUDE-TEST-b.txt' ) ) ) );
			$this->fail( 'The exception propagates.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 2, $calls );
			$this->assertSame( array(), $this->new_files() );
		}
	}

	public function test_a_photo_with_no_text_is_saved_as_attached_files(): void {
		$ticket = $this->ticket();
		$png    = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );

		$response = $this->receive( array( 'body-plain' => "> old\n", 'attachments' => array( $this->file( 'CLAUDE-TEST-p.png', $png ) ) ) );

		$this->assertTrue( $response['success'] );
		$comment = $this->reply( $ticket );
		$this->assertSame( 'Attached file(s)', $comment->comment_content );
		$this->assertCount( 1, get_comment_meta( (int) $comment->comment_ID, '_attachments', true ) );
		$this->assertStringContainsString( 'Attached file(s)', $this->mails[0]['message'] );
	}

	public function test_no_text_and_every_file_refused_saves_the_refusal_note_only(): void {
		$ticket = $this->ticket();

		$response = $this->receive( array( 'body-plain' => '', 'attachments' => array( $this->file( 'CLAUDE-TEST-x.exe' ) ) ) );

		$this->assertSame( array( 'success' => true, 'attachments_saved' => 0, 'attachments_refused' => 1 ), $response );
		$comment = $this->reply( $ticket );
		$this->assertSame( self::NOTE_HEADER . "\n- CLAUDE-TEST-x.exe: the file type is not allowed", $comment->comment_content );
		$this->assertSame( '', get_comment_meta( (int) $comment->comment_ID, '_attachments', true ) );
	}

	public function test_no_text_and_no_files_still_answers_empty_body(): void {
		$ticket = $this->ticket();

		$response = $this->receive( array( 'body-plain' => "> old\n", 'attachments' => array() ) );

		$this->assertSame( array( 'success' => false, 'error' => 'empty_body' ), $response );
		$this->assertSame( array(), get_comments( array( 'post_id' => $ticket ) ) );
	}

	public function test_no_text_with_saved_and_refused_files_says_attached_files_then_the_note(): void {
		$ticket = $this->ticket();

		$this->receive( array( 'body-plain' => '', 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ), $this->file( 'CLAUDE-TEST-x.exe' ) ) ) );

		$this->assertSame( "Attached file(s)\n\n" . self::NOTE_HEADER . "\n- CLAUDE-TEST-x.exe: the file type is not allowed", $this->reply( $ticket )->comment_content );
	}

	public function test_text_that_kses_empties_with_no_files_answers_empty_body(): void {
		$this->ticket();

		$this->assertSame( array( 'success' => false, 'error' => 'empty_body' ), $this->receive( array( 'body-plain' => '<nope>' ) ) );
	}

	public function test_a_throw_between_store_and_insert_discards_stored_files(): void {
		$this->ticket();
		$threw = false;
		add_filter(
			'pre_kses',
			function ( $content ) use ( &$threw ) {
				if ( $this->new_files() ) {
					$threw = true;
					throw new \RuntimeException( 'CLAUDE-TEST kses' );
				}
				return $content;
			}
		);

		try {
			$this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ) ) ) );
			$this->fail( 'The exception propagates.' );
		} catch ( \RuntimeException $e ) {
			$this->assertTrue( $threw );
			$this->assertSame( array(), $this->new_files() );
		}
	}

	public function test_refused_files_are_named_in_the_reply_and_the_staff_email(): void {
		update_option( 'swh_max_upload_count', 4 );
		update_option( 'swh_max_upload_size', 1 );
		$ticket = $this->ticket();

		$this->receive(
			array(
				'attachments' => array(
					$this->file( 'CLAUDE-TEST-x.exe' ),
					$this->file( 'CLAUDE-TEST-big.txt', str_repeat( 'a', 1048577 ) ),
					array(
						'filename' => '',
						'content'  => 'eA==',
					),
					$this->file( 'CLAUDE-TEST-ok.txt' ),
					$this->file( 'CLAUDE-TEST-fifth.txt' ),
				),
			)
		);

		$lines   = array(
			self::NOTE_HEADER,
			'- CLAUDE-TEST-big.txt: the file is larger than 1 MB',
			'- (unnamed file): the file could not be read',
			'- CLAUDE-TEST-fifth.txt: more than 4 files were attached',
			'- CLAUDE-TEST-x.exe: the file type is not allowed',
		);
		$comment = $this->reply( $ticket );
		$this->assertStringStartsWith( "See the files.\n\n" . self::NOTE_HEADER, $comment->comment_content );
		foreach ( $lines as $line ) {
			$this->assertStringContainsString( $line, $comment->comment_content );
			$this->assertStringContainsString( $line, $this->mails[0]['message'] );
		}
	}

	public function test_a_long_list_of_refused_files_still_fits_the_reply(): void {
		$ticket = $this->ticket();
		$files  = array_fill( 0, 600, $this->file( str_repeat( 'n', 300 ) . '.exe' ) );

		$response = $this->receive( array( 'body-plain' => str_repeat( 'a', 65535 ), 'attachments' => $files ) );

		$this->assertTrue( $response['success'] );
		$content = $this->reply( $ticket )->comment_content;
		$this->assertLessThanOrEqual( 65535, strlen( $content ) );
		$this->assertStringContainsString( 'Message shortened', $content );
		$this->assertStringEndsWith( '- and 580 more', $content );
	}

	public function test_response_counts_saved_and_refused(): void {
		$this->ticket();

		$response = $this->receive( array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ), $this->file( 'CLAUDE-TEST-b.txt' ), $this->file( 'CLAUDE-TEST-x.exe' ) ) ) );

		$this->assertSame( array( 'success' => true, 'attachments_saved' => 2, 'attachments_refused' => 1 ), $response );
	}

	public function test_nothing_is_decoded_before_auth_and_sender_checks(): void {
		$this->ticket();
		// Parsing writes each decoded file through wp_tempnam(), which asks for a unique name.
		$temps = 0;
		add_filter(
			'wp_unique_filename',
			function ( $name ) use ( &$temps ) {
				++$temps;
				return $name;
			}
		);
		$files = array( 'attachments' => array( $this->file( 'CLAUDE-TEST-a.txt' ) ) );

		$this->assertSame( array( 'wp_error' => 'swh_unauthorized' ), $this->receive( $files, 'wrong' ) );
		$this->assertSame( 'sender_mismatch', $this->receive( $files + array( 'sender' => 'eve@example.com' ) )['error'] );
		$this->assertSame( 'no_ticket_id', $this->receive( $files + array( 'subject' => 'Help' ) )['error'] );
		$this->assertSame( 'ticket_not_found', $this->receive( $files + array( 'subject' => 'Re: [TKT-9999]' ) )['error'] );
		$this->assertSame( 0, $temps );

		$this->receive( $files );
		$this->assertGreaterThan( 0, $temps, 'The probe sees a parse.' );
	}
}
