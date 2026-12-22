<?php
/**
 * Invariant #20: `swh_insert_helpdesk_reply()` is the single insertion point for
 * ticket replies.
 *
 * @see docs/internal/design-document.md — invariant table, reply insertion
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Unit\Invariants;

class ReplyInsertInvariantTest extends SourceScanTestCase {

	/**
	 * Only the helper and the two callers outside the v4.2 migration may call
	 * wp_insert_comment(). Matched per file, not per line, so unrelated edits do
	 * not shift the list. Matches calls: the inbound handler also hooks the
	 * `wp_insert_comment` action.
	 */
	public function test_only_approved_files_insert_replies_directly(): void {
		$approved = array(
			'includes/class-cron.php',             // Auto-close and retention notes.
			'includes/insert-helpdesk-reply.php',  // The helper itself.
		);
		$found    = array_map(
			static fn( string $match ): string => explode( ':', $match )[0],
			$this->grep_plugin_source( '/\bwp_(?:insert|new)_comment\s*\(/' )
		);
		$this->assertSame(
			$approved,
			array_values( array_unique( $found ) ),
			'Replies must be inserted through swh_insert_helpdesk_reply() so every reply stores its metadata and fires the same events.'
		);
	}
}
