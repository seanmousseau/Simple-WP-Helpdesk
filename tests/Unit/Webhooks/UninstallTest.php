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
 * Uninstall removes the webhook options, which hold signing secrets (#371).
 *
 * @covers ::swh_uninstall
 */
final class UninstallTest extends TestCase {

	private OptionStore $store;

	private FakeWpdb $wpdb;

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-installer.php';

		$this->store = new OptionStore();
		$this->store->install();

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb          = new FakeWpdb( $this->store );
		$GLOBALS['wpdb']     = $this->wpdb;

		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => fn( $v ) => trim( strip_tags( (string) $v ) ) ) );
		WP_Mock::userFunction( 'get_posts', array( 'return' => fn() => array() ) );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_get_upload_dir', array( 'return' => fn() => array( 'basedir' => sys_get_temp_dir() ) ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $p ) => rtrim( (string) $p, '/' ) . '/' ) );
		WP_Mock::userFunction( 'get_users', array( 'return' => fn() => array() ) );
		WP_Mock::userFunction( 'remove_role', array( 'return' => true ) );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		WP_Mock::tearDown();
	}

	private function seed_webhooks(): string {
		$made = Subscriptions::create( 'CRM', 'https://hooks.example.com/x', array( 'ticket.created' ), true );
		$id   = $made['subscription']['id'];
		Subscriptions::record_failure( $id );
		$this->store->seed( 'swh_webhook_pause_threshold', 5 );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		return $id;
	}

	public function test_uninstall_deletes_webhook_options_when_opted_in(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );
		$id = $this->seed_webhooks();

		swh_uninstall();

		$this->assertArrayNotHasKey( 'swh_webhook_subscriptions', $this->store->options, 'The secrets must not survive uninstall.' );
		$this->assertArrayNotHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->assertArrayNotHasKey( 'swh_webhook_pause_threshold', $this->store->options );
		$this->assertSame( array( 'swh_settings_tools' ), array_keys( $this->store->options ), 'Nothing but the setting that was seeded is left.' );
	}

	public function test_uninstall_removes_state_left_by_an_entry_that_no_longer_parses(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );
		$this->store->seed( 'swh_webhook_state_99999999-9999-4999-8999-999999999999', array( 'failures' => 4 ) );
		$this->store->seed( 'swh_webhook_subscriptions', 'corrupt' );

		swh_uninstall();

		$this->assertSame( array( 'swh_settings_tools' ), array_keys( $this->store->options ) );
	}

	public function test_uninstall_keeps_webhook_options_when_not_opted_in(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'no' ) );
		$id = $this->seed_webhooks();

		swh_uninstall();

		$this->assertArrayHasKey( 'swh_webhook_subscriptions', $this->store->options );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->assertSame( array(), $this->wpdb->queries );
	}
}
