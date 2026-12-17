<?php
declare(strict_types=1);

namespace SWH\Webhooks;

/**
 * Signs webhook requests and builds their headers.
 *
 * The signature is `sha256=` plus the HMAC-SHA256 of `<timestamp>.<raw body>`,
 * keyed with the subscription secret. The timestamp is the one in the
 * `X-SWH-Timestamp` header, taken when that attempt is signed, not the time the
 * event happened.
 *
 * @since 4.2.0
 */
final class Signer {

	/**
	 * The `X-SWH-Signature` value.
	 *
	 * @param string $body      Exact body bytes that will be sent.
	 * @param string $secret    Subscription secret.
	 * @param int    $timestamp Unix seconds at signing time.
	 * @throws \InvalidArgumentException With `invalid_secret` when the secret is empty.
	 */
	public static function signature( string $body, #[\SensitiveParameter] string $secret, int $timestamp ): string {
		if ( '' === $secret ) {
			throw new \InvalidArgumentException( 'invalid_secret' );
		}
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	/**
	 * The seven request headers, in a fixed order.
	 *
	 * @param string $event           Event name, or `ping`.
	 * @param string $delivery_id     Delivery UUID.
	 * @param string $subscription_id Subscription UUID.
	 * @param string $body            Exact body bytes that will be sent.
	 * @param string $secret          Subscription secret.
	 * @param int    $timestamp       Unix seconds at signing time.
	 * @return array<string, string>
	 * @throws \InvalidArgumentException With `invalid_event`, `invalid_delivery_id`, `invalid_subscription_id` or `invalid_secret`.
	 */
	public static function headers( string $event, string $delivery_id, string $subscription_id, string $body, #[\SensitiveParameter] string $secret, int $timestamp ): array {
		// Checked here as well as at build time: these values go into header lines.
		if ( Payload::PING !== $event && ! in_array( $event, Subscriptions::EVENTS, true ) ) {
			throw new \InvalidArgumentException( 'invalid_event' );
		}
		if ( ! Subscriptions::is_uuid( $delivery_id ) ) {
			throw new \InvalidArgumentException( 'invalid_delivery_id' );
		}
		if ( ! Subscriptions::is_uuid( $subscription_id ) ) {
			throw new \InvalidArgumentException( 'invalid_subscription_id' );
		}

		return array(
			'Content-Type'          => 'application/json',
			'User-Agent'            => 'Simple-WP-Helpdesk/' . ( defined( 'SWH_VERSION' ) ? (string) SWH_VERSION : '0' ),
			'X-SWH-Event'           => $event,
			'X-SWH-Delivery-ID'     => $delivery_id,
			'X-SWH-Subscription-ID' => $subscription_id,
			'X-SWH-Timestamp'       => (string) $timestamp,
			'X-SWH-Signature'       => self::signature( $body, $secret, $timestamp ),
		);
	}
}
