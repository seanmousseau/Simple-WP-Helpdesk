<?php
/**
 * Unit tests for the inbound email processing logic used by
 * swh_handle_inbound_email() in includes/class-email.php.
 *
 * The full handler requires a live WP_REST_Request object, a database, and
 * multiple WP subsystems, which are not available in unit-test context.
 * These tests instead verify the three core algorithms the handler uses, in
 * isolation, documenting their expected behaviour and acting as regression
 * guards against logic changes.
 *
 * @see #131
 * @package Simple_WP_Helpdesk
 */

use WP_Mock\Tools\TestCase;

/**
 * Tests for the ticket-ID parser, sender validator, and quoted-reply stripper
 * used inside swh_handle_inbound_email().
 */
class InboundEmailTest extends TestCase {

	// -------------------------------------------------------------------------
	// Ticket-ID parser  /\[(TKT-\d+)\]/i
	// -------------------------------------------------------------------------

	/**
	 * [TKT-XXXX] at the end of a subject line is extracted correctly.
	 */
	public function test_parse_ticket_id_from_subject(): void {
		$subject = 'Re: Your support request [TKT-1234]';
		$matched = preg_match( '/\[(TKT-\d+)\]/i', $subject, $matches );
		$this->assertSame( 1, $matched );
		$this->assertSame( 'TKT-1234', strtoupper( $matches[1] ) );
	}

	/**
	 * [TKT-XXXX] in the middle of a subject is extracted correctly.
	 */
	public function test_parse_ticket_id_from_subject_middle(): void {
		$subject = 'Your ticket [TKT-9999] has a new reply';
		$matched = preg_match( '/\[(TKT-\d+)\]/i', $subject, $matches );
		$this->assertSame( 1, $matched );
		$this->assertSame( 'TKT-9999', strtoupper( $matches[1] ) );
	}

	/**
	 * Subjects with no [TKT-XXXX] token return no match.
	 */
	public function test_parse_ticket_id_missing_returns_no_match(): void {
		$subject = 'A completely unrelated email with no ticket ID';
		$matched = preg_match( '/\[(TKT-\d+)\]/i', $subject, $matches );
		$this->assertSame( 0, $matched );
	}

	/**
	 * The match is case-insensitive: [tkt-42] is a valid token.
	 */
	public function test_parse_ticket_id_case_insensitive(): void {
		$subject = 'Reply to [tkt-42] from the client';
		$matched = preg_match( '/\[(TKT-\d+)\]/i', $subject, $matches );
		$this->assertSame( 1, $matched );
		$this->assertSame( 'TKT-42', strtoupper( $matches[1] ) );
	}

	// -------------------------------------------------------------------------
	// Sender validation  hash_equals(strtolower($ticket_email), strtolower($from))
	// -------------------------------------------------------------------------

	/**
	 * A sender whose address matches the ticket client email is accepted.
	 */
	public function test_sender_validation_accepts_match(): void {
		$ticket_email = 'Client@Example.COM';
		$sender       = 'client@example.com';
		$this->assertTrue( hash_equals( strtolower( $ticket_email ), strtolower( $sender ) ) );
	}

	/**
	 * A sender whose address differs from the ticket client email is rejected,
	 * preventing reply injection from third parties.
	 */
	public function test_sender_validation_rejects_mismatch(): void {
		$ticket_email = 'user@example.com';
		$sender       = 'attacker@evil.com';
		$this->assertFalse( hash_equals( strtolower( $ticket_email ), strtolower( $sender ) ) );
	}

	/**
	 * An empty sender string is rejected even when the ticket email is set.
	 */
	public function test_sender_validation_rejects_empty_sender(): void {
		$ticket_email = 'user@example.com';
		$sender       = '';
		$this->assertFalse( hash_equals( strtolower( $ticket_email ), strtolower( $sender ) ) );
	}

	// -------------------------------------------------------------------------
	// Quoted-reply stripper  array_filter + strpos(trim($line), '>')
	// -------------------------------------------------------------------------

	/**
	 * Lines starting with ">" are stripped; surrounding content is preserved.
	 */
	public function test_quoted_reply_stripping(): void {
		$body = "Thank you for your reply.\n> Original message line 1\n> Original message line 2\nPlease see attached.";

		$lines      = explode( "\n", $body );
		$clean      = array_filter(
			$lines,
			function ( $line ) {
				return 0 !== strpos( trim( $line ), '>' );
			}
		);
		$clean_body = trim( implode( "\n", $clean ) );

		$this->assertStringNotContainsString( '> Original', $clean_body );
		$this->assertStringContainsString( 'Thank you for your reply.', $clean_body );
		$this->assertStringContainsString( 'Please see attached.', $clean_body );
	}

	/**
	 * A body composed entirely of quoted lines collapses to an empty string.
	 */
	public function test_quoted_only_body_becomes_empty(): void {
		$body = "> Line one was quoted\n> Line two was quoted";

		$lines      = explode( "\n", $body );
		$clean      = array_filter(
			$lines,
			function ( $line ) {
				return 0 !== strpos( trim( $line ), '>' );
			}
		);
		$clean_body = trim( implode( "\n", $clean ) );

		$this->assertSame( '', $clean_body );
	}

	/**
	 * A body containing no quoted lines is returned unchanged.
	 */
	public function test_body_without_quotes_unchanged(): void {
		$body = "Hello,\n\nThank you for your quick response.";

		$lines      = explode( "\n", $body );
		$clean      = array_filter(
			$lines,
			function ( $line ) {
				return 0 !== strpos( trim( $line ), '>' );
			}
		);
		$clean_body = trim( implode( "\n", $clean ) );

		$this->assertSame( $body, $clean_body );
	}

	// -------------------------------------------------------------------------
	// swh_inbound_parse_sender()
	// -------------------------------------------------------------------------

	/**
	 * @return array<string, array{string, string, string}> From value, address, name.
	 */
	public static function senders(): array {
		return array(
			'bare'                      => array( 'client@x.com', 'client@x.com', '' ),
			'name and address'          => array( 'Client <client@x.com>', 'client@x.com', 'Client' ),
			'quoted name'               => array( '"Client One" <client@x.com>', 'client@x.com', 'Client One' ),
			'address as the name'       => array( '"client@x.com" <attacker@y.com>', 'attacker@y.com', 'client@x.com' ),
			'brackets inside the name'  => array( '"<client@x.com>" <attacker@y.com>', 'attacker@y.com', '<client@x.com>' ),
			'text after the brackets'   => array( '"<client@x.com>" attacker@y.com', '', '' ),
			'brackets left open'        => array( 'Client <client@x.com', '', '' ),
			'sanitising changes it'     => array( 'Client <cli ent@x.com>', '', '' ),
			'two named addresses'       => array( 'Eve <eve@y.com>, Client <client@x.com>', '', '' ),
			'bare address before one'   => array( 'eve@y.com, <client@x.com>', '', '' ),
			'bare address before named' => array( 'eve@y.com, Client <client@x.com>', '', '' ),
			'group'                     => array( 'team: <client@x.com>', '', '' ),
			'punctuation quoted'        => array( '"Doe, Jane @ x; a:b" <client@x.com>', 'client@x.com', 'Doe, Jane @ x; a:b' ),
			'oversized'                 => array( str_repeat( 'a', 1000 ) . ' <client@x.com>', '', '' ),
			'pathological quotes'       => array( '"' . str_repeat( 'a\\"', 300 ) . ' eve@y.com, <client@x.com>', '', '' ),
			'quotes across comments'    => array( '(") eve@y.com, (") <client@x.com>', '', '' ),
			'comment before brackets'   => array( 'Jane (Sales) <client@x.com>', '', '' ),
			'two quoted strings'        => array( '"a" "b" <client@x.com>', '', '' ),
			'brackets only'             => array( '<client@x.com>', 'client@x.com', '' ),
			'quoted name with a comma'  => array( '"Smith, John" <client@x.com>', 'client@x.com', 'Smith, John' ),
			'two bare addresses'        => array( 'client@x.com, attacker@y.com', '', '' ),
		);
	}

	/**
	 * @dataProvider senders
	 */
	public function test_parse_sender( string $from, string $email, string $name ): void {
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		// As core does: characters that cannot be in an address are dropped.
		\WP_Mock::userFunction( 'sanitize_email' )->andReturnUsing(
			static fn( $value ) => preg_replace( '/[^a-z0-9.@_+-]/i', '', $value )
		);

		$sender = swh_inbound_parse_sender( $from );

		$this->assertSame( $email, $sender['email'] );
		if ( '' !== $email ) {
			$this->assertSame( $name, $sender['name'] );
		}
	}

	// -------------------------------------------------------------------------
	// swh_inbound_store_attachments() (#383). WordPress's own type and name checks
	// are proven in Integration/Reply/InboundAttachmentsTest.
	// -------------------------------------------------------------------------

	/** @var array<int, array<string, mixed>> Files handed to wp_handle_sideload(). */
	private array $sideloaded = array();

	private string $dir = '';

	private function mock_store(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		$this->sideloaded = array();
		$this->dir        = sys_get_temp_dir() . '/' . uniqid( 'swh-store-in-', true );
		mkdir( $this->dir . '/swh-helpdesk', 0755, true );
		$options = array(
			'swh_max_upload_count' => 3,
			'swh_max_upload_size'  => 1,
		);
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $options[ $key ] ?? $fallback ) );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => fn( $s ) => trim( (string) $s ) ) );
		WP_Mock::userFunction( 'wp_get_upload_dir', array( 'return' => array( 'basedir' => $this->dir ) ) );
		WP_Mock::userFunction( 'wp_mkdir_p', array( 'return' => true ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $s ) => rtrim( (string) $s, '/' ) . '/' ) );
		WP_Mock::userFunction( 'add_filter', array( 'return' => true ) );
		WP_Mock::userFunction( 'remove_filter', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_delete_file', array( 'return' => fn( $path ) => unlink( $path ) ) );
		// The verdict WordPress gives: only .txt and .pdf names pass here.
		WP_Mock::userFunction(
			'wp_check_filetype_and_ext',
			array(
				'return' => function ( $tmp, $name ) {
					$ok = (bool) preg_match( '/\.(txt|pdf)$/', $name );
					return array(
						'ext'  => $ok ? 'txt' : false,
						'type' => $ok ? 'text/plain' : false,
					);
				},
			)
		);
		WP_Mock::userFunction(
			'wp_handle_sideload',
			array(
				'return' => function ( $file ) {
					$this->sideloaded[] = $file;
					if ( str_ends_with( $file['name'], '.jpg' ) ) {
						return array( 'error' => 'Sorry, you are not allowed to upload this file type.' );
					}
					if ( str_starts_with( $file['name'], 'disk-full' ) ) {
						return array( 'error' => 'The uploaded file could not be moved.' );
					}
					return array( 'url' => 'https://example.com/up/swh-helpdesk/stored-' . count( $this->sideloaded ) );
				},
			)
		);
	}

	public function tearDown(): void {
		if ( '' !== $this->dir ) {
			foreach ( array( $this->dir . '/swh-helpdesk', $this->dir ) as $dir ) {
				foreach ( scandir( $dir ) ?: array() as $f ) {
					if ( is_file( $dir . '/' . $f ) ) {
						unlink( $dir . '/' . $f );
					}
				}
			}
			rmdir( $this->dir . '/swh-helpdesk' );
			rmdir( $this->dir );
			$this->dir = '';
		}
		parent::tearDown();
	}

	/** @return array{name: string, type: string, tmp_name: string, error: int, size: int} */
	private function parsed_file( string $name, int $size = 4, string $type = 'text/plain' ): array {
		$tmp = (string) tempnam( $this->dir, 't' );
		file_put_contents( $tmp, 'data' );
		return array(
			'name'     => $name,
			'type'     => $type,
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => $size,
		);
	}

	public function test_the_sent_content_type_is_not_trusted(): void {
		$this->mock_store();
		$file   = $this->parsed_file( 'x.jpg', 4, 'image/jpeg' );
		$result = swh_inbound_store_attachments( array( 'files' => array( $file ), 'refused' => array() ) );
		$this->assertSame( array(), $result['urls'] );
		$this->assertSame( array(), $result['names'] );
		$this->assertSame( array( array( 'name' => 'x.jpg', 'reason' => 'type' ) ), $result['refused'] );
		$this->assertFileDoesNotExist( $file['tmp_name'] );
	}

	public function test_hostile_file_names_are_stored_safely(): void {
		$this->mock_store();
		$long  = str_repeat( 'n', 296 ) . '.txt';
		$files = array(
			$this->parsed_file( '../../wp-config.php.txt' ),
			$this->parsed_file( "a\0b\r\n.txt" ),
			$this->parsed_file( $long ),
		);
		$result = swh_inbound_store_attachments( array( 'files' => $files, 'refused' => array() ) );
		$this->assertSame( array(), $result['refused'] );
		$this->assertSame( array( '../../wp-config.php.txt', 'ab.txt', $long ), array_values( $result['names'] ) );
		$this->assertSame( $result['urls'], array_keys( $result['names'] ) );
		// The name WordPress is given carries no control characters either.
		$this->assertSame( 'ab.txt', $this->sideloaded[1]['name'] );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file['tmp_name'] );
		}
	}

	public function test_each_store_refusal_gets_its_reason_and_no_temp_file_is_left(): void {
		$this->mock_store();
		$files  = array(
			$this->parsed_file( 'big.txt', 1048577 ),
			$this->parsed_file( 'disk-full.txt' ),
			$this->parsed_file( 'ok.txt' ),
			$this->parsed_file( 'extra.txt' ),
		);
		$early  = array(
			'name'   => 'early.txt',
			'reason' => 'decode',
		);
		$result = swh_inbound_store_attachments( array( 'files' => $files, 'refused' => array( $early ) ) );
		$this->assertSame( array( 'ok.txt' ), array_values( $result['names'] ) );
		$this->assertSame(
			array(
				$early,
				array( 'name' => 'big.txt', 'reason' => 'size' ),
				array( 'name' => 'disk-full.txt', 'reason' => 'save' ),
				array( 'name' => 'extra.txt', 'reason' => 'count' ),
			),
			$result['refused']
		);
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file['tmp_name'] );
		}
	}

	// -------------------------------------------------------------------------
	// A request larger than post_max_size (#383).
	// -------------------------------------------------------------------------

	/**
	 * Posts a request that claims to be larger than the server's limit.
	 *
	 * @return array{0: mixed, 1: string} The handler's answer and what was logged.
	 */
	private function post_too_large( string $bearer ): array {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => 'swh_inbound_secret' === $key ? 's3cret' : $fallback ) );
		WP_Mock::userFunction( 'wp_convert_hr_to_bytes', array( 'return' => 100 ) );
		$request = new WP_REST_Request( 'POST', '/swh/v1/inbound-email' );
		$request->set_header( 'Authorization', 'Bearer ' . $bearer );

		$log      = (string) tempnam( sys_get_temp_dir(), 'swh-log' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $log );
		$_SERVER['CONTENT_LENGTH'] = '101';
		try {
			$response = swh_handle_inbound_email( $request );
		} finally {
			unset( $_SERVER['CONTENT_LENGTH'] );
			ini_set( 'error_log', $previous );
		}
		$logged = (string) file_get_contents( $log );
		unlink( $log );
		return array( $response, $logged );
	}

	public function test_a_body_over_post_max_size_answers_413_payload_too_large(): void {
		list( $response, $logged ) = $this->post_too_large( 's3cret' );

		$this->assertSame( 413, $response->get_status() );
		$this->assertSame(
			array(
				'success' => false,
				'error'   => 'payload_too_large',
				'message' => 'The email is larger than this server accepts (post_max_size). Ask the site administrator to raise the limit.',
			),
			$response->get_data()
		);
		$this->assertSame( 1, substr_count( $logged, 'post_max_size' ) );
	}

	public function test_a_listener_failure_logs_at_most_200_bytes_of_its_message_on_one_line(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		$message = "first line\r\nsecond line\n" . str_repeat( 'é', 300 );

		$log      = (string) tempnam( sys_get_temp_dir(), 'swh-log' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $log );
		try {
			swh_inbound_log_failure( 'a listener failed', 42, new \RuntimeException( $message ) );
		} finally {
			ini_set( 'error_log', $previous );
		}
		$logged = (string) file_get_contents( $log );
		unlink( $log );

		$this->assertSame( 1, substr_count( rtrim( $logged, "\n" ), "\n" ) + 1, 'One log line.' );
		$this->assertStringContainsString( 'inbound email on ticket 42: a listener failed: RuntimeException: first line  second line ', $logged );
		$tail = substr( $logged, (int) strpos( $logged, 'RuntimeException: ' ) + strlen( 'RuntimeException: ' ) );
		$this->assertLessThanOrEqual( 200, strlen( rtrim( $tail, "\n" ) ) );
		$this->assertTrue( mb_check_encoding( $tail, 'UTF-8' ), 'No character is split.' );
	}

	public function test_the_limit_is_post_max_size_and_zero_means_none(): void {
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		$limit = 100;
		WP_Mock::userFunction(
			'wp_convert_hr_to_bytes',
			array(
				'return' => function () use ( &$limit ) {
					return $limit;
				},
			)
		);
		try {
			$_SERVER['CONTENT_LENGTH'] = '100';
			$this->assertFalse( swh_inbound_payload_too_large(), 'At the limit.' );
			$_SERVER['CONTENT_LENGTH'] = '101';
			$this->assertTrue( swh_inbound_payload_too_large() );
			$limit = 0;
			$this->assertFalse( swh_inbound_payload_too_large() );
		} finally {
			unset( $_SERVER['CONTENT_LENGTH'] );
		}
	}

	public function test_a_bad_token_still_answers_401_before_413(): void {
		list( $response, $logged ) = $this->post_too_large( 'wrong' );

		$this->assertSame( 'swh_unauthorized', $response->get_error_code() );
		$this->assertSame( '', $logged );
	}
}
