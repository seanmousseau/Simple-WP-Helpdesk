<?php
/**
 * Unit tests for v3.7.0 ticket lifecycle action hooks (issue #361).
 *
 * Covers the lifecycle actions dispatched through helpers in
 * includes/helpers.php so they can be exercised without spinning up the
 * surrounding admin/portal/cron environments:
 *   - swh_ticket_status_changed / swh_ticket_closed / swh_ticket_reopened
 *     (via swh_set_ticket_status())
 *   - swh_ticket_replied (via swh_fire_ticket_replied())
 *   - swh_ticket_assigned (via swh_apply_assignment_rules())
 *
 * Not covered here (deferred to E2E):
 *   - swh_sla_breached    — fires inside a cron loop; covered by the
 *     Playwright SLA section.
 *   - swh_csat_submitted  — fires from a direct do_action() inside the
 *     CSAT AJAX handler; covered by the Playwright CSAT section.
 *
 * @package Simple_WP_Helpdesk
 */

use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock\Tools\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';

/**
 * Tests that every lifecycle action fires under the documented condition
 * and stays silent under no-op conditions.
 */
class LifecycleActionsTest extends TestCase {
	use ReplyPathHarness;

	/**
	 * Load plugin helpers before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		require_once dirname( __DIR__, 2 ) . '/Support/VersionWpdb.php';
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		// v4.0.B: swh_set_ticket_status() now calls TicketVersion::bump() which
		// reads and writes _swh_version. Register permissive catch-all mocks so
		// existing lifecycle tests do not fail on unexpected argument errors.
		WP_Mock::userFunction( 'get_post_meta', [
			'args'   => [ WP_Mock\Functions::type( 'int' ), '_swh_version', true ],
			'return' => '1',
		] );
		// TicketVersion changes the version in one SQL statement; nothing here needs its result.
		$this->saved_wpdb = array( $GLOBALS['wpdb'] ?? null );
		$GLOBALS['wpdb']  = new \SWH\Tests\Support\VersionWpdb( fn(): int => 1 );
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
	}

	// -------------------------------------------------------------------------
	// swh_ticket_status_changed / swh_ticket_closed / swh_ticket_reopened
	// -------------------------------------------------------------------------

	/** Status change from Open → Closed fires status_changed and closed. */
	public function test_status_change_to_closed_fires_changed_and_closed(): void {
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_status', true )
			->andReturn( 'Open' );
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_ticket_status', 'Closed' );
		// v4.0.A: swh_set_ticket_status() also writes _swh_last_activity_at (#349).
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_swh_last_activity_at', WP_Mock\Functions::type( 'int' ) );
		// v4.0: swh_get_option('general','closed_status') reads swh_settings_general.
		WP_Mock::userFunction( 'get_option' )
			->with( 'swh_settings_general', [] )
			->andReturn( [ 'closed_status' => 'Closed' ] );

		WP_Mock::expectAction( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
		WP_Mock::expectAction( 'swh_ticket_closed', 42, 'Open' );

		swh_set_ticket_status( 42, 'Closed' );

		$this->assertConditionsMet();
	}

	/** Status change from Closed → Open fires status_changed and reopened. */
	public function test_status_change_from_closed_fires_reopened(): void {
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_status', true )
			->andReturn( 'Closed' );
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_ticket_status', 'Open' );
		// v4.0.A: swh_set_ticket_status() also writes _swh_last_activity_at (#349).
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_swh_last_activity_at', WP_Mock\Functions::type( 'int' ) );
		// v4.0: swh_get_option('general','closed_status') reads swh_settings_general.
		WP_Mock::userFunction( 'get_option' )
			->with( 'swh_settings_general', [] )
			->andReturn( [ 'closed_status' => 'Closed' ] );

		WP_Mock::userFunction( 'delete_post_meta' )->once()->with( 42, '_ticket_csat' );
		WP_Mock::expectAction( 'swh_ticket_status_changed', 42, 'Closed', 'Open' );
		WP_Mock::expectAction( 'swh_ticket_reopened', 42, 'Closed' );

		swh_set_ticket_status( 42, 'Open' );

		$this->assertConditionsMet();
	}

	/** Reopening a closed ticket clears its CSAT rating, so the next closure can be rated. */
	public function test_reopening_a_closed_ticket_clears_the_csat_rating(): void {
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_status', true )
			->andReturn( 'Closed' );
		WP_Mock::userFunction( 'update_post_meta' )->andReturn( true );
		WP_Mock::userFunction( 'get_option' )
			->with( 'swh_settings_general', [] )
			->andReturn( [ 'closed_status' => 'Closed' ] );
		WP_Mock::userFunction( 'delete_post_meta' )->once()->with( 42, '_ticket_csat' );

		swh_set_ticket_status( 42, 'In Progress' );

		$this->assertConditionsMet();
	}

	/** Closing a ticket leaves the rating alone; once the ticket is closed again a new rating is accepted. */
	public function test_closing_again_allows_a_new_rating(): void {
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_status', true )
			->andReturn( 'Open' );
		WP_Mock::userFunction( 'update_post_meta' )->andReturn( true );
		WP_Mock::userFunction( 'get_option' )
			->with( 'swh_settings_general', [] )
			->andReturn( [ 'closed_status' => 'Closed' ] );
		WP_Mock::userFunction( 'delete_post_meta' )->never();

		swh_set_ticket_status( 42, 'Closed' );

		// The reopen cleared the old rating, so the unique add (stubbed in setUp) succeeds and the hook fires.
		WP_Mock::expectAction( 'swh_csat_submitted', 42, 3 );
		$this->assertSame( 0, swh_record_csat( 42, 3 ), 'The lock query is answered by the VersionWpdb fake.' );

		$this->assertConditionsMet();
	}

	/** Status change between two non-closed statuses fires changed only. */
	public function test_intermediate_status_fires_changed_only(): void {
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_status', true )
			->andReturn( 'Open' );
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_ticket_status', 'In Progress' );
		// v4.0.A: swh_set_ticket_status() also writes _swh_last_activity_at (#349).
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_swh_last_activity_at', WP_Mock\Functions::type( 'int' ) );
		// v4.0: swh_get_option('general','closed_status') reads swh_settings_general.
		WP_Mock::userFunction( 'get_option' )
			->with( 'swh_settings_general', [] )
			->andReturn( [ 'closed_status' => 'Closed' ] );

		WP_Mock::expectAction( 'swh_ticket_status_changed', 42, 'Open', 'In Progress' );

		swh_set_ticket_status( 42, 'In Progress' );

		$this->assertConditionsMet();
	}

	/** Status set to existing value does NOT fire any action (no-op). */
	public function test_no_op_status_does_not_fire(): void {
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_status', true )
			->andReturn( 'Open' );
		WP_Mock::userFunction( 'update_post_meta' )->never();

		// No expectAction calls — none should fire.

		swh_set_ticket_status( 42, 'Open' );

		$this->assertConditionsMet();
	}

	/** Initial status set (no prior meta) writes meta but does not fire changed. */
	public function test_initial_status_set_does_not_fire_changed(): void {
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_status', true )
			->andReturn( '' );
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_ticket_status', 'Open' );
		// v4.0.A: _swh_last_activity_at is written even on first-set (#349).
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_swh_last_activity_at', WP_Mock\Functions::type( 'int' ) );

		// No expectAction — first set should be silent.

		swh_set_ticket_status( 42, 'Open' );

		$this->assertConditionsMet();
	}

	// -------------------------------------------------------------------------
	// swh_ticket_replied
	// -------------------------------------------------------------------------

	/** Comment by a user with edit_post cap reports is_staff_reply = true. */
	public function test_replied_with_staff_user_fires_with_staff_true(): void {
		WP_Mock::userFunction( 'user_can' )
			->with( 7, 'edit_post', 42 )
			->andReturn( true );

		WP_Mock::expectAction( 'swh_ticket_replied', 42, 99, true );

		swh_fire_ticket_replied( 42, 99, 7 );

		$this->assertConditionsMet();
	}

	/** Comment by an author without edit_post cap reports is_staff_reply = false. */
	public function test_replied_with_non_staff_fires_with_staff_false(): void {
		WP_Mock::userFunction( 'user_can' )
			->with( 7, 'edit_post', 42 )
			->andReturn( false );

		WP_Mock::expectAction( 'swh_ticket_replied', 42, 99, false );

		swh_fire_ticket_replied( 42, 99, 7 );

		$this->assertConditionsMet();
	}

	/** System-generated comment (author_id = 0) reports is_staff_reply = false. */
	public function test_replied_with_system_author_fires_with_staff_false(): void {
		WP_Mock::expectAction( 'swh_ticket_replied', 42, 99, false );

		swh_fire_ticket_replied( 42, 99, 0 );

		$this->assertConditionsMet();
	}

	/** Falsy comment_id short-circuits — no action fires. */
	public function test_replied_with_falsy_comment_id_does_not_fire(): void {
		// No expectAction — nothing should fire when wp_insert_comment returned 0/false.

		swh_fire_ticket_replied( 42, 0, 7 );

		$this->assertConditionsMet();
	}

	// -------------------------------------------------------------------------
	// swh_ticket_assigned (assignment-rules path)
	// -------------------------------------------------------------------------

	/** Assignment rules dispatching to a new user fires swh_ticket_assigned. */
	public function test_assignment_rules_fire_assigned_on_change(): void {
		// v4.0: swh_get_option('routing','assignment_rules') reads swh_settings_routing.
		WP_Mock::userFunction( 'get_option' )
			->with( 'swh_settings_routing', [] )
			->andReturn( [ 'assignment_rules' => [ [ 'category_term_id' => 5, 'assignee_user_id' => 11 ] ] ] );
		WP_Mock::userFunction( 'wp_get_post_terms' )
			->with( 42, 'helpdesk_category', array( 'fields' => 'ids' ) )
			->andReturn( array( 5 ) );
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_assigned_to', true )
			->andReturn( '0' );
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_ticket_assigned_to', 11 );

		WP_Mock::expectAction( 'swh_ticket_assigned', 42, 0, 11 );

		swh_apply_assignment_rules( 42 );

		$this->assertConditionsMet();
	}

	/** Assignment rules picking the same assignee does NOT fire (no-op). */
	public function test_assignment_rules_no_op_does_not_fire(): void {
		// v4.0: swh_get_option('routing','assignment_rules') reads swh_settings_routing.
		WP_Mock::userFunction( 'get_option' )
			->with( 'swh_settings_routing', [] )
			->andReturn( [ 'assignment_rules' => [ [ 'category_term_id' => 5, 'assignee_user_id' => 11 ] ] ] );
		WP_Mock::userFunction( 'wp_get_post_terms' )
			->with( 42, 'helpdesk_category', array( 'fields' => 'ids' ) )
			->andReturn( array( 5 ) );
		WP_Mock::userFunction( 'get_post_meta' )
			->with( 42, '_ticket_assigned_to', true )
			->andReturn( '11' );
		WP_Mock::userFunction( 'update_post_meta' )
			->once()
			->with( 42, '_ticket_assigned_to', 11 );

		// No expectAction — assignee unchanged.

		swh_apply_assignment_rules( 42 );

		$this->assertConditionsMet();
	}

	// -------------------------------------------------------------------------
	// swh_ticket_created — once from the form, the admin editor and REST (#565)
	//
	// These run the real code paths against the in-memory fake in
	// tests/Support/ReplyPathHarness.php and assert on the recorded events.
	// -------------------------------------------------------------------------

	/**
	 * Boot the fake WordPress with the given tickets and the files the create
	 * paths need.
	 *
	 * @param array<int, array<string, mixed>> $tickets Post meta per ticket ID.
	 */
	private function boot_create_paths( array $tickets = array() ): void {
		$this->load_reply_path_files();
		WP_Mock::userFunction( 'add_shortcode', array( 'return' => null ) );
		require_once SWH_PLUGIN_DIR . 'admin/class-ticket-editor.php';
		require_once SWH_PLUGIN_DIR . 'frontend/class-shortcode.php';
		$this->fake_wordpress( $tickets );
		foreach ( array( 'esc_html', 'esc_attr', 'esc_url', 'esc_textarea' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ) ) );
		}
		foreach ( array( 'selected', 'checked', 'wp_nonce_field', 'wp_enqueue_style', 'wp_enqueue_script', 'wp_set_post_terms' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => null ) );
		}
		WP_Mock::userFunction( 'is_email', array( 'return' => fn( $v ) => false !== strpos( (string) $v, '@' ) ) );
		WP_Mock::userFunction( 'is_user_logged_in', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => true ) );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$_POST                  = array();
		$_GET                   = array();
		$_FILES                 = array();
	}

	/** @return array<int, array<int, mixed>> Every swh_ticket_created call: [ 'action', name, args ]. */
	private function created_events(): array {
		return array_values(
			array_filter(
				$this->events_of( 'action' ),
				fn( $e ) => 'swh_ticket_created' === $e[1]
			)
		);
	}

	/** @return array<int, array<int, mixed>> Status-change actions, which must never fire on create. */
	private function status_events(): array {
		return array_values(
			array_filter(
				$this->events_of( 'action' ),
				fn( $e ) => in_array( $e[1], array( 'swh_ticket_status_changed', 'swh_ticket_closed', 'swh_ticket_reopened' ), true )
			)
		);
	}

	/** @return array<int, mixed> Meta writes for one key on one ticket, in order. */
	private function meta_writes( int $id, string $key ): array {
		$out = array();
		foreach ( $this->events_of( 'post_meta' ) as $e ) {
			if ( $id === $e[1] && $key === $e[2] ) {
				$out[] = $e[3];
			}
		}
		return $out;
	}

	/** Submit the public form with valid fields. */
	private function submit_form(): void {
		$_POST = array(
			'swh_submit_ticket' => '1',
			'swh_ticket_nonce'  => 'n',
			'ticket_name'       => 'Cleo',
			'ticket_email'      => 'cleo@example.com',
			'ticket_title'      => 'Printer down',
			'ticket_desc'       => 'It is on fire',
			'ticket_priority'   => 'High',
		);
		ob_start();
		try {
			swh_render_submission_form( array() );
		} finally {
			ob_end_clean();
		}
	}

	/** The form fires the action once, with the same keys and values listeners get today. */
	public function test_form_create_fires_created_once(): void {
		$this->boot_create_paths();
		$this->options['swh_ticket_page_id'] = 9;

		$this->submit_form();

		$fired = $this->created_events();
		$this->assertCount( 1, $fired, 'swh_ticket_created must fire exactly once.' );
		$this->assertSame( 77, $fired[0][2][0] );
		$data = $fired[0][2][1];
		$this->assertSame(
			array( 'name', 'email', 'title', 'message', 'priority', 'status', 'ticket_id', 'admin_url', 'ticket_url' ),
			array_keys( $data ),
			'The form passes the same keys, in the same order, as before.'
		);
		$this->assertSame( 'Cleo', $data['name'] );
		$this->assertSame( 'cleo@example.com', $data['email'] );
		$this->assertSame( 'Printer down', $data['title'] );
		$this->assertSame( 'It is on fire', $data['message'] );
		$this->assertSame( 'High', $data['priority'] );
		$this->assertSame( 'TKT-0077', $data['ticket_id'] );
		$this->assertSame( 'https://example.com/portal-9/?swh_ticket=77&token=tok-1', $data['ticket_url'] );
		$this->assertSame( 'https://example.com/wp-admin/edit.php?post_type=helpdesk_ticket#ticket=77', $data['admin_url'] );

		// Both emails go out before the event, as before.
		$this->assertSame( array( 'cleo@example.com swh_em_user_new_sub', 'admin@example.com swh_em_admin_new_sub' ), $this->mails() );
		$this->assertLessThan( $this->position( 'action' ), $this->position( 'mail' ) );
		$this->assertSame( array( 'tok-1' ), $this->meta_writes( 77, '_ticket_token' ) );
		$this->assertSame( array(), $this->status_events(), 'No status-changed event fires on create.' );
	}

	/** The form keeps the page URL it always stored, even with no portal page configured. */
	public function test_form_create_keeps_form_page_url_and_empty_ticket_url_when_no_link(): void {
		$this->boot_create_paths();

		$this->submit_form();

		$this->assertSame( array( 'https://example.com/form/' ), $this->meta_writes( 77, '_ticket_url' ) );
		$fired = $this->created_events();
		$this->assertCount( 1, $fired );
		$this->assertSame( 'https://example.com/form/?swh_ticket=77&token=tok-1', $fired[0][2][1]['ticket_url'] );
	}

	/** swh_get_secure_ticket_link() returning false gives an empty string, never false. */
	public function test_fire_created_uses_empty_string_when_no_portal_link(): void {
		$this->boot_create_paths( array( 55 => array( '_ticket_uid' => 'TKT-0055', '_ticket_status' => 'Open' ) ) );

		swh_fire_ticket_created( 55 );

		$fired = $this->created_events();
		$this->assertCount( 1, $fired );
		$this->assertSame( '', $fired[0][2][1]['ticket_url'] );
		$this->assertSame( 'TKT-0055', $fired[0][2][1]['ticket_id'] );
	}

	/** Values passed in win over the ones read from the ticket. */
	public function test_fire_created_lets_passed_data_win(): void {
		$this->boot_create_paths( array( 55 => array( '_ticket_uid' => 'TKT-0055', '_ticket_email' => 'a@example.com', '_ticket_status' => 'Open' ) ) );

		swh_fire_ticket_created( 55, array( 'email' => 'b@example.com', 'extra' => 'x' ) );

		$data = $this->created_events()[0][2][1];
		$this->assertSame( 'b@example.com', $data['email'] );
		$this->assertSame( 'x', $data['extra'] );
		$this->assertSame( 'Open', $data['status'] );
		$this->assertSame( 55, $this->created_events()[0][2][0] );
	}

	/** The identity helper writes nothing when a UID exists, and the portal URL only with a portal page. */
	public function test_bootstrap_identity_writes_once_and_only_url_with_portal_page(): void {
		$this->boot_create_paths( array( 60 => array(), 61 => array( '_ticket_uid' => 'TKT-0061' ) ) );

		$this->assertFalse( swh_bootstrap_ticket_identity( 61 ) );
		$this->assertSame( array(), $this->events_of( 'post_meta' ), 'An existing UID means no writes at all.' );

		$this->assertTrue( swh_bootstrap_ticket_identity( 60 ) );
		$keys = array_map( fn( $e ) => $e[2], $this->events_of( 'post_meta' ) );
		$this->assertSame( array( '_ticket_uid', '_ticket_token', '_ticket_token_created' ), $keys );
		$this->assertSame( 'TKT-0060', $this->post_meta[60]['_ticket_uid'] );

		$this->options['swh_ticket_page_id'] = 9;
		$this->post_meta[62]                 = array();
		$this->assertTrue( swh_bootstrap_ticket_identity( 62 ) );
		$this->assertSame( 'https://example.com/portal-9/', $this->post_meta[62]['_ticket_url'] );
		$this->assertFalse( swh_bootstrap_ticket_identity( 62 ), 'A second call is a no-op.' );
	}

	/**
	 * Run the admin save handler for one ticket.
	 *
	 * @param array<string, string> $extra Extra POST fields.
	 * @param bool                  $nonce Whether the editor nonce is posted.
	 */
	private function admin_save( int $id, bool $update, array $extra = array(), bool $nonce = true, string $status = 'publish' ): void {
		$_POST = $extra;
		if ( $nonce ) {
			$_POST['swh_ticket_nonce'] = 'n';
		}
		$post = new \WP_Post( array( 'ID' => $id, 'post_type' => 'helpdesk_ticket', 'post_title' => 'Subject', 'post_status' => $status ) );
		swh_save_ticket_data( $id, $post, $update );
	}

	/** A ticket created in wp-admin fires the action once, after the confirmation email. */
	public function test_admin_create_fires_created_once(): void {
		$this->boot_create_paths( array( 70 => array() ) );
		$this->options['swh_ticket_page_id'] = 9;

		$this->admin_save(
			70,
			false,
			array(
				'ticket_status'         => 'Open',
				'ticket_priority'       => 'High',
				'ticket_client_name'    => 'Cleo',
				'ticket_client_email'   => 'cleo@example.com',
				'swh_send_client_email' => '1',
			)
		);

		$fired = $this->created_events();
		$this->assertCount( 1, $fired, 'swh_ticket_created must fire exactly once.' );
		$data = $fired[0][2][1];
		$this->assertSame( 70, $fired[0][2][0] );
		$this->assertSame( 'TKT-0070', $data['ticket_id'] );
		$this->assertSame( 'Cleo', $data['name'] );
		$this->assertSame( 'cleo@example.com', $data['email'] );
		$this->assertSame( 'Open', $data['status'] );
		$this->assertSame( 'High', $data['priority'] );
		$this->assertSame( 'https://example.com/portal-9/?swh_ticket=70&token=tok-1', $data['ticket_url'] );
		$this->assertSame( array( 'cleo@example.com swh_em_user_new_sub' ), $this->mails(), 'The checkbox still sends exactly the one confirmation.' );
		$this->assertLessThan( $this->position( 'action' ), $this->position( 'mail' ) );
		$this->assertSame( array(), $this->status_events() );

		// A second normal save of the same ticket must not fire it again.
		$this->admin_save( 70, true, array( 'ticket_status' => 'Open', 'ticket_priority' => 'High' ) );
		$this->assertCount( 1, $this->created_events(), 'A second save must not fire the event again.' );
		$this->assertCount( 1, $this->meta_writes( 70, '_ticket_uid' ), 'The UID is written once.' );
		$this->assertSame( array( 'cleo@example.com swh_em_user_new_sub' ), $this->mails(), 'No further email.' );
	}

	/** Without the checkbox the editor sends no email but still fires the event. */
	public function test_admin_create_without_checkbox_sends_no_email_but_fires(): void {
		$this->boot_create_paths( array( 71 => array() ) );

		$this->admin_save( 71, false, array( 'ticket_status' => 'Open', 'ticket_client_email' => 'cleo@example.com' ) );

		$this->assertCount( 1, $this->created_events() );
		$this->assertSame( array(), $this->mails() );
	}

	/** A v4.1 REST ticket (status, no UID) gets its identity on first admin save, without the event. */
	public function test_admin_save_of_rest_ticket_without_uid_does_not_fire_created(): void {
		$this->boot_create_paths( array( 72 => array( '_ticket_status' => 'Open', '_ticket_priority' => 'Medium', '_ticket_email' => 'cleo@example.com' ) ) );

		$this->admin_save( 72, true, array( 'ticket_status' => 'Open', 'ticket_priority' => 'Medium' ) );

		$this->assertSame( array(), $this->created_events(), 'Not a new ticket: it already had a status.' );
		$this->assertSame( array( 'TKT-0072' ), $this->meta_writes( 72, '_ticket_uid' ), 'Its identity is still bootstrapped.' );
		$this->assertSame( array( 'tok-1' ), $this->meta_writes( 72, '_ticket_token' ) );
	}

	/** Quick Edit and bulk edit post no editor nonce, so they cannot create or fire anything. */
	public function test_admin_save_without_editor_nonce_does_nothing(): void {
		$this->boot_create_paths( array( 73 => array() ) );

		$this->admin_save( 73, true, array( 'ticket_status' => 'Open' ), false );

		$this->assertSame( array(), $this->created_events() );
		$this->assertSame( array(), $this->events_of( 'post_meta' ), 'Nothing is written.' );
	}

	/** An auto-draft is not a ticket yet: no identity, no event. */
	public function test_admin_save_of_auto_draft_does_nothing(): void {
		$this->boot_create_paths( array( 74 => array() ) );

		$this->admin_save( 74, false, array( 'ticket_status' => 'Open' ), true, 'auto-draft' );

		$this->assertSame( array(), $this->created_events() );
		$this->assertSame( array(), $this->events_of( 'post_meta' ) );
	}
}
