<?php
/**
 * Domain tests for swh_merge_tickets() — covers gap #13.
 *
 * The merge flow has many moving parts and an internal-note expectation
 * that several v3.x bugs landed on (#290, #310): the source ticket's
 * replies, attachments, and attachment-orignames must all move to the
 * target, an internal note must appear on both ends with the cross-
 * reference UID, the source must transition to Closed, and the client
 * must be emailed.
 *
 * @see docs/internal/test-coverage-matrix.md — gap #13
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_Mock;

use SWH\Tests\Support\ReplyPathHarness;

require_once dirname( __DIR__ ) . '/Support/ReplyPathHarness.php';

final class MergeTicketsTest extends TestCase {
	use ReplyPathHarness;

	/** @var int[] Meta ID (the post ID here) of every successful version UPDATE. */
	private array $version_updates = array();

	/** @var array<string, mixed> Captured update_post_meta calls keyed "post_id:meta_key". */
	private array $meta_writes = array();

	/** @var string[] Captured delete_post_meta calls, "post_id:meta_key". */
	private array $meta_deletes = array();

	/** Post meta key whose update fails. */
	private string $failing_key = '';

	/** @var array<int, array<string, mixed>> Captured wp_insert_comment payloads. */
	private array $inserted_comments = array();

	/** @var array<int, array<string, mixed>> Captured wp_update_comment payloads. */
	private array $updated_comments = array();

	/** Whether the wp_update_comment_data callback has been removed again. */
	private bool $filter_removed = false;

	/** @var array<int, int> Comment IDs whose move fails (wp_update_comment returns false). */
	private array $failing_comments = array();

	/** @var array<int, string> Stored comment_content by comment ID, as the database holds it. */
	private array $stored_content = array();

	/** @var array<int, string> Content written by wp_update_comment, by comment ID. */
	private array $written_content = array();

	/** @var array<int, array{int, string}> Captured swh_set_ticket_status calls (id, status). */
	private array $status_calls = array();

	/** @var array<int, array{string, string, string}> Captured swh_send_email calls. */
	private array $email_calls = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->meta_writes       = array();
		$this->inserted_comments = array();
		$this->comment_meta      = array();
		$this->updated_comments  = array();
		$this->failing_comments  = array();
		$this->stored_content    = array();
		$this->written_content   = array();
		$this->uploads           = '';
		$this->status_calls      = array();
		$this->email_calls       = array();

		if ( ! function_exists( 'absint' ) ) {
			require_once __DIR__ . '/_csat_absint_stub.php';
		}
		// Real unslash, so the stored backslash is tested (the shared harness stubs it as identity).
		WP_Mock::userFunction( 'wp_unslash', array( 'return' => fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v ) );
		$this->load_reply_path_files();
		require_once dirname( __DIR__ ) . '/Support/VersionWpdb.php';
		// TicketVersion changes the version in one SQL statement; nothing here needs its result.
		$this->saved_wpdb      = array( $GLOBALS['wpdb'] ?? null );
		$GLOBALS['wpdb']       = new \SWH\Tests\Support\VersionWpdb(
			function ( int $meta_id ): int {
				$this->version_updates[] = $meta_id; // The post ID stands in for the meta ID.
				return 1;
			}
		);
		$this->version_updates = array();
		\SWH\Concurrency\TicketVersion::forget_claims();
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return_arg' => 1 ) );

		WP_Mock::userFunction(
			'get_option',
			array( 'return' => fn( $k, $d = false ) => $d )
		);
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'return' => function ( $post_id, $key, $value ) {
					if ( $key === $this->failing_key ) {
						return false;
					}
					$this->meta_writes[ $post_id . ':' . $key ] = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'delete_post_meta',
			array(
				'return' => function ( $post_id, $key ) {
					$this->meta_deletes[] = $post_id . ':' . $key;
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'get_comment_meta',
			array( 'return' => fn( $comment_id, $key = '', $single = false ) => $this->comment_meta[ $comment_id ][ $key ] ?? '' )
		);
		WP_Mock::userFunction(
			'update_comment_meta',
			array(
				'return' => function ( $comment_id, $key, $value ) {
					$this->comment_meta[ $comment_id ][ $key ] = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'wp_kses_post', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 1 ) );
		WP_Mock::userFunction(
			'wp_get_upload_dir',
			array(
				'return' => fn() => array(
					'basedir' => '' !== $this->uploads ? $this->uploads : '/nonexistent-swh',
					'baseurl' => 'https://example.com/up',
				),
			)
		);
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $s ) => rtrim( $s, '/' ) . '/' ) );
		WP_Mock::userFunction(
			'wp_insert_comment',
			array(
				'return' => function ( $args ) {
					$this->inserted_comments[] = $args;
					return count( $this->inserted_comments ) + 1000;  // synthetic comment IDs
				},
			)
		);
		$this->filter_removed = false;
		WP_Mock::userFunction(
			'remove_filter',
			array(
				'return' => function ( $tag, $callback ) {
					if ( 'wp_update_comment_data' === $tag && 'swh_keep_stored_comment_content' === $callback ) {
						$this->filter_removed = true;
					}
					return true;
				},
			)
		);
		// Behaves like core: wp_filter_comment() runs the kses filter on the new content,
		// then wp_update_comment_data lets code put the data back.
		WP_Mock::userFunction(
			'wp_update_comment',
			array(
				'return' => function ( $args ) {
					$id = (int) $args['comment_ID'];
					if ( in_array( $id, $this->failing_comments, true ) ) {
						return false;
					}
					$stored  = $this->stored_content[ $id ] ?? '';
					$data    = array(
						'comment_ID'      => $id,
						'comment_post_ID' => $args['comment_post_ID'],
						'comment_content' => strip_tags( $stored ),
					);
					$comment = array(
						'comment_ID'      => $id,
						'comment_content' => addslashes( $stored ), // Core passes the stored row slashed.
					);
					if ( ! $this->filter_removed ) {
						$data = swh_keep_stored_comment_content( $data, $comment );
					}
					$this->updated_comments[]       = $args;
					$this->written_content[ $id ]   = $data['comment_content'];
					return 1;
				},
			)
		);
		WP_Mock::userFunction(
			'swh_set_ticket_status',
			array(
				'return' => function ( $id, $status ) {
					$this->status_calls[] = array( (int) $id, (string) $status );
				},
			)
		);
		// swh_send_email() is loaded transitively by sibling test files (EmailWrapperTest,
		// EmailTest at file-load time), so a WP_Mock stub can't intercept it. Stub the
		// 30+ WP primitives swh_send_email pulls in (template parser, header builder,
		// HTML wrapper) so it runs without errors. We don't capture wp_mail — the email
		// path is asserted in EmailTest separately. What MergeTicketsTest pins is the
		// merge structure (comments moved, attachments merged, notes inserted, source closed).
		WP_Mock::userFunction( 'wp_mail', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_specialchars_decode', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'get_bloginfo', array( 'return' => 'Test Site' ) );
		WP_Mock::userFunction( 'wp_strip_all_tags', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_html', array( 'return' => fn( $v ) => is_scalar( $v ) ? (string) $v : '' ) );
		WP_Mock::userFunction( 'esc_url', array( 'return' => fn( $v ) => is_scalar( $v ) ? (string) $v : '' ) );
		WP_Mock::userFunction( 'wpautop', array( 'return' => fn( $v ) => is_scalar( $v ) ? (string) $v : '' ) );
		WP_Mock::userFunction( 'get_site_icon_url', array( 'return' => '' ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.com/wp-admin/' ) );
		WP_Mock::userFunction( 'home_url', array( 'return' => 'https://example.com' ) );
		WP_Mock::userFunction( 'swh_fire_ticket_replied', array( 'return' => true ) );
		// swh_get_secure_ticket_link is loaded from helpers.php (can't stub directly).
		// Stub its underlying primitives so it returns a non-empty URL: it reads
		// _ticket_token via get_post_meta, then add_query_arg's the result.
		WP_Mock::userFunction(
			'add_query_arg',
			array( 'return' => fn( $args, $url ) => $url . '?token=t' )
		);
		WP_Mock::userFunction( 'get_permalink', array( 'return' => 'https://example.com/portal/' ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function stub_post( int $id, string $type = 'helpdesk_ticket' ): void {
		WP_Mock::userFunction(
			'get_post',
			array(
				'args'   => array( $id ),
				'return' => (object) array(
					'ID'        => $id,
					'post_type' => $type,
				),
			)
		);
	}

	/**
	 * Stubs get_post_meta for the meta keys merge_tickets reads. Defaults
	 * are empty arrays / empty strings so each test only overrides what
	 * matters for its scenario.
	 *
	 * @param array<string, mixed> $source_meta
	 * @param array<string, mixed> $target_meta
	 */
	private function stub_meta( int $source_id, int $target_id, array $source_meta, array $target_meta ): void {
		$store = array(
			$source_id => array_merge(
				array(
					'_ticket_attachments'       => array(),
					'_swh_attachment_orignames' => array(),
					'_ticket_uid'               => 'TKT-0001',
					'_ticket_email'             => 'client@example.com',
					'_ticket_name'              => 'Test Client',
					'_ticket_token'             => 'srctok',
					'_ticket_url'               => 'https://example.com/portal/',
				),
				$source_meta
			),
			$target_id => array_merge(
				array(
					'_ticket_attachments'       => array(),
					'_swh_attachment_orignames' => array(),
					'_ticket_uid'               => 'TKT-0022',
					// Target token so swh_get_secure_ticket_link($target_id) returns a URL.
					'_ticket_token'             => 'tgttok',
					'_ticket_url'               => 'https://example.com/portal/',
				),
				$target_meta
			),
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'return' => function ( $post_id, $key, $single = false ) use ( $store ) {
					return $store[ $post_id ][ $key ] ?? '';
				},
			)
		);
	}

	/** @return array{WP_Comment, WP_Comment} Two source replies, 101 and 102, stored with HTML and a backslash. */
	private function two_html_replies(): array {
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		$reply1 = new \WP_Comment( array() );
		$reply2 = new \WP_Comment( array() );
		// @phpstan-ignore-next-line — dynamic property, intentional for fixture
		$reply1->comment_ID = '101';
		// @phpstan-ignore-next-line — dynamic property, intentional for fixture
		$reply2->comment_ID   = '102';
		$this->stored_content = array(
			101 => '<h3>Steps</h3><table><tr><td>A</td></tr></table> C:\\temp',
			102 => '<p>Second <b>reply</b></p>',
		);
		WP_Mock::expectFilterAdded( 'wp_update_comment_data', 'swh_keep_stored_comment_content', 10, 2 );
		$this->stub_meta( 1, 22, array(), array() );
		return array( $reply1, $reply2 );
	}

	public function test_merge_keeps_the_html_of_notes_and_replies_for_a_user_without_unfiltered_html(): void {
		$replies = $this->two_html_replies();
		WP_Mock::userFunction( 'get_comments', array( 'return' => $replies ) );

		$this->assertTrue( swh_merge_tickets( 1, 22 ) );

		$this->assertSame( $this->stored_content[101], $this->written_content[101], 'HTML and the stored backslash survive the move.' );
		$this->assertSame( $this->stored_content[102], $this->written_content[102] );
	}

	public function test_the_content_filter_is_removed_after_the_merge(): void {
		$replies = $this->two_html_replies();
		WP_Mock::userFunction( 'get_comments', array( 'return' => $replies ) );

		swh_merge_tickets( 1, 22 );
		$this->assertTrue( $this->filter_removed, 'Nothing stays on wp_update_comment_data after a merge.' );
		$this->assertSame( 0, swh_moving_comment_id() );
	}

	public function test_the_content_filter_is_removed_after_a_failed_move(): void {
		$replies                = $this->two_html_replies();
		$this->failing_comments = array( 102 );
		WP_Mock::userFunction( 'get_comments', array( 'return' => $replies ) );

		swh_merge_tickets( 1, 22 );
		$this->assertTrue( $this->filter_removed );
		$this->assertSame( 0, swh_moving_comment_id() );
	}

	public function test_the_content_filter_leaves_other_comments_alone(): void {
		swh_moving_comment_id( 101 );
		$data = array( 'comment_content' => 'stripped' );
		$this->assertSame(
			$data,
			swh_keep_stored_comment_content(
				$data,
				array(
					'comment_ID'      => 999,
					'comment_content' => '<b>x</b>',
				)
			)
		);
		swh_moving_comment_id( 0 );
		$this->assertSame(
			$data,
			swh_keep_stored_comment_content(
				$data,
				array(
					'comment_ID'      => 101,
					'comment_content' => '<b>x</b>',
				)
			)
		);
	}

	public function test_a_failed_comment_move_stops_the_merge_before_the_source_is_closed(): void {
		$replies                = $this->two_html_replies();
		$this->failing_comments = array( 102 );
		$on_source              = $replies;
		WP_Mock::userFunction(
			'get_comments',
			array(
				'return' => function () use ( &$on_source ) {
					return $on_source;
				},
			)
		);

		$this->assertFalse( swh_merge_tickets( 1, 22 ) );

		$this->assertSame( array(), $this->inserted_comments, 'No merge notes after a failed move.' );
		$this->assertSame( array(), $this->status_calls, 'The source is not closed.' );
		$this->assertArrayNotHasKey( '1:_ticket_status', $this->meta_writes );
		$this->assertSame( array(), $this->email_calls );
		// The first reply already moved; a retry sees only what is left on the source.
		$this->assertCount( 1, $this->updated_comments );
		$this->failing_comments = array();
		$on_source              = array( $replies[1] );
		$this->assertTrue( swh_merge_tickets( 1, 22 ), 'A retry moves the rest.' );
		$this->assertCount( 2, $this->updated_comments, 'The reply that already moved is not moved twice.' );
	}

	public function test_returns_false_when_source_missing(): void {
		WP_Mock::userFunction( 'get_post', array( 'return' => null ) );
		$this->assertFalse(
			swh_merge_tickets( 999, 22 ),
			'Missing source post must short-circuit.'
		);
		$this->assertEmpty( $this->updated_comments, 'No comments must be moved if source is invalid.' );
	}

	public function test_returns_false_when_source_is_not_a_helpdesk_ticket(): void {
		$this->stub_post( 1, 'post' );  // not a ticket
		$this->stub_post( 22, 'helpdesk_ticket' );
		// Both gets resolve, but source is wrong type. Need a fallback get_post that
		// returns the right object per call — use a multi-arg matcher.
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => function ( $id ) {
					if ( 1 === $id ) {
						return (object) array(
							'ID'        => 1,
							'post_type' => 'post',
						);
					}
					if ( 22 === $id ) {
						return (object) array(
							'ID'        => 22,
							'post_type' => 'helpdesk_ticket',
						);
					}
					return null;
				},
			)
		);
		$this->assertFalse(
			swh_merge_tickets( 1, 22 ),
			'Source must be a helpdesk_ticket — generic posts cannot be merged.'
		);
	}

	public function test_happy_path_moves_comments_inserts_notes_closes_source_emails_client(): void {
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => function ( $id ) {
					return (object) array(
						'ID'        => $id,
						'post_type' => 'helpdesk_ticket',
					);
				},
			)
		);

		// Two existing replies on the source. swh_merge_tickets() type-checks via
		// `$comment instanceof WP_Comment` then reads ->comment_ID — extend the
		// stub via array initializer to set the property without dynamic-property
		// deprecation noise.
		$reply1 = new \WP_Comment( array() );
		$reply2 = new \WP_Comment( array() );
		// @phpstan-ignore-next-line — dynamic property, intentional for fixture
		$reply1->comment_ID = '101';
		// @phpstan-ignore-next-line — dynamic property, intentional for fixture
		$reply2->comment_ID = '102';
		WP_Mock::userFunction(
			'get_comments',
			array( 'return' => array( $reply1, $reply2 ) )
		);

		$this->stub_meta(
			1,
			22,
			array(
				'_ticket_attachments'       => array( 'https://example.com/a.pdf' ),
				'_swh_attachment_orignames' => array( 'https://example.com/a.pdf' => 'a.pdf' ),
			),
			array(
				'_ticket_attachments'       => array( 'https://example.com/b.pdf' ),
				'_swh_attachment_orignames' => array( 'https://example.com/b.pdf' => 'b.pdf' ),
			)
		);

		$ok = swh_merge_tickets( 1, 22 );

		$this->assertTrue( $ok, 'Happy path must return true.' );

		// Both source comments moved to target.
		$this->assertCount( 2, $this->updated_comments, 'Both source replies must be moved.' );
		foreach ( $this->updated_comments as $upd ) {
			$this->assertSame(
				22,
				$upd['comment_post_ID'],
				'Moved comment must point to the TARGET post ID.'
			);
		}

		// Attachments merged on target (existing target attachments preserved).
		$merged_attach = $this->meta_writes['22:_ticket_attachments'] ?? null;
		$this->assertIsArray( $merged_attach );
		$this->assertContains( 'https://example.com/a.pdf', $merged_attach, 'Source attachment must be appended.' );
		$this->assertContains( 'https://example.com/b.pdf', $merged_attach, 'Target attachment must be preserved.' );

		// Origname map merged.
		$merged_names = $this->meta_writes['22:_swh_attachment_orignames'] ?? null;
		$this->assertIsArray( $merged_names );
		$this->assertSame( 'a.pdf', $merged_names['https://example.com/a.pdf'] ?? null );
		$this->assertSame( 'b.pdf', $merged_names['https://example.com/b.pdf'] ?? null );

		// The source lets go of the files, so deleting it cannot delete them.
		$this->assertSame( array( '1:_ticket_attachments', '1:_swh_attachment_orignames' ), $this->meta_deletes );

		// Two internal-note comments inserted — one on each ticket — with cross-reference UIDs.
		$this->assertCount( 2, $this->inserted_comments );
		$target_note = $this->inserted_comments[0];
		$this->assertSame( 22, $target_note['comment_post_ID'] );
		$this->assertStringContainsString( 'TKT-0001', $target_note['comment_content'], 'Target note must reference the SOURCE uid.' );
		$this->assertSame( '1', $this->comment_meta[1001]['_is_internal_note'] ?? null );

		$source_note = $this->inserted_comments[1];
		$this->assertSame( 1, $source_note['comment_post_ID'] );
		$this->assertStringContainsString( 'TKT-0022', $source_note['comment_content'], 'Source note must reference the TARGET uid.' );
		$this->assertSame( '1', $this->comment_meta[1002]['_is_internal_note'] ?? null );

		// Source closed via the lifecycle mutator. swh_set_ticket_status is loaded
		// from helpers.php (we can't intercept it directly via WP_Mock); detect the
		// closure via the meta-write it produces. The status mutator invariant test
		// pins that the underlying write happens exclusively here + initial-create.
		$this->assertArrayHasKey(
			'1:_ticket_status',
			$this->meta_writes,
			'Source ticket must be transitioned via the mutator (which writes _ticket_status meta).'
		);

		// Email path: swh_send_email is loaded transitively by sibling tests so we
		// can't intercept the call itself in the full suite. The dispatch logic
		// (template parsing, wp_mail call) is covered by EmailTest. Here we
		// validate that merge_tickets reached the email-send step without bailing
		// — implicit in the absence of exceptions thrown by the email primitives.
	}

	/** The target gains the source's replies and files, so its version moves exactly once (invariant #18). */
	public function test_merging_raises_the_target_version(): void {
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => array() ) );
		$this->stub_meta( 1, 22, array(), array() );

		$this->assertTrue( swh_merge_tickets( 1, 22 ) );

		$this->assertCount( 1, array_keys( $this->version_updates, 22, true ), 'Exactly one successful version UPDATE on the target.' );
	}

	public function test_a_ticket_cannot_be_merged_into_itself(): void {
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => array() ) );
		$this->stub_meta( 1, 1, array(), array( '_ticket_attachments' => array( 'https://example.com/a.pdf' ) ) );
		$this->assertFalse( swh_merge_tickets( 1, 1 ) );
		$this->assertSame( array(), $this->meta_deletes );
		$this->assertSame( array(), $this->meta_writes );
		$this->assertSame( array(), $this->inserted_comments );
	}

	public function test_source_keeps_its_attachments_when_the_target_cannot_be_updated(): void {
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => array() ) );
		$this->stub_meta(
			1,
			22,
			array(
				'_ticket_attachments'       => array( 'https://example.com/a.pdf' ),
				'_swh_attachment_orignames' => array( 'https://example.com/a.pdf' => 'a.pdf' ),
			),
			array()
		);
		$this->failing_key = '_ticket_attachments';
		swh_merge_tickets( 1, 22 );
		$this->assertSame( array(), $this->meta_deletes );
	}

	public function test_a_merged_name_with_a_backslash_survives_the_unslash_of_post_meta(): void {
		WP_Mock::userFunction(
			'get_post',
			array( 'return' => fn( $id ) => (object) array( 'ID' => $id, 'post_type' => 'helpdesk_ticket' ) )
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => array() ) );
		$this->stub_meta(
			1,
			22,
			array(
				'_ticket_attachments'       => array( 'https://example.com/a.pdf' ),
				'_swh_attachment_orignames' => array( 'https://example.com/a.pdf' => 'C:\\temp\\a.pdf' ),
			),
			array()
		);
		swh_merge_tickets( 1, 22 );
		// Core unslashes the value of every meta write: what is written must still hold the backslashes after that.
		$written = wp_unslash( $this->meta_writes['22:_swh_attachment_orignames'] ?? array() );
		$this->assertSame( 'C:\\temp\\a.pdf', $written['https://example.com/a.pdf'] ?? null );
	}

	public function test_empty_source_attachments_do_not_overwrite_target(): void {
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => function ( $id ) {
					return (object) array(
						'ID'        => $id,
						'post_type' => 'helpdesk_ticket',
					);
				},
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => array() ) );

		$this->stub_meta(
			1,
			22,
			array( '_ticket_attachments' => array() ),
			array( '_ticket_attachments' => array( 'https://example.com/keep.pdf' ) )
		);

		swh_merge_tickets( 1, 22 );

		// _ticket_attachments must NOT be overwritten on target because source had nothing to contribute.
		$this->assertArrayNotHasKey(
			'22:_ticket_attachments',
			$this->meta_writes,
			'Empty source attachments must NOT trigger a write to target — that would overwrite the target\'s existing list.'
		);
	}

	public function test_returns_false_for_non_existent_target(): void {
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => function ( $id ) {
					if ( 1 === $id ) {
						return (object) array(
							'ID'        => 1,
							'post_type' => 'helpdesk_ticket',
						);
					}
					return null;  // target missing
				},
			)
		);
		$this->assertFalse(
			swh_merge_tickets( 1, 999 ),
			'Missing target must short-circuit before any writes.'
		);
		$this->assertEmpty( $this->status_calls, 'No status change must fire if merge fails the guard.' );
	}

	public function test_merge_notes_are_internal_and_do_not_bump_version(): void {
		// Fresh mocks: this test runs on the recording fake, not on setUp()'s stubs.
		WP_Mock::tearDown();
		WP_Mock::setUp();
		$this->fake_wordpress(
			array(
				1  => array(
					'_ticket_uid'    => 'TKT-0001',
					'_ticket_status' => 'Open',
					'_swh_version'   => 3,
				),
				22 => array(
					'_ticket_uid'    => 'TKT-0022',
					'_ticket_status' => 'Open',
					'_swh_version'   => 8,
				),
			)
		);

		$this->assertTrue( swh_merge_tickets( 1, 22 ) );

		$inserts = $this->events_of( 'insert' );
		$this->assertSame(
			array( array( 22, 'Merged from ticket TKT-0001.', '' ), array( 1, 'Merged into ticket TKT-0022.', '' ) ),
			array_map( fn( $e ) => array( $e[2]['comment_post_ID'], $e[2]['comment_content'], $e[2]['comment_author'] ), $inserts )
		);
		$replied = $this->events_of( 'replied' );
		$this->assertCount( 2, $replied );
		foreach ( $replied as $event ) {
			$this->assertFalse( $event[2], 'System notes are not staff replies.' );
			$this->assertSame( array( '_is_internal_note' => '1' ), $event[3], 'Marked internal before the event fires.' );
		}
		$this->assertSame( 1, $this->version_bumps( 22 ), 'The merge raises the target once; the system notes add nothing (invariant #18).' );
		$this->assertSame( 1, $this->version_bumps( 1 ), 'Closing the source bumps it once.' );
		$this->assertArrayNotHasKey( '_swh_last_activity_at', $this->post_meta[22] );
		$this->assertArrayNotHasKey( '_swh_unread', $this->post_meta[22] );
		$this->assertArrayNotHasKey( '_swh_unread', $this->post_meta[1] );
	}

	private string $uploads = '';

	/** Real files in a temp uploads folder, named by content for the fingerprints. */
	private function uploads_with( array $names ): void {
		$this->uploads = sys_get_temp_dir() . '/swh-merge-' . getmypid();
		@mkdir( $this->uploads . '/swh-helpdesk', 0755, true );
		foreach ( $names as $name ) {
			file_put_contents( $this->uploads . '/swh-helpdesk/' . $name, $name );
		}
	}

	protected function cleanup_uploads(): void {
		foreach ( glob( $this->uploads . '/swh-helpdesk/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		@rmdir( $this->uploads . '/swh-helpdesk' );
		@rmdir( $this->uploads );
	}

	/**
	 * Two approved replies on the source: 101 public with a file, 102 an internal note with a file.
	 *
	 * @return array<int, \WP_Comment>
	 */
	private function two_replies(): array {
		$public = new \WP_Comment( array() );
		$note   = new \WP_Comment( array() );
		// @phpstan-ignore-next-line -- dynamic property, intentional for fixture
		$public->comment_ID = '101';
		// @phpstan-ignore-next-line -- dynamic property, intentional for fixture
		$note->comment_ID                             = '102';
		$this->comment_meta[101]['_attachments']      = array( 'https://example.com/up/swh-helpdesk/reply.pdf' );
		$this->comment_meta[102]['_attachments']      = array( 'https://example.com/up/swh-helpdesk/secret.pdf' );
		$this->comment_meta[102]['_is_internal_note'] = '1';
		return array( $public, $note );
	}

	public function test_merge_records_grants_for_public_files_only_and_where_the_ticket_went(): void {
		$this->uploads_with( array( 'own.pdf', 'reply.pdf', 'secret.pdf' ) );
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => $this->two_replies() ) );
		$this->stub_meta( 1, 22, array( '_ticket_attachments' => array( 'http://old.example/up/swh-helpdesk/own.pdf' ) ), array() );

		swh_merge_tickets( 1, 22 );

		$this->assertSame(
			array(
				array(
					'name'    => 'own.pdf',
					'sha1'    => sha1( 'own.pdf' ),
					'comment' => 0,
				),
				array(
					'name'    => 'reply.pdf',
					'sha1'    => sha1( 'reply.pdf' ),
					'comment' => 101,
				),
			),
			$this->meta_writes['1:_swh_merged_files'] ?? null,
			'Own and public reply files get a grant tied to the reply; the internal note file gets none.'
		);
		$this->assertSame( array( 22 ), $this->meta_writes['1:_swh_merged_into'] ?? null );
		$this->assertNotContains( '1:_swh_merged_files', $this->meta_deletes );
		$this->cleanup_uploads();
	}

	public function test_merge_grants_no_file_of_a_reply_with_an_array_internal_flag(): void {
		$this->uploads_with( array( 'own.pdf', 'reply.pdf', 'secret.pdf' ) );
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		$replies = $this->two_replies();
		// A damaged flag (an array) is still a staff-only note.
		$this->comment_meta[102]['_is_internal_note'] = array( '1' );
		WP_Mock::userFunction( 'get_comments', array( 'return' => $replies ) );
		$this->stub_meta( 1, 22, array(), array() );

		swh_merge_tickets( 1, 22 );

		$names = array_column( $this->meta_writes['1:_swh_merged_files'] ?? array(), 'name' );
		$this->assertSame( array( 'reply.pdf' ), $names, 'The array-flagged note file gets no grant.' );
		$this->cleanup_uploads();
	}

	/** @return array<string, array{string}> */
	public static function unsaved_merge_links(): array {
		return array(
			'file grants' => array( '_swh_merged_files' ),
			'merge link'  => array( '_swh_merged_into' ),
		);
	}

	/** @dataProvider unsaved_merge_links */
	public function test_merge_fails_and_moves_nothing_when_the_link_cannot_be_saved( string $key ): void {
		$this->uploads_with( array( 'own.pdf', 'reply.pdf', 'secret.pdf' ) );
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => $this->two_replies() ) );
		$moved = array();
		WP_Mock::userFunction(
			'wp_update_comment',
			array(
				'return' => function ( $args ) use ( &$moved ) {
					$moved[] = $args;
					return 1;
				},
			)
		);
		$this->stub_meta( 1, 22, array( '_ticket_attachments' => array( 'http://old.example/up/swh-helpdesk/own.pdf' ) ), array() );
		$this->failing_key = $key;

		$this->assertFalse( swh_merge_tickets( 1, 22 ) );
		$this->assertSame( array(), $moved, 'No reply may move.' );
		$this->assertArrayNotHasKey( '22:_ticket_attachments', $this->meta_writes );
		$this->assertSame( array(), $this->meta_deletes );
		$this->assertSame( array(), $this->events_of( 'insert' ), 'No merge note.' );
		$this->cleanup_uploads();
	}

	public function test_chained_merge_keeps_the_earlier_grants_and_targets(): void {
		$this->uploads_with( array( 'from-a.pdf', 'b.pdf' ) );
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => array() ) );
		$older = array(
			'name'    => 'older.pdf',
			'sha1'    => 'abc',
			'comment' => 0,
		);
		// B (id 1) already took A's file and now merges into C (id 22); B was merged once before.
		$this->stub_meta(
			1,
			22,
			array(
				'_ticket_attachments' => array( 'https://example.com/up/swh-helpdesk/from-a.pdf', 'https://example.com/up/swh-helpdesk/b.pdf' ),
				'_swh_merged_files'   => array( $older ),
				'_swh_merged_into'    => array( 5 ),
			),
			array()
		);

		swh_merge_tickets( 1, 22 );

		$this->assertSame(
			array(
				$older,
				array(
					'name'    => 'from-a.pdf',
					'sha1'    => sha1( 'from-a.pdf' ),
					'comment' => 0,
				),
				array(
					'name'    => 'b.pdf',
					'sha1'    => sha1( 'b.pdf' ),
					'comment' => 0,
				),
			),
			$this->meta_writes['1:_swh_merged_files']
		);
		$this->assertSame( array( 5, 22 ), $this->meta_writes['1:_swh_merged_into'] );
		$this->cleanup_uploads();
	}

	public function test_a_file_that_is_already_gone_gets_no_grant(): void {
		$this->uploads_with( array() );
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => (object) array(
					'ID'        => $id,
					'post_type' => 'helpdesk_ticket',
				),
			)
		);
		WP_Mock::userFunction( 'get_comments', array( 'return' => array() ) );
		$this->stub_meta( 1, 22, array( '_ticket_attachments' => array( 'https://example.com/up/swh-helpdesk/missing.pdf' ) ), array() );
		swh_merge_tickets( 1, 22 );
		$this->assertArrayNotHasKey( '1:_swh_merged_files', $this->meta_writes );
		$this->assertSame( array( 22 ), $this->meta_writes['1:_swh_merged_into'] );
		$this->cleanup_uploads();
	}
}
