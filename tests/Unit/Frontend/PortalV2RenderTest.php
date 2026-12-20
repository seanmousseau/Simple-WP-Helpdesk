<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Frontend;

use WP_Mock;
use PHPUnit\Framework\TestCase;

final class PortalV2RenderTest extends TestCase {
	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'frontend/class-portal.php';
	}
	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_render_thread_treats_post_body_as_first_message(): void {
		WP_Mock::userFunction( 'get_post', [
			'args'   => [ 42 ],
			'return' => (object) [
				'ID' => 42,
				'post_content' => 'Initial customer message.',
				'post_date_gmt' => '2026-05-22 10:00:00',
			],
		] );
		WP_Mock::userFunction( 'get_post_meta', [
			'args'   => [ 42, '_ticket_email', true ],
			'return' => 'bob@example.com',
		] );
		WP_Mock::userFunction( 'get_comments', [ 'return' => array() ] );
		WP_Mock::userFunction( 'metadata_exists', [ 'return' => false ] );
		foreach ( [ '_ticket_attachments', '_ticket_attachment_url', '_swh_attachment_orignames' ] as $key ) {
			WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, $key, true ], 'return' => '' ] );
		}

		$html = swh_portal_render_thread( 42 );

		$this->assertStringContainsString( 'swh-msg-customer', $html );
		$this->assertStringContainsString( 'Initial customer message.', $html );
		$this->assertStringContainsString( 'bob@example.com', $html );
	}

	public function test_render_thread_marks_staff_replies(): void {
		WP_Mock::userFunction( 'get_post', [
			'args'   => [ 42 ],
			'return' => (object) [ 'ID' => 42, 'post_content' => 'Body', 'post_date_gmt' => '2026-05-22 09:00:00' ],
		] );
		WP_Mock::userFunction( 'get_post_meta', [
			'args'   => [ 42, '_ticket_email', true ],
			'return' => 'bob@example.com',
		] );
		WP_Mock::userFunction( 'get_comments', [
			'return' => array(
				(object) [
					'comment_ID' => 101,
					'comment_author' => 'Alice',
					'comment_author_email' => 'alice@example.com',
					'comment_content' => 'Try clearing your cache.',
					'comment_date_gmt' => '2026-05-22 10:30:00',
					'user_id' => 3,
				],
			),
		] );
		WP_Mock::userFunction( 'get_comment_meta', [ 'return' => '' ] );
		WP_Mock::userFunction( 'metadata_exists', [ 'return' => false ] );
		foreach ( [ '_ticket_attachments', '_ticket_attachment_url', '_swh_attachment_orignames' ] as $key ) {
			WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, $key, true ], 'return' => '' ] );
		}

		$html = swh_portal_render_thread( 42 );

		$this->assertStringContainsString( 'swh-msg-staff', $html );
		$this->assertStringContainsString( 'Try clearing your cache.', $html );
		$this->assertStringContainsString( 'Alice', $html );
	}

	public function test_render_thread_skips_internal_notes(): void {
		WP_Mock::userFunction( 'get_post', [
			'args'   => [ 42 ],
			'return' => (object) [ 'ID' => 42, 'post_content' => 'Body', 'post_date_gmt' => '2026-05-22 09:00:00' ],
		] );
		WP_Mock::userFunction( 'get_post_meta', [
			'args'   => [ 42, '_ticket_email', true ],
			'return' => 'bob@example.com',
		] );
		WP_Mock::userFunction( 'get_comments', [
			'return' => array(
				(object) [
					'comment_ID' => 202,
					'comment_author' => 'Alice',
					'comment_author_email' => 'alice@example.com',
					'comment_content' => 'INTERNAL — do not show to customer.',
					'comment_date_gmt' => '2026-05-22 10:30:00',
					'user_id' => 3,
				],
			),
		] );
		WP_Mock::userFunction( 'get_comment_meta', [
			'args'   => [ 202, '_is_internal_note', true ],
			'return' => '1',
		] );
		WP_Mock::userFunction( 'metadata_exists', [ 'return' => false ] );
		foreach ( [ '_ticket_attachments', '_ticket_attachment_url', '_swh_attachment_orignames' ] as $key ) {
			WP_Mock::userFunction( 'get_post_meta', [ 'args' => [ 42, $key, true ], 'return' => '' ] );
		}

		$html = swh_portal_render_thread( 42 );

		$this->assertStringNotContainsString( 'INTERNAL', $html );
	}

	private const BASE = 'https://example.com/wp-content/uploads';

	/**
	 * Fakes a ticket 42 with one customer-visible reply (101) and the given post and comment meta.
	 *
	 * @param array<string,mixed>               $post_meta    Ticket meta.
	 * @param array<int,array<string,mixed>>    $comment_meta Reply meta by comment ID.
	 * @param int[]                             $replies      Comment IDs of the replies.
	 */
	private function fake_thread( array $post_meta, array $comment_meta, array $replies = array( 101 ) ): void {
		WP_Mock::userFunction( 'get_post', array( 'return' => (object) array( 'ID' => 42, 'post_content' => 'Body', 'post_date_gmt' => '2026-05-22 09:00:00' ) ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $post_meta[ $key ] ?? '' ) );
		WP_Mock::userFunction( 'get_comment_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $comment_meta[ $id ][ $key ] ?? '' ) );
		WP_Mock::userFunction( 'metadata_exists', array( 'return' => fn( $type, $id, $key ) => 'post' === $type ? array_key_exists( $key, $post_meta ) : array_key_exists( $key, $comment_meta[ $id ] ?? array() ) ) );
		WP_Mock::userFunction( 'get_comments', array( 'return' => array_map( fn( $id ) => (object) array( 'comment_ID' => $id, 'comment_author' => 'Alice', 'comment_content' => 'Reply ' . $id, 'comment_date_gmt' => '2026-05-22 10:30:00', 'user_id' => 3 ), $replies ) ) );
		WP_Mock::userFunction( 'wp_get_upload_dir', array( 'return' => array( 'baseurl' => self::BASE, 'basedir' => sys_get_temp_dir() ) ) );
		WP_Mock::userFunction( 'site_url', array( 'return' => fn( $path = '' ) => 'https://example.com' . $path ) );
		WP_Mock::userFunction( 'add_query_arg', array( 'return' => fn( $args, $url ) => $url . '?' . http_build_query( $args ) ) );
		foreach ( array( 'esc_html', 'esc_attr', 'esc_url' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ) ) );
		}
	}

	public function test_render_thread_lists_reply_attachments_with_original_names(): void {
		$url = self::BASE . '/swh-helpdesk/report-ab12.pdf';
		$this->fake_thread(
			array( '_ticket_token' => 'tok' ),
			array( 101 => array( '_attachments' => array( $url ), '_swh_reply_orignames' => array( $url => 'Quarterly <report>.pdf' ) ) )
		);

		$html = swh_portal_render_thread( 42 );

		$this->assertMatchesRegularExpression( '#<a class="swh-msg-file" href="[^"]*swh_file=report-ab12\.pdf[^"]*token=tok[^"]*"#', $html );
		$this->assertStringContainsString( '>Quarterly &lt;report&gt;.pdf</a>', $html );
		$this->assertStringContainsString( 'aria-label="Download Quarterly &lt;report&gt;.pdf"', $html );
		$this->assertStringNotContainsString( 'wp-content/uploads', $html, 'A raw uploads URL is never emitted.' );
	}

	public function test_render_thread_chip_falls_back_to_stored_name(): void {
		$url = self::BASE . '/swh-helpdesk/report-ab12.pdf';
		$this->fake_thread( array( '_ticket_token' => 'tok' ), array( 101 => array( '_attachments' => array( $url ) ) ) );

		$this->assertStringContainsString( '>report-ab12.pdf</a>', swh_portal_render_thread( 42 ) );
	}

	public function test_render_thread_never_lists_files_of_internal_or_parked_replies(): void {
		$url  = self::BASE . '/swh-helpdesk/secret-ab12.pdf';
		$meta = array( '_attachments' => array( $url ) );
		$this->fake_thread(
			array( '_ticket_token' => 'tok' ),
			array(
				101 => $meta + array( '_is_internal_note' => '1' ),
				102 => $meta + array( '_is_internal_note' => 'true' ),
				103 => $meta + array( '_swh_retention_retry_after' => '1' ),
				104 => $meta + array( '_is_internal_note' => '0' ),
			),
			array( 101, 102, 103, 104 )
		);

		$html = swh_portal_render_thread( 42 );

		foreach ( array_slice( explode( '<article', $html ), 1 ) as $article ) {
			$has_chip = str_contains( $article, 'swh-msg-file' );
			$this->assertSame( str_contains( $article, 'data-message-id="104"' ), $has_chip, 'Only the reply with flag 0 shows its chip.' );
		}
		$this->assertSame( 1, substr_count( $html, 'class="swh-msg-file"' ) );
	}

	/** @dataProvider odd_internal_flags */
	public function test_render_thread_hides_the_body_of_a_note_with_any_internal_flag( $flag ): void {
		$this->fake_thread(
			array( '_ticket_token' => 'tok' ),
			array( 101 => array( '_is_internal_note' => $flag ), 102 => array() ),
			array( 101, 102 )
		);

		$html = swh_portal_render_thread( 42 );

		$this->assertStringNotContainsString( 'Reply 101', $html, 'A staff note is never shown to the client.' );
		$this->assertStringContainsString( 'Reply 102', $html );
	}

	/** @return array<string,array{mixed}> */
	public static function odd_internal_flags(): array {
		return array( 'true' => array( 'true' ), 'yes' => array( 'yes' ), 'one' => array( '1' ), 'two' => array( '2' ), 'list' => array( array( 'x' ) ) );
	}

	public function test_a_chip_is_dropped_when_the_link_has_no_token(): void {
		$this->fake_thread( array(), array( 101 => array( '_attachments' => array( self::BASE . '/swh-helpdesk/a-ab12.pdf' ) ) ) );

		$html = swh_portal_render_thread( 42 );

		$this->assertStringNotContainsString( 'swh-msg-file', $html );
		$this->assertStringNotContainsString( 'wp-content/uploads', $html, 'A raw uploads URL is never emitted.' );
	}

	public function test_only_files_directly_in_the_plugin_folder_are_chips(): void {
		$this->fake_thread( array( '_ticket_token' => 'tok' ), array() );

		$this->assertSame( array(), swh_portal_message_files( 42, array( 'https://example.com/other/file.pdf', self::BASE . '/swh-helpdesk/sub/x.pdf' ), array() ) );
	}

	public function test_render_thread_shows_no_files_when_the_ticket_is_parked(): void {
		$url = self::BASE . '/swh-helpdesk/a-ab12.pdf';
		$this->fake_thread(
			array( '_ticket_token' => 'tok', '_ticket_attachments' => array( $url ), '_swh_retention_retry_after' => '1' ),
			array( 101 => array( '_attachments' => array( $url ) ) )
		);

		$this->assertStringNotContainsString( 'swh-msg-file', swh_portal_render_thread( 42 ) );
	}

	public function test_render_thread_lists_ticket_level_files_on_the_first_message(): void {
		$url = self::BASE . '/swh-helpdesk/first-ab12.png';
		$this->fake_thread(
			array( '_ticket_token' => 'tok', '_ticket_attachments' => array( $url ), '_swh_attachment_orignames' => array( $url => 'Screenshot.png' ) ),
			array(),
			array()
		);

		$html = swh_portal_render_thread( 42 );

		$this->assertMatchesRegularExpression( '#data-message-id="0".*>Screenshot\.png</a>#s', $html );
	}

	public function test_render_thread_returns_empty_string_for_missing_ticket(): void {
		WP_Mock::userFunction( 'get_post', [
			'args'   => [ 999 ],
			'return' => null,
		] );

		$this->assertSame( '', swh_portal_render_thread( 999 ) );
	}

	public function test_message_page_label_is_escaped(): void {
		$seen = null;
		WP_Mock::userFunction( '__', array( 'return' => fn( $t ) => 'Back to <b>ticket</b>' ) );
		WP_Mock::userFunction( 'esc_html', array( 'return' => fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ) ) );
		WP_Mock::userFunction(
			'wp_die',
			array(
				'return' => function ( $message, $title, $args ) use ( &$seen ) {
					$seen = $args;
				},
			)
		);
		swh_portal_v2_message_page( 'Done', 200, 'https://example.com/portal/' );
		$this->assertIsArray( $seen );
		$this->assertSame( 'Back to &lt;b&gt;ticket&lt;/b&gt;', $seen['link_text'] );
	}
}
