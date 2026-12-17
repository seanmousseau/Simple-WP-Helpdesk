<?php
declare(strict_types=1);

namespace SWH\Admin;

use SWH\Webhooks\Deliveries;
use SWH\Webhooks\Dispatcher;
use SWH\Webhooks\Subscriptions;
use SWH\Webhooks\UrlGuard;

use function __;
use function add_action;
use function check_ajax_referer;
use function current_user_can;
use function esc_html__;
use function get_option;
use function sanitize_text_field;
use function update_option;
use function wp_date;
use function wp_send_json_error;
use function wp_send_json_success;
use function wp_unslash;

/**
 * Admin-AJAX endpoints for outbound webhook management (#371 UI, #376 test ping).
 *
 * Endpoints, all `wp_ajax_` only (never `nopriv`):
 *   - `swh_webhook_save`       create a webhook, or change one when `id` is given.
 *   - `swh_webhook_delete`     delete a webhook, its log and its schedule.
 *   - `swh_webhook_regenerate` replace the signing secret.
 *   - `swh_webhook_ping`       send a test event now.
 *   - `swh_webhook_threshold`  set the auto-pause threshold.
 *
 * Every endpoint needs the nonce `swh_webhooks` in `_nonce` and `manage_options`.
 * Errors use the API Keys envelope `{ code, message[, field] }`.
 *
 * **Secrets.** Only the create and regenerate responses carry one, in `secret`.
 * Every other response is built from {@see Subscriptions::redact()}, so none can.
 * Error messages never contain the target URL, which may hold a token.
 *
 * **Enabling and pausing** go through {@see Dispatcher::set_enabled()} alone, which
 * also deals with the queue and the cron event. A new webhook is the one exception:
 * it is created enabled or not, and the cron event is synced afterwards.
 *
 * **Network check.** {@see UrlGuard::check()} runs before every create and every
 * update that sends a URL. A rejected address is an error on `target_url`; a host
 * that does not resolve only warns, as DNS may come up later.
 *
 * @phpstan-import-type Subscription from Subscriptions
 * @phpstan-type Row array<string, mixed>
 * @since 4.2.0
 */
final class WebhooksAjax {

	/** Nonce action shared by every endpoint. */
	public const NONCE_ACTION = 'swh_webhooks';

	/** Nonce field name in the POST body. */
	public const NONCE_FIELD = '_nonce';

	/** Longest label {@see Subscriptions} accepts. */
	private const LABEL_MAX = 60;

	/**
	 * Wire up the AJAX action hooks.
	 */
	public static function boot(): void {
		add_action( 'wp_ajax_swh_webhook_save', array( self::class, 'handle_save' ) );
		add_action( 'wp_ajax_swh_webhook_delete', array( self::class, 'handle_delete' ) );
		add_action( 'wp_ajax_swh_webhook_regenerate', array( self::class, 'handle_regenerate' ) );
		add_action( 'wp_ajax_swh_webhook_ping', array( self::class, 'handle_ping' ) );
		add_action( 'wp_ajax_swh_webhook_threshold', array( self::class, 'handle_threshold' ) );
	}

	/**
	 * `swh_webhook_save`: create, or change when `id` is present.
	 *
	 * Fields `label`, `target_url` and `events` are validated and changed only when
	 * sent, so `{ id, enabled }` alone is a pause or a resume. A form save (any of the
	 * three) ends with a test delivery. `enabled` is compared with whether the webhook
	 * is active now, so saving an auto-paused webhook with the box left unticked keeps
	 * it paused.
	 */
	public static function handle_save(): void {
		self::assert_request();

		$id      = self::read_string( 'id' );
		$label   = self::read_optional_string( 'label' );
		$url     = self::read_optional_url( 'target_url' );
		$events  = self::read_events();
		$enabled = self::read_enabled();

		if ( '' !== $id && ! Subscriptions::is_uuid( $id ) ) {
			self::error( 'swh_webhook_id_invalid', __( 'Invalid webhook ID.', 'simple-wp-helpdesk' ), 400, array( 'field' => 'id' ) );
		}
		$creating = '' === $id;

		if ( $creating ) {
			$label  = $label ?? '';
			$url    = $url ?? '';
			$events = $events ?? array();
		}

		self::validate_label( $label );
		self::validate_events( $events );
		$warnings = array();
		if ( null !== $url ) {
			$warning = self::check_url( $url );
			if ( null !== $warning ) {
				$warnings[] = $warning;
			}
		}

		if ( $creating ) {
			self::create( (string) $label, (string) $url, (array) $events, $enabled ?? true, $warnings );
			return;
		}
		self::update( $id, $label, $url, $events, $enabled, $warnings );
	}

	/**
	 * `swh_webhook_delete`.
	 */
	public static function handle_delete(): void {
		self::assert_request();
		$id = self::require_existing_id();

		if ( ! Subscriptions::delete( $id ) ) {
			self::error( 'swh_webhook_delete_failed', __( 'Could not delete the webhook. It was not removed.', 'simple-wp-helpdesk' ), 500 );
		}
		// After the webhook: when it could not be deleted, its log stays with it.
		Deliveries::delete_for_subscription( $id );
		Dispatcher::sync_schedule();

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * `swh_webhook_regenerate`: the new secret is in this response and nowhere else.
	 */
	public static function handle_regenerate(): void {
		self::assert_request();
		$id = self::require_existing_id();

		$secret = Subscriptions::regenerate_secret( $id );
		if ( '' === $secret ) {
			self::error( 'swh_webhook_regenerate_failed', __( 'Could not create a new secret. The old one still works.', 'simple-wp-helpdesk' ), 500 );
		}

		wp_send_json_success(
			array(
				'secret'       => $secret,
				'subscription' => self::fresh_row( $id ),
			)
		);
	}

	/**
	 * `swh_webhook_ping`: send a test event now. Works for a paused webhook.
	 */
	public static function handle_ping(): void {
		self::assert_request();
		$id = self::require_existing_id();

		$result = Dispatcher::ping( $id );
		if ( 'unknown_subscription' === $result['error'] ) {
			self::error( 'swh_webhook_not_found', __( 'This webhook no longer exists.', 'simple-wp-helpdesk' ), 404 );
		}

		wp_send_json_success(
			array(
				'ping'         => self::describe_ping( $result ),
				'subscription' => self::fresh_row( $id ),
			)
		);
	}

	/**
	 * `swh_webhook_threshold`: consecutive failures that pause a webhook.
	 */
	public static function handle_threshold(): void {
		self::assert_request();

		$raw = self::read_string( 'value' );
		/* translators: 1: smallest allowed number, 2: largest allowed number. */
		$invalid = sprintf( __( 'Enter a whole number from %1$d to %2$d.', 'simple-wp-helpdesk' ), Subscriptions::MIN_THRESHOLD, Subscriptions::MAX_THRESHOLD );
		if ( 1 !== preg_match( '/\A\d{1,4}\z/', $raw ) ) {
			self::error( 'swh_webhook_threshold_invalid', $invalid, 400, array( 'field' => 'threshold' ) );
		}
		$value = (int) $raw;
		if ( $value < Subscriptions::MIN_THRESHOLD || $value > Subscriptions::MAX_THRESHOLD ) {
			self::error( 'swh_webhook_threshold_invalid', $invalid, 400, array( 'field' => 'threshold' ) );
		}

		// update_option() returns false for a failed write and for an unchanged value alike.
		if ( ! update_option( Subscriptions::THRESHOLD_OPTION, $value, false ) ) {
			$stored = get_option( Subscriptions::THRESHOLD_OPTION, 0 );
			if ( ! is_numeric( $stored ) || (int) $stored !== $value ) {
				self::error( 'swh_webhook_threshold_failed', __( 'Could not save the threshold.', 'simple-wp-helpdesk' ), 500 );
			}
		}

		wp_send_json_success( array( 'threshold' => $value ) );
	}

	// ---- Create and update -------------------------------------------------

	/**
	 * Store a new webhook, test it and answer with its secret.
	 *
	 * @param string                      $label    Label.
	 * @param string                      $url      Target URL, already checked.
	 * @param array<string>               $events   Events.
	 * @param bool                        $enabled  Whether it receives events.
	 * @param list<array<string, string>> $warnings Warnings so far.
	 */
	private static function create( string $label, string $url, array $events, bool $enabled, array $warnings ): void {
		try {
			$created = Subscriptions::create( $label, $url, $events, $enabled );
		} catch ( \InvalidArgumentException $e ) {
			self::creation_error( $e->getMessage() );
		} catch ( \RuntimeException $e ) {
			self::error( 'swh_webhook_save_failed', __( 'Could not save the webhook. Nothing was stored.', 'simple-wp-helpdesk' ), 500 );
		}

		$id = is_string( $created['subscription']['id'] ?? null ) ? $created['subscription']['id'] : '';
		Dispatcher::sync_schedule();
		$ping = Dispatcher::ping( $id );

		wp_send_json_success(
			array(
				'created'      => true,
				'secret'       => $created['secret'],
				'subscription' => self::fresh_row( $id ),
				'ping'         => self::describe_ping( $ping ),
				'warnings'     => $warnings,
			)
		);
	}

	/**
	 * Change a webhook, then test it when the form was saved.
	 *
	 * @param string                      $id       Webhook ID.
	 * @param string|null                 $label    Label when sent.
	 * @param string|null                 $url      Target URL when sent, already checked.
	 * @param array<string>|null          $events   Events when sent.
	 * @param bool|null                   $enabled  Whether it should receive events, when sent.
	 * @param list<array<string, string>> $warnings Warnings so far.
	 */
	private static function update( string $id, ?string $label, ?string $url, ?array $events, ?bool $enabled, array $warnings ): void {
		if ( null === Subscriptions::find( $id, true ) ) {
			self::error( 'swh_webhook_not_found', __( 'This webhook no longer exists.', 'simple-wp-helpdesk' ), 404 );
		}

		$changes = array();
		if ( null !== $label ) {
			$changes['label'] = $label;
		}
		if ( null !== $url ) {
			$changes['target_url'] = $url;
		}
		if ( null !== $events ) {
			$changes['events'] = $events;
		}
		if ( array() === $changes && null === $enabled ) {
			self::error( 'swh_webhook_nothing_to_save', __( 'There is nothing to save.', 'simple-wp-helpdesk' ), 400 );
		}

		if ( array() !== $changes && ! Subscriptions::update( $id, $changes ) ) {
			self::error(
				'swh_webhook_save_failed',
				__( 'Could not save the changes.', 'simple-wp-helpdesk' ),
				500,
				array( 'subscription' => self::fresh_row( $id ) )
			);
		}

		// Compared with what is active, not with `enabled`: an auto-paused webhook is still enabled.
		if ( null !== $enabled && Subscriptions::is_active( $id ) !== $enabled && ! Dispatcher::set_enabled( $id, $enabled ) ) {
			$saved = array() !== $changes;
			if ( $enabled ) {
				$message = $saved
					? __( 'The other changes were saved, but the webhook could not be turned on. It is still paused.', 'simple-wp-helpdesk' )
					: __( 'Could not turn the webhook on. It is still paused.', 'simple-wp-helpdesk' );
			} else {
				$message = $saved
					? __( 'The other changes were saved, but the webhook could not be paused. It is still active.', 'simple-wp-helpdesk' )
					: __( 'Could not pause the webhook. It is still active.', 'simple-wp-helpdesk' );
			}
			self::error(
				'swh_webhook_enable_failed',
				$message,
				500,
				array( 'subscription' => self::fresh_row( $id ) )
			);
		}

		$ping = array() !== $changes ? Dispatcher::ping( $id ) : null;

		wp_send_json_success(
			array(
				'created'      => false,
				'subscription' => self::fresh_row( $id ),
				'ping'         => null === $ping ? null : self::describe_ping( $ping ),
				'warnings'     => $warnings,
			)
		);
	}

	/**
	 * Report why {@see Subscriptions::create()} refused, on the field that caused it.
	 *
	 * @return never
	 */
	private static function creation_error( string $reason ): void {
		switch ( $reason ) {
			case 'invalid_label':
				self::error( 'swh_webhook_label_invalid', self::label_message(), 400, array( 'field' => 'label' ) );
			// phpcs:ignore Squiz.PHP.NonExecutableCode.Unreachable -- error() exits.
			case 'invalid_events':
				self::error( 'swh_webhook_events_invalid', self::events_message(), 400, array( 'field' => 'events' ) );
			// phpcs:ignore Squiz.PHP.NonExecutableCode.Unreachable -- error() exits.
			case 'invalid_url':
				self::error( 'swh_webhook_url_invalid_url', self::url_message( 'invalid_url' ), 400, array( 'field' => 'target_url' ) );
		}
		self::error( 'swh_webhook_save_failed', __( 'Could not save the webhook. Nothing was stored.', 'simple-wp-helpdesk' ), 500 );
	}

	// ---- Validation --------------------------------------------------------

	private static function label_message(): string {
		/* translators: %d: longest label. */
		return sprintf( __( 'Enter a label of 1 to %d characters.', 'simple-wp-helpdesk' ), self::LABEL_MAX );
	}

	private static function events_message(): string {
		return __( 'Choose at least one event.', 'simple-wp-helpdesk' );
	}

	/**
	 * Fail on an unusable label. A label that was not sent is fine.
	 */
	private static function validate_label( ?string $label ): void {
		if ( null === $label ) {
			return;
		}
		$length = mb_strlen( $label );
		if ( $length < 1 || $length > self::LABEL_MAX ) {
			self::error( 'swh_webhook_label_invalid', self::label_message(), 400, array( 'field' => 'label' ) );
		}
	}

	/**
	 * Fail on an empty or unknown event list. A list that was not sent is fine.
	 *
	 * @param list<string>|null $events Events as sent.
	 */
	private static function validate_events( ?array $events ): void {
		if ( null === $events ) {
			return;
		}
		if ( array() === $events || array() !== array_diff( $events, Subscriptions::EVENTS ) ) {
			self::error( 'swh_webhook_events_invalid', self::events_message(), 400, array( 'field' => 'events' ) );
		}
	}

	/**
	 * Run the network check. A rejected address ends the request; a host that does not resolve returns a warning.
	 *
	 * @return array<string, string>|null Warning, or null when the URL passed.
	 */
	private static function check_url( string $url ): ?array {
		$check = UrlGuard::check( $url );
		if ( $check['ok'] ) {
			return null;
		}
		$error   = $check['error'];
		$code    = 'swh_webhook_url_' . $error;
		$message = self::url_message( $error );
		if ( 'dns_failure' === $error ) {
			return array(
				'field'   => 'target_url',
				'code'    => $code,
				'message' => $message,
			);
		}
		self::error( $code, $message, 400, array( 'field' => 'target_url' ) );
	}

	/**
	 * Plain text for a {@see UrlGuard} error. Never contains the URL.
	 */
	private static function url_message( string $error ): string {
		switch ( $error ) {
			case 'https_required':
				return __( 'The URL must start with https://.', 'simple-wp-helpdesk' );
			case 'blocked_address':
				return __( 'This address is not allowed. Webhooks can only reach public addresses.', 'simple-wp-helpdesk' );
			case 'dns_failure':
				return __( 'The host name could not be found right now. The webhook is saved, but deliveries fail until it can be.', 'simple-wp-helpdesk' );
			default:
				return __( 'Enter a full web address, such as https://example.com/hook.', 'simple-wp-helpdesk' );
		}
	}

	// ---- What the browser is given ----------------------------------------

	/**
	 * One webhook as the browser sees it: no secret, plus its state.
	 *
	 * `status` is one of `enabled`, `paused`, `auto_paused` and `never_delivered`.
	 * `active` says whether events are queued for it right now.
	 *
	 * @param array<string, mixed> $subscription Subscription as stored.
	 * @return Row
	 */
	public static function present( array $subscription ): array {
		$row   = Subscriptions::redact( $subscription );
		$id    = is_string( $row['id'] ?? null ) ? $row['id'] : '';
		$state = Subscriptions::state( $id );
		$on    = true === ( $row['enabled'] ?? false );

		if ( ! $on ) {
			$status = 'paused';
		} elseif ( $state['auto_paused'] ) {
			$status = 'auto_paused';
		} elseif ( ! $state['ever_delivered'] ) {
			$status = 'never_delivered';
		} else {
			$status = 'enabled';
		}
		$labels = array(
			'enabled'         => __( 'Enabled', 'simple-wp-helpdesk' ),
			'paused'          => __( 'Paused', 'simple-wp-helpdesk' ),
			'auto_paused'     => __( 'Auto-paused', 'simple-wp-helpdesk' ),
			'never_delivered' => __( 'Never delivered', 'simple-wp-helpdesk' ),
		);

		$url   = is_string( $row['target_url'] ?? null ) ? $row['target_url'] : '';
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Plain PHP parse for a display host; no WP dependency.
		$last  = $state['last_delivery_at'];

		return $row + array(
			'status'             => $status,
			'status_label'       => $labels[ $status ],
			'active'             => $on && ! $state['auto_paused'],
			'failures'           => $state['failures'],
			'target_host'        => is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '',
			'last_delivery_at'   => $last,
			'last_delivery_text' => $last > 0 ? self::format_time( $last ) : '',
		);
	}

	/**
	 * The current row of a webhook, or null when it is gone.
	 *
	 * @return Row|null
	 */
	private static function fresh_row( string $id ): ?array {
		$subscription = Subscriptions::find( $id, true );
		return null === $subscription ? null : self::present( $subscription );
	}

	private static function format_time( int $timestamp ): string {
		$date = get_option( 'date_format', 'Y-m-d' );
		$time = get_option( 'time_format', 'H:i' );
		$text = wp_date( ( is_string( $date ) ? $date : 'Y-m-d' ) . ' ' . ( is_string( $time ) ? $time : 'H:i' ), $timestamp );
		return is_string( $text ) ? $text : '';
	}

	/**
	 * The result of {@see Dispatcher::ping()} with a sentence for people.
	 *
	 * The sentence never contains the error code or the URL.
	 *
	 * @param array{outcome: string, code: int, duration_ms: int, error: string} $result Ping result.
	 * @return array{outcome: string, code: int, duration_ms: int, error: string, message: string}
	 */
	public static function describe_ping( array $result ): array {
		$error = preg_replace( '/[^a-z0-9_]/', '', strtolower( $result['error'] ) );
		$error = is_string( $error ) ? $error : '';

		if ( 'delivered' === $result['outcome'] ) {
			/* translators: 1: HTTP status code, 2: milliseconds. */
			$message = sprintf( __( 'Test delivered. The receiver answered HTTP %1$d in %2$d ms.', 'simple-wp-helpdesk' ), $result['code'], $result['duration_ms'] );
		} else {
			$message = self::failure_text( $error );
		}

		return array(
			'outcome'     => $result['outcome'],
			'code'        => $result['code'],
			'duration_ms' => $result['duration_ms'],
			'error'       => $error,
			'message'     => $message,
		);
	}

	/**
	 * A sentence for a failed test.
	 *
	 * @param string $error Short code from the sender.
	 */
	private static function failure_text( string $error ): string {
		if ( 1 === preg_match( '/\Ahttp_(\d{3})\z/', $error, $m ) ) {
			$status = (int) $m[1];
			if ( $status >= 300 && $status < 400 ) {
				/* translators: %d: HTTP status code. */
				return sprintf( __( 'The receiver answered HTTP %d, which redirects elsewhere. Webhooks do not follow redirects, so use the final address.', 'simple-wp-helpdesk' ), $status );
			}
			/* translators: %d: HTTP status code. */
			return sprintf( __( 'The receiver answered HTTP %d, which is not a success.', 'simple-wp-helpdesk' ), $status );
		}
		if ( 1 === preg_match( '/\Acurl_error_(\d{1,3})\z/', $error, $m ) ) {
			switch ( (int) $m[1] ) {
				case 6:
					return __( 'The host name could not be found.', 'simple-wp-helpdesk' );
				case 7:
					return __( 'Could not connect. The receiver may be down or refusing connections.', 'simple-wp-helpdesk' );
				case 28:
					return __( 'The receiver did not answer in time.', 'simple-wp-helpdesk' );
				case 35:
				case 51:
				case 58:
				case 60:
				case 77:
					return __( 'The secure connection failed. Check the certificate of the receiver.', 'simple-wp-helpdesk' );
			}
			/* translators: %d: network error number. */
			return sprintf( __( 'The connection failed (network error %d).', 'simple-wp-helpdesk' ), (int) $m[1] );
		}

		switch ( $error ) {
			case 'https_required':
				return __( 'The URL must start with https://.', 'simple-wp-helpdesk' );
			case 'blocked_address':
				return __( 'This address is not allowed. Webhooks can only reach public addresses.', 'simple-wp-helpdesk' );
			case 'dns_failure':
				return __( 'The host name could not be found.', 'simple-wp-helpdesk' );
			case 'invalid_url':
				return __( 'The saved web address is not valid. Edit the webhook and enter a full address.', 'simple-wp-helpdesk' );
			case 'pin_unavailable':
				return __( 'This server cannot safely connect to that address, so nothing was sent.', 'simple-wp-helpdesk' );
			case 'redirect_refused':
				return __( 'The receiver redirected the request. Webhooks do not follow redirects, so use the final address.', 'simple-wp-helpdesk' );
			case 'transport_error':
				return __( 'The request failed before the receiver answered.', 'simple-wp-helpdesk' );
			case 'exception':
				return __( 'Another plugin interrupted the request.', 'simple-wp-helpdesk' );
			case 'save_failed':
				return __( 'The test could not be recorded, so it was not sent.', 'simple-wp-helpdesk' );
			case 'unknown_subscription':
			case 'subscription_deleted':
				return __( 'This webhook no longer exists.', 'simple-wp-helpdesk' );
			case 'subscription_unreadable':
			case 'delivery_unreadable':
				return __( 'The database could not be read, so nothing was sent. Try again.', 'simple-wp-helpdesk' );
			case 'paused':
				return __( 'Nothing was sent because the webhook is not active.', 'simple-wp-helpdesk' );
			case 'invalid_delivery':
			case 'invalid_body':
				return __( 'The test event could not be built.', 'simple-wp-helpdesk' );
		}
		return __( 'The test failed for an unknown reason.', 'simple-wp-helpdesk' );
	}

	// ---- Request plumbing --------------------------------------------------

	/**
	 * Nonce and capability gate. Exits on failure.
	 */
	private static function assert_request(): void {
		if ( false === check_ajax_referer( self::NONCE_ACTION, self::NONCE_FIELD, false ) ) {
			self::error( 'swh_webhook_bad_nonce', esc_html__( 'Security check failed.', 'simple-wp-helpdesk' ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			self::error( 'swh_webhook_forbidden', esc_html__( 'You do not have permission to manage webhooks.', 'simple-wp-helpdesk' ), 403 );
		}
	}

	/**
	 * The `id` field, which must name an existing webhook. Exits otherwise.
	 */
	private static function require_existing_id(): string {
		$id = self::read_string( 'id' );
		if ( ! Subscriptions::is_uuid( $id ) ) {
			self::error( 'swh_webhook_id_invalid', __( 'Invalid webhook ID.', 'simple-wp-helpdesk' ), 400, array( 'field' => 'id' ) );
		}
		if ( null === Subscriptions::find( $id, true ) ) {
			self::error( 'swh_webhook_not_found', __( 'This webhook no longer exists.', 'simple-wp-helpdesk' ), 404 );
		}
		return $id;
	}

	/**
	 * A POST field as plain text. '' when missing.
	 */
	private static function read_string( string $key ): string {
		return self::read_optional_string( $key ) ?? '';
	}

	/**
	 * A POST field as plain text. Null when missing.
	 */
	private static function read_optional_string( string $key ): ?string {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in assert_request().
			return null;
		}
		$raw = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! is_string( $raw ) ) {
			self::not_text( $key );
		}
		return trim( sanitize_text_field( $raw ) );
	}

	/**
	 * A POST URL, trimmed and otherwise as sent. Null when missing.
	 *
	 * Not run through a sanitiser, which would drop percent-encoded characters
	 * from the path or query. {@see UrlGuard::check()} is the validation, and
	 * it accepts only forms every parser reads alike.
	 */
	private static function read_optional_url( string $key ): ?string {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in assert_request().
			return null;
		}
		$raw = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by UrlGuard.
		if ( ! is_string( $raw ) ) {
			self::not_text( $key );
		}
		return trim( $raw );
	}

	/**
	 * Reject a field that was sent as an array. Reading it as '' would make `id[]=x` a create and `enabled[]=1` a pause.
	 *
	 * @param string $key POST field name.
	 * @return never
	 */
	private static function not_text( string $key ): void {
		self::error( 'swh_webhook_input_invalid', __( 'The request was not understood.', 'simple-wp-helpdesk' ), 400, array( 'field' => $key ) );
	}

	/**
	 * The `events` list. Null when missing; empty when it is not a list of strings.
	 *
	 * @return list<string>|null
	 */
	private static function read_events(): ?array {
		if ( ! isset( $_POST['events'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in assert_request().
			return null;
		}
		$raw = wp_unslash( $_POST['events'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each entry is checked against the known events.
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$events = array();
		foreach ( $raw as $event ) {
			if ( ! is_string( $event ) ) {
				return array();
			}
			$events[] = trim( $event );
		}
		return $events;
	}

	/**
	 * The `enabled` field. Null when missing.
	 */
	private static function read_enabled(): ?bool {
		$raw = self::read_optional_string( 'enabled' );
		return null === $raw ? null : in_array( strtolower( $raw ), array( '1', 'true', 'on', 'yes' ), true );
	}

	/**
	 * Send an error envelope and exit.
	 *
	 * @param string               $code    Locked error code (`swh_webhook_*`).
	 * @param string               $message Plain text for the admin.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $extra   More fields, such as `field`.
	 * @return never
	 */
	private static function error( string $code, string $message, int $status, array $extra = array() ): void {
		wp_send_json_error(
			array_merge(
				array(
					'code'    => $code,
					'message' => $message,
				),
				$extra
			),
			$status
		);
	}
}
