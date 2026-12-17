<?php
declare(strict_types=1);

namespace SWH\Webhooks;

use function __;
use function add_action;
use function add_filter;
use function did_action;
use function site_url;
use function time;
use function wp_clear_scheduled_hook;
use function wp_next_scheduled;
use function wp_schedule_event;

/**
 * Sends stored webhook deliveries from cron, and test pings at once.
 *
 * Runs may overlap. There is no lock, because one left behind by a crash would
 * stop all sending; {@see Deliveries::claim()} lets only one run send a delivery.
 *
 * A subscription can be paused, edited or deleted while a run is busy, so it is
 * read from the database again for every delivery. When that read fails, WordPress
 * returns the same as for a subscription that does not exist. The delivery is then
 * left alone, never failed or deleted.
 *
 * Nothing thrown while sending reaches the caller or stops the run. Log lines hold
 * only the event name and exception class.
 *
 * @phpstan-import-type Delivery from Deliveries
 * @phpstan-type Result array{outcome: string, code: int, duration_ms: int, error: string}
 *
 * @since 4.2.0
 */
final class Dispatcher {

	/** Cron event. */
	public const HOOK = 'swh_webhook_dispatch';

	/** Name of the one-minute cron schedule. */
	public const SCHEDULE = 'swh_every_minute';

	/** Seconds to wait after attempts 1 to 5. There is no sixth retry. */
	public const RETRY_DELAYS = array( 60, 300, 1800, 7200, 21600 );

	/** Most deliveries handled in one run. */
	private const BATCH = 50;

	/** Seconds after which a run starts no more deliveries. One already started may finish. */
	private const BUDGET = 30;

	/**
	 * Replacement for time() in tests.
	 *
	 * @var (\Closure(): int)|null
	 */
	private static ?\Closure $clock = null;

	/**
	 * Hook everything up. Called once, when the plugin loads, on every request.
	 */
	public static function boot(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- One minute; each run is bounded.
		add_action( self::HOOK, array( self::class, 'run' ), 10, 0 );
		// Plugin updates do not run the activation hook, so this is where the event comes back.
		add_action( 'admin_init', array( self::class, 'sync_schedule' ), 10, 0 );
	}

	/**
	 * Add the one-minute schedule.
	 *
	 * @param mixed $schedules Schedules so far.
	 * @return array<mixed>
	 */
	public static function add_schedule( $schedules ): array {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 60,
			// Other plugins may ask for the schedules before translations can be loaded.
			'display'  => did_action( 'init' ) ? __( 'Every minute (helpdesk webhooks)', 'simple-wp-helpdesk' ) : 'Every minute (helpdesk webhooks)',
		);
		return $schedules;
	}

	/**
	 * Schedule the cron event while any subscription is enabled, and clear it otherwise.
	 *
	 * An auto-paused subscription counts as enabled: what a crash left in `swh_sending`
	 * still has to be dealt with. Call this after every change to the subscriptions.
	 */
	public static function sync_schedule(): void {
		$enabled = in_array( true, array_column( Subscriptions::all( true ), 'enabled' ), true );
		if ( self::read_failed() ) {
			return; // Looks like no subscriptions at all, but says nothing.
		}
		$scheduled = false !== wp_next_scheduled( self::HOOK );
		if ( $enabled && ! $scheduled ) {
			wp_schedule_event( self::now(), self::SCHEDULE, self::HOOK );
		} elseif ( ! $enabled && $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Send what is due. The cron handler.
	 *
	 * Tries each delivery at most once. After a subscription's receiver did not answer, the
	 * run starts no more of its deliveries, so that a hanging receiver, which takes 10
	 * seconds each time, does not hold up the others. They stay queued as they are.
	 */
	public static function run(): void {
		$started = self::now();
		Deliveries::reclaim_stale( $started );
		$due    = Deliveries::due( self::now(), self::BATCH );
		$tried  = array();
		$silent = array();
		while ( array() !== $due ) {
			if ( self::now() - $started >= self::BUDGET || count( $tried ) >= self::BATCH ) {
				return;
			}
			$id = array_shift( $due );
			if ( isset( $tried[ $id ] ) ) {
				continue;
			}
			$tried[ $id ] = true;
			try {
				$no_answer_from = self::process( $id );
				if ( '' !== $no_answer_from ) {
					$silent[] = $no_answer_from;
					// Its backlog may have filled the whole list.
					$due = Deliveries::due( self::now(), self::BATCH, $silent );
				}
			} catch ( \Throwable $e ) {
				// The result could not be stored. The delivery returns to the queue once its claim is stale.
				Events::log( 'delivery', $e );
			}
		}
	}

	/**
	 * Send a test event now and report the result. Never throws.
	 *
	 * Also works for a disabled or paused subscription, so an admin can test before
	 * enabling it. Sent once: never retried, never counted as a failure, and without
	 * `swh_webhook_failed`. So the outcome is `delivered` or `failed`, never `retry`.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return Result With the error `unknown_subscription` or `save_failed` when nothing was sent.
	 */
	public static function ping( string $subscription_id ): array {
		$subscription = Subscriptions::find( $subscription_id, true );
		if ( null === $subscription ) {
			return self::failure( 'unknown_subscription' );
		}
		try {
			$data     = array(
				'site_url'       => site_url(),
				'plugin_version' => defined( 'SWH_VERSION' ) ? (string) SWH_VERSION : '0',
				'message'        => 'Test delivery from Simple WP Helpdesk',
			);
			$id       = Deliveries::open_ping( $subscription, self::now(), $data );
			$delivery = Deliveries::get( $id );
		} catch ( \Throwable $e ) {
			Events::log( Payload::PING, $e );
			$delivery = null;
		}
		if ( ! isset( $id ) || null === $delivery ) {
			return self::failure( 'save_failed' );
		}

		$result = self::attempt( $delivery );
		if ( 'delivered' !== $result['outcome'] ) {
			$result['outcome'] = 'failed';
		}
		try {
			self::settle( $id, $delivery, $result );
		} catch ( \Throwable $e ) {
			Events::log( Payload::PING, $e );
		}
		return $result;
	}

	/**
	 * Queue a copy of a delivery for the next run. Never throws.
	 *
	 * The body is the same, byte for byte, except for a new delivery ID.
	 *
	 * @param int $delivery_id Delivery post ID.
	 * @return int Post ID of the copy. 0 when nothing will be sent: the delivery is gone, unreadable
	 *             or a ping, its subscription is not active, or the copy could not be stored. With a
	 *             full queue the copy exists but has failed with `queue_full`.
	 */
	public static function redeliver( int $delivery_id ): int {
		try {
			$delivery = Deliveries::get( $delivery_id );
			if ( null === $delivery || Payload::PING === $delivery['event'] || ! Subscriptions::is_active( $delivery['subscription_id'] ) ) {
				return 0;
			}
			$id = Deliveries::copy( $delivery_id );
			// An admin may have paused or deleted the subscription while the copy was being stored.
			// When that cannot be read, the copy stays queued and the next run checks again.
			return $id > 0 && false !== self::may_send( $delivery['subscription_id'] ) ? $id : 0;
		} catch ( \Throwable $e ) {
			Events::log( 'redelivery', $e );
			return 0;
		}
	}

	/**
	 * Enable or pause a subscription by hand. The only way to change `enabled`.
	 *
	 * Nothing stored before a pause is sent after it. Pausing saves the subscription
	 * first and then fails its queue. An event that arrives in between finds it paused,
	 * where the other order could leave that event queued.
	 *
	 * A crash can still leave deliveries behind. So before a subscription that is not
	 * active is enabled, {@see Deliveries::abandon()} deals with them. The queue of one
	 * that is already active is left alone.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param bool   $enabled         New state.
	 * @return bool False when the subscription does not exist, or could not be read or saved. It is
	 *              then as active as before. Old deliveries may already have failed when enabling.
	 */
	public static function set_enabled( string $subscription_id, bool $enabled ): bool {
		if ( $enabled ) {
			$active = Subscriptions::is_active( $subscription_id );
			if ( self::read_failed() || null === Subscriptions::find( $subscription_id ) ) {
				return false;
			}
			if ( ! $active && ! Deliveries::abandon( $subscription_id ) ) {
				return false;
			}
		}
		if ( ! Subscriptions::update( $subscription_id, array( 'enabled' => $enabled ) ) ) {
			return false;
		}
		if ( ! $enabled ) {
			Deliveries::fail_queued( $subscription_id, Deliveries::PAUSED );
		}
		self::sync_schedule();
		return true;
	}

	/**
	 * Replace the clock. Null restores the real one.
	 *
	 * @internal For tests only.
	 * @param (\Closure(): int)|null $clock Returns a Unix time.
	 */
	public static function use_clock( ?\Closure $clock ): void {
		self::$clock = $clock;
	}

	private static function now(): int {
		return null === self::$clock ? time() : ( self::$clock )();
	}

	/**
	 * Claim one due delivery, send it and store the result.
	 *
	 * @param int $id Delivery post ID.
	 * @return string ID of its subscription when the receiver did not answer, otherwise ''.
	 */
	private static function process( int $id ): string {
		$listed = Deliveries::get( $id );
		if ( null === $listed || Deliveries::QUEUED !== $listed['status'] ) {
			return ''; // Deleted, or dealt with since it was listed.
		}
		$subscription_id = $listed['subscription_id'];
		// Without an ID there is no subscription to ask. The delivery is claimed and failed below.
		if ( '' !== $subscription_id && true !== self::may_send( $subscription_id ) ) {
			return '';
		}
		if ( ! Deliveries::claim( $id, self::now() ) ) {
			return '';
		}
		$delivery = Deliveries::get( $id );
		if ( null === $delivery ) {
			return ''; // Its ticket was deleted just now.
		}
		$result = self::attempt( $delivery );
		self::settle( $id, $delivery, $result );
		$no_answer = in_array( $result['error'], array( 'dns_failure', 'transport_error' ), true ) || str_starts_with( $result['error'], 'curl_error_' );
		return $no_answer ? $subscription_id : '';
	}

	/**
	 * Whether deliveries may go to this subscription. If not, its queue is cleaned up.
	 *
	 * For a paused or disabled subscription the queue is failed; for a deleted one
	 * everything is removed. A database error means "not now" and changes nothing.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return bool|null Null after a database error.
	 */
	private static function may_send( string $subscription_id ): ?bool {
		$active = Subscriptions::is_active( $subscription_id );
		if ( self::read_failed() ) {
			return null;
		}
		if ( $active ) {
			return true;
		}
		if ( null === Subscriptions::find( $subscription_id ) ) {
			Deliveries::delete_for_subscription( $subscription_id );
		} else {
			Deliveries::fail_queued( $subscription_id, Deliveries::PAUSED );
		}
		return false;
	}

	/**
	 * Whether the last database read failed. WordPress clears the error before each query.
	 */
	private static function read_failed(): bool {
		global $wpdb;
		return '' !== $wpdb->last_error;
	}

	/**
	 * Sign a claimed delivery with the current secret and send it. Never throws.
	 *
	 * @param array $delivery Delivery as stored.
	 * @phpstan-param Delivery $delivery
	 * @return array
	 * @phpstan-return Result
	 */
	private static function attempt( array $delivery ): array {
		if ( '' === $delivery['subscription_id'] ) {
			return self::read_failed() ? self::retry( 'delivery_unreadable' ) : self::failure( 'invalid_delivery' );
		}
		if ( '' === $delivery['body'] ) {
			return self::failure( 'invalid_body' );
		}
		$is_ping = Payload::PING === $delivery['event'];
		if ( ! $is_ping && Deliveries::PAUSED === $delivery['error'] ) {
			return self::failure( Deliveries::PAUSED ); // Marked by abandon() just before it was queued.
		}
		try {
			// Read last, so that a pause, a new URL or a new secret counts from now on.
			$active = Subscriptions::is_active( $delivery['subscription_id'] );
			if ( self::read_failed() ) {
				return self::retry( 'subscription_unreadable' );
			}
			$subscription = Subscriptions::find( $delivery['subscription_id'] );
			if ( null === $subscription ) {
				return self::failure( 'subscription_deleted' );
			}
			if ( ! $is_ping && ! $active ) {
				return self::failure( Deliveries::PAUSED );
			}
			$headers = Signer::headers( $delivery['event'], $delivery['delivery_id'], $subscription['id'], $delivery['body'], $subscription['secret'], self::now() );
			return Transport::send( $subscription['target_url'], $delivery['body'], $headers );
		} catch ( \Throwable $e ) {
			// Usually another plugin's HTTP hook.
			Events::log( $delivery['event'], $e );
			return self::retry( 'exception' );
		}
	}

	/**
	 * Store the result of an attempt, and act on it.
	 *
	 * A failure is counted and announced only when it was stored. Otherwise the delivery
	 * was deleted, or taken over by a run that reports it.
	 *
	 * @param int   $id       Delivery post ID.
	 * @param array $delivery Delivery as claimed.
	 * @param array $result   Result of the attempt.
	 * @phpstan-param Delivery $delivery
	 * @phpstan-param Result   $result
	 */
	private static function settle( int $id, array $delivery, array $result ): void {
		$subscription_id = $delivery['subscription_id'];
		$is_ping         = Payload::PING === $delivery['event'];

		if ( 'delivered' === $result['outcome'] ) {
			Deliveries::finish( $id, Deliveries::DELIVERED, $result );
			Subscriptions::record_success( $subscription_id, $is_ping );
			return;
		}

		if ( 'retry' === $result['outcome'] && ! $is_ping && $delivery['attempts'] < Deliveries::MAX_ATTEMPTS ) {
			$delay = self::RETRY_DELAYS[ max( 1, $delivery['attempts'] ) - 1 ];
			Deliveries::reschedule( $id, self::now() + $delay, $result );
			// Paused or deleted during the request: nothing may stay queued, as no run may follow.
			self::may_send( $subscription_id );
			return;
		}

		if ( 'subscription_deleted' === $result['error'] ) {
			Deliveries::delete_for_subscription( $subscription_id );
			return;
		}
		if ( ! Deliveries::finish( $id, Deliveries::FAILED, $result ) || $is_ping || Deliveries::PAUSED === $result['error'] ) {
			return;
		}
		if ( Subscriptions::record_failure( $subscription_id ) ) {
			Deliveries::fail_queued( $subscription_id, Deliveries::PAUSED );
		}
		Deliveries::announce_failure( $delivery['delivery_id'], $subscription_id, $delivery['event'], $result['error'] );
	}

	/**
	 * The result of an attempt that broke off and may work later.
	 *
	 * @param string $error Short code.
	 * @return array
	 * @phpstan-return Result
	 */
	private static function retry( string $error ): array {
		return array( 'outcome' => 'retry' ) + self::failure( $error );
	}

	/**
	 * The result of an attempt that cannot work.
	 *
	 * @param string $error Short code.
	 * @return array
	 * @phpstan-return Result
	 */
	private static function failure( string $error ): array {
		return array(
			'outcome'     => 'failed',
			'code'        => 0,
			'duration_ms' => 0,
			'error'       => $error,
		);
	}
}
