<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SWH\Admin\WebhooksAjax;
use SWH\Tests\Support\WebhookHttpHarness;
use SWH\Tests\Support\WebhookQueueHarness;
use SWH\Webhooks\Deliveries;
use SWH\Webhooks\Dispatcher;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/WebhookQueueHarness.php';
require_once dirname( __DIR__, 2 ) . '/Support/WebhookHttpHarness.php';

/**
 * What an admin-AJAX handler sent instead of exiting.
 */
final class WebhooksAjaxStop extends RuntimeException {
	public bool $is_success;
	/** @var array<string, mixed> */
	public array $payload;
	public int $status;

	/** @param array<string, mixed> $payload */
	public function __construct( bool $is_success, array $payload, int $status ) {
		parent::__construct( $is_success ? 'webhooks_success' : 'webhooks_error' );
		$this->is_success = $is_success;
		$this->payload    = $payload;
		$this->status     = $status;
	}
}

/**
 * The webhook management endpoints and the section they serve (#371, #376).
 *
 * The real Subscriptions, Dispatcher, Deliveries, UrlGuard and Transport run; only
 * WordPress, the network and the database engine are stand-ins. Tests assert on what
 * is stored and on what reached the wire, never on a stub that was or was not called.
 *
 * @covers \SWH\Admin\WebhooksAjax
 */
final class WebhooksAjaxTest extends TestCase {
	use WebhookQueueHarness;

	private WebhookHttpHarness $http;

	/** @var array<string, mixed> */
	private array $sub;

	/** @var array<int, array<int, mixed>> Every nonce check: [ action, field, die ]. */
	private array $nonce_checks = array();

	/** Whether the nonce is accepted. */
	private bool $nonce_ok = true;

	/** Whether the current user has manage_options. */
	private bool $can = true;

	/** @var array<int, array<int, mixed>> Cron calls: [ function, ...arguments ]. */
	private array $cron = array();

	/** @var int|false Next run of the cron event. */
	private $scheduled = false;

	private const HANDLERS = array( 'handle_save', 'handle_delete', 'handle_regenerate', 'handle_ping', 'handle_threshold', 'handle_log', 'handle_redeliver' );

	/** @var array<string, mixed> Transients, for the rate limiter. */
	private array $transients = array();

	/** @var array<int, mixed> Format of every wp_date() call. */
	private array $date_formats = array();

	/** Id of the current user, as the rate limiter sees it. */
	private int $user_id = 7;

	protected function setUp(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'admin/class-webhooks-ui.php';
		$this->boot_queue();
		$_POST           = array();
		$this->http      = WebhookHttpHarness::start();
		$this->http->dns = array(
			'hooks.example.com' => array( array( '93.184.216.34' ), array() ),
			'new.example.com'   => array( array( '93.184.216.35' ), array() ),
			'gone.example.com'  => array( false, array() ),
			'inside.example.com' => array( array( '10.1.2.3' ), array() ),
		);

		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => function ( ...$args ) {
			$this->nonce_checks[] = $args;
			return $this->nonce_ok ? 1 : false;
		} ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => fn() => $this->can ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => fn() => $this->user_id ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => fn( $key ) => $this->transients[ $key ] ?? false ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => function ( $key, $value ) {
			$this->transients[ $key ] = $value;
			return true;
		} ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => function ( $key ) {
			unset( $this->transients[ $key ] );
			return true;
		} ) );
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_date', array( 'return' => function ( $format, $time ) {
			$this->date_formats[] = $format;
			return gmdate( 'Y-m-d H:i', (int) $time );
		} ) );
		WP_Mock::userFunction( 'site_url', array( 'return' => 'https://example.com' ) );
		WP_Mock::userFunction( 'did_action', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => fn( $hook ) => 'swh_webhook_dispatch' === $hook ? $this->scheduled : false ) );
		WP_Mock::userFunction( 'wp_schedule_event', array( 'return' => function ( ...$args ) {
			$this->cron[]    = array( 'schedule', ...$args );
			$this->scheduled = $args[0];
			return true;
		} ) );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook', array( 'return' => function ( ...$args ) {
			$this->cron[]    = array( 'clear', ...$args );
			$this->scheduled = false;
			return 1;
		} ) );
		WP_Mock::userFunction( 'wp_send_json_success', array( 'return' => function ( $payload = null, $status = 200 ) {
			throw new WebhooksAjaxStop( true, (array) ( $payload ?? array() ), (int) $status );
		} ) );
		WP_Mock::userFunction( 'wp_send_json_error', array( 'return' => function ( $payload = null, $status = 200 ) {
			throw new WebhooksAjaxStop( false, (array) ( $payload ?? array() ), (int) $status );
		} ) );
		$this->add_ticket();
		$this->sub = $this->subscribe();
	}

	protected function tearDown(): void {
		$_POST = array();
		WebhookHttpHarness::stop();
		$this->shut_down_queue();
	}

	/**
	 * Run a handler with this POST body and return what it sent.
	 *
	 * @param array<string, mixed> $post Request body.
	 */
	private function call( string $handler, array $post = array() ): WebhooksAjaxStop {
		$_POST = $post;
		try {
			WebhooksAjax::$handler();
		} catch ( WebhooksAjaxStop $stop ) {
			return $stop;
		}
		$this->fail( "$handler did not send a response" );
	}

	/** @param array<string, mixed> $extra */
	private function form( array $extra = array() ): array {
		return $extra + array(
			'label'      => 'CRM',
			'target_url' => 'https://new.example.com/hook?token=abc',
			'events'     => array( 'ticket.created', 'ticket.closed' ),
			'enabled'    => '1',
		);
	}

	/** @return array<int, array<string, mixed>> Stored subscriptions, secrets included. */
	private function stored(): array {
		return Subscriptions::all( true );
	}

	/** @return array<int, array<int, mixed>> Calls that would change stored options. */
	private function option_writes(): array {
		return array_merge( $this->store->calls_to( 'update_option' ), $this->store->calls_to( 'cas_update' ), $this->store->calls_to( 'add_option' ), $this->store->calls_to( 'delete_option' ) );
	}

	private function now_sent(): int {
		return count( $this->http->sent );
	}

	// ---- The gate -----------------------------------------------------------

	public function test_every_action_rejects_bad_nonce(): void {
		$this->nonce_ok = false;
		$before         = $this->stored();
		$writes         = count( $this->option_writes() );

		foreach ( self::HANDLERS as $handler ) {
			$stop = $this->call( $handler, $this->form( array( 'id' => $this->sub['id'], 'value' => '5' ) ) );
			$this->assertFalse( $stop->is_success, $handler );
			$this->assertSame( array( 403, 'swh_webhook_bad_nonce' ), array( $stop->status, $stop->payload['code'] ), $handler );
		}

		$this->assertCount( count( self::HANDLERS ), $this->nonce_checks );
		foreach ( $this->nonce_checks as $check ) {
			$this->assertSame( array( 'swh_webhooks', '_nonce', false ), $check );
		}
		$this->assertSame( $before, $this->stored() );
		$this->assertCount( $writes, $this->option_writes(), 'Nothing written.' );
		$this->assertSame( array(), $this->http->posts, 'Nothing sent.' );
		$this->assertSame( array(), $this->rows(), 'No test delivery stored.' );
	}

	public function test_every_action_requires_manage_options(): void {
		$this->can = false;
		$before    = $this->stored();
		$writes    = count( $this->option_writes() );

		foreach ( self::HANDLERS as $handler ) {
			$stop = $this->call( $handler, $this->form( array( 'id' => $this->sub['id'], 'value' => '5' ) ) );
			$this->assertFalse( $stop->is_success, $handler );
			$this->assertSame( array( 403, 'swh_webhook_forbidden' ), array( $stop->status, $stop->payload['code'] ), $handler );
		}

		$this->assertSame( $before, $this->stored() );
		$this->assertCount( $writes, $this->option_writes() );
		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array(), $this->rows() );
	}

	// ---- Create -------------------------------------------------------------

	public function test_create_stores_the_webhook_pings_it_and_returns_the_secret_once(): void {
		$stop = $this->call( 'handle_save', $this->form() );

		$this->assertTrue( $stop->is_success );
		$stored = $this->stored();
		$this->assertCount( 2, $stored );
		$new = $stored[1];
		$this->assertSame( array( 'CRM', 'https://new.example.com/hook?token=abc', array( 'ticket.created', 'ticket.closed' ), true ), array( $new['label'], $new['target_url'], $new['events'], $new['enabled'] ) );
		$this->assertSame( $new['secret'], $stop->payload['secret'] );
		$this->assertSame( $new['id'], $stop->payload['subscription']['id'] );
		$this->assertArrayNotHasKey( 'secret', $stop->payload['subscription'] );
		$this->assertSame( 'delivered', $stop->payload['ping']['outcome'] );
		$this->assertCount( 1, $this->http->sent, 'One test delivery.' );
		$this->assertSame( 'https://new.example.com/hook?token=abc', strtok( $this->http->sent[0]['url'], '#' ) );
		$this->assertSame( 'enabled', $stop->payload['subscription']['status'] );
		$this->assertSame( array( 'schedule' ), array_column( $this->cron, 0 ), 'An enabled webhook needs the cron event.' );
	}

	public function test_create_disabled_does_not_schedule_but_still_pings(): void {
		$this->edit_state_disable_first();
		$stop = $this->call( 'handle_save', $this->form( array( 'enabled' => '0' ) ) );

		$this->assertTrue( $stop->is_success );
		$this->assertFalse( $stop->payload['subscription']['active'] );
		$this->assertSame( 'paused', $stop->payload['subscription']['status'] );
		$this->assertCount( 1, $this->http->sent );
		// The test message is scheduled while it is open, and cleared again once it is settled.
		$this->assertFalse( $this->scheduled, 'Nothing is left scheduled.' );
	}

	/** Disable the fixture webhook so the cron event is only about the new one. */
	private function edit_state_disable_first(): void {
		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], false ) );
		$this->cron = array();
	}

	public function test_save_rejects_private_address_with_field_error(): void {
		foreach ( array( 'https://10.0.0.5/x', 'https://inside.example.com/x', 'https://127.0.0.1/x' ) as $url ) {
			$stop = $this->call( 'handle_save', $this->form( array( 'target_url' => $url ) ) );

			$this->assertFalse( $stop->is_success, $url );
			$this->assertSame( 400, $stop->status );
			$this->assertSame( 'target_url', $stop->payload['field'], $url );
			$this->assertSame( 'swh_webhook_url_blocked_address', $stop->payload['code'] );
			$this->assertStringNotContainsString( $url, json_encode( $stop->payload, JSON_UNESCAPED_SLASHES ), 'The URL may hold a token.' );
		}
		$this->assertCount( 1, $this->stored(), 'Nothing saved.' );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_save_rejects_other_url_problems_on_the_url_field(): void {
		$cases = array(
			'not a url'               => array( 'nonsense', 'swh_webhook_url_invalid_url' ),
			'plain http'              => array( 'http://new.example.com/x', 'swh_webhook_url_https_required' ),
			'empty'                   => array( '', 'swh_webhook_url_invalid_url' ),
		);
		foreach ( $cases as $name => $case ) {
			$stop = $this->call( 'handle_save', $this->form( array( 'target_url' => $case[0] ) ) );
			$this->assertSame( array( false, 'target_url', $case[1] ), array( $stop->is_success, $stop->payload['field'] ?? null, $stop->payload['code'] ), $name );
		}
		$this->assertCount( 1, $this->stored() );
	}

	public function test_dns_failure_only_warns_and_still_saves(): void {
		$stop = $this->call( 'handle_save', $this->form( array( 'target_url' => 'https://gone.example.com/x' ) ) );

		$this->assertTrue( $stop->is_success );
		$this->assertCount( 2, $this->stored() );
		$this->assertNotSame( array(), $stop->payload['warnings'] );
		$this->assertSame( 'target_url', $stop->payload['warnings'][0]['field'] );
		$this->assertSame( 'swh_webhook_url_dns_failure', $stop->payload['warnings'][0]['code'] );
		$this->assertSame( 'failed', $stop->payload['ping']['outcome'] );
		$this->assertSame( 'never_delivered', $stop->payload['subscription']['status'] );
	}

	public function test_failed_ping_still_saves(): void {
		$this->http->response = array( 'response' => array( 'code' => 503 ) );

		$stop = $this->call( 'handle_save', $this->form() );

		$this->assertTrue( $stop->is_success );
		$this->assertCount( 2, $this->stored(), 'Saved although the receiver answered 503.' );
		$this->assertSame( array( 'failed', 503, 'http_503' ), array( $stop->payload['ping']['outcome'], $stop->payload['ping']['code'], $stop->payload['ping']['error'] ) );
		$this->assertStringContainsString( '503', $stop->payload['ping']['message'] );
		$this->assertSame( 'never_delivered', $stop->payload['subscription']['status'] );
		$this->assertTrue( $stop->payload['subscription']['active'] );
		$this->assertSame( 0, Subscriptions::state( $stop->payload['subscription']['id'] )['failures'], 'A test never counts toward the pause.' );

		$this->http->response = array( 'response' => array( 'code' => 200 ) );
		$again                = $this->call( 'handle_ping', array( 'id' => $stop->payload['subscription']['id'] ) );
		$this->assertSame( 'enabled', $again->payload['subscription']['status'], 'Changes once something is delivered.' );
	}

	public function test_the_url_is_stored_as_typed_not_run_through_a_text_sanitiser(): void {
		// sanitize_text_field() would drop the percent-encoded octets (and, here, the tag), which changes the address.
		$url  = 'https://new.example.com/hook/a%2Fb?token=x%20y&q=1<z>2';
		$stop = $this->call( 'handle_save', $this->form( array( 'target_url' => $url ) ) );

		$this->assertTrue( $stop->is_success, json_encode( $stop->payload ) );
		$this->assertSame( $url, $this->stored()[1]['target_url'] );
	}

	/** @dataProvider bad_update_fields */
	public function test_update_validation_errors_are_field_errors( array $changes, string $field ): void {
		$stop = $this->call( 'handle_save', array( 'id' => $this->sub['id'] ) + $changes );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 400, $field ), array( $stop->status, $stop->payload['field'] ) );
		$this->assertSame( 'CRM', Subscriptions::find( $this->sub['id'], true )['label'], 'Nothing changed.' );
		$this->assertSame( array(), $this->http->sent );
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string}> */
	public function bad_update_fields(): array {
		return array(
			'label blank'      => array( array( 'label' => '  ' ), 'label' ),
			'label too long'   => array( array( 'label' => str_repeat( 'y', 61 ) ), 'label' ),
			'no events'        => array( array( 'events' => array() ), 'events' ),
			'unknown event'    => array( array( 'events' => array( 'ticket.created', 'nope' ), 'label' => 'Changed' ), 'events' ),
		);
	}

	public function test_create_validation_errors_are_field_errors(): void {
		$cases = array(
			'label missing'    => array( array( 'label' => '   ' ), 'label' ),
			'label too long'   => array( array( 'label' => str_repeat( 'x', 61 ) ), 'label' ),
			'no events'        => array( array( 'events' => array() ), 'events' ),
			'unknown event'    => array( array( 'events' => array( 'ticket.exploded' ) ), 'events' ),
			'events not a list' => array( array( 'events' => 'ticket.created' ), 'events' ),
		);
		foreach ( $cases as $name => $case ) {
			$stop = $this->call( 'handle_save', $this->form( $case[0] ) );
			$this->assertFalse( $stop->is_success, $name );
			$this->assertSame( array( 400, $case[1] ), array( $stop->status, $stop->payload['field'] ), $name );
		}
		$this->assertCount( 1, $this->stored() );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_create_that_cannot_be_stored_says_so_and_sends_no_secret(): void {
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';

		$stop = $this->call( 'handle_save', $this->form() );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 500, 'swh_webhook_save_failed' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertArrayNotHasKey( 'secret', $stop->payload );
		$this->assertCount( 1, $this->stored() );
		$this->assertSame( array(), $this->http->sent, 'No test for a webhook that does not exist.' );
	}

	// ---- Update -------------------------------------------------------------

	public function test_update_changes_the_fields_and_pings_without_a_secret(): void {
		$stop = $this->call( 'handle_save', $this->form( array( 'id' => $this->sub['id'], 'label' => 'Renamed', 'events' => array( 'sla.breached' ) ) ) );

		$this->assertTrue( $stop->is_success );
		$now = Subscriptions::find( $this->sub['id'], true );
		$this->assertSame( array( 'Renamed', array( 'sla.breached' ), 'https://new.example.com/hook?token=abc' ), array( $now['label'], $now['events'], $now['target_url'] ) );
		$this->assertSame( $this->sub['secret'], $now['secret'], 'An edit never changes the secret.' );
		$this->assertArrayNotHasKey( 'secret', $stop->payload );
		$this->assertCount( 1, $this->http->sent );
		$this->assertCount( 1, $this->stored(), 'Updated in place.' );
	}

	public function test_update_checks_the_url_before_saving(): void {
		$stop = $this->call( 'handle_save', $this->form( array( 'id' => $this->sub['id'], 'target_url' => 'https://10.0.0.5/x', 'label' => 'Changed' ) ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 'target_url', 'swh_webhook_url_blocked_address' ), array( $stop->payload['field'], $stop->payload['code'] ) );
		$now = Subscriptions::find( $this->sub['id'], true );
		$this->assertSame( array( 'CRM', 'https://hooks.example.com/x' ), array( $now['label'], $now['target_url'] ), 'Nothing changed.' );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_update_of_an_unknown_webhook_is_not_found(): void {
		$stop = $this->call( 'handle_save', $this->form( array( 'id' => '99999999-9999-4999-8999-999999999999' ) ) );

		$this->assertSame( array( false, 404, 'swh_webhook_not_found' ), array( $stop->is_success, $stop->status, $stop->payload['code'] ) );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_update_that_cannot_be_stored_says_so(): void {
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';

		$stop = $this->call( 'handle_save', $this->form( array( 'id' => $this->sub['id'], 'label' => 'Renamed' ) ) );

		$this->assertSame( array( false, 500, 'swh_webhook_save_failed' ), array( $stop->is_success, $stop->status, $stop->payload['code'] ) );
		$this->assertSame( 'CRM', Subscriptions::find( $this->sub['id'], true )['label'] );
		$this->assertSame( array(), $this->http->sent, 'Nothing to test: nothing saved.' );
	}

	public function test_a_request_with_nothing_to_change_is_an_error(): void {
		$stop = $this->call( 'handle_save', array( 'id' => $this->sub['id'] ) );

		$this->assertSame( array( false, 400, 'swh_webhook_nothing_to_save' ), array( $stop->is_success, $stop->status, $stop->payload['code'] ) );
	}

	// ---- Edit forms and odd input ------------------------------------------

	public function test_an_edit_without_enabled_leaves_a_paused_webhook_paused(): void {
		$this->edit_state_disable_first();
		$id = $this->enqueue_for( $this->sub );
		$before = $this->status_of( $id );

		$stop = $this->call( 'handle_save', array_diff_key( $this->form( array( 'id' => $this->sub['id'], 'label' => 'Renamed' ) ), array( 'enabled' => 1 ) ) );

		$this->assertTrue( $stop->is_success );
		$this->assertSame( 'paused', $stop->payload['subscription']['status'] );
		$this->assertFalse( Subscriptions::find( $this->sub['id'], true )['enabled'] );
		$this->assertSame( 'Renamed', Subscriptions::find( $this->sub['id'], true )['label'] );
		$this->assertSame( $before, $this->status_of( $id ), 'Its queue is not touched.' );
		$this->assertFalse( $this->scheduled, 'No schedule change: nothing is left scheduled.' );
	}

	public function test_an_edit_without_enabled_leaves_an_active_webhook_active(): void {
		$id = $this->enqueue_for( $this->sub );

		$stop = $this->call( 'handle_save', array_diff_key( $this->form( array( 'id' => $this->sub['id'], 'label' => 'Renamed' ) ), array( 'enabled' => 1 ) ) );

		$this->assertTrue( $stop->is_success );
		$this->assertTrue( Subscriptions::is_active( $this->sub['id'] ) );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
	}

	public function test_an_edit_without_enabled_leaves_an_auto_paused_webhook_as_it_is(): void {
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'auto_paused' => true, 'failures' => 20, 'ever_delivered' => true ) );
		$id     = $this->enqueue_for( $this->sub );
		$before = $this->status_of( $id );

		$stop = $this->call( 'handle_save', array_diff_key( $this->form( array( 'id' => $this->sub['id'], 'label' => 'Renamed', 'target_url' => Subscriptions::find( $this->sub['id'], true )['target_url'] ) ), array( 'enabled' => 1 ) ) );

		$this->assertTrue( $stop->is_success );
		$state = Subscriptions::state( $this->sub['id'] );
		$this->assertSame( array( true, 20 ), array( $state['auto_paused'], $state['failures'] ), 'Failure count and auto-pause kept.' );
		$this->assertSame( 'auto_paused', $stop->payload['subscription']['status'] );
		$this->assertSame( $before, $this->status_of( $id ), 'Its queue is not abandoned.' );
	}

	public function test_enable_failure_after_other_changes_were_saved_says_so(): void {
		$this->edit_state_disable_first();
		$writes = 0;
		$this->store->before_write = function ( string $key ) use ( &$writes ): void {
			if ( 'swh_webhook_subscriptions' === $key && ++$writes > 1 ) {
				$this->store->writes_fail = true;
				$this->store->fail_prefix = 'swh_webhook_subscriptions';
			}
		};

		$stop = $this->call( 'handle_save', $this->form( array( 'id' => $this->sub['id'], 'label' => 'Renamed', 'enabled' => '1' ) ) );

		$this->assertSame( 'swh_webhook_enable_failed', $stop->payload['code'] );
		$this->assertSame( 'Renamed', Subscriptions::find( $this->sub['id'], true )['label'] );
		$this->assertStringContainsString( 'other changes were saved', $stop->payload['message'] );
		$this->assertSame( 'Renamed', $stop->payload['subscription']['label'] );
	}

	/** @dataProvider array_fields */
	public function test_a_field_sent_as_an_array_is_rejected( string $handler, string $field ): void {
		$post = $this->form( array( 'id' => $this->sub['id'], 'value' => '30' ) );
		$post[ $field ] = array( 'x' );

		$stop = $this->call( $handler, $post );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 400, 'swh_webhook_input_invalid', $field ), array( $stop->status, $stop->payload['code'], $stop->payload['field'] ) );
		$this->assertCount( 1, $this->stored(), 'Not read as a create.' );
		$this->assertTrue( Subscriptions::is_active( $this->sub['id'] ), 'Not read as a pause.' );
		$this->assertSame( 'CRM', Subscriptions::find( $this->sub['id'], true )['label'] );
		$this->assertSame( array(), $this->http->sent );
		$this->assertArrayNotHasKey( 'swh_webhook_pause_threshold', $this->store->options );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function array_fields(): array {
		return array(
			'save id'        => array( 'handle_save', 'id' ),
			'save enabled'   => array( 'handle_save', 'enabled' ),
			'save label'     => array( 'handle_save', 'label' ),
			'save url'       => array( 'handle_save', 'target_url' ),
			'delete id'      => array( 'handle_delete', 'id' ),
			'regenerate id'  => array( 'handle_regenerate', 'id' ),
			'ping id'        => array( 'handle_ping', 'id' ),
			'threshold'      => array( 'handle_threshold', 'value' ),
			'log id'         => array( 'handle_log', 'id' ),
			'redeliver id'   => array( 'handle_redeliver', 'id' ),
			'redeliver delivery' => array( 'handle_redeliver', 'delivery' ),
		);
	}

	public function test_every_input_of_the_rendered_section_is_tied_to_the_anchor_form(): void {
		$this->stub_render_functions();
		ob_start();
		swh_render_webhooks_section();
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<!doctype html><body>' . $html );
		$fields = array();
		foreach ( $doc->getElementsByTagName( '*' ) as $node ) {
			if ( in_array( $node->nodeName, array( 'input', 'select', 'textarea' ), true ) ) {
				$fields[ $node->getAttribute( 'id' ) ?: $node->getAttribute( 'name' ) ] = $node->getAttribute( 'form' );
			}
		}

		$this->assertArrayHasKey( 'swh-webhook-secret-input', $fields, 'The modal field is among them.' );
		$this->assertGreaterThan( 12, count( $fields ) );
		foreach ( $fields as $name => $form ) {
			$this->assertSame( 'swh-webhooks-form', $form, "$name is not tied to the anchor form, so Enter in it would submit the settings form" );
		}
	}

	public function test_every_input_of_the_api_keys_section_is_tied_to_its_anchor_form(): void {
		$source = (string) file_get_contents( SWH_PLUGIN_DIR . 'admin/class-settings.php' );
		$start  = (int) strpos( $source, 'function swh_render_api_keys_section' );
		$end    = (int) strpos( $source, 'function swh_render_api_key_row' );
		$body   = substr( $source, $start, $end - $start );

		$this->assertSame( 1, preg_match_all( '/<input\b[^>]*>/s', $body, $tags ) > 3 ? 1 : 0, 'Found the inputs.' );
		$this->assertStringContainsString( 'swh-apikey-plaintext-input', $body );
		foreach ( $tags[0] as $tag ) {
			$this->assertStringContainsString( 'form="swh-api-keys-generate-form"', $tag, $tag );
		}
	}

	// ---- Pause and resume -------------------------------------------------

	public function test_pausing_goes_through_set_enabled(): void {
		$this->scheduled = 123;
		$id              = $this->enqueue_for( $this->sub );

		$stop = $this->call( 'handle_save', array( 'id' => $this->sub['id'], 'enabled' => '0' ) );

		$this->assertTrue( $stop->is_success );
		$this->assertFalse( Subscriptions::find( $this->sub['id'], true )['enabled'] );
		$this->assertSame( 'swh_failed', $this->status_of( $id ), 'Only set_enabled() fails what was queued.' );
		$this->assertSame( array( 'clear' ), array_column( $this->cron, 0 ), 'Nothing left to send: the cron event goes.' );
		$this->assertSame( 'paused', $stop->payload['subscription']['status'] );
		$this->assertSame( array(), $this->http->sent, 'A pause only is not a form save: no test delivery.' );
	}

	public function test_resuming_an_auto_paused_webhook_goes_through_set_enabled(): void {
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'auto_paused' => true, 'failures' => 20 ) );
		$id = $this->enqueue_for( $this->sub );
		$this->assertFalse( Subscriptions::is_active( $this->sub['id'] ) );

		$stop = $this->call( 'handle_save', array( 'id' => $this->sub['id'], 'enabled' => '1' ) );

		$this->assertTrue( $stop->is_success );
		$this->assertTrue( Subscriptions::is_active( $this->sub['id'] ) );
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['failures'] );
		$this->assertSame( 'swh_failed', $this->status_of( $id ), 'Old deliveries are failed, not sent after the resume.' );
	}

	public function test_saving_the_form_of_an_auto_paused_webhook_does_not_resume_it(): void {
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'auto_paused' => true, 'failures' => 20 ) );

		$stop = $this->call( 'handle_save', $this->form( array( 'id' => $this->sub['id'], 'enabled' => '0', 'label' => 'Renamed' ) ) );

		$this->assertTrue( $stop->is_success );
		$this->assertFalse( Subscriptions::is_active( $this->sub['id'] ) );
		$this->assertSame( 'auto_paused', $stop->payload['subscription']['status'] );
		$this->assertSame( 'Renamed', Subscriptions::find( $this->sub['id'], true )['label'] );
	}

	public function test_enable_that_cannot_be_stored_is_an_error_and_nothing_changes(): void {
		$this->edit_state_disable_first();
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';

		$stop = $this->call( 'handle_save', array( 'id' => $this->sub['id'], 'enabled' => '1' ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 500, 'swh_webhook_enable_failed' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertFalse( Subscriptions::find( $this->sub['id'], true )['enabled'] );
		$this->assertSame( 'paused', $stop->payload['subscription']['status'], 'The browser learns the real state.' );
		$this->assertSame( array(), $this->cron );
	}

	/** @param array<string, mixed> $sub */
	private function enqueue_for( array $sub ): int {
		return Deliveries::enqueue( $sub, 'ticket.created', 42, 1700000000, array( 'id' => 42 ) );
	}

	// ---- Delete -------------------------------------------------------------

	public function test_delete_removes_deliveries_and_syncs_schedule(): void {
		$this->scheduled = 123;
		$other           = $this->enqueue_for( $this->sub );
		$this->assertSame( array( $other ), array_map( 'intval', array_column( $this->rows(), 'ID' ) ) );

		$stop = $this->call( 'handle_delete', array( 'id' => $this->sub['id'] ) );

		$this->assertTrue( $stop->is_success );
		$this->assertSame( $this->sub['id'], $stop->payload['id'] );
		$this->assertSame( array(), $this->stored() );
		$this->assertSame( array(), $this->rows(), 'Its deliveries go with it.' );
		$this->assertSame( array( array( 'clear', 'swh_webhook_dispatch' ) ), $this->cron );
		$this->assertFalse( $this->scheduled );
		$this->assertNull( $this->store->options[ 'swh_webhook_state_' . $this->sub['id'] ] ?? null );
	}

	public function test_delete_keeps_the_cron_event_while_another_webhook_is_enabled(): void {
		$this->scheduled = 123;
		$kept            = $this->subscribe();

		$this->call( 'handle_delete', array( 'id' => $this->sub['id'] ) );

		$this->assertSame( array( $kept['id'] ), array_column( $this->stored(), 'id' ) );
		$this->assertSame( array(), $this->cron );
		$this->assertSame( 123, $this->scheduled );
	}

	public function test_delete_only_touches_the_deliveries_of_that_webhook(): void {
		$kept = $this->subscribe();
		$this->enqueue_for( $this->sub );
		$mine = $this->enqueue_for( $kept );

		$this->call( 'handle_delete', array( 'id' => $this->sub['id'] ) );

		$this->assertSame( array( $mine ), array_map( 'intval', array_column( $this->rows(), 'ID' ) ) );
	}

	public function test_delete_that_cannot_be_stored_says_so_and_keeps_the_deliveries(): void {
		$this->enqueue_for( $this->sub );
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';

		$stop = $this->call( 'handle_delete', array( 'id' => $this->sub['id'] ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 500, 'swh_webhook_delete_failed' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertCount( 1, $this->stored() );
		$this->assertCount( 1, $this->rows(), 'The webhook still exists, so its log does.' );
		$this->assertSame( array(), $this->cron );
	}

	public function test_delete_warns_when_the_delivery_log_could_not_be_cleared(): void {
		$this->scheduled = 123;
		$this->enqueue_for( $this->sub );
		$this->db->fails = fn( $sql ) => str_starts_with( $sql, 'DELETE FROM wp_posts' );

		$stop = $this->call( 'handle_delete', array( 'id' => $this->sub['id'] ) );

		$this->assertTrue( $stop->is_success, 'The webhook itself is deleted.' );
		$this->assertSame( array(), $this->stored() );
		$this->assertSame( $this->sub['id'], $stop->payload['id'] );
		$this->assertSame( array( 'log_not_cleared' ), array_column( $stop->payload['warnings'], 'code' ) );
		$this->assertStringContainsString( 'delivery log could not be removed', $stop->payload['warnings'][0]['message'] );
		$this->assertSame( array( array( 'clear', 'swh_webhook_dispatch' ) ), $this->cron, 'The schedule is still synced.' );
	}

	public function test_a_clean_delete_has_an_empty_warnings_list(): void {
		$stop = $this->call( 'handle_delete', array( 'id' => $this->sub['id'] ) );

		$this->assertSame( array(), $stop->payload['warnings'] );
	}

	public function test_pausing_warns_when_queued_deliveries_could_not_be_failed(): void {
		$id              = $this->enqueue_for( $this->sub );
		$this->db->fails = fn( $sql ) => str_contains( $sql, "SET post_status = 'swh_failed'" );

		$stop = $this->call( 'handle_save', array( 'id' => $this->sub['id'], 'enabled' => '0' ) );

		$this->assertTrue( $stop->is_success );
		$this->assertSame( 'paused', $stop->payload['subscription']['status'] );
		$this->assertSame( array( 'queue_cleanup_pending' ), array_column( $stop->payload['warnings'], 'code' ) );
		$this->assertStringContainsString( 'next run', $stop->payload['warnings'][0]['message'] );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
	}

	public function test_pausing_cleanly_has_no_warning(): void {
		$this->enqueue_for( $this->sub );

		$stop = $this->call( 'handle_save', array( 'id' => $this->sub['id'], 'enabled' => '0' ) );

		$this->assertSame( array(), $stop->payload['warnings'] );
	}

	public function test_delete_of_an_unknown_or_malformed_id(): void {
		$missing = $this->call( 'handle_delete', array( 'id' => '99999999-9999-4999-8999-999999999999' ) );
		$bad     = $this->call( 'handle_delete', array( 'id' => '../../x' ) );
		$none    = $this->call( 'handle_delete', array() );

		$this->assertSame( array( 404, 'swh_webhook_not_found' ), array( $missing->status, $missing->payload['code'] ) );
		$this->assertSame( array( 400, 'swh_webhook_id_invalid' ), array( $bad->status, $bad->payload['code'] ) );
		$this->assertSame( array( 400, 'swh_webhook_id_invalid' ), array( $none->status, $none->payload['code'] ) );
		$this->assertCount( 1, $this->stored() );
	}

	// ---- Secret -----------------------------------------------------------

	public function test_regenerate_returns_the_new_secret_and_stores_it(): void {
		$stop = $this->call( 'handle_regenerate', array( 'id' => $this->sub['id'] ) );

		$this->assertTrue( $stop->is_success );
		$stored = Subscriptions::find( $this->sub['id'], true );
		$this->assertSame( $stored['secret'], $stop->payload['secret'] );
		$this->assertNotSame( $this->sub['secret'], $stored['secret'] );
		$this->assertMatchesRegularExpression( '/\Aswhs_[A-Za-z0-9]{40}\z/', $stop->payload['secret'] );
		$this->assertArrayNotHasKey( 'secret', $stop->payload['subscription'] );
		$this->assertSame( array(), $this->http->sent, 'No test delivery for a new secret.' );
	}

	public function test_regenerate_that_cannot_be_stored_keeps_the_old_secret_and_leaks_none(): void {
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';

		$stop = $this->call( 'handle_regenerate', array( 'id' => $this->sub['id'] ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 500, 'swh_webhook_regenerate_failed' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertSame( $this->sub['secret'], Subscriptions::find( $this->sub['id'], true )['secret'] );
		$this->assertStringNotContainsString( $this->sub['secret'], json_encode( $stop->payload ) );
		$this->assertArrayNotHasKey( 'secret', $stop->payload );
	}

	public function test_regenerate_of_an_unknown_webhook_is_not_found(): void {
		$stop = $this->call( 'handle_regenerate', array( 'id' => '99999999-9999-4999-8999-999999999999' ) );

		$this->assertSame( array( false, 404, 'swh_webhook_not_found' ), array( $stop->is_success, $stop->status, $stop->payload['code'] ) );
	}

	public function test_secret_only_in_create_and_regenerate_responses(): void {
		$responses = array();
		$created   = $this->call( 'handle_save', $this->form() );
		$new_id    = $created->payload['subscription']['id'];
		$secret    = $created->payload['secret'];

		$responses['update']    = $this->call( 'handle_save', $this->form( array( 'id' => $new_id, 'label' => 'Again' ) ) );
		$responses['pause']     = $this->call( 'handle_save', array( 'id' => $new_id, 'enabled' => '0' ) );
		$responses['ping']      = $this->call( 'handle_ping', array( 'id' => $new_id ) );
		$responses['threshold'] = $this->call( 'handle_threshold', array( 'value' => '30' ) );
		$responses['bad url']   = $this->call( 'handle_save', $this->form( array( 'id' => $new_id, 'target_url' => 'https://10.0.0.1/x' ) ) );
		$responses['not found'] = $this->call( 'handle_ping', array( 'id' => '99999999-9999-4999-8999-999999999999' ) );
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';
		$responses['save failed'] = $this->call( 'handle_save', array( 'id' => $new_id, 'enabled' => '1' ) );
		$responses['delete failed'] = $this->call( 'handle_delete', array( 'id' => $new_id ) );
		$this->store->writes_fail = false;
		$responses['delete']    = $this->call( 'handle_delete', array( 'id' => $new_id ) );

		$this->assertNotSame( '', $secret );
		$this->assertStringContainsString( $secret, json_encode( $created->payload ), 'Create shows it.' );
		foreach ( $responses as $name => $stop ) {
			$this->assertStringNotContainsString( $secret, json_encode( $stop->payload ), $name );
			$this->assertStringNotContainsString( 'swhs_', json_encode( $stop->payload ), $name );
			$this->assertArrayNotHasKey( 'secret', $stop->payload, $name );
		}

		$regenerated = $this->call( 'handle_regenerate', array( 'id' => $this->sub['id'] ) );
		$this->assertArrayHasKey( 'secret', $regenerated->payload );
		$this->assertStringNotContainsString( 'swhs_', $this->log(), 'Never logged.' );
	}

	// ---- Test ping ----------------------------------------------------------

	public function test_ping_reports_the_result_in_plain_text(): void {
		$stop = $this->call( 'handle_ping', array( 'id' => $this->sub['id'] ) );

		$this->assertTrue( $stop->is_success );
		$ping = $stop->payload['ping'];
		$this->assertSame( array( 'delivered', 200, '' ), array( $ping['outcome'], $ping['code'], $ping['error'] ) );
		$this->assertStringContainsString( '200', $ping['message'] );
		$this->assertSame( 'enabled', $stop->payload['subscription']['status'] );
	}

	public function test_ping_works_for_a_paused_webhook(): void {
		$this->edit_state_disable_first();

		$stop = $this->call( 'handle_ping', array( 'id' => $this->sub['id'] ) );

		$this->assertSame( 'delivered', $stop->payload['ping']['outcome'] );
		$this->assertCount( 1, $this->http->sent );
		$this->assertFalse( Subscriptions::find( $this->sub['id'], true )['enabled'], 'A test does not enable.' );
	}

	/**
	 * @dataProvider ping_failures
	 */
	public function test_ping_failures_are_translated_to_sentences( string $dns_host, ?int $status, string $error, string $needle ): void {
		$this->edit_elsewhere_url( 'https://' . $dns_host . '/x' );
		if ( null !== $status ) {
			$this->http->response = array( 'response' => array( 'code' => $status ) );
		}

		$stop = $this->call( 'handle_ping', array( 'id' => $this->sub['id'] ) );

		$this->assertSame( array( true, 'failed', $error ), array( $stop->is_success, $stop->payload['ping']['outcome'], $stop->payload['ping']['error'] ) );
		$message = $stop->payload['ping']['message'];
		$this->assertStringContainsString( $needle, $message );
		$this->assertDoesNotMatchRegularExpression( '/\b[a-z]+_[a-z_]+\b/', $message, 'No internal code in the text.' );
		$this->assertStringNotContainsString( $dns_host, $message );
	}

	/** @return array<string, array{0: string, 1: int|null, 2: string, 3: string}> */
	public function ping_failures(): array {
		return array(
			'http error'        => array( 'hooks.example.com', 500, 'http_500', '500' ),
			'not found'         => array( 'hooks.example.com', 404, 'http_404', '404' ),
			'private address'   => array( 'inside.example.com', null, 'blocked_address', 'public' ),
			'no dns'            => array( 'gone.example.com', null, 'dns_failure', 'host name' ),
		);
	}

	private function edit_elsewhere_url( string $url ): void {
		$all = $this->store->options['swh_webhook_subscriptions'];
		foreach ( $all as $i => $entry ) {
			if ( $entry['id'] === $this->sub['id'] ) {
				$all[ $i ]['target_url'] = $url;
			}
		}
		$this->store->external_write( 'swh_webhook_subscriptions', $all );
	}

	public function test_ping_of_an_unknown_webhook_is_not_found(): void {
		$stop = $this->call( 'handle_ping', array( 'id' => '99999999-9999-4999-8999-999999999999' ) );

		$this->assertSame( array( false, 404, 'swh_webhook_not_found' ), array( $stop->is_success, $stop->status, $stop->payload['code'] ) );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_every_known_error_has_a_sentence_without_its_code(): void {
		$codes    = array( 'unknown_subscription', 'save_failed', 'invalid_delivery', 'invalid_body', 'paused', 'subscription_deleted', 'delivery_unreadable', 'subscription_unreadable', 'exception', 'invalid_url', 'https_required', 'blocked_address', 'dns_failure', 'pin_unavailable', 'redirect_refused', 'transport_error', 'curl_error_28', 'curl_error_6', 'curl_error_7', 'curl_error_60', 'curl_error_99', 'http_301', 'http_429', 'http_503' );
		$fallback = WebhooksAjax::describe_ping( array( 'outcome' => 'failed', 'code' => 0, 'duration_ms' => 0, 'error' => 'something_new' ) )['message'];
		foreach ( $codes as $code ) {
			$message = WebhooksAjax::describe_ping( array( 'outcome' => 'failed', 'code' => 0, 'duration_ms' => 0, 'error' => $code ) )['message'];
			$this->assertNotSame( $fallback, $message, "$code has its own sentence" );
			$this->assertStringNotContainsString( $code, $message, $code );
		}
		$this->assertStringNotContainsString( 'something_new', $fallback );
		$this->assertStringNotContainsString( '<', WebhooksAjax::describe_ping( array( 'outcome' => 'failed', 'code' => 0, 'duration_ms' => 0, 'error' => '<script>x_y' ) )['message'] );
	}

	// ---- Threshold ----------------------------------------------------------

	public function test_threshold_is_saved(): void {
		$stop = $this->call( 'handle_threshold', array( 'value' => '35' ) );

		$this->assertTrue( $stop->is_success );
		$this->assertSame( 35, $stop->payload['threshold'] );
		$this->assertSame( 35, Subscriptions::pause_threshold() );
		$this->assertSame( 'no', $this->store->autoload['swh_webhook_pause_threshold'], 'Not autoloaded.' );
	}

	public function test_saving_the_same_threshold_again_is_a_success(): void {
		$this->call( 'handle_threshold', array( 'value' => '35' ) );
		$stop = $this->call( 'handle_threshold', array( 'value' => '35' ) );

		$this->assertTrue( $stop->is_success, 'update_option() returns false for an unchanged value.' );
	}

	/** @dataProvider bad_thresholds */
	public function test_threshold_out_of_range_is_a_field_error( string $value ): void {
		$stop = $this->call( 'handle_threshold', array( 'value' => $value ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 400, 'threshold', 'swh_webhook_threshold_invalid' ), array( $stop->status, $stop->payload['field'], $stop->payload['code'] ) );
		$this->assertSame( 20, Subscriptions::pause_threshold() );
		$this->assertArrayNotHasKey( 'swh_webhook_pause_threshold', $this->store->options );
	}

	/** @return array<string, array{0: string}> */
	public function bad_thresholds(): array {
		return array(
			'zero'        => array( '0' ),
			'negative'    => array( '-3' ),
			'too big'     => array( '1001' ),
			'text'        => array( 'many' ),
			'blank'       => array( '' ),
			'fraction'    => array( '2.5' ),
		);
	}

	public function test_threshold_limits_are_inclusive(): void {
		$this->assertTrue( $this->call( 'handle_threshold', array( 'value' => '1' ) )->is_success );
		$this->assertSame( 1, Subscriptions::pause_threshold() );
		$this->assertTrue( $this->call( 'handle_threshold', array( 'value' => '1000' ) )->is_success );
		$this->assertSame( 1000, Subscriptions::pause_threshold() );
	}

	public function test_threshold_that_cannot_be_stored_says_so(): void {
		$this->store->writes_fail = true;

		$stop = $this->call( 'handle_threshold', array( 'value' => '35' ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 500, 'swh_webhook_threshold_failed' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertSame( 20, Subscriptions::pause_threshold() );
	}

	// ---- What the browser is given -----------------------------------------

	/** @dataProvider status_cases */
	public function test_status_is_one_of_four_words( array $changes, array $state, string $status, bool $active ): void {
		$this->edit_elsewhere( $this->sub, $changes );
		if ( array() !== $state ) {
			$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], $state );
		}

		$row = WebhooksAjax::present( Subscriptions::find( $this->sub['id'], true ) );

		$this->assertSame( array( $status, $active ), array( $row['status'], $row['active'] ) );
		$this->assertContains( $row['status_label'], array( 'Enabled', 'Paused', 'Auto-paused', 'Never delivered' ) );
		$this->assertArrayNotHasKey( 'secret', $row );
	}

	/** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string, 3: bool}> */
	public function status_cases(): array {
		return array(
			'never delivered' => array( array(), array(), 'never_delivered', true ),
			'enabled'         => array( array(), array( 'ever_delivered' => true, 'last_delivery_at' => 1700000000 ), 'enabled', true ),
			'paused'          => array( array( 'enabled' => false ), array( 'ever_delivered' => true ), 'paused', false ),
			'paused, never'   => array( array( 'enabled' => false ), array(), 'paused', false ),
			'auto-paused'     => array( array(), array( 'auto_paused' => true, 'ever_delivered' => true, 'failures' => 20 ), 'auto_paused', false ),
		);
	}

	private function edit_elsewhere( array $sub, array $changes ): void {
		$all = $this->store->options['swh_webhook_subscriptions'];
		foreach ( $all as $i => $entry ) {
			if ( $entry['id'] === $sub['id'] ) {
				$all[ $i ] = array_merge( $entry, $changes );
			}
		}
		$this->store->external_write( 'swh_webhook_subscriptions', $all );
	}

	public function test_present_gives_the_host_and_last_sent_text(): void {
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'ever_delivered' => true, 'last_delivery_at' => 1700000000 ) );

		$row = WebhooksAjax::present( Subscriptions::find( $this->sub['id'], true ) );

		$this->assertSame( 'hooks.example.com', $row['target_host'] );
		$this->assertSame( '2023-11-14 22:13', $row['last_delivery_text'] );
		$never = WebhooksAjax::present( $this->subscribe() );
		$this->assertSame( '', $never['last_delivery_text'] );
	}

	public function test_rendered_section_contains_no_secret(): void {
		$this->stub_render_functions();
		$secret = $this->sub['secret'];

		ob_start();
		swh_render_webhooks_section();
		$html = (string) ob_get_clean();
		$data = swh_webhooks_script_data();
		$json = json_encode( $data );

		$this->assertNotSame( '', $html );
		$this->assertStringContainsString( 'swh-webhooks-section', $html, 'Rendered something real.' );
		$this->assertStringNotContainsString( $secret, $html );
		$this->assertStringNotContainsString( 'swhs_', $html );
		$this->assertStringNotContainsString( $secret, $json );
		$this->assertStringNotContainsString( 'swhs_', $json );
		$this->assertSame( array( $this->sub['id'] ), array_column( $data['rows'], 'id' ), 'The rows are there, without secrets.' );
		$this->assertSame( 'https://hooks.example.com/x', $data['rows'][0]['target_url'] );
		$this->assertSame( 'nonce123', $data['nonce'] );
	}

	public function test_the_list_shows_a_duplicate_id_once(): void {
		$this->stub_render_functions();
		$first = $this->store->options['swh_webhook_subscriptions'][0];
		$copy  = array_merge( $first, array( 'label' => 'Copy' ) );
		$this->store->seed( 'swh_webhook_subscriptions', array( $first, $copy ) );

		$data = swh_webhooks_script_data();

		$this->assertSame( array( $first['id'] ), array_column( $data['rows'], 'id' ) );
		$this->assertSame( array( $first['label'] ), array_column( $data['rows'], 'label' ) );
	}

	public function test_rendered_section_has_stable_ids_modals_and_an_empty_state(): void {
		$this->stub_render_functions();
		ob_start();
		swh_render_webhooks_section();
		$html = (string) ob_get_clean();

		foreach ( array( 'swh-webhooks-table', 'swh-webhooks-add', 'swh-webhooks-form-panel', 'swh-webhook-label', 'swh-webhook-url', 'swh-webhook-enabled', 'swh-webhook-save', 'swh-webhook-secret-modal', 'swh-webhook-confirm-modal', 'swh-webhooks-live', 'swh-webhook-threshold', 'swh-webhooks-empty' ) as $id ) {
			$this->assertStringContainsString( 'id="' . $id . '"', $html, $id );
		}
		foreach ( \SWH\Webhooks\Subscriptions::EVENTS as $event ) {
			$this->assertStringContainsString( 'value="' . $event . '"', $html, $event );
		}
		$this->assertStringContainsString( 'swh-empty-state', $html );
	}

	private function stub_render_functions(): void {
		WP_Mock::userFunction( 'esc_html_e', array( 'return' => function ( $text ) {
			echo htmlspecialchars( (string) $text, ENT_QUOTES );
		} ) );
		WP_Mock::userFunction( 'esc_attr_e', array( 'return' => function ( $text ) {
			echo htmlspecialchars( (string) $text, ENT_QUOTES );
		} ) );
		WP_Mock::userFunction( 'esc_attr__', array( 'return' => fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ) ) );
		WP_Mock::userFunction( 'esc_attr', array( 'return' => fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ) ) );
		WP_Mock::userFunction( 'esc_html', array( 'return' => fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ) ) );
		WP_Mock::userFunction( 'esc_url', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => fn( $path = '' ) => 'https://example.com/wp-admin/' . $path ) );
		WP_Mock::userFunction( 'wp_create_nonce', array( 'return' => 'nonce123' ) );
		WP_Mock::userFunction( 'wp_json_encode', array( 'return' => fn( $v ) => json_encode( $v ) ) );
	}

	public function test_boot_registers_the_seven_actions_for_logged_in_users_only(): void {
		WebhooksAjax::boot();

		$hooks = $this->bus->listeners;
		ksort( $hooks );
		$this->assertSame(
			array( 'wp_ajax_swh_webhook_delete', 'wp_ajax_swh_webhook_log', 'wp_ajax_swh_webhook_ping', 'wp_ajax_swh_webhook_redeliver', 'wp_ajax_swh_webhook_regenerate', 'wp_ajax_swh_webhook_save', 'wp_ajax_swh_webhook_threshold' ),
			array_keys( $hooks ),
			'No nopriv variant: anonymous callers never reach these.'
		);
		$this->assertSame( array( WebhooksAjax::class, 'handle_save' ), $hooks['wp_ajax_swh_webhook_save'][0]['callback'] );
	}

	// ---- Delivery log and resend (#375) ---------------------------------------

	/**
	 * A delivery that ran and finished: claimed, then stored as delivered or failed.
	 *
	 * @param array<string, mixed>|null $sub Webhook, the fixture by default.
	 */
	private function finished( string $status = Deliveries::FAILED, string $error = 'http_503', int $code = 503, ?array $sub = null ): int {
		$id = $this->enqueue_for( $sub ?? $this->sub );
		$this->assertTrue( Deliveries::claim( $id ) );
		$this->assertTrue( Deliveries::finish( $id, $status, array( 'code' => $code, 'duration_ms' => 87, 'error' => $error ) ) );
		return $id;
	}

	/** @return array<int, array<string, mixed>> Rows of the log of the fixture webhook. */
	private function log_rows( ?string $id = null ): array {
		$stop = $this->call( 'handle_log', array( 'id' => $id ?? $this->sub['id'] ) );
		$this->assertTrue( $stop->is_success, (string) ( $stop->payload['message'] ?? '' ) );
		return $stop->payload['deliveries'];
	}

	private function redeliver( int $delivery, ?string $id = null ): WebhooksAjaxStop {
		return $this->call( 'handle_redeliver', array( 'id' => $id ?? $this->sub['id'], 'delivery' => (string) $delivery ) );
	}

	public function test_log_response_omits_payload_body(): void {
		$this->finished();
		$this->finished( Deliveries::DELIVERED, '', 200 );
		$secret = (string) Subscriptions::find( $this->sub['id'], true )['secret'];

		$stop = $this->call( 'handle_log', array( 'id' => $this->sub['id'] ) );

		$this->assertTrue( $stop->is_success );
		$json = (string) json_encode( $stop->payload );
		$this->assertNotSame( '', $secret );
		$this->assertStringNotContainsString( $secret, $json );
		$this->assertStringNotContainsString( 'ticket.created"', str_replace( '"event":"ticket.created"', '', $json ), 'The event name appears only as the event field.' );
		foreach ( $this->bodies() as $body ) {
			$this->assertStringNotContainsString( (string) json_encode( $body['data'] ), $json, 'No payload.' );
		}
		foreach ( array( 'payload', 'body', 'headers', 'secret', 'signature', 'target_url', 'ticket_id', 'subscription_id' ) as $name ) {
			$this->assertStringNotContainsString( '"' . $name . '"', $json, $name );
		}
		$this->assertSame( array( 'id' => $this->sub['id'], 'active' => true, 'limit' => 100 ), array_diff_key( $stop->payload, array( 'deliveries' => 1 ) ) );
	}

	public function test_each_log_row_has_exactly_the_listed_fields(): void {
		$this->finished();
		$queued = $this->enqueue_for( $this->sub );
		$this->write_meta( $queued, '_swh_webhook_something_added_later', 'leak' );
		$this->write_meta( $queued, '_swh_webhook_secret', 'leak' );

		$rows = $this->log_rows();

		$this->assertCount( 2, $rows );
		$fields = array( 'id', 'delivery_id', 'event', 'status', 'status_label', 'code', 'attempts', 'duration_ms', 'error', 'error_text', 'time', 'time_text', 'next_retry', 'next_retry_text', 'can_resend', 'resend_blocked' );
		foreach ( $rows as $row ) {
			$this->assertSame( $fields, array_keys( $row ) );
		}
		$this->assertStringNotContainsString( 'leak', (string) json_encode( $rows ) );
	}

	public function test_log_answers_500_not_an_empty_list_when_its_query_fails(): void {
		$this->finished();
		$this->db->fails = fn( $sql ) => str_contains( $sql, 'INNER JOIN' );

		$stop = $this->call( 'handle_log', array( 'id' => $this->sub['id'] ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 500, 'swh_webhook_log_failed' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertStringContainsString( 'could not be read', $stop->payload['message'] );
		$this->assertArrayNotHasKey( 'deliveries', $stop->payload );
	}

	public function test_log_returns_at_most_100_rows_newest_first(): void {
		$ids = array();
		for ( $i = 0; $i < 105; $i++ ) {
			$ids[] = $this->enqueue_for( $this->sub );
		}
		$other = $this->subscribe();
		$this->enqueue_for( $other );

		$rows = array_column( $this->log_rows(), 'id' );

		$this->assertCount( 100, $rows );
		$this->assertSame( array_reverse( array_slice( $ids, 5 ) ), $rows, 'The newest 100 of this webhook, newest first.' );
	}

	public function test_log_of_a_webhook_without_deliveries_is_empty_and_of_an_unknown_one_not_found(): void {
		$this->assertSame( array(), $this->log_rows() );

		$stop = $this->call( 'handle_log', array( 'id' => Subscriptions::new_uuid() ) );
		$this->assertSame( array( false, 404, 'swh_webhook_not_found' ), array( $stop->is_success, $stop->status, $stop->payload['code'] ) );
		$stop = $this->call( 'handle_log', array( 'id' => 'not-an-id' ) );
		$this->assertSame( array( false, 400, 'swh_webhook_id_invalid' ), array( $stop->is_success, $stop->status, $stop->payload['code'] ) );
	}

	public function test_log_says_whether_the_webhook_is_active(): void {
		$this->edit_state_disable_first();

		$stop = $this->call( 'handle_log', array( 'id' => $this->sub['id'] ) );

		$this->assertFalse( $stop->payload['active'] );
	}

	public function test_log_row_shows_times_in_the_site_time_zone_and_a_retry_only_when_queued(): void {
		$failed = $this->finished();
		$queued = $this->enqueue_for( $this->sub );
		$this->set_column( $failed, 'post_date_gmt', '2026-12-16 22:14:09' );
		$this->set_column( $queued, 'post_date_gmt', '2026-12-16 22:09:00' );
		$this->write_meta( $queued, '_swh_webhook_next_attempt_at', (string) gmmktime( 22, 15, 0, 12, 16, 2026 ) );
		$this->write_meta( $failed, '_swh_webhook_next_attempt_at', (string) gmmktime( 23, 0, 0, 12, 16, 2026 ) );
		$rows = array_column( $this->log_rows(), null, 'id' );

		$this->assertSame( '2026-12-16 22:14', $rows[ $failed ]['time_text'] );
		$this->assertSame( gmmktime( 22, 14, 9, 12, 16, 2026 ), $rows[ $failed ]['time'] );
		$this->assertSame( '', $rows[ $failed ]['next_retry_text'], 'A finished delivery has no next retry.' );
		$this->assertSame( 0, $rows[ $failed ]['next_retry'] );
		$this->assertSame( '2026-12-16 22:15', $rows[ $queued ]['next_retry_text'] );
		$this->assertSame( array( 'Y-m-d H:i' ), array_values( array_unique( $this->date_formats ) ), 'The format of the site, read once.' );
	}

	public function test_log_rows_say_what_can_be_resent(): void {
		$failed    = $this->finished();
		$delivered = $this->finished( Deliveries::DELIVERED, '', 200 );
		$queued    = $this->enqueue_for( $this->sub );
		$sending   = $this->enqueue_for( $this->sub );
		$this->assertTrue( Deliveries::claim( $sending ) );
		$ping = Dispatcher::ping( $this->sub['id'] );
		$this->assertSame( 'delivered', $ping['outcome'] );

		$rows  = array_column( $this->log_rows(), null, 'id' );
		$ping  = array_values( array_filter( $rows, fn( $row ) => 'ping' === $row['event'] ) );

		$this->assertCount( 1, $ping );
		$this->assertSame( array( false, 'ping' ), array( $ping[0]['can_resend'], $ping[0]['resend_blocked'] ) );
		$this->assertSame( array( true, '' ), array( $rows[ $failed ]['can_resend'], $rows[ $failed ]['resend_blocked'] ) );
		$this->assertSame( array( true, '' ), array( $rows[ $delivered ]['can_resend'], $rows[ $delivered ]['resend_blocked'] ) );
		$this->assertSame( array( false, 'pending' ), array( $rows[ $queued ]['can_resend'], $rows[ $queued ]['resend_blocked'] ) );
		$this->assertSame( array( false, 'pending' ), array( $rows[ $sending ]['can_resend'], $rows[ $sending ]['resend_blocked'] ) );
		$this->assertSame( array( 'queued', 'sending', 'delivered', 'failed' ), array( $rows[ $queued ]['status'], $rows[ $sending ]['status'], $rows[ $delivered ]['status'], $rows[ $failed ]['status'] ) );
	}

	public function test_a_delivered_row_shows_no_error_even_if_a_pause_mark_landed(): void {
		$id = $this->finished( Deliveries::DELIVERED, Deliveries::PAUSED, 200 );

		$rows = array_column( $this->log_rows(), null, 'id' );

		$this->assertSame( array( 'delivered', '', '' ), array( $rows[ $id ]['status'], $rows[ $id ]['error'], $rows[ $id ]['error_text'] ) );
	}

	public function test_log_rows_of_a_paused_webhook_cannot_be_resent(): void {
		$failed = $this->finished();
		$this->edit_state_disable_first();

		$rows = array_column( $this->log_rows(), null, 'id' );

		$this->assertSame( array( false, 'paused' ), array( $rows[ $failed ]['can_resend'], $rows[ $failed ]['resend_blocked'] ) );
	}

	/**
	 * @dataProvider delivery_errors
	 */
	public function test_log_shows_each_error_as_plain_text( string $error, string $needle ): void {
		$id = $this->finished( Deliveries::FAILED, $error, 0 );

		$row = array_column( $this->log_rows(), null, 'id' )[ $id ];

		$this->assertSame( $error, $row['error'] );
		$this->assertStringContainsString( $needle, $row['error_text'] );
		$this->assertStringNotContainsString( $error, $row['error_text'], 'A known code is never shown raw.' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function delivery_errors(): array {
		return array(
			'redirect_refused'    => array( 'redirect_refused', 'redirect' ),
			'queue_full'          => array( 'queue_full', 'full' ),
			'interrupted'         => array( 'interrupted', 'stopped' ),
			'subscription_paused' => array( 'subscription_paused', 'paused' ),
			'subscription_deleted' => array( 'subscription_deleted', 'no longer exists' ),
			'exception'           => array( 'exception', 'plugin' ),
			'invalid_body'        => array( 'invalid_body', 'read' ),
			'invalid_delivery'    => array( 'invalid_delivery', 'read' ),
			'delivery_unreadable' => array( 'delivery_unreadable', 'database' ),
			'subscription_unreadable' => array( 'subscription_unreadable', 'database' ),
			'https_required'      => array( 'https_required', 'https://' ),
			'blocked_address'     => array( 'blocked_address', 'not allowed' ),
			'dns_failure'         => array( 'dns_failure', 'host name' ),
			'invalid_url'         => array( 'invalid_url', 'not valid' ),
			'pin_unavailable'     => array( 'pin_unavailable', 'safely' ),
			'transport_error'     => array( 'transport_error', 'failed before' ),
			'curl 28'             => array( 'curl_error_28', 'in time' ),
			'curl 99'             => array( 'curl_error_99', '99' ),
			'http 503'            => array( 'http_503', '503' ),
			'http 301'            => array( 'http_301', 'redirects' ),
		);
	}

	public function test_log_shows_an_unknown_error_code_as_it_is(): void {
		$id = $this->finished( Deliveries::FAILED, 'something_new_9', 0 );

		$row = array_column( $this->log_rows(), null, 'id' )[ $id ];

		$this->assertSame( 'something_new_9', $row['error_text'] );
	}

	public function test_a_delivered_row_has_no_error_text(): void {
		$id = $this->finished( Deliveries::DELIVERED, '', 200 );

		$row = array_column( $this->log_rows(), null, 'id' )[ $id ];

		$this->assertSame( array( '', '', 200, 87, 1 ), array( $row['error'], $row['error_text'], $row['code'], $row['duration_ms'], $row['attempts'] ) );
	}

	public function test_resend_queues_a_copy_with_the_same_body_and_a_new_delivery_id(): void {
		$original = $this->finished();

		$stop = $this->redeliver( $original );

		$this->assertTrue( $stop->is_success, (string) ( $stop->payload['message'] ?? '' ) );
		$this->assertSame( 'queued', $stop->payload['outcome'] );
		$this->assertStringNotContainsString( 'sent', strtolower( (string) $stop->payload['message'] ), 'Queued is not sent.' );
		$this->assertStringContainsString( 'minute', $stop->payload['message'] );
		$rows = $this->rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'swh_failed', 'swh_queued' ), array( $rows[0]['post_status'], $rows[1]['post_status'] ) );
		$bodies = $this->bodies();
		$this->assertNotSame( $bodies[0]['id'] ?? $bodies[0]['delivery_id'], $bodies[1]['id'] ?? $bodies[1]['delivery_id'] );
		$this->assertSame( array(), $this->http->posts, 'Nothing is sent now: the next cron run does it.' );
		$this->assertArrayNotHasKey( 'body', $stop->payload['delivery'] );
		$this->assertSame( (int) $rows[1]['ID'], $stop->payload['delivery']['id'] );
		$this->assertSame( 'queued', $stop->payload['delivery']['status'] );
	}

	public function test_resend_when_the_queue_is_full_says_so_and_does_not_claim_it_was_queued(): void {
		$original = $this->finished();
		for ( $i = 0; $i < 1000; $i++ ) {
			$this->db->seed( 'wp_posts', array( 'post_type' => Deliveries::POST_TYPE, 'post_status' => 'swh_queued', 'post_parent' => 42, 'post_content' => base64_encode( '{}' ), 'post_modified_gmt' => '2026-12-01 00:00:00' ) );
			$this->write_meta( (int) $this->db->pdo->lastInsertId(), '_swh_webhook_subscription_id', $this->sub['id'] );
		}

		$stop = $this->redeliver( $original );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 503, 'swh_webhook_redeliver_queue_full' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertStringContainsString( 'full', $stop->payload['message'] );
		$this->assertStringNotContainsString( 'Queued for', $stop->payload['message'] );
		$copies = array_values( array_filter( $this->rows(), fn( $row ) => (int) $row['ID'] > $original && 'swh_failed' === $row['post_status'] ) );
		$this->assertCount( 1, $copies, 'The refused copy is kept, failed, in the log.' );
		$this->assertSame( 'queue_full', Deliveries::get( (int) $copies[0]['ID'] )['error'] );
	}

	/**
	 * @dataProvider unusable_resend_inputs
	 */
	public function test_resend_refuses_what_cannot_work_and_stores_nothing( string $case, string $code, int $status, string $needle ): void {
		$ping      = Dispatcher::ping( $this->sub['id'] );
		$ping_id   = (int) array_column( $this->rows(), 'ID' )[0];
		$queued    = $this->enqueue_for( $this->sub );
		$sending   = $this->enqueue_for( $this->sub );
		$this->assertTrue( Deliveries::claim( $sending ) );
		$finished  = $this->finished();
		$other     = $this->subscribe();
		$foreign   = $this->finished( Deliveries::FAILED, 'http_500', 500, $other );
		$paused    = $this->subscribe();
		$paused_id = $this->finished( Deliveries::FAILED, 'http_500', 500, $paused );
		$this->assertTrue( Dispatcher::set_enabled( $paused['id'], false ) );
		$this->assertSame( 'delivered', $ping['outcome'] );
		$cases = array(
			'ping'     => array( $this->sub['id'], (string) $ping_id ),
			'queued'   => array( $this->sub['id'], (string) $queued ),
			'sending'  => array( $this->sub['id'], (string) $sending ),
			'paused'   => array( $paused['id'], (string) $paused_id ),
			'foreign'  => array( $this->sub['id'], (string) $foreign ),
			'missing'  => array( $this->sub['id'], '999999' ),
			'text'     => array( $this->sub['id'], '12abc' ),
			'empty'    => array( $this->sub['id'], '' ),
			'zero'     => array( $this->sub['id'], '0' ),
			'unknown webhook' => array( Subscriptions::new_uuid(), (string) $finished ),
			'bad webhook id'  => array( 'nope', (string) $finished ),
		);
		$before = $this->rows();
		$posts  = count( $this->http->posts );

		$stop = $this->call( 'handle_redeliver', array( 'id' => $cases[ $case ][0], 'delivery' => $cases[ $case ][1] ) );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( $status, $code ), array( $stop->status, $stop->payload['code'] ), $case );
		$this->assertStringContainsString( $needle, $stop->payload['message'], $case );
		$this->assertSame( $before, $this->rows(), 'Nothing stored.' );
		$this->assertCount( $posts, $this->http->posts, 'Nothing sent.' );
	}

	/** @return array<string, array{0: string, 1: string, 2: int, 3: string}> */
	public function unusable_resend_inputs(): array {
		return array(
			'a test ping'      => array( 'ping', 'swh_webhook_redeliver_ping', 409, 'Use Test' ),
			'a queued one'     => array( 'queued', 'swh_webhook_redeliver_pending', 409, 'twice' ),
			'one being sent'   => array( 'sending', 'swh_webhook_redeliver_pending', 409, 'twice' ),
			'a paused webhook' => array( 'paused', 'swh_webhook_redeliver_paused', 409, 'Resume it' ),
			'another webhooks delivery' => array( 'foreign', 'swh_webhook_delivery_not_found', 404, 'no longer exists' ),
			'a missing delivery' => array( 'missing', 'swh_webhook_delivery_not_found', 404, 'no longer exists' ),
			'text'             => array( 'text', 'swh_webhook_delivery_invalid', 400, 'Invalid delivery' ),
			'empty'            => array( 'empty', 'swh_webhook_delivery_invalid', 400, 'Invalid delivery' ),
			'zero'             => array( 'zero', 'swh_webhook_delivery_invalid', 400, 'Invalid delivery' ),
			'unknown webhook'  => array( 'unknown webhook', 'swh_webhook_not_found', 404, 'no longer exists' ),
			'bad webhook id'   => array( 'bad webhook id', 'swh_webhook_id_invalid', 400, 'Invalid webhook' ),
		);
	}

	public function test_resend_that_cannot_be_stored_is_an_error_and_nothing_is_queued(): void {
		$id = $this->finished();
		$this->insert_filter = fn() => false;
		$before              = $this->rows();

		$stop = $this->redeliver( $id );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 500, 'swh_webhook_redeliver_failed' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertStringContainsString( 'Check the delivery log first', $stop->payload['message'] );
		$this->assertStringNotContainsString( 'Try again', $stop->payload['message'] );
		$this->assertSame( $before, $this->rows() );
	}

	public function test_a_resend_whose_copy_cron_already_failed_with_http_400_reports_success_not_paused(): void {
		$original               = $this->finished();
		$this->db->before_query = function () use ( $original ): void {
			// The cron run gets to the copy before the answer is built.
			foreach ( $this->rows() as $row ) {
				if ( (int) $row['ID'] > $original && 'swh_queued' === $row['post_status'] ) {
					$this->set_column( (int) $row['ID'], 'post_status', 'swh_failed' );
					$this->write_meta( (int) $row['ID'], '_swh_webhook_error', 'http_400' );
				}
			}
		};

		$stop = $this->redeliver( $original );

		$this->assertTrue( $stop->is_success, (string) ( $stop->payload['message'] ?? '' ) );
		$this->assertSame( 'queued', $stop->payload['outcome'] );
	}

	/** Run a resend while the cron run settles the copy as `$status` with `$error` before the answer is built. */
	private function resend_with_copy_settled( string $status, string $error = '' ): WebhooksAjaxStop {
		$original               = $this->finished();
		$this->db->before_query = function () use ( $original, $status, $error ): void {
			foreach ( $this->rows() as $row ) {
				if ( (int) $row['ID'] > $original && 'swh_queued' === $row['post_status'] ) {
					$this->set_column( (int) $row['ID'], 'post_status', $status );
					if ( '' !== $error ) {
						$this->write_meta( (int) $row['ID'], '_swh_webhook_error', $error );
					}
				}
			}
		};
		return $this->redeliver( $original );
	}

	public function test_a_resend_whose_copy_has_already_failed_does_not_say_the_next_run_delivers_it(): void {
		$stop = $this->resend_with_copy_settled( 'swh_failed', 'http_503' );

		$this->assertTrue( $stop->is_success, (string) ( $stop->payload['message'] ?? '' ) );
		$this->assertSame( 'queued', $stop->payload['outcome'] );
		$this->assertStringContainsString( 'already failed', $stop->payload['message'] );
		$this->assertStringContainsString( 'HTTP 503', $stop->payload['message'] );
		$this->assertStringContainsString( 'See the delivery log.', $stop->payload['message'] );
		$this->assertStringNotContainsString( '..', $stop->payload['message'] );
		$this->assertStringNotContainsString( 'next scheduled run', $stop->payload['message'] );
	}

	public function test_a_resend_whose_copy_failed_with_a_sentence_reason_has_no_double_full_stop(): void {
		$stop = $this->resend_with_copy_settled( 'swh_failed', 'interrupted' );

		$this->assertStringContainsString( 'so the result is unknown. See the delivery log.', $stop->payload['message'] );
		$this->assertStringNotContainsString( '..', $stop->payload['message'] );
	}

	public function test_a_resend_whose_copy_failed_without_a_reason_names_an_unknown_error(): void {
		$stop = $this->resend_with_copy_settled( 'swh_failed', '' );

		$this->assertStringContainsString( 'already failed: unknown error. See the delivery log.', $stop->payload['message'] );
		$this->assertStringNotContainsString( '..', $stop->payload['message'] );
	}

	public function test_a_resend_whose_copy_was_delivered_says_so(): void {
		$stop = $this->resend_with_copy_settled( 'swh_delivered' );

		$this->assertTrue( $stop->is_success, (string) ( $stop->payload['message'] ?? '' ) );
		$this->assertSame( 'queued', $stop->payload['outcome'] );
		$this->assertSame( 'The copy was delivered.', $stop->payload['message'] );
	}

	public function test_a_resend_whose_copy_is_being_sent_says_so(): void {
		$stop = $this->resend_with_copy_settled( 'swh_sending' );

		$this->assertTrue( $stop->is_success, (string) ( $stop->payload['message'] ?? '' ) );
		$this->assertSame( 'The copy is being sent now.', $stop->payload['message'] );
	}

	public function test_a_rate_limited_resend_sends_a_retry_after_header(): void {
		$id = $this->finished();
		for ( $i = 0; $i < 10; $i++ ) {
			$this->redeliver( $id );
		}
		$sent = array();
		WebhooksAjax::use_header_sender( function ( string $line ) use ( &$sent ): void {
			$sent[] = $line;
		} );

		try {
			$stop = $this->redeliver( $id );
		} finally {
			WebhooksAjax::use_header_sender( null );
		}

		$this->assertSame( 429, $stop->status );
		$this->assertSame( array( 'Retry-After: ' . $stop->payload['retry_after'] ), $sent );
	}

	public function test_redeliver_failed_does_not_tell_the_admin_to_try_again(): void {
		$id                  = $this->finished();
		$this->insert_filter = fn() => false;

		$stop = $this->redeliver( $id );

		$this->assertSame( 'swh_webhook_redeliver_failed', $stop->payload['code'] );
		$this->assertStringNotContainsString( 'Try again', $stop->payload['message'] );
		$this->assertStringContainsString( 'delivery log', $stop->payload['message'] );
	}

	public function test_a_delivery_with_an_empty_event_is_presented_with_an_empty_event_string(): void {
		$id = $this->finished();
		update_post_meta( $id, '_swh_webhook_event', '' );

		$row = array_column( $this->log_rows(), null, 'id' )[ $id ];

		$this->assertSame( '', $row['event'] );
		$this->assertIsString( $row['event'] );
	}

	public function test_resend_of_a_paused_webhook_explains_how_to_fix_it(): void {
		$id = $this->finished();
		$this->edit_state_disable_first();

		$stop = $this->redeliver( $id );

		$this->assertStringContainsString( 'paused', $stop->payload['message'] );
		$this->assertStringContainsString( 'Resume', $stop->payload['message'] );
	}

	public function test_eleventh_redeliver_in_a_minute_is_rejected(): void {
		$id = $this->finished();
		for ( $i = 1; $i <= 10; $i++ ) {
			$stop = $this->redeliver( $id );
			$this->assertTrue( $stop->is_success, "Resend $i of 10" );
		}
		$this->assertCount( 11, $this->rows() );

		$stop = $this->redeliver( $id );

		$this->assertFalse( $stop->is_success );
		$this->assertSame( array( 429, 'swh_webhook_rate_limited' ), array( $stop->status, $stop->payload['code'] ) );
		$this->assertGreaterThanOrEqual( 1, $stop->payload['retry_after'] );
		$this->assertLessThanOrEqual( 60, $stop->payload['retry_after'] );
		$this->assertStringContainsString( (string) $stop->payload['retry_after'], $stop->payload['message'] );
		$this->assertCount( 11, $this->rows(), 'The eleventh stored nothing.' );
		$this->assertArrayHasKey( 'swh_rl_wh_redeliver_7', $this->transients );
	}

	public function test_the_redeliver_limit_is_per_admin(): void {
		$id = $this->finished();
		for ( $i = 0; $i < 10; $i++ ) {
			$this->redeliver( $id );
		}
		$this->assertSame( 429, $this->redeliver( $id )->status );

		$this->user_id = 8;
		$stop          = $this->redeliver( $id );

		$this->assertTrue( $stop->is_success, 'Another admin has their own allowance.' );
		$this->assertArrayHasKey( 'swh_rl_wh_redeliver_8', $this->transients );
	}

	public function test_refused_resends_do_not_use_up_the_allowance(): void {
		$id   = $this->finished();
		$ping = (int) array_column( $this->rows(), 'ID' )[0];
		Dispatcher::ping( $this->sub['id'] );
		$ping = (int) array_column( $this->rows(), 'ID' )[1];
		for ( $i = 0; $i < 12; $i++ ) {
			$this->assertSame( 409, $this->redeliver( $ping )->status );
		}

		$this->assertArrayNotHasKey( 'swh_rl_wh_redeliver_7', $this->transients );
		$this->assertTrue( $this->redeliver( $id )->is_success );
	}

	public function test_a_rate_limited_resend_stores_nothing_even_for_a_valid_delivery(): void {
		$id = $this->finished();
		$this->transients['swh_rl_wh_redeliver_7'] = array( 'count' => 10, 'window_start' => time() );
		$before = $this->rows();

		$stop = $this->redeliver( $id );

		$this->assertSame( 429, $stop->status );
		$this->assertSame( $before, $this->rows() );
	}

	public function test_log_and_resend_responses_hold_no_secret_or_target_url(): void {
		$id     = $this->finished();
		$secret = (string) Subscriptions::find( $this->sub['id'], true )['secret'];
		$json   = (string) json_encode( array( $this->redeliver( $id )->payload, $this->call( 'handle_log', array( 'id' => $this->sub['id'] ) )->payload ) );

		$this->assertStringNotContainsString( $secret, $json );
		$this->assertStringNotContainsString( 'hooks.example.com', $json );
	}
}
