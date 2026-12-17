<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\OptionStore;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/OptionStore.php';

/**
 * Uninstall removes the webhook options, which hold signing secrets (#371).
 *
 * @covers ::swh_uninstall
 */
final class UninstallTest extends TestCase {

	private OptionStore $store;

	/** @var array<int, string> SQL run against $wpdb->options. */
	private array $queries = array();

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-installer.php';

		$this->store = new OptionStore();
		$this->store->install();
		$this->queries = array();

		$test                  = $this;
		$this->previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']       = new class( $test ) {
			public string $options = 'wp_options';
			/** @var UninstallTest */
			private $test;
			public function __construct( $test ) {
				$this->test = $test;
			}
			public function query( string $sql ): int {
				$this->test->record_query( $sql );
				return 0;
			}
		};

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

	/** Called by the fake $wpdb. */
	public function record_query( string $sql ): void {
		$this->queries[] = $sql;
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
		$this->assertContains(
			"DELETE FROM wp_options WHERE option_name LIKE 'swh\\_webhook\\_state\\_%'",
			$this->queries,
			'State options for entries that no longer parse are swept by prefix.'
		);
	}

	public function test_uninstall_keeps_webhook_options_when_not_opted_in(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'no' ) );
		$id = $this->seed_webhooks();

		swh_uninstall();

		$this->assertArrayHasKey( 'swh_webhook_subscriptions', $this->store->options );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->assertSame( array(), $this->queries );
	}
}
