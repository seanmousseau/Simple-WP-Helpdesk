<?php
declare(strict_types=1);

namespace SWH\Webhooks;

use SWH\Rest\V1\Schemas\Reply;
use SWH\Rest\V1\Schemas\Ticket;

use function get_comment;
use function get_comment_meta;
use function get_post;

/**
 * The JSON body of a webhook event, and the ticket data inside it.
 *
 * The body is built once, when the event happens, and stored. Every attempt
 * sends those exact bytes, so {@see build()} is deterministic and never returns
 * a partial result: an encoding failure throws.
 *
 * @since 4.2.0
 */
final class Payload {

	/** Body schema version. */
	public const VERSION = '1';

	/** The test event. It is not in {@see Subscriptions::EVENTS} and cannot be subscribed to, but it can be built and signed. */
	public const PING = 'ping';

	/**
	 * Build the body of one event.
	 *
	 * @param string               $event       One of {@see Subscriptions::EVENTS}, or `ping`.
	 * @param string               $delivery_id Delivery UUID.
	 * @param int                  $occurred_at Unix time the event happened. This is the body `timestamp`; the signing time travels in the `X-SWH-Timestamp` header.
	 * @param array<string, mixed> $data        The ticket object, plus `reply` where relevant.
	 * @param array<string, mixed> $changes     Before and after values. Left out of the body when empty.
	 * @throws \InvalidArgumentException With `invalid_event` or `invalid_delivery_id`; \JsonException when the data cannot be encoded.
	 */
	public static function build( string $event, string $delivery_id, int $occurred_at, array $data, array $changes = array() ): string {
		if ( self::PING !== $event && ! in_array( $event, Subscriptions::EVENTS, true ) ) {
			throw new \InvalidArgumentException( 'invalid_event' );
		}
		if ( ! Subscriptions::is_uuid( $delivery_id ) ) {
			throw new \InvalidArgumentException( 'invalid_delivery_id' );
		}

		$body = array(
			'version'     => self::VERSION,
			'event'       => $event,
			'delivery_id' => $delivery_id,
			'timestamp'   => $occurred_at,
			// An empty PHP array would encode as [] where receivers expect an object.
			'data'        => array() === $data ? new \stdClass() : $data,
		);
		if ( array() !== $changes ) {
			$body['changes'] = $changes;
		}

		// wp_json_encode() returns false on failure and cannot throw; the stored body must never be a partial result.
		return json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- See above.
	}

	/**
	 * The same body with another delivery ID, and every other byte unchanged.
	 *
	 * Replaces the text instead of decoding it, because decoding and encoding again
	 * turns `{}` into `[]` and `1.0` into `1`. {@see build()} always writes the ID third,
	 * so the same ID inside ticket text is never touched.
	 *
	 * @param string $body        Body made by {@see build()}.
	 * @param string $delivery_id New delivery UUID.
	 * @return string '' when the body does not start the way build() writes it.
	 */
	public static function with_delivery_id( string $body, string $delivery_id ): string {
		if ( 1 !== preg_match( '/\A\{"version":"[^"]*","event":"[^"]*","delivery_id":"(?=[0-9a-f-]{36}")/', $body, $start ) ) {
			return '';
		}
		return substr_replace( $body, $delivery_id, strlen( $start[0] ), 36 );
	}

	/**
	 * The `data` object for a ticket event: the REST ticket, plus `reply` when a reply is given.
	 *
	 * An internal note can never come out of here. A reply with no flag, or a flag of
	 * '', '0', 0 or false, is public; any other value of `_is_internal_note` is treated as internal.
	 *
	 * @param int $ticket_id  Ticket post ID.
	 * @param int $comment_id Reply comment ID, or 0 for none.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException With `invalid_ticket`, `invalid_reply` or `internal_note`; \RuntimeException with `note_unreadable` when the database could not tell whether the reply is internal.
	 */
	public static function ticket_data( int $ticket_id, int $comment_id = 0 ): array {
		$post = $ticket_id > 0 ? get_post( $ticket_id ) : null;
		if ( ! $post instanceof \WP_Post || 'helpdesk_ticket' !== $post->post_type ) {
			throw new \InvalidArgumentException( 'invalid_ticket' );
		}
		$data = Ticket::from_post( $post );

		if ( 0 === $comment_id ) {
			return $data;
		}

		$comment = $comment_id > 0 ? get_comment( $comment_id ) : null;
		if ( ! $comment instanceof \WP_Comment || 'helpdesk_reply' !== $comment->comment_type || (int) $comment->comment_post_ID !== $ticket_id ) {
			throw new \InvalidArgumentException( 'invalid_reply' );
		}
		if ( self::is_internal( $comment_id ) ) {
			throw new \InvalidArgumentException( 'internal_note' );
		}

		$data['reply'] = Reply::from_comment( $comment );
		return $data;
	}

	/**
	 * Whether a reply is an internal note. When that cannot be read, it throws, so nothing is sent.
	 *
	 * WordPress returns '' for a meta read that failed, the same as for a missing flag, and
	 * then caches that answer. So the database is asked too, with a query that returns a
	 * number whenever it works.
	 *
	 * @param int $comment_id Reply comment ID.
	 * @throws \RuntimeException With `note_unreadable`.
	 */
	public static function is_internal( int $comment_id ): bool {
		global $wpdb;
		if ( ! in_array( get_comment_meta( $comment_id, '_is_internal_note', true ), array( '', '0', 0, false, null ), true ) ) {
			return true;
		}
		$flags = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->commentmeta} WHERE comment_id = %d AND meta_key = '_is_internal_note' AND meta_value NOT IN ( '', '0' )", $comment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_numeric( $flags ) ) {
			throw new \RuntimeException( 'note_unreadable' );
		}
		return (int) $flags > 0;
	}
}
