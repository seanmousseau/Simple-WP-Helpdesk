<?php
declare(strict_types=1);

namespace SWH\Webhooks;

use function add_option;
use function delete_option;
use function get_option;
use function sanitize_text_field;
use function update_option;
use function wp_cache_delete;

/**
 * Outbound webhook subscriptions and their running state.
 *
 * Subscriptions live in one option, `swh_webhook_subscriptions`. Running state
 * (last delivery, consecutive failures, auto-pause) lives in one option per
 * subscription, `swh_webhook_state_{id}`, so a background delivery never rewrites
 * an admin's edit. Neither option is autoloaded.
 *
 * **Secrets.** The signing secret is stored recoverably, because signing needs it
 * (the inbound secret works the same way). {@see all()} and {@see find()} return
 * it and are for server-side code only. {@see create()} and
 * {@see regenerate_secret()} are the only calls that hand it to a caller as a
 * separate value to show once; {@see redact()} strips it from a subscription
 * before anything is serialised to a REST response. No exception message or log
 * line here contains a secret.
 *
 * **URL checking.** This class only checks that the target is a well-formed
 * http or https URL. The caller must run the network check (`UrlGuard`: HTTPS,
 * public addresses, no credentials) before it saves a URL, and the sender checks
 * again before every attempt, because DNS can change after a save.
 *
 * **Pausing never touches the subscription.** A delivery that runs for minutes
 * must not write the subscriptions option back, because that would undo an
 * admin's edit made meanwhile (a regenerated secret, for one). {@see record_success()}
 * and {@see record_failure()} write only the state option, and an auto-pause is
 * the `auto_paused` flag in that state: the stored `enabled` stays true. The
 * queue must therefore ask {@see is_active()}, not read `enabled`, to decide
 * whether to queue or send. Those two methods also read the options fresh
 * (bypassing WordPress's per-process cache), because a delivery run can outlive
 * an admin's save. A small window remains between their check and their write;
 * the worst it can do is leave one state update for a subscription that was
 * just changed, never an overwrite of its settings.
 *
 * **Damaged data.** The options may be missing, corrupt or the wrong type.
 * Reads return only well-formed subscriptions and never throw. Writes change
 * only the entry they target; an entry that fails validation is kept as it is,
 * not dropped, so one bad row cannot erase another subscription's data.
 *
 * @phpstan-type Subscription array{id: string, label: string, target_url: string, secret: string, events: list<string>, enabled: bool, created_at: int}
 * @phpstan-type State array{last_delivery_at: int, failures: int, auto_paused: bool, ever_delivered: bool}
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
	public const THRESHOLD_OPTION = 'swh_webhook_pause_threshold';

	public const DEFAULT_THRESHOLD = 20;
	public const MIN_THRESHOLD     = 1;
	public const MAX_THRESHOLD     = 1000;

	private const LABEL_MAX = 60;
	private const URL_MAX   = 2048;
	private const SECRET_RE = '/^swhs_[A-Za-z0-9]{40}$/';
	private const UUID_RE   = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
	private const ALPHABET  = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

	/**
	 * Every well-formed subscription, secrets included. Server-side only.
	 *
	 * @return list<Subscription>
	 */
	public static function all(): array {
		return self::load( false );
	}

	/**
	 * Well-formed subscriptions, optionally bypassing the options cache.
	 *
	 * @param bool $fresh Read from the database, not the per-process cache.
	 * @return list<Subscription>
	 */
	private static function load( bool $fresh ): array {
		$out = array();
		foreach ( self::raw( $fresh ) as $entry ) {
			$sub = self::normalise( $entry );
			if ( null !== $sub ) {
				$out[] = $sub;
			}
		}
		return $out;
	}

	/**
	 * One subscription by ID, secret included. Server-side only.
	 *
	 * @return Subscription|null
	 */
	public static function find( string $id ): ?array {
		return self::locate( $id, false );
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
	 * One subscription by ID, optionally bypassing the options cache.
	 *
	 * @param string $id    Subscription ID.
	 * @param bool   $fresh Bypass the options cache.
	 * @return Subscription|null
	 */
	private static function locate( string $id, bool $fresh ): ?array {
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

		$raw   = self::raw( true );
		$raw[] = $sub;
		self::save( $raw );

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
	 * @param string       $id      Subscription ID.
	 * @param array<mixed> $changes Keys to change.
	 */
	public static function update( string $id, array $changes ): bool {
		$sub = self::locate( $id, true );
		if ( null === $sub ) {
			return false;
		}

		$next = $sub;
		if ( array_key_exists( 'label', $changes ) ) {
			$value = is_string( $changes['label'] ) ? self::clean_label( $changes['label'] ) : null;
			if ( null === $value ) {
				return false;
			}
			$next['label'] = $value;
		}
		if ( array_key_exists( 'target_url', $changes ) ) {
			$value = is_string( $changes['target_url'] ) ? self::clean_url( $changes['target_url'] ) : null;
			if ( null === $value ) {
				return false;
			}
			$next['target_url'] = $value;
		}
		if ( array_key_exists( 'events', $changes ) ) {
			$value = is_array( $changes['events'] ) ? self::clean_events( $changes['events'] ) : null;
			if ( null === $value ) {
				return false;
			}
			$next['events'] = $value;
		}
		if ( array_key_exists( 'enabled', $changes ) ) {
			if ( ! is_bool( $changes['enabled'] ) ) {
				return false;
			}
			$next['enabled'] = $changes['enabled'];
		}

		if ( ! self::replace( $id, $next ) ) {
			return false;
		}
		// Switching a subscription on clears its failures. An auto-pause leaves
		// `enabled` true, so this cannot hinge on `enabled` changing; it hinges on the
		// caller asking for it. Saving without `enabled` never resets.
		if ( true === ( $changes['enabled'] ?? null ) && ( ! $sub['enabled'] || self::read_state( $id, true )['auto_paused'] ) ) {
			self::reset_failures( $id );
		}
		return true;
	}

	/**
	 * Replace a subscription's secret. Takes effect immediately, including for queued retries.
	 *
	 * @return string The new secret, to show once; '' when the ID is unknown.
	 */
	public static function regenerate_secret( string $id ): string {
		$sub = self::locate( $id, true );
		if ( null === $sub ) {
			return '';
		}
		$sub['secret'] = self::new_secret();
		return self::replace( $id, $sub ) ? $sub['secret'] : '';
	}

	/**
	 * Delete a subscription and its running state.
	 */
	public static function delete( string $id ): bool {
		$raw   = self::raw( true );
		$found = false;
		foreach ( $raw as $key => $entry ) {
			$sub = self::normalise( $entry );
			if ( null !== $sub && $sub['id'] === $id ) {
				unset( $raw[ $key ] );
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return false;
		}
		self::save( array_values( $raw ) );
		delete_option( self::STATE_PREFIX . $id );
		return true;
	}

	/**
	 * Delete every webhook option. Used by uninstall and the factory reset.
	 */
	public static function purge_all(): void {
		foreach ( self::raw( true ) as $entry ) {
			if ( is_array( $entry ) && isset( $entry['id'] ) && is_string( $entry['id'] ) && self::is_uuid( $entry['id'] ) ) {
				delete_option( self::STATE_PREFIX . $entry['id'] );
			}
		}
		delete_option( self::OPTION );
		delete_option( self::THRESHOLD_OPTION );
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
		$state = array(
			'last_delivery_at' => 0,
			'failures'         => 0,
			'auto_paused'      => false,
			'ever_delivered'   => false,
		);
		if ( ! self::is_uuid( $id ) ) {
			return $state;
		}
		if ( $fresh ) {
			self::flush( self::STATE_PREFIX . $id );
		}
		$raw = get_option( self::STATE_PREFIX . $id, array() );
		if ( ! is_array( $raw ) ) {
			return $state;
		}
		if ( isset( $raw['last_delivery_at'] ) && is_int( $raw['last_delivery_at'] ) && $raw['last_delivery_at'] > 0 ) {
			$state['last_delivery_at'] = $raw['last_delivery_at'];
		}
		if ( isset( $raw['failures'] ) && is_int( $raw['failures'] ) && $raw['failures'] > 0 ) {
			$state['failures'] = $raw['failures'];
		}
		$state['auto_paused']    = isset( $raw['auto_paused'] ) && true === $raw['auto_paused'];
		$state['ever_delivered'] = isset( $raw['ever_delivered'] ) && true === $raw['ever_delivered'];
		return $state;
	}

	/**
	 * Record a delivery that succeeded. Does nothing when the subscription no longer exists.
	 *
	 * A real delivery clears the failure count. A test ping only proves the
	 * receiver is reachable, so it leaves the count alone.
	 */
	public static function record_success( string $id, bool $is_ping ): void {
		if ( null === self::locate( $id, true ) ) {
			return;
		}
		$state                     = self::read_state( $id, true );
		$state['last_delivery_at'] = time();
		$state['ever_delivered']   = true;
		if ( ! $is_ping ) {
			$state['failures'] = 0;
		}
		self::write_state( $id, $state );
	}

	/**
	 * Record a delivery that ran out of retries or failed permanently.
	 *
	 * Writes only the state option. An auto-pause sets `auto_paused` there and
	 * leaves the subscription itself alone; see {@see is_active()}.
	 *
	 * @return bool True only when this failure auto-paused the subscription.
	 */
	public static function record_failure( string $id ): bool {
		$sub = self::locate( $id, true );
		if ( null === $sub ) {
			return false;
		}
		$state = self::read_state( $id, true );
		++$state['failures'];

		$pause = $sub['enabled'] && ! $state['auto_paused'] && $state['failures'] >= self::pause_threshold();
		if ( $pause ) {
			$state['auto_paused'] = true;
		}
		self::write_state( $id, $state );
		return $pause;
	}

	/**
	 * Consecutive failures that pause a subscription. Option value clamped to 1-1000; 20 when unset or not a number.
	 */
	public static function pause_threshold(): int {
		$stored = get_option( self::THRESHOLD_OPTION, self::DEFAULT_THRESHOLD );
		if ( is_string( $stored ) && 1 === preg_match( '/^-?\d+$/', trim( $stored ) ) ) {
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
	 * Store the list without autoload.
	 *
	 * @param array<mixed> $entries Entries to store.
	 */
	private static function save( array $entries ): void {
		// The third argument only counts when the option is first created, so every
		// write passes it. WordPress 6.0 and later both treat false as "no autoload".
		update_option( self::OPTION, $entries, false );
	}

	/**
	 * Swap one subscription in the stored list, leaving every other entry untouched.
	 *
	 * @param string               $id          Subscription ID.
	 * @param array<string, mixed> $replacement New value for the entry with this ID.
	 * @phpstan-param Subscription $replacement
	 */
	private static function replace( string $id, array $replacement ): bool {
		$raw = self::raw( true );
		foreach ( $raw as $key => $entry ) {
			$sub = self::normalise( $entry );
			if ( null !== $sub && $sub['id'] === $id ) {
				$raw[ $key ] = $replacement;
				self::save( $raw );
				return true;
			}
		}
		return false;
	}

	/**
	 * Store running state, then drop it again if the subscription vanished meanwhile.
	 *
	 * @param string               $id    Subscription ID.
	 * @param array<string, mixed> $state New state.
	 * @phpstan-param State $state
	 */
	private static function write_state( string $id, array $state ): void {
		update_option( self::STATE_PREFIX . $id, $state, false );
		// A delete can land between the existence check and this write. Never
		// leave state behind for a subscription that is gone.
		if ( null === self::locate( $id, true ) ) {
			delete_option( self::STATE_PREFIX . $id );
		}
	}

	/**
	 * Drop the cached copy of one option, so the next get_option() reads the database.
	 *
	 * An option that was missing is remembered in the `notoptions` cache, so that
	 * entry goes too; otherwise a subscription created by another process would
	 * still look absent.
	 */
	private static function flush( string $option ): void {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	private static function reset_failures( string $id ): void {
		$state = self::read_state( $id, true );
		if ( 0 === $state['failures'] && ! $state['auto_paused'] ) {
			return;
		}
		$state['failures']    = 0;
		$state['auto_paused'] = false;
		self::write_state( $id, $state );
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
		$id     = $entry['id'];
		$label  = $entry['label'];
		$url    = $entry['target_url'];
		$secret = $entry['secret'];
		if ( ! is_string( $id ) || ! self::is_uuid( $id ) || ! is_string( $label ) || ! is_string( $url ) || ! is_string( $secret ) ) {
			return null;
		}
		if ( 1 !== preg_match( self::SECRET_RE, $secret ) || ! is_array( $entry['events'] ) || ! is_bool( $entry['enabled'] ) || ! is_int( $entry['created_at'] ) ) {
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
			'enabled'    => $entry['enabled'],
			'created_at' => $entry['created_at'],
		);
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
