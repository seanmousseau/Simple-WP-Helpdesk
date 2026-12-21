<?php
declare(strict_types=1);

namespace SWH\Webhooks;

use function __;
use function do_action;
use function get_date_from_gmt;
use function get_post_meta;
use function get_transient;
use function is_wp_error;
use function register_post_status;
use function register_post_type;
use function set_transient;
use function update_meta_cache;
use function update_post_meta;
use function wp_cache_delete;
use function wp_insert_post;

/**
 * Stored webhook deliveries: the queue, the log and the failed list in one.
 *
 * Each delivery is a private `swh_webhook_delivery` post whose parent is the
 * ticket. The JSON body is base64 in `post_content`, because WordPress strips
 * backslashes and may strip HTML on save. The rest is post meta. A subscription's
 * secret is never stored here.
 *
 * **Status.** `swh_queued` → `swh_sending` → `swh_delivered` or `swh_failed`, or back
 * to `swh_queued` for a retry. Every change is one UPDATE that names the status it
 * expects, so of two processes only one succeeds.
 *
 * **Claims.** While a delivery is `swh_sending`, `post_modified_gmt` is the time it was
 * claimed. A result is stored only while that claim still stands.
 *
 * **Plain SQL on purpose.** Queries must not depend on registered post types or
 * statuses (uninstall runs without them) or on filters of other plugins.
 *
 * @phpstan-type Delivery array{subscription_id: string, event: string, delivery_id: string, body: string, attempts: int, next_attempt_at: int, code: int, duration_ms: int, error: string, status: string, ticket_id: int, created_at: int}
 *
 * @since 4.2.0
 */
final class Deliveries {

	/** Exactly 20 characters, WordPress's limit. */
	public const POST_TYPE = 'swh_webhook_delivery';

	public const QUEUED    = 'swh_queued';
	public const SENDING   = 'swh_sending';
	public const DELIVERED = 'swh_delivered';
	public const FAILED    = 'swh_failed';

	/** Attempts in total: the first one plus five retries. */
	public const MAX_ATTEMPTS = 6;

	/**
	 * Queued deliveries across the site from which on each subscription may queue only its
	 * equal share of this number. So the total is at most about twice this. Approximate when
	 * several requests store at once. See {@see is_full()}.
	 */
	public const MAX_QUEUED = 1000;

	/** Finished deliveries kept per subscription. */
	public const KEEP_FINISHED = 100;

	/** Seconds after which a delivery still marked as sending is considered abandoned. */
	public const STALE_AFTER = 300;

	/** A next attempt further away than this cannot be real (the longest retry delay is 6 hours). */
	private const MAX_DELAY = 86400;

	/** An interrupted delivery older than this is given up, even if its attempts could not be counted. */
	private const MAX_AGE = 3 * 86400;

	/**
	 * Error of a delivery that was not sent because its subscription was paused.
	 *
	 * On a delivery that is still `swh_sending` it is a mark: if this attempt does not
	 * succeed, there must be no other one. See {@see abandon()}.
	 */
	public const PAUSED = 'subscription_paused';

	private const META_SUBSCRIPTION = '_swh_webhook_subscription_id';
	private const META_EVENT        = '_swh_webhook_event';
	private const META_DELIVERY_ID  = '_swh_webhook_delivery_id';
	private const META_ATTEMPTS     = '_swh_webhook_attempts';
	private const META_NEXT         = '_swh_webhook_next_attempt_at';
	private const META_CODE         = '_swh_webhook_code';
	private const META_DURATION     = '_swh_webhook_duration_ms';
	private const META_ERROR        = '_swh_webhook_error';

	/** Transient that keeps {@see sweep_orphans()} to once a day. */
	private const ORPHAN_SWEEP = 'swh_webhook_orphan_sweep';

	/** Rows {@see sweep_orphans()} deletes in one run, and IDs {@see fail_queued()} changes in one statement. */
	private const ORPHAN_BATCH = 1000;
	private const FAIL_CHUNK   = 200;

	/**
	 * Claim time (GMT) of each delivery this process is sending.
	 *
	 * @var array<int, string>
	 */
	private static array $claims = array();

	/**
	 * Register the post type and its statuses. Runs on `init`.
	 *
	 * The capability type is the post type itself, which no role has, so a
	 * delivery cannot be read or changed through a generic post screen or XML-RPC.
	 */
	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'label'               => __( 'Webhook deliveries', 'simple-wp-helpdesk' ),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'can_export'          => false,
				'supports'            => false,
				'rewrite'             => false,
				'query_var'           => false,
				'has_archive'         => false,
				'hierarchical'        => false,
				'delete_with_user'    => false,
				'capability_type'     => self::POST_TYPE,
				'map_meta_cap'        => true,
			)
		);
		foreach ( array( self::QUEUED, self::SENDING, self::DELIVERED, self::FAILED ) as $status ) {
			register_post_status(
				$status,
				array(
					'public'                    => false,
					'internal'                  => true,
					'exclude_from_search'       => true,
					'show_in_admin_all_list'    => false,
					'show_in_admin_status_list' => false,
				)
			);
		}
	}

	/**
	 * Store one delivery, ready for the next cron run.
	 *
	 * The row is inserted as `swh_sending` and queued only once its meta is
	 * written, so a cron run in between cannot pick up half a delivery. When the
	 * queue is full for this subscription, the delivery is stored as failed with `queue_full`
	 * and `swh_webhook_failed` fires, except for a ping.
	 *
	 * @param array<string, mixed> $subscription Subscription as stored; only its ID is used.
	 * @param string               $event        One of {@see Subscriptions::EVENTS}, or `ping`.
	 * @param int                  $ticket_id    Ticket post ID, or 0 for none.
	 * @param int                  $occurred_at  Unix time the event happened.
	 * @param array<string, mixed> $data         The body's `data`.
	 * @param array<string, mixed> $changes      The body's `changes`.
	 * @return int Post ID, or 0 when the ticket was deleted meanwhile and nothing is kept.
	 * @throws \InvalidArgumentException With `invalid_subscription`, `invalid_event` or `invalid_delivery_id`; \JsonException when the data cannot be encoded.
	 * @throws \RuntimeException With `save_failed` when the delivery could not be stored.
	 * @throws \Throwable Whatever another plugin's save hook threw. Nothing is kept then.
	 */
	public static function enqueue( array $subscription, string $event, int $ticket_id, int $occurred_at, array $data, array $changes = array() ): int {
		$subscription_id = self::subscription_id( $subscription );
		$delivery_id     = Subscriptions::new_uuid();
		$body            = Payload::build( $event, $delivery_id, $occurred_at, $data, $changes );
		return self::add_to_queue( $subscription_id, $event, $ticket_id, $delivery_id, $body );
	}

	/**
	 * Queue a copy of a delivery: the same body, byte for byte, with a new delivery ID.
	 *
	 * Stores like {@see enqueue()}, including the queue limit. The original stays as it is.
	 *
	 * @param int $id Delivery post ID.
	 * @return int Post ID of the copy, or 0 when the delivery or its ticket is gone, or its body cannot be read.
	 * @throws \RuntimeException With `save_failed` when the copy could not be stored; anything another plugin's save hook threw.
	 */
	public static function copy( int $id ): int {
		$delivery    = self::get( $id );
		$delivery_id = Subscriptions::new_uuid();
		$body        = null === $delivery ? '' : Payload::with_delivery_id( $delivery['body'], $delivery_id );
		if ( null === $delivery || '' === $body ) {
			return 0;
		}
		return self::add_to_queue( $delivery['subscription_id'], $delivery['event'], $delivery['ticket_id'], $delivery_id, $body );
	}

	/**
	 * Store a test ping that the caller sends itself, right now.
	 *
	 * It is stored as being sent, with its one attempt counted, and is never queued. So
	 * a cron run cannot pick it up, and the queue limit does not apply. If the caller dies,
	 * {@see reclaim_stale()} fails it.
	 *
	 * @param array<string, mixed> $subscription Subscription as stored; only its ID is used.
	 * @param int                  $now          Unix time.
	 * @param array<string, mixed> $data         The body's `data`.
	 * @return int Post ID, to pass to {@see get()} and {@see finish()}.
	 * @throws \InvalidArgumentException With `invalid_subscription`; \JsonException when the data cannot be encoded.
	 * @throws \RuntimeException With `save_failed` when it could not be stored; anything another plugin's save hook threw.
	 */
	public static function open_ping( array $subscription, int $now, array $data ): int {
		$subscription_id = self::subscription_id( $subscription );
		$delivery_id     = Subscriptions::new_uuid();
		return self::insert( $subscription_id, Payload::PING, 0, $delivery_id, Payload::build( Payload::PING, $delivery_id, $now, $data ), 1 );
	}

	/**
	 * The subscription's ID.
	 *
	 * @param array<string, mixed> $subscription Subscription as stored.
	 * @throws \InvalidArgumentException With `invalid_subscription`.
	 */
	private static function subscription_id( array $subscription ): string {
		$id = $subscription['id'] ?? null;
		if ( ! is_string( $id ) || ! Subscriptions::is_uuid( $id ) ) {
			throw new \InvalidArgumentException( 'invalid_subscription' );
		}
		return $id;
	}

	/**
	 * Insert a delivery and queue it, or fail it when the queue is full.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param string $event           Event name.
	 * @param int    $ticket_id       Ticket post ID, or 0 for none.
	 * @param string $delivery_id     Delivery UUID.
	 * @param string $body            JSON body.
	 * @return int Post ID, or 0 when the ticket is gone.
	 * @throws \RuntimeException With `save_failed` (the row could not be queued, or failed as paused after a pause and resume), or `ticket_unreadable` when the ticket could not be looked up. Nothing is kept then.
	 */
	private static function add_to_queue( string $subscription_id, string $event, int $ticket_id, string $delivery_id, string $body ): int {
		$full = self::is_full( $subscription_id );
		$id   = self::insert( $subscription_id, $event, $ticket_id, $delivery_id, $body, 0 );
		if ( 0 === $id ) {
			return 0;
		}
		if ( $full ) {
			if ( ! self::finish( $id, self::FAILED, array( 'error' => 'queue_full' ) ) ) {
				// The refusal could not be stored. Left as it is, the row would stay `swh_sending` and be sent later.
				self::remove( array( $id ) );
				throw new \RuntimeException( 'save_failed' );
			}
			// A pause that landed meanwhile kept its mark: the delivery failed as paused, not as full.
			if ( Payload::PING !== $event && ! self::is_abandoned( $id ) ) {
				self::announce_failure( $delivery_id, $subscription_id, $event, 'queue_full' );
			}
		} elseif ( ! self::move( $id, self::SENDING, self::QUEUED, null, null, self::not_paused_sql() ) ) {
			if ( self::is_abandoned( $id ) ) {
				// The subscription was paused and resumed while this was stored: it belongs to the time before the pause.
				// Left as it is, the row would stay `swh_sending` and be sent later, so it is failed or it is not kept.
				$failed = self::finish_paused( $id );
				if ( ! $failed ) {
					// Another process may have failed it as paused first: that row is settled and is kept as it is.
					$now    = self::status_of( $id );
					$failed = self::FAILED === $now;
					if ( self::SENDING === $now ) {
						$failed = self::finish_paused( $id ); // The move was lost: one more try.
					}
				}
				if ( ! $failed ) {
					self::remove( array( $id ) );
					throw new \RuntimeException( 'save_failed' );
				}
			} else {
				self::remove( array( $id ) );
				throw new \RuntimeException( 'save_failed' );
			}
		} elseif ( Payload::PING !== $event && true === self::predates_resume( $subscription_id, self::created_at( $id ) ) ) {
			// Stored before the pause, queued after the resume: it never goes out. A pause may fail it first.
			// An unreadable resume time (null) leaves it queued: the dispatcher asks again before it sends.
			self::fail_paused( $id );
		}
		return $id;
	}

	/**
	 * Fail a queued delivery that was stored before its subscription was last resumed.
	 *
	 * Nothing is counted and no hook fires. Does nothing for a ping, or when the delivery is no longer queued.
	 *
	 * @param int $id Delivery post ID.
	 * @return bool Whether it failed now.
	 */
	public static function fail_paused( int $id ): bool {
		// The reason first, like every other failing path: once the status changes, another process may act on it.
		// The same status condition as fail_queued(): a row that is no longer queued keeps its own result.
		global $wpdb;
		$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND post_id = %d AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_status = %s )", self::PAUSED, self::META_ERROR, $id, self::QUEUED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only placeholders are interpolated.
		self::forget( $id );
		if ( 0 === $written ) {
			// No reason row (a damaged delivery): add it, but only while the delivery is queued, then try once more.
			$added = self::insert_meta_if_absent( $id, self::META_ERROR, self::PAUSED, self::QUEUED );
			if ( false !== $added ) {
				$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND post_id = %d AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_status = %s )", self::PAUSED, self::META_ERROR, $id, self::QUEUED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only placeholders are interpolated.
				self::forget( $id );
			} else {
				$written = false;
			}
		}
		if ( false === $written ) {
			return false; // Without its reason, the status is left alone.
		}
		if ( ! self::move( $id, self::QUEUED, self::FAILED ) ) {
			return false;
		}
		self::trim( self::meta_string( $id, self::META_SUBSCRIPTION ) );
		return true;
	}

	/**
	 * Whether a delivery of this subscription was stored before the subscription was last resumed.
	 *
	 * A delivery stored in the same second as the resume counts as after it.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param int    $created_at      Unix time the delivery was stored; 0 when unknown.
	 * @return bool|null Null when the resume time could not be read: the answer is not known, so the delivery is not sent.
	 */
	public static function predates_resume( string $subscription_id, int $created_at ): ?bool {
		if ( $created_at <= 0 ) {
			return false;
		}
		$resumed = Subscriptions::resumed_at( $subscription_id );
		return null === $resumed ? null : $created_at < $resumed;
	}

	/** Unix time a delivery was stored, read fresh; 0 when unknown. */
	private static function created_at( int $id ): int {
		global $wpdb;
		$stored  = $wpdb->get_var( $wpdb->prepare( "SELECT post_date_gmt FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s", $id, self::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$created = is_string( $stored ) ? strtotime( $stored . ' UTC' ) : false;
		return false === $created ? 0 : $created;
	}

	/**
	 * Fail a delivery in `swh_sending` as paused. The result and the claim are the caller's.
	 *
	 * @param int $id Delivery post ID.
	 * @return bool Whether the delivery now has the failed status.
	 */
	private static function finish_paused( int $id ): bool {
		if ( ! self::move( $id, self::SENDING, self::FAILED ) ) {
			return false;
		}
		self::store_meta( $id, array( self::META_ERROR => self::PAUSED ) );
		self::trim( self::meta_string( $id, self::META_SUBSCRIPTION ) );
		return true;
	}

	/** A delivery's status, read fresh; null when it is missing or the read failed. */
	private static function status_of( int $id ): ?string {
		global $wpdb;
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s", $id, self::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_string( $status ) ? $status : null;
	}

	/** Prepared SQL condition: the delivery has no pause mark. */
	private static function not_paused_sql(): string {
		global $wpdb;
		return $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = {$wpdb->posts}.ID AND pm.meta_key = %s AND pm.meta_value = %s )", self::META_ERROR, self::PAUSED ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Insert a delivery as `swh_sending` and check that it was stored as meant.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param string $event           Event name.
	 * @param int    $ticket_id       Ticket post ID, or 0 for none.
	 * @param string $delivery_id     Delivery UUID.
	 * @param string $body            JSON body.
	 * @param int    $attempts        Attempts already started.
	 * @return int Post ID, or 0 when the ticket is gone and nothing is kept.
	 * @throws \RuntimeException With `save_failed` (the row could not be queued, or failed as paused after a pause and resume), or `ticket_unreadable` when the ticket could not be looked up. Nothing is kept then.
	 * @throws \Throwable Whatever another plugin's save hook threw. Nothing is kept then.
	 */
	private static function insert( string $subscription_id, string $event, int $ticket_id, string $delivery_id, string $body, int $attempts ): int {
		global $wpdb;
		$now = time();
		$gmt = gmdate( 'Y-m-d H:i:s', $now );
		try {
			$id = wp_insert_post(
				array(
					// Given only the local time, core gets the GMT one wrong by an hour when the clocks go back.
					'post_date'      => get_date_from_gmt( $gmt ),
					'post_date_gmt'  => $gmt,
					'post_type'      => self::POST_TYPE,
					'post_status'    => self::SENDING,
					'post_parent'    => $ticket_id,
					'post_author'    => 0,
					'post_name'      => $delivery_id,
					'post_content'   => base64_encode( $body ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Keeps the bytes intact; see the class docblock.
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
					'meta_input'     => array(
						self::META_SUBSCRIPTION => $subscription_id,
						self::META_EVENT        => $event,
						self::META_DELIVERY_ID  => $delivery_id,
						self::META_ATTEMPTS     => $attempts,
						self::META_NEXT         => $now,
						self::META_CODE         => 0,
						self::META_DURATION     => 0,
						self::META_ERROR        => '',
					),
				),
				true
			);
		} catch ( \Throwable $e ) {
			// A save hook of another plugin threw. The row may exist; left alone it would be sent later.
			self::remove( self::ids( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s", $delivery_id ) ) ?? array() );
			throw $e;
		}
		if ( is_wp_error( $id ) || $id <= 0 ) {
			throw new \RuntimeException( 'save_failed' );
		}

		$expected = array( $subscription_id, $event, $delivery_id, $body, self::SENDING, $ticket_id );
		if ( ! self::stored_as( $id, $expected ) ) {
			// Another plugin changed the post on save. Put the columns back and check once more.
			self::restore_row( $id, $body, $ticket_id );
			if ( ! self::stored_as( $id, $expected ) ) {
				self::remove( array( $id ) );
				throw new \RuntimeException( 'save_failed' );
			}
		}

		// The ticket may have been deleted since the caller read it. Its deliveries go with it.
		if ( $ticket_id > 0 ) {
			try {
				$exists = self::ticket_exists( $ticket_id );
			} catch ( \RuntimeException $e ) {
				// Not knowing is not the same as deleted: keep nothing, and say so.
				self::remove( array( $id ) );
				throw $e;
			}
			if ( ! $exists ) {
				self::remove( array( $id ) );
				return 0;
			}
		}

		return $id;
	}

	/**
	 * Queued deliveries whose next attempt is due, earliest first.
	 *
	 * A next attempt that is missing, not a number (SQL reads it as 0) or impossibly
	 * far away counts as due, so damaged data can never hide a delivery.
	 *
	 * @param int           $now                Unix time.
	 * @param int           $limit              Most IDs to return.
	 * @param array<string> $skip_subscriptions IDs of subscriptions to leave out.
	 * @return list<int> Post IDs. Empty after a database error: nothing is sent and the next run asks again.
	 */
	public static function due( int $now, int $limit, array $skip_subscriptions = array() ): array {
		global $wpdb;
		$skip = '';
		if ( array() !== $skip_subscriptions ) {
			$in   = implode( ', ', array_fill( 0, count( $skip_subscriptions ), '%s' ) );
			$skip = $wpdb->prepare( "AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = %s AND s.meta_value IN ( $in ) )", self::META_SUBSCRIPTION, ...$skip_subscriptions ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
		}
		return self::ids(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = %s AND p.post_status = %s
				AND ( m.meta_value IS NULL OR CAST( m.meta_value AS SIGNED ) <= %d OR CAST( m.meta_value AS SIGNED ) > %d ) ",
				self::META_NEXT,
				self::POST_TYPE,
				self::QUEUED,
				$now,
				$now + self::MAX_DELAY
			) . $skip . $wpdb->prepare( ' GROUP BY p.ID ORDER BY MIN( CAST( m.meta_value AS SIGNED ) ), p.ID LIMIT %d', $limit )
		) ?? array(); // A failed read lists nothing; the next run asks again.
	}

	/**
	 * Take one queued delivery that is due. Only one process can succeed.
	 *
	 * Whether it is due is checked by the claiming UPDATE itself: since the caller
	 * listed it, another run may have tried it and rescheduled it.
	 *
	 * The attempt is counted here, before anything is sent, so a delivery that
	 * crashes PHP every time still runs out of attempts.
	 *
	 * @param int      $id  Delivery post ID.
	 * @param int|null $now Unix time; the current time when null.
	 */
	public static function claim( int $id, ?int $now = null ): bool {
		global $wpdb;
		$now        = $now ?? time();
		$claimed_at = gmdate( 'Y-m-d H:i:s', $now );
		// The same rule as due(), the other way round.
		$is_due = $wpdb->prepare(
			" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = {$wpdb->posts}.ID AND m.meta_key = %s AND CAST( m.meta_value AS SIGNED ) > %d AND CAST( m.meta_value AS SIGNED ) <= %d )",
			self::META_NEXT,
			$now,
			$now + self::MAX_DELAY
		);
		if ( ! self::move( $id, self::QUEUED, self::SENDING, null, $claimed_at, (string) $is_due ) ) {
			return false;
		}
		// When the attempt cannot be counted, do not send. The delivery returns to the queue as
		// stale. If this never gets better, reclaim_stale() gives it up after MAX_AGE.
		if ( ! update_post_meta( $id, self::META_ATTEMPTS, self::meta_int( $id, self::META_ATTEMPTS ) + 1 ) ) {
			return false;
		}
		self::$claims[ $id ] = $claimed_at;
		return true;
	}

	/**
	 * Whether any delivery is in `swh_sending`: being sent now, or left by a process that died.
	 *
	 * True after a failed read, because then it cannot be said that nothing needs a sweep.
	 */
	public static function has_sending(): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s LIMIT 1", self::POST_TYPE, self::SENDING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $found || '' !== $wpdb->last_error;
	}

	/**
	 * Deal with deliveries left in `swh_sending` by a process that died.
	 *
	 * They go back to the queue, or fail as `interrupted` when all attempts are
	 * used or the delivery is three days old; that counts toward auto-pause and fires
	 * `swh_webhook_failed`. An interrupted ping always fails, and does neither, because
	 * pings are never retried. One marked by {@see abandon()} fails as `subscription_paused`,
	 * and does neither. An exception from another plugin's hook is logged and
	 * leaves that delivery for the next sweep.
	 *
	 * @param int $now Unix time.
	 * @return int Deliveries moved out of `swh_sending`.
	 */
	public static function reclaim_stale( int $now ): int {
		global $wpdb;
		if ( ! self::sweep_orphans() ) {
			// A code only, no names or text. The sweep tries again on the next run, because its day marker stays unset.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the only trace of a clean-up that failed.
			error_log( 'Simple WP Helpdesk: webhook orphan_sweep_failed' );
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND post_modified_gmt < %s ORDER BY ID", self::POST_TYPE, self::SENDING, gmdate( 'Y-m-d H:i:s', $now - self::STALE_AFTER ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$moved = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_object( $row ) || ! isset( $row->ID, $row->post_modified_gmt ) || ! is_numeric( $row->ID ) || ! is_string( $row->post_modified_gmt ) ) {
				continue;
			}
			try {
				$moved += self::reclaim( (int) $row->ID, $row->post_modified_gmt, $now ) ? 1 : 0;
			} catch ( \Throwable $e ) {
				Events::log( 'delivery', $e );
			}
		}
		return $moved;
	}

	/**
	 * Delete delivery meta whose post is gone, at most once a day.
	 *
	 * {@see remove()} deletes the post first, so a failed second statement leaves its meta behind. Nothing
	 * else ever reads those rows. A full batch leaves the day marker unset, so the next run continues.
	 *
	 * @return bool False after a database error.
	 */
	public static function sweep_orphans(): bool {
		global $wpdb;
		if ( false !== get_transient( self::ORPHAN_SWEEP ) ) {
			return true;
		}
		$keys    = array( self::META_SUBSCRIPTION, self::META_EVENT, self::META_DELIVERY_ID, self::META_ATTEMPTS, self::META_NEXT, self::META_CODE, self::META_DURATION, self::META_ERROR );
		$marks   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ( SELECT meta_id FROM ( SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN ( $marks ) AND post_id NOT IN ( SELECT ID FROM {$wpdb->posts} ) LIMIT %d ) AS orphans )", ...array_merge( $keys, array( self::ORPHAN_BATCH ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
		if ( false === $deleted ) {
			return false;
		}
		if ( $deleted < self::ORPHAN_BATCH ) {
			set_transient( self::ORPHAN_SWEEP, 1, DAY_IN_SECONDS );
		}
		return true;
	}

	/**
	 * Move one abandoned delivery out of `swh_sending`; see {@see reclaim_stale()}.
	 *
	 * @param int    $id    Delivery post ID.
	 * @param string $claim Claim time of the process that died.
	 * @param int    $now   Unix time.
	 * @return bool Whether it was moved.
	 */
	private static function reclaim( int $id, string $claim, int $now ): bool {
		$delivery = self::get( $id );
		if ( null === $delivery ) {
			return false;
		}
		if ( '' === $delivery['subscription_id'] || '' === $delivery['event'] || '' === $delivery['delivery_id'] ) {
			// The request that was storing it died half way. It can neither be sent nor shown.
			self::remove( array( $id ) );
			return true;
		}

		// Take over the claim first, so that nobody else writes to the delivery. The reason is
		// stored before the status changes: if this process dies too, the next sweep starts over.
		$taken = gmdate( 'Y-m-d H:i:s', $now );
		if ( ! self::move( $id, self::SENDING, self::SENDING, $claim, $taken ) ) {
			return false;
		}
		$is_ping = Payload::PING === $delivery['event'];
		$paused  = ! $is_ping && self::is_abandoned( $id );
		// Keep-pause write: a mark that lands after the read above is not overwritten.
		self::store_meta( $id, self::result_meta( array( 'error' => $paused ? self::PAUSED : 'interrupted' ) ), true );
		$paused = $paused || ( ! $is_ping && self::is_abandoned( $id ) );
		$spent  = $is_ping || $paused || $delivery['attempts'] >= self::MAX_ATTEMPTS || $delivery['created_at'] < $now - self::MAX_AGE;
		if ( ! self::move( $id, self::SENDING, $spent ? self::FAILED : self::QUEUED, $taken ) ) {
			return false;
		}
		if ( ! $spent ) {
			return true;
		}
		if ( ! $is_ping && ! $paused ) {
			if ( Subscriptions::record_failure( $delivery['subscription_id'] ) ) {
				self::fail_queued( $delivery['subscription_id'], self::PAUSED );
			}
			self::announce_failure( $delivery['delivery_id'], $delivery['subscription_id'], $delivery['event'], 'interrupted' );
		}
		self::trim( $delivery['subscription_id'] );
		return true;
	}

	/**
	 * One delivery, read past this process's caches. Null when there is no such delivery.
	 *
	 * Damaged fields come back as '' or 0. A delivery whose `body` is '' cannot be sent.
	 *
	 * @return Delivery|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_content, post_status, post_parent, post_date_gmt FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s", $id, self::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_object( $row ) ) {
			return null;
		}
		self::forget( $id );
		return self::shape( $id, $row );
	}

	/**
	 * Store the final result of a claimed delivery, then trim the subscription's log.
	 *
	 * Does nothing when the claim no longer stands: the delivery was reclaimed,
	 * failed or deleted meanwhile. Fires no hook and counts no failure; the sender does,
	 * and only when this returns true.
	 *
	 * @param int                  $id     Delivery post ID.
	 * @param string               $status {@see DELIVERED} or {@see FAILED}.
	 * @param array<string, mixed> $result `code`, `duration_ms` and `error`, as {@see Transport::send()} returns them.
	 * @return bool Whether the result was stored. False when the claim no longer stands or the result could not be
	 *              stored; the delivery then stays `swh_sending` under its claim and is reclaimed.
	 * @throws \InvalidArgumentException With `invalid_status`.
	 */
	public static function finish( int $id, string $status, array $result ): bool {
		if ( self::DELIVERED !== $status && self::FAILED !== $status ) {
			throw new \InvalidArgumentException( 'invalid_status' );
		}
		if ( ! self::settle( $id, $status, self::result_meta( $result ) ) ) {
			return false;
		}
		self::trim( self::meta_string( $id, self::META_SUBSCRIPTION ) );
		return true;
	}

	/**
	 * Put a claimed delivery back in the queue for a later attempt.
	 *
	 * Does nothing when the claim no longer stands; see {@see finish()}. A delivery that
	 * {@see abandon()} marked meanwhile fails instead.
	 *
	 * @param int                  $id              Delivery post ID.
	 * @param int                  $next_attempt_at Unix time of the next attempt.
	 * @param array<string, mixed> $result          Result of this attempt; see {@see finish()}.
	 * @return bool Whether the delivery was queued again, or failed because it was abandoned. False when the claim
	 *              no longer stands or the next attempt could not be stored; the delivery then stays `swh_sending`
	 *              under its claim and is reclaimed, never queued with an old due time.
	 */
	public static function reschedule( int $id, int $next_attempt_at, array $result ): bool {
		if ( self::is_abandoned( $id ) ) {
			return self::finish( $id, self::FAILED, array( 'error' => self::PAUSED ) + $result );
		}
		return self::settle( $id, self::QUEUED, array( self::META_NEXT => $next_attempt_at ) + self::result_meta( $result ) );
	}

	/**
	 * A subscription's deliveries in any status, newest first, for the log.
	 *
	 * Same fields as {@see get()} plus `id`, without `body`: the log never shows ticket data.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param int    $limit           Most deliveries to return.
	 * @return list<array<string, mixed>>
	 * @throws \RuntimeException With `log_unreadable` when the query fails, so an unreadable log is not shown as an empty one.
	 */
	public static function for_subscription( string $subscription_id, int $limit = 100 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_status, p.post_parent, p.post_date_gmt FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = %s WHERE p.post_type = %s ORDER BY p.ID DESC LIMIT %d", self::META_SUBSCRIPTION, $subscription_id, self::POST_TYPE, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'log_unreadable' );
		}
		$rows = array_filter( is_array( $rows ) ? $rows : array(), static fn( $row ) => is_object( $row ) && isset( $row->ID ) && is_numeric( $row->ID ) );
		update_meta_cache( 'post', array_map( static fn( $row ) => (int) $row->ID, $rows ) );
		$out = array();
		foreach ( $rows as $row ) {
			$id       = (int) $row->ID;
			$delivery = self::shape( $id, $row );
			unset( $delivery['body'] );
			$out[] = array( 'id' => $id ) + $delivery;
		}
		return $out;
	}

	/**
	 * Fail everything a subscription has queued, for example because it was paused.
	 *
	 * Fires no hook and counts no failure. A delivery being sent right now is left alone.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @param string $reason          Short code stored as the error.
	 * @return bool False when the queue could not be read, or when any delivery could not be failed (a database
	 *              error on the status change or on the stored reason). The others are still failed. A delivery that
	 *              was claimed meanwhile is not an error.
	 */
	public static function fail_queued( string $subscription_id, string $reason ): bool {
		global $wpdb;
		$ids = self::ids_for_subscription( $subscription_id, array( self::QUEUED ) );
		if ( null === $ids ) {
			return false;
		}
		$ok     = true;
		$code   = self::short_code( $reason );
		$at     = gmdate( 'Y-m-d H:i:s' );
		$status = self::QUEUED;
		foreach ( array_chunk( $ids, self::FAIL_CHUNK ) as $chunk ) {
			$in = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			// The reason first: once the status changes, another process may act on the row. A row that is
			// no longer queued keeps its value, and one that never had the meta row gets it below.
			$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND post_id IN ( $in ) AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_status = %s )", $code, self::META_ERROR, ...array_merge( $chunk, array( $status ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
			if ( false === $written ) {
				$ok = false;
				continue; // Without its reason, the status is left alone.
			}
			if ( $written < count( $chunk ) ) {
				$have = self::ids( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ( $in )", self::META_ERROR, ...$chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
				if ( null === $have ) {
					$ok = false;
					foreach ( $chunk as $id ) {
						self::forget( $id );
					}
					continue;
				}
				$repaired = true;
				foreach ( array_diff( $chunk, $have ) as $missing ) {
					// Only to a row that is still queued: one claimed meanwhile keeps its own result.
					$added = self::insert_meta_if_absent( $missing, self::META_ERROR, $code, self::QUEUED );
					if ( 0 === $added ) {
						// A row appeared meanwhile: give it the reason too, while the delivery is still queued.
						$added = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND post_id = %d AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_status = %s )", $code, self::META_ERROR, $missing, $status ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only placeholders are interpolated.
						self::forget( $missing );
					}
					if ( false === $added ) {
						$repaired = false;
					}
				}
				if ( ! $repaired ) {
					$ok = false;
					foreach ( $chunk as $id ) {
						self::forget( $id );
					}
					continue; // A row without its reason must not become failed: the status is left alone.
				}
			}
			$moved = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = %s, post_modified = %s, post_modified_gmt = %s WHERE ID IN ( $in ) AND post_type = %s AND post_status = %s", self::FAILED, get_date_from_gmt( $at ), $at, ...array_merge( $chunk, array( self::POST_TYPE, $status ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
			if ( false === $moved ) {
				$ok = false; // A row claimed meanwhile is not an error: it is simply not matched.
			}
			foreach ( $chunk as $id ) {
				self::forget( $id );
			}
		}
		self::trim( $subscription_id );
		return $ok;
	}

	/**
	 * Mark every in-flight delivery of a subscription (not a ping) as paused.
	 *
	 * Each mark is a conditional write limited to rows that are still `swh_sending`, so it neither overwrites a
	 * result another process stored after the status moved, nor adds a second error row: a row that has none
	 * gets one through the insert-if-absent.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return bool False after a database error (the list or a mark could not be read or written).
	 */
	public static function mark_sending_paused( string $subscription_id ): bool {
		global $wpdb;
		$sending = self::ids_for_subscription( $subscription_id, array( self::SENDING ) );
		if ( null === $sending ) {
			return false;
		}
		$ok = true;
		foreach ( $sending as $id ) {
			self::forget( $id );
			if ( Payload::PING === self::meta_string( $id, self::META_EVENT ) ) {
				continue;
			}
			$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_key = %s AND post_id = %d AND meta_value <> %s AND post_id IN ( SELECT ID FROM {$wpdb->posts} WHERE post_status = %s )", self::PAUSED, self::META_ERROR, $id, self::PAUSED, self::SENDING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only placeholders are interpolated.
			self::forget( $id );
			$added = self::insert_meta_if_absent( $id, self::META_ERROR, self::PAUSED, self::SENDING );
			if ( false === $written || false === $added ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Make sure that nothing stored for a subscription so far is sent later.
	 *
	 * For a subscription about to be enabled again. A crash may have left deliveries behind:
	 * queued ones fail now. One in `swh_sending` may belong to a process that is still
	 * running, so it is only marked. If that process succeeds, its result counts; otherwise
	 * the delivery fails instead of going back to the queue. Pings are left alone.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return bool Whether nothing is left that could be sent. False after a database error.
	 */
	public static function abandon( string $subscription_id ): bool {
		global $wpdb;
		if ( ! self::mark_sending_paused( $subscription_id ) ) {
			return false;
		}
		if ( ! self::fail_queued( $subscription_id, self::PAUSED ) ) {
			return false;
		}

		$left = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = %s
				WHERE p.post_type = %s AND ( p.post_status = %s OR ( p.post_status = %s AND NOT EXISTS (
					SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND ( ( m.meta_key = %s AND m.meta_value = %s ) OR ( m.meta_key = %s AND m.meta_value = %s ) )
				) ) )",
				self::META_SUBSCRIPTION,
				$subscription_id,
				self::POST_TYPE,
				self::QUEUED,
				self::SENDING,
				self::META_ERROR,
				self::PAUSED,
				self::META_EVENT,
				Payload::PING
			)
		);
		return is_numeric( $left ) && 0 === (int) $left;
	}

	/**
	 * Whether {@see abandon()} or a pause marked this delivery. A fresh read of the database.
	 *
	 * Matches {@see not_paused_sql()}: any error row holding the pause code counts, whatever other rows exist.
	 * The safe side when the read fails is "not abandoned": the failure is not taken for a pause, and the caller
	 * then decides on the delivery's own result. A failed read can therefore never silence a real endpoint failure.
	 */
	public static function is_abandoned( int $id ): bool {
		global $wpdb;
		self::forget( $id );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND meta_value = %s )", $id, self::META_ERROR, self::PAUSED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only placeholders are interpolated.
		return '' === $wpdb->last_error && null !== $found && 1 === (int) $found;
	}

	/**
	 * Delete every delivery of a subscription, whatever its status.
	 *
	 * @param string $subscription_id Subscription ID.
	 * @return bool False when the list could not be read or a delivery could not be deleted. What was not
	 *              deleted stays listed and findable, so the call can be repeated.
	 */
	public static function delete_for_subscription( string $subscription_id ): bool {
		$ids = self::ids_for_subscription( $subscription_id, array( self::QUEUED, self::SENDING, self::DELIVERED, self::FAILED ) );
		return null !== $ids && self::remove( $ids );
	}

	/**
	 * Delete every delivery of a ticket. They hold its personal data.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @return bool False when the list could not be read or a delivery could not be deleted. A ticket ID
	 *              of 0 or less has nothing to delete and returns true.
	 */
	public static function delete_for_ticket( int $ticket_id ): bool {
		global $wpdb;
		if ( $ticket_id <= 0 ) {
			return true; // Parent 0 is every delivery without a ticket.
		}
		$ids = self::ids( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s", $ticket_id, self::POST_TYPE ) );
		return null !== $ids && self::remove( $ids );
	}

	/**
	 * Delete every delivery on the site. Used by uninstall and the factory reset.
	 *
	 * Needs no registered post type. Also removes meta left without a delivery.
	 *
	 * @return bool True only when a fresh count finds no delivery post and none of the delivery meta keys. False
	 *              after any failed read or write, or when something is left.
	 */
	public static function delete_all(): bool {
		global $wpdb;
		$ok  = true;
		$ids = self::ids( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", self::POST_TYPE ) );
		if ( null === $ids || ! self::remove( $ids ) ) {
			$ok = false;
		}
		$keys = array( self::META_SUBSCRIPTION, self::META_EVENT, self::META_DELIVERY_ID, self::META_ATTEMPTS, self::META_NEXT, self::META_CODE, self::META_DURATION, self::META_ERROR );
		foreach ( $keys as $key ) {
			if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ok = false;
			}
		}
		$in    = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$posts = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", self::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$metas = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ( $in )", ...$keys ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
		return $ok && is_numeric( $posts ) && 0 === (int) $posts && is_numeric( $metas ) && 0 === (int) $metas && '' === $wpdb->last_error;
	}

	/**
	 * Tell site code that a delivery failed for good. An exception in a listener is logged, never passed on.
	 *
	 * @internal For the webhook classes only.
	 * @param string $delivery_id     Delivery UUID.
	 * @param string $subscription_id Subscription ID.
	 * @param string $event           Event name.
	 * @param string $reason          Short code.
	 */
	public static function announce_failure( string $delivery_id, string $subscription_id, string $event, string $reason ): void {
		try {
			/**
			 * Fires when a webhook delivery fails for good.
			 *
			 * It reports one delivery that failed for good. It does not mean the endpoint is down or the
			 * webhook is paused: a later delivery to the same webhook can succeed, and a webhook is
			 * auto-paused separately, after the failure threshold. It does not fire for a delivery failed
			 * because its webhook was paused, including one paused while the request was in flight. It does
			 * not fire for test pings.
			 *
			 * @since 4.2.0
			 * @param string $delivery_id     Delivery UUID, as sent in `X-SWH-Delivery-ID`.
			 * @param string $subscription_id Subscription UUID.
			 * @param string $event           Event name, for example `ticket.created`.
			 * @param string $reason          Short code, for example `queue_full` or `interrupted`.
			 */
			do_action( 'swh_webhook_failed', $delivery_id, $subscription_id, $event, $reason );
		} catch ( \Throwable $e ) {
			Events::log( $event, $e );
		}
	}

	/**
	 * Whether the queue takes no more deliveries for this subscription.
	 *
	 * Only when the site is at {@see MAX_QUEUED} and the subscription has its equal share
	 * of that queued. So a receiver that is down cannot cost the others their events.
	 * A count that fails never refuses a delivery.
	 *
	 * @param string $subscription_id Subscription ID.
	 */
	private static function is_full( string $subscription_id ): bool {
		global $wpdb;
		$all = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s", self::POST_TYPE, self::QUEUED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_numeric( $all ) || (int) $all < self::MAX_QUEUED ) {
			return false;
		}
		$own   = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = %s WHERE p.post_type = %s AND p.post_status = %s", self::META_SUBSCRIPTION, $subscription_id, self::POST_TYPE, self::QUEUED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$share = max( 1, intdiv( self::MAX_QUEUED, max( 1, count( Subscriptions::all() ) ) ) );
		return is_numeric( $own ) && (int) $own >= $share;
	}

	/**
	 * Whether the ticket post exists.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @throws \RuntimeException With `ticket_unreadable` when the read fails: "unknown" is not "deleted".
	 */
	private static function ticket_exists( int $ticket_id ): bool {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'helpdesk_ticket'", $ticket_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'ticket_unreadable' );
		}
		return null !== $found;
	}

	/**
	 * Whether the ticket is known to be deleted. Its deliveries must not be sent then.
	 *
	 * @param int $ticket_id Ticket post ID.
	 * @return bool False when the ticket exists, and also when it could not be read: only a successful read counts as gone.
	 */
	public static function ticket_gone( int $ticket_id ): bool {
		try {
			return ! self::ticket_exists( $ticket_id );
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Whether the stored delivery is exactly what was meant to be stored.
	 *
	 * @param int               $id       Delivery post ID.
	 * @param array<int, mixed> $expected Subscription ID, event, delivery ID, body, status, ticket ID.
	 */
	private static function stored_as( int $id, array $expected ): bool {
		$stored = self::get( $id );
		return null !== $stored && array( $stored['subscription_id'], $stored['event'], $stored['delivery_id'], $stored['body'], $stored['status'], $stored['ticket_id'] ) === $expected;
	}

	/** Write the columns of a just inserted delivery directly, past any filter. */
	private static function restore_row( int $id, string $body, int $ticket_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_type = %s, post_status = %s, post_parent = %d, post_content = %s WHERE ID = %d", self::POST_TYPE, self::SENDING, $ticket_id, base64_encode( $body ), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		self::forget( $id );
	}

	/**
	 * Change a delivery's status in one UPDATE, only if it still has the expected one.
	 *
	 * @param int         $id    Delivery post ID.
	 * @param string      $from  Expected status.
	 * @param string      $to    New status.
	 * @param string|null $claim Expected `post_modified_gmt`, or null for any.
	 * @param string|null $at    New `post_modified_gmt`; now when null.
	 * @param string      $extra Prepared SQL with one more condition, or ''.
	 * @return bool Whether this call made the change.
	 */
	private static function move( int $id, string $from, string $to, ?string $claim = null, ?string $at = null, string $extra = '' ): bool {
		global $wpdb;
		$at  = $at ?? gmdate( 'Y-m-d H:i:s' );
		$sql = $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = %s, post_modified = %s, post_modified_gmt = %s WHERE ID = %d AND post_type = %s AND post_status = %s", $to, get_date_from_gmt( $at ), $at, $id, self::POST_TYPE, $from );
		if ( null !== $claim ) {
			$sql .= $wpdb->prepare( ' AND post_modified_gmt = %s', $claim );
		}
		$changed = $wpdb->query( $sql . $extra ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- All parts are prepared.
		self::forget( $id );
		return 1 === $changed;
	}

	/**
	 * Store the result of a claimed delivery and move it out of `swh_sending`.
	 *
	 * The claim is taken again first (a new claim time, set only while the old one still stands), so a sweep
	 * that reclaimed the delivery meanwhile wins and nothing is written. Meta goes next: once the status
	 * changes, another process may act on it. The status changes only under the new claim time.
	 *
	 * @param int                       $id     Delivery post ID.
	 * @param string                    $status New status.
	 * @param array<string, int|string> $meta   Meta to store.
	 * @return bool Whether the result was stored and the status changed. False when the claim no longer stood, or
	 *               when a meta value could not be stored: the status is then left alone (still `swh_sending`).
	 */
	private static function settle( int $id, string $status, array $meta ): bool {
		global $wpdb;
		$claim = self::$claims[ $id ] ?? null;
		unset( self::$claims[ $id ] );
		if ( null === $claim ) {
			// Not claimed by this process: the claim on record is the one to take over.
			$claim = $wpdb->get_var( $wpdb->prepare( "SELECT post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s AND post_status = %s", $id, self::POST_TYPE, self::SENDING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! is_string( $claim ) ) {
				return false;
			}
		}
		// Take the claim again before anything is written, in one statement that the database decides.
		// A sweep that reclaimed this delivery since the claim changed its time, so this fails and
		// nothing is written over the sweep's result. The new time is never the old one: a statement
		// that changes nothing reports no changed row.
		$since = gmdate( 'Y-m-d H:i:s', max( time(), (int) strtotime( $claim . ' UTC' ) + 1 ) );
		if ( ! self::move( $id, self::SENDING, self::SENDING, $claim, $since ) ) {
			return false;
		}
		// A pause mark that appears during this write must survive it, whatever the new status but delivered: the
		// error is only written where it is not there, and a delivery that goes back to the queue does so only while
		// the mark is absent.
		if ( ! self::store_meta( $id, $meta, self::DELIVERED !== $status ) ) {
			return false;
		}
		$extra = self::QUEUED === $status ? self::not_paused_sql() : '';
		if ( self::move( $id, self::SENDING, $status, $since, null, $extra ) ) {
			return true;
		}
		if ( self::QUEUED === $status && self::is_abandoned( $id ) && self::move( $id, self::SENDING, self::FAILED, $since ) ) {
			// Paused during the attempt: it fails instead of being sent again.
			self::store_meta( $id, array( self::META_ERROR => self::PAUSED ) );
			self::trim( self::meta_string( $id, self::META_SUBSCRIPTION ) );
			return true;
		}
		if ( null === self::get( $id ) ) {
			// Deleted in this instant. Do not leave the meta just written behind.
			self::remove( array( $id ) );
		}
		return false;
	}

	/**
	 * Add a meta row only if the delivery has none for the key, and optionally only while it has a status.
	 *
	 * One statement, so the database decides: a row written by another process in between is left as it is
	 * (a pause mark above all). Never use update_post_meta() for this: it overwrites.
	 *
	 * Autocommit only: never call this inside TicketTransaction::run(). The retry below rests on a deadlock rolling
	 * back just this statement; inside a transaction a 1213 rolls back the whole transaction.
	 *
	 * @param int         $id          Delivery post ID.
	 * @param string      $key         Meta key.
	 * @param string      $value       Meta value.
	 * @param string|null $only_status Add only while the delivery has this status.
	 * @return int|false Rows inserted (0 or 1), or false on a database error.
	 */
	private static function insert_meta_if_absent( int $id, string $key, string $value, ?string $only_status = null ): int|false {
		global $wpdb;
		$sql  = "INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) SELECT %d, %s, %s FROM DUAL WHERE NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s )";
		$args = array( $id, $key, $value, $id, $key );
		if ( null !== $only_status ) {
			$sql   .= " AND EXISTS ( SELECT 1 FROM {$wpdb->posts} WHERE ID = %d AND post_status = %s )";
			$args[] = $id;
			$args[] = $only_status;
		}
		$prepared = $wpdb->prepare( $sql, ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
		$rows     = $wpdb->query( $prepared ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $rows && self::retryable() ) {
			// The probe of NOT EXISTS takes shared next-key locks on the range under REPEATABLE READ, so two inserters
			// for one delivery can wait on each other's insert (ERROR 1213, MySQL 8.0 in about two runs of three); MariaDB 10.6 raises 1467, a failed auto-increment read, under the
			// same concurrent INSERT ... SELECT, and the statement wrote nothing either. The
			// server rolls this one statement back and nothing was written, so one more run is safe: it now sees the
			// other's row and inserts nothing. That holds in autocommit only (never inside TicketTransaction::run(),
			// where a 1213 rolls back the whole transaction). A second failure is reported and the callers leave the
			// status alone.
			$rows = $wpdb->query( $prepared ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		self::forget( $id );
		return false === $rows ? false : (int) $rows;
	}

	/**
	 * Whether the last statement failed without writing anything and is safe to run again: a deadlock victim
	 * (ERROR 1213) or, on MariaDB, a failed auto-increment read (ERROR 1467). Without a connection number: false.
	 */
	private static function retryable(): bool {
		global $wpdb;
		$link = $wpdb->dbh ?? null;
		return is_object( $link ) && isset( $link->errno ) && in_array( (int) $link->errno, array( 1213, 1467 ), true );
	}

	/**
	 * Write post meta and check that it was stored.
	 *
	 * `update_post_meta()` returns false for an unchanged value as well as for a failure, so a
	 * false counts as a failure only when a fresh read differs from the value.
	 *
	 * @param int                       $id         Delivery post ID.
	 * @param array<string, int|string> $meta       Meta to store.
	 * @param bool                      $keep_pause Leave an error that {@see abandon()} marked as it is.
	 * @return bool Whether every value is stored.
	 */
	private static function store_meta( int $id, array $meta, bool $keep_pause = false ): bool {
		global $wpdb;
		foreach ( $meta as $key => $value ) {
			if ( $keep_pause && self::META_ERROR === $key ) {
				// One statement that the database decides: a mark written by another process in between is not overwritten.
				$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value <> %s", (string) $value, $id, $key, self::PAUSED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::forget( $id );
				if ( false === $written ) {
					return false;
				}
				$stored = self::meta_string( $id, $key );
				if ( $stored === (string) $value || self::PAUSED === $stored ) {
					continue;
				}
				// No such row yet: add it only if it is still absent, so a mark that appears first is not overwritten.
				$added = self::insert_meta_if_absent( $id, $key, (string) $value );
				if ( false === $added ) {
					return false;
				}
				if ( 0 === $added ) {
					// A row appeared meanwhile: one more conditional UPDATE, which still skips a pause mark.
					$written = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value <> %s", (string) $value, $id, $key, self::PAUSED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					self::forget( $id );
					if ( false === $written ) {
						return false;
					}
				}
				$stored = self::meta_string( $id, $key );
				if ( $stored !== (string) $value && self::PAUSED !== $stored ) {
					return false;
				}
				continue;
			}
			if ( false !== update_post_meta( $id, $key, $value ) ) {
				continue;
			}
			self::forget( $id );
			if ( self::meta_string( $id, $key ) !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Delete a subscription's oldest finished deliveries beyond the limit, by finish time.
	 */
	private static function trim( string $subscription_id ): void {
		global $wpdb;
		$ids = self::ids(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = %s
				WHERE p.post_type = %s AND p.post_status IN ( %s, %s )
				ORDER BY p.post_modified_gmt DESC, p.ID DESC LIMIT %d, 10000",
				self::META_SUBSCRIPTION,
				$subscription_id,
				self::POST_TYPE,
				self::DELIVERED,
				self::FAILED,
				self::KEEP_FINISHED
			)
		);
		if ( null !== $ids ) {
			self::remove( $ids ); // Housekeeping: what is left is trimmed next time.
		}
	}

	/**
	 * Delete deliveries and their meta directly, so no plugin can veto it and 2,000 stay cheap.
	 *
	 * Stops at the first failed DELETE. A row's meta is deleted only after the row itself,
	 * so a row never loses its meta while keeping its ticket data.
	 *
	 * @param array $ids Delivery post IDs.
	 * @phpstan-param list<int> $ids
	 * @return bool Whether every row and its meta were deleted.
	 */
	private static function remove( array $ids ): bool {
		global $wpdb;
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$in    = implode( ',', $chunk );
			$posts = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE ID IN ($in) AND post_type = %s", self::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
			$metas = false === $posts ? false : $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($in)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
			foreach ( $chunk as $id ) {
				self::forget( $id );
			}
			if ( false === $posts || false === $metas ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A subscription's deliveries in the given statuses.
	 *
	 * @param string        $subscription_id Subscription ID.
	 * @param array<string> $statuses        Statuses to include.
	 * @return list<int>|null Post IDs, oldest first. Null when the query failed.
	 */
	private static function ids_for_subscription( string $subscription_id, array $statuses ): ?array {
		global $wpdb;
		$in = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		return self::ids( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = %s WHERE p.post_type = %s AND p.post_status IN ( $in ) ORDER BY p.ID", self::META_SUBSCRIPTION, $subscription_id, self::POST_TYPE, ...$statuses ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only placeholders are interpolated.
	}

	/**
	 * Run a prepared query for post IDs.
	 *
	 * @param string|null $sql Prepared SQL.
	 * @return list<int>|null Null when the query failed: an empty list means there is nothing.
	 */
	private static function ids( ?string $sql ): ?array {
		global $wpdb;
		$ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare it.
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_numeric( $id ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Drop the cached copies of one delivery. clean_post_cache() would read the whole post first.
	 */
	private static function forget( int $id ): void {
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
	}

	/**
	 * Turn a row and its meta into a delivery.
	 *
	 * @param int    $id  Delivery post ID.
	 * @param object $row Post columns; `post_content` may be left out.
	 * @return Delivery
	 */
	private static function shape( int $id, object $row ): array {
		$columns = get_object_vars( $row );
		$content = $columns['post_content'] ?? '';
		$body    = is_string( $content ) ? base64_decode( $content, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See the class docblock.
		$created = is_string( $columns['post_date_gmt'] ?? null ) ? strtotime( $columns['post_date_gmt'] . ' UTC' ) : false;
		return array(
			'subscription_id' => self::meta_string( $id, self::META_SUBSCRIPTION ),
			'event'           => self::meta_string( $id, self::META_EVENT ),
			'delivery_id'     => self::meta_string( $id, self::META_DELIVERY_ID ),
			'body'            => false === $body ? '' : $body,
			'attempts'        => self::meta_int( $id, self::META_ATTEMPTS ),
			'next_attempt_at' => self::meta_int( $id, self::META_NEXT ),
			'code'            => self::meta_int( $id, self::META_CODE ),
			'duration_ms'     => self::meta_int( $id, self::META_DURATION ),
			'error'           => self::meta_string( $id, self::META_ERROR ),
			'status'          => is_string( $columns['post_status'] ?? null ) ? $columns['post_status'] : '',
			'ticket_id'       => is_numeric( $columns['post_parent'] ?? null ) ? (int) $columns['post_parent'] : 0,
			'created_at'      => false === $created ? 0 : $created,
		);
	}

	/**
	 * Attempt result as meta. Keeps only numbers and a short code, never response text.
	 *
	 * @param array<string, mixed> $result See {@see finish()}.
	 * @return array<string, int|string>
	 */
	private static function result_meta( array $result ): array {
		return array(
			self::META_CODE     => isset( $result['code'] ) && is_int( $result['code'] ) ? $result['code'] : 0,
			self::META_DURATION => isset( $result['duration_ms'] ) && is_int( $result['duration_ms'] ) ? $result['duration_ms'] : 0,
			self::META_ERROR    => self::short_code( isset( $result['error'] ) && is_string( $result['error'] ) ? $result['error'] : '' ),
		);
	}

	private static function short_code( string $value ): string {
		return substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $value ) ), 0, 64 );
	}

	private static function meta_string( int $id, string $key ): string {
		$value = get_post_meta( $id, $key, true );
		return is_string( $value ) ? $value : '';
	}

	private static function meta_int( int $id, string $key ): int {
		$value = get_post_meta( $id, $key, true );
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
