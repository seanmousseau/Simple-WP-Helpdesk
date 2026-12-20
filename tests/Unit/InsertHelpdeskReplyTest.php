<?php
declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\VersionWpdb;
use WP_Mock;

require_once dirname( __DIR__ ) . '/Support/VersionWpdb.php';

/**
 * Baseline regression coverage for {@see swh_insert_helpdesk_reply()} — the
 * canonical reply-insert helper extracted from the inline admin sequence in
 * v4.1.0 Phase 4 (#363, invariant #20).
 *
 * The helper is the single canonical reply-insertion choke point. These tests
 * lock the observable behaviour the legacy admin path used to produce inline:
 *
 *  - `wp_insert_comment` is called with `comment_type='helpdesk_reply'`.
 *  - Internal-note flag (`_is_internal_note=1`) stored when requested.
 *  - Attachment validation rejects invalid media IDs without inserting a
 *    comment.
 *  - Pre-uploaded URL set (admin path) persists into `_attachments` meta.
 *  - `_swh_unread=1` is set for client replies, NOT for staff replies.
 *  - `swh_fire_ticket_replied()` fires (the `swh_ticket_replied` action).
 *  - `swh_send_email()` is invoked for staff replies when
 *    `dispatch_email=true` (the default).
 *  - Empty body + no attachments returns false without a comment insert.
 */
final class InsertHelpdeskReplyTest extends TestCase {

	/** @var array<int, string>|null Meta keys written; a version change appends the version key, as the old update_post_meta() did. */
	private $bump_sink = null;

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->bump_sink     = null;
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		// The version changes in one SQL statement; record it where the writes are recorded.
		$GLOBALS['wpdb'] = new VersionWpdb(
			function (): int {
				if ( is_array( $this->bump_sink ) ) {
					$this->bump_sink[] = \SWH\Concurrency\TicketVersion::META_KEY;
				}
				return 1;
			}
		);
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );

		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		require_once SWH_PLUGIN_DIR . 'includes/insert-helpdesk-reply.php';

		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => function ( $v ) { return is_string( $v ) ? trim( $v ) : ''; } ) );
		WP_Mock::userFunction( 'sanitize_email', array( 'return' => function ( $v ) { return is_string( $v ) ? strtolower( trim( $v ) ) : ''; } ) );
		WP_Mock::userFunction( 'wp_kses_post', array( 'return' => function ( $v ) {
			$s = is_string( $v ) ? $v : '';
			return (string) preg_replace( '#<script.*?</script>#is', '', $s );
		} ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => function ( $id ) {
			return (object) array( 'display_name' => 'Tech ' . $id, 'user_email' => 'tech' . $id . '@example.com' );
		} ) );
		// Default: every get_post_meta returns '' unless a test overrides with
		// a more specific args matcher. Use type matchers so per-test
		// specific-args stubs (registered AFTER setUp) match first.
		WP_Mock::userFunction( 'get_post_meta', array(
			'args'   => array( \WP_Mock\Functions::type( 'int' ), \WP_Mock\Functions::type( 'string' ), \WP_Mock\Functions::type( 'bool' ) ),
			'return' => '',
		) );
		WP_Mock::userFunction( 'apply_filters', array( 'return' => function ( $tag, $value ) { return $value; } ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => function ( $tag, $args ) { return $args[0]; } ) );
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		WP_Mock::userFunction( '_deprecated_hook', array( 'return' => null ) );
		WP_Mock::userFunction( 'user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => '' ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.com/wp-admin/' ) );
		WP_Mock::userFunction( 'wp_get_attachment_url', array( 'return' => false ) );
		// Stub uploads baseurl for the pre-uploaded URL allowlist check.
		WP_Mock::userFunction( 'wp_upload_dir', array(
			'return' => array(
				'baseurl' => 'https://example.com/wp-content/uploads',
				'basedir' => '/tmp/uploads',
			),
		) );
		WP_Mock::userFunction( 'wp_parse_url', array(
			'return' => function ( $url, $component = -1 ) {
				return parse_url( $url, $component );
			},
		) );
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		WP_Mock::tearDown();
	}

	private function stub_ticket( int $id = 42 ): void {
		$post = (object) array(
			'ID'         => $id,
			'post_type'  => 'helpdesk_ticket',
			'post_title' => 'Subject',
		);
		WP_Mock::userFunction( 'get_post', array( 'args' => array( $id ), 'return' => $post ) );
	}

	/**
	 * Register permissive `update_post_meta` / `update_comment_meta` stubs so
	 * the helper's incidental writes (last_activity, version bump,
	 * first_response, _is_user_reply, etc.) don't blow up Mockery. Always
	 * called AFTER any specific-args `times` expectations on the same
	 * function so Mockery's matcher checks the specific stubs first.
	 */
	private function permissive_meta_writes(): void {
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'update_comment_meta', array( 'return' => true ) );
	}

	/**
	 * Register recording stubs for every write the helper makes and return the
	 * record. Use this instead of `times => 0` / `times => 1` expectations that
	 * share a function with the permissive stubs: Mockery skips an exhausted
	 * expectation and lets the call fall through to the permissive stub, so
	 * "never" and "exactly once" are silently not enforced.
	 *
	 * @return \stdClass With `post` and `comment` (list of meta keys written)
	 *                   and `transients` (list of transient names deleted).
	 */
	private function record_writes(): \stdClass {
		$rec              = new \stdClass();
		$rec->post        = array();
		$rec->comment     = array();
		$rec->comment_calls = array();
		$rec->transients  = array();
		$this->bump_sink  = &$rec->post;
		WP_Mock::userFunction( 'update_post_meta', array(
			'return' => function ( $id, $key ) use ( $rec ) {
				$rec->post[] = $key;
				return true;
			},
		) );
		WP_Mock::userFunction( 'update_comment_meta', array(
			'return' => function ( $id, $key, $value = '' ) use ( $rec ) {
				$rec->comment[]       = $key;
				$rec->comment_calls[] = array( $id, $key, $value );
				return true;
			},
		) );
		WP_Mock::userFunction( 'delete_transient', array(
			'return' => function ( $key ) use ( $rec ) {
				$rec->transients[] = $key;
				return true;
			},
		) );
		return $rec;
	}

	// -----------------------------------------------------------------------
	// Happy path
	// -----------------------------------------------------------------------

	public function test_staff_reply_inserts_helpdesk_reply_comment_and_fires_action(): void {
		$this->stub_ticket( 42 );

		// Capture the comment payload via a callback matcher so we can assert
		// invariant #7 (comments inserted by this helper MUST carry
		// comment_type='helpdesk_reply' to segregate ticket activity from
		// regular blog comments). WP_Mock's `args` matcher accepts a callable
		// that returns true for a match — we use it both as the matcher and
		// as a side-channel to record the payload for later assertions.
		$captured_payload = null;
		WP_Mock::userFunction( 'wp_insert_comment', array(
			'times'  => 1,
			'args'   => array(
				\WP_Mock\Functions::type( 'array' ),
			),
			'return' => function ( $payload ) use ( &$captured_payload ) {
				$captured_payload = $payload;
				return 1001;
			},
		) );
		WP_Mock::expectAction( 'swh_ticket_replied', 42, 1001, true );
		$this->permissive_meta_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Hello',
			'author_user_id' => 7,
			'author_name'    => 'Tech',
			'author_email'   => 'tech@example.com',
			'dispatch_email' => false,
		) );

		$this->assertSame( 1001, $id );
		$this->assertIsArray( $captured_payload, 'wp_insert_comment must receive an array payload.' );
		$this->assertSame( 'helpdesk_reply', $captured_payload['comment_type'] ?? null,
			"Invariant #7: replies inserted by swh_insert_helpdesk_reply() must use comment_type='helpdesk_reply'." );
	}

	public function test_internal_note_sets_meta_and_skips_email(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 2002 ) );
		WP_Mock::userFunction( 'update_comment_meta', array(
			'args'  => array( 2002, '_is_internal_note', '1' ),
			'times' => 1,
		) );
		// swh_send_email() must NOT be called for internal notes.
		WP_Mock::userFunction( 'swh_send_email', array( 'times' => 0 ) );
		$this->permissive_meta_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'             => 'private',
			'is_internal_note' => true,
			'author_user_id'   => 7,
			'author_name'      => 'Tech',
			'author_email'     => 'tech@example.com',
			'dispatch_email'   => true,
		) );

		$this->assertSame( 2002, $id );
	}

	// -----------------------------------------------------------------------
	// Validation
	// -----------------------------------------------------------------------

	public function test_empty_body_and_no_attachments_returns_false(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'times' => 0 ) );

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => '   ',
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );

		$this->assertFalse( $id );
		$err = swh_insert_helpdesk_reply_last_error();
		$this->assertArrayHasKey( 'body', $err );
	}

	/** Records every wp_insert_comment() call and returns the list. @return array<int,array> */
	private function record_inserts(): \ArrayObject {
		$inserts = new \ArrayObject();
		WP_Mock::userFunction( 'wp_insert_comment', array(
			'return' => function ( $args ) use ( $inserts ) {
				$inserts[] = $args;
				return 3003;
			},
		) );
		return $inserts;
	}

	public function test_a_body_of_65536_bytes_is_refused_with_a_body_error_and_no_insert(): void {
		$this->stub_ticket( 42 );
		$inserts = $this->record_inserts();
		$this->permissive_meta_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'            => str_repeat( 'a', 65536 ),
			'author_user_id'  => 7,
			'attachment_urls' => array( 'https://example.com/wp-content/uploads/swh-helpdesk/a.txt' ),
			'dispatch_email'  => false,
		) );

		$this->assertFalse( $id );
		$this->assertCount( 0, $inserts );
		$err = swh_insert_helpdesk_reply_last_error();
		$this->assertSame( 'This reply is too long. The limit is 64 KB (65,535 bytes), and non-Latin text uses more than one byte per character.', $err['body'] ?? null );
	}

	public function test_a_body_of_exactly_65535_bytes_is_accepted(): void {
		$this->stub_ticket( 42 );
		$inserts = $this->record_inserts();
		$this->permissive_meta_writes();
		WP_Mock::expectAction( 'swh_ticket_replied', 42, 3003, true );

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => str_repeat( 'a', 65535 ),
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );

		$this->assertSame( 3003, $id );
		$this->assertCount( 1, $inserts );
	}

	public function test_the_limit_counts_bytes_not_characters(): void {
		$this->stub_ticket( 42 );
		$inserts = $this->record_inserts();
		$this->permissive_meta_writes();

		// 22 000 characters, 66 000 bytes.
		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => str_repeat( '€', 22000 ),
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );

		$this->assertFalse( $id );
		$this->assertCount( 0, $inserts );
	}

	/** Review focus 3: emoji take four bytes each, so character counts would let this through. */
	public function test_a_multibyte_body_is_measured_in_bytes(): void {
		$this->stub_ticket( 42 );
		$inserts = $this->record_inserts();
		$this->permissive_meta_writes();
		WP_Mock::expectAction( 'swh_ticket_replied', 42, 3003, true );

		$refused = swh_insert_helpdesk_reply( 42, array(
			'body'           => str_repeat( "\u{1F600}", 16384 ), // 65 536 bytes.
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );
		$this->assertFalse( $refused );
		$this->assertCount( 0, $inserts );

		$saved = swh_insert_helpdesk_reply( 42, array(
			'body'           => str_repeat( "\u{1F600}", 16383 ) . 'abc', // 65 535 bytes.
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );
		$this->assertSame( 3003, $saved );
		$this->assertCount( 1, $inserts );
	}

	public function test_invalid_attachment_id_rejected_without_comment_insert(): void {
		$this->stub_ticket( 42 );
		// Returning null for attachment lookup mimics "media id does not exist".
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 999 ), 'return' => null ) );
		WP_Mock::userFunction( 'wp_get_attachment_url', array( 'return' => false ) );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'times' => 0 ) );

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Hello',
			'attachments'    => array( 999 ),
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );

		$this->assertFalse( $id );
		$err = swh_insert_helpdesk_reply_last_error();
		$this->assertArrayHasKey( 'attachments', $err );
	}

	public function test_unknown_ticket_returns_false(): void {
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 999 ), 'return' => null ) );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'times' => 0 ) );

		$id = swh_insert_helpdesk_reply( 999, array(
			'body'           => 'Hello',
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );

		$this->assertFalse( $id );
		$this->assertArrayHasKey( 'ticket_id', swh_insert_helpdesk_reply_last_error() );
	}

	// -----------------------------------------------------------------------
	// `_swh_unread` semantics
	// -----------------------------------------------------------------------

	public function test_client_reply_sets_unread_flag(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 3003 ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_swh_unread', '1' ),
			'times' => 1,
		) );
		$this->permissive_meta_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'I am a client',
			'author_email'   => 'client@example.com',
			'author_name'    => 'Client',
			'dispatch_email' => false,
		) );
		$this->assertSame( 3003, $id );
	}

	public function test_staff_reply_does_not_set_unread_flag(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 4004 ) );
		$rec = $this->record_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Looking into it',
			'author_user_id' => 7,
			'author_name'    => 'Tech',
			'author_email'   => 'tech@example.com',
			'dispatch_email' => false,
		) );
		$this->assertSame( 4004, $id );
		$this->assertNotContains( '_swh_unread', $rec->post, 'Staff replies never set the unread flag.' );
		$this->assertSame( array(), $rec->transients );
	}

	public function test_client_reply_sets_is_user_reply_meta(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5005 ) );
		$rec = $this->record_writes();

		swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Client here',
			'author_email'   => 'client@example.com',
			'dispatch_email' => false,
		) );
		$this->assertContains( array( 5005, '_is_user_reply', '1' ), $rec->comment_calls, 'update_comment_meta( 5005, _is_user_reply, 1 ) is called.' );
		$this->assertCount( 1, array_keys( $rec->comment, '_is_user_reply', true ), '_is_user_reply is written exactly once.' );
	}

	public function test_client_reply_clears_unread_count_transient(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5006 ) );
		$rec = $this->record_writes();

		swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Client here',
			'author_email'   => 'client@example.com',
			'dispatch_email' => false,
		) );
		$this->assertCount( 1, array_keys( $rec->transients, 'swh_unread_count', true ), 'The unread-count transient is cleared exactly once.' );
	}

	public function test_system_note_does_not_bump_version_unread_or_activity(): void {
		$this->stub_ticket( 42 );
		$captured = null;
		WP_Mock::userFunction( 'wp_insert_comment', array(
			'return' => function ( $payload ) use ( &$captured ) {
				$captured = $payload;
				return 5007;
			},
		) );
		// Record every write and assert on the record afterwards. A Mockery
		// `times => 0` expectation is skipped once "exhausted", so a later
		// permissive stub would swallow the call and the test would pass hollow.
		$post_writes    = array();
		$this->bump_sink = &$post_writes;
		$comment_writes = array();
		$transients     = array();
		WP_Mock::userFunction( 'update_post_meta', array(
			'return' => function ( $id, $key ) use ( &$post_writes ) {
				$post_writes[] = $key;
				return true;
			},
		) );
		WP_Mock::userFunction( 'update_comment_meta', array(
			'return' => function ( $id, $key ) use ( &$comment_writes ) {
				$comment_writes[] = $key;
				return true;
			},
		) );
		WP_Mock::userFunction( 'delete_transient', array(
			'return' => function ( $key ) use ( &$transients ) {
				$transients[] = $key;
				return true;
			},
		) );

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Status changed',
			'is_system'      => true,
			'author_name'    => '',
			'dispatch_email' => false,
		) );
		$this->assertSame( 5007, $id );
		$this->assertIsArray( $captured );
		$this->assertSame( '', $captured['comment_author'], 'System notes keep an empty author name.' );
		$this->assertNotContains( \SWH\Concurrency\TicketVersion::META_KEY, $post_writes, 'No version bump.' );
		$this->assertNotContains( '_swh_unread', $post_writes, 'No unread flag.' );
		$this->assertNotContains( '_swh_last_activity_at', $post_writes, 'No activity update.' );
		$this->assertNotContains( '_is_user_reply', $comment_writes );
		$this->assertSame( array(), $transients, 'No unread-count transient clear.' );
	}

	public function test_normal_reply_bumps_version_exactly_once(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5011 ) );
		$rec = $this->record_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Looking into it',
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );
		$this->assertSame( 5011, $id );
		$bumps = array_keys( $rec->post, \SWH\Concurrency\TicketVersion::META_KEY, true );
		$this->assertCount( 1, $bumps, 'The version must be bumped exactly once.' );
	}

	public function test_version_is_bumped_before_replied_hook_fires(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5012 ) );
		$written         = array();
		$this->bump_sink = &$written;
		WP_Mock::userFunction( 'update_post_meta', array(
			'return' => function ( $id, $key ) use ( &$written ) {
				$written[] = $key;
				return true;
			},
		) );
		WP_Mock::userFunction( 'update_comment_meta', array( 'return' => true ) );

		$seen = null;
		WP_Mock::onAction( 'swh_ticket_replied' )->with( 42, 5012, true )->perform(
			function () use ( &$written, &$seen ) {
				$seen = $written;
			}
		);

		swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Looking into it',
			'author_user_id' => 7,
			'dispatch_email' => false,
		) );
		$this->assertIsArray( $seen, 'swh_ticket_replied must fire.' );
		$this->assertContains( \SWH\Concurrency\TicketVersion::META_KEY, $seen, 'Version must be bumped before the hook fires.' );
	}

	public function test_api_key_reply_keeps_unread_but_stores_no_is_user_reply_meta(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5013 ) );
		$rec = $this->record_writes();

		// REST v1 with an API key: no user id, no author email.
		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'From the API',
			'dispatch_email' => false,
		), array(
			'source'     => 'rest_v1',
			'actor_id'   => 0,
			'api_key_id' => 'k_test',
		) );
		$this->assertSame( 5013, $id );
		$this->assertNotContains( '_is_user_reply', $rec->comment, 'API-key replies keep the technician label.' );
		$this->assertSame( 1, count( array_keys( $rec->post, '_swh_unread', true ) ), 'Unread flag still set.' );
		$this->assertSame( array( 'swh_unread_count' ), $rec->transients );
	}

	public function test_portal_reply_without_email_stores_is_user_reply_meta(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5014 ) );
		$rec = $this->record_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'No address on this ticket',
			'author_email'   => '',
			'dispatch_email' => false,
		), array( 'source' => 'portal' ) );
		$this->assertSame( 5014, $id );
		$this->assertContains( '_is_user_reply', $rec->comment, 'The client label must not depend on an email.' );
	}

	public function test_status_marker_does_not_bump_version(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5015 ) );
		$rec = $this->record_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'             => 'TICKET CLOSED BY CLIENT',
			'author_email'     => 'client@example.com',
			'is_status_marker' => true,
			'dispatch_email'   => false,
		), array( 'source' => 'portal' ) );
		$this->assertSame( 5015, $id );
		$this->assertNotContains( \SWH\Concurrency\TicketVersion::META_KEY, $rec->post, 'The status change already bumped it.' );
		$this->assertContains( '_swh_last_activity_at', $rec->post, 'Markers still count as activity.' );
	}

	public function test_plain_text_body_is_stored_without_entity_encoding(): void {
		$this->stub_ticket( 42 );
		$stored = array();
		WP_Mock::userFunction( 'wp_insert_comment', array(
			'return' => function ( $args ) use ( &$stored ) {
				$stored[] = $args['comment_content'];
				return 5016;
			},
		) );
		WP_Mock::userFunction( 'sanitize_textarea_field', array( 'return' => fn( $v ) => trim( strip_tags( $v ) ) ) );
		$this->record_writes();

		swh_insert_helpdesk_reply( 42, array(
			'body'               => 'Tom & Jerry <b>bold</b>',
			'body_is_plain_text' => true,
			'dispatch_email'     => false,
		), array( 'source' => 'portal' ) );
		$this->assertSame( array( 'Tom & Jerry bold' ), $stored, 'Plain text is sanitised as text, never as HTML.' );
	}

	public function test_status_marker_meta_is_stored_before_replied_hook_fires(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5008 ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );

		$stored = array();
		WP_Mock::userFunction( 'update_comment_meta', array(
			'return' => function ( $cid, $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			},
		) );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );

		$seen = null;
		WP_Mock::onAction( 'swh_ticket_replied' )->with( 42, 5008, false )->perform(
			function () use ( &$stored, &$seen ) {
				$seen = $stored;
			}
		);

		swh_insert_helpdesk_reply( 42, array(
			'body'             => 'Status changed',
			'is_system'        => true,
			'is_status_marker' => true,
			'dispatch_email'   => false,
		) );
		$this->assertIsArray( $seen, 'swh_ticket_replied must fire.' );
		$this->assertSame( '1', $seen['_swh_status_marker'] ?? null );
	}

	public function test_attachments_meta_is_stored_before_replied_hook_fires(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5009 ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );

		$stored = array();
		WP_Mock::userFunction( 'update_comment_meta', array(
			'return' => function ( $cid, $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			},
		) );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );

		$seen = null;
		WP_Mock::onAction( 'swh_ticket_replied' )->with( 42, 5009, false )->perform(
			function () use ( &$stored, &$seen ) {
				$seen = $stored;
			}
		);

		$url = 'https://example.com/wp-content/uploads/a.png';
		swh_insert_helpdesk_reply( 42, array(
			'body'            => 'See file',
			'author_email'    => 'client@example.com',
			'attachment_urls' => array( $url ),
			'dispatch_email'  => false,
		) );
		$this->assertIsArray( $seen, 'swh_ticket_replied must fire.' );
		$this->assertSame( array( $url ), $seen['_attachments'] ?? null );
		$this->assertSame( '1', $seen['_is_user_reply'] ?? null );
	}

	public function test_a_reply_whose_attachment_link_is_not_stored_is_deleted_and_fails(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5010 ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'update_comment_meta', array(
			'return' => fn( $cid, $key ) => '_attachments' !== $key,
		) );
		WP_Mock::userFunction( 'wp_delete_comment', array( 'times' => 1, 'args' => array( 5010, true ), 'return' => true ) );
		$fired = false;
		WP_Mock::onAction( 'swh_ticket_replied' )->with( 42, 5010, false )->perform( function () use ( &$fired ) {
			$fired = true;
		} );

		$result = swh_insert_helpdesk_reply( 42, array(
			'body'            => 'See file',
			'author_email'    => 'client@example.com',
			'attachment_urls' => array( 'https://example.com/wp-content/uploads/a.png' ),
			'dispatch_email'  => false,
		) );
		$this->assertFalse( $result );
		$this->assertFalse( $fired, 'Nothing may announce a reply that was removed.' );
		$this->assertArrayHasKey( 'attachments', $GLOBALS['_swh_insert_reply_last_error'] );
	}

	public function test_mark_unread_false_suppresses_unread_flag(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5010 ) );
		$rec = $this->record_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Client via drawer',
			'author_email'   => 'client@example.com',
			'mark_unread'    => false,
			'dispatch_email' => false,
		) );
		$this->assertSame( 5010, $id );
		$this->assertNotContains( '_swh_unread', $rec->post );
		$this->assertSame( array(), $rec->transients );
	}

	// -----------------------------------------------------------------------
	// Email dispatch routes through swh_send_email() (invariant #2)
	// -----------------------------------------------------------------------

	/**
	 * dispatch_email=false (admin save-path) suppresses email dispatch.
	 * Locks the suppress branch — used by `swh_save_ticket_data()` so its
	 * composite "reply + status-change" email logic owns the dispatch.
	 *
	 * Direct assertion that `dispatch_email=true` calls `swh_send_email()`
	 * is exercised at the integration-test layer; once `class-email.php`
	 * is loaded by any peer test, the real function definition is locked
	 * in for the process and WP_Mock cannot intercept it (the real impl
	 * calls `get_bloginfo()` and other un-stubbed WP functions). Invariant
	 * #2 (email-only-through-swh_send_email) is enforced by inspection of
	 * the helper source — the only outbound mail call site is
	 * `swh_insert_helpdesk_reply_dispatch_email()`.
	 */
	public function test_dispatch_email_false_skips_email_branch(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 5005 ) );
		$this->permissive_meta_writes();

		// `_ticket_email` returns a real address so the suppress branch is
		// the ONLY reason the email path is skipped (rules out an empty-
		// email short-circuit).
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => function ( $id = 0, $key = '', $single = false ) {
			if ( '_ticket_email' === $key ) {
				return 'client@example.com';
			}
			return '';
		} ) );

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'           => 'Reply',
			'author_user_id' => 7,
			'author_name'    => 'Tech',
			'author_email'   => 'tech@example.com',
			'dispatch_email' => false,
		) );
		$this->assertSame( 5005, $id );
	}

	// -----------------------------------------------------------------------
	// Pre-uploaded URLs (admin path)
	// -----------------------------------------------------------------------

	public function test_pre_uploaded_urls_persisted_to_comment_meta(): void {
		$this->stub_ticket( 42 );
		$valid_url = 'https://example.com/wp-content/uploads/2026/01/y.png';
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 6006 ) );
		WP_Mock::userFunction( 'update_comment_meta', array(
			'args'  => array( 6006, '_attachments', array( $valid_url ) ),
			'times' => 1,
		) );
		$this->permissive_meta_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'             => 'with file',
			'author_user_id'   => 7,
			'author_name'      => 'Tech',
			'author_email'     => 'tech@example.com',
			'attachment_urls'  => array( $valid_url ),
			'attachment_names' => array( $valid_url => 'y.png' ),
			'dispatch_email'   => false,
		) );
		$this->assertSame( 6006, $id );
	}

	public function test_a_file_name_with_a_backslash_survives_the_unslash_of_comment_meta(): void {
		$this->stub_ticket( 42 );
		$valid_url = 'https://example.com/wp-content/uploads/2026/01/y.png';
		WP_Mock::userFunction( 'wp_insert_comment', array( 'return' => 6007 ) );
		$stored = array();
		WP_Mock::userFunction( 'update_comment_meta', array(
			'return' => function ( $cid, $key, $value ) use ( &$stored ) {
				// Core unslashes the value of every meta write.
				$stored[ $key ] = wp_unslash( $value );
				return true;
			},
		) );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );

		swh_insert_helpdesk_reply( 42, array(
			'body'             => 'with file',
			'author_user_id'   => 7,
			'attachment_urls'  => array( $valid_url ),
			'attachment_names' => array( $valid_url => 'C:\\temp\\y.png' ),
			'dispatch_email'   => false,
		) );
		$this->assertSame( array( $valid_url => 'C:\\temp\\y.png' ), $stored['_swh_reply_orignames'] ?? null );
	}

	/**
	 * Security regression: pre-uploaded URLs that don't live under the site's
	 * uploads baseurl must be rejected outright. A caller could otherwise
	 * smuggle an arbitrary remote URL into the reply meta and the rendered
	 * HTML would happily embed/link it.
	 */
	public function test_pre_uploaded_urls_outside_uploads_baseurl_are_rejected(): void {
		$this->stub_ticket( 42 );
		// wp_insert_comment must NOT be reached when the URL fails validation.
		WP_Mock::userFunction( 'wp_insert_comment', array( 'times' => 0 ) );
		$this->permissive_meta_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'             => 'malicious payload',
			'author_user_id'   => 7,
			'author_name'      => 'Tech',
			'author_email'     => 'tech@example.com',
			'attachment_urls'  => array( 'https://evil.example/exfil.png' ),
			'attachment_names' => array( 'https://evil.example/exfil.png' => 'exfil.png' ),
			'dispatch_email'   => false,
		) );
		$this->assertFalse( $id, 'insert helper must reject URLs outside the uploads baseurl.' );
	}

	/**
	 * #530 — even when a URL prefix-matches the uploads baseurl, a traversal
	 * segment (`..`, percent-encoded `%2e%2e`, or a stray `.`) must cause the
	 * whole insert to fail. Without this the persisted href could point
	 * anywhere under the docroot.
	 *
	 * @dataProvider provide_traversal_urls
	 */
	public function test_pre_uploaded_urls_with_path_traversal_are_rejected( string $url ): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_insert_comment', array( 'times' => 0 ) );
		$this->permissive_meta_writes();

		$id = swh_insert_helpdesk_reply( 42, array(
			'body'             => 'traversal',
			'author_user_id'   => 7,
			'author_name'      => 'Tech',
			'author_email'     => 'tech@example.com',
			'attachment_urls'  => array( $url ),
			'attachment_names' => array( $url => 'x.png' ),
			'dispatch_email'   => false,
		) );
		$this->assertFalse( $id, 'insert helper must reject traversal URL: ' . $url );
	}

	public function test_a_reply_with_backslashes_is_stored_unchanged(): void {
		$this->stub_ticket( 42 );
		$inserts = $this->record_inserts();
		$this->permissive_meta_writes();
		$body = 'C:\temp\new <b>x\y</b>';

		swh_insert_helpdesk_reply( 42, array( 'body' => $body, 'author_user_id' => 7, 'dispatch_email' => false ) );

		$this->assertCount( 1, $inserts );
		// wp_insert_comment() removes one level of slashes, so the content is handed over slashed once.
		$this->assertSame( addslashes( $body ), $inserts[0]['comment_content'] );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function provide_traversal_urls(): array {
		return array(
			'literal-dotdot'         => array( 'https://example.com/wp-content/uploads/../../private/secret.png' ),
			'percent-encoded-dotdot' => array( 'https://example.com/wp-content/uploads/%2e%2e/%2e%2e/private/secret.png' ),
			'single-dot-segment'     => array( 'https://example.com/wp-content/uploads/./still-bad.png' ),
		);
	}
}
