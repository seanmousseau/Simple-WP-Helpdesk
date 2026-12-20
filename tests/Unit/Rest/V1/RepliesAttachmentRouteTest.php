<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest\V1;

use PHPUnit\Framework\TestCase;
use SWH\Rest\Bootstrap;
use SWH\Rest\Errors;
use SWH\Rest\RequestState;
use SWH\Rest\V1\RepliesController;
use SWH\Rest\V1\Schemas\Reply;
use SWH\Tests\Support\HookBus;
use WP_Mock;
use WP_REST_Request;

require_once dirname( __DIR__, 3 ) . '/Support/HookBus.php';

/**
 * `GET /swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index}` (#583): reply
 * attachment links go through a route that is as strict as reading the reply.
 */
final class RepliesAttachmentRouteTest extends TestCase {

	private string $base;

	/** @var array<int, array<string, mixed>> Comment meta by comment ID. */
	private array $meta = array();

	/** @var array<int, \WP_Comment> */
	private array $comments = array();

	private HookBus $bus;

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<int, mixed> */
	private array $ticket_meta = array();

	private int $user_id = 0;

	/** @var string[] */
	private array $roles = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->bus = HookBus::install();
		Bootstrap::reset_for_tests();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'src/Rest/V1/Schemas/Reply.php';
		require_once SWH_PLUGIN_DIR . 'src/Rest/V1/RepliesController.php';

		$this->base = sys_get_temp_dir() . '/swh-att-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->base . '/swh-helpdesk', 0777, true );
		file_put_contents( $this->base . '/swh-helpdesk/a.txt', 'FILE-A' );
		file_put_contents( $this->base . '/swh-helpdesk/b.txt', 'FILE-B' );
		file_put_contents( $this->base . '/library.txt', 'MEDIA' );
		file_put_contents( $this->base . '/secret.txt', 'OUTSIDE' );

		$this->meta        = array();
		$this->comments    = array();
		$this->options     = array();
		$this->ticket_meta = array();
		$this->user_id     = 0;
		$this->roles       = array();

		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		WP_Mock::userFunction( 'rest_url', array( 'return' => fn( string $p = '' ) => 'https://example.com/wp-json/' . ltrim( $p, '/' ) ) );
		WP_Mock::userFunction(
			'wp_get_upload_dir',
			array(
				'return' => fn() => array(
					'basedir' => $this->base,
					'baseurl' => 'https://example.com/wp-content/uploads',
				),
			)
		);
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $s ) => rtrim( (string) $s, '/' ) . '/' ) );
		WP_Mock::userFunction(
			'wp_check_filetype',
			array(
				'return' => fn( $f ) => array(
					'ext'  => 'txt',
					'type' => 'text/plain',
				),
			)
		);
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => fn( $id ) => 42 === $id ? new \WP_Post(
					array(
						'ID'        => 42,
						'post_type' => 'helpdesk_ticket',
					)
				) : null,
			)
		);
		WP_Mock::userFunction( 'get_post_type', array( 'return' => fn( $id ) => 42 === $id ? 'helpdesk_ticket' : false ) );
		WP_Mock::userFunction( 'get_post_status', array( 'return' => 'publish' ) );
		WP_Mock::userFunction( 'get_post_field', array( 'return' => 0 ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $this->ticket_meta[ $id ][ $key ] ?? '' ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => fn() => $this->user_id ) );
		WP_Mock::userFunction( 'is_user_logged_in', array( 'return' => fn() => $this->user_id > 0 ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => fn() => in_array( 'technician', $this->roles, true ) || in_array( 'administrator', $this->roles, true ) ) );
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => fn( $id ) => (object) array(
					'roles'        => $this->roles,
					'display_name' => 'T',
				),
			)
		);
		WP_Mock::userFunction( 'metadata_exists', array( 'return' => fn( $type, $id, $key ) => 'post' === $type ? isset( $this->ticket_meta[ $id ][ $key ] ) : isset( $this->meta[ (int) $id ][ $key ] ) ) );
		WP_Mock::userFunction( 'get_comment', array( 'return' => fn( $id ) => $this->comments[ (int) $id ] ?? null ) );
		WP_Mock::userFunction( 'get_comment_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $this->meta[ (int) $id ][ $key ] ?? '' ) );
		WP_Mock::userFunction( 'apply_filters', array( 'return' => fn( $tag, $value ) => $value ) );
		WP_Mock::userFunction( 'wp_delete_file', array( 'return' => null ) );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->base . '/swh-helpdesk/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		foreach ( glob( $this->base . '/*' ) ?: array() as $f ) {
			is_dir( $f ) ? rmdir( $f ) : unlink( $f );
		}
		rmdir( $this->base );
		WP_Mock::tearDown();
	}

	/** @param string[] $urls */
	private function add_reply( int $cid, array $urls, bool $internal = false, int $ticket = 42, string $approved = '1' ): void {
		$c                      = new \WP_Comment(
			array(
				'comment_ID'       => (string) $cid,
				'comment_post_ID'  => (string) $ticket,
				'comment_type'     => 'helpdesk_reply',
				'comment_approved' => $approved,
				'comment_date_gmt' => '2026-05-27 09:00:00',
			)
		);
		$this->comments[ $cid ] = $c;
		$this->meta[ $cid ]     = array(
			'_attachments'      => $urls,
			'_is_internal_note' => $internal ? '1' : '',
		);
	}

	private function url( string $name ): string {
		return 'https://example.com/wp-content/uploads/swh-helpdesk/' . $name;
	}

	private function request( int $reply = 7, int $index = 0, string $scope = 'read', int $ticket = 42 ): WP_REST_Request {
		$req = new WP_REST_Request( 'GET', "/swh/v1/tickets/{$ticket}/replies/{$reply}/attachments/{$index}" );
		$req->set_param( 'id', $ticket );
		$req->set_param( 'reply_id', $reply );
		$req->set_param( 'index', $index );
		RequestState::set(
			$req,
			'api_key',
			array(
				'id'    => 'k1',
				'scope' => $scope,
				'label' => 'k',
			)
		);
		return $req;
	}

	private function assert_not_found( $result ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( Errors::NOT_FOUND, $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertStringNotContainsString( 'txt', (string) $result->get_error_message() );
		$this->assertArrayNotHasKey( 'rest_pre_serve_request', $this->bus->listeners, 'Nothing is streamed.' );
	}

	/** Runs the stream filter the route registered and returns what it printed. */
	private function stream( $response, WP_REST_Request $req ): string {
		$this->assertCount( 1, $this->bus->listeners['rest_pre_serve_request'] );
		ob_start();
		$served = ( $this->bus->listeners['rest_pre_serve_request'][0]['callback'] )( false, $response, $req );
		$out    = (string) ob_get_clean();
		$this->assertTrue( $served );
		return $out;
	}

	public function test_a_parked_ticket_or_reply_serves_no_file_except_to_staff(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ) );
		$this->meta[7]['_swh_retention_retry_after'] = 0;
		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request() ) );

		unset( $this->meta[7]['_swh_retention_retry_after'] );
		$this->ticket_meta[42]['_swh_retention_retry_after'] = 0;
		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request() ) );

		$this->user_id = 5;
		$this->roles   = array( 'technician' );
		$this->assertInstanceOf( \WP_REST_Response::class, ( new RepliesController() )->get_attachment( $this->request() ) );
	}

	public function test_reply_attachment_url_is_the_rest_route_not_the_upload_url(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ), $this->url( 'b.txt' ) ) );

		$items = Reply::from_comment( $this->comments[7] )['attachments'];

		$this->assertCount( 2, $items );
		$this->assertSame( 'https://example.com/wp-json/swh/v1/tickets/42/replies/7/attachments/0', $items[0]['url'] );
		$this->assertSame( 'https://example.com/wp-json/swh/v1/tickets/42/replies/7/attachments/1', $items[1]['url'] );
		$this->assertStringNotContainsString( 'swh-helpdesk', $items[0]['url'] . $items[1]['url'] );
	}

	public function test_a_media_library_attachment_keeps_its_public_url_and_the_index_stays(): void {
		$library = 'https://example.com/wp-content/uploads/library.txt';
		$this->add_reply( 7, array( $library, '', $this->url( 'b.txt' ), 'https://example.com/wp-content/uploads/gone.txt' ) );

		$items = Reply::from_comment( $this->comments[7] )['attachments'];

		$this->assertCount( 3, $items );
		$this->assertSame( $library, $items[0]['url'], 'A Media Library file is not served by the route, so its own address stays.' );
		$this->assertSame( 'https://example.com/wp-json/swh/v1/tickets/42/replies/7/attachments/2', $items[1]['url'], 'The skipped empty entry keeps its number.' );
		$this->assertSame( 'https://example.com/wp-content/uploads/gone.txt', $items[2]['url'] );
	}

	public function test_a_plugin_folder_url_whose_file_is_missing_still_gets_the_route_url(): void {
		$this->add_reply( 7, array( $this->url( 'missing.txt' ) ) );

		$items = Reply::from_comment( $this->comments[7] )['attachments'];

		$this->assertSame( 'https://example.com/wp-json/swh/v1/tickets/42/replies/7/attachments/0', $items[0]['url'], 'The raw address of a protected folder is never given out.' );
	}

	public function test_the_route_is_registered_with_the_read_scope_callback(): void {
		$registered = array();
		WP_Mock::userFunction(
			'register_rest_route',
			array(
				'return' => function ( $ns, $route, $args ) use ( &$registered ) {
					$registered[ $route ] = $args;
					return true;
				},
			)
		);

		( new RepliesController() )->register_routes();

		$route = '/tickets/(?P<id>\d+)/replies/(?P<reply_id>\d+)/attachments/(?P<index>\d+)';
		$this->assertArrayHasKey( $route, $registered );
		$this->assertIsCallable( $registered[ $route ][0]['permission_callback'] );
		$this->assertSame( 'GET', $registered[ $route ][0]['methods'] );
	}

	public function test_attachment_route_streams_the_file_for_a_read_key(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ), $this->url( 'b.txt' ) ) );
		$req = $this->request( 7, 1 );

		$response = ( new RepliesController() )->get_attachment( $req );

		$this->assertSame( 200, $response->get_status() );
		$headers = $response->get_headers();
		$this->assertSame( 'text/plain', $headers['content-type'] );
		$this->assertStringStartsWith( 'attachment;', $headers['content-disposition'] );
		$this->assertSame( 'no-store, private', $headers['cache-control'] );
		$this->assertSame( 'nosniff', $headers['x-content-type-options'] );
		$this->assertSame( '6', $headers['content-length'] );
		$this->assertSame( 'FILE-B', $this->stream( $response, $req ) );
	}

	public function test_attachment_route_offers_the_original_name_for_download(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ) );
		$this->meta[7]['_swh_reply_orignames'] = array( $this->url( 'a.txt' ) => "Rapport \"Q1\"\r\né.txt" );
		$response = ( new RepliesController() )->get_attachment( $this->request( 7, 0 ) );
		$this->assertSame( 'attachment; filename="Rapport Q1_.txt"; filename*=UTF-8\'\'Rapport%20Q1%C3%A9.txt', $response->get_headers()['content-disposition'] );
	}

	public function test_attachment_route_falls_back_to_the_stored_name_without_a_map_entry(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ) );
		$response = ( new RepliesController() )->get_attachment( $this->request( 7, 0 ) );
		$this->assertSame( 'attachment; filename="a.txt"', $response->get_headers()['content-disposition'] );
	}

	public function test_the_stream_filter_ignores_other_requests(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ) );
		$response = ( new RepliesController() )->get_attachment( $this->request() );

		$served = ( $this->bus->listeners['rest_pre_serve_request'][0]['callback'] )( false, $response, $this->request() );

		$this->assertFalse( $served );
	}

	public function test_attachment_route_refuses_an_internal_note_for_a_read_key(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ), true );

		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request( 7, 0, 'read' ) ) );
	}

	public function test_attachment_route_serves_an_internal_note_to_a_write_key(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ), true );
		$req = $this->request( 7, 0, 'write' );

		$response = ( new RepliesController() )->get_attachment( $req );

		$this->assertSame( 'FILE-A', $this->stream( $response, $req ) );
	}

	public function test_a_forged_api_key_param_does_not_unlock_an_internal_note(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ), true );
		$req = $this->request( 7, 0, 'read' );
		$req->set_param( '_swh_api_key', array( 'scope' => 'write' ) );

		$this->assert_not_found( ( new RepliesController() )->get_attachment( $req ) );
	}

	public function test_attachment_route_refuses_an_index_that_does_not_exist(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ) );

		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request( 7, 1 ) ) );
	}

	public function test_attachment_route_refuses_a_reply_of_another_ticket(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ), false, 43 );

		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request( 7, 0 ) ) );
	}

	public function test_attachment_route_refuses_an_unknown_ticket_and_reply(): void {
		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request( 8, 0 ) ) );
		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request( 7, 0, 'read', 99 ) ) );
	}

	public function test_attachment_route_refuses_a_reply_in_the_trash_or_marked_as_spam(): void {
		foreach ( array( 'trash', 'spam' ) as $state ) {
			$this->add_reply( 7, array( $this->url( 'a.txt' ) ), false, 42, $state );
			$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request() ) );
		}
	}

	public function test_attachment_route_refuses_a_restricted_technician_on_an_unassigned_ticket(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ) );
		$this->options['swh_settings_routing'] = array( 'restrict_to_assigned' => 'yes' );
		$this->user_id                         = 5;
		$this->roles                           = array( 'technician' );
		$this->ticket_meta[42]                 = array( '_ticket_assigned_to' => '9' );

		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request() ) );
	}

	public function test_attachment_route_serves_a_restricted_technician_their_own_ticket(): void {
		$this->add_reply( 7, array( $this->url( 'a.txt' ) ) );
		$this->options['swh_settings_routing'] = array( 'restrict_to_assigned' => 'yes' );
		$this->user_id                         = 5;
		$this->roles                           = array( 'technician' );
		$this->ticket_meta[42]                 = array( '_ticket_assigned_to' => '5' );
		$req                                   = $this->request();

		$this->assertSame( 'FILE-A', $this->stream( ( new RepliesController() )->get_attachment( $req ), $req ) );
	}

	public function test_attachment_route_refuses_a_file_outside_the_plugin_folder(): void {
		$this->add_reply(
			7,
			array(
				'https://example.com/wp-content/uploads/library.txt',
				'https://example.com/wp-content/uploads/swh-helpdesk/../secret.txt',
				'https://example.com/wp-content/uploads/swh-helpdesk/missing.txt',
			)
		);

		foreach ( array( 0, 1, 2 ) as $i ) {
			$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request( 7, $i ) ) );
		}
	}

	public function test_attachment_route_refuses_a_link_that_points_out_of_the_folder(): void {
		symlink( $this->base . '/secret.txt', $this->base . '/swh-helpdesk/link.txt' );
		$this->add_reply( 7, array( $this->url( 'link.txt' ) ) );

		$this->assert_not_found( ( new RepliesController() )->get_attachment( $this->request() ) );
	}
}
