<?php
/**
 * A reply over the comment column's size is refused instead of being cut short by the database.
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
class ReplyLengthTest extends DbTestCase {

	private function ticket(): int {
		return $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-reply-length',
				)
			)
		);
	}

	private function reply_count( int $ticket_id ): int {
		return (int) get_comments(
			array(
				'post_id' => $ticket_id,
				'type'    => 'helpdesk_reply',
				'count'   => true,
			)
		);
	}

	public function test_a_reply_over_64_kb_is_refused_and_nothing_is_stored(): void {
		$ticket = $this->ticket();

		$refused = swh_insert_helpdesk_reply( $ticket, array( 'body' => str_repeat( 'a', 65536 ), 'author_user_id' => 0, 'author_name' => 'Cleo', 'dispatch_email' => false ) );

		$this->assertFalse( $refused );
		$this->assertArrayHasKey( 'body', swh_insert_helpdesk_reply_last_error() );
		$this->assertSame( 0, $this->reply_count( $ticket ) );
	}

	public function test_a_reply_of_exactly_64_kb_is_stored_whole(): void {
		$ticket = $this->ticket();

		$id = swh_insert_helpdesk_reply( $ticket, array( 'body' => str_repeat( 'a', 65535 ), 'author_name' => 'Cleo', 'dispatch_email' => false ) );

		$this->assertIsInt( $id );
		$comment = get_comment( $id );
		$this->assertSame( 65535, strlen( (string) $comment->comment_content ), 'The database must not cut the reply short.' );
	}
}
