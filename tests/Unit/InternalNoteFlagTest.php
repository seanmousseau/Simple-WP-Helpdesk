<?php
declare(strict_types=1);

namespace SWH\Tests\Unit;

use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock;
use WP_Mock\Tools\TestCase;

require_once dirname( __DIR__ ) . '/Support/ReplyPathHarness.php';

/**
 * An internal note whose flag cannot be stored must never be seen by a listener,
 * a webhook or a client (#42, review of #585): the comment is removed and nothing
 * else happens.
 */
final class InternalNoteFlagTest extends TestCase {
	use ReplyPathHarness;

	/** @var mixed */
	private $previous_wpdb;

	private string $previous_error_log = '';

	public function setUp(): void {
		parent::setUp();
		$this->previous_wpdb      = $GLOBALS['wpdb'] ?? null;
		$this->previous_error_log = (string) ini_get( 'error_log' );
	}

	public function tearDown(): void {
		ini_set( 'error_log', $this->previous_error_log );
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		parent::tearDown();
	}

	private function boot(): void {
		$this->load_reply_path_files();
		require_once SWH_PLUGIN_DIR . 'includes/class-cron.php';
		$this->fake_wordpress( array( 80 => array( '_ticket_status' => 'Open', '_ticket_email' => 'cleo@example.com', '_swh_version' => 5 ) ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
	}

	/** The flag write fails: false, a last error, the comment deleted, and no side effect at all. */
	public function test_helper_removes_note_and_stops_when_flag_cannot_be_stored(): void {
		$this->boot();
		$this->comment_meta_fails = fn( string $key ): bool => '_is_internal_note' === $key;

		$id = swh_insert_helpdesk_reply( 80, array( 'body' => 'Staff only', 'author_user_id' => 7, 'is_internal_note' => true ) );

		$this->assertFalse( $id );
		$this->assertArrayHasKey( 'comment', swh_insert_helpdesk_reply_last_error() );
		$this->assertCount( 1, $this->events_of( 'delete_comment' ), 'The comment is deleted.' );
		$this->assertTrue( $this->events_of( 'delete_comment' )[0][2], 'Deleted for good, not trashed.' );
		$this->assertSame( array(), $this->events_of( 'replied' ), 'No swh_ticket_replied.' );
		$this->assertSame( 0, $this->version_bumps( 80 ), 'No version bump.' );
		$this->assertSame( array(), $this->events_of( 'mail' ), 'No email.' );
		$this->assertSame( array(), $this->meta_events_for_ticket( 80 ), 'No ticket write of any kind.' );
	}

	/** The note can be neither marked nor deleted: one log line with the ID and no note text. */
	public function test_note_that_cannot_be_deleted_is_logged_without_its_text(): void {
		$this->boot();
		$this->comment_meta_fails   = fn( string $key ): bool => '_is_internal_note' === $key;
		$this->delete_comment_fails = true;
		$log                        = tempnam( sys_get_temp_dir(), 'swhlog' );
		ini_set( 'error_log', (string) $log );

		$id = swh_insert_helpdesk_reply( 80, array( 'body' => 'Secret staff text', 'author_user_id' => 7, 'is_internal_note' => true ) );

		$written = (string) file_get_contents( (string) $log );
		unlink( (string) $log );
		$this->assertFalse( $id );
		$this->assertSame( 1, substr_count( $written, 'could not be marked or deleted' ) );
		$this->assertStringNotContainsString( 'Secret staff text', $written );
	}

	/** A public reply, and an internal note whose flag is stored, still go through. */
	public function test_helper_still_inserts_when_flag_is_stored(): void {
		$this->boot();

		$id = swh_insert_helpdesk_reply( 80, array( 'body' => 'Staff only', 'author_user_id' => 7, 'is_internal_note' => true ) );

		$this->assertIsInt( $id );
		$this->assertSame( '1', $this->comment_meta[ $id ]['_is_internal_note'] );
		$this->assertCount( 1, $this->events_of( 'replied' ) );
	}

	/** A failing flag write must not hold a public reply back: it has no flag to write. */
	public function test_public_reply_is_not_affected(): void {
		$this->boot();
		$this->comment_meta_fails = fn( string $key ): bool => '_is_internal_note' === $key;

		$id = swh_insert_helpdesk_reply( 80, array( 'body' => 'Hello', 'author_user_id' => 7 ) );

		$this->assertIsInt( $id );
		$this->assertSame( array(), $this->events_of( 'delete_comment' ) );
	}

	/** The retention note is internal: no flag, no comment and no event. */
	public function test_retention_note_is_removed_when_flag_cannot_be_stored(): void {
		$this->boot();
		$this->comment_meta_fails = fn( string $key ): bool => '_is_internal_note' === $key;

		swh_add_retention_note( 80, 'Attachments purged' );

		$this->assertCount( 1, $this->events_of( 'delete_comment' ) );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
	}

	public function test_retention_note_without_its_marker_is_deleted_and_not_announced(): void {
		$this->boot();
		$this->comment_meta_fails = fn( string $key ): bool => '_swh_retention_note' === $key;

		swh_add_retention_note( 80, 'Attachments purged' );

		$this->assertCount( 1, $this->events_of( 'delete_comment' ) );
		$this->assertTrue( $this->events_of( 'delete_comment' )[0][2], 'Deleted for good, not trashed.' );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
	}

	public function test_retention_note_fires_once_when_flag_is_stored(): void {
		$this->boot();

		swh_add_retention_note( 80, 'Attachments purged' );

		$this->assertSame( array(), $this->events_of( 'delete_comment' ) );
		$this->assertCount( 1, $this->events_of( 'replied' ) );
		$this->assertSame( '1', $this->events_of( 'replied' )[0][3]['_is_internal_note'] );
	}

	/** The auto-close note: closing and the client email go on, the unflagged note is gone and unannounced. */
	public function test_autoclose_note_is_removed_and_unannounced_when_flag_cannot_be_stored(): void {
		$this->boot();
		$this->comment_meta_fails = fn( string $key ): bool => '_is_internal_note' === $key;
		$GLOBALS['wpdb']          = new class() {
			public string $options = 'wp_options';

			public string $postmeta = 'wp_postmeta';

			public string $last_error = '';

			public function prepare( string $sql, ...$args ): string {
				return $sql;
			}

			public function query( string $sql ): int {
				return 0;
			}

			public function get_var( string $sql ): ?string {
				return '1';
			}

			/** @return array<int, object> */
			public function get_results( string $sql ): array {
				return array( (object) array( 'meta_id' => '1', 'meta_value' => '1' ) );
			}
		};
		$this->options['swh_autoclose_days']  = 3;
		$this->options['swh_settings_general'] = array( 'resolved_status' => 'Resolved', 'closed_status' => 'Closed' );
		$this->post_meta[80]['_ticket_status'] = 'Resolved';
		$ticket                                = (object) array( 'ID' => 80, 'post_title' => 'Subject' );
		WP_Mock::userFunction( 'get_posts', array( 'return' => array( $ticket ) ) );
		WP_Mock::userFunction( 'update_meta_cache', array( 'return' => array() ) );
		WP_Mock::userFunction( 'wp_list_pluck', array( 'return' => array( 80 ) ) );

		swh_process_autoclose();

		$this->assertSame( 'Closed', $this->post_meta[80]['_ticket_status'] );
		$this->assertCount( 1, $this->events_of( 'delete_comment' ) );
		$this->assertSame( array(), $this->events_of( 'replied' ) );
	}

	/** @return array<int, array<int, mixed>> Post meta writes and deletes on one ticket. */
	private function meta_events_for_ticket( int $ticket_id ): array {
		return array_values( array_filter( $this->events, fn( $e ) => in_array( $e[0], array( 'post_meta', 'delete_post_meta' ), true ) && $ticket_id === $e[1] ) );
	}

	/** A note longer than a comment can hold is cut to the limit, at a character boundary, and still written. */
	public function test_retention_note_is_cut_to_the_limit(): void {
		$this->boot();

		swh_add_retention_note( 80, str_repeat( "\u{1F600}", 17000 ) );

		$inserted = $this->events_of( 'insert' );
		$this->assertCount( 1, $inserted, 'The note is still written.' );
		$content = $inserted[0][2]['comment_content'];
		$this->assertLessThanOrEqual( 65535, strlen( $content ) );
		$this->assertGreaterThan( 65000, strlen( $content ) );
		$this->assertTrue( mb_check_encoding( $content, 'UTF-8' ), 'No character is split.' );
	}
}
