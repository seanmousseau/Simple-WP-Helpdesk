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

	/** Whether clearing the cron event throws, as another plugin's hook may. */
	private bool $clear_throws = false;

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
		// The plugin file runs boot() as it loads, also before activation: the one-minute schedule is known.
		Dispatcher::boot();
		WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => fn( $hook ) => 'swh_webhook_dispatch' === $hook ? $this->scheduled : false ) );
		WP_Mock::userFunction( 'wp_schedule_event', array( 'return' => function ( ...$args ) {
			// Like core, which refuses a schedule that no cron_schedules filter has added.
			if ( 'swh_every_minute' === ( $args[1] ?? '' ) && empty( $this->bus->listeners['cron_schedules'] ) ) {
				return false;
			}
			$this->cron[] = array( 'schedule', ...$args );
			if ( 'swh_webhook_dispatch' === ( $args[2] ?? '' ) ) {
				$this->scheduled = $args[0];
			}
			return true;
		} ) );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook', array( 'return' => function ( ...$args ) {
			if ( $this->clear_throws ) {
				throw new \RuntimeException( 'cron is down' );
			}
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

	/** Selecting the next delivery can take long; a new attempt must not start after the budget ran out (#39). */
	public function test_slow_selection_after_a_delivery_stops_the_run(): void {
		$ids = array( $this->enqueue(), $this->enqueue() );
		$this->answer( array( 200 ), 29 );
		$this->db->before_query = function ( string $sql ): void {
			// The listing of due deliveries, not the trimming of the log.
			if ( str_contains( $sql, "m.meta_key = '_swh_webhook_next_attempt_at'" ) && str_starts_with( $sql, 'SELECT p.ID' ) && 1 === count( $this->http->sent ) ) {
				$this->now += 2; // The first attempt ended at 29 seconds; the database read ends at 31.
			}
		};

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $ids[0] ) ), $this->sent_ids() );
		$this->assertSame( 'swh_queued', $this->status_of( $ids[1] ) );
	}

	/** A result that the log did not accept must not update the subscription (#40). */
	public function test_result_of_a_lost_claim_does_not_record_success(): void {
		Subscriptions::record_failure( $this->sub['id'] );
		$id                   = $this->enqueue();
		$this->http->response = function () use ( $id ): array {
			$this->db->pdo->exec( "DELETE FROM wp_posts WHERE ID = $id" ); // Gone, or taken over, while the request ran.
			return array( 'response' => array( 'code' => 200 ) );
		};

		Dispatcher::run();

		$state = Subscriptions::state( $this->sub['id'] );
		$this->assertSame( array( 1, false ), array( $state['failures'], $state['ever_delivered'] ) );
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

	public function test_delivery_that_another_run_claims_first_is_left_to_it(): void {
		$id                     = $this->enqueue();
		$this->db->before_query = function ( string $sql ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_sending'" ) ) {
				$this->db->before_query = null;
				Dispatcher::run();
			}
		};

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $id ) ), $this->sent_ids() );
		$this->assertSame( array( 'swh_delivered', 200, '', 1 ), $this->result_of( $id ) );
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

	/** A second subscription with its own receiver, new.example.com. */
	private function other(): array {
		$other = $this->subscribe();
		$this->edit_elsewhere( $other, array( 'target_url' => 'https://new.example.com/y' ) );
		return $other;
	}

	/**
	 * Receivers by host: seconds to answer, and the status (0 for a timeout). The others answer 200 at once.
	 *
	 * @param array<string, array{0: int, 1: int}> $receivers
	 */
	private function receivers( array $receivers ): void {
		$this->http->response = function ( $http ) use ( $receivers ) {
			$host                  = (string) parse_url( $http->sent[ count( $http->sent ) - 1 ]['url'], PHP_URL_HOST );
			list( $seconds, $code ) = $receivers[ $host ] ?? array( 0, 200 );
			$this->now            += $seconds;
			return 0 === $code ? new \WP_Error( 'http_request_failed', 'cURL error 28: x' ) : array( 'response' => array( 'code' => $code ) );
		};
	}

	private function is_slow( ?array $sub = null ): bool {
		return in_array( ( $sub ?? $this->sub )['id'], Subscriptions::slow(), true );
	}

	/** @param array<int, int> $ids */
	private function uuids( array $ids ): array {
		return array_map( fn( $id ) => $this->uuid( $id ), $ids );
	}

	/** @return array<string, array{0: int, 1: int}> */
	public function slow_receivers(): array {
		return array( 'hangs' => array( 10, 0 ), '503 after 9 seconds' => array( 9, 503 ), '200 after 5 seconds' => array( 5, 200 ) );
	}

	/** @dataProvider slow_receivers */
	public function test_slow_receiver_goes_last_in_this_run_and_the_next( int $seconds, int $code ): void {
		$healthy = $this->other();
		$slow    = array();
		for ( $i = 0; $i < 60; $i++ ) {
			$slow[] = $this->enqueue(); // More than one batch, and all of it earlier.
		}
		$waiting = array( $this->enqueue( $healthy ), $this->enqueue( $healthy ) );
		$this->receivers( array( 'hooks.example.com' => array( $seconds, $code ) ) );

		Dispatcher::run();

		$this->assertSame( $this->uuids( array( $slow[0], $waiting[0], $waiting[1], $slow[1], $slow[2] ) ), array_slice( $this->sent_ids(), 0, 5 ), 'What is left of the run goes to the slow one.' );
		$this->assertTrue( $this->is_slow() );
		$this->assertFalse( $this->is_slow( $healthy ) );

		$before = count( $this->http->sent );
		$new    = $this->enqueue( $healthy );
		Dispatcher::run();
		$this->assertSame( $this->uuid( $new ), $this->sent_ids()[ $before ] );
	}

	public function test_slow_name_lookup_counts(): void {
		$this->enqueue();
		$this->http->dns['hooks.example.com'] = array( false, false );
		$this->http->on_dns                   = function (): void {
			$this->now += 5;
		};

		Dispatcher::run();

		$this->assertTrue( $this->is_slow() );
	}

	/** @return array<string, array{0: int, 1: int}> */
	public function fast_failures(): array {
		return array( 'refuses at once' => array( 0, 0 ), '503 after 4 seconds' => array( 4, 503 ) );
	}

	/** @dataProvider fast_failures */
	public function test_receiver_that_fails_fast_is_not_held_back( int $seconds, int $code ): void {
		$healthy = $this->other();
		$ids     = array( $this->enqueue(), $this->enqueue(), $this->enqueue( $healthy ) );
		$this->receivers( array( 'hooks.example.com' => array( $seconds, $code ) ) );

		Dispatcher::run();

		$this->assertSame( $this->uuids( $ids ), $this->sent_ids() );
		$this->assertFalse( $this->is_slow() );
	}

	public function test_fast_attempt_clears_the_mark(): void {
		Subscriptions::mark_slow( $this->sub['id'], true );
		$healthy = $this->other();
		$ids     = array( $this->enqueue(), $this->enqueue(), $this->enqueue( $healthy ) );
		$this->receivers( array( 'hooks.example.com' => array( 4, 503 ) ) );

		Dispatcher::run();

		$this->assertSame( $this->uuids( array( $ids[2], $ids[0], $ids[1] ) ), $this->sent_ids() );
		$this->assertFalse( $this->is_slow() );
	}

	public function test_delivery_that_is_not_sent_says_nothing_about_speed(): void {
		Subscriptions::mark_slow( $this->sub['id'], true );
		$this->set_column( $this->enqueue(), 'post_content', '' );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->sent );
		$this->assertTrue( $this->is_slow() );
	}

	public function test_slow_subscriptions_take_turns(): void {
		$other = $this->other();
		Subscriptions::mark_slow( $this->sub['id'], true );
		Subscriptions::mark_slow( $other['id'], true );
		$backlog = array( $this->enqueue(), $this->enqueue(), $this->enqueue(), $this->enqueue() );
		$theirs  = array( $this->enqueue( $other ), $this->enqueue( $other ) );
		$this->receivers( array( 'hooks.example.com' => array( 6, 0 ), 'new.example.com' => array( 6, 200 ) ) );

		Dispatcher::run();

		$this->assertSame( $this->uuids( array( $backlog[0], $theirs[0], $backlog[1], $theirs[1], $backlog[2] ) ), $this->sent_ids() );
	}

	public function test_mark_that_cannot_be_stored_does_not_change_the_result(): void {
		$id = $this->enqueue();
		$this->receivers( array( 'hooks.example.com' => array( 9, 200 ) ) );
		$thrown                  = false;
		$this->store->before_get = function ( string $key ) use ( &$thrown ): void {
			if ( ! $thrown && array() !== $this->http->sent && str_starts_with( $key, 'swh_webhook_slow_' ) ) {
				$thrown = true;
				throw new \DomainException( 'private detail' );
			}
		};

		Dispatcher::run();

		$this->assertTrue( $thrown );
		$this->assertSame( array( 'swh_delivered', 200, '', 1 ), $this->result_of( $id ) );
	}

	public function test_batch_limit_covers_both_groups(): void {
		Subscriptions::mark_slow( $this->sub['id'], true );
		$healthy = $this->other();
		for ( $i = 0; $i < 30; $i++ ) {
			$this->enqueue();
			$this->enqueue( $healthy );
		}

		Dispatcher::run();

		$this->assertCount( 50, $this->http->sent );
	}

	public function test_delivery_is_tried_once_per_run_even_when_it_is_due_again(): void {
		$other   = $this->other();
		$retried = array( $this->enqueue( $other ), $this->enqueue() );
		$this->receivers( array( 'new.example.com' => array( 0, 503 ), 'hooks.example.com' => array( 10, 0 ) ) );
		$answer               = $this->http->response;
		$this->http->response = function ( $http ) use ( $answer, $retried ) {
			$this->write_meta( $retried[0], '_swh_webhook_next_attempt_at', $this->now );
			return $answer( $http );
		};
		$this->enqueue();

		Dispatcher::run();

		$this->assertCount( 3, $this->http->sent );
		$this->assertSame( 1, $this->result_of( $retried[0] )[3] );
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

	public function test_a_failure_at_the_old_url_after_a_url_change_is_not_counted(): void {
		$this->store->seed( 'swh_webhook_pause_threshold', 1 );
		$first  = $this->enqueue();
		$second = $this->enqueue();
		$this->http->response = function (): array {
			static $edited = false;
			if ( ! $edited ) {
				$edited = true;
				$this->edit_elsewhere( $this->sub, array( 'target_url' => 'https://new.example.com/y' ) );
				return array( 'response' => array( 'code' => 410 ) );
			}
			return array( 'response' => array( 'code' => 200 ) );
		};

		Dispatcher::run();

		$state = Subscriptions::state( $this->sub['id'] );
		$this->assertSame( array( 0, false ), array( $state['failures'], $state['auto_paused'] ) );
		$this->assertNotSame( 'subscription_paused', $this->result_of( $second )[2] ?? '', 'The queue is not failed by a pause that never happened.' );
		$this->assertSame( 'swh_failed', $this->status_of( $first ) );
	}

	public function test_a_failure_from_the_old_url_after_an_edit_is_not_counted(): void {
		$id = $this->sub['id'];
		Subscriptions::mutate_state(
			$id,
			static fn(): array => array(
				'failures'  => 3,
				'url_epoch' => 0,
			)
		);
		$delivery             = $this->enqueue();
		$this->http->response = function () use ( $id ): array {
			Subscriptions::update( $id, array( 'target_url' => 'https://new.example.com/y' ) );
			return array( 'response' => array( 'code' => 410 ) );
		};

		Dispatcher::run();

		$state = Subscriptions::state( $id );
		$this->assertSame( array( 0, 1, false ), array( $state['failures'], $state['url_epoch'], $state['auto_paused'] ), 'The edit reset the count and the late failure did not add one.' );
		$this->assertSame( 'swh_failed', $this->status_of( $delivery ) );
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

	public function test_subscription_auto_paused_right_after_the_claim_is_not_sent_to(): void {
		$id = $this->enqueue();
		$this->after_claim( fn() => $this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'auto_paused' => true, 'failures' => 20 ) ) );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 0, 'subscription_paused', 1 ), $this->result_of( $id ) );
		$this->assertSame( array( 20, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	/** A pause and a resume after the claim leave the webhook active again; only the mark shows it (#623). */
	public function test_a_pause_and_resume_after_the_claim_is_not_sent(): void {
		$id      = $this->enqueue();
		$claimed = false;
		$this->db->before_query = function ( string $sql ) use ( &$claimed ): void {
			$claimed = $claimed || str_contains( $sql, "SET post_status = 'swh_sending'" );
		};
		// The read of is_active(): the webhook is paused and resumed while it runs.
		$this->store->before_get = function ( string $key ) use ( &$claimed, $id ): void {
			if ( $claimed && 'swh_webhook_subscriptions' === $key ) {
				$this->store->before_get = null;
				$this->write_meta( $id, '_swh_webhook_error', Deliveries::PAUSED ); // What abandon() leaves on the pause.
			}
		};

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ) );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	/** A pause that lands while the last attempt is in flight: the failure is the pause's, not the endpoint's. */
	public function test_a_pause_just_before_a_terminal_failure_is_not_counted_and_not_announced(): void {
		$id = $this->enqueue();
		$this->write_meta( $id, '_swh_webhook_attempts', (string) ( Deliveries::MAX_ATTEMPTS - 1 ) );
		$this->http->response = function () use ( $id ): array {
			$this->write_meta( $id, '_swh_webhook_error', Deliveries::PAUSED ); // What abandon() leaves on the pause.
			return array( 'response' => array( 'code' => 500 ) );
		};

		Dispatcher::run();

		$this->assertCount( 1, $this->http->sent );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ) );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	/** A plain admin Pause, not only a resume, covers the delivery that is in flight. */
	public function test_an_admin_pause_while_the_last_attempt_is_in_flight_is_not_counted_and_not_announced(): void {
		$id = $this->enqueue();
		$this->write_meta( $id, '_swh_webhook_attempts', (string) ( Deliveries::MAX_ATTEMPTS - 1 ) );
		$this->http->response = function (): array {
			Dispatcher::set_enabled( $this->sub['id'], false );
			return array( 'response' => array( 'code' => 500 ) );
		};

		Dispatcher::run();

		$this->assertCount( 1, $this->http->sent );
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

	public function test_meta_that_cannot_be_read_after_the_claim_is_reclaimed_and_retried(): void {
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
		// The result cannot be stored while the meta cannot be read back: the delivery stays claimed and is reclaimed.
		$this->assertSame( 'swh_sending', $this->status_of( $id ) );
		$this->now += 400;
		Dispatcher::run();
		$this->assertSame( 'swh_delivered', $this->status_of( $id ) );
	}

	// ---- Cron event ---------------------------------------------------------

	public function test_boot_registers_the_schedule_and_the_handlers_on_every_request(): void {
		Dispatcher::boot();

		$this->assertSame( array( Dispatcher::class, 'run' ), $this->bus->listeners['swh_webhook_dispatch'][0]['callback'] );
		$this->assertSame( array( Dispatcher::class, 'sync_on_admin_init' ), $this->bus->listeners['admin_init'][0]['callback'] );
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

	/**
	 * Activating the plugin restores the event: it was cleared on deactivation, and a site that only uses
	 * system cron has no admin request to bring it back (#37). The one-minute schedule must exist by then.
	 */
	public function test_activation_restores_the_schedule(): void {
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-installer.php';
		$dir = sys_get_temp_dir() . '/swh-activate-' . getmypid();
		$role = new class() {
			public function has_cap( string $cap ): bool {
				return true;
			}
		};
		WP_Mock::userFunction( 'get_role', array( 'return' => $role ) );
		WP_Mock::userFunction( 'wp_get_upload_dir', array( 'return' => array( 'basedir' => $dir ) ) );
		WP_Mock::userFunction( 'wp_mkdir_p', array( 'return' => fn( $d ) => is_dir( $d ) || mkdir( $d, 0755, true ) ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $p ) => rtrim( (string) $p, '/' ) . '/' ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $tag, $args ) => $args[0] ) );
		$this->store->seed( 'swh_db_version', SWH_VERSION );
		$this->store->seed( 'swh_comment_type_v2', '1' );
		$this->store->seed( 'swh_labels_repaired_v1', '1' );
		$this->store->seed( 'swh_csat_cleanup_v1', '1' );
		$this->store->seed( 'swh_version_seeded_v1', '1' );
		$this->store->seed( 'swh_tech_caps_v2', '1' );

		try {
			swh_activate();
		} finally {
			foreach ( array( '.htaccess', 'index.php' ) as $file ) {
				is_file( "$dir/swh-helpdesk/$file" ) && unlink( "$dir/swh-helpdesk/$file" );
			}
			is_dir( "$dir/swh-helpdesk" ) && rmdir( "$dir/swh-helpdesk" );
			is_dir( $dir ) && rmdir( $dir );
		}

		$ours = array_values( array_filter( $this->cron, fn( $c ) => 'swh_webhook_dispatch' === ( $c[3] ?? '' ) ) );
		$this->assertSame( array( array( 'schedule', $this->now, 'swh_every_minute', 'swh_webhook_dispatch' ) ), $ours );
	}

	public function test_failed_read_does_not_remove_the_cron_event(): void {
		$this->scheduled = 1;
		Subscriptions::all(); // A cached copy must not hide the failure.
		$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
		Dispatcher::sync_schedule();
		$this->assertSame( array(), $this->cron );

		$this->store->read_fails_prefix = null;
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
		Dispatcher::sync_schedule();
		$this->assertSame( array( array( 'clear', 'swh_webhook_dispatch' ) ), $this->cron, 'Control, and it must see a change made elsewhere.' );
	}

	// ---- Pausing by hand ----------------------------------------------------

	/** @return array<string, array{0: int}> Seconds between the crash and enabling again. */
	public function pauses(): array {
		return array( 'two days' => array( 2 * DAY_IN_SECONDS ), 'one minute' => array( 60 ) );
	}

	/** @dataProvider pauses */
	public function test_delivery_from_a_crash_is_not_sent_after_enabling_again( int $pause ): void {
		$id = $this->enqueue();
		Deliveries::claim( $id, $this->now ); // PHP dies while sending.
		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], false ) );
		$this->now += $pause;

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );
		for ( $i = 0; $i < 10; $i++ ) {
			Dispatcher::run();
			$this->now += 60;
		}

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 0, 'subscription_paused', 1 ), $this->result_of( $id ) );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	public function test_queue_left_by_a_crash_while_pausing_is_failed_before_enabling(): void {
		$id = $this->enqueue();
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) ); // Saved, then PHP died.
		$enabled                = null;
		$this->db->before_query = function ( string $sql ) use ( &$enabled ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_failed'" ) ) {
				$enabled = $this->store->options['swh_webhook_subscriptions'][0]['enabled'];
			}
		};

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );

		$this->assertFalse( $enabled, 'Before it is enabled, or a run could send it.' );
		$this->assertSame( array( 'swh_failed', 0, 'subscription_paused', 0 ), $this->result_of( $id ) );
		$new = $this->enqueue();
		Dispatcher::run();
		$this->assertSame( array( $this->uuid( $new ) ), $this->sent_ids(), 'New events are sent.' );
	}

	public function test_enabling_an_auto_paused_webhook_fails_what_it_left_behind(): void {
		$id = $this->enqueue();
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'auto_paused' => true, 'failures' => 20 ) );

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );

		$this->assertTrue( Subscriptions::is_active( $this->sub['id'] ) );
		$this->assertSame( array( 'swh_failed', 0, 'subscription_paused', 0 ), $this->result_of( $id ) );
	}

	public function test_enabling_an_active_webhook_leaves_its_queue_alone(): void {
		$queued  = $this->enqueue();
		$sending = $this->enqueue();
		Deliveries::claim( $sending, $this->now );

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );

		$this->assertSame( array( 'swh_queued', 0, '', 0 ), $this->result_of( $queued ) );
		$this->assertSame( array( 'swh_sending', 0, '', 1 ), $this->result_of( $sending ) );
	}

	/** @dataProvider unreadable_options */
	public function test_enabling_changes_nothing_when_the_database_cannot_be_read( string $option ): void {
		foreach ( array( true, false ) as $active ) {
			$id = $this->enqueue();
			$this->edit_elsewhere( $this->sub, array( 'enabled' => $active ) );
			$this->store->read_fails_prefix = $option;

			$this->assertFalse( Dispatcher::set_enabled( $this->sub['id'], true ) );

			$this->store->read_fails_prefix = null;
			if ( $active || 'swh_webhook_state_' !== $option ) { // Known to be disabled, the old queue may fail.
				$this->assertSame( array( 'swh_queued', 0, '', 0 ), $this->result_of( $id ) );
			}
			$this->assertSame( $active, $this->store->options['swh_webhook_subscriptions'][0]['enabled'] );
		}
	}

	public function test_webhook_stays_paused_when_its_old_deliveries_cannot_be_failed(): void {
		$id = $this->enqueue();
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
		$this->db->fails = fn( $sql ) => str_contains( $sql, 'INNER JOIN' );

		$this->assertFalse( Dispatcher::set_enabled( $this->sub['id'], true ) );

		$this->assertFalse( $this->store->options['swh_webhook_subscriptions'][0]['enabled'] );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );
	}

	public function test_enabling_reports_what_is_stored_when_the_state_cannot_be_saved(): void {
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'failures' => 3 ) );
		$this->store->writes_fail = true;
		$this->store->fail_prefix = 'swh_webhook_state_';

		$this->assertFalse( Dispatcher::set_enabled( $this->sub['id'], true ) );

		$this->assertFalse( $this->store->options['swh_webhook_subscriptions'][0]['enabled'] );
		$this->assertSame( array(), $this->cron );
	}

	public function test_a_failure_recorded_while_another_run_records_one_is_counted_twice(): void {
		$id = $this->sub['id'];
		$this->store->external_write( 'swh_webhook_state_' . $id, array( 'failures' => 3 ) );
		$fired = false;
		// A second sender run records its own failure inside this run's write.
		$this->store->before_write = function ( string $key ) use ( &$fired, $id ): void {
			if ( ! $fired && 'swh_webhook_state_' . $id === $key ) {
				$fired = true;
				Subscriptions::record_failure( $id );
			}
		};

		Subscriptions::record_failure( $id );

		$this->assertTrue( $fired );
		$this->assertSame( 5, $this->failures(), 'Both failures count: 3 + 1 + 1.' );
	}

	public function test_delivery_marked_as_left_behind_is_not_sent_even_if_queued(): void {
		$id = $this->enqueue();
		$this->write_meta( $id, '_swh_webhook_error', 'subscription_paused' ); // It was still being stored when it was marked.

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ) );
	}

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

	public function test_a_failed_subscription_read_does_not_delete_the_queue_in_may_send(): void {
		$id = $this->enqueue();
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
		$reads                   = 0;
		$this->store->before_get = function ( string $key ) use ( &$reads ): void {
			// The second read of the list, the one that decides gone or not, fails.
			if ( 'swh_webhook_subscriptions' === $key && 2 === ++$reads ) {
				$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
			}
		};
		$method = new \ReflectionMethod( Dispatcher::class, 'may_send' );

		$this->assertNull( $method->invoke( null, $this->sub['id'] ), 'Not now: the answer is unknown.' );

		$this->assertSame( 'swh_queued', $this->status_of( $id ), 'Neither deleted as if the webhook were gone nor failed.' );
	}

	public function test_a_failed_subscription_read_does_not_fail_the_delivery_as_deleted_in_attempt(): void {
		$id = $this->enqueue();
		$this->assertTrue( Deliveries::claim( $id, $this->now ) );
		$delivery = Deliveries::get( $id );
		$this->assertNotNull( $delivery );
		$reads                   = 0;
		$this->store->before_get = function ( string $key ) use ( &$reads ): void {
			// The first read (is_active) works; the read that fetches the subscription fails.
			if ( 'swh_webhook_subscriptions' === $key && 2 === ++$reads ) {
				$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
			}
		};
		$method = new \ReflectionMethod( Dispatcher::class, 'attempt' );

		$result = $method->invoke( null, $id, $delivery );

		$this->assertSame( array( 'retry', 'subscription_unreadable' ), array( $result['outcome'], $result['error'] ) );
		$this->assertSame( array(), $this->http->posts );
	}

	public function test_pause_succeeds_and_reports_pending_cleanup_when_a_queued_delivery_cannot_be_failed(): void {
		$id                     = $this->enqueue();
		$this->scheduled        = 1;
		$this->db->fails        = fn( $sql ) => str_contains( $sql, "SET post_status = 'swh_failed'" );

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], false ), 'The pause itself was saved.' );

		$this->assertFalse( Dispatcher::last_cleanup_complete() );
		$this->assertFalse( Subscriptions::find( $this->sub['id'], true )['enabled'] );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );

		$this->db->fails = null;
		Dispatcher::run();
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ), 'The next run fails what is left.' );
		$this->assertSame( array(), $this->http->posts );

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );
		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], false ) );
		$this->assertTrue( Dispatcher::last_cleanup_complete(), 'Each pause starts clean.' );
	}

	public function test_sync_schedule_reports_whether_the_event_exists(): void {
		$this->assertTrue( Dispatcher::sync_schedule() );
		unset( $this->bus->listeners['cron_schedules'] );
		$this->scheduled = false;
		$this->assertFalse( Dispatcher::sync_schedule(), 'Core refused the schedule.' );
		$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
		$this->assertFalse( Dispatcher::sync_schedule(), 'An unreadable list is not "no work".' );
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

	/** A test ping of a disabled webhook that dies must still be cleaned up, though no webhook is enabled (#38). */
	public function test_interrupted_ping_is_cleaned_up_without_an_enabled_subscription(): void {
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
		Dispatcher::sync_schedule();
		$this->assertFalse( $this->scheduled, 'Nothing to do: no webhook is enabled.' );

		$during                = null;
		$this->http->response = function () use ( &$during ): array {
			$during = $this->scheduled;
			return array( 'response' => array( 'code' => 200 ) );
		};
		$this->assertSame( 'delivered', Dispatcher::ping( $this->sub['id'] )['outcome'] );
		$this->assertNotFalse( $during, 'The event stays scheduled while the ping is in swh_sending.' );
		$this->assertFalse( $this->scheduled, 'And goes again once nothing needs it.' );

		// The same ping, left behind by a process that died.
		$id = Deliveries::open_ping( $this->sub, $this->now, array() );
		Dispatcher::sync_schedule();
		$this->assertNotFalse( $this->scheduled );
		$this->now += 400;
		Dispatcher::run();
		$this->assertSame( array( 'swh_failed', 'interrupted' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ) );
		$this->assertFalse( $this->scheduled, 'The run clears the event it no longer needs.' );
		$this->assertSame( array(), $this->bus->calls_to( 'swh_webhook_failed' ) );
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
		$ping = Dispatcher::ping( $this->sub['id'] );
		$this->assertSame( array( 'failed', 'save_failed' ), array( $ping['outcome'], $ping['error'] ), 'One result carries both.' );
		$this->assertSame( array(), $this->http->posts );

		$this->insert_filter  = null;
		$this->http->response = function (): void {
			throw new \DomainException( 'private detail' );
		};
		$this->assertSame( array( 'failed', 'exception' ), array_values( array_intersect_key( Dispatcher::ping( $this->sub['id'] ), array( 'outcome' => 1, 'error' => 1 ) ) ) );
		$this->assertStringNotContainsString( 'private detail', $this->log() );
	}

	public function test_ping_measures_the_speed_too(): void {
		$this->receivers( array( 'hooks.example.com' => array( 5, 200 ) ) );
		Dispatcher::ping( $this->sub['id'] );
		$this->assertTrue( $this->is_slow() );

		$this->receivers( array() );
		Dispatcher::ping( $this->sub['id'] );
		$this->assertFalse( $this->is_slow() );
	}

	public function test_ping_fails_without_sending_when_the_cleanup_event_cannot_be_scheduled(): void {
		unset( $this->bus->listeners['cron_schedules'] );
		$this->scheduled = false;

		$result = Dispatcher::ping( $this->sub['id'] );

		$this->assertSame( array( 'failed', 'save_failed' ), array( $result['outcome'], $result['error'] ) );
		$this->assertSame( array(), $this->http->sent, 'A ping that no run could clean up is not sent.' );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'swh_failed', $rows[0]['post_status'], 'The stored ping does not stay in swh_sending.' );
	}

	public function test_ping_returns_its_result_when_the_final_schedule_sync_throws(): void {
		$this->edit_elsewhere( $this->sub, array( 'enabled' => false ) );
		$this->scheduled = 1;
		$this->clear_throws = true;

		$result = Dispatcher::ping( $this->sub['id'] );

		$this->assertSame( 'delivered', $result['outcome'] );
		$this->assertStringContainsString( 'webhook event ping failed (RuntimeException)', $this->log() );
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

	public function test_redelivery_fits_while_the_subscription_is_below_its_share(): void {
		$id = $this->enqueue();
		Dispatcher::run();
		for ( $i = 0; $i < 1000; $i++ ) {
			$this->db->seed( 'wp_posts', array( 'post_type' => Deliveries::POST_TYPE, 'post_status' => 'swh_queued' ) );
		}

		$this->assertSame( 'swh_queued', $this->status_of( Dispatcher::redeliver( $id ) ) );
	}

	public function test_redelivery_returns_the_copy_when_the_check_after_it_cannot_be_made(): void {
		$id                  = $this->enqueue();
		$this->insert_filter = function ( array $args ): array {
			$this->store->read_fails_prefix = 'swh_webhook_subscriptions';
			return $args;
		};

		$copy = Dispatcher::redeliver( $id );

		$this->store->read_fails_prefix = null;
		$this->assertSame( (int) $this->rows()[1]['ID'], $copy );
		Dispatcher::run();
		$this->assertContains( $this->uuid( $copy ), $this->sent_ids(), 'It is sent, so 0 would be wrong.' );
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

	public function test_a_queued_delivery_of_a_deleted_ticket_is_deleted_not_sent(): void {
		$id = $this->enqueue();
		$this->db->pdo->exec( 'DELETE FROM wp_posts WHERE ID = 42' ); // Both clean-up queries failed earlier.

		Dispatcher::run();

		$this->assertSame( array(), $this->http->sent, 'A deleted ticket\'s data is never sent.' );
		$this->assertNull( Deliveries::get( $id ) );
	}

	public function test_a_delivery_whose_ticket_cannot_be_read_stays_queued(): void {
		$id              = $this->enqueue();
		$this->db->fails = fn( $sql ) => str_contains( $sql, "post_type = 'helpdesk_ticket'" );

		Dispatcher::run();

		$this->db->fails = null;
		$this->assertSame( array(), $this->http->sent );
		$this->assertSame( 'swh_queued', $this->status_of( $id ) );

		Dispatcher::run();

		$this->assertCount( 1, $this->http->sent, 'Sent once the ticket can be read.' );
	}

	/** An event stored while the webhook was paused and resumed belongs to the time before the pause (#623). */
	public function test_an_event_stored_across_a_pause_and_resume_is_not_sent(): void {
		$this->db->before_query = function ( string $sql ): void {
			if ( str_contains( $sql, "SET post_status = 'swh_queued'" ) ) {
				$this->db->before_query = null;
				$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], false ) );
				$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );
			}
		};

		$id = $this->enqueue();

		$this->assertNull( $this->db->before_query, 'Setup: the pause and resume came while it was stored.' );
		$this->assertSame( 'swh_failed', $this->status_of( $id ), 'Failed when stored, not queued for a later run to catch.' );
		Dispatcher::run();
		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ) );
		$this->assertSame( 0, $this->failures(), 'Not a failure of the receiver.' );
	}

	public function test_a_queued_delivery_older_than_resumed_at_fails_paused(): void {
		$id = $this->enqueue();
		$this->set_column( $id, 'post_date_gmt', gmdate( 'Y-m-d H:i:s', time() - 100 ) );
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'resumed_at' => time() - 50 ) );

		Dispatcher::run();

		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 0, 'subscription_paused', 0 ), $this->result_of( $id ) );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );
	}

	public function test_a_delivery_created_in_the_same_second_as_the_resume_is_sent(): void {
		$id = $this->enqueue();
		$this->store->external_write( 'swh_webhook_state_' . $this->sub['id'], array( 'resumed_at' => Deliveries::get( $id )['created_at'] ) );

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $id ) ), $this->sent_ids(), 'Ties go to after the resume.' );
	}

	public function test_resuming_notes_the_time_and_an_active_webhook_keeps_its_old_events(): void {
		$old = $this->enqueue();
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['resumed_at'] );
		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) ); // Already active: not a resume.
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['resumed_at'] );

		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], false ) );
		$this->assertTrue( Dispatcher::set_enabled( $this->sub['id'], true ) );

		$this->assertGreaterThanOrEqual( time() - 1, Subscriptions::state( $this->sub['id'] )['resumed_at'] );
		$this->assertSame( 'swh_failed', $this->status_of( $old ) );
	}

	public function test_an_unreadable_resume_time_leaves_the_delivery_queued_and_sends_nothing(): void {
		$id    = $this->enqueue();
		$key   = 'swh_webhook_state_' . $this->sub['id'];
		$store = $this->store;
		$this->set_column( $id, 'post_date_gmt', gmdate( 'Y-m-d H:i:s', time() - 100 ) );
		$store->external_write( $key, array( 'resumed_at' => time() - 50 ) );
		// The subscription checks pass; the state fails to read from the ticket check onwards, which is where the resume time is read.
		$this->db->before_query = function ( string $sql ) use ( $store, $key ): void {
			if ( str_starts_with( $sql, "SELECT ID FROM wp_posts WHERE ID = 42 AND post_type = 'helpdesk_ticket'" ) ) {
				$store->read_fails_prefix = $key;
			}
		};

		Dispatcher::run();

		$this->db->before_query   = null;
		$store->read_fails_prefix = null;
		$this->assertSame( array(), $this->http->posts, 'An unreadable resume time is "not now", never "send".' );
		$this->assertSame( array( 'swh_queued', 0, '', 0 ), $this->result_of( $id ), 'Still queued, not failed, no attempt counted.' );
		$this->assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) );

		Dispatcher::run(); // Readable again: the delivery is from before the resume, so it fails as paused.
		$this->assertSame( array(), $this->http->posts );
		$this->assertSame( array( 'swh_failed', 'subscription_paused' ), array( $this->status_of( $id ), $this->result_of( $id )[2] ) );
	}

	public function test_a_never_resumed_webhook_sends_normally(): void {
		$id = $this->enqueue();
		$this->assertSame( 0, Subscriptions::state( $this->sub['id'] )['resumed_at'] );

		Dispatcher::run();

		$this->assertSame( array( $this->uuid( $id ) ), $this->sent_ids() );
		$this->assertSame( 'swh_delivered', $this->status_of( $id ) );
	}
}
