<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\WebhookHttpHarness;
use SWH\Tests\Support\WebhookQueueHarness;
use SWH\Webhooks\Deliveries;
use SWH\Webhooks\Dispatcher;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/WebhookQueueHarness.php';
require_once dirname( __DIR__, 2 ) . '/Support/WebhookHttpHarness.php';

/**
 * Sending, retries, pausing, test pings and redelivery (#373).
 *
 * The real Deliveries, Subscriptions, Signer and Transport run; only the network,
 * the database engine, WordPress and the clock are stand-ins. Tests assert on
 * what reached the wire and what is stored.
 *
 * @covers \SWH\Webhooks\Dispatcher
 */
final class DispatcherTest extends TestCase {
	use WebhookQueueHarness;

	private WebhookHttpHarness $http;

	/** @var array<string, mixed> */
	private array $sub;

	/** What the sender's clock says. */
	private int $now;

	/** @var array<int, array<int, mixed>> Cron calls: [ function, ...arguments ]. */
	private array $cron = array();

	/** @var int|false Next run of the cron event. */
	private $scheduled = false;

	protected function setUp(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		$this->boot_queue();
		$this->http      = WebhookHttpHarness::start();
		$this->http->dns = array(
			'hooks.example.com' => array( array( '93.184.216.34' ), array() ),
			'new.example.com'   => array( array( '93.184.216.34' ), array() ),
		);
		// A little ahead of the real clock, which Deliveries::enqueue() uses.
		$this->now = time() + 10;
		Dispatcher::use_clock( fn() => $this->now );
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
		$this->add_ticket();
		$this->sub = $this->subscribe();
	}

	protected function tearDown(): void {
		Dispatcher::use_clock( null );
		WebhookHttpHarness::stop();
		$this->shut_down_queue();
	}

	private function enqueue( ?array $sub = null, string $event = 'ticket.created', int $ticket_id = 42 ): int {
		return Deliveries::enqueue( $sub ?? $this->sub, $event, $ticket_id, 1700000000, array( 'id' => $ticket_id ) );
	}

	/** Answer with these status codes in turn; the last one repeats. Optionally each request takes some seconds. */
	private function answer( array $codes, int $seconds = 0 ): void {
		$this->http->response = function () use ( &$codes, $seconds ): array {
			$this->now += $seconds;
			$code       = count( $codes ) > 1 ? array_shift( $codes ) : $codes[0];
			return array( 'response' => array( 'code' => $code ) );
		};
	}

	/** @return array<int, string> Delivery IDs that reached the wire, in order. */
	private function sent_ids(): array {
		return array_map( fn( $r ) => $r['args']['headers']['X-SWH-Delivery-ID'], $this->http->sent );
	}

	private function uuid( int $id ): string {
		return (string) ( $this->read_meta( $id )['_swh_webhook_delivery_id'][0] ?? '' );
	}

	/** @return array<int, mixed> Status, code, error and attempts as stored. */
	private function result_of( int $id ): array {
		$meta = $this->read_meta( $id );
		return array( $this->status_of( $id ), (int) $meta['_swh_webhook_code'][0], $meta['_swh_webhook_error'][0], (int) $meta['_swh_webhook_attempts'][0] );
	}

	private function failures( ?array $sub = null ): int {
		return Subscriptions::state( ( $sub ?? $this->sub )['id'] )['failures'];
	}

	/** Change the stored subscription the way another process would, past this process's cache. */
	private function edit_elsewhere( array $sub, array $changes ): void {
		$all = $this->store->options['swh_webhook_subscriptions'];
		foreach ( $all as $i => $entry ) {
			if ( $entry['id'] === $sub['id'] ) {
				$all[ $i ] = array_merge( $entry, $changes );
			}
		}
		$this->store->external_write( 'swh_webhook_subscriptions', $all );
	}

	private function delete_elsewhere( array $sub ): void {
		$this->store->external_write( 'swh_webhook_subscriptions', array_values( array_filter( $this->store->options['swh_webhook_subscriptions'], fn( $s ) => $s['id'] !== $sub['id'] ) ) );
	}

	// ---- Sending ------------------------------------------------------------

	public function test_due_delivery_is_sent_signed_and_marked_delivered(): void {
		$id = $this->enqueue();

		Dispatcher::run();

		$this->assertCount( 1, $this->http->sent );
		$args = $this->http->sent[0]['args'];
		$this->assertSame( 'https://hooks.example.com/x', strtok( $this->http->sent[0]['url'], '#' ) );
		$this->assertSame( Deliveries::get( $id )['body'], $args['body'] );
		$this->assertSame( (string) $this->now, $args['headers']['X-SWH-Timestamp'] );
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $this->now . '.' . $args['body'], $this->sub['secret'] ), $args['headers']['X-SWH-Signature'] );
		$this->assertSame( array( 'ticket.created', $this->sub['id'] ), array( $args['headers']['X-SWH-Event'], $args['headers']['X-SWH-Subscription-ID'] ) );
		$this->assertSame( array( 'swh_delivered', 200, '', 1 ), $this->result_of( $id ) );
		$this->assertTrue( Subscriptions::state( $this->sub['id'] )['ever_delivered'] );
	}

	public function test_retry_schedule_then_final_failure(): void {
		$id = $this->enqueue();
		$this->answer( array( 503 ), 7 );

		foreach ( array( 60, 300, 1800, 7200, 21600 ) as $n => $delay ) {
			Dispatcher::run();
			$this->assertSame( array( 'swh_queued', 503, 'http_503', $n + 1 ), $this->result_of( $id ) );
			$next = Deliveries::get( $id )['next_attempt_at'];
			$this->assertSame( $this->now + $delay, $next, 'Measured from the end of the attempt, which took 7 seconds.' );

			$this->now = $next - 1;
			Dispatcher::run();
			$this->assertCount( $n + 1, $this->http->sent, 'Not before its time.' );
			$this->now = $next;
		}
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );

		Dispatcher::run();

		$this->assertCount( 6, $this->http->sent );
		$this->assertSame( array( 'swh_failed', 503, 'http_503', 6 ), $this->result_of( $id ) );
		$this->assertSame( 1, $this->failures(), 'Once per delivery, not once per attempt.' );
		$this->assertSame( array( array( $this->uuid( $id ), $this->sub['id'], 'ticket.created', 'http_503' ) ), $this->bus->calls_to( 'swh_webhook_failed' ) );
		$this->now += 100000;
		Dispatcher::run();
		$this->assertCount( 6, $this->http->sent );
	}

	public function test_retries_send_same_body_and_delivery_id_with_new_timestamp(): void {
		$this->enqueue();
		$this->answer( array( 503, 429, 200 ) );
		Dispatcher::run();
		$this->now += 60;
		Dispatcher::run();
		$secret     = Subscriptions::regenerate_secret( $this->sub['id'] );
		$this->now += 300;
		Dispatcher::run();

		$this->assertCount( 3, $this->http->sent );
		$args = array_column( $this->http->sent, 'args' );
		$this->assertCount( 1, array_unique( array_column( $args, 'body' ) ) );
		$this->assertCount( 1, array_unique( $this->sent_ids() ) );
		$times = array_map( fn( $a ) => (int) $a['headers']['X-SWH-Timestamp'], $args );
		$this->assertSame( array( $this->now - 360, $this->now - 300, $this->now ), $times );
		$secrets = array( $this->sub['secret'], $this->sub['secret'], $secret );
		foreach ( $args as $i => $a ) {
			$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $times[ $i ] . '.' . $a['body'], $secrets[ $i ] ), $a['headers']['X-SWH-Signature'], "attempt $i uses the secret of that moment" );
		}
	}

	public function test_permanent_failure_is_not_retried(): void {
		$id = $this->enqueue();
		$this->answer( array( 404 ) );

		Dispatcher::run();
		$this->now += 100000;
		Dispatcher::run();

		$this->assertCount( 1, $this->http->sent );
		$this->assertSame( array( 'swh_failed', 404, 'http_404', 1 ), $this->result_of( $id ) );
		$this->assertSame( 1, $this->failures() );
		$this->assertSame( array( array( $this->uuid( $id ), $this->sub['id'], 'ticket.created', 'http_404' ) ), $this->bus->calls_to( 'swh_webhook_failed' ) );
	}

	public function test_success_resets_the_failure_count_even_after_retries(): void {
		Subscriptions::record_failure( $this->sub['id'] );
		Subscriptions::record_failure( $this->sub['id'] );
		$id = $this->enqueue();
		$this->answer( array( 503, 200 ) );

		Dispatcher::run();
		$this->assertSame( 2, $this->failures(), 'A retry says nothing yet.' );
		$this->now += 60;
		Dispatcher::run();

		$this->assertSame( array( 'swh_delivered', 200, '', 2 ), $this->result_of( $id ) );
		$this->assertSame( 0, $this->failures() );
	}

	public function test_body_that_cannot_be_read_fails_for_good(): void {
		$id = $this->enqueue();
		$this->set_column( $id, 'post_content', '***' );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 0, 'invalid_body', 1 ), $this->result_of( $id ) );
		$this->assertSame( 1, $this->failures() );
		$this->assertSame( 'invalid_body', $this->bus->calls_to( 'swh_webhook_failed' )[0][3] );
	}

	public function test_delivery_that_lost_its_subscription_id_is_failed_not_looped(): void {
		$id = $this->enqueue();
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE post_id = $id AND meta_key = '_swh_webhook_subscription_id'" );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 0, 'invalid_delivery', 1 ), $this->result_of( $id ) );
	}

	public function test_exception_while_sending_is_a_retry_and_does_not_stop_the_run(): void {
		$first  = $this->enqueue();
		$second = $this->enqueue();
		$calls  = 0;
		$this->http->response = function () use ( &$calls ): array {
			if ( 1 === ++$calls ) {
				throw new \DomainException( 'customer@example.com ' . $this->sub['secret'] );
			}
			return array( 'response' => array( 'code' => 200 ) );
		};

		Dispatcher::run();

		$this->assertSame( array( 'swh_queued', 0, 'exception', 1 ), $this->result_of( $first ) );
		$this->assertSame( $this->now + 60, Deliveries::get( $first )['next_attempt_at'] );
		$this->assertSame( 'swh_delivered', $this->status_of( $second ) );
		$this->assertStringContainsString( 'ticket.created', $this->log() );
		$this->assertStringContainsString( 'DomainException', $this->log() );
		$this->assertStringNotContainsString( 'customer@', $this->log() );
		$this->assertStringNotContainsString( 'swhs_', $this->log() );
	}

	public function test_exception_while_storing_a_result_does_not_stop_the_run(): void {
		$first                  = $this->enqueue();
		$second                 = $this->enqueue();
		$this->meta_write_fails = function ( int $post, string $key ) use ( $first ): bool {
			if ( $post === $first && '_swh_webhook_code' === $key ) {
				throw new \DomainException( 'private detail' );
			}
			return false;
		};

		Dispatcher::run();

		$this->assertSame( 'swh_sending', $this->status_of( $first ), 'It is retried once its claim is stale.' );
		$this->assertSame( 'swh_delivered', $this->status_of( $second ) );
		$this->assertStringContainsString( 'DomainException', $this->log() );
		$this->assertStringNotContainsString( 'private detail', $this->log() );
	}

	// ---- The run ------------------------------------------------------------

	public function test_run_stops_starting_work_after_thirty_seconds(): void {
		$ids = array( $this->enqueue(), $this->enqueue(), $this->enqueue() );
		$this->answer( array( 200 ), 15 );

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $ids[0] ), $this->uuid( $ids[1] ) ), $this->sent_ids(), 'The second starts at 15 seconds and may finish; a third would start at 30.' );
		$this->assertSame( 'swh_delivered', $this->status_of( $ids[1] ) );
		$this->assertSame( array( 'swh_queued', 0, '', 0 ), $this->result_of( $ids[2] ) );
		Dispatcher::run();
		$this->assertCount( 3, $this->http->sent, 'The next run goes on.' );
	}

	public function test_time_spent_on_stale_deliveries_counts_toward_the_budget(): void {
		$this->enqueue();
		$this->db->before_query = function ( string $sql ): void {
			if ( str_contains( $sql, "post_status = 'swh_sending' AND post_modified_gmt <" ) ) {
				$this->now += 30;
			}
		};

		Dispatcher::run();

		$this->assertSame( array(), $this->http->sent );
	}

	public function test_run_sends_at_most_fifty(): void {
		for ( $i = 0; $i < 55; $i++ ) {
			$this->enqueue();
		}

		Dispatcher::run();
		$this->assertCount( 50, $this->http->sent );
		Dispatcher::run();
		$this->assertCount( 55, array_unique( $this->sent_ids() ) );
	}

	public function test_stale_delivery_is_reclaimed_and_sent_in_the_same_run(): void {
		$id = $this->enqueue();
		Deliveries::claim( $id );
		$this->now += 400;

		Dispatcher::run();

		$this->assertSame( array( 'swh_delivered', 200, '', 2 ), $this->result_of( $id ) );
	}

	public function test_overlapping_run_sends_nothing_twice(): void {
		$ids   = array( $this->enqueue(), $this->enqueue(), $this->enqueue() );
		$codes = array( $this->uuid( $ids[0] ) => 200, $this->uuid( $ids[1] ) => 503, $this->uuid( $ids[2] ) => 200 );
		$depth = 0;
		$this->http->response = function ( $http ) use ( &$depth, $codes ): array {
			$request = $http->sent[ count( $http->sent ) - 1 ];
			if ( 1 === ++$depth ) {
				Dispatcher::run(); // Cron starts again while the first request is still open.
			}
			return array( 'response' => array( 'code' => $codes[ $request['args']['headers']['X-SWH-Delivery-ID'] ] ) );
		};

		Dispatcher::run();

		$this->assertSame( '', $this->log() );
		$this->assertSame( array_map( fn( $id ) => $this->uuid( $id ), $ids ), $this->sent_ids(), 'The first run must also leave the one that the second run rescheduled.' );
		$this->assertSame( array( 'swh_delivered', 'swh_queued', 'swh_delivered' ), array_map( fn( $id ) => $this->status_of( $id ), $ids ) );
		$this->assertSame( 1, $this->result_of( $ids[1] )[3] );
	}

	// ---- Changes while a run is busy ----------------------------------------

	public function test_delivery_for_deleted_subscription_is_not_sent(): void {
		$other = $this->subscribe();
		$mine  = array( $this->enqueue(), $this->enqueue() );
		$kept  = $this->enqueue( $other );
		$this->delete_elsewhere( $this->sub );

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $kept ) ), $this->sent_ids() );
		$this->assertSame( array( null, null ), array_map( fn( $id ) => $this->status_of( $id ), $mine ) );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
	}

	/** @return array<string, array{0: array<string, bool>, 1: array<string, bool>}> */
	public function ways_to_be_paused(): array {
		return array(
			'disabled'    => array( array( 'enabled' => false ), array() ),
			'auto-paused' => array( array(), array( 'auto_paused' => true ) ),
		);
	}

	/** @dataProvider ways_to_be_paused */
	public function test_delivery_for_paused_subscription_is_failed_quietly( array $changes, array $state ): void {
		$ids = array( $this->enqueue(), $this->enqueue() );
		$this->edit_elsewhere( $this->sub, $changes );
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], $state );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		foreach ( $ids as $id ) {
			$this->assertSame( array( 'swh_failed', 0, 'subscription_paused', 0 ), $this->result_of( $id ) );
		}
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	public function test_auto_pause_fails_remaining_queue(): void {
		$this->store->seed( 'swh_webhook_pause_threshold', 2 );
		$other = $this->subscribe();
		$mine  = array( $this->enqueue(), $this->enqueue(), $this->enqueue(), $this->enqueue() );
		$kept  = $this->enqueue( $other );
		$this->answer( array( 410, 410, 200 ) );

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $mine[0] ), $this->uuid( $mine[1] ), $this->uuid( $kept ) ), $this->sent_ids() );
		$this->assertSame( array( 'http_410', 'http_410', 'subscription_paused', 'subscription_paused' ), array_map( fn( $id ) => $this->result_of( $id )[2], $mine ) );
		$this->assertTrue( Subscriptions::state( $this->sub['id'] )['auto_paused'] );
		$this->assertCount( 2, $this->bus->calls_to( 'swh_webhook_failed' ), 'Not for the ones failed by the pause.' );
		$this->assertSame( 'swh_delivered', $this->status_of( $kept ) );
	}

	public function test_auto_pause_also_fails_deliveries_waiting_for_a_retry(): void {
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$this->enqueue();
		$waiting = $this->enqueue();
		$this->write_meta( $waiting, '_swh_webhook_next_attempt_at', $this->now + 7200 );
		$this->answer( array( 410 ) );

		Dispatcher::run();

		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $waiting ), $this->result_of( $waiting )[2] ) );
	}

	public function test_url_and_secret_changed_during_a_run_are_used_for_the_next_delivery(): void {
		$this->enqueue();
		$this->enqueue();
		$secret               = 'swhs_' . str_repeat( 'N', 40 );
		$this->http->response = function () use ( $secret ): array {
			$this->edit_elsewhere( $this->sub, array( 'target_url' => 'https://new.example.com/y', 'secret' => $secret ) );
			return array( 'response' => array( 'code' => 200 ) );
		};

		Dispatcher::run();

		$second = $this->http->sent[1];
		$this->assertSame( 'https://new.example.com/y', strtok( $second['url'], '#' ) );
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $this->now . '.' . $second['args']['body'], $secret ), $second['args']['headers']['X-SWH-Signature'] );
	}

	/** Run a callback once, right after the claim of a delivery. */
	private function after_claim( callable $callback ): void {
		$claimed                = false;
		$this->db->before_query = function ( string $sql ) use ( &$claimed, $callback ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_sending'" ) ) {
				$claimed = true;
			} elseif ( $claimed ) {
				$this->db->before_query = null;
				$callback();
			}
		};
	}

	public function test_subscription_disabled_right_after_the_claim_is_not_sent_to(): void {
		$id = $this->enqueue();
		$this->after_claim( fn() => $this->edit_elsewhere( $this->sub, array( 'enabled' => false ) ) );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ) );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	public function test_subscription_deleted_right_after_the_claim_is_not_sent_to(): void {
		$id = $this->enqueue();
		$this->after_claim( fn() => $this->delete_elsewhere( $this->sub ) );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertNull( $this->status_of( $id ) );
	}

	public function test_ticket_deleted_right_after_the_claim_is_skipped(): void {
		$this->add_ticket( 43 );
		$id   = $this->enqueue();
		$next = $this->enqueue( null, 'ticket.created', 43 );
		$this->after_claim( fn() => Deliveries::delete_for_ticket( 42 ) );

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $next ) ), $this->sent_ids() );
		$this->assertNull( $this->status_of( $id ) );
		$this->assertSame( array(), $this->read_meta( $id ) );
		$this->assertSame( '', $this->log() );
	}

	public function test_ticket_deleted_while_sending_is_not_counted_as_a_failure(): void {
		$id                   = $this->enqueue();
		$this->http->response = function (): array {
			Deliveries::delete_for_ticket( 42 );
			return array( 'response' => array( 'code' => 404 ) );
		};

		Dispatcher::run();

		$this->assertCount( 1, $this->http->sent );
		$this->assertSame( array(), $this->read_meta( $id ) );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ), 'Whoever took the delivery over reports it.' );
	}

	public function test_retry_is_not_left_queued_when_paused_or_deleted_while_sending(): void {
		$other                = $this->subscribe();
		$paused               = $this->enqueue();
		$deleted              = $this->enqueue( $other );
		$this->http->response = function ( $http ) use ( $other ): array {
			if ( 1 === count( $http->sent ) ) {
				$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
			} else {
				$this->delete_elsewhere( $other );
			}
			return array( 'response' => array( 'code' => 503 ) );
		};

		Dispatcher::run();

		$this->assertCount( 2, $this->http->sent );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $paused ), $this->result_of( $paused )[2] ), 'Nothing would ever send it: the cron event goes away with the last enabled subscription.' );
		$this->assertNull( $this->status_of( $deleted ) );
	}

	/** @return array<string, array{0: string}> */
	public function unreadable_options(): array {
		return array( 'subscriptions' => array( 'swh_webhook_subscriptions' ), 'state' => array( 'swh_webhook_state_' ) );
	}

	/** @dataProvider unreadable_options */
	public function test_database_error_is_not_mistaken_for_a_deleted_or_active_subscription( string $option ): void {
		$id                             = $this->enqueue();
		$this->store->read_fails_prefix = $option;

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_queued', 0, '', 0 ), $this->result_of( $id ) );
		$this->store->read_fails_prefix = null;
		Dispatcher::run();
		$this->assertSame( 'swh_delivered', $this->status_of( $id ) );
	}

	public function test_database_error_after_the_claim_is_a_retry(): void {
		$id = $this->enqueue();
		$this->after_claim( function (): void {
			$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
		} );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_queued', 0, 'subscription_unreadable', 1 ), $this->result_of( $id ) );
	}

	public function test_meta_that_cannot_be_read_after_the_claim_is_a_retry(): void {
		$id                     = $this->enqueue();
		$this->db->before_query = function ( string $sql ): void {
			// From the read after the claim until the result is stored.
			if ( str_starts_with( $sql, 'SELECT ID, post_content' ) ) {
				$this->meta_reads_fail = 'swh_sending' === $this->rows()[0]['post_status'];
			}
		};

		Dispatcher::run();
		$this->meta_reads_fail  = false;
		$this->db->before_query = null;

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_queued', 0, 'delivery_unreadable', 1 ), $this->result_of( $id ) );
		$this->now += 60;
		Dispatcher::run();
		$this->assertSame( 'swh_delivered', $this->status_of( $id ) );
	}

	// ---- Cron event ---------------------------------------------------------

	public function test_boot_registers_the_schedule_and_the_handlers_on_every_request(): void {
		Dispatcher::boot();

		$this->assertSame( array( Dispatcher::class, 'run' ), $this->bus->listeners['swh_webhook_dispatch'][0]['callback'] );
		$this->assertSame( array( Dispatcher::class, 'sync_schedule' ), $this->bus->listeners['admin_init'][0]['callback'] );
		$filter = $this->bus->listeners['cron_schedules'][0]['callback'];
		$this->assertSame( 60, $filter( array( 'hourly' => array( 'interval' => 3600, 'display' => 'x' ) ) )['swh_every_minute']['interval'] );
		$this->assertArrayHasKey( 'hourly', $filter( array( 'hourly' => array( 'interval' => 3600, 'display' => 'x' ) ) ) );
		$this->assertSame( array( 'swh_every_minute' ), array_keys( $filter( null ) ) );

		$main = (string) file_get_contents( SWH_PLUGIN_DIR . 'simple-wp-helpdesk.php' );
		$boot = strpos( $main, '\SWH\Webhooks\Dispatcher::boot();' );
		$this->assertNotFalse( $boot );
		$this->assertLessThan( strpos( $main, "if ( is_admin() ) {" ), $boot, 'Cron requests are not admin requests.' );
	}

	public function test_schedule_exists_only_with_enabled_subscription(): void {
		Dispatcher::sync_schedule();
		$this->assertSame( array( array( 'schedule', $this->now, 'swh_every_minute', 'swh_webhook_dispatch' ) ), $this->cron );
		Dispatcher::sync_schedule();
		$this->assertCount( 1, $this->cron, 'Already scheduled.' );

		// An auto-pause keeps the event: deliveries left by a crash still have to be reclaimed.
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$this->assertTrue( Subscriptions::record_failure( $this->sub['id'] ) );
		Dispatcher::sync_schedule();
		$this->assertCount( 1, $this->cron );

		Subscriptions::update( $this->sub['id'], array( 'enabled' => false ) );
		Dispatcher::sync_schedule();
		$this->assertSame( array( 'clear', 'swh_webhook_dispatch' ), $this->cron[1] );
		Dispatcher::sync_schedule();
		$this->assertCount( 2, $this->cron, 'Nothing to clear.' );
	}

	// ---- Pausing by hand ----------------------------------------------------

	public function test_disabling_saves_first_then_fails_the_queue(): void {
		$id                     = $this->enqueue();
		$enabled                = array();
		$this->scheduled        = 1;
		$this->db->before_query = function ( string $sql ) use ( &$enabled ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_failed'" ) ) {
				$enabled[] = $this->store->options['swh_webhook_subscriptions'][0]['enabled'];
			}
		};

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], false ) );

		$this->assertSame( array( false ), $enabled, 'The other order lets an event in between stay queued.' );
		$this->assertSame( array( 'swh_failed', 0, 'subscription_paused', 0 ), $this->result_of( $id ) );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
		$this->assertSame( array( array( 'clear', 'swh_webhook_dispatch' ) ), $this->cron );

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );
		$this->assertTrue( Subscriptions::is_active( $this->sub['id'] ) );
		$this->assertSame( 'schedule', $this->cron[1][0] );
	}

	public function test_disabling_changes_nothing_when_the_save_fails(): void {
		$id                       = $this->enqueue();
		$this->scheduled          = 1;
		$this->store->writes_fail = true;

		$this->assertFalse( Dispatcher::set_enabled( $this->sub['id'], false ) );
		$this->assertFalse( Dispatcher::set_enabled( '99999999-9999-4999-8999-999999999999', false ) );

		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
		$this->assertSame( array(), $this->cron );
	}

	// ---- Test ping ----------------------------------------------------------

	public function test_ping_is_sent_at_once_signed_and_logged(): void {
		Subscriptions::record_failure( $this->sub['id'] );

		$result = Dispatcher::ping( $this->sub['id'] );

		$this->assertSame( array( 'outcome', 'code', 'duration_ms', 'error' ), array_keys( $result ) );
		$this->assertSame( array( 'delivered', 200, '' ), array( $result['outcome'], $result['code'], $result['error'] ) );
		$args = $this->http->sent[0]['args'];
		$body = json_decode( $args['body'], true );
		$this->assertSame( array( 'ping', $this->now, $args['headers']['X-SWH-Delivery-ID'] ), array( $body['event'], $body['timestamp'], $body['delivery_id'] ) );
		$this->assertSame( array( 'site_url' => 'https://example.com', 'plugin_version' => SWH_VERSION, 'message' => 'Test delivery from Simple WP Helpdesk' ), $body['data'] );
		$this->assertSame( 'sha256=' . hash_hmac( 'sha256', $this->now . '.' . $args['body'], $this->sub['secret'] ), $args['headers']['X-SWH-Signature'] );
		$id = (int) $this->rows()[0]['ID'];
		$this->assertSame( array( 'swh_delivered', 200, '', 1 ), $this->result_of( $id ) );
		$this->assertSame( 0, Deliveries::get( $id )['ticket_id'] );
		$state = Subscriptions::state( $this->sub['id'] );
		$this->assertSame( array( true, 1 ), array( $state['ever_delivered'], $state['failures'] ), 'Proves the receiver works, but leaves the count alone.' );
	}

	/** @dataProvider ways_to_be_paused */
	public function test_ping_works_while_paused( array $changes, array $state ): void {
		$this->edit_elsewhere( $this->sub, $changes );
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], $state );

		$this->assertSame( 'delivered', Dispatcher::ping( $this->sub['id'] )['outcome'] );
		$this->assertCount( 1, $this->http->sent );
		$this->assertFalse( Subscriptions::is_active( $this->sub['id'] ) );
	}

	public function test_ping_failure_does_not_count_toward_pause(): void {
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$this->answer( array( 503 ) );

		$result = Dispatcher::ping( $this->sub['id'] );

		$this->assertSame( array( 'failed', 503, 'http_503' ), array( $result['outcome'], $result['code'], $result['error'] ), 'Not "retry": nothing will retry it.' );
		$this->assertSame( array( 'swh_failed', 503, 'http_503', 1 ), $this->result_of( (int) $this->rows()[0]['ID'] ) );
		$this->now += 100000;
		Dispatcher::run();
		$this->assertCount( 1, $this->http->sent );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
		$this->assertTrue( Subscriptions::is_active( $this->sub['id'] ) );
	}

	public function test_cron_at_the_same_moment_cannot_send_the_ping_again(): void {
		$runs                   = 0;
		$busy                   = false;
		$this->db->before_query = function () use ( &$runs, &$busy ): void {
			if ( ! $busy ) {
				$busy = true;
				++$runs;
				Dispatcher::run();
				$busy = false;
			}
		};

		Dispatcher::ping( $this->sub['id'] );

		$this->assertGreaterThan( 3, $runs );
		$this->assertCount( 1, $this->http->sent );
		$this->assertSame( 1, $this->result_of( (int) $this->rows()[0]['ID'] )[3] );
	}

	public function test_queued_ping_is_tried_once_by_the_run(): void {
		$id = Deliveries::enqueue( $this->sub, 'ping', 0, 1700000000, array() );
		$this->answer( array( 503 ) );

		Dispatcher::run();

		$this->assertSame( array( 'swh_failed', 503, 'http_503', 1 ), $this->result_of( $id ) );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	public function test_ping_reports_what_went_wrong_and_never_throws(): void {
		$this->assertSame( array( 'outcome' => 'failed', 'code' => 0, 'duration_ms' => 0, 'error' => 'unknown_subscription' ), Dispatcher::ping( '99999999-9999-4999-8999-999999999999' ) );

		$this->insert_filter = fn() => 0;
		$this->assertSame( array( 'failed', 'save_failed' ), array( Dispatcher::ping( $this->sub['id'] )['outcome'], Dispatcher::ping( $this->sub['id'] )['error'] ) );
		$this->assertSame( array(), $this->http->posts );

		$this->insert_filter  = null;
		$this->http->response = function (): void {
			throw new \DomainException( 'private detail' );
		};
		$this->assertSame( array( 'failed', 'exception' ), array_values( array_intersect_key( Dispatcher::ping( $this->sub['id'] ), array( 'outcome' => 1, 'error' => 1 ) ) ) );
		$this->assertStringNotContainsString( 'private detail', $this->log() );
	}

	public function test_ping_works_when_the_queue_is_full(): void {
		for ( $i = 0; $i < 1000; $i++ ) {
			$this->db->seed( 'wp_posts', array( 'post_type' => Deliveries::POST_TYPE, 'post_status' => 'swh_queued' ) );
		}

		$this->assertSame( 'delivered', Dispatcher::ping( $this->sub['id'] )['outcome'] );
	}

	public function test_ping_to_a_subscription_deleted_meanwhile_leaves_nothing_behind(): void {
		$this->insert_filter = function ( array $args ): array {
			$this->delete_elsewhere( $this->sub );
			return $args;
		};

		Dispatcher::ping( $this->sub['id'] );

		$this->assertCount( 1, $this->inserts );
		$this->assertSame( array(), $this->rows() );
	}

	// ---- Redelivery ---------------------------------------------------------

	public function test_redelivery_changes_only_delivery_id(): void {
		$id   = Deliveries::enqueue(
			$this->sub,
			'ticket.status_changed',
			42,
			1700000000,
			array(
				'id'     => 42,
				'empty'  => new \stdClass(),
				'list'   => array(),
				'float'  => 1.0,
				'tiny'   => 0.1 + 0.2,
				'exp'    => 1.0e+25,
				'text'   => "C:\\tmp \"q\" \u{2028} \u{1F389} </script>",
			),
			array( 'status' => array( 'from' => 'Open', 'to' => 'Closed' ) )
		);
		$uuid = $this->uuid( $id );
		// The body as the database has it, with bytes json_encode() would write differently and its own ID in the text.
		$body = str_replace( array( '"float":1.0', '"float":1,' ), '"float":1.0,"note":"\u00e9\/ {\"delivery_id\":\"' . $uuid . '\"}",', Deliveries::get( $id )['body'] );
		$this->assertStringContainsString( '"empty":{},"list":[],"float":1.0,', $body );
		$this->set_column( $id, 'post_content', base64_encode( $body ) );
		Dispatcher::run();

		$copy = Dispatcher::redeliver( $id );

		$this->assertGreaterThan( $id, $copy );
		$got = Deliveries::get( $copy );
		$this->assertNotSame( $uuid, $got['delivery_id'] );
		$expected = substr_replace( $body, $got['delivery_id'], (int) strpos( $body, $uuid ), 36 );
		$this->assertTrue( $expected === $got['body'], 'Byte for byte, except the one delivery ID.' );
		$this->assertStringContainsString( $uuid, $got['body'], 'The ID inside the ticket text is not touched.' );
		$this->assertSame( array( 'swh_queued', 0, 42, $this->sub['id'], 'ticket.status_changed' ), array( $got['status'], $got['attempts'], $got['ticket_id'], $got['subscription_id'], $got['event'] ) );
		Dispatcher::run();
		$this->assertSame( array( $uuid, $got['delivery_id'] ), $this->sent_ids() );
		$this->assertSame( 'swh_delivered', $this->status_of( $id ), 'The original keeps its record.' );
	}

	public function test_redelivery_is_refused(): void {
		$id    = $this->enqueue();
		$ping  = Deliveries::enqueue( $this->sub, 'ping', 0, 1700000000, array() );
		$empty = $this->enqueue();
		$this->set_column( $empty, 'post_content', '***' );
		$rows = count( $this->rows() );

		$this->assertSame( 0, Dispatcher::redeliver( $ping ) );
		$this->assertSame( 0, Dispatcher::redeliver( $empty ) );
		$this->assertSame( 0, Dispatcher::redeliver( 42 ), 'A ticket is not a delivery.' );
		$this->assertSame( 0, Dispatcher::redeliver( 99999 ) );
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
		$this->assertSame( 0, Dispatcher::redeliver( $id ) );
		$this->edit_elsewhere( $this->sub, array( 'enabled' => true ) );
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'auto_paused' => true ) );
		$this->assertSame( 0, Dispatcher::redeliver( $id ) );
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array() );
		$this->insert_filter = fn() => 0;
		$this->assertSame( 0, Dispatcher::redeliver( $id ), 'Could not be stored.' );
		$this->assertCount( $rows, $this->rows() );
		$this->assertSame( array( 'swh_queued', 0, '', 0 ), $this->result_of( $id ), 'Asking must not touch the original.' );

		$this->insert_filter = null;
		$this->assertGreaterThan( 0, Dispatcher::redeliver( $id ), 'Control: the same delivery can be sent again.' );
	}

	public function test_redelivery_to_a_subscription_paused_meanwhile_is_not_left_queued(): void {
		$id                  = $this->enqueue();
		$this->insert_filter = function ( array $args ): array {
			$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
			return $args;
		};

		$this->assertSame( 0, Dispatcher::redeliver( $id ) );

		$this->assertCount( 2, $this->rows() );
		$this->assertSame( array( 'swh_failed', 'swh_failed' ), array_column( $this->rows(), 'post_status' ) );
	}
}
