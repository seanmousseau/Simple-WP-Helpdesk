<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\FakeWpdb;
use SWH\Tests\Support\OptionStore;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/OptionStore.php';
require_once dirname( __DIR__, 2 ) . '/Support/FakeWpdb.php';

/**
 * The Tools-tab factory reset removes the webhook options, which hold secrets (#371).
 *
 * @covers ::swh_handle_settings_save
 */
final class FactoryResetTest extends TestCase {

	private OptionStore $store;

	/** @var mixed */
	private $previous_wpdb;

	/** @var array<string, mixed> */
	private array $previous_post = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-installer.php';
		require_once SWH_PLUGIN_DIR . 'admin/class-settings.php';

		$this->store = new OptionStore();
		$this->store->install();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = new FakeWpdb( $this->store );
		$this->previous_post = $_POST;

		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => fn( $v ) => trim( strip_tags( (string) $v ) ) ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return' => fn( $v ) => $v ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_verify_nonce', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_posts', array( 'return' => fn() => array() ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => fn( $p = '' ) => 'https://example.com/wp-admin/' . $p ) );
		WP_Mock::userFunction( 'add_query_arg', array( 'return' => fn( $args, $url ) => $url . '?' . http_build_query( $args ) ) );
		WP_Mock::userFunction( 'wp_safe_redirect', array( 'return' => function ( $url ) {
			throw new \RuntimeException( 'redirect:' . $url );
		} ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		$_POST           = $this->previous_post;
		WP_Mock::tearDown();
	}

	public function test_factory_reset_deletes_the_webhook_options(): void {
		$id = Subscriptions::create( 'CRM', 'https://hooks.example.com/x', array( 'ticket.created' ), true )['subscription']['id'];
		Subscriptions::record_failure( $id );
		$this->store->seed( 'swh_webhook_pause_threshold', 5 );
		$this->store->seed( 'swh_webhook_state_99999999-9999-4999-8999-999999999999', array( 'failures' => 1 ) );
		$this->store->seed( 'swh_keep_me_not_a_default', 'x' );

		$_POST = array( 'swh_factory_reset' => '1', 'swh_danger_nonce' => 'n' );
		try {
			swh_handle_settings_save();
			$this->fail( 'The reset should have redirected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'redirect:', $e->getMessage() );
			$this->assertStringContainsString( 'swh_notice=reset', $e->getMessage() );
		}

		$webhooks = array_filter( array_keys( $this->store->options ), fn( $name ) => str_starts_with( $name, 'swh_webhook_' ) );
		$this->assertSame( array(), $webhooks, 'Subscriptions, state (including orphans) and threshold are gone.' );
		$this->assertArrayHasKey( 'swh_keep_me_not_a_default', $this->store->options );
	}

	public function test_a_settings_save_without_reset_leaves_webhook_options(): void {
		Subscriptions::create( 'CRM', 'https://hooks.example.com/x', array( 'ticket.created' ), true );
		$_POST = array();

		swh_handle_settings_save();

		$this->assertArrayHasKey( 'swh_webhook_subscriptions', $this->store->options );
	}
}
