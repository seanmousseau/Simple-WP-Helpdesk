<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\OptionStore;
use SWH\Tests\Support\SqliteWpdb;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/OptionStore.php';
require_once dirname( __DIR__, 2 ) . '/Support/FakeWpdb.php';
require_once dirname( __DIR__, 2 ) . '/Support/SqliteWpdb.php';

/**
 * Uninstall removes the webhook options, which hold signing secrets (#371).
 *
 * @covers ::swh_uninstall
 */
final class UninstallTest extends TestCase {

	private OptionStore $store;

	private SqliteWpdb $wpdb;

	/** @var array<int, string> Cron hooks cleared. */
	private array $cleared = array();

	/** @var array<int, string> Transients deleted. */
	private array $deleted_transients = array();

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-installer.php';

		$this->store = new OptionStore();
		$this->store->install();

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb          = new SqliteWpdb( $this->store );
		$GLOBALS['wpdb']     = $this->wpdb;

		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => fn( $v ) => trim( strip_tags( (string) $v ) ) ) );
		WP_Mock::userFunction( 'get_posts', array( 'return' => fn() => array() ) );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook', array( 'return' => function ( $hook ) {
			$this->cleared[] = $hook;
			return 0;
		} ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => function ( $key ) {
			$this->deleted_transients[] = $key;
			return true;
		} ) );
		WP_Mock::userFunction( 'wp_get_upload_dir', array( 'return' => fn() => array( 'basedir' => sys_get_temp_dir() ) ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $p ) => rtrim( (string) $p, '/' ) . '/' ) );
		WP_Mock::userFunction( 'get_users', array( 'return' => fn() => array() ) );
		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		WP_Mock::userFunction( 'delete_metadata', array( 'return' => true ) );
		WP_Mock::userFunction( 'taxonomy_exists', array( 'return' => true ) );
		WP_Mock::userFunction( 'get_terms', array( 'return' => array() ) );
		WP_Mock::userFunction( 'remove_role', array( 'return' => true ) );
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		WP_Mock::tearDown();
	}

	private function seed_webhooks(): string {
		$made = Subscriptions::create( 'CRM', 'https://hooks.example.com/x', array( 'ticket.created' ), true );
		$id   = $made['subscription']['id'];
		Subscriptions::record_failure( $id );
		$this->store->seed( 'swh_webhook_pause_threshold', 5 );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->wpdb->queries = array(); // Setup is not what uninstall ran.
		return $id;
	}

	public function test_uninstall_deletes_webhook_options_when_opted_in(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );
		$id = $this->seed_webhooks();

		swh_uninstall();

		$this->assertArrayNotHasKey( 'swh_webhook_subscriptions', $this->store->options, 'The secrets must not survive uninstall.' );
		$this->assertArrayNotHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->assertArrayNotHasKey( 'swh_webhook_pause_threshold', $this->store->options );
		$this->assertSame( array(), array_keys( $this->store->options ) );
	}

	public function test_uninstall_deletes_the_cached_engine_answer_of_the_ticket_transactions(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );

		swh_uninstall();

		$this->assertContains( 'swh_tx_innodb', $this->deleted_transients );
		$this->assertNotEmpty(
			array_filter( $this->wpdb->queries, fn( string $sql ): bool => str_contains( $sql, '_transient_swh\\_%' ) ),
			'The sweep of every swh_ transient runs too.'
		);
	}

	public function test_uninstall_removes_state_left_by_an_entry_that_no_longer_parses(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );
		$this->store->seed( 'swh_webhook_state_99999999-9999-4999-8999-999999999999', array( 'failures' => 4 ) );
		$this->store->seed( 'swh_webhook_subscriptions', 'corrupt' );

		swh_uninstall();

		$this->assertSame( array(), array_keys( $this->store->options ) );
	}

	public function test_uninstall_keeps_webhook_options_when_not_opted_in(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'no' ) );
		$id = $this->seed_webhooks();

		swh_uninstall();

		$this->assertArrayHasKey( 'swh_webhook_subscriptions', $this->store->options );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->assertSame( array(), $this->wpdb->queries );
	}

	public function test_uninstall_deletes_every_delivery_when_opted_in(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );
		foreach ( array( 'swh_queued', 'swh_sending', 'swh_delivered', 'swh_failed' ) as $status ) {
			$post = $this->wpdb->seed( 'wp_posts', array( 'post_type' => 'swh_webhook_delivery', 'post_status' => $status, 'post_parent' => 999 ) );
			$this->wpdb->seed( 'wp_postmeta', array( 'post_id' => $post, 'meta_key' => '_swh_webhook_event', 'meta_value' => 'ticket.created' ) );
		}
		$this->wpdb->seed( 'wp_posts', array( 'post_type' => 'page' ) );

		swh_uninstall();

		$this->assertSame( array( 'page' ), $this->wpdb->pdo->query( 'SELECT post_type FROM wp_posts' )->fetchAll( \PDO::FETCH_COLUMN ) );
		$this->assertSame( 0, (int) $this->wpdb->pdo->query( 'SELECT COUNT(*) FROM wp_postmeta' )->fetchColumn() );
	}

	public function test_uninstall_keeps_the_plugin_when_webhook_data_remains(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );
		$this->seed_webhooks();
		$this->store->deletes_fail_prefix = 'swh_webhook_subscriptions';
		WP_Mock::userFunction( 'esc_html__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'wp_die', array( 'return' => function ( $message ) {
			throw new \RuntimeException( 'wp_die:' . $message );
		} ) );

		try {
			swh_uninstall();
			$this->fail( 'The uninstall should have stopped.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'wp_die:', $e->getMessage() );
		}
		$this->assertArrayHasKey( 'swh_settings_tools', $this->store->options, 'The switch stays, so the next uninstall tries again.' );
	}

	public function test_uninstall_and_deactivation_clear_every_cron_event(): void {
		$this->store->seed( 'swh_settings_tools', array( 'delete_on_uninstall' => 'yes' ) );
		$this->store->seed( 'swh_version_seeded_v1', '1' );
		$hooks = array( 'swh_autoclose_event', 'swh_retention_tickets_event', 'swh_retention_attachments_event', 'swh_sla_check_event', 'swh_webhook_dispatch', 'swh_seed_missing_versions', 'swh_hourly_maintenance_event', 'swh_daily_autoclose_event' );

		swh_uninstall();
		$this->assertEqualsCanonicalizing( $hooks, array_unique( $this->cleared ) );
		$this->assertArrayNotHasKey( 'swh_version_seeded_v1', $this->store->options, 'The ticket version flag goes with the other options.' );

		$this->cleared = array();
		swh_deactivate();
		$this->assertEqualsCanonicalizing( $hooks, $this->cleared );
	}
}
