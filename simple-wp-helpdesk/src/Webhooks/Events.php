<?php
declare(strict_types=1);

namespace SWH\Webhooks;

use function add_action;
use function current_action;
use function get_comment;
use function get_comment_meta;
use function get_post;

/**
 * Turns ticket events into stored webhook deliveries.
 *
 * The ticket hooks fire in the middle of an update, when fields may be half
 * saved, so a listener only notes what happened. {@see flush()} runs on
 * `shutdown`, reads the finished ticket, and stores one delivery per active
 * subscription that wants the event.
 *
 * A ticket that no longer exists by then, such as a REST create that was rolled
 * back, sends nothing. A fatal error can lose the events of that request.
 *
 * Saving a ticket must never fail because of a webhook: nothing thrown here
 * reaches the caller. Log lines hold only the event name and exception class.
 *
 * @phpstan-type Record array{event: string, ticket: int, comment: int, at: int, changes: array<string, array{from: int|string|null, to: int|string|null}>}
 *
 * @since 4.2.0
 */
final class Events {

	/** Ticket action => webhook event. */
	private const HOOKS = array(
		'swh_ticket_created'        => 'ticket.created',
		'swh_ticket_replied'        => 'ticket.replied',
		'swh_ticket_status_changed' => 'ticket.status_changed',
		'swh_ticket_assigned'       => 'ticket.assigned',
		'swh_ticket_closed'         => 'ticket.closed',
		'swh_ticket_reopened'       => 'ticket.reopened',
		'swh_sla_breached'          => 'sla.breached',
		'swh_csat_submitted'        => 'csat.submitted',
	);

	/** Rounds of events that flushing itself may cause, so a listener cannot loop forever. */
	private const MAX_ROUNDS = 3;

	/**
	 * What happened in this request, in order.
	 *
	 * @var list<Record>
	 */
	private static array $records = array();

	/**
	 * Subscription ID => active, so a bulk action checks each subscription once.
	 *
	 * @var array<string, bool>
	 */
	private static array $active = array();

	/**
	 * Hook everything up. Called once, when the plugin loads.
	 */
	public static function boot(): void {
		add_action( 'init', array( Deliveries::class, 'register' ) );
		foreach ( array_keys( self::HOOKS ) as $hook ) {
			add_action( $hook, array( self::class, 'capture' ), 20, 3 );
		}
		// Last, so events fired by other shutdown handlers are included.
		add_action( 'shutdown', array( self::class, 'flush' ), PHP_INT_MAX, 0 );
		// Twice: the second sweep catches a delivery another request stored in between.
		add_action( 'before_delete_post', array( self::class, 'forget_ticket' ), 10, 2 );
		add_action( 'deleted_post', array( self::class, 'forget_ticket' ), 10, 2 );
	}

	/**
	 * Note a ticket event. Listens to every action in {@see HOOKS}.
	 *
	 * Arguments are untyped on purpose: a wrong type from site code must not
	 * become a TypeError in the middle of a save.
	 *
	 * @param mixed ...$args Arguments of the action; the first is the ticket ID.
	 */
	public static function capture( ...$args ): void {
		$event = self::HOOKS[ (string) current_action() ] ?? '';
		try {
			$ticket_id = self::id( $args[0] ?? 0 );
			if ( '' === $event || $ticket_id <= 0 || ! self::is_wanted( $event ) ) {
				return;
			}
			$comment_id = 0;
			$changes    = array();
			if ( 'ticket.replied' === $event ) {
				$comment_id = self::id( $args[1] ?? 0 );
				if ( $comment_id <= 0 ) {
					return;
				}
			} elseif ( 'ticket.status_changed' === $event ) {
				$from = $args[1] ?? null;
				$to   = $args[2] ?? null;
				if ( ! is_string( $from ) || ! is_string( $to ) ) {
					return;
				}
				$changes = array( 'status' => compact( 'from', 'to' ) );
			} elseif ( 'ticket.assigned' === $event ) {
				// Null means unassigned, as in the ticket object.
				$from    = self::id( $args[1] ?? 0 );
				$to      = self::id( $args[2] ?? 0 );
				$changes = array(
					'assignee' => array(
						'from' => $from > 0 ? $from : null,
						'to'   => $to > 0 ? $to : null,
					),
				);
			}
			// A visitor who closes the tab must not stop PHP before the event is stored.
			ignore_user_abort( true );
			self::$records[] = array(
				'event'   => $event,
				'ticket'  => $ticket_id,
				'comment' => $comment_id,
				'at'      => time(),
				'changes' => $changes,
			);
		} catch ( \Throwable $e ) {
			self::log( $event, $e );
		}
	}

	/**
	 * Store the deliveries for everything noted so far. Runs on `shutdown`.
	 *
	 * The notes are cleared first, so nothing can be stored twice.
	 */
	public static function flush(): void {
		for ( $round = 0; $round < self::MAX_ROUNDS && array() !== self::$records; $round++ ) {
			$records       = self::$records;
			self::$records = array();
			self::$active  = array();
			try {
				self::store( self::in_order( $records ) );
			} catch ( \Throwable $e ) {
				self::log( $records[0]['event'], $e );
			}
		}
		self::$records = array();
	}

	/**
	 * Delete a ticket's deliveries when the ticket is permanently deleted, by any route.
	 *
	 * @param mixed $post_id Post being deleted.
	 * @param mixed $post    Its post object.
	 */
	public static function forget_ticket( $post_id, $post = null ): void {
		try {
			$id   = self::id( $post_id );
			$post = $post instanceof \WP_Post ? $post : get_post( $id );
			if ( $post instanceof \WP_Post && 'helpdesk_ticket' === $post->post_type ) {
				if ( ! Deliveries::delete_for_ticket( $id ) ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the only trace of a clean-up that failed. ID only.
					error_log( sprintf( 'Simple WP Helpdesk: webhook deliveries of ticket %d could not be deleted.', $id ) );
				}
			}
		} catch ( \Throwable $e ) {
			self::log( 'ticket deletion', $e );
		}
	}

	/**
	 * Log a failure without any detail: messages can hold ticket data.
	 *
	 * @internal For the webhook classes only.
	 */
	public static function log( string $event, \Throwable $e ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the only trace of an event that could not be stored.
		error_log( sprintf( 'Simple WP Helpdesk: webhook event %1$s failed (%2$s)', $event, get_class( $e ) ) );
	}

	/**
	 * Whether an active subscription wants this event.
	 *
	 * Each subscription's state is read once per request; {@see flush()} checks again.
	 */
	private static function is_wanted( string $event ): bool {
		foreach ( Subscriptions::all() as $subscription ) {
			if ( in_array( $event, $subscription['events'], true ) && self::is_active( $subscription['id'] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_active( string $id ): bool {
		if ( ! isset( self::$active[ $id ] ) ) {
			self::$active[ $id ] = Subscriptions::is_active( $id );
		}
		return self::$active[ $id ];
	}

	/**
	 * The creation of a ticket before its other events; otherwise as they happened.
	 *
	 * @param array $records Events in the order they happened.
	 * @phpstan-param list<Record> $records
	 * @return array
	 * @phpstan-return list<Record>
	 */
	private static function in_order( array $records ): array {
		$created = array();
		foreach ( $records as $record ) {
			if ( 'ticket.created' === $record['event'] ) {
				$created[ $record['ticket'] ][] = $record;
			}
		}
		$out = array();
		foreach ( $records as $record ) {
			foreach ( $created[ $record['ticket'] ] ?? array() as $first ) {
				$out[] = $first;
			}
			unset( $created[ $record['ticket'] ] );
			if ( 'ticket.created' !== $record['event'] ) {
				$out[] = $record;
			}
		}
		return $out;
	}

	/**
	 * Build and store one delivery per event and matching subscription.
	 *
	 * @param array $records Events, in the order to queue them.
	 * @phpstan-param list<Record> $records
	 */
	private static function store( array $records ): void {
		$subscriptions = array();
		foreach ( Subscriptions::all() as $subscription ) {
			$id    = $subscription['id'];
			$fresh = self::is_active( $id ) ? Subscriptions::find( $id ) : null;
			if ( null !== $fresh ) {
				$subscriptions[ $id ] = $fresh;
			}
		}

		$used  = array();
		$data  = array();
		$built = '';
		foreach ( $records as $record ) {
			$wanted = array_filter( $subscriptions, static fn( $subscription ) => in_array( $record['event'], $subscription['events'], true ) );
			if ( array() === $wanted ) {
				continue;
			}
			try {
				if ( ! self::can_be_sent( $record ) ) {
					continue;
				}
				// Several events on one ticket in a row share the same data.
				$key = $record['ticket'] . ':' . $record['comment'];
				if ( $key !== $built ) {
					$data  = Payload::ticket_data( $record['ticket'], $record['comment'] );
					$built = $key;
				}
			} catch ( \Throwable $e ) {
				self::log( $record['event'], $e );
				continue;
			}
			foreach ( $wanted as $id => $subscription ) {
				$used[ $id ] = true;
				try {
					Deliveries::enqueue( $subscription, $record['event'], $record['ticket'], $record['at'], $data, $record['changes'] );
				} catch ( \Throwable $e ) {
					self::log( $record['event'], $e );
				}
			}
		}

		// An admin may have paused or deleted a subscription while its deliveries were being stored.
		foreach ( array_keys( $used ) as $id ) {
			if ( Subscriptions::is_active( $id ) ) {
				continue;
			}
			// A failed read looks like "not active". It proves nothing, so leave this webhook's deliveries alone.
			if ( Subscriptions::read_failed() ) {
				continue;
			}
			if ( Subscriptions::is_gone( $id ) ) {
				Deliveries::delete_for_subscription( $id );
			} elseif ( null !== Subscriptions::find( $id, true ) ) {
				Deliveries::fail_queued( $id, 'subscription_paused' );
			}
			// Otherwise the read failed: nothing proves the webhook is gone, so its deliveries stay.
		}
	}

	/**
	 * Whether an event may leave the site, judged on the final data.
	 *
	 * No when the ticket or reply is gone, when the reply is an internal note, or when it
	 * is an automatic status line whose status event already covers it.
	 *
	 * @param array $record Event.
	 * @phpstan-param Record $record
	 * @throws \RuntimeException With `note_unreadable`; the caller then skips the event.
	 */
	private static function can_be_sent( array $record ): bool {
		if ( null === get_post( $record['ticket'] ) ) {
			return false;
		}
		if ( 0 === $record['comment'] ) {
			return true;
		}
		if ( null === get_comment( $record['comment'] ) ) {
			return false;
		}
		return ! Payload::is_internal( $record['comment'] )
			&& '1' !== get_comment_meta( $record['comment'], '_swh_status_marker', true );
	}

	/**
	 * A hook argument as an ID; 0 when it is not a number.
	 *
	 * @param mixed $value Hook argument.
	 */
	private static function id( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
