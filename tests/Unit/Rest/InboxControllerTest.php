<?php
/**
 * Unit tests for SWH\Rest\InboxController.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Rest;

use SWH\Rest\InboxController;
use SWH\Rest\V1\TicketsController;
use WP_Mock;
use WP_REST_Request;
use PHPUnit\Framework\TestCase;

/**
 * Testable subclass that injects query results without hitting WP_Query.
 */
final class TestableInboxController extends InboxController {
	/** @var array{posts:int[],found_posts:int} */
	public array $stub_result = array(
		'posts'       => array(),
		'found_posts' => 0,
	);

	/** @var array<string,mixed> Arguments of the last query. */
	public array $last_args = array();

	/** @param array<string,mixed> $args */
	protected function run_query( array $args ): array {
		$this->last_args = $args;
		return $this->stub_result;
	}
}

/**
 * Tests for InboxController.
 */
final class InboxControllerTest extends TestCase {
	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		// Unset options, so the open-status list comes from the plugin defaults.
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $fallback ) );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => static fn( $hook, $args ) => $args[0] ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_admin_and_public_namespaces_are_distinct(): void {
		$this->assertNotSame(
			InboxController::NAMESPACE,
			TicketsController::NAMESPACE,
			'Admin internal and public REST namespaces must not collide. See PR #519 root cause.'
		);
	}

	public function test_register_routes_registers_get_tickets(): void {
		WP_Mock::userFunction(
			'register_rest_route',
			array(
				// v4.1.0 (Cliff 1 fix): admin-internal listing moved off `swh/v1`
				// so it no longer collides with the public V1 TicketsController.
				'args'  => array( 'swh-admin/v1', '/tickets', WP_Mock\Functions::type( 'array' ) ),
				'times' => 1,
			)
		);

		( new InboxController() )->register_routes();
		$this->addToAssertionCount( 1 ); // WP_Mock expectation counts as assertion.
	}

	public function test_get_items_returns_ticket_list_shape(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );

		$controller              = new TestableInboxController();
		$controller->stub_result = array(
			'posts'       => array( 1247, 1246, 1245 ),
			'found_posts' => 3,
		);

		$this->mock_ticket_payload( 1247, 'open', 'Login throwing 500s', 'bob@example.com', HOUR_IN_SECONDS * 2 );
		$this->mock_ticket_payload( 1246, 'in_progress', 'Cannot download invoice', 'alice@example.com', HOUR_IN_SECONDS * 3 );
		$this->mock_ticket_payload( 1245, 'open', 'Feature: dark mode', 'carol@example.com', HOUR_IN_SECONDS * 5 );

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$req->set_param( 'view', 'unassigned' );
		$req->set_param( 'page', 1 );
		$req->set_param( 'per_page', 50 );
		$req->set_param( 'sort', 'last_reply_desc' );
		$req->set_param( 'search', '' );

		$response = $controller->get_items( $req );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'tickets', $data );
		$this->assertArrayHasKey( 'total', $data );
		$this->assertCount( 3, $data['tickets'] );
		$this->assertSame( 3, $data['total'] );
		$this->assertSame( 1247, $data['tickets'][0]['id'] );
		$this->assertSame( 'Login throwing 500s', $data['tickets'][0]['title'] );
	}

	public function test_get_items_total_reflects_full_count_not_page_size(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );

		$controller = new TestableInboxController();
		// Simulate 87 total results but only 50 on this page.
		$controller->stub_result = array(
			'posts'       => range( 1000, 1049 ),
			'found_posts' => 87,
		);

		foreach ( range( 1000, 1049 ) as $id ) {
			WP_Mock::userFunction(
				'get_post',
				array(
					'args'   => array( $id ),
					'return' => (object) array(
						'ID'            => $id,
						'post_title'    => "Ticket $id",
						'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
					),
				)
			);
			// swh_get_* stubs (intercepted when helpers.php not yet loaded).
			WP_Mock::userFunction(
				'swh_get_string_meta',
				array(
					'args'   => array( $id, '_ticket_status' ),
					'return' => 'open',
				)
			);
			WP_Mock::userFunction(
				'swh_get_string_meta',
				array(
					'args'   => array( $id, '_ticket_priority' ),
					'return' => 'normal',
				)
			);
			WP_Mock::userFunction(
				'swh_get_int_meta',
				array(
					'args'   => array( $id, '_ticket_assigned_to' ),
					'return' => 0,
				)
			);
			WP_Mock::userFunction(
				'swh_get_string_meta',
				array(
					'args'   => array( $id, '_ticket_email' ),
					'return' => 'user@example.com',
				)
			);
			WP_Mock::userFunction(
				'swh_get_int_meta',
				array(
					'args'   => array( $id, '_swh_last_activity_at' ),
					'return' => time() - 3600,
				)
			);
			// get_post_meta stubs (cover when helpers.php IS loaded + Phase C version).
			WP_Mock::userFunction(
				'get_post_meta',
				array(
					'args'   => array( $id, '_ticket_status', true ),
					'return' => 'open',
				)
			);
			WP_Mock::userFunction(
				'get_post_meta',
				array(
					'args'   => array( $id, '_ticket_priority', true ),
					'return' => 'normal',
				)
			);
			WP_Mock::userFunction(
				'get_post_meta',
				array(
					'args'   => array( $id, '_ticket_assigned_to', true ),
					'return' => '0',
				)
			);
			WP_Mock::userFunction(
				'get_post_meta',
				array(
					'args'   => array( $id, '_ticket_email', true ),
					'return' => 'user@example.com',
				)
			);
			WP_Mock::userFunction(
				'get_post_meta',
				array(
					'args'   => array( $id, '_swh_last_activity_at', true ),
					'return' => (string) ( time() - 3600 ),
				)
			);
			WP_Mock::userFunction(
				'get_post_meta',
				array(
					'args'   => array( $id, '_swh_version', true ),
					'return' => '1',
				)
			);
			$this->mock_indicator_meta( $id, '', '' );
		}

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$req->set_param( 'view', 'unassigned' );
		$req->set_param( 'page', 1 );
		$req->set_param( 'per_page', 50 );
		$req->set_param( 'sort', 'last_reply_desc' );
		$req->set_param( 'search', '' );

		$response = $controller->get_items( $req );
		$data     = $response->get_data();

		$this->assertSame( 87, $data['total'] );
		$this->assertCount( 50, $data['tickets'] );
	}

	/**
	 * Stub the two indicator meta reads (v4.2.3): _swh_unread and _ticket_sla_status.
	 *
	 * @param int    $id     Ticket post ID.
	 * @param string $unread Raw _swh_unread value.
	 * @param string $sla    Raw _ticket_sla_status value.
	 * @param ?int   $times  Expected get_post_meta call count per read, or null for any.
	 */
	private function mock_indicator_meta( int $id, string $unread, string $sla, ?int $times = null ): void {
		// Count the reads where they really happen: through get_post_meta() when the
		// real helpers.php is loaded, or through the stubbed helper when this file runs alone.
		$real_helper = function_exists( 'swh_get_string_meta' )
			&& str_ends_with( (string) ( new \ReflectionFunction( 'swh_get_string_meta' ) )->getFileName(), 'helpers.php' );
		foreach ( array(
			'_swh_unread'        => $unread,
			'_ticket_sla_status' => $sla,
		) as $key => $value ) {
			$helper = array(
				'args'   => array( $id, $key ),
				'return' => $value,
			);
			$meta   = array(
				'args'   => array( $id, $key, true ),
				'return' => $value,
			);
			if ( null !== $times ) {
				if ( $real_helper ) {
					$meta['times'] = $times;
				} else {
					$helper['times'] = $times;
				}
			}
			WP_Mock::userFunction( 'swh_get_string_meta', $helper );
			WP_Mock::userFunction( 'get_post_meta', $meta );
		}
	}

	/**
	 * Call the private prepare_row() on a controller.
	 *
	 * @param int $id Ticket post ID.
	 * @return array<string,mixed>|null
	 */
	private function call_prepare_row( int $id ): ?array {
		$method = new \ReflectionMethod( InboxController::class, 'prepare_row' );
		/** @var array<string,mixed>|null $row */
		$row = $method->invoke( new TestableInboxController(), $id );
		return $row;
	}

	/**
	 * The row exposes unread (bool) and sla ('' | 'warn' | 'breach') from post meta; any other SLA value is ''.
	 */
	public function test_prepare_row_exposes_unread_and_sla(): void {
		$cases = array(
			2001 => array( '1', 'breach', true, 'breach' ),
			2002 => array( '1', 'warn', true, 'warn' ),
			2003 => array( '', '', false, '' ),
			2004 => array( '0', 'bogus', false, '' ),
		);
		foreach ( $cases as $id => $case ) {
			$this->mock_ticket_payload( $id, 'open', "Ticket $id", 'a@example.com', 60, false );
			$this->mock_indicator_meta( $id, $case[0], $case[1] );
			$row = $this->call_prepare_row( $id );
			$this->assertIsArray( $row );
			$this->assertSame( $case[2], $row['unread'], "unread for $id" );
			$this->assertSame( $case[3], $row['sla'], "sla for $id" );
		}
	}

	/**
	 * The indicators come from the post-meta cache the other row fields already prime: each key is read once, no extra lookups.
	 */
	public function test_prepare_row_adds_no_extra_queries(): void {
		$this->mock_ticket_payload( 2010, 'open', 'Ticket 2010', 'a@example.com', 60, false );
		$this->mock_indicator_meta( 2010, '1', 'warn', 1 );
		WP_Mock::userFunction( 'get_posts', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'get_comments', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'update_post_meta', array( 'times' => 0 ) );
		WP_Mock::userFunction( 'delete_post_meta', array( 'times' => 0 ) );

		$row = $this->call_prepare_row( 2010 );
		$this->assertIsArray( $row );
		$this->assertTrue( $row['unread'] );
		$this->assertSame( 'warn', $row['sla'] );
	}

	/**
	 * @param int    $id          Ticket post ID.
	 * @param string $status      Ticket status.
	 * @param string $title       Post title.
	 * @param string $email       Author email.
	 * @param int    $age_seconds Age of the ticket in seconds.
	 * @param bool   $with_indicators Stub the indicator meta as empty (unread no, SLA none).
	 */
	private function mock_ticket_payload( int $id, string $status, string $title, string $email, int $age_seconds, bool $with_indicators = true ): void {
		if ( $with_indicators ) {
			$this->mock_indicator_meta( $id, '', '' );
		}
		WP_Mock::userFunction(
			'get_post',
			array(
				'args'   => array( $id ),
				'return' => (object) array(
					'ID'            => $id,
					'post_title'    => $title,
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - $age_seconds ),
				),
			)
		);
		// swh_get_string_meta / swh_get_int_meta stubs — intercepted when helpers.php
		// is NOT yet loaded into the process.
		WP_Mock::userFunction(
			'swh_get_string_meta',
			array(
				'args'   => array( $id, '_ticket_status' ),
				'return' => $status,
			)
		);
		WP_Mock::userFunction(
			'swh_get_string_meta',
			array(
				'args'   => array( $id, '_ticket_priority' ),
				'return' => 'normal',
			)
		);
		WP_Mock::userFunction(
			'swh_get_int_meta',
			array(
				'args'   => array( $id, '_ticket_assigned_to' ),
				'return' => 0,
			)
		);
		WP_Mock::userFunction(
			'swh_get_string_meta',
			array(
				'args'   => array( $id, '_ticket_email' ),
				'return' => $email,
			)
		);
		WP_Mock::userFunction(
			'swh_get_int_meta',
			array(
				'args'   => array( $id, '_swh_last_activity_at' ),
				'return' => time() - $age_seconds,
			)
		);
		// get_post_meta stubs — cover the case where helpers.php IS already loaded
		// (making swh_get_string_meta/swh_get_int_meta non-interceptable) AND the
		// direct TicketVersion::current() call added in Phase C.
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( $id, '_ticket_status', true ),
				'return' => $status,
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( $id, '_ticket_priority', true ),
				'return' => 'normal',
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( $id, '_ticket_assigned_to', true ),
				'return' => '0',
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( $id, '_ticket_email', true ),
				'return' => $email,
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( $id, '_swh_last_activity_at', true ),
				'return' => (string) ( time() - $age_seconds ),
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'args'   => array( $id, '_swh_version', true ),
				'return' => '1',
			)
		);
	}

	/**
	 * Synthetic status:* views (v4.0.0 #359) produce query args with meta_query on _ticket_status.
	 *
	 * TestableInboxController stubs run_query so no DB is touched; this test
	 * verifies that build_query_args is called without error and that the
	 * response shape is correct when view=status:open.
	 */
	public function test_synthetic_status_view_returns_correct_shape(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );

		$controller              = new TestableInboxController();
		$controller->stub_result = array(
			'posts'       => array(),
			'found_posts' => 0,
		);

		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$req->set_param( 'view', 'status:open' );
		$req->set_param( 'page', 1 );
		$req->set_param( 'per_page', 50 );
		$req->set_param( 'sort', 'last_reply_desc' );
		$req->set_param( 'search', '' );
		$req->set_param( 'range_start', '' );
		$req->set_param( 'range_end', '' );

		$response = $controller->get_items( $req );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'tickets', $data );
		$this->assertArrayHasKey( 'total', $data );
		$this->assertSame( 0, $data['total'] );
		$this->assertCount( 0, $data['tickets'] );
	}
	/**
	 * "Resolved this week" matches the configured resolved label and the
	 * `_resolved_timestamp` meta that resolving writes (Gate 3, 4.3.0).
	 */
	public function test_resolved_this_week_uses_configured_label_and_resolved_timestamp(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );

		$controller = new TestableInboxController();
		$req        = new WP_REST_Request( 'GET', '/swh/v1/tickets' );
		$req->set_param( 'view', 'resolved_this_week' );
		$req->set_param( 'page', 1 );
		$req->set_param( 'per_page', 50 );
		$req->set_param( 'sort', 'last_reply_desc' );
		$req->set_param( 'search', '' );
		$req->set_param( 'range_start', '' );
		$req->set_param( 'range_end', '' );

		$before = time() - WEEK_IN_SECONDS;
		$this->assertSame( 200, $controller->get_items( $req )->get_status() );

		$clauses = $controller->last_args['meta_query'] ?? null;
		$this->assertIsArray( $clauses );
		$this->assertSame( '_ticket_status', $clauses[0]['key'] );
		$this->assertSame( 'Resolved', $clauses[0]['value'], 'The default label, not the lower-case key.' );
		$this->assertSame( '_resolved_timestamp', $clauses[1]['key'] );
		$this->assertSame( '>=', $clauses[1]['compare'] );
		$this->assertGreaterThanOrEqual( $before, $clauses[1]['value'] );
		$this->assertLessThanOrEqual( time() - WEEK_IN_SECONDS, $clauses[1]['value'] );
	}
}
