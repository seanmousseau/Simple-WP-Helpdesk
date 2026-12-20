<?php
/**
 * Deleting a ticket for good deletes its files, through core's own delete, in every way core offers.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Files;

use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group files
 */
class PermanentDeleteTest extends DbTestCase {

	/** @var string[] Files created by a test, removed in tear_down(). */
	private array $created = array();

	public function tear_down(): void {
		foreach ( $this->created as $path ) {
			is_file( $path ) && unlink( $path );
		}
		parent::tear_down();
	}

	/** Puts a file in the plugin's folder and returns its URL. */
	private function file( string $name ): string {
		$dir = wp_get_upload_dir()['basedir'] . '/swh-helpdesk';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . $name, 'CLAUDE-TEST' );
		$this->created[] = $dir . '/' . $name;
		return wp_get_upload_dir()['baseurl'] . '/swh-helpdesk/' . $name;
	}

	private function path( string $name ): string {
		return wp_get_upload_dir()['basedir'] . '/swh-helpdesk/' . $name;
	}

	/** @param string[] $urls Attachment URLs of the ticket. */
	private function ticket( array $urls ): int {
		$id = $this->track_post(
			(int) wp_insert_post(
				array(
					'post_type'   => 'helpdesk_ticket',
					'post_status' => 'publish',
					'post_title'  => 'CLAUDE-TEST-files',
				)
			)
		);
		update_post_meta( $id, '_ticket_attachments', $urls );
		return $id;
	}

	private function reply( int $ticket_id, string $url, bool $note ): void {
		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID' => $ticket_id,
				'comment_type'    => 'helpdesk_reply',
				'comment_content' => 'CLAUDE-TEST-reply',
			)
		);
		add_comment_meta( $comment_id, '_attachments', array( $url ) );
		$note && add_comment_meta( $comment_id, '_is_internal_note', '1' );
	}

	public function test_wp_delete_post_deletes_the_files_of_the_ticket_and_every_reply(): void {
		$id = $this->ticket( array( $this->file( 'CLAUDE-TEST-root.txt' ) ) );
		$this->reply( $id, $this->file( 'CLAUDE-TEST-reply.txt' ), false );
		$this->reply( $id, $this->file( 'CLAUDE-TEST-note.txt' ), true );
		$other = $this->ticket( array( $this->file( 'CLAUDE-TEST-other.txt' ) ) );

		$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $id, true ) );

		foreach ( array( 'root', 'reply', 'note' ) as $name ) {
			$this->assertFileDoesNotExist( $this->path( "CLAUDE-TEST-$name.txt" ) );
		}
		$this->assertFileExists( $this->path( 'CLAUDE-TEST-other.txt' ) );
		$this->assertNotNull( get_post( $other ) );
	}

	public function test_a_file_shared_with_another_ticket_stays_until_the_last_one_goes(): void {
		$url   = $this->file( 'CLAUDE-TEST-shared.txt' );
		$first = $this->ticket( array( $url ) );
		$last  = $this->ticket( array( $url ) );

		wp_delete_post( $first, true );
		$this->assertFileExists( $this->path( 'CLAUDE-TEST-shared.txt' ) );
		wp_delete_post( $last, true );
		$this->assertFileDoesNotExist( $this->path( 'CLAUDE-TEST-shared.txt' ) );
	}

	public function test_trashing_and_restoring_keeps_the_file_and_emptying_the_trash_deletes_it(): void {
		$id = $this->ticket( array( $this->file( 'CLAUDE-TEST-trash.txt' ) ) );

		wp_trash_post( $id );
		$this->assertFileExists( $this->path( 'CLAUDE-TEST-trash.txt' ) );
		wp_untrash_post( $id );
		$this->assertFileExists( $this->path( 'CLAUDE-TEST-trash.txt' ) );
		wp_trash_post( $id );
		wp_delete_post( $id, true );
		$this->assertFileDoesNotExist( $this->path( 'CLAUDE-TEST-trash.txt' ) );
	}

	public function test_the_tools_entry_point_still_deletes_the_ticket_and_its_files_once(): void {
		$id = $this->ticket( array( $this->file( 'CLAUDE-TEST-tool.txt' ) ) );
		$this->assertTrue( swh_delete_ticket_and_files( $id ) );
		$this->assertFileDoesNotExist( $this->path( 'CLAUDE-TEST-tool.txt' ) );
		$this->assertNull( get_post( $id ) );
	}
}
