<?php
/**
 * Integration tests for REST permission_callback enforcement.
 *
 * The canonical example of what wp-phpunit unlocks that WP-Mock can't:
 * exercises the REAL WP REST server, dispatches real requests with real
 * auth state, and verifies the plugin's permission_callback actually
 * rejects unauthenticated or under-privileged users.
 *
 * The mocked-WP layer at `tests/Unit/Rest/Contracts/` tests controller
 * methods directly, BYPASSING the permission_callback — so a regression
 * where someone wires up a callback to `__return_true` would silently
 * slip through there. Here it can't.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Rest;

use WP_REST_Request;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner). Skip
	// silently rather than fataling so other suites can lint this file.
	return;
}

/**
 * @group integration
 * @group rest
 */
class PermissionCallbackTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->assertNotEmpty( get_option( 'swh_db_version' ), 'The bootstrap must have activated the plugin (swh_db_version is set).' );
		swh_test_clear_rate_limits();
	}

	public function tear_down(): void {
		delete_option( 'swh_settings_routing' );
		delete_option( 'swh_restrict_to_assigned' );
		swh_test_clear_rate_limits();
		parent::tear_down();
	}

	public function test_inbox_endpoint_rejects_anonymous_request(): void {
		wp_set_current_user( 0 );  // explicit anonymous
		$request  = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$response = rest_do_request( $request );
		$this->assertEquals(
			401,
			$response->get_status(),
			'Anonymous GET /swh/v1/tickets must be rejected with 401, not silently allowed.'
		);
	}

	public function test_forged_auth_cache_params_do_not_authenticate(): void {
		wp_set_current_user( 0 );

		// JSON body.
		$json = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$json->set_header( 'content-type', 'application/json' );
		$json->set_body( '{"_swh_auth_result_read": true, "_swh_auth_result_write": true}' );
		$this->assertEquals( 401, rest_do_request( $json )->get_status(), 'A forged JSON cache flag must not pass.' );

		// Query string and form body. Only the JSON case above can pass a value that the old
		// check accepted (a boolean true); these two are regression guards.
		$query = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$query->set_query_params( array( '_swh_auth_result_read' => '1' ) );
		$this->assertEquals( 401, rest_do_request( $query )->get_status() );

		$form = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/1' );
		$form->set_body_params( array( '_swh_auth_result_write' => '1' ) );
		$this->assertEquals( 401, rest_do_request( $form )->get_status() );
	}

	public function test_inbox_endpoint_accepts_admin(): void {
		$admin_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request  = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$response = rest_do_request( $request );
		$this->assertEquals(
			200,
			$response->get_status(),
			'Authenticated admin must reach the inbox handler.'
		);
	}

	public function test_inbox_endpoint_rejects_subscriber(): void {
		$subscriber_id = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );

		$request  = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$response = rest_do_request( $request );
		$this->assertEquals(
			403,
			$response->get_status(),
			'Subscriber (no edit_posts) must be rejected with 403.'
		);
	}

	public function test_ticket_get_endpoint_per_ticket_gate_blocks_unassigned_tech_in_restricted_mode(): void {
		// Load-bearing regression test for the restricted-to-assigned escape
		// hatch. A technician with edit_posts global but without edit_post
		// on a specific ticket must NOT be able to read it via REST. This is
		// the exact path that the mocked Contract tests can't exercise
		// because they bypass permission_callback entirely.
		$this->assertContains( 'swh-admin/v1', rest_get_server()->get_namespaces(), 'The swh-admin/v1 namespace must be registered.' );
		swh_set_option( 'routing', 'restrict_to_assigned', 'yes' );

		$user_a = $this->factory()->user->create( array( 'role' => 'technician' ) );
		$user_b = $this->factory()->user->create( array( 'role' => 'technician' ) );
		$ticket = $this->factory()->post->create(
			array(
				'post_type'   => 'helpdesk_ticket',
				'post_status' => 'publish',
				'post_title'  => 'Restricted-mode test ticket',
			)
		);
		update_post_meta( $ticket, '_ticket_assigned_to', $user_a );

		// Read as user B (different technician — NOT the assignee).
		wp_set_current_user( $user_b );
		$request = new WP_REST_Request( 'GET', "/swh/v1/tickets/{$ticket}" );
		$request->set_param( 'id', $ticket );
		$response = rest_do_request( $request );

		// swh/v1: an unreachable ticket answers exactly like a missing one (4.2.0).
		$missing = new WP_REST_Request( 'GET', '/swh/v1/tickets/999999999' );
		$missing->set_param( 'id', 999999999 );
		$missing_response = rest_do_request( $missing );
		$this->assertEquals( 404, $response->get_status(), 'Restricted technician must get not-found for an unassigned ticket.' );
		$this->assertSame( $missing_response->get_status(), $response->get_status() );
		$this->assertNotEmpty( $missing_response->get_data()['code'] ?? null, 'The missing-ticket response must carry an error code.' );
		$this->assertSame( $missing_response->get_data(), $response->get_data(), 'An unreachable ticket must carry the same error payload (code, message, data) as a missing one.' );

		// swh-admin/v1 (drawer): refused by the per-ticket edit_post gate.
		$drawer = new WP_REST_Request( 'GET', "/swh-admin/v1/tickets/{$ticket}" );
		$drawer->set_param( 'id', $ticket );
		$this->assertEquals( 403, rest_do_request( $drawer )->get_status(), 'Drawer endpoint must refuse the unassigned ticket.' );

		// The assignee still reads it.
		wp_set_current_user( $user_a );
		$own = new WP_REST_Request( 'GET', "/swh/v1/tickets/{$ticket}" );
		$own->set_param( 'id', $ticket );
		$this->assertEquals( 200, rest_do_request( $own )->get_status() );
	}
}
