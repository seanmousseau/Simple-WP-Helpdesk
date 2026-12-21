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
 * @phpstan-type Result array{outcome: string, code: int, duration_ms: int, error: string, url?: string}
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

	/** Seconds an attempt may take before its subscription counts as slow. */
	private const SLOW = 5;

	/**
	 * Replacement for time() in tests.
	 *
	 * @var (\Closure(): int)|null
	 */
	private static ?\Closure $clock = null;

	/**
	 * Whether the last pause failed all queued deliveries. See {@see last_cleanup_complete()}.
	 *
	 * @var bool
	 */
	private static bool $cleanup_complete = true;

	/**
	 * Hook everything up. Called once, when the plugin loads, on every request.
	 */
	public static function boot(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- One minute; each run is bounded.
		add_action( self::HOOK, array( self::class, 'run' ), 10, 0 );
		// Plugin updates do not run the activation hook, so this is where the event comes back.
		add_action( 'admin_init', array( self::class, 'sync_on_admin_init' ), 10, 0 );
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
	 * The `admin_init` callback: {@see sync_schedule()} without a return value, as a hook callback has none.
	 */
	public static function sync_on_admin_init(): void {
		self::sync_schedule();
	}

	/**
	 * Schedule the cron event while any subscription is enabled, and clear it otherwise.
	 *
	 * An auto-paused subscription counts as enabled: what a crash left in `swh_sending`
	 * still has to be dealt with. So does a delivery that is in `swh_sending` while no
	 * subscription is enabled, such as a test ping of a disabled webhook that was
	 * interrupted. Call this after every change to the subscriptions.
	 *
	 * @return bool True when the event exists after the call, or is not needed. False when
	 *              WordPress refused to schedule it, or the subscriptions could not be read.
	 */
	public static function sync_schedule(): bool {
		$enabled = in_array( true, array_column( Subscriptions::all( true ), 'enabled' ), true );
		if ( self::read_failed() ) {
			return false; // Looks like no subscriptions at all, but says nothing.
		}
		$enabled   = $enabled || Deliveries::has_sending();
		$scheduled = false !== wp_next_scheduled( self::HOOK );
		if ( $enabled && ! $scheduled ) {
			// boot() ran when the plugin file was loaded, also during activation, so WordPress knows the schedule.
			$result = wp_schedule_event( self::now(), self::SCHEDULE, self::HOOK );
			return false !== $result && ! $result instanceof \WP_Error;
		}
		if ( ! $enabled && $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
		return true;
	}

	/**
	 * Send what is due. The cron handler.
	 *
	 * Tries each delivery at most once. Subscriptions marked slow go last, so that one
	 * whose receiver hangs cannot use up the run while others wait; see {@see next()}.
	 */
	public static function run(): void {
		self::send_due();
		// Nothing may stay scheduled for work that is gone, such as an interrupted ping.
		self::sync_schedule();
	}

	/**
	 * The body of {@see run()}: sweep, then send what is due within the time budget.
	 */
	private static function send_due(): void {
		$started = self::now();
		Deliveries::reclaim_stale( $started );
		$tried = array();
		$turns = array();
		while ( self::now() - $started < self::BUDGET ) {
			$id = count( $tried ) < self::BATCH ? self::next( $tried, Subscriptions::slow(), $turns ) : 0;
			// Selecting can take long: a new attempt must not start after the budget has run out.
			// The clock moves while next() runs, which static analysis cannot see.
			if ( 0 === $id || self::now() - $started >= self::BUDGET ) { // @phpstan-ignore greaterOrEqual.alwaysFalse
				return;
			}
			$tried[] = $id;
			try {
				$subscription_id = self::process( $id );
				// Its second turn starts a new round.
				$turns = in_array( $subscription_id, $turns, true ) ? array( $subscription_id ) : array_merge( $turns, array( $subscription_id ) );
			} catch ( \Throwable $e ) {
				// The result could not be stored. The delivery returns to the queue once its claim is stale.
				Events::log( 'delivery', $e );
			}
		}
	}

	/**
	 * The delivery to try next: the earliest one due of a subscription that is not slow.
	 *
	 * When there is none, the slow subscriptions take turns.
	 *
	 * @param array $tried Delivery post IDs already tried in this run.
	 * @param array $slow  IDs of the slow subscriptions.
	 * @param array $turns IDs of the subscriptions that had their turn in this round.
	 * @phpstan-param list<int>    $tried
	 * @phpstan-param list<string> $slow
	 * @phpstan-param list<string> $turns
	 * @return int Delivery post ID, or 0 when nothing is left.
	 */
	private static function next( array $tried, array $slow, array $turns ): int {
		foreach ( array() === $slow ? array( $slow ) : array( $slow, $turns, array() ) as $skip ) {
			// Fewer than BATCH were tried, so they cannot fill this list.
			$left = array_diff( Deliveries::due( self::now(), self::BATCH, $skip ), $tried );
			if ( array() !== $left ) {
				return (int) reset( $left );
			}
		}
		return 0;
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

		// If this request dies now, the cron run has to find the ping, even with no webhook enabled.
		// Without that event nothing could clean it up, so it is not sent.
		if ( ! self::sync_schedule() ) {
			$result = self::failure( 'save_failed' );
			try {
				self::settle( $id, $delivery, $result );
			} catch ( \Throwable $e ) {
				Events::log( Payload::PING, $e );
			}
			return $result;
		}
		$result = self::attempt( $id, $delivery );
		if ( 'delivered' !== $result['outcome'] ) {
			$result['outcome'] = 'failed';
		}
		try {
			self::settle( $id, $delivery, $result );
		} catch ( \Throwable $e ) {
			Events::log( Payload::PING, $e );
		}
		try {
			self::sync_schedule();
		} catch ( \Throwable $e ) {
			Events::log( Payload::PING, $e ); // The result below is what the admin asked for.
		}
		unset( $result['url'] ); // For the caller's response: never the URL.
		return $result;
	}

	/**
	 * Queue a copy of a delivery for the next run. Never throws.
	 *
	 * The body is the same, byte for byte, except for a new delivery ID.
	 *
	 * @param int $delivery_id Delivery post ID.
	 * @return int Post ID of the copy. 0 when nothing will be sent: the delivery is gone, unreadable
	 *             or a ping, its subscription is not active, or the copy could not be stored. When the
	 *             queue is full for its subscription, the copy exists but has failed with `queue_full`.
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
		self::$cleanup_complete = true;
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
			// The pause stands even when a queued delivery could not be failed now: may_send() fails the rest on the next run.
			// A request already in flight is marked too, so its failure is the pause's, not the endpoint's.
			$marked                 = Deliveries::mark_sending_paused( $subscription_id );
			self::$cleanup_complete = Deliveries::fail_queued( $subscription_id, Deliveries::PAUSED ) && $marked;
		}
		self::sync_schedule();
		return true;
	}

	/**
	 * Whether the last pause by {@see set_enabled()} also failed every queued delivery.
	 *
	 * False means the webhook is paused, but a few deliveries are still queued and the next run
	 * fails them. True after any other call.
	 */
	public static function last_cleanup_complete(): bool {
		return self::$cleanup_complete;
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
	 * @return string ID of its subscription, or '' when unknown.
	 */
	private static function process( int $id ): string {
		$listed = Deliveries::get( $id );
		if ( null === $listed || Deliveries::QUEUED !== $listed['status'] ) {
			return $listed['subscription_id'] ?? ''; // Deleted, or dealt with since it was listed.
		}
		$subscription_id = $listed['subscription_id'];
		// Without an ID there is no subscription to ask. The delivery is claimed and failed below.
		if ( '' !== $subscription_id && true !== self::may_send( $subscription_id ) ) {
			return $subscription_id;
		}
		// Deliveries hold the ticket's personal data: a deleted ticket's are never sent, even when the
		// clean-up at deletion failed. A ticket that cannot be read is not "deleted": the delivery stays queued.
		if ( $listed['ticket_id'] > 0 ) {
			if ( Deliveries::ticket_gone( $listed['ticket_id'] ) ) {
				Deliveries::delete_for_ticket( $listed['ticket_id'] );
				return $subscription_id;
			}
			if ( self::read_failed() ) {
				return $subscription_id; // The ticket could not be read: not now.
			}
		}
		// Stored before the webhook was paused and resumed: it belongs to the time before the pause.
		if ( '' !== $subscription_id && Payload::PING !== $listed['event'] ) {
			$predates = Deliveries::predates_resume( $subscription_id, $listed['created_at'] );
			if ( null === $predates ) {
				return $subscription_id; // The resume time could not be read: not now, never "send".
			}
			if ( $predates ) {
				Deliveries::fail_paused( $id );
				return $subscription_id;
			}
		}
		if ( ! Deliveries::claim( $id, self::now() ) ) {
			return $subscription_id;
		}
		$delivery = Deliveries::get( $id );
		if ( null === $delivery ) {
			return $subscription_id; // Its ticket was deleted just now.
		}
		self::settle( $id, $delivery, self::attempt( $id, $delivery ) );
		return $subscription_id;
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
		if ( Subscriptions::is_gone( $subscription_id ) ) {
			Deliveries::delete_for_subscription( $subscription_id );
			return false;
		}
		if ( Subscriptions::read_failed() ) {
			return null; // Neither gone nor readable: not now, and nothing is changed.
		}
		Deliveries::fail_queued( $subscription_id, Deliveries::PAUSED );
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
	 * @param int   $id       Delivery post ID.
	 * @param array $delivery Delivery as stored.
	 * @phpstan-param Delivery $delivery
	 * @return array
	 * @phpstan-return Result
	 */
	private static function attempt( int $id, array $delivery ): array {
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
			$subscription = Subscriptions::find( $delivery['subscription_id'], true );
			if ( null === $subscription ) {
				// A read that failed looks like a deleted webhook. Only a confirmed delete fails the delivery.
				return Subscriptions::is_gone( $delivery['subscription_id'] ) ? self::failure( 'subscription_deleted' ) : self::retry( 'subscription_unreadable' );
			}
			if ( ! $is_ping && ! $active ) {
				return self::failure( Deliveries::PAUSED );
			}
			// A pause and a resume since the claim leave `$active` true; only the mark shows them. A pause that
			// lands after this read, while the request is open, is accepted: the delivery is already on its way.
			if ( ! $is_ping && Deliveries::is_abandoned( $id ) ) {
				return self::failure( Deliveries::PAUSED );
			}
			$headers = Signer::headers( $delivery['event'], $delivery['delivery_id'], $subscription['id'], $delivery['body'], $subscription['secret'], self::now() );
			$started = self::now();
			try {
				// The URL travels with the result, so that it counts only for the URL it was sent to.
				return Transport::send( $subscription['target_url'], $delivery['body'], $headers ) + array( 'url' => $subscription['target_url'] );
			} finally {
				self::note_speed( $subscription['id'], self::now() - $started );
			}
		} catch ( \Throwable $e ) {
			// Usually another plugin's HTTP hook.
			Events::log( $delivery['event'], $e );
			return self::retry( 'exception' );
		}
	}

	/**
	 * Mark a subscription as slow, or clear the mark, after an attempt. Never throws.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param int    $seconds         How long the attempt took, DNS lookup included.
	 */
	private static function note_speed( string $subscription_id, int $seconds ): void {
		try {
			Subscriptions::mark_slow( $subscription_id, $seconds >= self::SLOW );
		} catch ( \Throwable $e ) {
			Events::log( 'delivery', $e ); // Only the order of sending depends on it.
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
			// Only a result that the log accepted counts: a reclaimed or deleted delivery does not.
			if ( Deliveries::finish( $id, Deliveries::DELIVERED, $result ) ) {
				Subscriptions::record_success( $subscription_id, $is_ping, $result['url'] ?? null );
			}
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
		if ( Deliveries::is_abandoned( $id ) ) {
			// Paused while the request was open: finish() kept the pause mark. Not an endpoint failure, so neither
			// counted nor announced.
			return;
		}
		if ( Subscriptions::record_failure( $subscription_id, $result['url'] ?? null ) ) {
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
