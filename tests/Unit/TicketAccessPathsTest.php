<?php
/**
 * One test per path that lists, counts, searches or opens a ticket, proving the
 * "Restrict technicians to assigned tickets" rule reaches it (4.2.0 review M-6),
 * plus the Comments screen, Add New, attachment and bulk cases of round 2.
 *
 * Controllers that build a WP_Query are run with the query args they produce, then
 * through the real pre_get_posts filter. Controllers that check `edit_post` are run
 * with `current_user_can()` answering through the real map_meta_cap filter.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Rest\BulkController;
use SWH\Rest\InboxController;
use SWH\Rest\PaletteController;
use SWH\Rest\TicketController;
use WP_Mock;
use WP_REST_Request;

/** Inbox controller that records the query args instead of running them. */
final class ArgsCapturingInbox extends InboxController {
	/** @var array<string,mixed> */
	public array $args = array();

	/** @param array<string,mixed> $args Query args. */
	protected function run_query( array $args ): array {
		$this->args = $args;
		return array( 'posts' => array(), 'found_posts' => 0 );
	}
}

/** A WP_Query that records get()/set(). */
class PathsQuery extends \WP_Query {
	/** @var array<string,mixed> */
	public array $vars = array();

	/** @param array<string,mixed> $vars Initial query vars. */
	public function __construct( array $vars = array() ) {
		$this->vars = $vars;
	}

	/** @param string $key Var. @param mixed $default Fallback. @return mixed */
	public function get( $key, $default = '' ) {
		return $this->vars[ $key ] ?? $default;
	}

	/** @param string $key Var. @param mixed $value Value. @return void */
	public function set( $key, $value ) {
		$this->vars[ $key ] = $value;
	}
}

/** Stands in for wp_die(). */
final class PathsStop extends \RuntimeException {}

final class TicketAccessPathsTest extends TestCase {

	private const TECH = 7;

	/** @var array<int,array{type:string,assigned:string,status:string,author:int}> */
	private array $posts = array();

	private string $setting = 'yes';

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		if ( ! function_exists( 'absint' ) ) {
			require_once __DIR__ . '/_csat_absint_stub.php';
		}
		require_once SWH_PLUGIN_DIR . 'admin/class-ticket-list.php';

		$this->setting = 'yes';
		$this->posts   = array(
			42 => array( 'type' => 'helpdesk_ticket', 'assigned' => '7', 'status' => 'publish', 'author' => 1 ),
			43 => array( 'type' => 'helpdesk_ticket', 'assigned' => '8', 'status' => 'publish', 'author' => 1 ),
			44 => array( 'type' => 'helpdesk_ticket', 'assigned' => '', 'status' => 'publish', 'author' => 1 ),
			45 => array( 'type' => 'helpdesk_ticket', 'assigned' => '', 'status' => 'auto-draft', 'author' => 7 ),
			46 => array( 'type' => 'helpdesk_ticket', 'assigned' => '', 'status' => 'auto-draft', 'author' => 8 ),
		);

		WP_Mock::userFunction( 'get_option', array( 'return' => function ( string $key, $default = false ) {
			return 'swh_settings_routing' === $key ? array( 'restrict_to_assigned' => $this->setting ) : $default;
		} ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => self::TECH ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => function ( int $id ) {
			return (object) array( 'ID' => $id, 'roles' => array( 'technician' ) );
		} ) );
		WP_Mock::userFunction( 'get_post_type', array( 'return' => function ( int $id ) {
			return $this->posts[ $id ]['type'] ?? false;
		} ) );
		WP_Mock::userFunction( 'get_post_status', array( 'return' => function ( int $id ) {
			return $this->posts[ $id ]['status'] ?? false;
		} ) );
		WP_Mock::userFunction( 'get_post_field', array( 'return' => function ( string $field, int $id ) {
			return 'post_author' === $field ? ( $this->posts[ $id ]['author'] ?? 0 ) : '';
		} ) );
		WP_Mock::userFunction( 'get_post', array( 'return' => function ( int $id ) {
			return isset( $this->posts[ $id ] ) ? new \WP_Post( array( 'ID' => $id, 'post_type' => $this->posts[ $id ]['type'] ) ) : null;
		} ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => function ( int $id, string $key ) {
			if ( '_ticket_assigned_to' === $key ) {
				return $this->posts[ $id ]['assigned'] ?? '';
			}
			return '_swh_version' === $key ? '5' : '';
		} ) );
		// current_user_can( 'edit_post' ) answers the way core does: through map_meta_cap.
		WP_Mock::userFunction( 'current_user_can', array( 'return' => function ( string $cap, $id = null ) {
			if ( null === $id ) {
				return true;
			}
			$caps = swh_ticket_access_map_meta_cap( array( 'edit_others_posts' ), $cap, self::TECH, array( $id ) );
			return array( 'do_not_allow' ) !== $caps;
		} ) );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'sanitize_key', array( 'return' => fn( $v ) => strtolower( (string) $v ) ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		$_GET = array();
	}

	/**
	 * Runs query args through the real pre_get_posts filter.
	 *
	 * @param array<string,mixed> $args Query args.
	 * @return array<int|string,mixed> The resulting meta_query.
	 */
	private function filtered_meta_query( array $args ): array {
		$q = new PathsQuery( $args );
		swh_ticket_access_restrict_query( $q );
		$this->assertIsArray( $q->vars['meta_query'] ?? null, 'The assigned-to clause must be present.' );
		return $q->vars['meta_query'];
	}

	/** @param array<int|string,mixed> $meta Meta query. */
	private function assertIsAssignedToClause( array $meta ): void {
		$last = end( $meta );
		$this->assertSame( '_ticket_assigned_to', $last['key'] );
		$this->assertSame( '7', $last['value'] );
	}

	// ---- Inbox list and counts (`total` is found_posts of this query) ---- //

	/** @return array<string,array{0:string}> */
	public static function inbox_views(): array {
		return array(
			'all' => array( 'all' ), 'unassigned' => array( 'unassigned' ), 'my_open' => array( 'my_open' ),
			'high' => array( 'high_priority' ), 'resolved' => array( 'resolved_this_week' ), 'status' => array( 'status:open' ),
		);
	}

	/** @dataProvider inbox_views */
	public function test_inbox_list_query_is_narrowed( string $view ): void {
		$ctl = new ArgsCapturingInbox();
		$req = new WP_REST_Request( 'GET', '/swh-admin/v1/tickets' );
		$req->set_param( 'view', $view );
		$ctl->get_items( $req );
		$this->assertSame( 'helpdesk_ticket', $ctl->args['post_type'] );
		$this->assertIsAssignedToClause( $this->filtered_meta_query( $ctl->args ) );
	}

	// ---- Palette search ---- //

	/** @return array<string,array{0:string}> */
	public static function palette_queries(): array {
		return array( 'by title' => array( 'printer' ), 'by id' => array( '44' ), 'empty' => array( '' ) );
	}

	/** @dataProvider palette_queries */
	public function test_palette_query_is_narrowed( string $q ): void {
		$captured = null;
		WP_Mock::userFunction( 'get_posts', array( 'return' => function ( array $args ) use ( &$captured ) {
			$captured = $args;
			return array();
		} ) );
		$req = new WP_REST_Request( 'GET', '/swh-admin/v1/palette' );
		$req->set_param( 'q', $q );
		( new PaletteController() )->suggest( $req );
		$this->assertIsArray( $captured );
		$this->assertIsAssignedToClause( $this->filtered_meta_query( $captured ) );
	}

	// ---- Bulk ---- //

	public function test_bulk_refuses_inaccessible_tickets_without_revealing_their_version(): void {
		$req = new WP_REST_Request( 'POST', '/swh-admin/v1/bulk-action' );
		$req->set_param( 'action', 'status' );
		$req->set_param( 'params', array( 'status' => 'Closed' ) );
		$req->set_param( 'ticket_ids', array( 43, 44 ) );
		$req->set_param( 'version_map', array( 43 => 5, 44 => 5 ) );
		$data = ( new BulkController() )->bulk_action( $req )->get_data();
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertCount( 2, $data['conflicts'] );
		foreach ( $data['conflicts'] as $c ) {
			$this->assertSame( 'forbidden', $c['error'] );
			$this->assertSame( 0, $c['version_now'], 'No ticket data for a ticket the caller may not open.' );
		}
	}

	// ---- Drawer get / patch / reply (all three routes share permissions_check) ---- //

	public function test_drawer_routes_all_use_the_per_ticket_permission_check(): void {
		$callbacks = array();
		WP_Mock::userFunction( 'register_rest_route', array( 'return' => function ( $ns, $route, $args ) use ( &$callbacks ) {
			$callbacks[ $route . ' ' . $args['methods'] ] = $args['permission_callback'];
			return true;
		} ) );
		$ctl = new TicketController();
		$ctl->register_routes();
		$this->assertCount( 3, $callbacks );
		foreach ( $callbacks as $cb ) {
			$this->assertSame( array( $ctl, 'permissions_check' ), $cb );
		}
		$this->assertFalse( $this->drawer_allows( 44 ), 'Unassigned.' );
		$this->assertFalse( $this->drawer_allows( 43 ), 'Another technician\'s.' );
		$this->assertTrue( $this->drawer_allows( 42 ), 'Own.' );
	}

	private function drawer_allows( int $id ): bool {
		$req = new WP_REST_Request( 'GET', '/swh-admin/v1/tickets/' . $id );
		$req->set_param( 'id', $id );
		return ( new TicketController() )->permissions_check( $req );
	}

	// ---- Classic list (filters keep working, restriction is added after them) ---- //

	public function test_classic_list_keeps_filters_and_adds_the_restriction(): void {
		WP_Mock::userFunction( 'is_admin', array( 'return' => true ) );
		$_GET['swh_filter_status'] = 'Open';
		$q = new class( array( 'post_type' => 'helpdesk_ticket' ) ) extends PathsQuery {
			public function is_main_query() {
				return true;
			}
		};
		swh_ticket_list_query( $q );
		swh_ticket_access_restrict_query( $q );
		$meta = $q->vars['meta_query'];
		$this->assertSame( 'AND', $meta['relation'] );
		$this->assertSame( '_ticket_status', $meta[0][0]['key'] );
		$this->assertIsAssignedToClause( $meta );
	}

	// ---- post.php ---- //

	public function test_classic_edit_screen_refuses_an_inaccessible_ticket(): void {
		WP_Mock::userFunction( 'wp_die', array( 'return' => function () {
			throw new PathsStop( 'die' );
		} ) );
		$_GET['post'] = '44';
		$this->expectException( PathsStop::class );
		swh_restrict_ticket_edit();
	}

	// ---- I-1: the Comments screen ---- //

	public function test_comments_screen_ignores_reply_type_and_ticket_filter_for_restricted_technician(): void {
		$args = swh_ticket_access_comment_list_args( array( 'type' => 'helpdesk_reply', 'post_id' => 44, 'status' => 'all' ) );
		$this->assertSame( '', $args['type'] );
		$this->assertSame( 0, $args['post_id'] );
		$this->assertSame( 'all', $args['status'], 'Other arguments stay.' );
	}

	public function test_comments_screen_is_untouched_when_not_restricted(): void {
		$this->setting = 'no';
		$in            = array( 'type' => 'helpdesk_reply', 'post_id' => 44 );
		$this->assertSame( $in, swh_ticket_access_comment_list_args( $in ) );
		$this->assertSame( 'stats', swh_ticket_access_count_comments( 'stats', 0 ) );
	}

	public function test_comment_counts_are_only_replaced_for_the_whole_site(): void {
		$this->assertSame( 'stats', swh_ticket_access_count_comments( 'stats', 44 ), 'A per-post count is left alone.' );
	}

	public function test_replies_stay_hidden_from_core_comment_queries(): void {
		// The helpdesk filter excludes ticket comments unless asked; with the list args reset
		// above, the screen's query carries neither exception.
		global $wpdb;
		$wpdb = new class() {
			public string $comments = 'wp_comments';
			public string $posts    = 'wp_posts';
			public function prepare( string $sql, ...$args ): string {
				return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
			}
		};
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		$query              = new \stdClass();
		$query->query_vars  = swh_ticket_access_comment_list_args( array( 'type' => 'helpdesk_reply', 'post_id' => 44 ) );
		$clauses            = swh_exclude_helpdesk_comments( array( 'where' => '' ), $query );
		$this->assertStringContainsString( "post_type = 'helpdesk_ticket'", $clauses['where'] );
	}

	// ---- I-2: Add New ---- //

	public function test_restricted_technician_may_open_their_own_auto_draft_only(): void {
		$this->assertTrue( swh_user_can_access_ticket( 45 ), 'Own auto-draft.' );
		$this->assertFalse( swh_user_can_access_ticket( 46 ), 'Someone else\'s auto-draft.' );
		$this->assertFalse( swh_user_can_access_ticket( 44 ), 'A saved unassigned ticket stays closed.' );
		$this->assertSame(
			array( 'edit_others_posts' ),
			swh_ticket_access_map_meta_cap( array( 'edit_others_posts' ), 'edit_post', self::TECH, array( 45 ) )
		);
	}

	// ---- M-1: attachments ---- //

	public function test_staff_bypass_of_the_attachment_token_check_respects_the_restriction(): void {
		WP_Mock::userFunction( 'wp_get_upload_dir', array( 'return' => array( 'basedir' => '/nonexistent-swh-test' ) ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $v ) => rtrim( (string) $v, '/' ) . '/' ) );
		$own   = swh_resolve_file_request( 42, 'x.png', '' );
		$other = swh_resolve_file_request( 44, 'x.png', '' );
		$this->assertNotSame( 403, $own['status'], 'Assigned ticket: staff path (no token needed).' );
		$this->assertSame( 403, $other['status'], 'Unassigned ticket: falls back to the client token check.' );
		$this->assertSame( 'Access denied.', $other['message'] );
	}
}
