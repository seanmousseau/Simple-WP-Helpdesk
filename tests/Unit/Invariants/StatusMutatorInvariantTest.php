<?php
/**
 * Invariant: direct writes to the _ticket_status meta key are not allowed outside
 * an explicit allow-list. All other status transitions must go through
 * swh_set_ticket_status() which fires the lifecycle hooks and bumps the row version.
 *
 * @see docs/internal/design-document.md — invariant table, status mutator
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Unit\Invariants;

class StatusMutatorInvariantTest extends SourceScanTestCase {

	/**
	 * Every direct write to _ticket_status meta is on the allow-list.
	 *
	 * Adding a new call site is a deliberate decision: it skips the lifecycle
	 * hooks (swh_ticket_status_changed, swh_ticket_closed, swh_ticket_reopened),
	 * the email dispatch, the SLA recalculation, and the optimistic-locking
	 * version bump. The only legitimate bypass is initial ticket creation,
	 * where there is no prior status to transition from.
	 *
	 * If this test fails with an unexpected match: refactor the new call to use
	 * swh_set_ticket_status() instead. If you genuinely need a new bypass,
	 * update this allow-list and explain why in the commit message.
	 */
	public function test_status_meta_writes_are_allow_listed(): void {
		$pattern = '/(update_post_meta|add_post_meta)\s*\([^,]+,\s*[\'"]_ticket_status[\'"]/';
		// Allow-list:
		//   frontend/class-shortcode.php:241 — initial ticket creation (no prior status).
		//   includes/helpers.php:403        — body of swh_set_ticket_status() itself.
		// Line shifted from 281 → 287 in v4.0.3 (#471) when 6 CSAT default keys were
		// added to swh_get_defaults() above it; swh_set_ticket_status() body unchanged.
		// Line shifted 287 → 362 in v4.2.3 (#596) when the test-email registry was added above it.
		// Line shifted 362 → 385 in 4.2.3 (#630) when swh_do_ticket_action() was added above it.
		// Line shifted 406 → 403 in 4.3.0 (#678) when the closed-status lookup moved to swh_closed_statuses().
		$allow = array(
			'frontend/class-shortcode.php:241',
			'includes/helpers.php:403',
		);
		$this->assertSourceMatchesAllowList(
			$allow,
			$pattern,
			'Direct _ticket_status meta writes must go through swh_set_ticket_status() (see design-document.md). '
				. 'Initial-create at shortcode.php:241 is the only allowed bypass.'
		);
	}
}
