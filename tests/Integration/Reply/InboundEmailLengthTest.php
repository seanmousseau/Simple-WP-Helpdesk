<?php
/**
 * An inbound email over the comment column's size is kept, shortened, with a note; a backslash survives.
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
class InboundEmailLengthTest extends DbTestCase {

	private const NOTE_TAIL = ' bytes, and only the first part is shown.]';

	/** @var list<string> Subjects of the mails wp_mail() was asked to send. */
	private array $mails = array();

	/** @var list<string> Bodies of those mails. */
	private array $bodies = array();

	/** @var string */
	private string $previous_error_log = '';

	public function set_up(): void {
		parent::set_up();
		// The shortening is logged; keep that out of the test output.
		$this->previous_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' );
		update_option( 'swh_inbound_secret', 'CLAUDE-TEST-secret' );
		$this->mails  = array();
		$this->bodies = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[]  = (string) $atts['subject'];
				$this->bodies[] = (string) $atts['message'];
				return true;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log );
		parent::tear_down();
	}

	private function ticket( string $status = 'Closed' ): int {
		$id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-inbound-length',
				)
			)
		);
		update_post_meta( $id, '_ticket_uid', 'TKT-7001' );
		update_post_meta( $id, '_ticket_email', 'cleo@example.com' );
		update_post_meta( $id, '_ticket_status', $status );
		return $id;
	}

	/** @return array<string, mixed>|\WP_Error */
	private function receive( string $body ) {
		$request = new \WP_REST_Request( 'POST', '/swh/v1/inbound-email' );
		$request->set_header( 'Authorization', 'Bearer CLAUDE-TEST-secret' );
		$request->set_param( 'subject', 'Re: [TKT-7001] Help' );
		$request->set_param( 'sender', 'Cleo <cleo@example.com>' );
		$request->set_param( 'body-plain', $body );
		$response = swh_handle_inbound_email( $request );
		return is_wp_error( $response ) ? $response : $response->get_data();
	}

	private function stored( int $ticket_id ): string {
		$comments = get_comments( array( 'post_id' => $ticket_id, 'type' => 'helpdesk_reply' ) );
		$this->assertCount( 1, $comments );
		return $comments[0]->comment_content;
	}

	public function test_a_body_over_the_limit_is_saved_cut_with_a_shortened_note_and_staff_are_notified(): void {
		$ticket = $this->ticket();

		$result = $this->receive( str_repeat( 'a', 70001 ) );

		$this->assertTrue( $result['success'] );
		$stored = $this->stored( $ticket );
		$this->assertLessThanOrEqual( 65535, strlen( $stored ) );
		$this->assertStringEndsWith( '[Message shortened: the original was 70001' . self::NOTE_TAIL, $stored );
		$this->assertStringStartsWith( 'aaaa', $stored );
		$this->assertCount( 1, $this->mails, 'Staff are notified once.' );
		$this->assertSame( 'Open', get_post_meta( $ticket, '_ticket_status', true ), 'The ticket reopens as for a normal reply.' );
		$this->assertCount( 1, $this->bodies );
		$this->assertStringContainsString( '[Message shortened: the original was 70001', $this->bodies[0], 'Staff are told the message was shortened.' );
		$this->assertLessThan( 70001, strlen( $this->bodies[0] ), 'The mail is bounded, not the full original.' );
	}

	public function test_a_body_at_the_limit_is_saved_whole(): void {
		$ticket = $this->ticket();

		$this->receive( str_repeat( 'a', 65535 ) );

		$this->assertSame( str_repeat( 'a', 65535 ), $this->stored( $ticket ) );
		$this->assertCount( 1, $this->bodies );
		$this->assertStringNotContainsString( 'Message shortened', $this->bodies[0] );
		$this->assertStringContainsString( str_repeat( 'a', 65535 ), $this->bodies[0], 'The mail carries the whole message.' );
	}

	public function test_the_cut_never_splits_a_utf8_character(): void {
		$ticket = $this->ticket();
		// 4-byte emoji from byte 0: the cut point always falls somewhere inside one.
		$this->receive( str_repeat( "\u{1F600}", 17000 ) );

		$stored = $this->stored( $ticket );
		$this->assertTrue( mb_check_encoding( $stored, 'UTF-8' ) );
		$this->assertLessThanOrEqual( 65535, strlen( $stored ) );
		$this->assertStringContainsString( '[Message shortened: the original was 68000' . self::NOTE_TAIL, $stored );
	}

	public function test_a_cut_that_splits_an_entity_is_still_saved(): void {
		$ticket = $this->ticket();
		// Four starting offsets, so the cut lands inside an entity whatever the note's length.
		foreach ( array( '', 'a', 'aa', 'aaa' ) as $offset ) {
			$result = $this->receive( $offset . str_repeat( '&', 20000 ) );
			$this->assertTrue( $result['success'], "offset '{$offset}'" );
		}
		foreach ( get_comments( array( 'post_id' => $ticket, 'type' => 'helpdesk_reply' ) ) as $comment ) {
			$this->assertLessThanOrEqual( 65535, strlen( $comment->comment_content ) );
		}
	}

	public function test_a_backslash_in_an_inbound_email_is_stored_unchanged(): void {
		$ticket = $this->ticket( 'Open' );
		$body   = 'C:\temp\new \\server\share';

		$this->receive( $body );

		$this->assertSame( $body, $this->stored( $ticket ) );
	}
}
