<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\WebhookQueueHarness;
use SWH\Webhooks\Deliveries;
use SWH\Webhooks\Events;
use SWH\Webhooks\Subscriptions;

require_once dirname( __DIR__, 2 ) . '/Support/WebhookQueueHarness.php';

/**
 * Capturing ticket events and queueing them at the end of the request (#373).
 *
 * Events are fired with do_action() and reach the listeners that Events::boot()
 * really registered.
 *
 * @covers \SWH\Webhooks\Events
 */
final class EventsTest extends TestCase {
	use WebhookQueueHarness;

	protected function setUp(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		require_once SWH_PLUGIN_DIR . 'src/Rest/V1/Schemas/Ticket.php';
		require_once SWH_PLUGIN_DIR . 'src/Rest/V1/Schemas/Reply.php';
		$this->boot_queue();
		$this->add_ticket();
		Events::boot();
	}

	protected function tearDown(): void {
		$this->shut_down_queue();
	}

	private function end_request(): void {
		do_action( 'shutdown' );
	}

	/** @return array<int, string> Queued events in queue order. */
	private function events(): array {
		return array_column( $this->bodies(), 'event' );
	}

	/** @return array<string, array{0: string, 1: array<int, mixed>, 2: string, 3: array<string, mixed>|null}> */
	public function all_eight_events(): array {
		return array(
			'created'  => array( 'swh_ticket_created', array( 42, array( 'name' => 'x' ) ), 'ticket.created', null ),
			'replied'  => array( 'swh_ticket_replied', array( 42, 7, true ), 'ticket.replied', null ),
			'status'   => array( 'swh_ticket_status_changed', array( 42, 'Open', 'Closed' ), 'ticket.status_changed', array( 'status' => array( 'from' => 'Open', 'to' => 'Closed' ) ) ),
			'assigned' => array( 'swh_ticket_assigned', array( 42, 3, 9 ), 'ticket.assigned', array( 'assignee' => array( 'from' => 3, 'to' => 9 ) ) ),
			'closed'   => array( 'swh_ticket_closed', array( 42, 'Open' ), 'ticket.closed', null ),
			'reopened' => array( 'swh_ticket_reopened', array( 42, 'Closed' ), 'ticket.reopened', null ),
			'breached' => array( 'swh_sla_breached', array( 42, 15 ), 'sla.breached', null ),
			'csat'     => array( 'swh_csat_submitted', array( 42, 5 ), 'csat.submitted', null ),
		);
	}

	/**
	 * @dataProvider all_eight_events
	 * @param array<int, mixed>         $args
	 * @param array<string, mixed>|null $changes
	 */
	public function test_hook_enqueues_expected_event( string $hook, array $args, string $event, ?array $changes ): void {
		$sub    = $this->subscribe( array( $event ) );
		$before = time();
		$this->add_reply( 7 );

		do_action( $hook, ...$args );
		$this->assertSame( array(), $this->rows(), 'Nothing is built inside the hook.' );
		$this->end_request();

		$bodies = $this->bodies();
		$this->assertCount( 1, $bodies );
		$this->assertSame( $event, $bodies[0]['event'] );
		$this->assertSame( 42, $bodies[0]['data']['id'] );
		$this->assertSame( $changes, $bodies[0]['changes'] ?? null );
		$this->assertSame( 'ticket.replied' === $event, isset( $bodies[0]['data']['reply'] ) );
		$this->assertGreaterThanOrEqual( $before, $bodies[0]['timestamp'] );
		$id  = (int) $this->rows()[0]['ID'];
		$got = Deliveries::get( $id );
		$this->assertSame( array( 'swh_queued', 42, $sub['id'] ), array( $got['status'], $got['ticket_id'], $got['subscription_id'] ) );
		$this->assertSame( 20, $this->bus->listeners[ $hook ][0]['priority'] );
	}

	public function test_unassigned_is_null_in_changes(): void {
		$this->subscribe();
		do_action( 'swh_ticket_assigned', 42, 0, 9 );
		do_action( 'swh_ticket_assigned', 42, 9, 0 );
		$this->end_request();

		$this->assertSame(
			array( array( 'assignee' => array( 'from' => null, 'to' => 9 ) ), array( 'assignee' => array( 'from' => 9, 'to' => null ) ) ),
			array_column( $this->bodies(), 'changes' )
		);
	}

	// ---- What is never sent -------------------------------------------------

	/** Controls that the same reply without the flag is sent, so the test cannot pass by accident. */
	private function assert_only_the_plain_reply_is_sent( string $meta_key, string $value ): void {
		$this->subscribe();
		$this->add_reply( 7 );
		$this->add_reply( 8 );
		do_action( 'swh_ticket_replied', 42, 7, false );
		do_action( 'swh_ticket_replied', 42, 8, false );
		// Cron notes get their flag just after the insert; what counts is the meta at the end.
		$this->comment_meta[7][ $meta_key ] = $value;
		$this->end_request();

		$this->assertSame( array( 8 ), array_map( fn( $b ) => $b['data']['reply']['id'], $this->bodies() ) );
		$this->assertSame( '', $this->log(), 'Skipping is normal, not an error.' );
	}

	public function test_internal_note_enqueues_nothing(): void {
		$this->assert_only_the_plain_reply_is_sent( '_is_internal_note', '1' );
	}

	public function test_unexpected_internal_note_value_enqueues_nothing(): void {
		$this->assert_only_the_plain_reply_is_sent( '_is_internal_note', 'yes' );
	}

	public function test_reply_is_not_sent_when_its_internal_flag_cannot_be_read(): void {
		$this->subscribe();
		$this->add_reply( 7, 42, array( '_is_internal_note' => '1' ) );
		$this->add_reply( 8 );
		do_action( 'swh_ticket_replied', 42, 7, false );
		do_action( 'swh_ticket_replied', 42, 8, false );
		// WordPress returns '' for a meta read that failed, and caches that answer. The first read here fails.
		$real = $this->comment_meta;
		unset( $this->comment_meta[7]['_is_internal_note'] );
		$this->db->comment_meta = fn() => $real;
		$this->db->fails        = fn( $sql ) => str_contains( $sql, 'wp_commentmeta' ) && str_contains( $sql, '7' );
		$this->end_request();

		$this->assertSame( array( 8 ), array_map( fn( $b ) => $b['data']['reply']['id'], $this->bodies() ) );
		$this->assertStringContainsString( 'ticket.replied', $this->log() );
	}

	public function test_internal_flag_is_read_past_a_cache_that_lost_it(): void {
		$this->subscribe();
		$this->add_reply( 7 );
		$this->db->comment_meta = fn() => array( 7 => array( '_is_internal_note' => '1' ) );
		do_action( 'swh_ticket_replied', 42, 7, false );
		$this->end_request();

		$this->assertSame( array(), $this->rows() );
	}

	public function test_status_marker_enqueues_nothing(): void {
		$this->assert_only_the_plain_reply_is_sent( '_swh_status_marker', '1' );
	}

	public function test_disabled_or_unsubscribed_enqueues_nothing(): void {
		$wanted = $this->subscribe( array( 'ticket.closed' ) );
		$this->subscribe( array( 'ticket.closed' ), false );
		$this->subscribe( array( 'ticket.created' ) );
		$paused = $this->subscribe( array( 'ticket.closed' ) );
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$this->assertTrue( Subscriptions::record_failure( $paused['id'] ) );

		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->end_request();

		$this->assertCount( 1, $this->rows() );
		$this->assertSame( $wanted['id'], Deliveries::get( (int) $this->rows()[0]['ID'] )['subscription_id'] );
	}

	public function test_nothing_is_recorded_without_an_active_subscriber(): void {
		$this->subscribe( array( 'ticket.created' ) );
		$this->subscribe( array( 'ticket.closed' ), false );
		$records = new \ReflectionProperty( Events::class, 'records' );

		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->assertSame( array(), $records->getValue() );

		do_action( 'swh_ticket_created', 42, array() );
		$this->assertCount( 1, $records->getValue() );
	}

	public function test_subscription_paused_before_the_end_of_the_request_gets_nothing(): void {
		$sub = $this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->store->external_write( 'swh_webhook_state_' . $sub['id'], array( 'auto_paused' => true ) );
		$this->end_request();

		$this->assertSame( array(), $this->rows() );
	}

	public function test_subscription_deleted_while_storing_leaves_no_delivery(): void {
		$this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->insert_filter = function ( array $args ): array {
			$this->store->external_write( 'swh_webhook_subscriptions', array() );
			return $args;
		};
		$this->end_request();

		$this->assertCount( 1, $this->inserts );
		$this->assertSame( array(), $this->rows() );
	}

	/** A failed read looks like "no subscription" but proves nothing: the history stays (#41). */
	public function test_failed_subscription_read_while_storing_keeps_the_delivery(): void {
		$this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->insert_filter = function ( array $args ): array {
			$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
			unset( $this->store->cache['swh_webhook_subscriptions'] );
			return $args;
		};
		$this->end_request();
		$this->store->read_fails_prefix = null;

		$this->assertCount( 1, $this->rows(), 'The delivery was not deleted.' );
		$this->assertSame( 'swh_queued', Deliveries::get( (int) $this->rows()[0]['ID'] )['status'] );
	}

	/** One failed read, then readable again: the delivery must not be failed as paused. */
	public function test_single_failed_subscription_read_does_not_fail_the_queue(): void {
		$this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->insert_filter = function ( array $args ): array {
			$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
			$this->store->read_fails_once   = true;
			unset( $this->store->cache['swh_webhook_subscriptions'] );
			return $args;
		};
		$this->end_request();

		$this->assertCount( 1, $this->rows() );
		$this->assertSame( 'swh_queued', Deliveries::get( (int) $this->rows()[0]['ID'] )['status'] );
	}

	public function test_subscription_paused_while_storing_fails_the_delivery(): void {
		$sub = $this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->insert_filter = function ( array $args ) use ( $sub ): array {
			$this->store->external_write( 'swh_webhook_state_' . $sub['id'], array( 'auto_paused' => true ) );
			return $args;
		};
		$this->end_request();

		$got = Deliveries::get( (int) $this->rows()[0]['ID'] );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $got['status'], $got['error'] ) );
	}

	// ---- End of request -----------------------------------------------------

	public function test_the_capture_listener_runs_after_the_commit_when_the_action_is_deferred(): void {
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketTransaction.php';
		$this->subscribe();
		// Only the queue is under test here; the transaction is covered by TicketTransactionTest.
		$stack = new \ReflectionProperty( \SWH\Concurrency\TicketTransaction::class, 'stack' );
		$stack->setValue( null, array( array( 'id' => 42, 'ticket' => 42, 'done' => false, 'queue' => array() ) ) );
		try {
			swh_do_ticket_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
			$this->end_request();
			$this->assertSame( array(), $this->events(), 'The listener has not run before the commit.' );
			$queued = $stack->getValue()[0]['queue'];
			$this->assertSame( array( array( 'swh_ticket_status_changed', array( 42, 'Open', 'Closed' ) ) ), $queued );
			do_action( $queued[0][0], ...$queued[0][1] ); // What run() replays after the COMMIT.
			$this->end_request();
			$this->assertSame( array( 'ticket.status_changed' ), $this->events() );
		} finally {
			\SWH\Concurrency\TicketTransaction::use_probe( null );
		}
	}

	public function test_created_comes_first_for_its_ticket_and_the_rest_keep_their_order(): void {
		$this->add_ticket( 43 );
		$this->subscribe();
		do_action( 'swh_ticket_closed', 43, 'Open' );
		do_action( 'swh_ticket_assigned', 42, 0, 9 );
		do_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
		do_action( 'swh_ticket_created', 42, array() );
		do_action( 'swh_ticket_reopened', 43, 'Closed' );
		$this->end_request();

		$this->assertSame(
			array( '43 ticket.closed', '42 ticket.created', '42 ticket.assigned', '42 ticket.status_changed', '43 ticket.reopened' ),
			array_map( fn( $b ) => $b['data']['id'] . ' ' . $b['event'], $this->bodies() )
		);
	}

	public function test_body_has_the_final_ticket_and_the_time_of_the_event(): void {
		$this->subscribe();
		do_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
		$records = new \ReflectionProperty( Events::class, 'records' );
		$list             = $records->getValue();
		$list[0]['at']    = 1700000000;
		$records->setValue( null, $list );
		update_post_meta( 42, '_swh_version', 9 );
		$this->end_request();

		$this->assertSame( 9, $this->bodies()[0]['data']['version'] );
		$this->assertSame( 1700000000, $this->bodies()[0]['timestamp'] );
	}

	public function test_rolled_back_ticket_sends_nothing_quietly(): void {
		$this->add_ticket( 43 );
		$this->subscribe();
		do_action( 'swh_ticket_assigned', 43, 0, 9 );
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->db->pdo->exec( 'DELETE FROM wp_posts WHERE ID = 43' );
		$this->end_request();

		$this->assertSame( array( 'ticket.closed' ), $this->events() );
		$this->assertSame( '', $this->log() );
	}

	public function test_second_flush_sends_nothing_again(): void {
		$this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->end_request();
		$this->end_request();

		$this->assertCount( 1, $this->rows() );
	}

	public function test_event_fired_by_another_shutdown_handler_is_kept(): void {
		$this->subscribe();
		add_action( 'shutdown', fn() => do_action( 'swh_ticket_closed', 42, 'Open' ), 999 );
		$this->end_request();

		$this->assertSame( array( 'ticket.closed' ), $this->events() );
	}

	public function test_failure_listener_that_fires_events_cannot_loop_forever(): void {
		$sub = $this->subscribe();
		for ( $i = 0; $i < 1000; $i++ ) {
			$id = $this->db->seed( 'wp_posts', array( 'post_type' => Deliveries::POST_TYPE, 'post_status' => 'swh_queued' ) );
			$this->write_meta( $id, '_swh_webhook_subscription_id', $sub['id'] );
		}
		$calls = 0;
		add_action( 'swh_webhook_failed', function () use ( &$calls ): void {
			if ( ++$calls > 50 ) {
				throw new \LogicException( 'endless' );
			}
			do_action( 'swh_ticket_closed', 42, 'Open' );
		}, 10, 4 );

		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->end_request();

		$this->assertSame( 3, $calls );
	}

	public function test_one_delivery_per_matching_subscription_without_rebuilding_or_rechecking(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->subscribe();
		}
		$this->store->calls = array();
		for ( $i = 0; $i < 20; $i++ ) {
			do_action( 'swh_ticket_status_changed', 42, 'a' . $i, 'b' . $i );
		}
		$fresh_reads = count( array_filter( $this->store->calls_to( 'wp_cache_delete' ), fn( $c ) => 'swh_webhook_subscriptions' === $c[1] ) );
		$this->assertLessThanOrEqual( 3, $fresh_reads, 'Bulk actions must not query once per subscription per event.' );

		$this->end_request();

		$this->assertCount( 60, $this->rows() );
		$fresh_reads = count( array_filter( $this->store->calls_to( 'wp_cache_delete' ), fn( $c ) => 'swh_webhook_subscriptions' === $c[1] ) );
		$this->assertLessThanOrEqual( 9, $fresh_reads );
	}

	// ---- Nothing escapes ----------------------------------------------------

	public function test_listener_exception_does_not_escape(): void {
		$this->subscribe();
		$this->store->before_get = function (): void {
			throw new \LogicException( 'secret detail' );
		};

		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->store->before_get = null;

		$this->assertStringContainsString( 'ticket.closed', $this->log() );
		$this->assertStringContainsString( 'LogicException', $this->log() );
		$this->assertStringNotContainsString( 'secret detail', $this->log() );
	}

	public function test_malformed_hook_arguments_do_not_break_the_caller(): void {
		$this->subscribe();
		do_action( 'swh_ticket_replied' );
		do_action( 'swh_ticket_replied', array(), new \stdClass(), null );
		do_action( 'swh_ticket_replied', 42, new \stdClass(), null );
		do_action( 'swh_ticket_status_changed', 'abc', 'Open', 'Closed' );
		do_action( 'swh_ticket_status_changed', 42, array(), null );
		do_action( 'swh_ticket_assigned', '42', '0', '9' );
		$this->end_request();

		$this->assertSame( array( 'ticket.assigned' ), $this->events(), 'Numeric strings are fine; the rest is ignored.' );
		$this->assertSame( '', $this->log() );
	}

	public function test_one_failing_delivery_does_not_stop_the_others(): void {
		$this->subscribe();
		$this->subscribe();
		$calls               = 0;
		$this->insert_filter = function ( array $args ) use ( &$calls ): array {
			if ( 2 === ++$calls ) {
				throw new \DomainException( 'customer@example.com' );
			}
			return $args;
		};
		do_action( 'swh_ticket_closed', 42, 'Open' );
		do_action( 'swh_csat_submitted', 42, 5 );
		$this->end_request();

		$this->assertSame( array( 'ticket.closed', 'csat.submitted', 'csat.submitted' ), $this->events() );
		$this->assertSame( 1, substr_count( $this->log(), 'DomainException' ) );
		$this->assertStringContainsString( 'ticket.closed', $this->log() );
		$this->assertStringNotContainsString( 'customer@example.com', $this->log() );
	}

	public function test_flush_survives_a_failing_options_read(): void {
		$this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		$this->store->before_get = function (): void {
			throw new \LogicException( 'x' );
		};
		$this->end_request();
		$this->store->before_get = null;

		$this->assertSame( array(), $this->rows() );
		$this->assertStringContainsString( 'LogicException', $this->log() );
	}

	// ---- Ticket deletion ----------------------------------------------------

	public function test_deleting_ticket_deletes_its_deliveries(): void {
		$this->add_ticket( 43 );
		$this->subscribe();
		do_action( 'swh_ticket_closed', 42, 'Open' );
		do_action( 'swh_ticket_closed', 43, 'Open' );
		$this->end_request();
		$this->assertCount( 2, $this->rows() );

		do_action( 'before_delete_post', 42, get_post( 42 ) );

		$this->assertSame( array( 43 ), array_map( fn( $r ) => (int) $r['post_parent'], $this->rows() ) );
	}

	public function test_delivery_stored_while_the_ticket_was_being_deleted_is_swept(): void {
		$sub  = $this->subscribe();
		$post = get_post( 42 );
		do_action( 'before_delete_post', 42, $post );
		$id = Deliveries::enqueue( $sub, 'ticket.closed', 42, 1700000000, array() ); // Another request.
		$this->assertGreaterThan( 0, $id, 'The delivery was stored.' );
		$this->assertSame( array( $id ), array_map( fn( $r ) => (int) $r['ID'], $this->rows() ), 'It exists until the second hook.' );
		do_action( 'deleted_post', 42, $post );

		$this->assertSame( array(), $this->rows(), 'The deleted_post sweep removed that same delivery.' );
		$this->assertNull( Deliveries::get( $id ) );
	}

	public function test_deleting_another_post_type_runs_no_delivery_query(): void {
		$page = $this->db->seed( 'wp_posts', array( 'post_type' => 'page' ) );
		$sub  = $this->subscribe();
		$id   = Deliveries::enqueue( $sub, 'ticket.closed', 42, 1700000000, array() );
		$this->set_column( $id, 'post_parent', $page );
		$this->db->queries = array();

		do_action( 'before_delete_post', $page, get_post( $page ) );

		$this->assertSame( array(), $this->db->queries );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_forget_ticket_logs_when_the_cleanup_fails(): void {
		$sub = $this->subscribe();
		Deliveries::enqueue( $sub, 'ticket.closed', 42, 1700000000, array() );
		$this->db->fails = fn( $sql ) => str_starts_with( $sql, 'DELETE FROM wp_posts' );

		do_action( 'before_delete_post', 42, get_post( 42 ) );

		$this->db->fails = null;
		$this->assertCount( 1, $this->rows(), 'The delivery is still listed, not "done".' );
		$this->assertStringContainsString( 'Simple WP Helpdesk: webhook deliveries of ticket 42 could not be deleted.', $this->log() );
	}
}
