<?php
declare(strict_types=1);

namespace SWH\Rest\V1;

use SWH\Admin\ApiAccessLog;
use SWH\Rest\Bootstrap;
use SWH\Rest\Errors;
use SWH\Rest\RequestState;
use SWH\Rest\V1\Schemas\Reply as ReplySchema;
use WP_Comment;
use WP_Post;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function current_user_can;
use function get_comment;
use function get_comment_meta;
use function get_comments;
use function get_current_user_id;
use function get_post;
use function is_user_logged_in;
use function register_rest_route;
use function swh_insert_helpdesk_reply;
use function swh_insert_helpdesk_reply_last_error;
use function swh_resolve_upload_url;
use function swh_rest_require;
use function swh_user_can_access_ticket;

/**
 * Public REST controller for `swh/v1/tickets/{id}/replies`.
 *
 * Phase 4 of the v4.1.0 plan (#363). Implements list + create over the
 * `helpdesk_reply` comments attached to a `helpdesk_ticket` post, with the
 * locked schema from {@see ReplySchema}. Every route is gated by
 * {@see swh_rest_require()}; insertions route through
 * {@see swh_insert_helpdesk_reply()} (invariant #20, design-document.md).
 *
 * Routes:
 *
 *  - GET  /swh/v1/tickets/{id}/replies — list replies on a ticket.
 *  - POST /swh/v1/tickets/{id}/replies — append a reply (or internal note).
 *  - GET  /swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index} — download
 *    one attachment (#583). Same checks as reading the reply.
 *
 * **Internal-note visibility.** Internal notes carry `_is_internal_note=1`
 * on the comment meta. The `GET` handler hides them from `read`-scope
 * callers (clients) and surfaces them to `write`-scope callers (staff /
 * trusted integrations). Note: today the v4.1.0 surface has only `read`
 * and `write` scopes — there is no separate "client" scope as #363
 * originally described.
 *
 * **Helper-only writes.** The controller never calls `wp_insert_comment`
 * directly. Every insertion goes through {@see swh_insert_helpdesk_reply()}
 * which owns body sanitisation (`wp_kses_post`), attachment validation,
 * `_swh_unread` semantics, the `swh_ticket_replied` lifecycle action, and
 * email dispatch via `swh_send_email()` (invariant #2).
 *
 * @since 4.1.0
 */
final class RepliesController extends WP_REST_Controller {

	public const REST_BASE = 'tickets';

	public function __construct() {
		$this->namespace = Bootstrap::NAMESPACE;
		$this->rest_base = self::REST_BASE;
	}

	/**
	 * Register `/tickets/{id}/replies` routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Bootstrap::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/replies',
			array(
				'args'   => array(
					'id' => array(
						'description' => 'Ticket ID.',
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => swh_rest_require( 'read' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => swh_rest_require( 'write' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			Bootstrap::NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)/replies/(?P<reply_id>\d+)/attachments/(?P<index>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_attachment' ),
					'permission_callback' => swh_rest_require( 'read' ),
					'args'                => array(
						'id'       => array( 'type' => 'integer' ),
						'reply_id' => array( 'type' => 'integer' ),
						'index'    => array( 'type' => 'integer' ),
					),
				),
			)
		);
	}

	/**
	 * Locked item schema — single source of truth via {@see ReplySchema::schema()}.
	 *
	 * @return array<string,mixed>
	 */
	public function get_item_schema(): array {
		if ( null !== $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}
		$this->schema = ReplySchema::schema();
		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * GET /swh/v1/tickets/{id}/replies.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function get_items( $request ) {
		$id_raw = $request->get_param( 'id' );
		$id     = is_numeric( $id_raw ) ? (int) $id_raw : 0;
		$post   = $this->resolve_ticket( $id );
		if ( null === $post ) {
			return Errors::respond( Errors::NOT_FOUND, 404, __( 'Ticket not found.', 'simple-wp-helpdesk' ) );
		}

		$comments = get_comments(
			array(
				'post_id' => $id,
				'type'    => 'helpdesk_reply',
				'orderby' => 'comment_date_gmt',
				'order'   => 'ASC',
			)
		);

		$can_see_internal = $this->caller_has_write_scope( $request );
		$items            = array();
		foreach ( (array) $comments as $c ) {
			if ( ! $c instanceof WP_Comment ) {
				continue;
			}
			if ( ! $can_see_internal ) {
				$flag = self::comment_meta_value( (int) $c->comment_ID, '_is_internal_note' );
				if ( '1' === $flag ) {
					continue;
				}
			}
			$items[] = ReplySchema::from_comment( $c );
		}

		$response = ResponseDecorator::with_rate_limit_headers(
			new WP_REST_Response( $items, 200 ),
			$request
		);
		$this->record_access( $id, 'read', $request );
		return $response;
	}

	/**
	 * GET /swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index} — download one file.
	 *
	 * The caller needs what reading the reply needs: the `read` scope, a ticket they may
	 * open, and, for an internal note, the `write` scope. The reply must be on the ticket and
	 * not in the Trash or marked as spam. Only a file in the plugin's own `swh-helpdesk/`
	 * folder is served, so a Media Library item named in a reply is never exposed here.
	 * Every refusal is the same 404 without a name or path in it.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function get_attachment( $request ): WP_REST_Response|\WP_Error {
		$not_found = static fn() => Errors::respond( Errors::NOT_FOUND, 404, __( 'Attachment not found.', 'simple-wp-helpdesk' ) );

		$id       = is_numeric( $request->get_param( 'id' ) ) ? (int) $request->get_param( 'id' ) : 0;
		$reply_id = is_numeric( $request->get_param( 'reply_id' ) ) ? (int) $request->get_param( 'reply_id' ) : 0;
		$index    = is_numeric( $request->get_param( 'index' ) ) ? (int) $request->get_param( 'index' ) : -1;
		if ( null === $this->resolve_ticket( $id ) || $reply_id <= 0 || $index < 0 ) {
			return $not_found();
		}

		$comment = self::resolve_comment( $reply_id );
		if (
			! $comment instanceof WP_Comment
			|| (int) $comment->comment_post_ID !== $id
			|| 'helpdesk_reply' !== $comment->comment_type
			|| ! in_array( (string) $comment->comment_approved, array( '0', '1' ), true )
		) {
			return $not_found();
		}
		if ( '1' === self::comment_meta_value( $reply_id, '_is_internal_note' ) && ! $this->caller_has_write_scope( $request ) ) {
			return $not_found();
		}

		// A row that retention is purging or has parked may list a deleted file whose name another
		// ticket has taken, so only staff may open its files (same rule as the client token path).
		if ( ! ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) && ( \metadata_exists( 'post', $id, '_swh_retention_retry_after' ) || \metadata_exists( 'comment', $reply_id, '_swh_retention_retry_after' ) ) ) {
			return $not_found();
		}

		$urls = \get_comment_meta( $reply_id, '_attachments', true );
		$url  = is_array( $urls ) ? ( array_values( $urls )[ $index ] ?? null ) : null;
		$file = is_string( $url ) && '' !== $url ? swh_resolve_upload_url( $url ) : null;
		// The folder boundary is checked by swh_resolve_upload_url() (realpath, with a separator).
		if ( null === $file || ! str_starts_with( $file['name'], 'swh-helpdesk/' ) ) {
			return $not_found();
		}
		$size = filesize( $file['path'] );
		if ( false === $size ) {
			return $not_found();
		}

		$type     = \wp_check_filetype( $file['path'] );
		$names    = \get_comment_meta( $reply_id, '_swh_reply_orignames', true );
		$original = is_array( $names ) && isset( $names[ $url ] ) && is_string( $names[ $url ] ) ? $names[ $url ] : '';
		$response = new WP_REST_Response( null, 200 );
		$response->header( 'Content-Type', '' !== (string) $type['type'] ? (string) $type['type'] : 'application/octet-stream' );
		$response->header( 'Content-Disposition', \swh_content_disposition( 'attachment', basename( $file['path'] ), $original ) );
		$response->header( 'Content-Length', (string) $size );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response = ResponseDecorator::with_rate_limit_headers( $response, $request );

		// Send the bytes for this request only; REST would otherwise print the empty body as JSON.
		$path = $file['path'];
		\add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result, $current ) use ( $request, $path ) {
				if ( $current !== $request ) {
					return $served;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
				readfile( $path );
				return true;
			},
			10,
			3
		);
		$this->record_access( $id, 'read', $request );
		return $response;
	}

	/**
	 * POST /swh/v1/tickets/{id}/replies — insert reply via canonical helper.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function create_item( $request ) {
		$id_raw = $request->get_param( 'id' );
		$id     = is_numeric( $id_raw ) ? (int) $id_raw : 0;
		$post   = $this->resolve_ticket( $id );
		if ( null === $post ) {
			return Errors::respond( Errors::NOT_FOUND, 404, __( 'Ticket not found.', 'simple-wp-helpdesk' ) );
		}

		$body_raw       = $request->get_param( 'body' );
		$is_internal    = (bool) $request->get_param( 'is_internal_note' );
		$attachments    = $request->get_param( 'attachments' );
		$attachment_ids = array();
		if ( is_array( $attachments ) ) {
			foreach ( $attachments as $att ) {
				if ( is_numeric( $att ) ) {
					$attachment_ids[] = (int) $att;
				}
			}
		}

		$body = is_string( $body_raw ) ? $body_raw : '';
		if ( '' === trim( $body ) && empty( $attachment_ids ) ) {
			return $this->validation_error( array( 'body' => __( 'A reply body or at least one attachment is required.', 'simple-wp-helpdesk' ) ) );
		}

		// Author resolution — WP user when logged in, API-key label otherwise.
		$author_user_id = is_user_logged_in() ? (int) get_current_user_id() : 0;
		$author_email   = '';
		$author_name    = '';
		if ( 0 === $author_user_id ) {
			$api_key = RequestState::get( $request, 'api_key' );
			if ( is_array( $api_key ) ) {
				$author_name = isset( $api_key['label'] ) && is_string( $api_key['label'] )
					? $api_key['label']
					: ( isset( $api_key['id'] ) && is_string( $api_key['id'] ) ? $api_key['id'] : '' );
			}
		}

		$payload = array(
			'body'             => $body,
			'is_internal_note' => $is_internal,
			'attachments'      => $attachment_ids,
			'author_user_id'   => $author_user_id,
			'author_email'     => $author_email,
			'author_name'      => $author_name,
			'dispatch_email'   => true,
		);

		$comment_id = swh_insert_helpdesk_reply( $id, $payload, $this->context_for( $request ) );
		if ( false === $comment_id || 0 === $comment_id ) {
			$last = swh_insert_helpdesk_reply_last_error();
			// Attachment validation failures are field-level; surface them with
			// data.errors.attachments so callers can pinpoint the bad ID.
			if ( isset( $last['attachments'] ) ) {
				return $this->validation_error( array( 'attachments' => __( 'One or more attachment IDs are invalid.', 'simple-wp-helpdesk' ) ) );
			}
			$messages = array();
			foreach ( $last as $field => $v ) {
				$messages[ (string) $field ] = is_string( $v ) ? $v : __( 'Invalid value.', 'simple-wp-helpdesk' );
			}
			if ( empty( $messages ) ) {
				$messages = array( 'reply' => __( 'Failed to insert reply.', 'simple-wp-helpdesk' ) );
			}
			return $this->validation_error( $messages );
		}

		$comment = self::resolve_comment( (int) $comment_id );
		if ( ! $comment instanceof WP_Comment ) {
			return Errors::respond( Errors::NOT_FOUND, 404, __( 'Reply not found after create.', 'simple-wp-helpdesk' ) );
		}
		$response = ResponseDecorator::with_rate_limit_headers(
			new WP_REST_Response( ReplySchema::from_comment( $comment ), 201 ),
			$request
		);
		$this->record_access( $id, 'write', $request );
		return $response;
	}

	/**
	 * Fire-and-forget audit-log write. No-op when the toggle is off. Called
	 * AFTER the response has been built on every success path of the per-ticket
	 * replies endpoint. Both list-replies and create-reply are
	 * single-ticket-scoped, so both audit.
	 *
	 * @param int             $ticket_id Resolved ticket post id.
	 * @param string          $action    'read' or 'write'.
	 * @param WP_REST_Request $request   Current request (for key attribution + route).
	 */
	private function record_access( int $ticket_id, string $action, WP_REST_Request $request ): void {
		$api_key = RequestState::get( $request, 'api_key' );
		ApiAccessLog::record(
			$ticket_id,
			$action,
			(string) $request->get_route(),
			is_array( $api_key ) ? $api_key : null
		);
	}

	/**
	 * Return true when the caller's authentication grants `write` scope.
	 * Logged-in WP users with `edit_posts` are treated as `write`; API key
	 * callers expose their key's `scope` field via the request stash.
	 */
	private function caller_has_write_scope( WP_REST_Request $request ): bool {
		if ( is_user_logged_in() && current_user_can( 'edit_posts' ) ) {
			return true;
		}
		$api_key = RequestState::get( $request, 'api_key' );
		if ( is_array( $api_key ) && isset( $api_key['scope'] ) && 'write' === $api_key['scope'] ) {
			return true;
		}
		return false;
	}

	/**
	 * Build the context array passed to {@see swh_insert_helpdesk_reply()}.
	 *
	 * @return array<string,mixed>
	 */
	private function context_for( WP_REST_Request $request ): array {
		$context = array(
			'source'   => 'rest_v1',
			'actor_id' => (int) get_current_user_id(),
		);
		$api_key = RequestState::get( $request, 'api_key' );
		if ( is_array( $api_key ) && isset( $api_key['id'] ) && is_string( $api_key['id'] ) ) {
			$context['api_key_id'] = $api_key['id'];
		}
		return $context;
	}

	/**
	 * Resolve a post ID to a `helpdesk_ticket` post or null.
	 *
	 * A ticket the caller may not open (the "restrict technicians to assigned tickets"
	 * setting) answers null too, so it looks exactly like a ticket that does not exist.
	 */
	private function resolve_ticket( int $id ): ?WP_Post {
		if ( $id <= 0 ) {
			return null;
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'helpdesk_ticket' !== $post->post_type ) {
			return null;
		}
		if ( ! swh_user_can_access_ticket( $id ) ) {
			return null;
		}
		return $post;
	}

	/**
	 * Single-value comment meta accessor.
	 *
	 * @param int    $comment_id Comment ID.
	 * @param string $key        Meta key.
	 */
	private static function comment_meta_value( int $comment_id, string $key ): string {
		$v = \get_comment_meta( $comment_id, $key, true );
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * Wrapper around `get_comment()` returning a WP_Comment or null.
	 *
	 * @param int $comment_id Comment ID.
	 */
	private static function resolve_comment( int $comment_id ): ?WP_Comment {
		$c = \get_comment( $comment_id );
		return $c instanceof WP_Comment ? $c : null;
	}

	/**
	 * Build a `swh_rest_validation_failed` error with field-keyed details.
	 *
	 * @param array<string,string> $errors
	 */
	private function validation_error( array $errors ): \WP_Error {
		return new \WP_Error(
			Errors::VALIDATION_FAILED,
			__( 'Validation failed.', 'simple-wp-helpdesk' ),
			array(
				'status' => 400,
				'errors' => $errors,
			)
		);
	}
}

// Register the controller with the v4.1.0 namespace bootstrap. Bootstrap's
// own rest_api_init listener (priority 10) dispatches register_routes() on
// every queued controller.
Bootstrap::register_controller( new RepliesController() );
