<?php
declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\VersionWpdb;
use WP_Mock;

require_once dirname( __DIR__ ) . '/Support/VersionWpdb.php';

/**
 * Baseline regression coverage for {@see swh_update_ticket_fields()} — the
 * context-neutral mutation helper extracted from `swh_save_ticket_data()` in
 * v4.1.0 Phase 3.
 *
 * The helper is the single canonical mutation choke point. These tests lock
 * the observable behaviour the legacy admin save path used to produce inline:
 *
 *  - Status mutations route through `swh_set_ticket_status()` (which writes
 *    `_ticket_status`, bumps `_swh_version`, and fires the lifecycle hooks).
 *  - Priority writes touch `_ticket_priority`.
 *  - Assignee writes touch `_ticket_assigned_to` and fire `swh_ticket_assigned`.
 *  - Invalid values are rejected without writes (whitelist match against
 *    `swh_get_statuses()` / `swh_get_priorities()` / role list).
 *  - Resolved-timestamp bookkeeping mirrors the legacy logic.
 *
 * Strategy: load the real `helpers.php` (so `swh_get_statuses`, the meta
 * accessors, and `swh_set_ticket_status` resolve to real implementations) and
 * stub the lower-level WP API surface (`get_post_meta`, `update_post_meta`,
 * `get_option`, …). This gives a faithful integration of the helper without a
 * full WP test bootstrap, while keeping every observable side effect lockable
 * via `WP_Mock`.
 */
final class UpdateTicketFieldsTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	/** @var array<int,int> Stored `_swh_version` by ticket ID; a ticket not listed reads '0'. */
	private array $versions = array();

	protected function setUp(): void {
		WP_Mock::setUp();

		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketTransaction.php';
		require_once SWH_PLUGIN_DIR . 'includes/ticket-update-fields.php';

		// Real swh_get_statuses/swh_get_priorities ultimately call get_option.
		WP_Mock::userFunction( 'get_option', array(
			'return' => function ( string $key, $default = false ) {
				switch ( $key ) {
					case 'swh_ticket_statuses':
						return 'Open, In Progress, Resolved, Closed';
					case 'swh_ticket_priorities':
						return 'Low, Medium, High, Urgent';
					case 'swh_resolved_status':
						return 'Resolved';
					case 'swh_settings_general':
						return array(
							'ticket_statuses'   => 'Open, In Progress, Resolved, Closed',
							'ticket_priorities' => 'Low, Medium, High, Urgent',
							'resolved_status'   => 'Resolved',
							'closed_status'     => 'Closed',
						);
					default:
						return $default;
				}
			},
		) );
		WP_Mock::userFunction( 'apply_filters', array( 'return' => function ( $tag, $value ) { return $value; } ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => function ( $tag, $args ) { return $args[0]; } ) );
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		WP_Mock::userFunction( '_deprecated_hook', array( 'return' => null ) );
		// TicketVersion::bump() changes the version in one SQL statement and reads it back.
		// Allow the version-read fallback to succeed in every test.
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = new VersionWpdb( fn(): int => 1 );
		\SWH\Concurrency\TicketVersion::forget_claims();
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_post_meta', array(
			'args'   => array( \WP_Mock\Functions::type( 'int' ), '_swh_version', true ),
			'return' => fn( int $id ) => (string) ( $this->versions[ $id ] ?? '0' ),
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

	// -----------------------------------------------------------------------
	// Test fixtures
	// -----------------------------------------------------------------------

	/**
	 * Set up the minimum stubs every test needs — a valid helpdesk_ticket
	 * post lookup plus the meta reads the helper depends on. Returns the
	 * mocked post object so individual tests can override fields if needed.
	 */
	private function stub_ticket( int $id = 42, string $old_status = 'Open', int $old_assignee = 0 ): object {
		$post = (object) array(
			'ID'        => $id,
			'post_type' => 'helpdesk_ticket',
		);
		WP_Mock::userFunction( 'get_post', array( 'args' => array( $id ), 'return' => $post ) );
		WP_Mock::userFunction( 'get_post_meta', array(
			'args'   => array( $id, '_ticket_status', true ),
			'return' => $old_status,
		) );
		WP_Mock::userFunction( 'get_post_meta', array(
			'args'   => array( $id, '_ticket_assigned_to', true ),
			'return' => $old_assignee,
		) );
		// `_swh_last_activity_at` write happens unconditionally on status change.
		WP_Mock::userFunction( 'update_post_meta', array(
			'args' => array( $id, '_swh_last_activity_at', \WP_Mock\Functions::type( 'int' ) ),
		) );
		return $post;
	}

	// -----------------------------------------------------------------------
	// Status — routes through swh_set_ticket_status (writes _ticket_status)
	// -----------------------------------------------------------------------

	public function test_status_change_writes_ticket_status_meta(): void {
		$this->stub_ticket( 42, 'Open' );
		// The single load-bearing side effect: _ticket_status is written.
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_ticket_status', 'In Progress' ),
			'times' => 1,
		) );
		// Allow resolved-timestamp branch to be a no-op for Open → In Progress.
		WP_Mock::userFunction( 'delete_post_meta', array( 'times' => 0 ) );

		$result = swh_update_ticket_fields( 42, array( 'status' => 'In Progress' ) );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( array(), $result['errors'] );
		$this->assertContains( 'status', $result['applied'] );
	}

	public function test_status_rejected_when_not_in_configured_list(): void {
		$this->stub_ticket( 42, 'Open' );

		$result = swh_update_ticket_fields( 42, array( 'status' => 'Bogus' ) );

		$this->assertFalse( $result['ok'] );
		$this->assertArrayHasKey( 'status', $result['errors'] );
		$this->assertNotContains( 'status', $result['applied'] );
	}

	// -----------------------------------------------------------------------
	// Priority
	// -----------------------------------------------------------------------

	public function test_priority_write_when_value_allowed(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_ticket_priority', 'High' ),
			'times' => 1,
		) );

		$result = swh_update_ticket_fields( 42, array( 'priority' => 'High' ) );

		$this->assertTrue( $result['ok'] );
		$this->assertContains( 'priority', $result['applied'] );
	}

	public function test_priority_rejected_when_not_in_configured_list(): void {
		$this->stub_ticket( 42 );

		$result = swh_update_ticket_fields( 42, array( 'priority' => 'Bogus' ) );

		$this->assertFalse( $result['ok'] );
		$this->assertArrayHasKey( 'priority', $result['errors'] );
	}

	/**
	 * #532 — priority matching is case-insensitive; the stored value is the
	 * operator-configured label (canonical casing).
	 *
	 * @dataProvider provide_priority_aliases
	 */
	public function test_priority_case_insensitive_resolves_to_configured_label( string $input ): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_ticket_priority', 'Medium' ),
			'times' => 1,
		) );

		$result = swh_update_ticket_fields( 42, array( 'priority' => $input ) );

		$this->assertTrue( $result['ok'], 'priority "' . $input . '" should validate' );
		$this->assertContains( 'priority', $result['applied'] );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function provide_priority_aliases(): array {
		return array(
			'lowercase' => array( 'medium' ),
			'allcaps'   => array( 'MEDIUM' ),
			'titlecase' => array( 'Medium' ),
		);
	}

	// -----------------------------------------------------------------------
	// Assignee — admin/technician role gate + swh_ticket_assigned action
	// -----------------------------------------------------------------------

	public function test_assignee_write_fires_action_on_change(): void {
		$this->stub_ticket( 42, 'Open', 0 );

		$user = (object) array( 'roles' => array( 'technician' ) );
		WP_Mock::userFunction( 'get_userdata', array( 'args' => array( 7 ), 'return' => $user ) );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_ticket_assigned_to', 7 ),
			'times' => 1,
		) );
		WP_Mock::expectAction( 'swh_ticket_assigned', 42, 0, 7 );

		$result = swh_update_ticket_fields( 42, array( 'assignee' => 7 ) );

		$this->assertTrue( $result['ok'] );
		$this->assertContains( 'assignee', $result['applied'] );
	}

	public function test_inside_a_versioned_write_the_assigned_action_is_queued_then_fires_after_the_commit(): void {
		$this->stub_ticket( 42, 'Open', 0 );
		$user = (object) array( 'roles' => array( 'technician' ) );
		WP_Mock::userFunction( 'get_userdata', array( 'args' => array( 7 ), 'return' => $user ) );
		WP_Mock::userFunction( 'update_post_meta', array( 'args' => array( 42, '_ticket_assigned_to', 7 ) ) );
		$fired = array();
		WP_Mock::userFunction( 'do_action_ref_array', array( 'return' => function ( $tag, $args ) use ( &$fired ) {
			$fired[] = array( $tag, $args );
		} ) );
		// A run for the ticket is open (its transaction is not under test here, only the queue).
		$stack = new \ReflectionProperty( \SWH\Concurrency\TicketTransaction::class, 'stack' );
		$stack->setValue( null, array( array( 'id' => 42, 'ticket' => 42, 'done' => false, 'queue' => array() ) ) );

		try {
			swh_update_ticket_fields( 42, array( 'assignee' => 7 ) );
			$this->assertSame( array(), $fired, 'Queued, not fired, while the write runs.' );
			( new \ReflectionMethod( \SWH\Concurrency\TicketTransaction::class, 'replay' ) )->invoke( null, 0 ); // What run() does after the COMMIT.
			$this->assertSame( array( array( 'swh_ticket_assigned', array( 42, 0, 7 ) ) ), $fired );
		} finally {
			\SWH\Concurrency\TicketTransaction::use_probe( null );
		}
	}

	public function test_assignee_rejected_when_role_is_not_admin_or_technician(): void {
		$this->stub_ticket( 42 );

		$user = (object) array( 'roles' => array( 'subscriber' ) );
		WP_Mock::userFunction( 'get_userdata', array( 'args' => array( 99 ), 'return' => $user ) );

		$result = swh_update_ticket_fields( 42, array( 'assignee' => 99 ) );

		$this->assertFalse( $result['ok'] );
		$this->assertArrayHasKey( 'assignee', $result['errors'] );
	}

	public function test_assignee_zero_clears_meta(): void {
		$this->stub_ticket( 42, 'Open', 7 );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_ticket_assigned_to', '' ),
			'times' => 1,
		) );
		WP_Mock::expectAction( 'swh_ticket_assigned', 42, 7, 0 );

		$result = swh_update_ticket_fields( 42, array( 'assignee' => 0 ) );

		$this->assertTrue( $result['ok'] );
	}

	// -----------------------------------------------------------------------
	// Resolved-timestamp bookkeeping
	// -----------------------------------------------------------------------

	public function test_resolved_timestamp_stamped_when_transitioning_to_resolved(): void {
		$this->stub_ticket( 42, 'Open' );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args' => array( 42, '_ticket_status', 'Resolved' ),
		) );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_resolved_timestamp', \WP_Mock\Functions::type( 'int' ) ),
			'times' => 1,
		) );

		$result = swh_update_ticket_fields( 42, array( 'status' => 'Resolved' ) );

		$this->assertTrue( $result['ok'] );
	}

	public function test_resolved_timestamp_cleared_when_leaving_resolved(): void {
		$this->stub_ticket( 42, 'Resolved' );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args' => array( 42, '_ticket_status', 'Open' ),
		) );
		WP_Mock::userFunction( 'delete_post_meta', array(
			'args'  => array( 42, '_resolved_timestamp' ),
			'times' => 1,
		) );

		$result = swh_update_ticket_fields( 42, array( 'status' => 'Open' ) );

		$this->assertTrue( $result['ok'] );
	}

	// -----------------------------------------------------------------------
	// Guards
	// -----------------------------------------------------------------------

	public function test_returns_error_for_zero_id(): void {
		$result = swh_update_ticket_fields( 0, array( 'status' => 'Open' ) );
		$this->assertFalse( $result['ok'] );
		$this->assertArrayHasKey( 'ticket_id', $result['errors'] );
	}

	public function test_returns_error_when_post_is_not_a_helpdesk_ticket(): void {
		WP_Mock::userFunction( 'get_post', array(
			'args'   => array( 42 ),
			'return' => (object) array( 'ID' => 42, 'post_type' => 'post' ),
		) );
		$result = swh_update_ticket_fields( 42, array( 'status' => 'Open' ) );
		$this->assertFalse( $result['ok'] );
		$this->assertArrayHasKey( 'ticket_id', $result['errors'] );
	}

	public function test_empty_patch_is_a_noop_success(): void {
		$this->stub_ticket( 42 );
		$result = swh_update_ticket_fields( 42, array() );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( array(), $result['applied'] );
	}

	/** A request that claimed the version has already raised it: a status change must not raise it again. */
	public function test_status_change_does_not_bump_when_the_request_claimed_the_version(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'do_action', array( 'return' => null ) );

		\SWH\Concurrency\TicketVersion::claim( 42, 0 ); // The stub reports one changed row.
		$claim_queries = count( $GLOBALS['wpdb']->queries );
		swh_update_ticket_fields( 42, array( 'status' => 'Resolved' ) );

		$this->assertCount( $claim_queries, $GLOBALS['wpdb']->queries, 'The claim was the only version change.' );
	}

	/**
	 * The pre-claim validator rejects exactly the fields the helper rejects.
	 *
	 * Not covered, by design: `body`, `requester_name` and `cc_emails` are never rejected (a bad CC entry is
	 * dropped, not refused), and a `wp_update_post()` failure (`post`) cannot be predicted before the write.
	 *
	 * @dataProvider validator_parity_cases
	 *
	 * @param array<string,mixed> $fields      Fields sent to both.
	 * @param string              $term        What `get_term()` returns for a category: 'none' (not asked), 'false', 'error' or 'valid'.
	 * @param string              $user        What `get_userdata()` returns for an assignee: 'none' (not asked), 'false' or a role.
	 * @param list<string>        $rejected    The fields both must reject.
	 */
	public function test_validator_and_helper_reject_the_same_fields( array $fields, string $term, string $user, array $rejected ): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'do_action', array( 'return' => null ) );
		WP_Mock::userFunction( 'do_action_ref_array', array( 'return' => null ) );
		WP_Mock::userFunction( 'wp_set_post_terms', array( 'return' => array() ) );
		WP_Mock::userFunction( 'sanitize_email', array( 'return' => fn( string $e ): string => trim( $e ) ) );
		WP_Mock::userFunction( 'is_email', array( 'return' => fn( string $e ): bool => false !== filter_var( $e, FILTER_VALIDATE_EMAIL ) ) );
		if ( 'none' !== $term ) {
			$terms = array(
				'false' => false,
				'error' => new \WP_Error( 'invalid_term', 'Empty Term.' ),
				'valid' => (object) array( 'term_id' => 5 ),
			);
			WP_Mock::userFunction( 'get_term', array( 'return' => $terms[ $term ] ) );
		}
		if ( 'none' !== $user ) {
			WP_Mock::userFunction(
				'get_userdata',
				array( 'return' => 'false' === $user ? false : (object) array( 'roles' => array( $user ) ) )
			);
		}

		$from_helper    = array_keys( swh_update_ticket_fields( 42, $fields )['errors'] );
		$from_validator = array_keys( swh_validate_ticket_fields( $fields ) );

		$this->assertSame( $from_helper, $from_validator );
		$this->assertSame( $rejected, $from_validator );
	}

	/** @return array<string,array{0:array<string,mixed>,1:string,2:string,3:list<string>}> */
	public function validator_parity_cases(): array {
		return array(
			'every bad field at once'          => array( array( 'status' => 'Bogus', 'priority' => 'Nope', 'assignee' => -3, 'subject' => '  ' ), 'none', 'none', array( 'status', 'priority', 'assignee', 'subject' ) ),
			'category -1'                      => array( array( 'category' => -1 ), 'none', 'none', array( 'category' ) ),
			'category 99 that is not a term'   => array( array( 'category' => 99 ), 'false', 'none', array( 'category' ) ),
			'category 99 that is a WP_Error'   => array( array( 'category' => 99 ), 'error', 'none', array( 'category' ) ),
			'category 5 that exists'           => array( array( 'category' => 5 ), 'valid', 'none', array() ),
			'requester_email empty'            => array( array( 'requester_email' => '' ), 'none', 'none', array( 'requester_email' ) ),
			'requester_email not an address'   => array( array( 'requester_email' => 'not-an-email' ), 'none', 'none', array( 'requester_email' ) ),
			'requester_email ok'               => array( array( 'requester_email' => 'ok@example.com' ), 'none', 'none', array() ),
			'assignee 7 as a subscriber'       => array( array( 'assignee' => 7 ), 'none', 'subscriber', array( 'assignee' ) ),
			'assignee 7 as an administrator'   => array( array( 'assignee' => 7 ), 'none', 'administrator', array() ),
			'assignee 7 that is not a user'    => array( array( 'assignee' => 7 ), 'none', 'false', array( 'assignee' ) ),
			'valid status, priority, assignee 0' => array( array( 'status' => 'resolved', 'priority' => 'high', 'assignee' => 0 ), 'none', 'none', array() ),
		);
	}

	public function test_status_change_bumps_when_nothing_claimed(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'do_action', array( 'return' => null ) );

		swh_update_ticket_fields( 42, array( 'status' => 'Resolved' ) );

		$updates = array_filter( $GLOBALS['wpdb']->queries, fn( string $q ): bool => str_starts_with( $q, 'UPDATE' ) );
		$this->assertCount( 1, $updates );
		$reads = array_filter( $GLOBALS['wpdb']->queries, fn( string $q ): bool => str_starts_with( $q, 'SELECT meta_id, meta_value' ) );
		$this->assertCount( 1, $reads );
	}

	/** Another process raising the version between this save's snapshot and its bump must not make it skip its own. */
	public function test_an_unversioned_save_still_bumps_when_another_process_raised_the_version_meanwhile(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );
		foreach ( array( '_ticket_priority', '_ticket_email', '_ticket_name', '_ticket_cc_emails' ) as $key ) {
			WP_Mock::userFunction( 'get_post_meta', array( 'args' => array( 42, $key, true ), 'return' => '' ) );
		}
		$this->versions[42] = 5;
		$GLOBALS['wpdb']    = new VersionWpdb( function ( int $id ): int {
			++$this->versions[ $id ];
			return 1;
		} );
		$before           = swh_ticket_fields_snapshot( 42 );
		$before['status'] = 'Closed'; // The save changed the status from Closed to Open.
		$bumps_before     = \SWH\Concurrency\TicketVersion::bumps_so_far( 42 );
		\SWH\Concurrency\TicketVersion::current( 42 ); // What a version comparison would have captured.

		++$this->versions[42]; // Another process raises the version before the helper decides.

		$this->assertTrue( swh_bump_version_if_fields_changed( 42, $before, $bumps_before ) );
		$this->assertSame( 7, $this->versions[42], 'The other process raised the version once and this request once.' );
	}

	/** A bump that failed on a database error is not counted, so the helper retries it. */
	public function test_a_failed_status_bump_is_not_counted_so_the_helper_bumps_again(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'do_action', array( 'return' => null ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );
		foreach ( array( '_ticket_priority', '_ticket_email', '_ticket_name', '_ticket_cc_emails' ) as $key ) {
			WP_Mock::userFunction( 'get_post_meta', array( 'args' => array( 42, $key, true ), 'return' => '' ) );
		}
		$before       = array( 'status' => 'Closed' ) + swh_ticket_fields_snapshot( 42 );
		$bumps_before = \SWH\Concurrency\TicketVersion::bumps_so_far( 42 );
		$GLOBALS['wpdb']->before_query = function (): void {
			$GLOBALS['wpdb']->fails = true; // The status bump's UPDATE fails.
		};

		swh_update_ticket_fields( 42, array( 'status' => 'Resolved' ) );
		$this->assertSame( $bumps_before, \SWH\Concurrency\TicketVersion::bumps_so_far( 42 ), 'A failed bump is not counted.' );

		$GLOBALS['wpdb']->fails = false;
		$this->assertTrue( swh_bump_version_if_fields_changed( 42, $before, $bumps_before ) );
	}

	/** swh_set_ticket_status() bumps inside the save: the unversioned helper must not bump a second time. */
	public function test_a_status_change_bumps_once_not_twice_for_an_unversioned_save(): void {
		$this->stub_ticket( 42 );
		WP_Mock::userFunction( 'update_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'do_action', array( 'return' => null ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );
		foreach ( array( '_ticket_priority', '_ticket_email', '_ticket_name', '_ticket_cc_emails' ) as $key ) {
			WP_Mock::userFunction( 'get_post_meta', array( 'args' => array( 42, $key, true ), 'return' => '' ) );
		}
		$before       = array( 'status' => 'Closed' ) + swh_ticket_fields_snapshot( 42 ); // Differs from the stored 'Open'.
		$bumps_before = \SWH\Concurrency\TicketVersion::bumps_so_far( 42 );

		swh_update_ticket_fields( 42, array( 'status' => 'Resolved' ) );
		$this->assertFalse( swh_bump_version_if_fields_changed( 42, $before, $bumps_before ) );

		$updates = array_filter( $GLOBALS['wpdb']->queries, fn( string $q ): bool => str_starts_with( $q, 'UPDATE' ) );
		$this->assertCount( 1, $updates );
		$this->assertSame( $bumps_before + 1, \SWH\Concurrency\TicketVersion::bumps_so_far( 42 ) );
	}
}
