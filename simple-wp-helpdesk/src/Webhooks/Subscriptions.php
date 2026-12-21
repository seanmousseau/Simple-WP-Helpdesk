<?php
declare(strict_types=1);

namespace SWH\Webhooks;

use function delete_option;
use function get_option;
use function sanitize_text_field;
use function update_option;
use function wp_cache_delete;
use function wp_cache_get;
use function wp_cache_set;

/**
 * Outbound webhook subscriptions and their running state.
 *
 * Subscriptions live in `swh_webhook_subscriptions`; running state (last delivery,
 * failures, auto-pause) in one `swh_webhook_state_{id}` option each, and the mark of a slow
 * receiver in `swh_webhook_slow_{id}`. None is autoloaded.
 *
 * **Secrets.** Stored recoverably, because signing needs them. {@see all()} and
 * {@see find()} return them for server-side code only; {@see create()} and
 * {@see regenerate_secret()} hand one out to show once; {@see redact()} strips it
 * before anything goes into a REST response. No exception message contains one.
 *
 * **URLs.** Only checked for being well-formed http or https. The caller must run
 * the network check (`UrlGuard`) before saving, and the sender checks again on
 * every attempt, because DNS can change.
 *
 * **A URL edit starts the count over.** After the list is saved with a different URL,
 * {@see update()} writes the state: `failures` 0 and `url_epoch` + 1. Because the state write
 * compares the whole stored state, a result read before that write loses its write, is
 * computed again, and {@see still_sent_to()} then refuses it. A result that lands between the
 * two writes is refused the same way; one that lands before the list write is counted and
 * then zeroed, and if that result crossed the threshold it can also set `auto_paused`, which the zeroing leaves
 * alone: an auto-pause stays.
 *
 * **Pausing never touches the subscription.** {@see record_success()} and
 * {@see record_failure()} write only the state option, so a delivery that runs for
 * minutes cannot undo an admin's edit. An auto-pause is the `auto_paused` flag
 * there; the stored `enabled` stays true, so the queue must ask {@see is_active()},
 * not read `enabled`.
 *
 * **Saves are compare-and-set.** Every write to the list or to a state option goes
 * through {@see mutate()} or {@see mutate_state()}: read the stored value from the
 * database (never the cache), compute the change from it, then store it only if
 * the value is still the one that was read, in a single `UPDATE ... AND CAST(
 * option_value AS BINARY ) = CAST( old AS BINARY )` statement. A write that lost the race to another request is
 * redone on the fresh value, up to 5 tries, so two requests never overwrite each
 * other's change: a secret regenerated during a label save survives, two creates at
 * once keep both, two failures at once count two, and a pause and its count are one
 * write. A database error, or 5 lost tries, is reported as a failed save (never
 * as success) and writes nothing. A failed save is reported as failure (create throws
 * `save_failed`; update, delete and regenerate_secret return false or '').
 *
 * **Damaged data.** Options may be missing, corrupt or the wrong type. Reads
 * return only well-formed entries and never throw. Writes touch only the entry
 * they target and keep a malformed entry as it is. An id stored twice (ids are compared
 * lower-cased) is one webhook: reads keep the first entry, and {@see delete()} removes every one.
 *
 * **Cache.** With a persistent object cache, a list read without `$fresh` can be stale until the
 * next write. Every decision (sending, pausing, counting a failure) reads fresh.
 *
 * @phpstan-type Subscription array{id: string, label: string, target_url: string, secret: string, events: list<string>, enabled: bool, created_at: int}
 * @phpstan-type State array{last_delivery_at: int, failures: int, auto_paused: bool, ever_delivered: bool, resumed_at: int, url_epoch: int}
 *
 * @since 4.2.0
 */
final class Subscriptions {

	/** Events a subscription can listen to, in the order the UI shows them. `ping` is deliberately absent. */
	public const EVENTS = array(
		'ticket.created',
		'ticket.replied',
		'ticket.status_changed',
		'ticket.assigned',
		'ticket.closed',
		'ticket.reopened',
		'sla.breached',
		'csat.submitted',
	);

	public const OPTION           = 'swh_webhook_subscriptions';
	public const STATE_PREFIX     = 'swh_webhook_state_';
	public const SLOW_PREFIX      = 'swh_webhook_slow_';
	public const THRESHOLD_OPTION = 'swh_webhook_pause_threshold';

	public const DEFAULT_THRESHOLD = 20;
	public const MIN_THRESHOLD     = 1;
	public const MAX_THRESHOLD     = 1000;

	private const CAS_TRIES = 5;
	private const LABEL_MAX = 60;
	private const URL_MAX   = 2048;
	private const SECRET_RE = '/\Aswhs_[A-Za-z0-9]{40}\z/';
	private const UUID_RE   = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
	private const ALPHABET  = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

	/**
	 * Every well-formed subscription, secrets included. Server-side only.
	 *
	 * @param bool $fresh Read from the database, not the per-process cache.
	 * @return list<Subscription>
	 */
	public static function all( bool $fresh = false ): array {
		return self::load( $fresh );
	}

	/**
	 * Well-formed subscriptions, optionally bypassing the options cache.
	 *
	 * @param bool $fresh Read from the database, not the per-process cache.
	 * @return list<Subscription>
	 */
	private static function load( bool $fresh ): array {
		$out  = array();
		$seen = array();
		foreach ( self::raw( $fresh ) as $entry ) {
			$sub = self::normalise( $entry );
			// An id stored twice (a hand-edited or merged option) is one webhook: the first entry wins.
			if ( null !== $sub && ! isset( $seen[ $sub['id'] ] ) ) {
				$seen[ $sub['id'] ] = true;
				$out[]              = $sub;
			}
		}
		return $out;
	}

	/**
	 * One subscription by ID, secret included. Server-side only.
	 *
	 * @param string $id    Subscription ID.
	 * @param bool   $fresh Read from the database, for code that runs long enough for the cached copy to be outdated.
	 * @return Subscription|null
	 */
	public static function find( string $id, bool $fresh = false ): ?array {
		return self::locate( $id, $fresh );
	}

	/**
	 * Whether the queue may queue or send for this subscription right now.
	 *
	 * True only when it exists, is `enabled` and is not auto-paused. The stored
	 * `enabled` flag alone is not enough: an auto-pause leaves it true. Reads
	 * fresh data, so a long delivery run sees an admin's delete or disable.
	 */
	public static function is_active( string $id ): bool {
		$sub = self::locate( $id, true );
		return null !== $sub && $sub['enabled'] && ! self::read_state( $id, true )['auto_paused'];
	}

	/**
	 * Whether a fresh read confirms that this subscription no longer exists.
	 *
	 * A read that failed looks like "no subscription", and proves nothing. This is
	 * false for it, so a caller that deletes data for a removed webhook never acts
	 * on a failed read.
	 *
	 * @param string $id Subscription ID.
	 */
	public static function is_gone( string $id ): bool {
		return null === self::locate( $id, true ) && ! self::read_failed();
	}

	/**
	 * One subscription by ID, optionally bypassing the options cache.
	 *
	 * @param string $id    Subscription ID.
	 * @param bool   $fresh Bypass the options cache.
	 * @return Subscription|null
	 */
	private static function locate( string $id, bool $fresh ): ?array {
		$id = strtolower( $id ); // Stored ids are lower-cased on read; so is the one asked for.
		foreach ( self::load( $fresh ) as $sub ) {
			if ( $sub['id'] === $id ) {
				return $sub;
			}
		}
		return null;
	}

	/**
	 * A subscription without its secret, safe for a REST response or the admin list.
	 *
	 * @param array<string, mixed> $subscription Subscription as stored.
	 * @return array<string, mixed>
	 */
	public static function redact( array $subscription ): array {
		unset( $subscription['secret'] );
		return $subscription;
	}

	/**
	 * Create a subscription.
	 *
	 * The caller must already have run the network check on `$url`.
	 *
	 * @param string       $label   1 to 60 characters.
	 * @param string       $url     Well-formed http or https URL.
	 * @param array<mixed> $events  One or more of {@see EVENTS}.
	 * @param bool         $enabled Whether it receives events.
	 * @return array{subscription: array<string, mixed>, secret: string} The subscription without its secret, and the secret to show once.
	 * @throws \InvalidArgumentException With the message `invalid_label`, `invalid_url` or `invalid_events`.
	 * @throws \RuntimeException With the message `save_failed` when the subscription could not be stored.
	 */
	public static function create( string $label, string $url, array $events, bool $enabled ): array {
		$clean_label  = self::clean_label( $label );
		$clean_url    = self::clean_url( $url );
		$clean_events = self::clean_events( $events );
		if ( null === $clean_label ) {
			throw new \InvalidArgumentException( 'invalid_label' );
		}
		if ( null === $clean_url ) {
			throw new \InvalidArgumentException( 'invalid_url' );
		}
		if ( null === $clean_events ) {
			throw new \InvalidArgumentException( 'invalid_events' );
		}

		$secret = self::new_secret();
		$sub    = array(
			'id'         => self::new_uuid(),
			'label'      => $clean_label,
			'target_url' => $clean_url,
			'secret'     => $secret,
			'events'     => $clean_events,
			'enabled'    => $enabled,
			'created_at' => time(),
		);

		$added = self::mutate(
			static function ( array $raw ) use ( $sub ): array {
				$raw[] = $sub;
				return $raw;
			}
		);
		if ( ! $added ) {
			throw new \RuntimeException( 'save_failed' );
		}

		return array(
			'subscription' => self::redact( $sub ),
			'secret'       => $secret,
		);
	}

	/**
	 * Change label, target_url, events or enabled. Anything else is ignored.
	 *
	 * Returns false and changes nothing when the ID is unknown or any of those
	 * four keys has a bad value. Switching a subscription on clears its failure
	 * count and auto-pause. The caller must run the network check on a new URL.
	 *
	 * Change `enabled` only through {@see Dispatcher::set_enabled()}, which also deals
	 * with the deliveries stored so far and the cron event. Called directly, this would
	 * let old ticket data be sent after the subscription is enabled again.
	 *
	 * Activating is the last write. So after false with `enabled` on, the subscription
	 * was not activated, though other fields may have been saved.
	 *
	 * @param string       $id      Subscription ID.
	 * @param array<mixed> $changes Keys to change.
	 */
	public static function update( string $id, array $changes ): bool {
		$sub = self::locate( $id, true );
		if ( null === $sub ) {
			return false;
		}

		// Only the fields the caller changes; they are applied to a fresh copy of the entry.
		$fields = array();
		if ( array_key_exists( 'label', $changes ) ) {
			$value = is_string( $changes['label'] ) ? self::clean_label( $changes['label'] ) : null;
			if ( null === $value ) {
				return false;
			}
			$fields['label'] = $value;
		}
		if ( array_key_exists( 'target_url', $changes ) ) {
			$value = is_string( $changes['target_url'] ) ? self::clean_url( $changes['target_url'] ) : null;
			if ( null === $value ) {
				return false;
			}
			$fields['target_url'] = $value;
		}
		if ( array_key_exists( 'events', $changes ) ) {
			$value = is_array( $changes['events'] ) ? self::clean_events( $changes['events'] ) : null;
			if ( null === $value ) {
				return false;
			}
			$fields['events'] = $value;
		}
		if ( array_key_exists( 'enabled', $changes ) ) {
			if ( ! is_bool( $changes['enabled'] ) ) {
				return false;
			}
			$fields['enabled'] = $changes['enabled'];
		}

		// Switching a subscription on clears its failures. An auto-pause leaves
		// `enabled` true, so this cannot hinge on `enabled` changing; it hinges on the
		// caller asking for it. Saving without `enabled` never resets.
		$switch_on = true === ( $fields['enabled'] ?? null );
		if ( $switch_on && ! $sub['enabled'] ) {
			if ( ! self::reset_failures( $id ) ) {
				return false;
			}
			$previous = null;
			return null !== self::apply( $id, $fields, $previous ) && self::restart_count_after_url_edit( $id, $fields, $previous );
		}
		$previous = null;
		if ( null === self::apply( $id, $fields, $previous ) ) {
			return false;
		}
		// List first, state second: a result for the old URL that lands between the two is refused by still_sent_to().
		if ( ! self::restart_count_after_url_edit( $id, $fields, $previous ) ) {
			return false;
		}
		if ( ! $switch_on ) {
			return true;
		}
		$paused = self::read_state( $id, true )['auto_paused'];
		return ! self::read_failed() && ( ! $paused || self::reset_failures( $id ) );
	}

	/**
	 * After a URL edit, start the failure count over and bump `url_epoch`.
	 *
	 * Does nothing unless the list now holds a URL other than the one it held when it was saved
	 * (`$previous`, read inside the list write; the string stored by {@see apply()}, so a save that
	 * keeps the URL resets nothing). The bump changes the stored state, so an in-flight
	 * {@see record_success()} or {@see record_failure()} whose read predates it fails its
	 * compare-and-set and runs again, and {@see still_sent_to()} then refuses it. `auto_paused` stays.
	 *
	 * @param string               $id       Subscription ID.
	 * @param array<string, mixed> $fields   Fields just saved.
	 * @param string|null          $previous URL the entry had before the save; null when unknown.
	 * @return bool False when the state could not be written.
	 */
	private static function restart_count_after_url_edit( string $id, array $fields, ?string $previous ): bool {
		if ( ! isset( $fields['target_url'] ) || null === $previous || $previous === $fields['target_url'] ) {
			return true;
		}
		return self::write_state(
			$id,
			static function ( array $raw ): array {
				$state             = self::normalise_state( $raw );
				$state['failures'] = 0;
				++$state['url_epoch'];
				return $state;
			}
		);
	}

	/**
	 * Replace a subscription's secret. Takes effect immediately, including for queued retries.
	 *
	 * @return string The new secret, to show once; '' when the ID is unknown or the save failed. After '' the old secret is still in use.
	 */
	public static function regenerate_secret( string $id ): string {
		$sub = self::locate( $id, true );
		if ( null === $sub ) {
			return '';
		}
		$secret = self::new_secret();
		return null !== self::apply( $id, array( 'secret' => $secret ) ) ? $secret : '';
	}

	/**
	 * Delete a subscription and its running state.
	 */
	public static function delete( string $id ): bool {
		$id    = strtolower( $id );
		$found = false;
		$saved = self::mutate(
			static function ( array $raw ) use ( $id, &$found ): ?array {
				$found = false;
				// Every entry with the id goes, so a duplicate cannot show up again once the first is gone.
				foreach ( $raw as $key => $entry ) {
					$sub = self::normalise( $entry );
					if ( null !== $sub && $sub['id'] === $id ) {
						unset( $raw[ $key ] );
						$found = true;
					}
				}
				return $found ? array_values( $raw ) : null;
			}
		);
		// Keep the state when the list could not be saved: the subscription still exists.
		if ( ! $saved || ! $found ) {
			return false;
		}
		delete_option( self::STATE_PREFIX . $id );
		delete_option( self::SLOW_PREFIX . $id );
		return true;
	}

	/**
	 * Delete every webhook option. Used by uninstall and the factory reset.
	 *
	 * State options and slow marks are found by prefix, so ones left by an entry that no longer
	 * parses go too. Each is removed with delete_option(), which also drops its cached copy.
	 * Then a count straight from the database confirms that none is left, whatever delete_option()
	 * reported.
	 *
	 * @return bool True only when the final count finds no webhook option. False when the names could
	 *              not be read, an option is left, or the count itself failed.
	 */
	public static function purge_all(): bool {
		global $wpdb;
		foreach ( array( self::STATE_PREFIX, self::SLOW_PREFIX ) as $prefix ) {
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			foreach ( is_array( $names ) ? $names : array() as $name ) {
				if ( is_string( $name ) ) {
					delete_option( $name );
				}
			}
		}
		delete_option( self::OPTION );
		delete_option( self::THRESHOLD_OPTION );

		$left = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name IN (%s, %s)", $wpdb->esc_like( self::STATE_PREFIX ) . '%', $wpdb->esc_like( self::SLOW_PREFIX ) . '%', self::OPTION, self::THRESHOLD_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return ! self::read_failed() && is_numeric( $left ) && 0 === (int) $left;
	}

	/**
	 * Running state of a subscription. Defaults when none is stored or it is damaged.
	 *
	 * @return State
	 */
	public static function state( string $id ): array {
		return self::read_state( $id, false );
	}

	/**
	 * Running state, optionally bypassing the options cache.
	 *
	 * @param string $id    Subscription ID.
	 * @param bool   $fresh Read from the database, not the per-process cache.
	 * @return State
	 */
	private static function read_state( string $id, bool $fresh ): array {
		$id = strtolower( $id ); // State options are keyed by the lower-case id, whatever case the caller used.
		if ( ! self::is_uuid( $id ) ) {
			return self::normalise_state( array() );
		}
		if ( $fresh ) {
			self::flush( self::STATE_PREFIX . $id );
		}
		$raw = get_option( self::STATE_PREFIX . $id, array() );
		return self::normalise_state( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Running state from a stored value: well-formed fields are kept, the rest take their defaults.
	 *
	 * @param array<mixed> $raw Stored value.
	 * @return State
	 */
	private static function normalise_state( array $raw ): array {
		$state = array(
			'last_delivery_at' => 0,
			'failures'         => 0,
			'auto_paused'      => false,
			'ever_delivered'   => false,
			'resumed_at'       => 0,
			'url_epoch'        => 0,
		);
		if ( isset( $raw['last_delivery_at'] ) && is_int( $raw['last_delivery_at'] ) && $raw['last_delivery_at'] > 0 ) {
			$state['last_delivery_at'] = $raw['last_delivery_at'];
		}
		if ( isset( $raw['failures'] ) && is_int( $raw['failures'] ) && $raw['failures'] > 0 ) {
			$state['failures'] = $raw['failures'];
		}
		$state['auto_paused']    = isset( $raw['auto_paused'] ) && true === $raw['auto_paused'];
		$state['ever_delivered'] = isset( $raw['ever_delivered'] ) && true === $raw['ever_delivered'];
		if ( isset( $raw['resumed_at'] ) && is_int( $raw['resumed_at'] ) && $raw['resumed_at'] > 0 ) {
			$state['resumed_at'] = $raw['resumed_at'];
		}
		// Counts the URL edits. Absent (state stored before 4.2.3) reads as 0.
		if ( isset( $raw['url_epoch'] ) && is_int( $raw['url_epoch'] ) && $raw['url_epoch'] > 0 ) {
			$state['url_epoch'] = $raw['url_epoch'];
		}
		return $state;
	}

	/**
	 * Record a delivery that succeeded. Does nothing when the subscription no longer exists.
	 *
	 * A real delivery clears the failure count. A test ping only proves the
	 * receiver is reachable, so it leaves the count alone.
	 *
	 * @param string      $id      Subscription ID.
	 * @param bool        $is_ping Whether it was a test ping.
	 * @param string|null $url     URL the delivery was sent to. When the subscription has another URL by now, nothing changes.
	 */
	public static function record_success( string $id, bool $is_ping, ?string $url = null ): void {
		if ( null === self::locate( $id, true ) ) {
			return;
		}
		self::write_state(
			$id,
			static function ( array $stored ) use ( $is_ping, $id, $url ): ?array {
				if ( ! self::still_sent_to( $id, $url ) ) {
					return null;
				}
				$state                     = self::normalise_state( $stored );
				$state['last_delivery_at'] = time();
				$state['ever_delivered']   = true;
				if ( ! $is_ping ) {
					$state['failures'] = 0;
				}
				return $state;
			}
		);
	}

	/**
	 * Record a delivery that ran out of retries or failed permanently.
	 *
	 * Writes only the state option. An auto-pause sets `auto_paused` there and
	 * leaves the subscription itself alone; see {@see is_active()}.
	 *
	 * @param string      $id  Subscription ID.
	 * @param string|null $url URL the delivery was sent to. When the subscription has another URL by now, the failure is not counted.
	 * @return bool True only when this failure auto-paused the subscription.
	 */
	public static function record_failure( string $id, ?string $url = null ): bool {
		// A subscription that is gone, or that cannot be read, takes no count: a failed list read must not
		// reach the state write at all.
		if ( null === self::locate( $id, true ) ) {
			return false;
		}
		$pause = false;
		// The count and the pause are one write. Everything the decision needs (the subscription, its URL
		// and enabled flag, the threshold) is read inside the callback, so a retry decides on what is stored
		// now. The callback runs again on every lost try: it only reads, and sets `$pause`.
		$stored = self::write_state(
			$id,
			static function ( array $raw ) use ( $id, $url, &$pause ): ?array {
				$pause = false;
				$sub   = self::locate( $id, true );
				if ( null === $sub || ( null !== $url && $sub['target_url'] !== $url ) ) {
					return null;
				}
				$state = self::normalise_state( $raw );
				++$state['failures'];
				$pause = $sub['enabled'] && ! $state['auto_paused'] && $state['failures'] >= self::pause_threshold();
				if ( $pause ) {
					$state['auto_paused'] = true;
				}
				return $state;
			}
		);
		// Report a pause only when it was really stored.
		return $stored && $pause;
	}

	/**
	 * Whether a result for `$url` still belongs to the subscription. Reads the URL fresh, and only reads.
	 *
	 * @param string      $id  Subscription ID.
	 * @param string|null $url URL the delivery was sent to; null when the caller does not know.
	 */
	private static function still_sent_to( string $id, ?string $url ): bool {
		if ( null === $url ) {
			return true;
		}
		$sub = self::locate( $id, true );
		return null !== $sub && $sub['target_url'] === $url;
	}

	/**
	 * Remember whether the last attempt was slow. The sender serves slow subscriptions last.
	 *
	 * Not a setting, and never a reason to pause. Kept in an option of its own, which exists
	 * only while the subscription is slow. In the state option, storing it could undo a
	 * failure or auto-pause that another run stores at the same moment.
	 */
	public static function mark_slow( string $id, bool $slow ): void {
		self::flush( self::SLOW_PREFIX . $id );
		if ( self::is_slow( $id ) === $slow ) {
			return;
		}
		if ( $slow ) {
			self::store( self::SLOW_PREFIX . $id, '1' );
		}
		// Also when it was deleted during the attempt: leave nothing behind.
		if ( ! $slow || null === self::locate( $id, true ) ) {
			delete_option( self::SLOW_PREFIX . $id );
		}
	}

	/**
	 * Subscriptions marked by {@see mark_slow()}.
	 *
	 * @return list<string> Subscription IDs.
	 */
	public static function slow(): array {
		return array_values( array_filter( array_column( self::all(), 'id' ), array( self::class, 'is_slow' ) ) );
	}

	private static function is_slow( string $id ): bool {
		return '1' === get_option( self::SLOW_PREFIX . $id, '' );
	}

	/**
	 * Consecutive failures that pause a subscription. Option value clamped to 1-1000; 20 when unset or not a number.
	 */
	public static function pause_threshold(): int {
		$stored = get_option( self::THRESHOLD_OPTION, self::DEFAULT_THRESHOLD );
		if ( is_string( $stored ) && 1 === preg_match( '/\A-?\d+\z/', trim( $stored ) ) ) {
			$stored = (int) trim( $stored );
		}
		if ( ! is_int( $stored ) ) {
			return self::DEFAULT_THRESHOLD;
		}
		return max( self::MIN_THRESHOLD, min( self::MAX_THRESHOLD, $stored ) );
	}

	/**
	 * Whether a string has the shape of a subscription or delivery UUID.
	 */
	public static function is_uuid( string $value ): bool {
		return 1 === preg_match( self::UUID_RE, $value );
	}

	/**
	 * A random version 4 UUID from a cryptographically secure source.
	 */
	public static function new_uuid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}

	/** `swhs_` plus 40 letters and digits, each drawn with random_int() so none is biased. */
	private static function new_secret(): string {
		$secret = '';
		$max    = strlen( self::ALPHABET ) - 1;
		for ( $i = 0; $i < 40; $i++ ) {
			$secret .= self::ALPHABET[ random_int( 0, $max ) ];
		}
		return 'swhs_' . $secret;
	}

	/**
	 * The stored list as it is.
	 *
	 * @param bool $fresh Read from the database, not the per-process cache.
	 * @return array<mixed> Empty when the option is missing or not an array.
	 */
	private static function raw( bool $fresh = false ): array {
		if ( $fresh ) {
			self::flush( self::OPTION );
		}
		$raw = get_option( self::OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Write an option with autoload off and confirm it was stored.
	 *
	 * Core applies the autoload argument when it creates the option and when it
	 * changes the value, so every write passes it. update_option() returns false
	 * for a failed write and for an unchanged value alike; on false the option is
	 * read back, and the write counts only if the stored value is what was meant.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value to store.
	 */
	private static function store( string $option, $value ): bool {
		if ( update_option( $option, $value, false ) ) {
			return true;
		}
		self::flush( $option );
		return get_option( $option, null ) === $value;
	}

	/**
	 * Apply fields to the freshly read entry with this ID and save the list.
	 *
	 * Only the given fields change, so a concurrent edit to any other field survives.
	 *
	 * @param string               $id     Subscription ID.
	 * @param array<string, mixed> $fields   Fields to set.
	 * @param string|null          $previous Set to the URL the entry held in the read the save was based on.
	 * @return array<string, mixed>|null The saved entry, or null when it is gone or not saved.
	 */
	private static function apply( string $id, array $fields, ?string &$previous = null ): ?array {
		$id       = strtolower( $id );
		$entry    = null;
		$previous = null;
		$saved    = self::mutate(
			static function ( array $raw ) use ( $id, $fields, &$entry, &$previous ): ?array {
				$entry    = null;
				$previous = null;
				foreach ( $raw as $key => $item ) {
					$sub = self::normalise( $item );
					if ( null !== $sub && $sub['id'] === $id ) {
						$previous    = $sub['target_url'];
						$raw[ $key ] = array_merge( $sub, $fields );
						$entry       = $raw[ $key ];
						return $raw;
					}
				}
				return null;
			}
		);
		return $saved ? $entry : null;
	}

	/**
	 * Change the stored subscription list as a compare-and-set.
	 *
	 * `$change` gets the list as stored right now (every entry as it is, well-formed or not)
	 * and returns the list to store, or null for no change. It runs again on a fresh read
	 * when another request changed the list first, so it must not keep state between calls.
	 *
	 * @param callable(array<mixed>): (array<mixed>|null) $change Computes the new list.
	 * @return bool True when the change is stored or none was needed; false after a database error or 5 lost tries.
	 */
	public static function mutate( callable $change ): bool {
		return null !== self::compare_and_set( self::OPTION, $change );
	}

	/**
	 * Change one subscription's running state as a compare-and-set. See {@see mutate()}.
	 *
	 * `$change` gets the state option as stored right now (an empty array when none) and
	 * returns the state to store, or null for no change.
	 *
	 * @param string                                      $id     Subscription ID.
	 * @param callable(array<mixed>): (array<mixed>|null) $change Computes the new state.
	 * @return array<mixed>|null The stored state; null after a database error or 5 lost tries.
	 */
	public static function mutate_state( string $id, callable $change ): ?array {
		$id = strtolower( $id ); // Same key as read_state().
		if ( ! self::is_uuid( $id ) ) {
			return null;
		}
		return self::compare_and_set( self::STATE_PREFIX . $id, $change );
	}

	/**
	 * Read an option's serialized value from the database, compute a change, store it only if the value is unchanged.
	 *
	 * The decision is made by the database in one statement, never by a value read through the
	 * options cache. A row holding '' is an existing row (it reads as an empty value and the change replaces it); only a missing row is created. 0 rows means another writer got in between, so the change is computed again
	 * on a fresh read. A missing option is created with INSERT IGNORE and autoload off; 0 rows (another request created it first)
	 * counts as a lost try. A database error ends it at once and is never mistaken for a lost race.
	 *
	 * @param string                                      $name   Option name.
	 * @param callable(array<mixed>): (array<mixed>|null) $change Computes the new value from the stored one.
	 * @return array<mixed>|null The value now stored; null after a database error or 5 lost tries.
	 */
	private static function compare_and_set( string $name, callable $change ): ?array {
		global $wpdb;
		for ( $try = 0; $try < self::CAS_TRIES; $try++ ) {
			self::clear_error();
			// get_col(), not get_var(): get_var() returns null for a missing row and for one holding ''. get_col() builds each
			// element with get_var() too, so a row holding '' arrives as array( null ), not array( '' ). Only the row count
			// says whether the row exists; option_value is NOT NULL, so a null element can only mean ''.
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( self::read_failed() ) {
				return null;
			}
			if ( ! is_array( $found ) || array() === $found ) {
				// Missing: create it, unless another request does first.
				$new = $change( array() );
				if ( null === $new ) {
					return array();
				}
				// Core's add_option() overwrites a row that appears between its check and its INSERT, so it cannot decide this.
				self::clear_error();
				$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, serialize( $new ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Plain INSERT IGNORE: 0 rows means another request created it first.
				if ( false === $rows || self::read_failed() ) {
					return null;
				}
				if ( $rows > 0 ) {
					self::drop_cached( $name );
					return $new;
				}
				continue;
			}
			$raw     = is_string( $found[0] ?? null ) ? $found[0] : '';
			$current = self::decode( $raw );
			$new     = $change( $current );
			if ( null === $new ) {
				return $current;
			}
			$serialized = serialize( $new ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The exact bytes core's maybe_serialize() stores for an array; the compare needs them.
			if ( $serialized === $raw ) {
				return $new; // MySQL reports 0 rows for an UPDATE that changes nothing; that is not a lost race.
			}
			self::clear_error();
			$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( option_value AS BINARY ) = CAST( %s AS BINARY )", $serialized, $name, $raw ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( false === $rows || self::read_failed() ) {
				return null;
			}
			if ( $rows > 0 ) {
				self::drop_cached( $name );
				return $new;
			}
		}
		return null;
	}

	/**
	 * A stored option value as an array; empty when it is not one.
	 *
	 * @return array<mixed>
	 */
	private static function decode( string $raw ): array {
		$value = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Options hold arrays only; objects are refused, and a damaged value reads as empty. nosemgrep: php.lang.security.unserialize-use.unserialize-use
		return is_array( $value ) ? $value : array();
	}

	/** After a direct write: the cached copy, and the `alloptions` bundle in case the row is autoloaded, are outdated. */
	private static function drop_cached( string $name ): void {
		self::flush( $name );
		$autoloaded = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $autoloaded ) && isset( $autoloaded[ $name ] ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * Store running state, then drop it again if the subscription vanished meanwhile.
	 *
	 * @param string                                      $id     Subscription ID.
	 * @param callable(array<mixed>): (array<mixed>|null) $change Computes the new state from the stored one.
	 * @return bool Whether the state was stored and the subscription still exists.
	 */
	private static function write_state( string $id, callable $change ): bool {
		$id     = strtolower( $id );
		$stored = null !== self::mutate_state( $id, $change );
		// A delete can land between the existence check and this write. Never
		// leave state behind for a subscription that is gone. Only a read that succeeded and
		// lacks the id says so: a failed list read must never delete the state (it holds
		// `auto_paused`, `resumed_at` and `url_epoch`).
		if ( self::is_gone( $id ) ) {
			delete_option( self::STATE_PREFIX . $id );
			return false;
		}
		return $stored && null !== self::locate( $id, true );
	}

	/**
	 * Drop the cached copy of one option, so the next get_option() reads the database.
	 *
	 * Like core, also removes this option (only) from the `notoptions` cache, or a
	 * value another process created would still look absent.
	 */
	private static function flush( string $option ): void {
		wp_cache_delete( $option, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ $option ] ) ) {
			unset( $missing[ $option ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}

	/** Forget the last database error, so the next one is certainly from the next statement. */
	private static function clear_error(): void {
		global $wpdb;
		$wpdb->last_error = '';
	}

	/** Whether the last database read failed. WordPress clears the error before each query. */
	public static function read_failed(): bool {
		global $wpdb;
		return '' !== $wpdb->last_error;
	}

	/**
	 * When the subscription was last switched on again, as a Unix time; 0 when never.
	 *
	 * A delivery stored before that moment belongs to the time before a pause and is never sent.
	 * Read from the database, not the cache.
	 *
	 * @param string $id Subscription ID.
	 * @return int|null Null when the state could not be read: that is not "never resumed", and the caller must not send.
	 */
	public static function resumed_at( string $id ): ?int {
		self::clear_error();
		$resumed = self::read_state( $id, true )['resumed_at'];
		return self::read_failed() ? null : $resumed;
	}

	/**
	 * Clear the failure count and auto-pause, and note the moment as the resume time.
	 *
	 * Written before the subscription is switched on, so that a delivery stored while it was off is older
	 * than the mark. False when that could not be read or stored.
	 */
	private static function reset_failures( string $id ): bool {
		return self::write_state(
			$id,
			static function ( array $raw ): array {
				$state                = self::normalise_state( $raw );
				$state['failures']    = 0;
				$state['auto_paused'] = false;
				$state['resumed_at']  = max( time(), $state['resumed_at'] );
				return $state;
			}
		);
	}

	/**
	 * Validate one stored entry.
	 *
	 * @param mixed $entry Value found in the option.
	 * @return Subscription|null Null when the entry is not well formed.
	 */
	private static function normalise( $entry ): ?array {
		if ( ! is_array( $entry ) ) {
			return null;
		}
		if ( ! isset( $entry['id'], $entry['label'], $entry['target_url'], $entry['secret'], $entry['events'], $entry['enabled'], $entry['created_at'] ) ) {
			return null;
		}
		$id = $entry['id'];
		if ( is_string( $id ) ) {
			$id = strtolower( $id ); // An upper-case UUID is the same ID.
		}
		$enabled = self::coerce_enabled( $entry['enabled'] );
		$created = self::coerce_created_at( $entry['created_at'] );
		$label   = $entry['label'];
		$url     = $entry['target_url'];
		$secret  = $entry['secret'];
		if ( ! is_string( $id ) || ! self::is_uuid( $id ) || ! is_string( $label ) || ! is_string( $url ) || ! is_string( $secret ) ) {
			return null;
		}
		if ( 1 !== preg_match( self::SECRET_RE, $secret ) || ! is_array( $entry['events'] ) || null === $enabled || null === $created ) {
			return null;
		}
		$length = mb_strlen( $label );
		if ( $length < 1 || $length > self::LABEL_MAX || null === self::clean_url( $url ) ) {
			return null;
		}
		$events = self::clean_events( $entry['events'] );
		if ( null === $events ) {
			return null;
		}
		return array(
			'id'         => $id,
			'label'      => $label,
			'target_url' => $url,
			'secret'     => $secret,
			'events'     => $events,
			'enabled'    => $enabled,
			'created_at' => $created,
		);
	}

	/**
	 * `enabled` as a bool from true, false, 1, 0, '1' or '0'; null for anything else.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function coerce_enabled( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( 1 === $value || '1' === $value ) {
			return true;
		}
		return ( 0 === $value || '0' === $value ) ? false : null;
	}

	/**
	 * `created_at` as an int from an int or a string of digits; null for anything else.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function coerce_created_at( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}
		return ( is_string( $value ) && 1 === preg_match( '/\A\d{1,18}\z/', $value ) ) ? (int) $value : null;
	}

	private static function clean_label( string $label ): ?string {
		$label  = trim( sanitize_text_field( $label ) );
		$length = mb_strlen( $label );
		return ( $length >= 1 && $length <= self::LABEL_MAX ) ? $label : null;
	}

	/** Well-formed http or https URL with a host. Not a network check. */
	private static function clean_url( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > self::URL_MAX || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return null;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Plain PHP parse is wanted for a syntax check; no WP dependency.
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || '' === $parts['host'] ) {
			return null;
		}
		return in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ? $url : null;
	}

	/**
	 * Known events only, deduplicated, in the order of {@see EVENTS}.
	 *
	 * @param array<mixed> $events Candidate events.
	 * @return list<string>|null Null when empty or when any entry is not a known event.
	 */
	private static function clean_events( array $events ): ?array {
		if ( array() === $events ) {
			return null;
		}
		foreach ( $events as $event ) {
			if ( ! is_string( $event ) || ! in_array( $event, self::EVENTS, true ) ) {
				return null;
			}
		}
		return array_values( array_intersect( self::EVENTS, $events ) );
	}
}
