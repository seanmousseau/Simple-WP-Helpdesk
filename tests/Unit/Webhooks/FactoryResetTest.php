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
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-installer.php';
		require_once SWH_PLUGIN_DIR . 'admin/class-settings.php';

		$this->store = new OptionStore();
		$this->store->install();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = new SqliteWpdb( $this->store );
		$this->previous_post = $_POST;

		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $hook, $args ) => $args[0] ) );
		WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook', array( 'return' => 0 ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => fn( $v ) => trim( strip_tags( (string) $v ) ) ) );
		WP_Mock::userFunction( 'wp_unslash', array( 'return' => fn( $v ) => $v ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_verify_nonce', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'get_posts', array( 'return' => fn() => array() ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => fn( $p = '' ) => 'https://example.com/wp-admin/' . $p ) );
		WP_Mock::userFunction( 'add_query_arg', array( 'return' => fn( $args, $url ) => $url . '?' . http_build_query( $args ) ) );
		WP_Mock::userFunction(
			'wp_safe_redirect',
			array(
				'return' => function ( $url ) {
					throw new \RuntimeException( 'redirect:' . $url );
				},
			)
		);
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		$_POST           = $this->previous_post;
		WP_Mock::tearDown();
	}

	public function test_factory_reset_deletes_the_webhook_options(): void {
		$id = Subscriptions::create( 'CRM', 'https://hooks.example.com/x', array( 'ticket.created' ), true )['subscription']['id'];
		Subscriptions::record_failure( $id );
		$this->store->seed( 'swh_webhook_pause_threshold', 5 );
		$this->store->seed( 'swh_webhook_state_99999999-9999-4999-8999-999999999999', array( 'failures' => 1 ) );
		$this->store->seed( 'swh_keep_me_not_a_default', 'x' );

		// Deliveries whose ticket is already gone, so only the reset itself can remove them.
		foreach ( array( 'swh_queued', 'swh_failed' ) as $status ) {
			$post = $GLOBALS['wpdb']->seed(
				'wp_posts',
				array(
					'post_type'   => 'swh_webhook_delivery',
					'post_status' => $status,
					'post_parent' => 999,
				)
			);
			$GLOBALS['wpdb']->seed(
				'wp_postmeta',
				array(
					'post_id'    => $post,
					'meta_key'   => '_swh_webhook_event',
					'meta_value' => 'ticket.created',
				)
			);
		}
		$GLOBALS['wpdb']->seed( 'wp_posts', array( 'post_type' => 'page' ) );

		$_POST = array(
			'swh_factory_reset' => '1',
			'swh_danger_nonce'  => 'n',
		);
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
		$this->assertSame( array( 'page' ), $GLOBALS['wpdb']->pdo->query( 'SELECT post_type FROM wp_posts' )->fetchAll( \PDO::FETCH_COLUMN ), 'Deliveries hold ticket data and must go too.' );
		$this->assertSame( 0, (int) $GLOBALS['wpdb']->pdo->query( 'SELECT COUNT(*) FROM wp_postmeta' )->fetchColumn() );
	}

	public function test_factory_reset_reports_failure_when_webhook_data_remains(): void {
		$id                               = Subscriptions::create( 'CRM', 'https://hooks.example.com/x', array( 'ticket.created' ), true )['subscription']['id'];
		$this->store->deletes_fail_prefix = 'swh_webhook_subscriptions';
		$_POST                            = array(
			'swh_factory_reset' => '1',
			'swh_danger_nonce'  => 'n',
		);

		try {
			swh_handle_settings_save();
			$this->fail( 'The reset should have redirected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'swh_notice=reset_incomplete', $e->getMessage() );
			$this->assertStringNotContainsString( 'swh_notice=reset&', $e->getMessage() );
		}
		$this->assertNotNull( Subscriptions::find( $id, true ), 'Nothing says it was reset while a signing secret is left.' );
	}

	public function test_factory_reset_reports_failure_when_a_delivery_remains(): void {
		$post = $GLOBALS['wpdb']->seed(
			'wp_posts',
			array(
				'post_type'   => 'swh_webhook_delivery',
				'post_status' => 'swh_failed',
				'post_parent' => 999,
			)
		);
		$GLOBALS['wpdb']->seed(
			'wp_postmeta',
			array(
				'post_id'    => $post,
				'meta_key'   => '_swh_webhook_event',
				'meta_value' => 'ticket.created',
			)
		);
		$GLOBALS['wpdb']->fails = fn( $sql ) => str_starts_with( $sql, 'DELETE FROM wp_posts' );
		$_POST                  = array(
			'swh_factory_reset' => '1',
			'swh_danger_nonce'  => 'n',
		);

		try {
			swh_handle_settings_save();
			$this->fail( 'The reset should have redirected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'swh_notice=reset_incomplete', $e->getMessage() );
		}
	}

	public function test_a_settings_save_without_reset_leaves_webhook_options(): void {
		Subscriptions::create( 'CRM', 'https://hooks.example.com/x', array( 'ticket.created' ), true );
		$_POST = array();

		swh_handle_settings_save();

		$this->assertArrayHasKey( 'swh_webhook_subscriptions', $this->store->options );
	}
}
