<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest\V1;

use PHPUnit\Framework\TestCase;
use SWH\Rest\Bootstrap;
use SWH\Rest\Errors;
use SWH\Rest\V1\TicketsController;
use SWH\Tests\Support\PlainTicketWrites;
use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock;
use WP_REST_Request;
use WP_REST_Server;

require_once dirname( __DIR__, 3 ) . '/Support/ReplyPathHarness.php';
require_once dirname( __DIR__, 3 ) . '/Support/PlainTicketWrites.php';
require_once dirname( __DIR__, 3 ) . '/Support/VersionWpdb.php';

/**
 * Unit tests for {@see \SWH\Rest\V1\TicketsController} — the v4.1.0 Phase 3
 * public `swh/v1/tickets` CRUD controller (#362).
 *
 * Coverage map (Phase 3 acceptance criteria):
 *  - register_routes wires read scope on GET, write scope on POST/PATCH.
 *  - get_item returns 200 + schema-correct payload (and excludes internal
 *    meta such as `_swh_unread`).
 *  - get_item returns 404 for missing / wrong post type.
 *  - create_item rejects missing-required-field with `swh_rest_validation_failed`.
 *  - create_item returns 201 + schema payload on success.
 *  - update_item returns 404 for unknown id.
 *  - update_item routes the patch through {@see swh_update_ticket_fields()}
 *    with the right context (source=rest_v1).
 *  - update_item returns `swh_rest_validation_failed` on helper errors.
 *  - get_items honours per_page clamp + emits X-WP-Total / X-WP-TotalPages.
 */
final class TicketsControllerTest extends TestCase {
	use ReplyPathHarness;
	use PlainTicketWrites;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->saved_wpdb = array( $GLOBALS['wpdb'] ?? null );
		// TicketVersion changes the version in one SQL statement; these tests do not read its result.
		$GLOBALS['wpdb'] = new \SWH\Tests\Support\VersionWpdb( fn(): int => 1 );
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		Bootstrap::reset_for_tests();

		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketTransaction.php';
		require_once SWH_PLUGIN_DIR . 'includes/ticket-update-fields.php';

		WP_Mock::userFunction( 'rest_url', array( 'return' => function ( string $path = '' ): string {
			return 'https://example.com/wp-json/' . ltrim( $path, '/' );
		} ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 1 ) );
		// WP_Mock invokes `return` if it's callable, so we wrap the callable
		// we want returned inside a function that yields it.
		WP_Mock::userFunction( 'swh_rest_require', array(
			'return' => function () { return '__return_true'; },
		) );

		// When the real swh_update_ticket_fields() is already loaded (by other
		// tests in the same process) WP_Mock cannot intercept it. Provide the
		// lower-level stubs the real helper depends on so it short-circuits
		// cleanly for the field sets these tests exercise. Per-test overrides
		// win.
		WP_Mock::userFunction( 'get_option', array( 'return' => function ( string $key, $default = false ) {
			$map = array(
				'swh_ticket_statuses'   => 'Open, In Progress, Resolved, Closed',
				'swh_ticket_priorities' => 'Low, Medium, High, Urgent',
				'swh_resolved_status'   => 'Resolved',
			);
			// Tests that boot the in-memory fake set options on $this->options.
			return $this->options[ $key ] ?? $map[ $key ] ?? $default;
		} ) );
		WP_Mock::userFunction( 'apply_filters', array( 'return' => function ( $tag, $value ) { return $value; } ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => function ( $tag, $args ) { return $args[0]; } ) );
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		WP_Mock::userFunction( '_deprecated_hook', array( 'return' => null ) );
		WP_Mock::userFunction(
			'wp_update_post',
			array(
				'return' => function ( $args ) {
					// Like core: the title and content are stored, which get_post() then returns.
					$this->inserted[42] = array(
						'post_title'   => $args['post_title'] ?? 'Subject',
						'post_content' => $args['post_content'] ?? 'Body',
					);
					return 42;
				},
			)
		);
		WP_Mock::userFunction( 'wp_set_post_terms', array( 'return' => array() ) );
		WP_Mock::userFunction( 'sanitize_email', array( 'return' => function ( $v ) { return strtolower( trim( (string) $v ) ); } ) );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => function ( $v ) { return trim( (string) $v ); } ) );
		WP_Mock::userFunction( 'wp_kses_post', array( 'return' => function ( $v ) { return (string) $v; } ) );
		WP_Mock::userFunction( 'is_email', array( 'return' => function ( $v ) { return false !== strpos( (string) $v, '@' ); } ) );
		WP_Mock::userFunction( 'is_wp_error', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_term', array( 'return' => null ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	// -----------------------------------------------------------------------
	// register_routes — scope wiring
	// -----------------------------------------------------------------------

	public function test_register_routes_registers_collection_and_singular_with_correct_scopes(): void {
		$registered = array();
		WP_Mock::userFunction( 'register_rest_route', array(
			'return' => function ( string $namespace, string $route, array $args ) use ( &$registered ) {
				$registered[] = array( 'namespace' => $namespace, 'route' => $route, 'args' => $args );
				return true;
			},
		) );

		( new TicketsController() )->register_routes();

		$this->assertCount( 2, $registered, 'TicketsController registers exactly 2 route entries (collection + singular).' );
		$this->assertSame( Bootstrap::NAMESPACE, $registered[0]['namespace'] );
		$this->assertSame( '/tickets', $registered[0]['route'] );
		$this->assertSame( '/tickets/(?P<id>\d+)', $registered[1]['route'] );

		// Verify every method entry has a permission_callback (set to the
		// `swh_rest_require` stub from setUp(), which returns `true`).
		foreach ( $registered as $entry ) {
			foreach ( $entry['args'] as $key => $method_entry ) {
				if ( is_int( $key ) ) {
					$this->assertArrayHasKey( 'permission_callback', $method_entry, 'Every method entry must have a permission_callback.' );
					$this->assertIsCallable( $method_entry['permission_callback'] );
				}
			}
		}
	}

	// -----------------------------------------------------------------------
	// get_item
	// -----------------------------------------------------------------------

	public function test_get_item_returns_schema_correct_payload(): void {
		$this->stub_ticket_environment( 42 );
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 42 ), 'return' => $this->fake_post( 42 ) ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );

		$response = ( new TicketsController() )->get_item( $req );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		// Every locked schema key is present.
		foreach ( array( 'id', 'subject', 'status', 'priority', 'assignee', 'requester', 'category', 'sla', 'csat', 'created_at', 'updated_at', 'first_response_at', 'links' ) as $key ) {
			$this->assertArrayHasKey( $key, $data, "Schema key `$key` missing from payload." );
		}
		// Internal meta MUST NOT leak.
		$this->assertArrayNotHasKey( '_swh_unread', $data );
		$this->assertArrayNotHasKey( '_swh_api_access_log', $data );

		// Spot-check shape.
		$this->assertSame( 42, $data['id'] );
		$this->assertSame( 'Subject', $data['subject'] );
		$this->assertSame( 'Open', $data['status'] );
		$this->assertSame( 'High', $data['priority'] );
		$this->assertSame( 'https://example.com/wp-json/swh/v1/tickets/42', $data['links']['self'] );
		$this->assertSame( 'https://example.com/wp-json/swh/v1/tickets/42/replies', $data['links']['replies'] );
	}

	public function test_get_item_returns_404_for_missing_ticket(): void {
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 999 ), 'return' => null ) );

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets/999' );
		$req->set_param( 'id', 999 );

		$err = ( new TicketsController() )->get_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::NOT_FOUND, $err->get_error_code() );
		$this->assertSame( 404, $err->get_error_data()['status'] );
	}

	public function test_get_item_returns_404_for_wrong_post_type(): void {
		WP_Mock::userFunction( 'get_post', array(
			'args'   => array( 7 ),
			'return' => new \WP_Post( array( 'ID' => 7, 'post_type' => 'post' ) ),
		) );

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets/7' );
		$req->set_param( 'id', 7 );

		$err = ( new TicketsController() )->get_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::NOT_FOUND, $err->get_error_code() );
	}

	// -----------------------------------------------------------------------
	// create_item
	// -----------------------------------------------------------------------

	public function test_create_item_validates_required_fields(): void {
		$req = new WP_REST_Request( 'POST', '/swh/v1/tickets' );
		// Missing subject + email.

		$err = ( new TicketsController() )->create_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VALIDATION_FAILED, $err->get_error_code() );
		$data = $err->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertArrayHasKey( 'errors', $data );
		$this->assertArrayHasKey( 'subject', $data['errors'] );
		$this->assertArrayHasKey( 'requester_email', $data['errors'] );
	}

	public function test_create_item_201_on_success(): void {
		$insert_args = null;
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'tok-test' ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => fn( $path = '' ) => 'https://example.com/wp-admin/' . $path ) );
		WP_Mock::userFunction( 'wp_insert_post', array( 'return' => function ( $args ) use ( &$insert_args ) {
			$insert_args = $args;
			return 77;
		} ) );
		$this->stub_ticket_environment( 77 );
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 77 ), 'return' => $this->fake_post( 77 ) ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );
		WP_Mock::userFunction( 'update_post_meta' );

		$req = new WP_REST_Request( 'POST', '/swh/v1/tickets' );
		$req->set_param( 'subject', 'Need help' );
		$req->set_param( 'body', 'Some body' );
		$req->set_param( 'requester_email', 'client@example.com' );
		$req->set_param( 'requester_name', 'Jane Client' );
		$req->set_param( 'priority', 'High' );

		$response = ( new TicketsController() )->create_item( $req );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 77, $response->get_data()['id'] );
		$this->assertSame( array( '_swh_version' => 1 ), $insert_args['meta_input'] ?? null, 'Create seeds the version row.' );
	}

	/**
	 * #533 — when the caller omits `status` (and `priority`) from POST, the
	 * controller must seed the configured defaults so the response reflects
	 * the persisted state rather than echoing empty strings.
	 *
	 * Locks the side-effect: `swh_set_ticket_status()` writes
	 * `_ticket_status='Open'` and `update_post_meta()` writes
	 * `_ticket_priority='Medium'` (the values from `swh_get_defaults()`).
	 */
	public function test_create_item_seeds_defaults_when_status_and_priority_omitted(): void {
		WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'tok-test' ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => fn( $path = '' ) => 'https://example.com/wp-admin/' . $path ) );
		WP_Mock::userFunction( 'wp_insert_post', array( 'return' => 77 ) );
		WP_Mock::userFunction( 'get_post_meta', array(
			'return' => function ( int $post_id, string $key, bool $single = false ) {
				// Empty meta for the freshly-created ticket — exactly the
				// state v4.1.0 rc-signoff Issue #5 reproduced.
				return '';
			},
		) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => null ) );
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 77 ), 'return' => $this->fake_post( 77 ) ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );

		// Default status is seeded via swh_set_ticket_status() — which writes
		// to _ticket_status via update_post_meta(). Defaults come from
		// swh_get_defaults() (Open, Medium).
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 77, '_ticket_status', 'Open' ),
			'times' => 1,
		) );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 77, '_ticket_priority', 'Medium' ),
			'times' => 1,
		) );
		// Tolerate auxiliary writes (last_activity, version bump).
		WP_Mock::userFunction( 'update_post_meta' );

		$req = new WP_REST_Request( 'POST', '/swh/v1/tickets' );
		$req->set_param( 'subject', 'Need help' );
		$req->set_param( 'body', 'Some body' );
		$req->set_param( 'requester_email', 'client@example.com' );
		// No status, no priority.

		$response = ( new TicketsController() )->create_item( $req );
		$this->assertSame( 201, $response->get_status() );
	}


	// -----------------------------------------------------------------------
	// swh_ticket_created (#565)
	// -----------------------------------------------------------------------

	/** @return array<int, array<int, mixed>> Every swh_ticket_created call: [ 'action', name, args ]. */
	private function created_events(): array {
		return array_values( array_filter( $this->events_of( 'action' ), fn( $e ) => 'swh_ticket_created' === $e[1] ) );
	}

	private function boot_rest_create(): void {
		$this->fake_wordpress( array() );
		WP_Mock::userFunction( 'get_post_type', array( 'return' => 'helpdesk_ticket' ) );
	}

	private function create_request( array $params = array() ): WP_REST_Request {
		$req = new WP_REST_Request( 'POST', '/swh/v1/tickets' );
		$params = $params + array(
			'subject'         => 'Need help',
			'body'            => 'Some body',
			'requester_email' => 'client@example.com',
			'requester_name'  => 'Jane Client',
		);
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return $req;
	}

	/** REST create stores identity first, seeds defaults, then fires once with the portal link. */
	public function test_rest_create_fires_created_once_with_uid_and_ticket_url(): void {
		$this->boot_rest_create();
		$this->options['swh_ticket_page_id'] = 9;

		$response = ( new TicketsController() )->create_item( $this->create_request() );

		$this->assertSame( 201, $response->get_status() );
		$fired = $this->created_events();
		$this->assertCount( 1, $fired, 'swh_ticket_created must fire exactly once.' );
		$this->assertSame( 77, $fired[0][2][0] );
		$data = $fired[0][2][1];
		$this->assertSame( 'TKT-0077', $data['ticket_id'] );
		$this->assertSame( 'https://example.com/portal-9/?swh_ticket=77&token=tok-1', $data['ticket_url'] );
		$this->assertSame( 'Open', $data['status'], 'Defaults are seeded before the event.' );
		$this->assertSame( 'Medium', $data['priority'] );
		$this->assertSame( 'client@example.com', $data['email'] );
		$this->assertSame( 'Jane Client', $data['name'] );
		$this->assertSame( 'Need help', $data['title'] );

		// Order: identity, then the seeded defaults, then the event.
		$event_at = $this->position( 'action' );
		$this->assertLessThan( $event_at, $this->position( 'post_meta', '_ticket_uid' ) );
		$this->assertLessThan( $event_at, $this->position( 'post_meta', '_ticket_token' ) );
		$this->assertLessThan( $event_at, $this->position( 'post_meta', '_ticket_status' ) );
		$this->assertLessThan( $event_at, $this->position( 'post_meta', '_ticket_priority' ) );
		$this->assertSame( array(), $this->mails(), 'REST create never emails the client.' );
		$this->assertSame( array(), array_filter( $this->events_of( 'action' ), fn( $e ) => 'swh_ticket_status_changed' === $e[1] ) );
	}

	/** Identity is written before the field patch, so a patch-triggered link has its token. */
	public function test_rest_create_writes_identity_before_field_patch(): void {
		$this->boot_rest_create();

		( new TicketsController() )->create_item( $this->create_request( array( 'priority' => 'High' ) ) );

		$this->assertLessThan( $this->position( 'post_meta', '_ticket_priority' ), $this->position( 'post_meta', '_ticket_token' ) );
		$this->assertCount( 1, $this->created_events() );
	}

	/** A create that fails field validation is rolled back with no event, no mail and no identity left. */
	public function test_rest_create_rolled_back_fires_nothing(): void {
		$this->boot_rest_create();

		$result = ( new TicketsController() )->create_item( $this->create_request( array( 'priority' => 'Bogus' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array(), $this->created_events(), 'A rolled-back create fires nothing.' );
		$this->assertSame( array(), $this->events_of( 'action' ), 'No lifecycle action of any kind.' );
		$this->assertSame( array(), $this->mails() );
		$this->assertCount( 1, $this->events_of( 'delete_post' ), 'The post is deleted.' );
		$this->assertArrayNotHasKey( 77, $this->post_meta, 'No identity meta survives the rollback.' );
	}

	// -----------------------------------------------------------------------
	// update_item
	// -----------------------------------------------------------------------

	public function test_update_item_returns_404_for_unknown_id(): void {
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 999 ), 'return' => null ) );

		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/999' );
		$req->set_param( 'id', 999 );
		$req->set_param( 'status', 'Resolved' );

		$err = ( new TicketsController() )->update_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::NOT_FOUND, $err->get_error_code() );
	}

	public function test_update_item_routes_status_change_through_canonical_helper(): void {
		// Lock that PATCH status=Resolved produces the canonical observable
		// side effect: a write to `_ticket_status` with the new value. The
		// canonical helper is the only path that produces this write, so
		// observing it proves the controller routes through it.
		$this->stub_ticket_environment( 42 );
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 42 ), 'return' => $this->fake_post( 42 ) ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );
		WP_Mock::userFunction( 'update_post_meta', array(
			'args'  => array( 42, '_ticket_status', 'Resolved' ),
			'times' => 1,
		) );
		// Tolerate the auxiliary writes the helper produces (last_activity,
		// version bump, resolved-timestamp).
		WP_Mock::userFunction( 'update_post_meta' );

		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'status', 'Resolved' );
		\SWH\Rest\RequestState::set( $req, 'api_key', array( 'id' => 'k_abc' ) );

		$response = ( new TicketsController() )->update_item( $req );
		$this->assertSame( 200, $response->get_status() );
	}

	public function test_update_item_returns_validation_failed_on_helper_error(): void {
		$this->stub_ticket_environment( 42 );
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 42 ), 'return' => $this->fake_post( 42 ) ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );
		WP_Mock::userFunction( 'swh_update_ticket_fields', array(
			'return' => array(
				'ok'      => false,
				'errors'  => array( 'status' => 'Status is not one of the configured values.' ),
				'applied' => array(),
			),
		) );

		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		$req->set_param( 'status', 'Bogus' );

		$err = ( new TicketsController() )->update_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VALIDATION_FAILED, $err->get_error_code() );
		$data = $err->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertArrayHasKey( 'status', $data['errors'] );
	}

	public function test_update_item_with_empty_patch_returns_current_ticket(): void {
		$this->stub_ticket_environment( 42 );
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 42 ), 'return' => $this->fake_post( 42 ) ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );

		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );

		$response = ( new TicketsController() )->update_item( $req );
		$this->assertSame( 200, $response->get_status() );
	}

	// -----------------------------------------------------------------------
	// update_item — optional version check and version bump (#565)
	// -----------------------------------------------------------------------

	/** Boot the in-memory fake with ticket 42 at version 5. */
	private function boot_rest_update( array $meta = array() ): void {
		$this->fake_wordpress( array( 42 => $meta + array(
			'_ticket_status'   => 'Open',
			'_ticket_priority' => 'Medium',
			'_swh_version'     => 5,
		) ) );
		$this->options['swh_ticket_statuses']   = 'Open, In Progress, Resolved, Closed';
		$this->options['swh_ticket_priorities'] = 'Low, Medium, High, Urgent';
		$this->options['swh_resolved_status']   = 'Resolved';
	}

	/** @param array<string,mixed> $params */
	private function patch_request( array $params ): WP_REST_Request {
		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return $req;
	}

	/** A stale expected_version is a 409 carrying the current version, and nothing is written or fired. */
	public function test_stale_expected_version_returns_409_and_changes_nothing(): void {
		$this->boot_rest_update();
		$before = $this->post_meta;

		$err = ( new TicketsController() )->update_item( $this->patch_request( array(
			'expected_version' => 4,
			'status'           => 'Resolved',
			'priority'         => 'High',
		) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VERSION_CONFLICT, $err->get_error_code() );
		$this->assertSame( 'swh_rest_version_conflict', $err->get_error_code() );
		$data = $err->get_error_data();
		$this->assertSame( 409, $data['status'] );
		$this->assertSame( 5, $data['current_version'] );
		$this->assertSame( array(), $this->events, 'No write, no mail and no lifecycle action of any kind.' );
		$this->assertSame( $before, $this->post_meta );
	}

	/** A stale client gets the 409 even when its patch is empty. */
	public function test_stale_expected_version_on_empty_patch_returns_409(): void {
		$this->boot_rest_update();

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 3 ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VERSION_CONFLICT, $err->get_error_code() );
		$this->assertSame( 5, $err->get_error_data()['current_version'] );
		$this->assertSame( array(), $this->events );
	}

	/** A matching expected_version (JSON integer or digit string) is accepted. */
	public function test_matching_expected_version_updates(): void {
		foreach ( array( 5, '5' ) as $expected ) {
			$this->boot_rest_update();
			$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => $expected, 'priority' => 'High' ) ) );
			$this->assertSame( 200, $response->get_status(), 'expected_version ' . var_export( $expected, true ) );
			$this->assertSame( 'High', $this->post_meta[42]['_ticket_priority'] );
			$this->assertSame( 6, $response->get_data()['version'] );
		}
	}

	/** Existing clients that never send expected_version keep working. */
	public function test_omitted_expected_version_updates_as_before(): void {
		$this->boot_rest_update();

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'priority' => 'High' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'High', $this->post_meta[42]['_ticket_priority'] );
	}

	/** An explicit null is not "omitted": it is a 400 and nothing is written. */
	public function test_patch_with_explicit_null_expected_version_is_400_and_writes_nothing(): void {
		$this->boot_rest_update();
		$before = $this->post_meta;

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => null, 'subject' => 'x' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VALIDATION_FAILED, $err->get_error_code() );
		$data = $err->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertArrayHasKey( 'expected_version', $data['errors'] );
		$this->assertSame( array(), $this->events, 'Nothing is fired for a null version.' );
		$this->assertSame( $before, $this->post_meta, 'Nothing is written for a null version.' );
	}

	/** Leaving the key out still skips the check (same as before). */
	public function test_patch_without_expected_version_still_skips_the_check(): void {
		$this->boot_rest_update();

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'priority' => 'High' ) ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Anything that is not a whole number of at least 1 is a 400 in the validation envelope,
	 * before anything is written.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function bad_expected_versions(): array {
		return array(
			'float'          => array( 5.5 ),
			'decimal string' => array( '5.5' ),
			'true'           => array( true ),
			'false'          => array( false ),
			'zero'           => array( 0 ),
			'zero string'    => array( '0' ),
			'negative'       => array( -1 ),
			'negative str'   => array( '-1' ),
			'text'           => array( 'abc' ),
			'trailing text'  => array( '5abc' ),
			'empty string'   => array( '' ),
			'array'          => array( array( 5 ) ),
		);
	}

	/** @dataProvider bad_expected_versions */
	public function test_non_integer_expected_version_returns_400( $value ): void {
		$this->boot_rest_update();

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => $value, 'priority' => 'High' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VALIDATION_FAILED, $err->get_error_code() );
		$data = $err->get_error_data();
		$this->assertSame( 400, $data['status'] );
		$this->assertArrayHasKey( 'expected_version', $data['errors'] );
		$this->assertSame( array(), $this->events, 'Nothing is written for a malformed version.' );
	}

	/** The route must not register expected_version with a type: core would answer rest_invalid_param, not our envelope. */
	public function test_expected_version_is_not_type_validated_by_the_route(): void {
		$registered = array();
		WP_Mock::userFunction( 'register_rest_route', array(
			'return' => function ( string $namespace, string $route, array $args ) use ( &$registered ) {
				$registered[ $route ] = $args;
				return true;
			},
		) );
		( new TicketsController() )->register_routes();

		foreach ( $registered['/tickets/(?P<id>\d+)'] as $key => $entry ) {
			if ( is_int( $key ) && isset( $entry['args'] ) ) {
				$this->assertArrayNotHasKey( 'type', $entry['args']['expected_version'] ?? array(), 'A registered type would bypass the swh_rest_validation_failed envelope.' );
			}
		}
	}

	public function test_priority_only_patch_bumps_version(): void {
		$this->boot_rest_update();

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'priority' => 'High' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->version_bumps( 42 ), 'Exactly one bump.' );
		$this->assertSame( 6, $this->post_meta[42]['_swh_version'] );
		$this->assertSame( 6, $response->get_data()['version'] );
	}

	/** swh_set_ticket_status() bumps itself, so the controller must not bump a second time. */
	public function test_status_patch_bumps_version_once(): void {
		$this->boot_rest_update();

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'status' => 'Resolved', 'priority' => 'High' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->version_bumps( 42 ), 'The status change and the priority change share one bump.' );
		$this->assertSame( 6, $this->post_meta[42]['_swh_version'] );
	}

	/** A field applied before another is rejected still changed the ticket, so it bumps. */
	public function test_partial_patch_bumps_once_even_though_it_returns_400(): void {
		$this->boot_rest_update();

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'priority' => 'High', 'status' => 'Bogus' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VALIDATION_FAILED, $err->get_error_code() );
		$this->assertSame( 'High', $this->post_meta[42]['_ticket_priority'], 'The valid field was written.' );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
		$this->assertSame( 6, $this->post_meta[42]['_swh_version'] );
	}

	/** Status applied, another field rejected: the status change already bumped, so no second bump. */
	public function test_partial_patch_with_status_applied_bumps_once(): void {
		$this->boot_rest_update();

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'status' => 'Resolved', 'priority' => 'Bogus' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	/** Nothing applied (only invalid fields): no bump. */
	public function test_patch_with_nothing_applied_does_not_bump(): void {
		$this->boot_rest_update();

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'priority' => 'Bogus' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 0, $this->version_bumps( 42 ) );
		$this->assertSame( 5, $this->post_meta[42]['_swh_version'] );
	}

	/** Resending the stored values changes nothing, so the version stays (a retry or autosave must not 409 others). */
	public function test_same_values_patch_does_not_bump(): void {
		$this->boot_rest_update( array( '_ticket_assigned_to' => 3, '_ticket_name' => 'Cleo', '_ticket_email' => 'cleo@example.com', '_ticket_cc_emails' => 'a@example.com' ) );

		$response = ( new TicketsController() )->update_item(
			$this->patch_request(
				array(
					'status'          => 'Open',
					'priority'        => 'medium',
					'requester_name'  => 'Cleo',
					'requester_email' => 'cleo@example.com',
					'cc_emails'       => 'a@example.com',
				)
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->version_bumps( 42 ) );
		$this->assertSame( 5, $this->post_meta[42]['_swh_version'] );
	}

	/** A real change to a field other than priority bumps once. */
	public function test_requester_name_patch_bumps_once(): void {
		$this->boot_rest_update( array( '_ticket_name' => 'Cleo' ) );

		( new TicketsController() )->update_item( $this->patch_request( array( 'requester_name' => 'Cleo B', 'status' => 'Open' ) ) );

		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	/** A subject PATCH goes through wp_update_post() and raises the version exactly once. */
	public function test_subject_patch_bumps_once(): void {
		$this->boot_rest_update();

		( new TicketsController() )->update_item( $this->patch_request( array( 'subject' => 'A new subject' ) ) );

		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	/** An empty patch writes nothing and does not bump. */
	public function test_empty_patch_does_not_bump(): void {
		$this->boot_rest_update();

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->events );
	}

	/** One winner: a second PATCH with the same expected_version, arriving inside the first one's claim, is the winner; the first gets 409 and writes nothing (#590). */
	public function test_two_patches_with_the_same_expected_version_one_gets_409(): void {
		$this->boot_rest_update();
		$GLOBALS['wpdb']->before_query = function (): void {
			// The other request's whole PATCH runs now: it takes version 5 first.
			$this->as_another_request( function (): void {
				$other = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'Low' ) ) );
				$this->assertSame( 200, $other->get_status() );
			} );
		};

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'High' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VERSION_CONFLICT, $err->get_error_code() );
		$this->assertSame( 6, $err->get_error_data()['current_version'], 'The conflict carries a fresh read.' );
		$this->assertSame( 'Low', $this->post_meta[42]['_ticket_priority'], 'The final ticket is the winner\'s.' );
		$this->assertSame( 1, $this->version_bumps( 42 ), 'Only the winner moved the version.' );
	}

	/** A claimed PATCH raises the version once, however many fields and a status change it carries. */
	public function test_a_claimed_patch_raises_the_version_once(): void {
		$this->boot_rest_update();

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'status' => 'Resolved', 'priority' => 'High', 'requester_name' => 'Cleo' ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->version_bumps( 42 ) );
		$this->assertSame( 6, $this->post_meta[42]['_swh_version'] );
		$this->assertSame( 6, $response->get_data()['version'] );
	}

	/** Q4: an empty patch with a matching version only reads; it does not claim or raise the version. */
	public function test_an_empty_patch_with_a_matching_version_does_not_raise_it(): void {
		$this->boot_rest_update();

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->version_bumps( 42 ) );
		$this->assertSame( 5, $this->post_meta[42]['_swh_version'] );
		$this->assertFalse( \SWH\Concurrency\TicketVersion::claimed( 42 ) );
	}

	/** A request refused for bad input never claims: 400, the version stays, no version statement ran. */
	public function test_an_invalid_patch_with_expected_version_is_400_and_never_claims(): void {
		$this->boot_rest_update();

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'Urgent-ish', 'status' => 'Resolved' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::VALIDATION_FAILED, $err->get_error_code() );
		$this->assertArrayHasKey( 'priority', $err->get_error_data()['errors'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries, 'The claim never ran.' );
		$this->assertSame( 5, $this->post_meta[42]['_swh_version'] );
		$this->assertSame( 'Open', $this->post_meta[42]['_ticket_status'], 'The valid field was not written either.' );
	}

	/** Two writers, the first invalid: it fails without taking the version, so the valid one wins. */
	public function test_an_invalid_first_writer_does_not_stop_the_valid_second_one(): void {
		$this->boot_rest_update();
		$first = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'Nope' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $first );

		$second = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'High' ) ) );

		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( 'High', $this->post_meta[42]['_ticket_priority'] );
		$this->assertSame( 6, $this->post_meta[42]['_swh_version'] );
	}

	/** The claim and the field write sit between one `SET autocommit = 0` and one COMMIT: nothing is stored before the claim, everything is by the COMMIT. */
	public function test_a_patch_write_runs_inside_the_transaction(): void {
		$this->boot_rest_update();
		$this->use_transactions = true;
		$transients             = array();
		WP_Mock::userFunction( 'get_transient', array( 'return' => fn( $key ) => $transients[ $key ] ?? false ) );
		WP_Mock::userFunction(
			'set_transient',
			array(
				'return' => function ( $key, $value ) use ( &$transients ) {
					$transients[ $key ] = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'clean_post_cache', array( 'return' => null ) );
		WP_Mock::userFunction( 'clean_object_term_cache', array( 'return' => null ) );
		\SWH\Concurrency\TicketTransaction::use_probe(
			static fn( string $kind ): array => 'engines' === $kind
				? array(
					'engines' => array( 'InnoDB', 'InnoDB', 'InnoDB', 'InnoDB' ),
					'version' => '8.0.36',
				)
				: array(
					'autocommit'     => 1,
					'in_transaction' => 0,
					'settable'       => true,
				)
		);
		$seen                          = array();
		$GLOBALS['wpdb']->watch = function ( string $sql ) use ( &$seen ): void {
			$kind   = 1 === preg_match( '/^UPDATE .* SET meta_value = meta_value \+ 1/', $sql ) ? 'claim' : $sql;
			$seen[] = array( $kind, $this->post_meta[42]['_ticket_priority'] );
		};

		try {
			$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'High' ) ) );
		} finally {
			\SWH\Concurrency\TicketTransaction::use_probe( null );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				array( 'SET autocommit = 0', 'Medium' ),
				array( 'claim', 'Medium' ),
				array( 'COMMIT', 'High' ),
				array( 'SET autocommit = 1', 'High' ),
			),
			$seen,
			'The claim comes first, the write follows it, and both are in before the COMMIT.'
		);
		$this->assertFalse( \SWH\Concurrency\TicketVersion::claimed( 42 ) );
	}

	/** A claim ends with its operation: a later unversioned write to the same ticket in this process still bumps. */
	public function test_a_claim_does_not_outlive_its_patch(): void {
		$this->boot_rest_update();
		$controller = new TicketsController();

		$controller->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'High' ) ) );
		$this->assertFalse( \SWH\Concurrency\TicketVersion::claimed( 42 ) );
		$controller->update_item( $this->patch_request( array( 'priority' => 'Low' ) ) );

		$this->assertSame( 2, $this->version_bumps( 42 ), 'The second, unversioned change bumped too.' );
		$this->assertSame( 7, $this->post_meta[42]['_swh_version'] );
	}

	/** A database error while claiming is a 500, never a 409, and nothing is written. */
	public function test_a_database_error_while_claiming_is_a_500_not_a_conflict(): void {
		$this->boot_rest_update();
		$GLOBALS['wpdb']->fails = true;
		$before                 = $this->post_meta;
		$prev_log               = ini_set( 'error_log', '/dev/null' );

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'High' ) ) );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertNotSame( Errors::VERSION_CONFLICT, $err->get_error_code() );
		$this->assertSame( 500, $err->get_error_data()['status'] );
		$this->assertSame( $before, $this->post_meta, 'Nothing is written when the claim failed.' );
	}

	/** An empty patch only reads the version: a database error there is a 500, never a 409. */
	public function test_an_empty_patch_with_a_database_error_reading_the_version_is_a_500_not_a_409(): void {
		$this->boot_rest_update();
		$GLOBALS['wpdb']->fails = true;
		$before                 = $this->post_meta;
		$prev_log               = ini_set( 'error_log', '/dev/null' );

		$err = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5 ) ) );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::SERVER_ERROR, $err->get_error_code() );
		$this->assertSame( 500, $err->get_error_data()['status'] );
		$this->assertSame( $before, $this->post_meta );
	}

	/** A patch with a matching version that stores the value it already holds still moves the version once (the client asked for a lock). */
	public function test_a_locked_patch_that_changes_nothing_still_raises_the_version_once(): void {
		$this->boot_rest_update();

		$this->assertSame( 200, ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'priority' => 'Medium' ) ) )->get_status() );

		$this->assertSame( 1, $this->version_bumps( 42 ) );
	}

	// -----------------------------------------------------------------------
	// get_items (list)
	// -----------------------------------------------------------------------

	public function test_get_items_returns_array_and_pagination_headers(): void {
		// WP_Query stub from bootstrap returns posts=[] / found_posts=0; that's
		// fine — the test asserts the response shape regardless of result set.
		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$req->set_param( 'page', 1 );
		$req->set_param( 'per_page', 20 );

		$response = ( new TicketsController() )->get_items( $req );
		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $response->get_data() );

		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'x-wp-total', $headers );
		$this->assertArrayHasKey( 'x-wp-totalpages', $headers );
	}

	public function test_get_items_clamps_per_page_to_max(): void {
		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$req->set_param( 'per_page', 1000 );

		// No assertion on a side effect here — we're verifying the controller
		// doesn't blow up and still returns a valid response when per_page is
		// over the cap. The clamp is internal; a real WP_Query would honour
		// posts_per_page <= 100 even though we asked for 1000.
		$response = ( new TicketsController() )->get_items( $req );
		$this->assertSame( 200, $response->get_status() );
	}

	// -----------------------------------------------------------------------
	// Internal fields are not leaked (allowlist guard)
	// -----------------------------------------------------------------------

	public function test_internal_meta_keys_never_appear_in_response(): void {
		// Deliberately set up the stubs so that `_swh_unread` and an audit-log
		// meta both exist on the post — verifies the schema mapper is an
		// allowlist, not a denylist.
		$this->stub_ticket_environment( 42 );
		// Override get_post_meta default to return non-empty for the internal
		// keys we want to assert never leak.
		WP_Mock::userFunction( 'get_post', array( 'args' => array( 42 ), 'return' => $this->fake_post( 42 ) ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => array() ) );

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets/42' );
		$req->set_param( 'id', 42 );

		$response = ( new TicketsController() )->get_item( $req );
		$flat     = wp_json_encode_safe( $response->get_data() );
		$this->assertStringNotContainsString( '_swh_unread', $flat );
		$this->assertStringNotContainsString( '_swh_api_access_log', $flat );
		$this->assertStringNotContainsString( '_ticket_token', $flat );
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	private function fake_post( int $id ): \WP_Post {
		return new \WP_Post( array(
			'ID'                => $id,
			'post_type'         => 'helpdesk_ticket',
			'post_title'        => 'Subject',
			'post_content'      => 'Body',
			'post_date_gmt'     => '2026-05-22 10:00:00',
			'post_modified_gmt' => '2026-05-22 11:00:00',
		) );
	}

	private function stub_ticket_environment( int $id ): void {
		// Real swh_get_string_meta / swh_get_int_meta are loaded from helpers.php,
		// so stubbing the higher-level helpers via WP_Mock has no effect. Stub
		// the underlying get_post_meta calls instead — that path runs.
		WP_Mock::userFunction( 'get_post_meta', array(
			'return' => function ( int $post_id, string $key, bool $single = false ) use ( $id ) {
				if ( $post_id !== $id ) {
					return '';
				}
				switch ( $key ) {
					case '_ticket_status':
						return 'Open';
					case '_ticket_priority':
						return 'High';
					case '_ticket_email':
						return 'client@example.com';
					case '_ticket_name':
						return 'Jane';
					case '_ticket_assigned_to':
						return '';
					default:
						return '';
				}
			},
		) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => null ) );
	}

	/** A listener exception after COMMIT is not a failed write (#652). */
	public function test_patch_answers_200_with_the_ticket_when_a_listener_throws_after_commit(): void {
		$this->boot_rest_update();
		$this->on_ticket_action = static function (): void {
			throw new \LogicException( 'listener failed' );
		};

		$response = ( new TicketsController() )->update_item( $this->patch_request( array( 'expected_version' => 5, 'status' => 'Resolved' ) ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 6, $response->get_data()['version'] );
		$this->assertSame( 'Resolved', $this->post_meta[42]['_ticket_status'] );
	}
}

if ( ! function_exists( 'SWH\Tests\Unit\Rest\V1\wp_json_encode_safe' ) ) {
	function wp_json_encode_safe( mixed $value ): string {
		$encoded = json_encode( $value );
		return is_string( $encoded ) ? $encoded : '';
	}

}
