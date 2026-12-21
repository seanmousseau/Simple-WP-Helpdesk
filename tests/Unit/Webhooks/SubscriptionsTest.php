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
 * Subscription storage, secrets, running state and auto-pause (#371).
 *
 * Options go through an in-memory fake that records every call, including the
 * autoload argument, so no assertion here can be satisfied by a leftover stub.
 *
 * @covers \SWH\Webhooks\Subscriptions
 */
final class SubscriptionsTest extends TestCase {

	private const URL = 'https://hooks.example.com/swh';

	private OptionStore $store;

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->store = new OptionStore();
		$this->store->install();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = new FakeWpdb( $this->store );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => fn( $v ) => trim( strip_tags( (string) $v ) ) ) );
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		WP_Mock::tearDown();
	}

	/** @return array{subscription: array<string, mixed>, secret: string} */
	private function make( string $label = 'CRM', array $events = array( 'ticket.created' ), bool $enabled = true ): array {
		return Subscriptions::create( $label, self::URL, $events, $enabled );
	}

	/** @param array<string, mixed> $state */
	private function seed_state( string $id, array $state ): void {
		$this->store->seed( 'swh_webhook_state_' . $id, $state );
	}

	// ---- Secrets -----------------------------------------------------------

	public function test_secret_is_returned_only_by_create_and_regenerate(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];

		$this->assertMatchesRegularExpression( '/^swhs_[A-Za-z0-9]{40}$/', $made['secret'] );
		$this->assertArrayNotHasKey( 'secret', $made['subscription'], 'create() must not echo the secret inside the subscription it returns.' );

		$stored = Subscriptions::find( $id );
		$this->assertSame( $made['secret'], $stored['secret'] ?? null, 'Signing needs the secret server-side.' );
		$this->assertArrayNotHasKey( 'secret', Subscriptions::redact( $stored ?? array() ) );

		$regenerated = Subscriptions::regenerate_secret( $id );
		$this->assertMatchesRegularExpression( '/^swhs_[A-Za-z0-9]{40}$/', $regenerated );
		$this->assertNotSame( $made['secret'], $regenerated );
		$this->assertSame( $regenerated, Subscriptions::find( $id )['secret'] ?? null, 'A regenerated secret applies immediately.' );
		$this->assertNotSame( $regenerated, Subscriptions::regenerate_secret( $id ), 'Each regeneration draws a new secret.' );
	}

	public function test_regenerate_secret_returns_empty_string_for_unknown_id(): void {
		$this->make();
		$before = $this->store->options;

		$this->assertSame( '', Subscriptions::regenerate_secret( '11111111-2222-4333-8444-555555555555' ) );
		$this->assertSame( $before, $this->store->options );
	}

	public function test_secrets_and_ids_use_a_secure_random_source(): void {
		$source = (string) file_get_contents( SWH_PLUGIN_DIR . 'src/Webhooks/Subscriptions.php' );

		foreach ( array( 'mt_rand', 'rand(', 'wp_rand', 'wp_generate_password', 'wp_generate_uuid4', 'uniqid', 'shuffle', 'str_shuffle', 'mt_srand' ) as $weak ) {
			$this->assertStringNotContainsString( $weak, $source, "Weak random source $weak" );
		}
		$this->assertStringContainsString( 'random_int', $source );
		$this->assertStringContainsString( 'random_bytes', $source );

		$ids     = array();
		$secrets = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$made      = $this->make();
			$ids[]     = $made['subscription']['id'];
			$secrets[] = $made['secret'];
		}
		$this->assertCount( 20, array_unique( $ids ) );
		$this->assertCount( 20, array_unique( $secrets ) );
		foreach ( $ids as $id ) {
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id );
		}
	}

	// ---- Validation --------------------------------------------------------

	public function test_event_list_is_the_eight_events_in_order(): void {
		$this->assertSame(
			array( 'ticket.created', 'ticket.replied', 'ticket.status_changed', 'ticket.assigned', 'ticket.closed', 'ticket.reopened', 'sla.breached', 'csat.submitted' ),
			Subscriptions::EVENTS
		);
	}

	public function test_unknown_event_is_rejected(): void {
		foreach ( array( array( 'ticket.created', 'ticket.deleted' ), array( 'ping' ), array(), array( 5 ), array( 'ticket.created', null ) ) as $events ) {
			try {
				Subscriptions::create( 'CRM', self::URL, $events, true );
				$this->fail( 'Expected invalid_events for ' . json_for_message( $events ) );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( 'invalid_events', $e->getMessage() );
			}
		}
		$this->assertSame( array(), $this->store->calls_to( 'update_option' ), 'Nothing is saved on a rejected create.' );
	}

	public function test_create_validates_label_and_url_with_short_codes(): void {
		$cases = array(
			'empty label'      => array( '', self::URL, 'invalid_label' ),
			'blank label'      => array( "  \t ", self::URL, 'invalid_label' ),
			'label over 60'    => array( str_repeat( 'a', 61 ), self::URL, 'invalid_label' ),
			'ftp scheme'       => array( 'CRM', 'ftp://example.com/x', 'invalid_url' ),
			'javascript'       => array( 'CRM', 'javascript:alert(1)', 'invalid_url' ),
			'no host'          => array( 'CRM', 'https:///path', 'invalid_url' ),
			'not a url'        => array( 'CRM', 'not a url', 'invalid_url' ),
			'empty url'        => array( 'CRM', '', 'invalid_url' ),
		);
		foreach ( $cases as $name => $case ) {
			try {
				Subscriptions::create( $case[0], $case[1], array( 'ticket.created' ), true );
				$this->fail( "Expected {$case[2]} for $name" );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( $case[2], $e->getMessage(), $name );
			}
		}
		$this->assertSame( array(), $this->store->calls_to( 'update_option' ) );

		$ok = Subscriptions::create( str_repeat( 'é', 60 ), 'http://localhost:8080/hook', array( 'ticket.created' ), true );
		$this->assertSame( 60, mb_strlen( $ok['subscription']['label'] ), '60 multibyte characters fit.' );
	}

	public function test_create_stores_events_in_canonical_order_without_duplicates(): void {
		$made = $this->make( 'CRM', array( 'csat.submitted', 'ticket.created', 'csat.submitted' ) );

		$this->assertSame( array( 'ticket.created', 'csat.submitted' ), $made['subscription']['events'] );
	}

	// ---- Update ------------------------------------------------------------

	public function test_update_ignores_secret_and_unknown_keys(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];
		$orig = Subscriptions::find( $id );

		$ok = Subscriptions::update(
			$id,
			array(
				'label'      => 'Renamed',
				'secret'     => 'swhs_' . str_repeat( 'x', 40 ),
				'id'         => '99999999-9999-4999-8999-999999999999',
				'created_at' => 1,
				'bogus'      => 'x',
			)
		);

		$this->assertTrue( $ok );
		$after = Subscriptions::find( $id );
		$this->assertSame( 'Renamed', $after['label'] ?? null );
		$this->assertSame( $made['secret'], $after['secret'] ?? null );
		$this->assertSame( $id, $after['id'] ?? null );
		$this->assertSame( $orig['created_at'] ?? null, $after['created_at'] ?? null );
		$this->assertArrayNotHasKey( 'bogus', $after ?? array() );
		$this->assertCount( 1, Subscriptions::all() );
	}

	public function test_update_with_a_bad_value_changes_nothing(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];
		$snap = $this->store->options;

		$bad = array(
			array( 'label' => '' ),
			array( 'label' => 5 ),
			array( 'target_url' => 'ftp://x.example.com' ),
			array( 'events' => array( 'nope' ) ),
			array( 'events' => array() ),
			array( 'enabled' => 'yes' ),
			array( 'label' => 'Good', 'enabled' => 'yes' ), // one good key does not rescue a bad one.
		);
		foreach ( $bad as $changes ) {
			$this->assertFalse( Subscriptions::update( $id, $changes ), json_for_message( $changes ) );
			$this->assertSame( $snap, $this->store->options );
		}
	}

	public function test_update_unknown_id_returns_false(): void {
		$this->make();
		$snap = $this->store->options;

		$this->assertFalse( Subscriptions::update( '11111111-2222-4333-8444-555555555555', array( 'label' => 'X' ) ) );
		$this->assertFalse( Subscriptions::update( '', array( 'label' => 'X' ) ) );
		$this->assertSame( $snap, $this->store->options );
	}

	public function test_enabling_resets_failures_and_auto_pause(): void {
		$made = $this->make( 'CRM', array( 'ticket.created' ), false );
		$id   = $made['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 50, 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => true ) );

		$this->assertTrue( Subscriptions::update( $id, array( 'enabled' => true ) ) );

		$state = Subscriptions::state( $id );
		$this->assertGreaterThan( 0, $state['resumed_at'], 'Enabling notes the moment, so that older deliveries are not sent.' );
		$this->assertSame(
			array( 'last_delivery_at' => 50, 'failures' => 0, 'auto_paused' => false, 'ever_delivered' => true, 'url_epoch' => 0 ),
			array_diff_key( $state, array( 'resumed_at' => 0 ) )
		);
		$this->assertTrue( Subscriptions::find( $id )['enabled'] ?? false );
	}

	public function test_editing_other_fields_does_not_reset_failures(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 0, 'failures' => 7, 'auto_paused' => false, 'ever_delivered' => false ) );

		Subscriptions::update( $id, array( 'label' => 'New', 'enabled' => true ) );

		$this->assertSame( 7, Subscriptions::state( $id )['failures'] );
	}

	// ---- A URL edit invalidates results still in flight (4.2.3) ------------

	public function test_a_url_edit_resets_the_failure_count_but_not_auto_pause(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state(
			$id,
			array(
				'last_delivery_at' => 9,
				'failures'         => 20,
				'auto_paused'      => true,
				'ever_delivered'   => true,
			)
		);

		$this->assertTrue( Subscriptions::update( $id, array( 'target_url' => 'https://other.example.com/hook' ) ) );

		$state = Subscriptions::state( $id );
		$this->assertSame( array( 0, true, 1, 9, true ), array( $state['failures'], $state['auto_paused'], $state['url_epoch'], $state['last_delivery_at'], $state['ever_delivered'] ) );
		$this->assertSame( 'https://other.example.com/hook', Subscriptions::find( $id, true )['target_url'] ?? null );
	}

	public function test_a_save_without_a_url_change_keeps_the_failure_count(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state(
			$id,
			array(
				'last_delivery_at' => 0,
				'failures'         => 7,
				'auto_paused'      => false,
				'ever_delivered'   => false,
			)
		);

		foreach ( array( self::URL, '  ' . self::URL . "\n" ) as $same ) {
			$this->assertTrue(
				Subscriptions::update(
					$id,
					array(
						'target_url' => $same,
						'label'      => 'Again',
					)
				)
			);
			$state = Subscriptions::state( $id );
			$this->assertSame( array( 7, 0 ), array( $state['failures'], $state['url_epoch'] ), 'Same URL (whitespace trimmed as it is stored): nothing resets.' );
		}
		$this->assertTrue( Subscriptions::update( $id, array( 'label' => 'No url key' ) ) );
		$this->assertSame( array( 7, 0 ), array( Subscriptions::state( $id )['failures'], Subscriptions::state( $id )['url_epoch'] ) );
	}

	public function test_url_epoch_survives_a_state_write(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state(
			$id,
			array(
				'last_delivery_at' => 0,
				'failures'         => 0,
				'auto_paused'      => false,
				'ever_delivered'   => false,
				'url_epoch'        => 4,
			)
		);

		Subscriptions::record_failure( $id );
		Subscriptions::record_success( $id, false );
		Subscriptions::update( $id, array( 'enabled' => true ) );
		$this->assertSame( 4, Subscriptions::state( $id )['url_epoch'] );

		$this->assertTrue( Subscriptions::update( $id, array( 'target_url' => 'https://other.example.com/a' ) ) );
		$this->assertSame( 5, Subscriptions::state( $id )['url_epoch'] );

		foreach ( array( -1, '3', 1.5, null ) as $bad ) {
			$this->seed_state( $id, array( 'url_epoch' => $bad ) );
			$this->assertSame( 0, Subscriptions::state( $id )['url_epoch'], 'An invalid epoch reads as 0.' );
		}
	}

	public function test_a_url_edit_between_the_url_check_and_the_state_write_does_not_let_the_old_result_count(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state(
			$id,
			array(
				'last_delivery_at' => 0,
				'failures'         => 0,
				'auto_paused'      => false,
				'ever_delivered'   => false,
			)
		);
		$fired = false;
		// The first read of the state inside record_failure(): the admin saves a new URL right then.
		$this->store->before_get = function ( string $key ) use ( &$fired, $id ): void {
			if ( ! $fired && 'swh_webhook_state_' . $id === $key ) {
				$fired = true;
				Subscriptions::update( $id, array( 'target_url' => 'https://other.example.com/new' ) );
			}
		};

		$paused = Subscriptions::record_failure( $id, self::URL );

		$this->assertTrue( $fired, 'Setup: the edit ran inside the failure.' );
		$state = Subscriptions::state( $id );
		$this->assertFalse( $paused );
		$this->assertSame( array( 0, 1 ), array( $state['failures'], $state['url_epoch'] ), 'The old result is not counted.' );
	}

	public function test_an_old_url_failure_cannot_auto_pause_after_an_edit(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$fired = false;
		// The first read of the state inside record_failure(): the admin saves a new URL right then.
		$this->store->before_get = function ( string $key ) use ( &$fired, $id ): void {
			if ( ! $fired && 'swh_webhook_state_' . $id === $key ) {
				$fired = true;
				Subscriptions::update( $id, array( 'target_url' => 'https://other.example.com/new' ) );
			}
		};

		$paused = Subscriptions::record_failure( $id, self::URL );

		$this->assertTrue( $fired, 'Setup: the edit ran inside the failure.' );
		$state = Subscriptions::state( $id );
		$this->assertFalse( $paused, 'A failure from the old URL does not announce a pause.' );
		$this->assertFalse( $state['auto_paused'], 'The new URL is not auto-paused by the old one.' );
		$this->assertSame( 0, $state['failures'], 'The old failure is not counted, though the threshold is 1.' );
	}

	/** About record_failure()'s own auto-pause decision. The delivery in flight at an admin pause is covered by Dispatcher::set_enabled(); see DispatcherTest. */
	public function test_a_failure_recorded_just_after_an_admin_pause_does_not_auto_pause(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$fired = false;
		// The first read of the state inside record_failure(): the admin pauses the webhook right then.
		$this->store->before_get = function ( string $key ) use ( &$fired, $id ): void {
			if ( ! $fired && 'swh_webhook_state_' . $id === $key ) {
				$fired = true;
				Subscriptions::update( $id, array( 'enabled' => false ) );
			}
		};

		$paused = Subscriptions::record_failure( $id );

		$this->assertTrue( $fired, 'Setup: the admin pause ran inside the failure.' );
		$state = Subscriptions::state( $id );
		$this->assertFalse( $paused );
		$this->assertFalse( $state['auto_paused'] );
		$this->assertSame( 1, $state['failures'], 'The failure is still counted.' );
	}

	public function test_a_failed_list_read_during_record_failure_keeps_the_state(): void {
		$id    = $this->make()['subscription']['id'];
		$state = array(
			'last_delivery_at' => 0,
			'failures'         => 3,
			'auto_paused'      => true,
			'ever_delivered'   => false,
			'resumed_at'       => 77,
			'url_epoch'        => 2,
		);
		$this->seed_state( $id, $state );
		$this->store->read_fails_prefix = 'swh_webhook_subscriptions';

		$this->assertFalse( Subscriptions::record_failure( $id ) );

		$this->store->read_fails_prefix = null;
		$this->assertSame( $state, $this->store->options[ 'swh_webhook_state_' . $id ] ?? null, 'A list that could not be read proves nothing: the state stays as it was.' );
	}

	public function test_state_is_found_whatever_the_case_of_the_id(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state( $id, array( 'failures' => 2, 'auto_paused' => true ) );

		$this->assertFalse( Subscriptions::is_active( strtoupper( $id ) ), 'An upper-case id reads the same state.' );
		$this->assertSame( 2, Subscriptions::state( strtoupper( $id ) )['failures'] );
		Subscriptions::record_failure( strtoupper( $id ) );
		$this->assertSame( 3, Subscriptions::state( $id )['failures'], 'And writes the same option.' );
	}

	/** @return array<string, mixed> */
	private function raw_entry( string $id, string $label ): array {
		return array(
			'id'         => $id,
			'label'      => $label,
			'target_url' => self::URL,
			'secret'     => 'swhs_' . str_repeat( 'A', 40 ),
			'events'     => array( 'ticket.created' ),
			'enabled'    => true,
			'created_at' => 1700000000,
		);
	}

	public function test_a_stored_list_with_one_id_twice_loads_one_entry_the_first(): void {
		$id = '11111111-2222-4333-8444-555555555555';
		$this->store->seed( 'swh_webhook_subscriptions', array( $this->raw_entry( $id, 'First' ), $this->raw_entry( $id, 'Second' ) ) );

		$all = Subscriptions::all( true );

		$this->assertSame( array( 'First' ), array_column( $all, 'label' ) );
		$this->assertSame( 'First', Subscriptions::find( $id, true )['label'] ?? null );
	}

	public function test_the_same_id_in_different_case_counts_as_the_same(): void {
		$id = '11111111-2222-4333-8444-5555555555aa';
		$this->store->seed( 'swh_webhook_subscriptions', array( $this->raw_entry( strtoupper( $id ), 'Upper' ), $this->raw_entry( $id, 'Lower' ) ) );

		$all = Subscriptions::all( true );

		$this->assertSame( array( 'Upper' ), array_column( $all, 'label' ) );
		$this->assertSame( array( $id ), array_column( $all, 'id' ) );
	}

	public function test_delete_removes_every_entry_with_the_id(): void {
		$id    = '11111111-2222-4333-8444-5555555555aa';
		$other = '99999999-2222-4333-8444-555555555555';
		$this->store->seed(
			'swh_webhook_subscriptions',
			array( $this->raw_entry( $id, 'First' ), $this->raw_entry( $other, 'Other' ), $this->raw_entry( strtoupper( $id ), 'Second' ) )
		);

		$this->assertTrue( Subscriptions::delete( strtoupper( $id ) ), 'The id matches whatever its case.' );

		$this->assertNull( Subscriptions::find( $id, true ), 'No second copy takes the first one\'s place.' );
		$this->assertNull( Subscriptions::find( strtoupper( $id ), true ) );
		$this->assertSame( array( 'Other' ), array_column( Subscriptions::all( true ), 'label' ) );
	}

	// ---- Storage robustness ------------------------------------------------

	public function test_both_options_are_created_without_autoload(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];
		Subscriptions::record_success( $id, false );

		$this->assertSame( 'no', $this->store->autoload['swh_webhook_subscriptions'] ?? null );
		$this->assertSame( 'no', $this->store->autoload[ 'swh_webhook_state_' . $id ] ?? null );

		// Every write passes the argument, not just the first one.
		foreach ( $this->store->calls_to( 'update_option' ) as $call ) {
			$this->assertFalse( $call[3], "update_option({$call[1]}) must pass autoload=false" );
		}
	}

	public function test_corrupt_options_never_fatal_and_yield_nothing(): void {
		foreach ( array( 'garbage', 5, true, null, 1.5 ) as $corrupt ) {
			$this->store->seed( 'swh_webhook_subscriptions', $corrupt );
			$this->assertSame( array(), Subscriptions::all() );
			$this->assertNull( Subscriptions::find( '11111111-2222-4333-8444-555555555555' ) );
		}
	}

	public function test_all_returns_only_well_formed_subscriptions(): void {
		$good = $this->make()['subscription'];
		$raw  = $this->store->options['swh_webhook_subscriptions'];
		$base = $raw[0];

		$broken = array(
			'not an array',
			5,
			null,
			array(),
			array_merge( $base, array( 'id' => 'not-a-uuid' ) ),
			array_merge( $base, array( 'label' => '' ) ),
			array_merge( $base, array( 'label' => array( 'x' ) ) ),
			array_merge( $base, array( 'target_url' => 'javascript:alert(1)' ) ),
			array_merge( $base, array( 'secret' => 'short' ) ),
			array_merge( $base, array( 'events' => 'ticket.created' ) ),
			array_merge( $base, array( 'events' => array() ) ),
			array_merge( $base, array( 'events' => array( 'ticket.created', 'ticket.bogus' ) ) ),
			array_merge( $base, array( 'enabled' => 'yes' ) ),
			array_merge( $base, array( 'enabled' => 2 ) ),
			array_merge( $base, array( 'created_at' => 'soon' ) ),
		);
		$this->store->seed( 'swh_webhook_subscriptions', array_merge( array( $base ), $broken ) );

		$all = Subscriptions::all();

		$this->assertCount( 1, $all );
		$this->assertSame( $good['id'], $all[0]['id'] );
	}

	public function test_saving_one_subscription_keeps_a_malformed_entry(): void {
		$first   = $this->make( 'A' )['subscription'];
		$list    = $this->store->options['swh_webhook_subscriptions'];
		$damaged = array_merge( $list[0], array( 'label' => '', 'id' => '22222222-2222-4222-8222-222222222222' ) );
		$this->store->seed( 'swh_webhook_subscriptions', array( $damaged, $list[0] ) );

		Subscriptions::update( $first['id'], array( 'label' => 'B' ) );
		$this->make( 'C' );
		Subscriptions::delete( $first['id'] );

		$raw = $this->store->options['swh_webhook_subscriptions'];
		$this->assertContains( $damaged, $raw, 'A damaged entry is not silently destroyed when another one is saved.' );
		$this->assertCount( 2, $raw );
		$this->assertCount( 1, Subscriptions::all() );
	}

	public function test_an_entry_with_string_enabled_and_created_at_is_listed_and_repaired_on_save(): void {
		$first  = $this->make( 'A' )['subscription'];
		$entry  = $this->store->options['swh_webhook_subscriptions'][0];
		$stored = array_merge( $entry, array( 'enabled' => '0', 'created_at' => '1700000000' ) );
		$this->store->seed( 'swh_webhook_subscriptions', array( $stored ) );

		$listed = Subscriptions::all();
		$this->assertCount( 1, $listed );
		$this->assertFalse( $listed[0]['enabled'] );
		$this->assertSame( 1700000000, $listed[0]['created_at'] );

		Subscriptions::update( $first['id'], array( 'label' => 'B' ) );

		$raw = $this->store->options['swh_webhook_subscriptions'][0];
		$this->assertFalse( $raw['enabled'], 'The save writes the repaired types.' );
		$this->assertSame( 1700000000, $raw['created_at'] );
		$this->assertSame( 'B', $raw['label'] );
	}

	public function test_an_upper_case_id_is_lower_cased(): void {
		$first = $this->make( 'A' )['subscription'];
		$list  = $this->store->options['swh_webhook_subscriptions'];
		$this->store->seed( 'swh_webhook_subscriptions', array( array_merge( $list[0], array( 'id' => strtoupper( $first['id'] ) ) ) ) );

		$all = Subscriptions::all();

		$this->assertCount( 1, $all );
		$this->assertSame( $first['id'], $all[0]['id'] );
		$this->assertNotNull( Subscriptions::find( $first['id'] ) );
	}

	public function test_an_entry_that_cannot_be_coerced_is_still_kept_untouched(): void {
		$first   = $this->make( 'A' )['subscription'];
		$list    = $this->store->options['swh_webhook_subscriptions'];
		$damaged = array_merge( $list[0], array( 'id' => '33333333-3333-4333-8333-333333333333', 'enabled' => 'maybe', 'created_at' => 'soon' ) );
		$this->store->seed( 'swh_webhook_subscriptions', array( $damaged, $list[0] ) );

		Subscriptions::update( $first['id'], array( 'label' => 'B' ) );

		$raw = $this->store->options['swh_webhook_subscriptions'];
		$this->assertContains( $damaged, $raw );
		$this->assertCount( 1, Subscriptions::all() );
	}

	public function test_a_malformed_state_option_reads_as_defaults(): void {
		$id = $this->make()['subscription']['id'];
		$defaults = array( 'last_delivery_at' => 0, 'failures' => 0, 'auto_paused' => false, 'ever_delivered' => false, 'resumed_at' => 0, 'url_epoch' => 0 );

		foreach ( array( 'junk', 3, null, array( 'failures' => 'many', 'auto_paused' => 'yes' ) ) as $corrupt ) {
			$this->store->seed( 'swh_webhook_state_' . $id, $corrupt );
			$this->assertSame( $defaults, Subscriptions::state( $id ) );
		}
		$this->assertSame( $defaults, Subscriptions::state( 'not-an-id' ) );
	}

	// ---- Delete and late deliveries ----------------------------------------

	public function test_delete_removes_the_subscription_and_its_state(): void {
		$id = $this->make()['subscription']['id'];
		Subscriptions::record_failure( $id );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options );

		$this->assertTrue( Subscriptions::delete( $id ) );

		$this->assertNull( Subscriptions::find( $id ) );
		$this->assertArrayNotHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->assertFalse( Subscriptions::delete( $id ), 'Deleting twice reports false.' );
	}

	public function test_record_failure_after_delete_creates_no_option(): void {
		$id = $this->make()['subscription']['id'];
		Subscriptions::delete( $id );
		$this->store->calls = array();

		$paused = Subscriptions::record_failure( $id );
		Subscriptions::record_success( $id, false );
		Subscriptions::record_success( $id, true );

		$this->assertFalse( $paused );
		$this->assertArrayNotHasKey( 'swh_webhook_state_' . $id, $this->store->options );
		$this->assertSame( array(), $this->store->calls_to( 'update_option' ), 'No write at all for a deleted subscription.' );
		$this->assertSame( array(), $this->store->calls_to( 'cas_update' ) );
		$this->assertSame( array(), $this->store->calls_to( 'add_option' ) );
	}

	public function test_state_written_while_a_delete_races_is_cleaned_up(): void {
		$id = $this->make()['subscription']['id'];
		// The subscription disappears between the existence check and the write.
		$raced                      = false;
		$this->store->after_update = function ( string $key ) use ( &$raced ): void {
			if ( ! $raced && 0 === strpos( $key, 'swh_webhook_state_' ) ) {
				$raced                                             = true;
				$this->store->external_write( 'swh_webhook_subscriptions', array() );
			}
		};

		Subscriptions::record_failure( $id );

		$this->assertTrue( $raced );
		$this->assertArrayNotHasKey( 'swh_webhook_state_' . $id, $this->store->options, 'A state option must not outlive its subscription.' );
	}

	public function test_a_pause_is_not_reported_when_a_delete_landed_meanwhile(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$this->delete_during_state_write();

		$this->assertFalse( Subscriptions::record_failure( $id ), 'There is no subscription left to pause.' );
		$this->assertArrayNotHasKey( 'swh_webhook_state_' . $id, $this->store->options );
	}

	public function test_enabling_reports_failure_when_a_delete_landed_meanwhile(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$this->assertTrue( Subscriptions::record_failure( $id ) );
		$this->delete_during_state_write();

		$this->assertFalse( Subscriptions::update( $id, array( 'enabled' => true ) ) );
	}

	/** Another process deletes every subscription just after the next state write. */
	private function delete_during_state_write(): void {
		$this->store->after_update = function ( string $key ): void {
			if ( 0 === strpos( $key, 'swh_webhook_state_' ) ) {
				$this->store->external_write( 'swh_webhook_subscriptions', array() );
			}
		};
	}

	// ---- Running state and auto-pause --------------------------------------

	public function test_twentieth_consecutive_failure_auto_pauses(): void {
		$id = $this->make()['subscription']['id'];

		for ( $i = 1; $i <= 19; $i++ ) {
			$this->assertFalse( Subscriptions::record_failure( $id ), "failure $i must not pause" );
		}
		$this->assertTrue( Subscriptions::find( $id )['enabled'] ?? false );
		$this->assertFalse( Subscriptions::state( $id )['auto_paused'] );

		$this->assertTrue( Subscriptions::record_failure( $id ), 'The 20th failure pauses.' );

		$state = Subscriptions::state( $id );
		$this->assertTrue( $state['auto_paused'] );
		$this->assertSame( 20, $state['failures'] );
		$this->assertTrue( Subscriptions::find( $id )['enabled'] ?? false, 'The subscription itself is not rewritten by a delivery.' );
		$this->assertFalse( Subscriptions::is_active( $id ), 'A paused subscription is not active.' );
	}

	public function test_failures_while_paused_do_not_report_a_second_pause(): void {
		$id = $this->make()['subscription']['id'];
		for ( $i = 0; $i < 20; $i++ ) {
			Subscriptions::record_failure( $id );
		}

		$this->assertFalse( Subscriptions::record_failure( $id ) );
		$this->assertFalse( Subscriptions::record_failure( $id ) );
		$this->assertSame( 22, Subscriptions::state( $id )['failures'] );
	}

	public function test_pause_threshold_is_editable_and_clamped(): void {
		foreach ( array( array( '3', 3 ), array( 3, 3 ), array( 1, 1 ), array( 1000, 1000 ), array( 0, 1 ), array( -5, 1 ), array( 1001, 1000 ), array( 99999, 1000 ), array( 'abc', 20 ), array( '', 20 ), array( null, 20 ), array( array(), 20 ), array( true, 20 ) ) as $case ) {
			$this->store->seed( 'swh_webhook_pause_threshold', $case[0] );
			$this->assertSame( $case[1], Subscriptions::pause_threshold(), json_for_message( $case[0] ) );
		}
		$this->store->options = array();
		$this->store->cache   = array();
		$this->store->missing = array();
		$this->assertSame( 20, Subscriptions::pause_threshold() );
	}

	public function test_a_lower_threshold_pauses_sooner(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', '2' );

		$this->assertFalse( Subscriptions::record_failure( $id ) );
		$this->assertTrue( Subscriptions::record_failure( $id ) );
	}

	public function test_success_resets_failures(): void {
		$id = $this->make()['subscription']['id'];
		for ( $i = 0; $i < 5; $i++ ) {
			Subscriptions::record_failure( $id );
		}

		Subscriptions::record_success( $id, false );

		$state = Subscriptions::state( $id );
		$this->assertSame( 0, $state['failures'] );
		$this->assertTrue( $state['ever_delivered'] );
		$this->assertGreaterThan( 0, $state['last_delivery_at'] );
	}

	public function test_ping_success_marks_delivered_but_keeps_failures(): void {
		$id = $this->make()['subscription']['id'];
		for ( $i = 0; $i < 5; $i++ ) {
			Subscriptions::record_failure( $id );
		}

		Subscriptions::record_success( $id, true );

		$state = Subscriptions::state( $id );
		$this->assertSame( 5, $state['failures'], 'A test ping proves reachability, not that the failing deliveries recovered.' );
		$this->assertTrue( $state['ever_delivered'] );
	}

	public function test_success_does_not_unpause(): void {
		$id = $this->make()['subscription']['id'];
		for ( $i = 0; $i < 20; $i++ ) {
			Subscriptions::record_failure( $id );
		}

		Subscriptions::record_success( $id, false );

		$this->assertTrue( Subscriptions::state( $id )['auto_paused'], 'Only enabling the subscription clears the pause.' );
		$this->assertFalse( Subscriptions::is_active( $id ) );
	}

	public function test_a_disabled_subscription_is_not_auto_paused(): void {
		$id = $this->make( 'CRM', array( 'ticket.created' ), false )['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );

		$this->assertFalse( Subscriptions::record_failure( $id ) );
		$this->assertFalse( Subscriptions::state( $id )['auto_paused'] );
	}

	// ---- Deliveries never write the subscriptions option --------------------

	public function test_recording_results_never_writes_the_subscriptions_option(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 2 );
		$this->store->calls = array();

		Subscriptions::record_failure( $id );
		$paused = Subscriptions::record_failure( $id ); // Auto-pauses.
		Subscriptions::record_success( $id, false );
		Subscriptions::record_success( $id, true );
		Subscriptions::record_failure( $id );

		$this->assertTrue( $paused );
		$writes = array_merge( $this->store->calls_to( 'update_option' ), $this->store->calls_to( 'cas_update' ), $this->store->calls_to( 'cas_insert' ), $this->store->calls_to( 'add_option' ), $this->store->calls_to( 'delete_option' ) );
		$this->assertNotEmpty( $writes, 'The state was written, so this loop checks something.' );
		foreach ( $writes as $call ) {
			$this->assertSame( 'swh_webhook_state_' . $id, $call[1], 'A delivery may write only its state option.' );
		}
	}

	public function test_a_secret_regenerated_between_two_failures_survives_the_auto_pause(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 2 );
		$this->assertFalse( Subscriptions::record_failure( $id ) ); // Warms this process's cache.

		// Another process regenerates the secret; this one's cache still holds the old option.
		$stored            = $this->store->options['swh_webhook_subscriptions'];
		$stored[0]['secret'] = 'swhs_' . str_repeat( 'N', 40 );
		$this->store->external_write( 'swh_webhook_subscriptions', $stored );
		$this->assertSame( $made['secret'], $this->store->cache['swh_webhook_subscriptions'][0]['secret'], 'Setup: the cache is stale.' );

		$this->assertTrue( Subscriptions::record_failure( $id ), 'The second failure auto-pauses.' );

		$this->assertSame( 'swhs_' . str_repeat( 'N', 40 ), $this->store->options['swh_webhook_subscriptions'][0]['secret'], 'The revoked secret must not come back.' );
		$this->assertSame( $stored, $this->store->options['swh_webhook_subscriptions'] );
	}

	public function test_a_delivery_sees_a_subscription_deleted_by_another_process(): void {
		$id = $this->make()['subscription']['id'];
		Subscriptions::record_failure( $id ); // Warms the cache.
		$this->store->external_write( 'swh_webhook_subscriptions', array() );
		$this->store->calls = array();

		$this->assertFalse( Subscriptions::is_active( $id ), 'is_active() reads past the stale cache.' );
		$this->assertSame( array(), $this->store->calls_to( 'update_option' ) );
		$this->assertFalse( Subscriptions::record_failure( $id ), 'record_failure() reads past the stale cache too.' );
		Subscriptions::record_success( $id, false );
		$this->assertSame( array(), $this->store->calls_to( 'update_option' ), 'No write for a subscription another process deleted.' );
	}

	public function test_create_succeeds_when_the_option_row_holds_an_empty_string(): void {
		$this->store->seed( 'swh_webhook_subscriptions', '' );
		$made = $this->make();
		$this->assertSame( array( $made['subscription']['id'] ), array_column( Subscriptions::all(), 'id' ), 'The empty row is replaced, not mistaken for a missing one.' );
		$this->assertSame( array(), array_filter( $this->store->calls, fn( $c ) => 'cas_insert' === $c[0] ), 'An existing row is never INSERTed.' );
	}

	public function test_a_delivery_sees_a_subscription_created_after_it_cached_a_miss(): void {
		$other = '33333333-3333-4333-8333-333333333333';
		$this->assertFalse( Subscriptions::record_failure( $other ) ); // Caches the option as missing.
		$made = Subscriptions::create( 'CRM', self::URL, array( 'ticket.created' ), true );
		$id   = $made['subscription']['id'];
		// A second process, with its own stale "missing" note, would otherwise never see it.
		$this->store->missing['swh_webhook_subscriptions'] = true;
		unset( $this->store->cache['swh_webhook_subscriptions'] );

		$this->assertTrue( Subscriptions::is_active( $id ) );
	}

	public function test_is_active_is_true_only_for_an_enabled_unpaused_subscription(): void {
		$active   = $this->make( 'A' )['subscription']['id'];
		$disabled = $this->make( 'B', array( 'ticket.created' ), false )['subscription']['id'];
		$paused   = $this->make( 'C' )['subscription']['id'];
		$this->seed_state( $paused, array( 'last_delivery_at' => 0, 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => false ) );

		$this->assertTrue( Subscriptions::is_active( $active ) );
		$this->assertFalse( Subscriptions::is_active( $disabled ) );
		$this->assertFalse( Subscriptions::is_active( $paused ) );
		$this->assertTrue( Subscriptions::find( $paused )['enabled'] ?? false, 'Setup: an auto-pause leaves enabled true.' );
		$this->assertFalse( Subscriptions::is_active( '11111111-2222-4333-8444-555555555555' ) );
		$this->assertFalse( Subscriptions::is_active( 'nope' ) );
	}

	public function test_reenabling_an_auto_paused_subscription_resets_it_even_though_enabled_stays_true(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 9, 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => true ) );

		$this->assertTrue( Subscriptions::update( $id, array( 'enabled' => true ) ) );

		$this->assertSame( array( 'last_delivery_at' => 9, 'failures' => 0, 'auto_paused' => false, 'ever_delivered' => true, 'url_epoch' => 0 ), array_diff_key( Subscriptions::state( $id ), array( 'resumed_at' => 0 ) ) );
		$this->assertTrue( Subscriptions::is_active( $id ) );
	}

	public function test_an_ordinary_edit_does_not_reset_an_auto_paused_subscription(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 0, 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => false ) );

		Subscriptions::update( $id, array( 'label' => 'Renamed' ) );

		$this->assertTrue( Subscriptions::state( $id )['auto_paused'] );
		$this->assertSame( 20, Subscriptions::state( $id )['failures'] );
	}

	public function test_admin_writers_read_fresh_data_before_writing(): void {
		$a = $this->make( 'A' )['subscription']['id'];
		// Another process adds a subscription this process has not seen.
		$other = array_merge( $this->store->options['swh_webhook_subscriptions'][0], array( 'id' => '44444444-4444-4444-8444-444444444444', 'label' => 'Other' ) );
		$this->store->external_write( 'swh_webhook_subscriptions', array( $this->store->options['swh_webhook_subscriptions'][0], $other ) );

		Subscriptions::update( $a, array( 'label' => 'A2' ) );

		$labels = array_column( $this->store->options['swh_webhook_subscriptions'], 'label' );
		$this->assertSame( array( 'A2', 'Other' ), $labels, 'The other process\'s subscription must survive an edit.' );

		// Another process adds one more; create() and delete() must not drop it.
		$extra = array_merge( $this->store->options['swh_webhook_subscriptions'][0], array( 'id' => '55555555-5555-4555-8555-555555555555', 'label' => 'Extra' ) );
		$this->store->external_write( 'swh_webhook_subscriptions', array_merge( $this->store->options['swh_webhook_subscriptions'], array( $extra ) ) );
		$this->make( 'C' );
		$this->assertSame( array( 'A2', 'Other', 'Extra', 'C' ), array_column( $this->store->options['swh_webhook_subscriptions'], 'label' ) );

		$more = array_merge( $extra, array( 'id' => '66666666-6666-4666-8666-666666666666', 'label' => 'More' ) );
		$this->store->external_write( 'swh_webhook_subscriptions', array_merge( $this->store->options['swh_webhook_subscriptions'], array( $more ) ) );
		$this->assertTrue( Subscriptions::delete( $a ) );
		$this->assertSame( array( 'Other', 'Extra', 'C', 'More' ), array_column( $this->store->options['swh_webhook_subscriptions'], 'label' ) );
	}

	// ---- Failed saves are never reported as success --------------------------

	public function test_create_throws_save_failed_when_the_write_fails(): void {
		$this->store->writes_fail = true;

		try {
			Subscriptions::create( 'CRM', self::URL, array( 'ticket.created' ), true );
			$this->fail( 'create() returned a secret for a subscription that was never saved.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'save_failed', $e->getMessage() );
			$this->assertNotInstanceOf( \InvalidArgumentException::class, $e );
		}
		$this->assertSame( array(), Subscriptions::all() );
	}

	public function test_regenerate_secret_returns_empty_when_the_write_fails(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];
		$this->store->writes_fail = true;

		$this->assertSame( '', Subscriptions::regenerate_secret( $id ) );
		$this->assertSame( $made['secret'], Subscriptions::find( $id )['secret'] ?? null, 'The old secret is still the one in use.' );
	}

	public function test_update_returns_false_when_the_write_fails(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->writes_fail = true;

		$this->assertFalse( Subscriptions::update( $id, array( 'enabled' => false ) ) );
		$this->assertTrue( Subscriptions::is_active( $id ) );
		$this->assertFalse( Subscriptions::update( $id, array( 'label' => "Emoji \u{1F389}" ) ) );
		$this->assertSame( 'CRM', Subscriptions::find( $id )['label'] ?? null );
	}

	/** @return array<string, array{0: bool}> */
	public function marks(): array {
		return array( 'set' => array( true ), 'cleared' => array( false ) );
	}

	/** @dataProvider marks */
	public function test_slow_mark_keeps_an_auto_pause_stored_at_the_same_moment( bool $slow ): void {
		$id = $this->make()['subscription']['id'];
		Subscriptions::mark_slow( $id, ! $slow );
		$paused                    = array( 'last_delivery_at' => 9, 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => true );
		$this->store->before_write = function () use ( $id, $paused ): void {
			$this->store->before_write = null;
			$this->store->external_write( 'swh_webhook_state_' . $id, $paused );
		};

		Subscriptions::mark_slow( $id, $slow );

		$this->assertNull( $this->store->before_write, 'Setup: the other process ran.' );
		$this->assertSame( $slow ? array( $id ) : array(), Subscriptions::slow() );
		$this->assertFalse( Subscriptions::is_active( $id ) );
		$this->assertSame( $paused + array( 'resumed_at' => 0, 'url_epoch' => 0 ), Subscriptions::state( $id ) );
	}

	public function test_slow_mark_is_written_only_when_it_changes(): void {
		$id     = $this->make()['subscription']['id'];
		$writes = 0;
		$this->store->before_write = function () use ( &$writes ): void {
			++$writes;
		};

		Subscriptions::mark_slow( $id, false );
		$this->assertSame( 0, $writes );
		Subscriptions::mark_slow( $id, true );
		Subscriptions::mark_slow( $id, true );
		$this->assertSame( 1, $writes );
		$this->assertSame( 'no', $this->store->autoload[ 'swh_webhook_slow_' . $id ] );
	}

	/** @return array<string, array{0: mixed}> */
	public function not_slow(): array {
		return array( 'empty' => array( '' ), 'other text' => array( 'x' ), 'array' => array( array( '1' ) ) );
	}

	/**
	 * @dataProvider not_slow
	 * @param mixed $value Stored mark.
	 */
	public function test_damaged_slow_mark_means_not_slow( $value ): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_slow_' . $id, $value );

		$this->assertSame( array(), Subscriptions::slow() );
	}

	public function test_slow_mark_goes_with_its_subscription(): void {
		$id = $this->make()['subscription']['id'];
		Subscriptions::mark_slow( $id, true );
		$this->assertArrayHasKey( 'swh_webhook_slow_' . $id, $this->store->options );
		Subscriptions::delete( $id );
		$this->assertArrayNotHasKey( 'swh_webhook_slow_' . $id, $this->store->options );

		Subscriptions::mark_slow( $id, true );
		$this->assertArrayNotHasKey( 'swh_webhook_slow_' . $id, $this->store->options, 'Deleted while its last attempt was running.' );
	}

	public function test_update_stays_disabled_when_its_save_failed(): void {
		$id = $this->make( 'CRM', array( 'ticket.created' ), false )['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 0, 'failures' => 9, 'auto_paused' => false, 'ever_delivered' => false ) );
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';

		$this->assertFalse( Subscriptions::update( $id, array( 'enabled' => true ) ) );

		$this->assertFalse( Subscriptions::is_active( $id ) );
	}

	public function test_update_does_not_enable_when_the_reset_cannot_be_stored(): void {
		$id = $this->make( 'CRM', array( 'ticket.created' ), false )['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 0, 'failures' => 9, 'auto_paused' => false, 'ever_delivered' => false ) );
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_state_';

		$this->assertFalse( Subscriptions::update( $id, array( 'enabled' => true ) ) );
		$this->assertFalse( Subscriptions::is_active( $id ), 'False must mean that it is not active.' );
	}

	/** @dataProvider stored_enabled */
	public function test_update_returns_false_when_the_auto_pause_cannot_be_read( bool $enabled ): void {
		$id = $this->make( 'CRM', array( 'ticket.created' ), $enabled )['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 0, 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => false ) );
		$this->store->read_fails_prefix = 'swh_webhook_state_';

		$this->assertFalse( Subscriptions::update( $id, array( 'enabled' => true ) ) );

		$this->store->read_fails_prefix = null;
		$this->assertFalse( Subscriptions::is_active( $id ), 'Still paused, and the caller was told.' );
	}

	/** @return array<string, array{0: bool}> */
	public function stored_enabled(): array {
		return array( 'enabled' => array( true ), 'disabled' => array( false ) );
	}

	public function test_update_returns_false_when_the_reset_cannot_be_stored(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state( $id, array( 'last_delivery_at' => 0, 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => false ) );
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_state_';

		$this->assertFalse( Subscriptions::update( $id, array( 'enabled' => true ) ) );
		$this->assertFalse( Subscriptions::is_active( $id ), 'Still paused, and the caller was told.' );
	}

	public function test_delete_returns_false_and_keeps_state_when_the_write_fails(): void {
		$id = $this->make()['subscription']['id'];
		Subscriptions::record_failure( $id );
		$this->store->writes_fail = true;

		$this->assertFalse( Subscriptions::delete( $id ) );

		$this->assertNotNull( Subscriptions::find( $id ) );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options, 'State stays while the subscription exists.' );
	}

	public function test_record_failure_reports_a_pause_only_when_it_was_stored(): void {
		$id = $this->make()['subscription']['id'];
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$this->store->writes_fail = true;

		$this->assertFalse( Subscriptions::record_failure( $id ) );
		$this->assertTrue( Subscriptions::is_active( $id ) );

		$this->store->writes_fail = false;
		$this->assertTrue( Subscriptions::record_failure( $id ), 'Once the write works the pause is reported, exactly once.' );
		$this->assertFalse( Subscriptions::record_failure( $id ) );
	}

	public function test_unchanged_values_still_count_as_saved(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];

		// update_option() returns false for an unchanged value; that is not a failure.
		$this->assertTrue( Subscriptions::update( $id, array( 'label' => 'CRM', 'enabled' => true ) ) );
		$this->assertTrue( Subscriptions::update( $id, array() ) );
		$this->assertNotSame( '', Subscriptions::regenerate_secret( $id ) );
		$this->seed_state( $id, array( 'last_delivery_at' => 0, 'failures' => 0, 'auto_paused' => false, 'ever_delivered' => false ) );
		$this->assertTrue( Subscriptions::update( $id, array( 'enabled' => true ) ) );
	}

	// ---- Concurrent edits are not undone ------------------------------------

	public function test_update_does_not_put_back_a_regenerated_secret(): void {
		$made = $this->make();
		$id   = $made['subscription']['id'];
		$new  = 'swhs_' . str_repeat( 'R', 40 );
		$reads = 0;
		// The second read of the list (the one right before the write) sees another process's regeneration.
		$this->store->before_get = function ( string $key ) use ( &$reads, $new ): void {
			if ( 'swh_webhook_subscriptions' === $key && 2 === ++$reads ) {
				$list              = $this->store->options['swh_webhook_subscriptions'];
				$list[0]['secret'] = $new;
				$this->store->external_write( 'swh_webhook_subscriptions', $list );
			}
		};

		$this->assertTrue( Subscriptions::update( $id, array( 'label' => 'Renamed' ) ) );

		$stored = $this->store->options['swh_webhook_subscriptions'][0];
		$this->assertSame( 'Renamed', $stored['label'] );
		$this->assertSame( $new, $stored['secret'], 'Only the changed field is written; the concurrent regeneration survives.' );
	}

	public function test_regenerate_secret_does_not_undo_a_concurrent_edit(): void {
		$id    = $this->make()['subscription']['id'];
		$reads = 0;
		$this->store->before_get = function ( string $key ) use ( &$reads ): void {
			if ( 'swh_webhook_subscriptions' === $key && 2 === ++$reads ) {
				$list              = $this->store->options['swh_webhook_subscriptions'];
				$list[0]['label']  = 'Edited elsewhere';
				$list[0]['enabled'] = false;
				$this->store->external_write( 'swh_webhook_subscriptions', $list );
			}
		};

		$secret = Subscriptions::regenerate_secret( $id );

		$stored = $this->store->options['swh_webhook_subscriptions'][0];
		$this->assertSame( $secret, $stored['secret'] );
		$this->assertSame( 'Edited elsewhere', $stored['label'] );
		$this->assertFalse( $stored['enabled'] );
	}

	// ---- Compare-and-set: a write never undoes a concurrent one (#587, #623) ---

	/**
	 * Run `$writer` once, inside the next write to an option whose name starts with `$prefix`:
	 * after this process's last read, before its change reaches the database.
	 */
	private function race( string $prefix, callable $writer ): void {
		$fired                     = false;
		$this->store->before_write = function ( string $key ) use ( &$fired, $prefix, $writer ): void {
			if ( ! $fired && 0 === strpos( $key, $prefix ) ) {
				$fired = true;
				$writer();
			}
		};
	}

	/** @return array<string, mixed> A well-formed stored entry, as another request would have saved it. */
	private function entry( string $label ): array {
		return array(
			'id'         => Subscriptions::new_uuid(),
			'label'      => $label,
			'target_url' => self::URL,
			'secret'     => 'swhs_' . str_repeat( 'b', 40 ),
			'events'     => array( 'ticket.created' ),
			'enabled'    => true,
			'created_at' => 1700000000,
		);
	}

	/** @return list<string> Labels of the stored subscriptions. */
	private function stored_labels(): array {
		return array_column( Subscriptions::all( true ), 'label' );
	}

	public function test_a_secret_regenerated_during_a_label_save_survives(): void {
		$id = $this->make( 'Old' )['subscription']['id'];
		$new_secret = 'swhs_' . str_repeat( 'c', 40 );
		$this->race(
			'swh_webhook_subscriptions',
			function () use ( $new_secret ): void {
				$all                = $this->store->options['swh_webhook_subscriptions'];
				$all[0]['secret']   = $new_secret;
				$this->store->external_write( 'swh_webhook_subscriptions', $all );
			}
		);

		$this->assertTrue( Subscriptions::update( $id, array( 'label' => 'Renamed' ) ) );

		$stored = Subscriptions::find( $id, true );
		$this->assertSame( 'Renamed', $stored['label'] ?? null );
		$this->assertSame( $new_secret, $stored['secret'] ?? null, 'The label save must not put the old secret back.' );
	}

	public function test_two_creates_at_once_keep_both(): void {
		$this->make( 'First' );
		$other = $this->entry( 'Other' );
		$this->race(
			'swh_webhook_subscriptions',
			function () use ( $other ): void {
				$all   = $this->store->options['swh_webhook_subscriptions'];
				$all[] = $other;
				$this->store->external_write( 'swh_webhook_subscriptions', $all );
			}
		);

		$this->make( 'Mine' );

		$this->assertSame( array( 'First', 'Other', 'Mine' ), $this->stored_labels() );
	}

	public function test_two_creates_at_once_on_a_missing_list_keep_both(): void {
		$other = $this->entry( 'Other' );
		$this->race(
			'swh_webhook_subscriptions',
			function () use ( $other ): void {
				$this->store->external_write( 'swh_webhook_subscriptions', array( $other ) );
			}
		);

		$this->make( 'Mine' );

		$this->assertSame( array( 'Other', 'Mine' ), $this->stored_labels() );
		$this->assertSame( array(), $this->store->calls_to( 'add_option' ), 'Core add_option() overwrites a row that appears meanwhile; it is not used.' );
		$this->assertCount( 1, $this->store->calls_to( 'cas_update' ), 'The lost insert is retried as an UPDATE on the fresh list.' );
	}

	public function test_two_first_failures_at_once_on_a_missing_state_option_count_two(): void {
		$id = $this->make()['subscription']['id'];
		$this->race(
			'swh_webhook_state_',
			function () use ( $id ): void {
				Subscriptions::record_failure( $id );
			}
		);

		Subscriptions::record_failure( $id );

		$this->assertSame( 2, Subscriptions::state( $id )['failures'], 'The second creator must not overwrite the first.' );
		$this->assertSame( 'no', $this->store->autoload[ 'swh_webhook_state_' . $id ] ?? null );
	}

	public function test_a_database_error_on_the_insert_is_final(): void {
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';
		$this->store->calls       = array();

		$this->assertFalse( Subscriptions::mutate( fn( array $raw ): array => array( $this->entry( 'X' ) ) ) );

		$this->assertCount( 1, $this->store->calls_to( 'cas_insert' ), 'An error is not a lost race: no retry.' );
		$this->assertArrayNotHasKey( 'swh_webhook_subscriptions', $this->store->options );
	}

	public function test_a_won_insert_drops_alloptions_only_when_it_holds_the_option(): void {
		Subscriptions::mutate( fn( array $raw ): array => array( $this->entry( 'X' ) ) );

		$this->assertSame( array(), array_filter( $this->store->calls_to( 'wp_cache_delete' ), fn( $c ) => 'alloptions' === $c[1] ), 'Not in alloptions: leave that bundle alone.' );
	}

	public function test_a_ping_success_does_not_clear_an_auto_pause_written_meanwhile(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state( $id, array( 'failures' => 5, 'last_delivery_at' => 0, 'auto_paused' => false, 'ever_delivered' => false ) );
		$this->race(
			'swh_webhook_state_',
			function () use ( $id ): void {
				$this->store->external_write( 'swh_webhook_state_' . $id, array( 'failures' => 20, 'auto_paused' => true, 'ever_delivered' => false, 'last_delivery_at' => 0 ) );
			}
		);

		Subscriptions::record_success( $id, true );

		$state = Subscriptions::state( $id );
		$this->assertTrue( $state['auto_paused'], 'A ping only proves the receiver answers; it must not undo the pause.' );
		$this->assertSame( 20, $state['failures'] );
		$this->assertTrue( $state['ever_delivered'] );
	}

	public function test_two_failures_at_once_count_two(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state( $id, array( 'failures' => 3, 'last_delivery_at' => 0, 'auto_paused' => false, 'ever_delivered' => false ) );
		$this->race(
			'swh_webhook_state_',
			function () use ( $id ): void {
				Subscriptions::record_failure( $id );
			}
		);

		Subscriptions::record_failure( $id );

		$this->assertSame( 5, Subscriptions::state( $id )['failures'] );
	}

	public function test_a_resume_and_a_failure_at_once_keep_both_effects(): void {
		$id = $this->make()['subscription']['id'];
		$this->seed_state( $id, array( 'failures' => 19, 'last_delivery_at' => 0, 'auto_paused' => false, 'ever_delivered' => false ) );
		// An admin resumes, which clears the count, while a failure is being recorded.
		$this->race(
			'swh_webhook_state_',
			function () use ( $id ): void {
				$this->store->external_write( 'swh_webhook_state_' . $id, array( 'failures' => 0, 'auto_paused' => false, 'ever_delivered' => false, 'last_delivery_at' => 0 ) );
			}
		);

		$paused = Subscriptions::record_failure( $id );

		$state = Subscriptions::state( $id );
		$this->assertSame( 1, $state['failures'], 'The failure counts on top of the resume, not on the stale 19.' );
		$this->assertFalse( $state['auto_paused'] );
		$this->assertFalse( $paused, 'No pause: the count of 20 was never reached.' );
	}

	public function test_five_lost_tries_report_failure_without_writing(): void {
		$id    = $this->make( 'Old' )['subscription']['id'];
		$round = 0;
		$this->store->before_write = function ( string $key ) use ( &$round ): void {
			if ( 'swh_webhook_subscriptions' === $key ) {
				$all              = $this->store->options[ $key ];
				$all[0]['label']  = 'Theirs' . ( ++$round );
				$this->store->external_write( $key, $all );
			}
		};
		$this->store->calls = array();

		$this->assertFalse( Subscriptions::update( $id, array( 'label' => 'Mine' ) ), 'Never reported as saved.' );

		$this->assertCount( 5, $this->store->calls_to( 'cas_update' ), 'Five tries, no more.' );
		$this->assertSame( array( 'Theirs5' ), $this->stored_labels(), 'Nothing of ours was written.' );
	}

	public function test_a_create_that_loses_every_try_throws_save_failed(): void {
		$this->make( 'First' );
		$round                     = 0;
		$this->store->before_write = function ( string $key ) use ( &$round ): void {
			if ( 'swh_webhook_subscriptions' === $key ) {
				$all              = $this->store->options[ $key ];
				$all[0]['label']  = 'Theirs' . ( ++$round );
				$this->store->external_write( $key, $all );
			}
		};

		try {
			$this->make( 'Mine' );
			$this->fail( 'A create that was never stored must not look like success.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'save_failed', $e->getMessage() );
		}
		$this->assertSame( array( 'Theirs5' ), $this->stored_labels() );
	}

	public function test_a_database_error_on_the_write_is_not_retried_as_a_lost_race(): void {
		$id                       = $this->make( 'Old' )['subscription']['id'];
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_subscriptions';
		$this->store->calls       = array();

		$this->assertFalse( Subscriptions::update( $id, array( 'label' => 'New' ) ) );

		$this->assertCount( 1, $this->store->calls_to( 'cas_update' ), 'An error is final; a lost race is retried.' );
		$this->assertSame( array( 'Old' ), $this->stored_labels() );
	}

	public function test_a_database_error_on_the_read_writes_nothing(): void {
		$id                              = $this->make( 'Old' )['subscription']['id'];
		$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
		$this->store->calls              = array();

		$called = false;
		$this->assertFalse(
			Subscriptions::mutate(
				function ( array $raw ) use ( &$called ): array {
					$called = true;
					return $raw;
				}
			)
		);

		$this->assertFalse( $called, 'The change is never computed from a value that could not be read.' );
		$this->assertSame( array(), $this->store->calls_to( 'cas_update' ) );
		$this->store->read_fails_prefix = null;
		$this->assertSame( array( 'Old' ), $this->stored_labels(), 'The stored entry is unchanged.' );
		$this->assertSame( 'Old', Subscriptions::find( $id, true )['label'] ?? null );
	}

	public function test_a_change_that_changes_nothing_sends_no_write_and_succeeds(): void {
		$this->make( 'Old' );
		$this->store->calls = array();

		$this->assertTrue( Subscriptions::mutate( fn( array $raw ): array => $raw ), 'MySQL reports 0 rows for it; that is not a lost race.' );
		$this->assertTrue( Subscriptions::mutate( fn( array $raw ): ?array => null ) );

		$this->assertSame( array(), $this->store->calls_to( 'cas_update' ) );
	}

	public function test_a_write_drops_the_cached_copy_so_the_next_read_sees_it(): void {
		$id = $this->make( 'Old' )['subscription']['id'];
		Subscriptions::all(); // Fills the cache.
		$this->assertArrayHasKey( 'swh_webhook_subscriptions', $this->store->cache );

		$this->assertTrue( Subscriptions::update( $id, array( 'label' => 'New' ) ) );

		$this->assertArrayNotHasKey( 'swh_webhook_subscriptions', $this->store->cache );
		$this->assertSame( 'New', Subscriptions::all()[0]['label'] );
	}

	public function test_mutate_state_returns_the_stored_state_and_refuses_a_bad_id(): void {
		$id = $this->make()['subscription']['id'];

		$stored = Subscriptions::mutate_state( $id, fn( array $raw ): array => array_merge( $raw, array( 'failures' => 2 ) ) );

		$this->assertSame( 2, $stored['failures'] ?? null );
		$this->assertSame( 2, Subscriptions::state( $id )['failures'] );
		$this->assertNull( Subscriptions::mutate_state( 'not-a-uuid', fn( array $raw ): array => $raw ) );
	}

	public function test_compare_and_set_only_accepts_the_fake_statement_shape_it_models(): void {
		$this->expectException( \LogicException::class );

		$GLOBALS['wpdb']->query( 'UPDATE wp_options SET option_value = 1' );
	}

	public function test_the_compare_and_set_update_uses_cast_as_binary_not_the_binary_operator(): void {
		$id = $this->make()['subscription']['id'];
		Subscriptions::regenerate_secret( $id ); // The list exists now, so this save is an UPDATE.

		$updates = array_values( array_filter( $GLOBALS['wpdb']->queries, static fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE' ) ) );

		$this->assertNotEmpty( $updates, 'A save issues the compare-and-set UPDATE.' );
		foreach ( $updates as $sql ) {
			$this->assertStringContainsString( 'CAST( option_value AS BINARY ) = CAST( ', $sql );
			$this->assertDoesNotMatchRegularExpression( '/\bBINARY option_value\b/', $sql, 'The BINARY operator is deprecated (MySQL warning 1287).' );
		}
	}

	// ---- Pattern anchors, notoptions, purge -------------------------------

	public function test_ids_and_secrets_with_a_trailing_newline_are_not_valid(): void {
		$uuid = '6f1c2b9e-3a4d-4e5f-8a7b-9c0d1e2f3a4b';
		$this->assertTrue( Subscriptions::is_uuid( $uuid ) );
		$this->assertFalse( Subscriptions::is_uuid( $uuid . "\n" ) );

		$id = $this->make()['subscription']['id'];
		$list = $this->store->options['swh_webhook_subscriptions'];
		$list[0]['secret'] .= "\n";
		$this->store->seed( 'swh_webhook_subscriptions', $list );
		$this->assertSame( array(), Subscriptions::all(), 'A secret with a trailing newline is malformed.' );
		$this->assertNull( Subscriptions::find( $id ) );
	}

	public function test_a_fresh_read_removes_only_its_own_notoptions_entry(): void {
		$this->store->missing = array( 'swh_webhook_subscriptions' => true, 'some_other_option' => true );
		$this->store->seed( 'swh_webhook_subscriptions', array() );
		$this->store->missing = array( 'swh_webhook_subscriptions' => true, 'some_other_option' => true );

		Subscriptions::is_active( '11111111-2222-4333-8444-555555555555' );

		$this->assertArrayHasKey( 'some_other_option', $this->store->missing, 'The shared notoptions cache is not wiped.' );
	}

	public function test_purge_all_removes_orphaned_state_and_its_cached_copy(): void {
		$orphan = '99999999-9999-4999-8999-999999999999';
		$this->store->seed( 'swh_webhook_state_' . $orphan, array( 'last_delivery_at' => 0, 'failures' => 3, 'auto_paused' => false, 'ever_delivered' => false ) );
		$this->assertSame( 3, Subscriptions::state( $orphan )['failures'], 'Setup: the orphan is cached.' );

		Subscriptions::purge_all();

		$this->assertArrayNotHasKey( 'swh_webhook_state_' . $orphan, $this->store->options );
		$this->assertSame( 0, Subscriptions::state( $orphan )['failures'], 'No cached copy survives.' );
	}

	// ---- Uninstall / reset -------------------------------------------------

	public function test_purge_all_removes_every_webhook_option(): void {
		$a = $this->make( 'A' )['subscription']['id'];
		$b = $this->make( 'B' )['subscription']['id'];
		Subscriptions::record_failure( $a );
		Subscriptions::record_success( $b, false );
		Subscriptions::mark_slow( $a, true );
		$this->store->seed( 'swh_webhook_slow_99999999-9999-4999-8999-999999999999', '1' );
		$this->store->seed( 'swh_webhook_pause_threshold', 5 );
		$this->store->seed( 'swh_unrelated', 'keep' );
		// Differs from the prefixes only where they have an underscore: an unescaped LIKE would match it.
		$this->store->seed( 'swhXwebhookXstateXexample', 'keep' );
		$this->store->seed( 'swhXwebhookXslowXexample', 'keep' );

		Subscriptions::purge_all();

		$left = array_keys( $this->store->options );
		$this->assertSame( array( 'swh_unrelated', 'swhXwebhookXstateXexample', 'swhXwebhookXslowXexample' ), $left );
	}

	public function test_purge_all_returns_false_while_an_option_is_left(): void {
		$id = $this->make( 'A' )['subscription']['id'];
		Subscriptions::record_failure( $id );
		$this->store->deletes_fail_prefix = 'swh_webhook_state_';

		$this->assertFalse( Subscriptions::purge_all(), 'A state option survived, so the secrets-bearing data is not all gone.' );
		$this->assertArrayHasKey( 'swh_webhook_state_' . $id, $this->store->options );

		$this->store->deletes_fail_prefix = null;
		$this->assertTrue( Subscriptions::purge_all() );
		$this->assertSame( array(), array_keys( $this->store->options ) );
	}

	public function test_purge_all_returns_false_when_the_subscription_list_is_left(): void {
		$this->make( 'A' );
		$this->store->deletes_fail_prefix = 'swh_webhook_subscriptions';

		$this->assertFalse( Subscriptions::purge_all() );
	}

	public function test_purge_all_returns_false_when_the_name_query_fails(): void {
		$this->make( 'A' );
		$GLOBALS['wpdb']->fails = fn( string $sql ) => str_starts_with( $sql, 'SELECT option_name' );

		$this->assertFalse( Subscriptions::purge_all() );
	}

	public function test_purge_all_returns_false_when_the_final_count_fails(): void {
		$GLOBALS['wpdb']->fails = fn( string $sql ) => str_starts_with( $sql, 'SELECT COUNT' );

		$this->assertFalse( Subscriptions::purge_all(), 'An unread count proves nothing.' );
	}
}

/** JSON for assertion messages; never fatals. @param mixed $v */
function json_for_message( $v ): string {
	return (string) json_encode( $v, JSON_PARTIAL_OUTPUT_ON_ERROR );
}
