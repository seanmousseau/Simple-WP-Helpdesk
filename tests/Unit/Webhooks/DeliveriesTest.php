<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\WebhookQueueHarness;
use SWH\Webhooks\Deliveries;
use SWH\Webhooks\Payload;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/WebhookQueueHarness.php';

/**
 * Webhook delivery storage (#373).
 *
 * The plugin's SQL runs for real against SQLite; MySQL behaviour was proven
 * separately.
 *
 * @covers \SWH\Webhooks\Deliveries
 */
final class DeliveriesTest extends TestCase {
	use WebhookQueueHarness;

	/** @var array<string, mixed> */
	private array $sub;

	protected function setUp(): void {
		$this->boot_queue();
		$this->add_ticket();
		$this->sub = $this->subscribe();
	}

	protected function tearDown(): void {
		$this->shut_down_queue();
	}

	private function enqueue( string $event = 'ticket.created', int $ticket_id = 42, ?array $sub = null ): int {
		return Deliveries::enqueue( $sub ?? $this->sub, $event, $ticket_id, 1700000000, array( 'id' => $ticket_id ) );
	}

	/** A finished or queued delivery written directly, for tests that need many. */
	private function seed_delivery( string $status, string $subscription_id, string $modified = '2026-12-01 00:00:00' ): int {
		$id = $this->db->seed( 'wp_posts', array( 'post_type' => Deliveries::POST_TYPE, 'post_status' => $status, 'post_parent' => 42, 'post_content' => base64_encode( '{}' ), 'post_modified_gmt' => $modified ) );
		foreach ( array( '_swh_webhook_subscription_id' => $subscription_id, '_swh_webhook_event' => 'ticket.created', '_swh_webhook_delivery_id' => Subscriptions::new_uuid(), '_swh_webhook_attempts' => '1', '_swh_webhook_next_attempt_at' => '1' ) as $key => $value ) {
			$this->write_meta( $id, $key, $value );
		}
		return $id;
	}

	private function meta( int $id, string $name ): ?string {
		return $this->read_meta( $id )[ '_swh_webhook_' . $name ][0] ?? null;
	}

	// ---- Registration -------------------------------------------------------

	public function test_post_type_name_fits_wordpress_limit(): void {
		$this->assertSame( 'swh_webhook_delivery', Deliveries::POST_TYPE );
		$this->assertLessThanOrEqual( 20, strlen( Deliveries::POST_TYPE ) );
		foreach ( array( Deliveries::QUEUED, Deliveries::SENDING, Deliveries::DELIVERED, Deliveries::FAILED ) as $status ) {
			$this->assertLessThanOrEqual( 20, strlen( $status ) );
		}
	}

	public function test_type_and_statuses_are_registered_private(): void {
		$types    = array();
		$statuses = array();
		WP_Mock::tearDown();
		WP_Mock::setUp();
		WP_Mock::userFunction( 'register_post_type', array( 'return' => function ( $name, $args ) use ( &$types ) {
			$types[ $name ] = $args;
		} ) );
		WP_Mock::userFunction( 'register_post_status', array( 'return' => function ( $name, $args ) use ( &$statuses ) {
			$statuses[ $name ] = $args;
		} ) );

		Deliveries::register();

		$this->assertSame( array( 'swh_webhook_delivery' ), array_keys( $types ) );
		$args = $types['swh_webhook_delivery'];
		foreach ( array( 'public', 'publicly_queryable', 'show_ui', 'show_in_menu', 'show_in_nav_menus', 'show_in_admin_bar', 'show_in_rest', 'can_export', 'supports', 'rewrite', 'query_var', 'has_archive', 'delete_with_user' ) as $off ) {
			$this->assertFalse( $args[ $off ], $off );
		}
		$this->assertTrue( $args['exclude_from_search'] );
		$this->assertSame( 'swh_webhook_delivery', $args['capability_type'], 'No role may edit a delivery through a generic post screen or API.' );
		$this->assertSame( array( 'swh_queued', 'swh_sending', 'swh_delivered', 'swh_failed' ), array_keys( $statuses ) );
		foreach ( $statuses as $status ) {
			$this->assertFalse( $status['public'] );
			$this->assertTrue( $status['internal'] );
			$this->assertTrue( $status['exclude_from_search'] );
			$this->assertFalse( $status['show_in_admin_all_list'] );
			$this->assertFalse( $status['show_in_admin_status_list'] );
		}
	}

	// ---- Storing ------------------------------------------------------------

	public function test_stored_body_is_byte_identical_after_reload(): void {
		$data = array(
			'id'      => 42,
			'subject' => '<b>"C:\\\\tmp"</b> \'q\' \\" 🎉 &amp; <script>x</script>',
			'long'    => str_repeat( '\\"é🎉', 20000 ),
		);

		$id  = Deliveries::enqueue( $this->sub, 'ticket.status_changed', 42, 1700000000, $data, array( 'status' => array( 'from' => 'Open', 'to' => 'Closed' ) ) );
		$got = Deliveries::get( $id );

		$this->assertNotNull( $got );
		$expected = Payload::build( 'ticket.status_changed', $got['delivery_id'], 1700000000, $data, array( 'status' => array( 'from' => 'Open', 'to' => 'Closed' ) ) );
		$this->assertGreaterThan( 65536, strlen( $expected ) );
		$this->assertTrue( $expected === $got['body'], 'The stored body must come back byte for byte.' );
	}

	public function test_enqueue_stores_a_complete_queued_delivery(): void {
		$before = time();
		$id     = $this->enqueue( 'ticket.assigned' );
		$got    = Deliveries::get( $id );

		$this->assertNotNull( $got );
		$this->assertSame(
			array( 'subscription_id', 'event', 'delivery_id', 'body', 'attempts', 'next_attempt_at', 'code', 'duration_ms', 'error', 'status', 'ticket_id', 'created_at' ),
			array_keys( $got )
		);
		$this->assertSame( $this->sub['id'], $got['subscription_id'] );
		$this->assertSame( 'ticket.assigned', $got['event'] );
		$this->assertTrue( Subscriptions::is_uuid( $got['delivery_id'] ) );
		$this->assertSame( $got['delivery_id'], json_decode( $got['body'], true )['delivery_id'] );
		$this->assertSame( array( 0, 0, 0, '', 'swh_queued', 42 ), array( $got['attempts'], $got['code'], $got['duration_ms'], $got['error'], $got['status'], $got['ticket_id'] ) );
		$this->assertGreaterThanOrEqual( $before, $got['next_attempt_at'] );
		$this->assertLessThanOrEqual( time(), $got['next_attempt_at'] );
		$this->assertGreaterThanOrEqual( $before, $got['created_at'] );
	}

	public function test_secret_is_never_stored_in_a_delivery(): void {
		$this->enqueue();

		$dump = json_encode( array( $this->rows(), $this->db->pdo->query( 'SELECT * FROM wp_postmeta' )->fetchAll() ) );
		$this->assertStringNotContainsString( $this->sub['secret'], (string) $dump );
		$this->assertStringNotContainsString( $this->sub['secret'], (string) base64_decode( $this->rows()[0]['post_content'], true ) );
	}

	public function test_delivery_cannot_be_claimed_before_it_is_complete(): void {
		// Another process tries to take every queued delivery each time this one touches the database.
		$stolen                  = array();
		$required                = array( 'subscription_id', 'event', 'delivery_id', 'attempts', 'next_attempt_at', 'code', 'duration_ms', 'error' );
		$this->db->before_query = function () use ( &$stolen, $required ): void {
			foreach ( $this->rows() as $row ) {
				if ( 'swh_queued' !== $row['post_status'] ) {
					continue;
				}
				// Every field that controls claiming, retrying or showing the row must be there already.
				$missing = array_filter( $required, fn( $name ) => null === $this->meta( (int) $row['ID'], $name ) );
				if ( array() !== $missing ) {
					$stolen[] = $row['ID'] . ' lacks ' . implode( ', ', $missing );
				}
			}
		};
		$this->insert_filter = function ( array $args ): array {
			$this->assertSame( 'swh_sending', $args['post_status'], 'Post meta is written after the row, so the row must not be queued yet.' );
			return $args;
		};

		$id = $this->enqueue();

		$this->assertSame( array(), $stolen );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
	}

	/** @return array<string, array{0: mixed}> */
	public function refusals(): array {
		return array( 'zero' => array( 0 ), 'error' => array( new \WP_Error( 'db_insert_error', 'no' ) ) );
	}

	/**
	 * @dataProvider refusals
	 * @param mixed $result
	 */
	public function test_refused_insert_throws_and_leaves_nothing( $result ): void {
		$this->insert_filter = fn() => $result;

		try {
			$this->enqueue();
			$this->fail( 'A refused insert must not look like success.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'save_failed', $e->getMessage() );
		}
		$this->assertSame( array(), $this->rows() );
	}

	public function test_row_altered_by_another_plugin_is_repaired(): void {
		$this->insert_filter = fn( array $args ) => array_merge( $args, array( 'post_content' => $args['post_content'] . '<p>ad</p>', 'post_status' => 'publish', 'post_type' => 'post', 'post_parent' => 0 ) );

		$id  = $this->enqueue();
		$got = Deliveries::get( $id );

		$this->assertNotNull( $got );
		$this->assertSame( 'swh_queued', $got['status'] );
		$this->assertSame( 42, $got['ticket_id'] );
		$this->assertSame( Payload::build( 'ticket.created', $got['delivery_id'], 1700000000, array( 'id' => 42 ) ), $got['body'] );
	}

	public function test_row_that_lost_its_meta_is_removed_and_reported(): void {
		$this->insert_filter = function ( array $args ): array {
			unset( $args['meta_input'] );
			return $args;
		};

		try {
			$this->enqueue();
			$this->fail( 'Expected save_failed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'save_failed', $e->getMessage() );
		}
		$this->assertSame( array(), $this->rows() );
	}

	public function test_delivery_for_a_ticket_deleted_meanwhile_is_removed(): void {
		$this->insert_filter = function ( array $args ): array {
			$this->db->pdo->exec( 'DELETE FROM wp_posts WHERE ID = 42' );
			return $args;
		};

		$this->assertSame( 0, $this->enqueue() );
		$this->assertSame( array(), $this->rows() );
		$this->assertSame( 0, (int) $this->db->pdo->query( "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key LIKE '_swh_webhook_%'" )->fetchColumn() );
	}

	public function test_delivery_without_a_ticket_can_be_stored(): void {
		$id = Deliveries::enqueue( $this->sub, 'ping', 0, 1700000000, array() );

		$this->assertSame( 0, Deliveries::get( $id )['ticket_id'] ?? null );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
	}

	// ---- Limit --------------------------------------------------------------

	public function test_queue_full_records_failure_and_fires_hook(): void {
		for ( $i = 0; $i < 999; $i++ ) {
			$this->seed_delivery( 'swh_queued', $this->sub['id'] );
		}
		$this->seed_delivery( 'swh_failed', $this->sub['id'] );
		$last = $this->enqueue();
		$this->assertSame( 'swh_queued', $this->status_of( $last ), 'The 1,000th still fits.' );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );

		$id  = $this->enqueue( 'ticket.closed' );
		$got = Deliveries::get( $id );

		$this->assertSame( 'swh_failed', $got['status'] ?? null );
		$this->assertSame( 'queue_full', $got['error'] ?? null );
		$this->assertSame( array( array( $got['delivery_id'], $this->sub['id'], 'ticket.closed', 'queue_full' ) ), $this->bus->calls_to( 'swh_webhook_failed' ) );
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['failures'], 'A full queue says nothing about the receiver.' );
	}

	public function test_a_queue_full_refusal_that_a_pause_marked_meanwhile_is_not_announced(): void {
		$this->fill_queue( $this->sub['id'], 1000 );
		$fired                  = false;
		$this->db->before_query = function ( string $sql ) use ( &$fired ): void {
			// The first result write for the new row: the webhook is paused right then.
			if ( ! $fired && str_starts_with( $sql, 'UPDATE wp_postmeta' ) && str_contains( $sql, '_swh_webhook_error' ) ) {
				$fired = true;
				$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = 'subscription_paused' WHERE meta_key = '_swh_webhook_error' AND post_id = (SELECT MAX(ID) FROM wp_posts)" );
			}
		};

		$id = $this->enqueue( 'ticket.closed' );

		$this->assertTrue( $fired, 'Setup: the pause landed inside the refusal.' );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ), 'A delivery a pause failed is not announced.' );
	}

	private function fill_queue( string $subscription_id, int $count ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$this->seed_delivery( 'swh_queued', $subscription_id );
		}
	}

	public function test_full_site_still_takes_a_subscriptions_equal_share(): void {
		$other = $this->subscribe();
		$this->subscribe( array( 'ticket.created' ), false ); // Disabled ones count too: 1,000 / 3 = 333.
		$this->fill_queue( $other['id'], 1000 );
		$this->fill_queue( $this->sub['id'], 332 );

		$this->assertSame( 'swh_queued', $this->status_of( $this->enqueue() ), 'The 333rd still fits.' );
		$this->assertSame( 'queue_full', $this->meta( $this->enqueue(), 'error' ) );
		$this->assertSame( 'queue_full', $this->meta( $this->enqueue( 'ticket.created', 42, $other ), 'error' ) );
	}

	public function test_one_subscription_may_use_all_free_room(): void {
		$this->subscribe();
		$this->fill_queue( $this->sub['id'], 999 );

		$this->assertSame( 'swh_queued', $this->status_of( $this->enqueue() ) );
		$this->assertSame( 'queue_full', $this->meta( $this->enqueue(), 'error' ) );
	}

	public function test_share_is_at_least_one(): void {
		$list = array( $this->sub );
		for ( $i = 0; $i < 1000; $i++ ) {
			$list[] = array( 'id' => Subscriptions::new_uuid() ) + $this->sub;
		}
		$this->store->seed( 'swh_webhook_subscriptions', $list );
		$this->fill_queue( $list[1]['id'], 1000 );

		$this->assertSame( 'swh_queued', $this->status_of( $this->enqueue() ) );
		$this->assertSame( 'queue_full', $this->meta( $this->enqueue(), 'error' ) );
	}

	public function test_own_queue_is_counted_only_when_the_site_is_full(): void {
		$counts = fn() => count( $this->db->queries_like( 'SELECT COUNT(*)' ) );
		$this->fill_queue( $this->sub['id'], 999 );
		$this->enqueue();
		$this->assertSame( 1, $counts() );
		$this->enqueue();
		$this->assertSame( 3, $counts() );
	}

	/** @return array<string, array{0: bool}> */
	public function counts(): array {
		return array( 'site' => array( false ), 'own' => array( true ) );
	}

	/** @dataProvider counts */
	public function test_failed_count_does_not_refuse_an_event( bool $own ): void {
		$this->fill_queue( $this->sub['id'], 1000 );
		$this->db->fails = fn( $sql ) => str_starts_with( $sql, 'SELECT COUNT(*)' ) && $own === str_contains( $sql, 'INNER JOIN' );

		$id = $this->enqueue();

		$this->db->fails = null;
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
	}

	public function test_ping_in_a_full_queue_fires_no_hook(): void {
		for ( $i = 0; $i < 1000; $i++ ) {
			$this->seed_delivery( 'swh_queued', $this->sub['id'] );
		}

		$id = Deliveries::enqueue( $this->sub, 'ping', 0, 1700000000, array() );

		$this->assertSame( 'queue_full', $this->meta( $id, 'error' ) );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
	}

	public function test_listener_that_throws_on_insert_leaves_no_delivery(): void {
		$this->after_insert = function (): void {
			throw new \DomainException( 'from another plugin' );
		};

		try {
			$this->enqueue();
			$this->fail( 'The caller must learn that nothing was queued.' );
		} catch ( \DomainException $e ) {
			$this->assertSame( 'from another plugin', $e->getMessage() );
		}

		$this->assertCount( 1, $this->inserts );
		$this->assertSame( array(), $this->rows(), 'A leftover would be reclaimed and sent after being logged as failed.' );
		$this->assertSame( 0, (int) $this->db->pdo->query( "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key LIKE '_swh_webhook_%'" )->fetchColumn() );
	}

	// ---- Claiming -----------------------------------------------------------

	public function test_claim_refuses_a_delivery_another_run_has_rescheduled(): void {
		$id  = $this->enqueue();
		$due = Deliveries::due( time(), 50 ); // Run A lists it.
		$this->assertSame( array( $id ), $due );

		Deliveries::claim( $id ); // Run B tries it, gets a 503 and reschedules it.
		Deliveries::reschedule( $id, time() + 60, array( 'code' => 503 ) );

		$this->assertFalse( Deliveries::claim( $id ), 'Run A must not send it before its time.' );
		$this->assertSame( array( 'swh_queued', '1' ), array( $this->status_of( $id ), $this->meta( $id, 'attempts' ) ) );
		$this->assertTrue( Deliveries::claim( $id, time() + 60 ) );
	}

	public function test_claim_notices_a_reschedule_right_before_its_update(): void {
		$id                     = $this->enqueue();
		$this->db->before_query = function ( string $sql ) use ( $id ): void {
			if ( 0 === strpos( $sql, 'UPDATE wp_posts' ) ) {
				$this->write_meta( $id, '_swh_webhook_next_attempt_at', time() + 60 );
			}
		};

		$this->assertFalse( Deliveries::claim( $id ) );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
	}

	public function test_claim_accepts_every_delivery_that_due_lists(): void {
		$now = time();
		foreach ( array( 'abc', '', '-5', '99999999999999', (string) ( $now + 2 * DAY_IN_SECONDS ), (string) $now ) as $value ) {
			$id = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
			$this->write_meta( $id, '_swh_webhook_next_attempt_at', $value );
		}
		$missing = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE post_id = $missing AND meta_key = '_swh_webhook_next_attempt_at'" );

		$due = Deliveries::due( $now, 50 );
		$this->assertCount( 7, $due );
		foreach ( $due as $id ) {
			$this->assertTrue( Deliveries::claim( $id, $now ) );
		}
	}

	public function test_delivery_whose_attempts_cannot_be_counted_is_not_sent_and_ends_after_days(): void {
		$id                     = $this->enqueue();
		$this->meta_write_fails = fn( $post, $key ) => '_swh_webhook_attempts' === $key;

		$this->assertFalse( Deliveries::claim( $id ), 'An uncounted attempt must not be sent.' );
		$this->assertSame( 'swh_sending', $this->status_of( $id ) );

		$now = time() + 302;
		Deliveries::reclaim_stale( $now );
		$this->assertSame( 'swh_queued', $this->status_of( $id ), 'A short fault costs nothing.' );

		$this->assertFalse( Deliveries::claim( $id, $now ) );
		Deliveries::reclaim_stale( time() + 3 * DAY_IN_SECONDS - 60 );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );

		$this->assertFalse( Deliveries::claim( $id, $now ) );
		Deliveries::reclaim_stale( time() + 3 * DAY_IN_SECONDS + 60 );
		$this->assertSame( array( 'swh_failed', 'interrupted' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
		$this->assertCount( 1, $this->bus->calls_to( 'swh_webhook_failed' ) );
	}

	public function test_second_claim_of_same_delivery_fails(): void {
		$id = $this->enqueue();

		$this->assertTrue( Deliveries::claim( $id ) );
		$this->assertFalse( Deliveries::claim( $id ) );

		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
		$this->assertSame( '1', $this->meta( $id, 'attempts' ) );
	}

	public function test_claim_sets_the_claim_time_in_the_same_update(): void {
		$id = $this->enqueue();
		$this->set_column( $id, 'post_modified_gmt', '2020-01-01 00:00:00' );
		$this->db->queries = array();

		Deliveries::claim( $id );

		$updates = $this->db->queries_like( 'UPDATE wp_posts' );
		$this->assertCount( 1, $updates );
		$this->assertStringContainsString( 'post_modified_gmt', $updates[0] );
		$this->assertStringContainsString( "post_status = 'swh_sending'", $updates[0] );
		$modified = $this->db->pdo->query( "SELECT post_modified_gmt FROM wp_posts WHERE ID = $id" )->fetchColumn();
		$this->assertEqualsWithDelta( time(), strtotime( $modified . ' UTC' ), 2 );
	}

	public function test_claim_counts_from_the_stored_attempts_not_a_cached_copy(): void {
		$id = $this->enqueue();
		Deliveries::get( $id );
		$this->write_meta( $id, '_swh_webhook_attempts', 4 ); // Another process has retried meanwhile.

		Deliveries::claim( $id );

		$this->assertSame( '5', $this->meta( $id, 'attempts' ) );
	}

	public function test_claim_refuses_other_posts_and_finished_deliveries(): void {
		$this->set_column( 42, 'post_status', 'swh_queued' );
		$failed = $this->seed_delivery( 'swh_failed', $this->sub['id'] );

		$this->assertFalse( Deliveries::claim( 42 ), 'A ticket is not a delivery.' );
		$this->assertFalse( Deliveries::claim( $failed ) );
		$this->assertFalse( Deliveries::claim( 99999 ) );
		$this->assertNull( Deliveries::get( 42 ) );
	}

	// ---- Due ----------------------------------------------------------------

	public function test_due_returns_earliest_first_and_only_due_queued_deliveries(): void {
		$ids = array();
		foreach ( array( 'late' => 900, 'early' => 100, 'future' => 2000, 'same' => 900 ) as $name => $at ) {
			$ids[ $name ] = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
			$this->write_meta( $ids[ $name ], '_swh_webhook_next_attempt_at', $at );
		}
		$sending = $this->seed_delivery( 'swh_sending', $this->sub['id'] );

		$this->assertSame( array( $ids['early'], $ids['late'], $ids['same'] ), Deliveries::due( 1000, 50 ) );
		$this->assertSame( array( $ids['early'] ), Deliveries::due( 1000, 1 ) );
		$this->assertNotContains( $sending, Deliveries::due( 1000, 50 ) );
	}

	public function test_damaged_next_attempt_does_not_hide_a_delivery(): void {
		$now = 1_800_000_000;
		$ids = array();
		foreach ( array( 'abc', '', '-5', '1800000000000', '99999999999999999999999', (string) ( $now + 2 * DAY_IN_SECONDS ) ) as $value ) {
			$id = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
			$this->write_meta( $id, '_swh_webhook_next_attempt_at', $value );
			$ids[ $value ] = $id;
		}
		$missing = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE post_id = $missing AND meta_key = '_swh_webhook_next_attempt_at'" );
		$retry = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$this->write_meta( $retry, '_swh_webhook_next_attempt_at', $now + 21600 );

		$due = Deliveries::due( $now, 50 );

		foreach ( $ids as $value => $id ) {
			$this->assertContains( $id, $due, "next attempt '$value'" );
		}
		$this->assertContains( $missing, $due );
		$this->assertNotContains( $retry, $due, 'The longest real retry delay is still respected.' );
	}

	// ---- Stale claims -------------------------------------------------------

	public function test_stale_delivery_returns_to_the_queue(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$now = time();

		$this->assertSame( 0, Deliveries::reclaim_stale( $now + 299 ) );
		$this->assertSame( 'swh_sending', $this->status_of( $id ) );

		$this->assertSame( 1, Deliveries::reclaim_stale( $now + 302 ) );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
		$this->assertSame( '1', $this->meta( $id, 'attempts' ) );
		$this->assertContains( $id, Deliveries::due( $now + 302, 10 ) );
	}

	public function test_a_pause_mark_landing_during_a_reclaim_is_kept_and_the_delivery_is_not_requeued(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$now   = time();
		$fired = false;
		$read  = false;
		// The reclaim reads the mark (none yet); the webhook is paused at the next statement, before its error is written.
		$this->db->before_query = function ( string $sql ) use ( &$fired, &$read, $id ): void {
			if ( $read && ! $fired ) {
				$fired = true;
				$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = 'subscription_paused' WHERE post_id = $id AND meta_key = '_swh_webhook_error'" );
			}
			$read = $read || str_contains( $sql, 'SELECT EXISTS' );
		};

		Deliveries::reclaim_stale( $now + 302 );

		$this->assertTrue( $fired, 'Setup: the mark landed inside the reclaim.' );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
		$this->assertNotContains( $id, Deliveries::due( $now + 400, 10 ) );
	}

	public function test_stale_delivery_on_last_attempt_fails_as_interrupted(): void {
		$id = $this->enqueue();
		$this->write_meta( $id, '_swh_webhook_attempts', 5 );
		Deliveries::claim( $id );

		$this->assertSame( 1, Deliveries::reclaim_stale( time() + 302 ) );

		$got = Deliveries::get( $id );
		$this->assertSame( 'swh_failed', $got['status'] ?? null );
		$this->assertSame( 'interrupted', $got['error'] ?? null );
		$this->assertSame( array( array( $got['delivery_id'], $this->sub['id'], 'ticket.created', 'interrupted' ) ), $this->bus->calls_to( 'swh_webhook_failed' ) );
		$this->assertSame( 1, Subscriptions::state( $this->sub['id'] )['failures'], 'It ran out of attempts, so it counts.' );
	}

	public function test_interrupted_delivery_does_not_show_the_previous_attempts_result(): void {
		foreach ( array( 2, 5 ) as $attempts ) {
			$id = $this->enqueue();
			foreach ( array( 'attempts' => $attempts, 'code' => 503, 'duration_ms' => 88, 'error' => 'http_503' ) as $key => $value ) {
				$this->write_meta( $id, '_swh_webhook_' . $key, $value );
			}
			Deliveries::claim( $id );

			Deliveries::reclaim_stale( time() + 302 );

			$got = Deliveries::get( $id );
			$this->assertSame( array( 0, 0, 'interrupted' ), array( $got['code'], $got['duration_ms'], $got['error'] ), "after $attempts attempts" );
		}
	}

	public function test_reason_for_an_interrupted_delivery_is_stored_before_its_status(): void {
		$id = $this->enqueue();
		$this->write_meta( $id, '_swh_webhook_attempts', 5 );
		Deliveries::claim( $id );
		$this->db->before_query = function ( string $sql ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_failed'" ) ) {
				throw new \LogicException( 'PHP dies here' );
			}
		};

		Deliveries::reclaim_stale( time() + 302 );

		$this->assertSame( array( 'swh_sending', 'interrupted' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['failures'] );
		// Nothing is lost: the next sweep finds it again and reports it.
		$this->db->before_query = null;
		Deliveries::reclaim_stale( time() + 900 );
		$this->assertSame( 'swh_failed', $this->status_of( $id ) );
		$this->assertCount( 1, $this->bus->calls_to( 'swh_webhook_failed' ) );
		$this->assertSame( 1, Subscriptions::state( $this->sub['id'] )['failures'] );
	}

	/** A sweep that reclaims the delivery before settle() starts must keep its result: settle writes nothing (#587). */
	public function test_a_reclaim_before_settle_writes_anything_keeps_the_reclaim_result(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->db->before_query = function ( string $sql ): void {
			// The first statement of settle() is the one that takes the claim again.
			$this->db->before_query = null;
			Deliveries::reclaim_stale( time() + 310 );
		};

		$this->assertFalse( Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 200 ) ) );

		$this->assertSame( array( 'swh_queued', 'interrupted', '0' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ), $this->meta( $id, 'code' ) ) );
	}

	/** A sweep that would have reclaimed the old claim, landing at settle()'s first meta write, finds a fresh one, so the result stands (#587). */
	public function test_a_sweep_between_settle_and_its_meta_write_finds_a_fresh_claim_and_keeps_the_result(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$sweep_at = (int) strtotime( $this->rows()[0]['post_modified_gmt'] . ' UTC' ) + 301; // Just past the five minutes of the claim.
		$swept    = -1;
		$this->meta_write_fails = function () use ( &$swept, $sweep_at ): bool {
			if ( -1 === $swept ) {
				$swept = Deliveries::reclaim_stale( $sweep_at );
			}
			return false;
		};

		$this->assertTrue( Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 200 ) ) );

		$this->assertSame( 0, $swept, 'The retake refreshed the claim time, so the sweep finds nothing stale.' );
		$this->assertSame( array( 'swh_delivered', '200' ), array( $this->status_of( $id ), $this->meta( $id, 'code' ) ) );
	}

	public function test_settle_takes_the_claim_again_under_a_new_time(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$before = (string) $this->rows()[0]['post_modified_gmt'];
		$seen   = array();
		$this->db->before_query = function ( string $sql ) use ( &$seen ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_posts' ) ) {
				$seen[] = $sql;
			}
		};

		$this->assertTrue( Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 200 ) ) );

		$this->assertCount( 2, $seen, 'The retake, then the final move.' );
		$this->assertStringContainsString( "post_status = 'swh_sending'", $seen[0] );
		$this->assertStringContainsString( "AND post_modified_gmt = '$before'", $seen[0] );
		$this->assertStringNotContainsString( "AND post_modified_gmt = '$before'", $seen[1], 'The final move needs the new claim time.' );
		$this->assertStringContainsString( 'AND post_modified_gmt = ', $seen[1] );
	}

	public function test_one_stale_delivery_that_throws_does_not_stop_the_others(): void {
		$first  = $this->enqueue();
		$second = $this->enqueue();
		Deliveries::claim( $first );
		Deliveries::claim( $second );
		$this->meta_write_fails = function ( int $post ) use ( $first ): bool {
			if ( $post === $first ) {
				throw new \LogicException( 'private detail' );
			}
			return false;
		};

		$this->assertSame( 1, Deliveries::reclaim_stale( time() + 302 ) );

		$this->assertSame( array( 'swh_sending', 'swh_queued' ), array( $this->status_of( $first ), $this->status_of( $second ) ) );
		$this->assertStringContainsString( 'LogicException', $this->log() );
		$this->assertStringNotContainsString( 'private detail', $this->log() );
	}

	public function test_interrupted_delivery_that_pauses_also_fails_the_queue(): void {
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$waiting = $this->enqueue();
		$id      = $this->enqueue();
		$this->write_meta( $id, '_swh_webhook_attempts', 5 );
		Deliveries::claim( $id );

		Deliveries::reclaim_stale( time() + 302 );

		$this->assertSame( 'swh_failed', $this->status_of( $waiting ) );
		$this->assertSame( 'subscription_paused', $this->meta( $waiting, 'error' ) );
	}

	public function test_interrupted_ping_fails_without_retry_hook_or_count(): void {
		$id = Deliveries::enqueue( $this->sub, 'ping', 0, 1700000000, array() );
		Deliveries::claim( $id );

		Deliveries::reclaim_stale( time() + 302 );

		$this->assertSame( 'swh_failed', $this->status_of( $id ) );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['failures'] );
	}

	public function test_reclaim_leaves_a_delivery_another_process_just_claimed(): void {
		$id = $this->seed_delivery( 'swh_sending', $this->sub['id'], '2020-01-01 00:00:00' );
		// After this process has listed the stale delivery, another one reclaims and claims it.
		$this->db->before_query = function ( string $sql ) use ( $id ): void {
			if ( 0 === strpos( $sql, 'UPDATE wp_posts' ) ) {
				$this->set_column( $id, 'post_modified_gmt', gmdate( 'Y-m-d H:i:s' ) );
			}
		};

		$this->assertSame( 0, Deliveries::reclaim_stale( time() ) );
		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
		$this->assertNull( $this->meta( $id, 'error' ), 'The other process owns it now.' );
	}

	public function test_new_delivery_is_not_stale_in_the_repeated_hour_of_the_clock_change(): void {
		$this->gmt_drift = 3600;
		$id              = Deliveries::open_ping( $this->sub, time(), array() );

		$this->assertSame( 0, Deliveries::reclaim_stale( time() ) );

		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
		$this->assertEqualsWithDelta( time(), Deliveries::get( $id )['created_at'], 2 );
	}

	public function test_due_can_leave_out_subscriptions(): void {
		$other = $this->subscribe();
		$this->enqueue();
		$this->enqueue();
		$theirs = $this->enqueue( 'ticket.created', 42, $other );
		$lost   = $this->enqueue();
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE post_id = $lost AND meta_key = '_swh_webhook_subscription_id'" );

		$this->assertSame( array( $theirs, $lost ), Deliveries::due( time(), 2, array( $this->sub['id'] ) ), 'They must not use up the limit either.' );
	}

	// ---- Left behind by a pause ---------------------------------------------

	public function test_abandoned_deliveries_are_never_sent_but_a_running_send_can_finish(): void {
		$other   = $this->subscribe();
		$queued  = $this->enqueue();
		$crashed = $this->enqueue();
		$success = $this->enqueue();
		$retry   = $this->enqueue();
		$theirs  = $this->enqueue( 'ticket.created', 42, $other );
		foreach ( array( $crashed, $success, $retry ) as $id ) {
			Deliveries::claim( $id );
		}

		$this->assertTrue( Deliveries::abandon( $this->sub['id'] ) );

		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $queued ), $this->meta( $queued, 'error' ) ) );
		$this->assertSame( 'swh_queued', $this->status_of( $theirs ) );
		$this->assertTrue( Deliveries::finish( $success, Deliveries::DELIVERED, array( 'code' => 200 ) ) );
		$this->assertSame( array( 'swh_delivered', '' ), array( $this->status_of( $success ), $this->meta( $success, 'error' ) ) );
		Deliveries::reschedule( $retry, time() + 60, array( 'code' => 503, 'error' => 'http_503' ) );
		$this->assertSame( array( 'swh_failed', 'subscription_paused', '503' ), array( $this->status_of( $retry ), $this->meta( $retry, 'error' ), $this->meta( $retry, 'code' ) ) );
		Deliveries::reclaim_stale( time() + 302 );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $crashed ), $this->meta( $crashed, 'error' ) ) );
		$this->assertSame( array( 0, array() ), array( Subscriptions::state( $this->sub['id'] )['failures'], $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	public function test_is_abandoned_sees_a_pause_row_whichever_error_row_comes_first(): void {
		$id = $this->enqueue();
		$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = 'http_500' WHERE post_id = $id AND meta_key = '_swh_webhook_error'" );
		$this->db->pdo->exec( "INSERT INTO wp_postmeta ( post_id, meta_key, meta_value ) VALUES ( $id, '_swh_webhook_error', 'subscription_paused' )" );

		$this->assertTrue( Deliveries::is_abandoned( $id ), 'Any error row holding the pause code counts, as not_paused_sql() reads it.' );
	}

	public function test_is_abandoned_is_false_when_the_read_fails(): void {
		$id = $this->enqueue();
		$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = 'subscription_paused' WHERE post_id = $id AND meta_key = '_swh_webhook_error'" );
		$this->db->fails = fn( $sql ) => str_contains( $sql, 'SELECT EXISTS' );

		$this->assertFalse( Deliveries::is_abandoned( $id ), 'A read that failed is never read as a pause.' );
	}

	public function test_a_pause_marks_the_delivery_in_flight_without_a_second_error_row(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE post_id = $id AND meta_key = '_swh_webhook_error'" );

		$this->assertTrue( Deliveries::mark_sending_paused( $this->sub['id'] ) );
		$this->assertTrue( Deliveries::mark_sending_paused( $this->sub['id'] ) );

		$rows = $this->db->pdo->query( "SELECT meta_value FROM wp_postmeta WHERE post_id = $id AND meta_key = '_swh_webhook_error'" )->fetchAll( \PDO::FETCH_COLUMN );
		$this->assertSame( array( 'subscription_paused' ), $rows );
	}

	public function test_a_pause_mark_does_not_touch_a_delivery_that_already_left_sending(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->assertTrue( Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 200 ) ) );

		Deliveries::mark_sending_paused( $this->sub['id'] );

		$this->assertSame( '', $this->meta( $id, 'error' ) );
	}

	public function test_abandon_leaves_a_ping_alone(): void {
		$id = Deliveries::open_ping( $this->sub, time(), array() );

		$this->assertTrue( Deliveries::abandon( $this->sub['id'] ) );

		$this->assertSame( array( 'swh_sending', '' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_abandon_reports_what_it_could_not_do(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->db->fails = fn( $sql ) => str_contains( $sql, 'UPDATE wp_postmeta' ) && str_contains( $sql, "'swh_sending'" );
		$this->assertFalse( Deliveries::abandon( $this->sub['id'] ), 'The mark was not stored.' );
		$this->db->fails = null;

		$this->db->fails = fn( $sql ) => str_contains( $sql, 'INNER JOIN' );
		$this->assertFalse( Deliveries::abandon( $this->sub['id'] ) );
		$this->db->fails = null;
		$this->assertTrue( Deliveries::abandon( $this->sub['id'] ) );
	}

	public function test_half_stored_delivery_is_removed_when_stale(): void {
		$id = $this->seed_delivery( 'swh_sending', $this->sub['id'], '2020-01-01 00:00:00' );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE post_id = $id AND meta_key <> '_swh_webhook_event'" );

		Deliveries::reclaim_stale( time() );

		$this->assertNull( $this->status_of( $id ) );
		$this->assertSame( array(), $this->read_meta( $id ) );
	}

	// ---- Results ------------------------------------------------------------

	public function test_finish_stores_the_result(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );

		Deliveries::finish( $id, Deliveries::DELIVERED, array( 'outcome' => 'delivered', 'code' => 204, 'duration_ms' => 87, 'error' => '' ) );

		$got = Deliveries::get( $id );
		$this->assertSame( array( 'swh_delivered', 204, 87, '', 1 ), array( $got['status'], $got['code'], $got['duration_ms'], $got['error'], $got['attempts'] ) );
	}

	public function test_finish_keeps_a_pause_mark_written_during_the_settle(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->write_meta( $id, '_swh_webhook_error', Deliveries::PAUSED );

		$this->assertTrue( Deliveries::finish( $id, Deliveries::FAILED, array( 'outcome' => 'failed', 'code' => 500, 'duration_ms' => 5, 'error' => 'http_error' ) ) );

		$this->assertSame( array( 'swh_failed', 'subscription_paused', '500' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ), $this->meta( $id, 'code' ) ) );
	}

	public function test_finish_delivered_still_clears_the_error(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->write_meta( $id, '_swh_webhook_error', 'http_error' );

		$this->assertTrue( Deliveries::finish( $id, Deliveries::DELIVERED, array( 'outcome' => 'delivered', 'code' => 204, 'duration_ms' => 5, 'error' => '' ) ) );

		$this->assertSame( array( 'swh_delivered', '' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_reschedule_requeues_for_later(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$at     = time() + 300;
		$seen   = array();
		$this->db->before_query = function ( string $sql ) use ( $id, &$seen ): void {
			if ( 0 === strpos( $sql, 'UPDATE wp_posts' ) ) {
				$seen[] = $this->meta( $id, 'next_attempt_at' );
			}
		};

		Deliveries::reschedule( $id, $at, array( 'code' => 503, 'duration_ms' => 12, 'error' => 'http_error' ) );

		$got = Deliveries::get( $id );
		$this->assertSame( array( 'swh_queued', $at, 503, 'http_error' ), array( $got['status'], $got['next_attempt_at'], $got['code'], $got['error'] ) );
		$this->assertCount( 2, $seen, 'The claim is retaken, then the delivery moves to the queue.' );
		$this->assertSame( array( (string) $at ), array_slice( $seen, -1 ), 'The new time is stored before the delivery is queued again, or another run could send it at once.' );
		$this->assertNotContains( $id, Deliveries::due( time(), 10 ) );
	}

	/** Pauses and resumes the subscription between the insert of a delivery and its move to the queue. */
	private function pause_while_stored(): void {
		$this->db->before_query = function ( string $sql ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_queued'" ) ) {
				$this->db->before_query = null;
				Deliveries::abandon( $this->sub['id'] );
			}
		};
	}

	public function test_a_delivery_stored_across_a_pause_is_failed_as_paused_normally(): void {
		$this->pause_while_stored();

		$id = $this->enqueue();

		$this->assertGreaterThan( 0, $id );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_a_delivery_stored_across_a_pause_whose_failing_move_is_lost_is_removed_and_reported(): void {
		$this->pause_while_stored();
		$this->db->fails = fn( $sql ) => str_starts_with( $sql, 'UPDATE wp_posts' ) && str_contains( $sql, 'swh_failed' );

		$thrown = null;
		try {
			$this->enqueue();
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage();
		}
		$this->assertSame( 'save_failed', $thrown );

		$this->db->fails = null;
		$this->assertSame( 0, (int) $this->db->get_var( "SELECT COUNT(*) FROM wp_posts WHERE post_type = '" . Deliveries::POST_TYPE . "'" ), 'Nothing is kept.' );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
	}

	public function test_a_delivery_failed_as_paused_by_another_process_first_is_kept(): void {
		$this->db->before_query = function ( string $sql ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_queued'" ) ) {
				$this->db->before_query = function ( string $next ): void {
					if ( str_contains( $next, "SET post_status = 'swh_failed'" ) ) {
						// Another process fails it as paused just before our own move.
						$this->db->before_query = null;
						$id = (int) $this->db->get_var( "SELECT MAX(ID) FROM wp_posts WHERE post_type = '" . Deliveries::POST_TYPE . "'" );
						$this->db->query( "UPDATE wp_posts SET post_status = 'swh_failed' WHERE ID = {$id}" );
					}
				};
				Deliveries::abandon( $this->sub['id'] );
			}
		};

		$id = $this->enqueue();

		$this->assertGreaterThan( 0, $id );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	/** @return array<string, array{0: string}> The write of the settle during which the pause mark appears. */
	public function settle_writes(): array {
		return array(
			'the first meta write' => array( 'first' ),
			'the error write'      => array( 'error' ),
		);
	}

	/** @dataProvider settle_writes */
	public function test_a_pause_mark_written_during_settle_is_not_overwritten_and_the_row_is_not_requeued( string $when ): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$marked = false;
		$mark   = function () use ( &$marked ): void {
			if ( ! $marked ) {
				$marked = true;
				$this->db->before_query = null;
				$this->meta_write_fails = null;
				Deliveries::abandon( $this->sub['id'] ); // The webhook is paused and resumed.
			}
		};
		if ( 'first' === $when ) {
			$this->meta_write_fails = function () use ( $mark ): bool {
				$mark();
				return false;
			};
		} else {
			// Right before the error is written, however it is written.
			$this->meta_write_fails = function ( int $post, string $key ) use ( $mark ): bool {
				if ( '_swh_webhook_error' === $key ) {
					$mark();
				}
				return false;
			};
			$this->db->before_query = function ( string $sql ) use ( $mark ): void {
				if ( str_starts_with( $sql, 'UPDATE wp_postmeta SET meta_value' ) ) {
					$mark();
				}
			};
		}

		Deliveries::reschedule( $id, time() + 60, array( 'code' => 503, 'duration_ms' => 12, 'error' => 'http_error' ) );

		$this->assertTrue( $marked, 'Setup: the pause came during the write.' );
		$got = Deliveries::get( $id );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $got['status'], $got['error'] ) );
		$this->assertNotContains( $id, Deliveries::due( time() + 3600, 10 ) );
	}

	/** @return array<string, array{0: string|null}> */
	public function states_after_a_lost_claim(): array {
		return array( 'reclaimed' => array( 'swh_queued' ), 'failed' => array( 'swh_failed' ), 'deleted' => array( null ) );
	}

	/** @dataProvider states_after_a_lost_claim */
	public function test_late_result_changes_nothing( ?string $status ): void {
		foreach ( array( 'finish', 'reschedule' ) as $method ) {
			$id = $this->enqueue();
			Deliveries::claim( $id );
			if ( null === $status ) {
				Deliveries::delete_for_ticket( 42 );
			} else {
				$this->set_column( $id, 'post_status', $status );
			}
			$before = $this->read_meta( $id );

			if ( 'finish' === $method ) {
				Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 200 ) );
			} else {
				Deliveries::reschedule( $id, time() + 60, array( 'code' => 500 ) );
			}

			$this->assertSame( $status, $this->status_of( $id ), $method );
			$this->assertSame( $before, $this->read_meta( $id ), $method );
		}
	}

	public function test_late_result_does_not_touch_a_delivery_claimed_again_by_another_process(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		// Reclaimed as stale and claimed again: still "sending", but not ours.
		$this->set_column( $id, 'post_modified_gmt', gmdate( 'Y-m-d H:i:s', time() + 400 ) );

		Deliveries::finish( $id, Deliveries::FAILED, array( 'code' => 500 ) );

		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
		$this->assertSame( '0', $this->meta( $id, 'code' ) );
	}

	public function test_result_racing_a_delete_leaves_no_meta_behind(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->db->before_query = function ( string $sql ) use ( $id ): void {
			if ( str_starts_with( $sql, "UPDATE wp_posts SET post_status = 'swh_delivered'" ) ) { // The last move, after the meta.
				$this->db->pdo->exec( "DELETE FROM wp_posts WHERE ID = $id" );
			}
		};

		Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 200 ) );

		$this->assertSame( array(), $this->read_meta( $id ) );
	}

	public function test_finish_rejects_a_status_that_is_not_final(): void {
		$this->expectException( \InvalidArgumentException::class );
		Deliveries::finish( $this->enqueue(), Deliveries::QUEUED, array() );
	}

	public function test_only_a_short_code_is_kept_as_error(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );

		Deliveries::finish( $id, Deliveries::FAILED, array( 'code' => 500, 'error' => '<html>Secret & body ' . str_repeat( 'x', 500 ) ) );

		$this->assertMatchesRegularExpression( '/\A[a-z0-9_]{1,64}\z/', (string) $this->meta( $id, 'error' ) );
	}

	// ---- Trimming -----------------------------------------------------------

	public function test_trim_never_removes_queued_deliveries(): void {
		$other = $this->subscribe();
		$old   = array(
			'queued'  => $this->seed_delivery( 'swh_queued', $this->sub['id'], '2020-01-01 00:00:00' ),
			'sending' => $this->seed_delivery( 'swh_sending', $this->sub['id'], '2020-01-01 00:00:00' ),
			'other'   => $this->seed_delivery( 'swh_failed', $other['id'], '2020-01-01 00:00:00' ),
		);
		// Created first but finished last, after hours of retries: the finish time decides.
		$kept   = $this->seed_delivery( 'swh_failed', $this->sub['id'], '2026-11-01 00:00:00' );
		$oldest = $this->seed_delivery( 'swh_delivered', $this->sub['id'], '2026-01-01 00:00:00' );
		for ( $i = 0; $i < 98; $i++ ) {
			$this->seed_delivery( 0 === $i % 2 ? 'swh_delivered' : 'swh_failed', $this->sub['id'], '2026-06-01 00:00:00' );
		}
		$id = $this->enqueue();
		Deliveries::claim( $id );

		Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 200 ) );

		$finished = $this->db->pdo->query( "SELECT COUNT(*) FROM wp_posts p JOIN wp_postmeta m ON m.post_id = p.ID AND m.meta_key = '_swh_webhook_subscription_id' AND m.meta_value = '{$this->sub['id']}' WHERE p.post_status IN ('swh_delivered','swh_failed')" )->fetchColumn();
		$this->assertSame( 100, (int) $finished );
		$this->assertNull( $this->status_of( $oldest ) );
		$this->assertSame( array(), $this->read_meta( $oldest ) );
		$this->assertSame( 'swh_failed', $this->status_of( $kept ) );
		$this->assertSame( 'swh_delivered', $this->status_of( $id ) );
		$this->assertSame( array( 'swh_queued', 'swh_sending', 'swh_failed' ), array_map( fn( $i ) => $this->status_of( $i ), array_values( $old ) ) );
	}

	// ---- Log ----------------------------------------------------------------

	public function test_for_subscription_lists_newest_first_without_bodies(): void {
		$other  = $this->subscribe();
		$first  = $this->seed_delivery( 'swh_delivered', $this->sub['id'] );
		$this->seed_delivery( 'swh_delivered', $other['id'] );
		$second = $this->seed_delivery( 'swh_queued', $this->sub['id'] );

		$list = Deliveries::for_subscription( $this->sub['id'] );

		$this->assertSame( array( $second, $first ), array_column( $list, 'id' ) );
		$this->assertArrayNotHasKey( 'body', $list[0] );
		$this->assertSame( 'swh_queued', $list[0]['status'] );
		$this->assertCount( 1, Deliveries::for_subscription( $this->sub['id'], 1 ) );
	}

	// ---- Pausing and deleting -----------------------------------------------

	public function test_fail_queued_fails_only_that_subscriptions_queue_silently(): void {
		$other   = $this->subscribe();
		$queued  = $this->enqueue();
		$sending = $this->enqueue();
		Deliveries::claim( $sending );
		$theirs = $this->enqueue( 'ticket.created', 42, $other );

		Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' );

		$this->assertSame( array( 'swh_failed', 'swh_sending', 'swh_queued' ), array( $this->status_of( $queued ), $this->status_of( $sending ), $this->status_of( $theirs ) ) );
		$this->assertSame( 'subscription_paused', $this->meta( $queued, 'error' ) );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['failures'] );
	}

	public function test_fail_queued_skips_a_delivery_claimed_meanwhile(): void {
		$id                     = $this->enqueue();
		$this->db->before_query = function ( string $sql ) use ( $id ): void {
			if ( 0 === strpos( $sql, 'UPDATE wp_posts' ) ) {
				$this->set_column( $id, 'post_status', 'swh_sending' );
			}
		};

		Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' );

		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
	}

	public function test_delete_for_subscription_removes_all_its_deliveries(): void {
		$other = $this->subscribe();
		$mine  = array( $this->enqueue(), $this->seed_delivery( 'swh_sending', $this->sub['id'] ), $this->seed_delivery( 'swh_failed', $this->sub['id'] ) );
		$kept  = $this->enqueue( 'ticket.created', 42, $other );

		Deliveries::delete_for_subscription( $this->sub['id'] );

		foreach ( $mine as $id ) {
			$this->assertNull( $this->status_of( $id ) );
			$this->assertSame( array(), $this->read_meta( $id ) );
		}
		$this->assertSame( 'swh_queued', $this->status_of( $kept ) );
	}

	public function test_delete_for_ticket_keeps_other_tickets_and_pings(): void {
		$this->add_ticket( 43 );
		$mine  = $this->enqueue();
		$other = $this->enqueue( 'ticket.created', 43 );
		$ping  = Deliveries::enqueue( $this->sub, 'ping', 0, 1700000000, array() );

		Deliveries::delete_for_ticket( 0 );
		$this->assertSame( 'swh_queued', $this->status_of( $ping ) );

		Deliveries::delete_for_ticket( 42 );

		$this->assertNull( $this->status_of( $mine ) );
		$this->assertSame( 'swh_queued', $this->status_of( $other ) );
		$this->assertSame( 'publish', $this->status_of( 42 ), 'Only deliveries are deleted here, never the ticket.' );
		$this->assertNotSame( array(), $this->read_meta( 42 ) );
	}

	public function test_delete_all_removes_every_delivery_and_stray_meta(): void {
		for ( $i = 0; $i < 450; $i++ ) {
			$this->seed_delivery( array( 'swh_queued', 'swh_sending', 'swh_delivered', 'swh_failed' )[ $i % 4 ], $this->sub['id'] );
		}
		$this->write_meta( 98765, '_swh_webhook_code', 500 );

		Deliveries::delete_all();

		$this->assertSame( array(), $this->rows() );
		$this->assertSame( 0, (int) $this->db->pdo->query( "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key LIKE '_swh_webhook_%'" )->fetchColumn() );
		$this->assertSame( 'publish', $this->status_of( 42 ) );
		$this->assertSame( '3', $this->read_meta( 42 )['_swh_version'][0] );
	}

	public function test_failure_listener_exception_does_not_escape(): void {
		$this->bus->listeners['swh_webhook_failed'][] = array( 'priority' => 10, 'args' => 4, 'callback' => function () {
			throw new \LogicException( 'private detail' );
		} );
		$id = $this->enqueue();
		$this->write_meta( $id, '_swh_webhook_attempts', 5 );
		Deliveries::claim( $id );

		$this->assertSame( 1, Deliveries::reclaim_stale( time() + 302 ) );

		$this->assertStringContainsString( 'ticket.created', $this->log() );
		$this->assertStringContainsString( 'LogicException', $this->log() );
		$this->assertStringNotContainsString( 'private detail', $this->log() );
	}

	// ---- Database errors (#586) ---------------------------------------------

	public function test_remove_keeps_the_meta_when_the_row_could_not_be_deleted(): void {
		$id                = $this->enqueue();
		$this->db->queries = array();
		$this->db->fails   = fn( $sql ) => str_starts_with( $sql, 'DELETE FROM wp_posts' );

		$this->assertFalse( Deliveries::delete_for_ticket( 42 ) );

		$this->db->fails = null;
		$this->assertSame( array(), $this->db->queries_like( 'DELETE FROM wp_postmeta' ), 'A row never loses its meta while it keeps its ticket data.' );
		$this->assertNotSame( '', Deliveries::get( $id )['body'] ?? '' );
		$this->assertSame( 'ticket.created', $this->meta( $id, 'event' ) );
	}

	public function test_delete_all_reports_false_when_a_row_is_left(): void {
		$id              = $this->enqueue();
		$this->db->fails = fn( $sql ) => str_starts_with( $sql, 'DELETE FROM wp_posts' );

		$this->assertFalse( Deliveries::delete_all() );

		$this->db->fails = null;
		$this->assertNotNull( Deliveries::get( $id ) );
		$this->assertTrue( Deliveries::delete_all() );
		$this->assertSame( array(), $this->rows() );
		$this->assertSame( array(), $this->read_meta( $id ) );
	}

	public function test_delete_reports_false_when_the_list_cannot_be_read(): void {
		$this->enqueue();
		$this->db->fails = fn( $sql ) => str_starts_with( $sql, 'SELECT' );

		$this->assertFalse( Deliveries::delete_for_ticket( 42 ) );
		$this->assertFalse( Deliveries::delete_for_subscription( $this->sub['id'] ) );

		$this->db->fails = null;
		$this->assertCount( 1, $this->rows() );
		$this->assertTrue( Deliveries::delete_for_ticket( 0 ), 'No ticket means nothing to delete.' );
		$this->assertTrue( Deliveries::delete_for_subscription( $this->sub['id'] ) );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_a_queue_full_refusal_that_cannot_be_stored_is_removed_not_left_sending(): void {
		$this->fill_queue( $this->sub['id'], 1000 );
		$this->meta_write_fails = fn( $post, $key ) => '_swh_webhook_error' === $key;
		// A failed result keeps a pause mark, so its error is written by statements of its own, not update_post_meta().
		$this->db->fails = fn( $sql ) => str_contains( $sql, '_swh_webhook_error' ) && ( str_starts_with( $sql, 'INSERT INTO wp_postmeta' ) || str_starts_with( $sql, 'UPDATE wp_postmeta' ) );

		try {
			$this->enqueue( 'ticket.closed' );
			$this->fail( 'save_failed expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'save_failed', $e->getMessage() );
		}

		$this->assertCount( 1000, $this->rows(), 'The new row is gone, not left as swh_sending.' );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
	}

	public function test_reschedule_does_not_queue_a_delivery_whose_next_attempt_was_not_stored(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$old                    = $this->meta( $id, 'next_attempt_at' );
		$this->meta_write_fails = fn( $post, $key ) => '_swh_webhook_next_attempt_at' === $key;

		$this->assertFalse( Deliveries::reschedule( $id, time() + 300, array( 'code' => 503 ) ) );

		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
		$this->assertSame( $old, $this->meta( $id, 'next_attempt_at' ) );
	}

	public function test_finish_stays_sending_when_the_result_was_not_stored(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->meta_write_fails = fn( $post, $key ) => '_swh_webhook_code' === $key;

		$this->assertFalse( Deliveries::finish( $id, Deliveries::DELIVERED, array( 'code' => 204 ) ) );

		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
	}

	public function test_the_log_throws_when_its_query_fails(): void {
		$this->enqueue();
		$this->db->fails = fn( $sql ) => str_contains( $sql, 'INNER JOIN' );

		try {
			Deliveries::for_subscription( $this->sub['id'] );
			$this->fail( 'log_unreadable expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'log_unreadable', $e->getMessage() );
		}
	}

	public function test_an_unreadable_ticket_is_not_treated_as_deleted(): void {
		$this->db->fails = fn( $sql ) => str_contains( $sql, "post_type = 'helpdesk_ticket'" );

		try {
			$this->enqueue();
			$this->fail( 'ticket_unreadable expected' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'ticket_unreadable', $e->getMessage() );
		}

		$this->assertFalse( Deliveries::ticket_gone( 42 ), 'Unknown is not gone.' );
		$this->db->fails = null;
		$this->assertSame( array(), $this->rows(), 'No delivery is kept.' );
		$this->assertFalse( Deliveries::ticket_gone( 42 ) );
		$this->assertTrue( Deliveries::ticket_gone( 4242 ) );
	}

	public function test_fail_queued_reports_false_when_a_chunk_could_not_be_failed(): void {
		$first           = $this->enqueue();
		$second          = $this->enqueue();
		$this->db->fails = fn( $sql ) => 0 === strpos( $sql, 'UPDATE wp_posts' );

		$this->assertFalse( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );

		$this->db->fails = null;
		$this->assertSame( array( 'swh_queued', 'swh_queued' ), array( $this->status_of( $first ), $this->status_of( $second ) ) );
		$this->assertTrue( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );
		$this->assertSame( array( 'swh_failed', 'swh_failed' ), array( $this->status_of( $first ), $this->status_of( $second ) ) );
	}

	public function test_fail_paused_leaves_the_status_alone_when_the_reason_could_not_be_written(): void {
		$id              = $this->enqueue();
		$this->db->fails = fn( $sql ) => 0 === strpos( $sql, 'UPDATE wp_postmeta' );

		$this->assertFalse( Deliveries::fail_paused( $id ) );

		$this->db->fails = null;
		$this->assertSame( array( 'swh_queued', '' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ), 'Reason first, status after.' );
		$this->assertTrue( Deliveries::fail_paused( $id ) );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_fail_queued_leaves_the_status_alone_when_the_reason_could_not_be_written(): void {
		$id              = $this->enqueue();
		$this->db->fails = fn( $sql ) => 0 === strpos( $sql, 'UPDATE wp_postmeta' );

		$this->assertFalse( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );

		$this->assertSame( 'swh_queued', $this->status_of( $id ), 'Reason first, status after.' );
	}

	public function test_fail_queued_stores_the_reason_before_it_changes_the_status(): void {
		$id    = $this->enqueue();
		$order = array();
		$this->db->before_query = function ( string $sql ) use ( &$order ): void {
			if ( 0 === strpos( $sql, 'UPDATE wp_postmeta' ) ) {
				$order[] = 'meta';
			} elseif ( 0 === strpos( $sql, 'UPDATE wp_posts' ) ) {
				$order[] = 'status';
			}
		};

		Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' );

		$this->assertSame( array( 'meta', 'status' ), $order );
		$this->assertSame( 'subscription_paused', $this->meta( $id, 'error' ) );
	}

	public function test_fail_queued_gives_a_delivery_without_a_reason_row_its_reason(): void {
		$id = $this->seed_delivery( 'swh_queued', $this->sub['id'] );

		$this->assertTrue( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );

		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_fail_queued_leaves_the_status_alone_when_the_reason_insert_fails(): void {
		$id              = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$this->db->fails = fn( $sql ) => 0 === strpos( $sql, 'INSERT INTO wp_postmeta' );

		$this->assertFalse( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );

		$this->db->fails = null;
		$this->assertSame( 'swh_queued', $this->status_of( $id ), 'A delivery never becomes failed with an empty reason.' );
		$this->assertTrue( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_fail_queued_adds_the_missing_reason_only_to_rows_still_queued(): void {
		$missing = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$sending = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$present = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$this->write_meta( $present, '_swh_webhook_error', '' );
		// The second row is claimed after the queue was read and before its reason is added.
		$this->db->before_query = function ( string $sql ) use ( $sending ): void {
			if ( str_starts_with( $sql, 'INSERT INTO wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->set_column( $sending, 'post_status', 'swh_sending' );
			}
		};

		$this->assertTrue( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );

		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $missing ), $this->meta( $missing, 'error' ) ) );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $present ), $this->meta( $present, 'error' ) ) );
		$this->assertSame( array( 'swh_sending', null ), array( $this->status_of( $sending ), $this->meta( $sending, 'error' ) ), 'A row that left the queue gets no reason.' );
	}

	public function test_fail_queued_gives_a_row_that_appeared_meanwhile_the_pause_reason(): void {
		$id = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$this->db->before_query = function ( string $sql ) use ( $id ): void {
			if ( str_starts_with( $sql, 'INSERT INTO wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->write_meta( $id, '_swh_webhook_error', 'http_503' ); // Another process adds its own row first.
			}
		};

		$this->assertTrue( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );

		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ), 'Not the stale http_503.' );
	}

	public function test_fail_paused_adds_the_reason_when_the_error_row_is_missing(): void {
		$id = $this->seed_delivery( 'swh_queued', $this->sub['id'] );

		$this->assertTrue( Deliveries::fail_paused( $id ) );

		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_fail_paused_leaves_a_row_that_is_no_longer_queued_alone(): void {
		$id = $this->seed_delivery( 'swh_sending', $this->sub['id'] );

		$this->assertFalse( Deliveries::fail_paused( $id ) );

		$this->assertSame( array( 'swh_sending', null ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	private function store_meta( int $id, array $meta, bool $keep_pause ): bool {
		$method = new \ReflectionMethod( Deliveries::class, 'store_meta' );
		$method->setAccessible( true );
		return $method->invoke( null, $id, $meta, $keep_pause );
	}

	public function test_a_deadlocked_insert_of_the_missing_row_is_run_once_more(): void {
		$id    = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$tries = 0;
		$this->db->fails = function ( string $sql ) use ( &$tries ): bool {
			if ( ! str_starts_with( $sql, 'INSERT INTO wp_postmeta' ) ) {
				return false;
			}
			++$tries;
			$this->db->dbh = (object) array( 'errno' => 1 === $tries ? 1213 : 0 );
			return 1 === $tries;
		};

		$this->assertTrue( Deliveries::fail_paused( $id ) );

		$this->assertSame( 2, $tries, 'One retry, no more.' );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_a_failed_auto_increment_read_of_the_insert_is_run_once_more(): void {
		$id    = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$tries = 0;
		$this->db->fails = function ( string $sql ) use ( &$tries ): bool {
			if ( ! str_starts_with( $sql, 'INSERT INTO wp_postmeta' ) ) {
				return false;
			}
			++$tries;
			$this->db->dbh = (object) array( 'errno' => 1 === $tries ? 1467 : 0 );
			return 1 === $tries;
		};

		$this->assertTrue( Deliveries::fail_paused( $id ) );

		$this->assertSame( 2, $tries, 'One retry, no more.' );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_a_second_failed_auto_increment_read_leaves_the_status_alone(): void {
		$id              = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$tries           = 0;
		$this->db->dbh   = (object) array( 'errno' => 1467 );
		$this->db->fails = function ( $sql ) use ( &$tries ): bool {
			$insert = str_starts_with( $sql, 'INSERT INTO wp_postmeta' );
			$tries += $insert ? 1 : 0;
			return $insert;
		};

		$this->assertFalse( Deliveries::fail_paused( $id ) );

		$this->assertSame( 2, $tries, 'One retry, no more.' );
		$this->assertSame( array( 'swh_queued', null ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_a_second_deadlock_leaves_the_status_alone(): void {
		$id              = $this->seed_delivery( 'swh_queued', $this->sub['id'] );
		$tries           = 0;
		$this->db->dbh   = (object) array( 'errno' => 1213 );
		$this->db->fails = function ( $sql ) use ( &$tries ): bool {
			$insert = str_starts_with( $sql, 'INSERT INTO wp_postmeta' );
			$tries += $insert ? 1 : 0;
			return $insert;
		};

		$this->assertFalse( Deliveries::fail_paused( $id ) );

		$this->assertSame( 2, $tries, 'One retry, no more.' );

		$this->assertSame( array( 'swh_queued', null ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_store_meta_adds_the_row_when_it_is_missing(): void {
		$id = $this->seed_delivery( 'swh_sending', $this->sub['id'] );

		$this->assertTrue( $this->store_meta( $id, array( '_swh_webhook_error' => 'http_error' ), true ) );

		$this->assertSame( 'http_error', $this->meta( $id, 'error' ) );
		$this->assertSame( 1, (int) $this->db->pdo->query( "SELECT COUNT(*) FROM wp_postmeta WHERE post_id = $id AND meta_key = '_swh_webhook_error'" )->fetchColumn() );
	}

	public function test_store_meta_adds_a_missing_error_row_without_overwriting_a_pause_mark_that_appears_first(): void {
		$id = $this->seed_delivery( 'swh_sending', $this->sub['id'] );
		$this->db->before_query = function ( string $sql ) use ( $id ): void {
			if ( str_starts_with( $sql, 'INSERT INTO wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->write_meta( $id, '_swh_webhook_error', 'subscription_paused' );
			}
		};

		$this->assertTrue( $this->store_meta( $id, array( '_swh_webhook_error' => 'http_error' ), true ) );

		$this->assertSame( 'subscription_paused', $this->meta( $id, 'error' ), 'The pause mark survives.' );
	}

	public function test_pausing_with_1000_queued_deliveries_uses_few_queries(): void {
		for ( $i = 0; $i < 1000; $i++ ) {
			$this->write_meta( $this->seed_delivery( 'swh_queued', $this->sub['id'] ), '_swh_webhook_error', '' );
		}
		$before = count( $this->db->queries );

		$this->assertTrue( Deliveries::fail_queued( $this->sub['id'], 'subscription_paused' ) );

		$this->assertLessThan( 15, count( $this->db->queries ) - $before );
		$count = fn( string $sql ) => (int) $this->db->pdo->query( $sql )->fetchColumn();
		$this->assertSame( 0, $count( "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'swh_queued'" ) );
		$this->assertSame( Deliveries::KEEP_FINISHED, $count( "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'swh_failed'" ), 'Trimmed once, to the keep limit.' );
		$this->assertSame( Deliveries::KEEP_FINISHED, $count( "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key = '_swh_webhook_error' AND meta_value = 'subscription_paused'" ) );
	}

	public function test_orphan_delivery_meta_is_swept(): void {
		$id = $this->seed_delivery( 'swh_failed', $this->sub['id'] );
		foreach ( array( '_swh_webhook_code', '_swh_webhook_duration_ms', '_swh_webhook_error' ) as $key ) {
			$this->write_meta( $id, $key, '1' );
		}
		$this->db->fails = fn( $sql ) => 0 === strpos( $sql, 'DELETE FROM wp_postmeta' );
		Deliveries::delete_for_subscription( $this->sub['id'] );
		$this->db->fails = null;
		$this->assertSame( 8, count( $this->read_meta( $id ) ), 'The post is gone, its meta is left behind.' );
		$this->assertNull( $this->status_of( $id ) );
		$this->write_meta( $id, 'unrelated', 'keep' );

		Deliveries::reclaim_stale( time() );

		$this->assertSame( array( 'unrelated' ), array_keys( $this->read_meta( $id ) ) );
		$runs = count( $this->db->queries_like( 'DELETE FROM wp_postmeta WHERE meta_id IN' ) );
		Deliveries::reclaim_stale( time() );
		$this->assertCount( $runs, $this->db->queries_like( 'DELETE FROM wp_postmeta WHERE meta_id IN' ), 'Once a day.' );
	}

	public function test_a_failed_orphan_sweep_is_logged_by_code_and_retried(): void {
		$this->db->fails = fn( $sql ) => 0 === strpos( $sql, 'DELETE FROM wp_postmeta' );

		Deliveries::reclaim_stale( time() );

		$this->assertStringContainsString( 'webhook orphan_sweep_failed', $this->log() );
		$this->db->fails = null;
		$runs            = count( $this->db->queries_like( 'DELETE FROM wp_postmeta WHERE meta_id IN' ) );
		Deliveries::reclaim_stale( time() );
		$this->assertGreaterThan( $runs, count( $this->db->queries_like( 'DELETE FROM wp_postmeta WHERE meta_id IN' ) ), 'A failed sweep does not set the day marker.' );
	}

	public function test_predates_resume_is_null_when_the_state_cannot_be_read(): void {
		$id = $this->sub['id'];
		$this->store->external_write( 'swh_webhook_state_' . $id, array( 'resumed_at' => 2000 ) );
		$this->assertTrue( Deliveries::predates_resume( $id, 1999 ) );
		$this->assertFalse( Deliveries::predates_resume( $id, 2000 ), 'A tie counts as after the resume.' );
		$this->assertFalse( Deliveries::predates_resume( $id, 0 ), 'An unknown age is not a reason to fail it.' );

		$this->store->read_fails_prefix = 'swh_webhook_state_';
		$this->assertNull( Deliveries::predates_resume( $id, 1999 ), 'Unknown, not "never resumed".' );
		$this->assertNull( Subscriptions::resumed_at( $id ) );
		$this->store->read_fails_prefix = null;
		$this->assertSame( 2000, Subscriptions::resumed_at( $id ), 'A later read is not poisoned by the failed one.' );
		$this->assertFalse( Deliveries::predates_resume( $id, 2500 ) );
	}

	public function test_a_never_resumed_subscription_does_not_predate_anything(): void {
		$this->assertFalse( Deliveries::predates_resume( $this->sub['id'], 1 ) );
		$this->assertSame( 0, Subscriptions::resumed_at( $this->sub['id'] ) );
	}

	public function test_an_unreadable_resume_time_leaves_a_stored_delivery_queued(): void {
		$sub = $this->sub;
		$this->store->external_write( 'swh_webhook_state_' . $sub['id'], array( 'resumed_at' => time() + 1000 ) );
		$store = $this->store;
		$key   = 'swh_webhook_state_' . $sub['id'];
		$this->db->before_query = function ( string $sql ) use ( $store, $key ): void {
			// After the move to queued, only the resume time is read.
			if ( str_starts_with( $sql, 'SELECT post_date_gmt' ) ) {
				$store->read_fails_prefix = $key;
			}
		};

		$id = $this->enqueue();

		$this->db->before_query         = null;
		$this->store->read_fails_prefix = null;
		$this->assertSame( 'swh_queued', $this->status_of( $id ), 'Not failed as paused on a guess: the dispatcher asks again before it sends.' );
		$this->assertSame( '', (string) $this->meta( $id, 'error' ) );
	}

	public function test_settle_fails_when_the_conditional_pause_aware_meta_update_fails(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->db->fails = fn( $sql ) => str_starts_with( $sql, 'UPDATE wp_postmeta SET meta_value' ) && str_contains( $sql, '_swh_webhook_error' );
		$this->meta_write_fails = fn() => true;

		$this->assertFalse( Deliveries::reschedule( $id, time() + 60, array( 'code' => 503, 'error' => 'http_error' ) ) );

		$this->db->fails        = null;
		$this->meta_write_fails = null;
		$this->assertSame( 'swh_sending', $this->status_of( $id ), 'The row stays claimed, so the sweep settles it.' );
		$this->assertNotContains( $id, Deliveries::due( time() + 3600, 10 ), 'Nothing was queued.' );
	}

	public function test_a_pause_between_the_error_write_and_the_final_move_fails_the_row_as_paused(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$paused                 = false;
		$this->db->before_query = function ( string $sql ) use ( &$paused ): void {
			if ( ! $paused && str_starts_with( $sql, 'UPDATE wp_posts' ) && str_contains( $sql, "'swh_queued'" ) ) {
				$paused                 = true;
				$this->db->before_query = null;
				Deliveries::abandon( $this->sub['id'] );
			}
		};

		$result = Deliveries::reschedule( $id, time() + 60, array( 'code' => 503, 'error' => 'http_error' ) );

		$this->assertTrue( $paused, 'Setup: the pause landed right before the final move.' );
		$this->assertTrue( $result );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->meta( $id, 'error' ) ) );
	}

	public function test_abandon_during_finish_keeps_the_pause_reason(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->assertTrue( Deliveries::abandon( $this->sub['id'] ) ); // Paused during the send: the attempt then ends as a failure.
		$again                  = false;
		$this->db->before_query = function ( string $sql ) use ( &$again ): void {
			if ( ! $again && str_starts_with( $sql, 'UPDATE wp_posts' ) && str_contains( $sql, "'swh_failed'" ) ) {
				$again                  = true;
				$this->db->before_query = null;
				Deliveries::abandon( $this->sub['id'] ); // And once more, right before the final move.
			}
		};

		$this->assertTrue( Deliveries::reschedule( $id, time() + 60, array( 'code' => 503, 'duration_ms' => 12, 'error' => 'http_error' ) ) );

		$this->assertTrue( $again, 'Setup: the second pause landed right before the final move.' );
		$got = Deliveries::get( $id );
		$this->assertSame( array( 'swh_failed', 'subscription_paused', 503 ), array( $got['status'], $got['error'], $got['code'] ) );
		$this->assertSame( array( 0, array() ), array( Subscriptions::state( $this->sub['id'] )['failures'], $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}
}
