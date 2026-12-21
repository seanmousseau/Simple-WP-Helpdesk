<?php
/**
 * A backslash in a reply is stored unchanged (core's comment insert removes one level of slashes).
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
class ReplyBackslashTest extends DbTestCase {

	private function ticket(): int {
		return $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-reply-backslash',
				)
			)
		);
	}

	public function test_a_reply_with_backslashes_is_stored_unchanged(): void {
		$ticket = $this->ticket();
		$body   = 'C:\temp\new <b>x\y</b>';

		$id = swh_insert_helpdesk_reply( $ticket, array( 'body' => $body, 'author_name' => 'Cleo', 'dispatch_email' => false ) );

		$this->assertIsInt( $id );
		$this->assertSame( $body, get_comment( $id )->comment_content );
	}

	public function test_a_plain_text_reply_with_backslashes_is_stored_unchanged(): void {
		$ticket = $this->ticket();
		$body   = 'C:\temp\new \\server\share';

		$id = swh_insert_helpdesk_reply( $ticket, array( 'body' => $body, 'body_is_plain_text' => true, 'author_name' => 'Cleo', 'dispatch_email' => false ) );

		$this->assertIsInt( $id );
		$this->assertSame( $body, get_comment( $id )->comment_content );
	}
}
