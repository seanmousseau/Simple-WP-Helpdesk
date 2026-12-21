<?php
/**
 * Tests for the "Restrict technicians to assigned tickets" access helpers.
 *
 * The setting used to narrow only the classic ticket list. These tests pin the
 * shared definition (swh_is_restricted_to_assigned / swh_user_can_access_ticket),
 * the capability and query filters built on it, and the REST v1 answer for a
 * ticket the caller may not open.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Rest\Bootstrap;
use SWH\Rest\Errors;
use SWH\Rest\V1\RepliesController;
use SWH\Rest\V1\TicketsController;
use WP_Mock;
use WP_REST_Request;

/**
 * A WP_Query that records get()/set() the way pre_get_posts callbacks use it.
 */
final class RecordingQuery extends \WP_Query {
	/** @var array<string,mixed> */
	public array $vars = array();

	/** @param array<string,mixed> $vars Initial query vars. */
	public function __construct( array $vars = array() ) {
		$this->vars = $vars;
	}

	/** @param string $key Query var. @param mixed $default Fallback. @return mixed */
	public function get( $key, $default = '' ) {
		return $this->vars[ $key ] ?? $default;
	}

	/** @param string $key Query var. @param mixed $value Value. @return void */
	public function set( $key, $value ) {
		$this->vars[ $key ] = $value;
	}
}

final class TicketAccessTest extends TestCase {

	/** Technician user ID used throughout. */
	private const TECH = 7;

	/** @var array<int,string[]> User ID => roles. */
	private array $roles = array();

	/** @var array<int,array{type:string,assigned:string}> Post ID => post type and assignee. */
	private array $posts = array();

	/** @var string Value of the routing/restrict_to_assigned setting. */
	private string $setting = 'yes';

	/** @var int Current user ID. */
	private int $current = self::TECH;

	protected function setUp(): void {
		WP_Mock::setUp();
		Bootstrap::reset_for_tests();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/ticket-access.php';

		$this->roles   = array(
			self::TECH => array( 'technician' ),
			8          => array( 'technician' ),
			1          => array( 'administrator' ),
			2          => array( 'technician', 'administrator' ),
			3          => array( 'subscriber' ),
		);
		$this->posts   = array(
			42 => array( 'type' => 'helpdesk_ticket', 'assigned' => '7' ),
			43 => array( 'type' => 'helpdesk_ticket', 'assigned' => '8' ),
			44 => array( 'type' => 'helpdesk_ticket', 'assigned' => '' ),
			50 => array( 'type' => 'post', 'assigned' => '' ),
		);
		$this->setting = 'yes';
		$this->current = self::TECH;

		WP_Mock::userFunction( 'get_option', array( 'return' => function ( string $key, $default = false ) {
			return 'swh_settings_routing' === $key ? array( 'restrict_to_assigned' => $this->setting ) : $default;
		} ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => function () {
			return $this->current;
		} ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => function ( int $id ) {
			return isset( $this->roles[ $id ] ) ? (object) array( 'ID' => $id, 'roles' => $this->roles[ $id ] ) : false;
		} ) );
		WP_Mock::userFunction( 'get_post_type', array( 'return' => function ( int $id ) {
			return $this->posts[ $id ]['type'] ?? false;
		} ) );
		WP_Mock::userFunction( 'get_post_status', array( 'return' => 'publish' ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => function ( int $id, string $key ) {
			return '_ticket_assigned_to' === $key ? ( $this->posts[ $id ]['assigned'] ?? '' ) : '';
		} ) );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	// ---------- swh_is_restricted_to_assigned ---------- //

	public function test_technician_is_restricted_when_setting_on(): void {
		$this->assertTrue( swh_is_restricted_to_assigned() );
		$this->assertTrue( swh_is_restricted_to_assigned( 8 ) );
	}

	public function test_nobody_is_restricted_when_setting_off(): void {
		$this->setting = 'no';
		$this->assertFalse( swh_is_restricted_to_assigned() );
	}

	public function test_administrator_and_dual_role_user_are_never_restricted(): void {
		$this->assertFalse( swh_is_restricted_to_assigned( 1 ) );
		$this->assertFalse( swh_is_restricted_to_assigned( 2 ), 'A technician who is also an administrator is not restricted.' );
	}

	public function test_other_roles_and_no_user_are_not_restricted(): void {
		$this->assertFalse( swh_is_restricted_to_assigned( 3 ) );
		$this->assertFalse( swh_is_restricted_to_assigned( 999 ), 'Unknown user.' );
		$this->current = 0;
		$this->assertFalse( swh_is_restricted_to_assigned(), 'Cron, webhooks and the portal have no current user.' );
	}

	// ---------- swh_user_can_access_ticket ---------- //

	public function test_restricted_technician_reaches_only_assigned_tickets(): void {
		$this->assertTrue( swh_user_can_access_ticket( 42 ) );
		$this->assertFalse( swh_user_can_access_ticket( 43 ), 'Assigned to someone else.' );
		$this->assertFalse( swh_user_can_access_ticket( 44 ), 'Unassigned.' );
	}

	public function test_admin_and_setting_off_reach_every_ticket(): void {
		$this->current = 1;
		$this->assertTrue( swh_user_can_access_ticket( 44 ) );
		$this->current = self::TECH;
		$this->setting = 'no';
		$this->assertTrue( swh_user_can_access_ticket( 44 ) );
		$this->assertTrue( swh_user_can_access_ticket( 43 ) );
	}

	public function test_non_ticket_ids_are_not_this_functions_business(): void {
		$this->assertTrue( swh_user_can_access_ticket( 50 ), 'A normal post.' );
		$this->assertTrue( swh_user_can_access_ticket( 9999 ), 'No such post.' );
		$this->assertTrue( swh_user_can_access_ticket( 0 ) );
	}

	// ---------- map_meta_cap ---------- //

	public function test_map_meta_cap_denies_read_edit_delete_of_unassigned_ticket(): void {
		foreach ( array( 'read_post', 'edit_post', 'delete_post' ) as $cap ) {
			$this->assertSame(
				array( 'do_not_allow' ),
				swh_ticket_access_map_meta_cap( array( 'edit_others_posts' ), $cap, self::TECH, array( 44 ) ),
				"$cap on an unassigned ticket must be denied."
			);
			$this->assertSame(
				array( 'do_not_allow' ),
				swh_ticket_access_map_meta_cap( array( 'edit_others_posts' ), $cap, self::TECH, array( 43 ) ),
				"$cap on another technician's ticket must be denied."
			);
		}
	}

	public function test_map_meta_cap_leaves_assigned_tickets_and_other_users_alone(): void {
		$caps = array( 'edit_others_posts' );
		$this->assertSame( $caps, swh_ticket_access_map_meta_cap( $caps, 'edit_post', self::TECH, array( 42 ) ) );
		$this->assertSame( $caps, swh_ticket_access_map_meta_cap( $caps, 'edit_post', 1, array( 44 ) ), 'Administrator.' );
		$this->assertSame( $caps, swh_ticket_access_map_meta_cap( $caps, 'edit_post', self::TECH, array( 50 ) ), 'Not a ticket.' );
		$this->assertSame( $caps, swh_ticket_access_map_meta_cap( $caps, 'edit_posts', self::TECH, array( 44 ) ), 'Other capabilities.' );
		$this->setting = 'no';
		$this->assertSame( $caps, swh_ticket_access_map_meta_cap( $caps, 'edit_post', self::TECH, array( 44 ) ), 'Setting off.' );
	}

	public function test_map_meta_cap_judges_the_user_being_checked_not_the_current_one(): void {
		$this->current = 1; // An administrator is logged in, asking about technician 7.
		$this->assertSame(
			array( 'do_not_allow' ),
			swh_ticket_access_map_meta_cap( array( 'edit_others_posts' ), 'edit_post', self::TECH, array( 44 ) )
		);
	}

	// ---------- pre_get_posts ---------- //

	public function test_query_clause_added_for_restricted_technician_on_ticket_queries(): void {
		$query = new RecordingQuery( array( 'post_type' => 'helpdesk_ticket' ) );
		swh_ticket_access_restrict_query( $query );
		$this->assertSame(
			array( array( 'key' => '_ticket_assigned_to', 'value' => '7', 'compare' => '=' ) ),
			$query->vars['meta_query']
		);
	}

	public function test_query_clause_applies_when_post_type_list_includes_tickets(): void {
		$query = new RecordingQuery( array( 'post_type' => array( 'post', 'helpdesk_ticket' ) ) );
		swh_ticket_access_restrict_query( $query );
		$this->assertArrayHasKey( 'meta_query', $query->vars );
	}

	public function test_query_clause_keeps_existing_clauses_joined_with_and(): void {
		$existing = array(
			'relation' => 'OR',
			array( 'key' => '_ticket_assigned_to', 'value' => '', 'compare' => '=' ),
			array( 'key' => '_ticket_assigned_to', 'compare' => 'NOT EXISTS' ),
		);
		$query    = new RecordingQuery( array( 'post_type' => 'helpdesk_ticket', 'meta_query' => $existing ) );
		swh_ticket_access_restrict_query( $query );
		$this->assertSame( 'AND', $query->vars['meta_query']['relation'] );
		$this->assertSame( $existing, $query->vars['meta_query'][0], 'The OR group stays one group.' );
		$this->assertSame( '7', $query->vars['meta_query'][1]['value'] );
	}

	public function test_query_clause_is_added_once_per_query(): void {
		$query = new RecordingQuery( array( 'post_type' => 'helpdesk_ticket' ) );
		swh_ticket_access_restrict_query( $query );
		$first = $query->vars['meta_query'];
		swh_ticket_access_restrict_query( $query );
		$this->assertSame( $first, $query->vars['meta_query'] );
	}

	public function test_query_untouched_for_other_post_types_admins_and_setting_off(): void {
		$other = new RecordingQuery( array( 'post_type' => 'post' ) );
		swh_ticket_access_restrict_query( $other );
		$this->assertArrayNotHasKey( 'meta_query', $other->vars );

		$this->current = 1;
		$admin         = new RecordingQuery( array( 'post_type' => 'helpdesk_ticket' ) );
		swh_ticket_access_restrict_query( $admin );
		$this->assertArrayNotHasKey( 'meta_query', $admin->vars );

		$this->current = self::TECH;
		$this->setting = 'no';
		$off           = new RecordingQuery( array( 'post_type' => 'helpdesk_ticket' ) );
		swh_ticket_access_restrict_query( $off );
		$this->assertArrayNotHasKey( 'meta_query', $off->vars );
	}

	public function test_client_portal_lists_are_not_narrowed(): void {
		// A technician who is also a client of the helpdesk sees their own tickets in the portal.
		$query = new RecordingQuery( array( 'post_type' => 'helpdesk_ticket', 'swh_portal_query' => true ) );
		swh_ticket_access_restrict_query( $query );
		$this->assertArrayNotHasKey( 'meta_query', $query->vars );
	}

	// ---------- REST v1: an unreachable ticket looks missing ---------- //

	private function stub_rest_post( int $id ): void {
		WP_Mock::userFunction( 'get_post', array( 'return' => function ( int $post_id ) {
			return isset( $this->posts[ $post_id ] )
				? new \WP_Post( array( 'ID' => $post_id, 'post_type' => $this->posts[ $post_id ]['type'] ) )
				: null;
		} ) );
	}

	/** @return array<string,array{0:int}> */
	public static function unreachable_and_missing(): array {
		return array(
			'unassigned'   => array( 44 ),
			'other tech'   => array( 43 ),
			'missing'      => array( 999 ),
		);
	}

	/** @dataProvider unreachable_and_missing */
	public function test_rest_v1_get_ticket_answers_the_same_as_a_missing_ticket( int $id ): void {
		$this->stub_rest_post( $id );
		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets/' . $id );
		$req->set_param( 'id', $id );
		$err = ( new TicketsController() )->get_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::NOT_FOUND, $err->get_error_code() );
		$this->assertSame( 404, $err->get_error_data()['status'] );
		$this->assertSame( 'Ticket not found.', $err->get_error_message() );
	}

	/** @dataProvider unreachable_and_missing */
	public function test_rest_v1_patch_ticket_answers_the_same_as_a_missing_ticket( int $id ): void {
		$this->stub_rest_post( $id );
		$req = new WP_REST_Request( 'PATCH', '/swh/v1/tickets/' . $id );
		$req->set_param( 'id', $id );
		$req->set_param( 'status', 'Closed' );
		$err = ( new TicketsController() )->update_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( Errors::NOT_FOUND, $err->get_error_code() );
		$this->assertSame( 404, $err->get_error_data()['status'] );
	}

	/** @dataProvider unreachable_and_missing */
	public function test_rest_v1_replies_answer_the_same_as_a_missing_ticket( int $id ): void {
		$this->stub_rest_post( $id );
		$req = new WP_REST_Request( 'GET', '/swh/v1/tickets/' . $id . '/replies' );
		$req->set_param( 'id', $id );
		$list = ( new RepliesController() )->get_items( $req );
		$this->assertInstanceOf( \WP_Error::class, $list );
		$this->assertSame( Errors::NOT_FOUND, $list->get_error_code() );

		$req->set_param( 'body', 'hello' );
		$create = ( new RepliesController() )->create_item( $req );
		$this->assertInstanceOf( \WP_Error::class, $create );
		$this->assertSame( Errors::NOT_FOUND, $create->get_error_code() );
		$this->assertSame( 404, $create->get_error_data()['status'] );
	}
}
