<?php
declare(strict_types=1);

namespace SWH\Rest;

use SWH\Concurrency\HookFailedAfterCommit;
use SWH\Concurrency\TicketTransaction;
use SWH\Concurrency\TicketVersion;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function current_user_can;
use function delete_post_meta;
use function get_comment_meta;
use function get_comments;
use function get_current_user_id;
use function get_post;
use function get_post_meta;
use function get_userdata;
use function register_rest_route;
use function sanitize_key;
use function admin_url;
use function swh_get_int_option;
use function swh_normalize_label;
use function swh_get_secure_ticket_link;
use function swh_get_defaults;
use function swh_get_string_option;
use function swh_handle_multiple_uploads;
use function swh_insert_helpdesk_reply;
use function swh_send_email;
use function swh_bump_version_if_fields_changed;
use function swh_ticket_fields_snapshot;
use function swh_update_ticket_fields;
use function swh_validate_ticket_fields;
use function wp_get_post_terms;
use function wp_get_current_user;
use function wp_set_post_terms;

/**
 * REST controller for the v4.0 ticket drawer endpoints.
 *
 * Provides GET /tickets/{id}, PATCH /tickets/{id}, and
 * POST /tickets/{id}/reply — all with optimistic-concurrency
 * version checks via TicketVersion.
 *
 * @package Simple_WP_Helpdesk
 * @since   4.0.0
 */
class TicketController extends WP_REST_Controller {

	// v4.1.0 (Cliff 1 fix): admin-internal drawer/reply endpoints moved off
	// `swh/v1` so they no longer shadow the public {@see \SWH\Rest\V1\TicketsController}
	// (PR #511, Phase 3). The drawer payload includes admin-only fields
	// (assignee, last_activity, version) and uses a version-checked PATCH
	// shape (`expected_version` + `patch`) that the public V1 controller
	// does not implement.
	public const NAMESPACE = 'swh-admin/v1';
	public const REST_BASE = 'tickets';

	/** {@inheritDoc} */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => array( $this, 'permissions_check' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_item' ),
				'permission_callback' => array( $this, 'permissions_check' ),
				'args'                => array(
					'id'               => array(
						'type'     => 'integer',
						'required' => true,
					),
					'expected_version' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'patch'            => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE . '/(?P<id>\d+)/reply',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_reply' ),
				'permission_callback' => array( $this, 'permissions_check' ),
				'args'                => array(
					'id'               => array(
						'type'     => 'integer',
						'required' => true,
					),
					'expected_version' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'body'             => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'wp_kses_post',
					),
					'internal'         => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'mark_resolved'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Check that the current user can access ticket endpoints.
	 *
	 * Global gate: `edit_posts` (technician minimum).
	 * Per-ticket gate: `edit_post` on the specific post ID when present in the
	 * request. This prevents a technician with `edit_posts` but without access to
	 * a specific post (e.g. restricted-to-assigned mode) from reading or mutating
	 * another user's ticket via the REST drawer endpoints.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool
	 */
	public function permissions_check( WP_REST_Request $request ): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		$raw_id = $request->get_param( 'id' );
		if ( null !== $raw_id && is_numeric( $raw_id ) ) {
			$id = (int) $raw_id;
			if ( $id > 0 && ! current_user_can( 'edit_post', $id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * GET /swh-admin/v1/tickets/{id} — return full drawer payload.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_item( $request ): WP_REST_Response {
		$raw_id = $request->get_param( 'id' );
		$id     = is_numeric( $raw_id ) ? (int) $raw_id : 0;
		$post   = get_post( $id );
		if ( ! $post || 'helpdesk_ticket' !== $post->post_type ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		$orig_attach_raw  = get_post_meta( $id, '_ticket_attachments', true );
		$orig_orig_raw    = get_post_meta( $id, '_swh_attachment_orignames', true );
		$orig_urls        = is_array( $orig_attach_raw ) ? array_values( array_filter( $orig_attach_raw, 'is_string' ) ) : array();
		$orig_names       = is_array( $orig_orig_raw ) ? array_values( $orig_orig_raw ) : array();
		$orig_attachments = array();
		foreach ( $orig_urls as $i => $url ) {
			$proxy_url          = function_exists( 'swh_get_file_proxy_url' ) ? swh_get_file_proxy_url( $url, $id ) : $url;
			$orig_attachments[] = array(
				'url'  => $proxy_url,
				'name' => isset( $orig_names[ $i ] ) && is_string( $orig_names[ $i ] ) ? $orig_names[ $i ] : basename( $url ),
			);
		}

		// v4.1.0 (Cliff 1 follow-up): the React MetaRow's SelectControl options
		// use stable lowercase keys (`open`, `in_progress`, `resolved`, ...)
		// while operators configure capitalized labels. Normalize the wire
		// value to the lowercase key so the controlled <select> finds a
		// matching option after a save round-trip; otherwise React renders
		// `value="Resolved"` against options whose values are lowercase and
		// the browser falls back to the first option, silently reverting
		// the operator's edit in the UI.
		$status_key   = self::label_to_key( $this->meta_string( $id, '_ticket_status' ) );
		$priority_key = self::label_to_key( $this->meta_string( $id, '_ticket_priority' ) );

		return new WP_REST_Response(
			array(
				'id'          => $id,
				'title'       => $post->post_title,
				'body'        => $post->post_content,
				'attachments' => $orig_attachments,
				'version'     => TicketVersion::current( $id ),
				'created'     => $post->post_date_gmt,
				'status'      => $status_key,
				'priority'    => $priority_key,
				'assignee'    => $this->meta_int( $id, '_ticket_assigned_to' ),
				'email'       => $this->meta_string( $id, '_ticket_email' ),
				'unread'      => '1' === $this->meta_string( $id, '_swh_unread' ),
				'meta'        => array( 'tags' => $this->prepare_tags( $id ) ),
				'thread'      => $this->prepare_thread( $id ),
			),
			200
		);
	}

	/**
	 * Convert a configured label (e.g. "In Progress") into the stable
	 * lowercase key the React drawer expects (e.g. "in_progress").
	 *
	 * Empty input passes through unchanged so missing meta does not coerce
	 * to a phantom option key.
	 *
	 * @param string $label Configured label, possibly mixed-case with spaces.
	 * @return string Lowercase key; runs of spaces, hyphens and underscores become one underscore (see swh_normalize_label()).
	 */
	private static function label_to_key( string $label ): string {
		if ( '' === $label ) {
			return $label;
		}
		return swh_normalize_label( $label );
	}

	/**
	 * Take the ticket version in one compare-and-set.
	 *
	 * @param int $id       Ticket post ID.
	 * @param int $expected The version the client read.
	 * @return bool|WP_REST_Response True when taken, false on a stale version, or the 500 response when the database failed (never a conflict).
	 */
	private function claim_version( int $id, int $expected ) {
		try {
			return TicketVersion::claim( $id, $expected );
		} catch ( \RuntimeException $e ) {
			return $this->version_unavailable( __( 'The ticket could not be updated. Please try again.', 'simple-wp-helpdesk' ) );
		}
	}

	/** The 500 for a database failure on the version: never a conflict, so the client does not retry it as a lost race. */
	private function version_unavailable( string $message ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'error'   => 'version_unavailable',
				'message' => $message,
			),
			500
		);
	}

	/**
	 * Compare the ticket version without taking it (a patch that changes nothing).
	 *
	 * @param int $id       Ticket post ID.
	 * @param int $expected The version the client read.
	 * @return bool|WP_REST_Response True when it matches, false when stale, or the 500 response when the database failed (never a conflict).
	 */
	private function check_version( int $id, int $expected ) {
		try {
			return TicketVersion::check( $id, $expected );
		} catch ( \RuntimeException $e ) {
			return $this->version_unavailable( __( 'The ticket could not be read. Please try again.', 'simple-wp-helpdesk' ) );
		}
	}

	/** The 409 for a stale version; `current` is a fresh read. */
	private function version_conflict( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'error'   => 'version_conflict',
				'current' => $this->get_item( $request )->get_data(),
			),
			409
		);
	}

	/**
	 * PATCH /swh-admin/v1/tickets/{id} — update meta with version check.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function update_item( $request ): WP_REST_Response {
		$raw_id           = $request->get_param( 'id' );
		$raw_ev           = $request->get_param( 'expected_version' );
		$raw_patch        = $request->get_param( 'patch' );
		$id               = is_numeric( $raw_id ) ? (int) $raw_id : 0;
		$expected_version = is_numeric( $raw_ev ) ? (int) $raw_ev : 0;
		$patch            = is_array( $raw_patch ) ? $raw_patch : array();

		$post = get_post( $id );
		if ( ! $post || 'helpdesk_ticket' !== $post->post_type ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		// What the write below will touch, decided once: the claim and the write cannot disagree.
		$_field_patch = array();
		if ( isset( $patch['status'] ) && is_string( $patch['status'] ) ) {
			$_field_patch['status'] = $patch['status'];
		}
		if ( isset( $patch['priority'] ) && is_string( $patch['priority'] ) ) {
			$_field_patch['priority'] = sanitize_key( $patch['priority'] );
		}
		if ( array_key_exists( 'assignee', $patch ) ) {
			$_field_patch['assignee'] = is_numeric( $patch['assignee'] ) ? (int) $patch['assignee'] : 0;
		}
		$tags = null;
		if ( isset( $patch['tags'] ) && is_array( $patch['tags'] ) ) {
			$tags = array_map(
				static function ( mixed $t ): string {
					return sanitize_text_field( is_scalar( $t ) ? (string) $t : '' ); },
				$patch['tags']
			);
		}
		// A patch that changes something takes the version in one compare-and-set before any write
		// (#590). One that changes nothing (only mark_read, or nothing) just reads it, as before.
		$changes = ! empty( $_field_patch ) || null !== $tags;
		// A request refused for bad input never moves the version: validate before claiming.
		if ( ! empty( $_field_patch ) && ! empty( swh_validate_ticket_fields( $_field_patch ) ) ) {
			return new WP_REST_Response(
				array(
					'error'   => 'validation_failed',
					'message' => __( 'One of the changes is not allowed, so nothing was saved.', 'simple-wp-helpdesk' ),
				),
				400
			);
		}
		if ( ! $changes ) {
			$taken = $this->check_version( $id, $expected_version );
			if ( $taken instanceof WP_REST_Response ) {
				return $taken;
			}
			if ( ! $taken ) {
				return $this->version_conflict( $request );
			}
			$this->write_patch( $id, $patch, $_field_patch, $tags );
			return $this->get_item( $request );
		}
		// The claim and the writes commit together; run() releases the claim when they are done.
		try {
			$outcome = TicketTransaction::run(
				$id,
				$expected_version,
				function () use ( $id, $patch, $_field_patch, $tags ): void {
					$this->write_patch( $id, $patch, $_field_patch, $tags );
				}
			);
		} catch ( HookFailedAfterCommit $e ) {
			$outcome = $e->outcome(); // The change is stored (and logged): a listener's failure is not the client's (#652).
		} catch ( \RuntimeException $e ) {
			return $this->version_unavailable( __( 'The ticket could not be updated. Please try again.', 'simple-wp-helpdesk' ) );
		}
		if ( ! $outcome['won'] ) {
			return $this->version_conflict( $request );
		}
		return $this->get_item( $request );
	}

	/**
	 * The writes of a drawer PATCH, after the version was taken or compared.
	 *
	 * @param int                 $id           Ticket post ID.
	 * @param array<mixed>        $patch        The raw patch.
	 * @param array<string,mixed> $_field_patch Fields for the helper.
	 * @param string[]|null       $tags         Tags to set, or null.
	 */
	private function write_patch( int $id, array $patch, array $_field_patch, ?array $tags ): void {
		// v4.1.0 Phase 3: status/priority/assignee mutations route through the
		// context-neutral helper. Single mutation choke point for all callers
		// (admin save, internal REST, public REST v1).
		// One bump per request, and only when a stored value really changed (tags included).
		$fields_before = swh_ticket_fields_snapshot( $id );
		$bumps_before  = TicketVersion::bumps_so_far( $id ); // After the claim, right before the write.
		if ( ! empty( $_field_patch ) ) {
			swh_update_ticket_fields(
				$id,
				$_field_patch,
				array(
					'source'   => 'rest_internal',
					'actor_id' => get_current_user_id(),
				)
			);
		}
		if ( $id > 0 && ! empty( $patch['mark_read'] ) ) {
			// Drawer dispatches this after rendering the unread indicator so the
			// operator gets a brief visual cue before the badge clears. No
			// version bump — clearing the read-state is not a content change
			// that other clients need to reconcile against.
			delete_post_meta( $id, '_swh_unread' );
		}
		if ( null !== $tags ) {
			wp_set_post_terms( $id, $tags, 'helpdesk_category', false );
		}
		// swh_set_ticket_status() bumps inside; the helper adds nothing then.
		swh_bump_version_if_fields_changed( $id, $fields_before, $bumps_before );
	}

	/**
	 * POST /swh-admin/v1/tickets/{id}/reply — insert reply with version check.
	 *
	 * The reply goes through `swh_insert_helpdesk_reply()` (invariant #20). With
	 * `mark_resolved` and no body or file, the ticket is resolved without adding
	 * a reply. The controller sends the reply and resolved emails itself.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function create_reply( $request ): WP_REST_Response {
		$raw_id = $request->get_param( 'id' );
		try {
			return $this->send_reply( $request );
		} finally {
			// The claim covers this operation only; a later write in this process bumps again.
			TicketVersion::release( is_numeric( $raw_id ) ? (int) $raw_id : 0 );
		}
	}

	/**
	 * The body of create_reply(), run between the claim and its release.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function send_reply( $request ): WP_REST_Response {
		$raw_id           = $request->get_param( 'id' );
		$raw_ev           = $request->get_param( 'expected_version' );
		$raw_body         = $request->get_param( 'body' );
		$id               = is_numeric( $raw_id ) ? (int) $raw_id : 0;
		$expected_version = is_numeric( $raw_ev ) ? (int) $raw_ev : 0;
		$body             = is_string( $raw_body ) ? $raw_body : '';
		$internal         = (bool) $request->get_param( 'internal' );
		$mark_resolved    = (bool) $request->get_param( 'mark_resolved' );

		$post = get_post( $id );
		if ( ! $post || 'helpdesk_ticket' !== $post->post_type ) {
			return new WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}

		// Refused before anything is uploaded or the version is claimed.
		// Measured as the helper stores it (wp_kses_post can lengthen the text).
		if ( swh_reply_too_long( wp_kses_post( $body ) ) ) {
			return new WP_REST_Response(
				array(
					'error'   => 'reply_too_long',
					'message' => swh_reply_too_long_message(),
				),
				400
			);
		}

		// Upload first so the reply helper stores the files before it fires
		// `swh_ticket_replied`. If the insert fails, this request's uploads
		// are deleted again below, so a failed reply leaves no stray file.
		$attach_urls  = array();
		$attach_names = null;
		$skipped      = 0;
		$file_params  = $request->get_file_params();
		if ( ! empty( $file_params['attachments'] ) && is_array( $file_params['attachments'] ) ) {
			$attach_urls = swh_handle_multiple_uploads( $file_params['attachments'], $attach_names, $skipped );
		}

		$has_reply = '' !== trim( $body ) || ! empty( $attach_urls );
		if ( ! $has_reply && ! $mark_resolved ) {
			return new WP_REST_Response(
				array(
					'error'   => 'empty_reply',
					'message' => __( 'Write a reply or attach a file before sending.', 'simple-wp-helpdesk' ),
				),
				400
			);
		}

		// Taken before the reply is stored: a request that loses (or fails) stores nothing and
		// discards its uploads. The helpers below skip their own bump for a claimed ticket.
		$taken = $this->claim_version( $id, $expected_version );
		if ( true !== $taken ) {
			swh_discard_uploads( $attach_urls );
			return $taken instanceof WP_REST_Response ? $taken : $this->version_conflict( $request );
		}

		$context = array(
			'source'   => 'rest_internal',
			'actor_id' => get_current_user_id(),
		);

		if ( $has_reply ) {
			$current_user = wp_get_current_user();
			$comment_id   = swh_insert_helpdesk_reply(
				$id,
				array(
					'body'             => $body,
					'is_internal_note' => $internal,
					'author_user_id'   => $current_user->ID,
					'author_name'      => $current_user->display_name,
					'author_email'     => $current_user->user_email,
					'attachment_urls'  => $attach_urls,
					'attachment_names' => is_array( $attach_names ) ? $attach_names : array(),
					'dispatch_email'   => false,
				),
				$context
			);
			// Never resolve, email or report success for a reply that was not saved.
			if ( ! $comment_id ) {
				swh_discard_uploads( $attach_urls );
				return new WP_REST_Response(
					array(
						'error'   => 'comment_insert_failed',
						'message' => __( 'The reply could not be saved. Please try again.', 'simple-wp-helpdesk' ),
					),
					500
				);
			}
		}

		$resolved = false;
		if ( $mark_resolved ) {
			$defs     = swh_get_defaults();
			$result   = swh_update_ticket_fields(
				$id,
				array( 'status' => swh_get_string_option( 'swh_resolved_status', is_string( $defs['swh_resolved_status'] ) ? $defs['swh_resolved_status'] : '' ) ),
				$context
			);
			$resolved = $result['ok'];
		}

		// Email dispatch — internal notes never email the client.
		// Mirrors the templates the legacy admin-reply handler uses. If the
		// resolved status was rejected, a saved reply is still public, so the
		// client gets the ordinary reply email and never the resolved one.
		if ( ! $internal && ( $has_reply || $resolved ) ) {
			$client_email = $this->meta_string( $id, '_ticket_email' );
			if ( '' !== $client_email ) {
				$name_meta = $this->meta_string( $id, '_ticket_name' );
				$uid_meta  = $this->meta_string( $id, '_ticket_uid' );
				$title     = is_string( $post->post_title ) ? $post->post_title : '';
				$data      = array(
					'name'           => '' !== $name_meta ? $name_meta : __( 'Client', 'simple-wp-helpdesk' ),
					'email'          => $client_email,
					'ticket_id'      => '' !== $uid_meta ? $uid_meta : 'TKT-' . str_pad( (string) $id, 4, '0', STR_PAD_LEFT ),
					'title'          => $title,
					'status'         => $this->meta_string( $id, '_ticket_status' ),
					'priority'       => $this->meta_string( $id, '_ticket_priority' ),
					'autoclose_days' => swh_get_int_option( 'swh_autoclose_days', 3 ),
					'ticket_url'     => swh_get_secure_ticket_link( $id ),
					'admin_url'      => swh_admin_ticket_url( $id ),
					'message'        => $body,
				);
				if ( $resolved ) {
					swh_send_email( $client_email, 'swh_em_user_resolved_sub', 'swh_em_user_resolved_body', $data, array(), $id );
				} else {
					swh_send_email( $client_email, 'swh_em_user_reply_sub', 'swh_em_user_reply_body', $data, array(), $id );
				}
			}
		}

		if ( $mark_resolved && ! $resolved ) {
			$message = $has_reply
				? __( 'The reply was saved, but the ticket could not be marked resolved. Check the Resolved status in the helpdesk settings.', 'simple-wp-helpdesk' )
				: __( 'The ticket could not be marked resolved. Check the Resolved status in the helpdesk settings.', 'simple-wp-helpdesk' );
			if ( ! $has_reply ) {
				return new WP_REST_Response(
					array(
						'error'   => 'resolve_failed',
						'message' => $message,
					),
					500
				);
			}
			// The reply exists, so the client gets the new ticket (and version) with the
			// resolve failure beside it. Its uploads stay: the saved reply references them.
			$response              = $this->get_item( $request );
			$data                  = $response->get_data();
			$data                  = is_array( $data ) ? $data : array();
			$data['resolve_error'] = array(
				'code'    => 'resolve_failed',
				'message' => $message,
			);
			return new WP_REST_Response( $data, 200 );
		}

		return $this->get_item( $request );
	}

	/**
	 * Get a string post meta value.
	 *
	 * @param int    $id  Post ID.
	 * @param string $key Meta key.
	 * @return string
	 */
	protected function meta_string( int $id, string $key ): string {
		$v = get_post_meta( $id, $key, true );
		return is_string( $v ) ? $v : '';
	}

	/**
	 * Get an integer post meta value.
	 *
	 * @param int    $id  Post ID.
	 * @param string $key Meta key.
	 * @return int
	 */
	protected function meta_int( int $id, string $key ): int {
		$v = get_post_meta( $id, $key, true );
		return is_numeric( $v ) ? (int) $v : 0;
	}

	/**
	 * Return tag names for the ticket.
	 *
	 * @param int $id Post ID.
	 * @return string[]
	 */
	protected function prepare_tags( int $id ): array {
		$terms = wp_get_post_terms( $id, 'helpdesk_category', array( 'fields' => 'names' ) );
		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * Build the thread array from helpdesk_reply comments.
	 *
	 * @param int $id Post ID.
	 * @return array<int,array<string,mixed>>
	 */
	protected function prepare_thread( int $id ): array {
		$comments = get_comments(
			array(
				'post_id' => $id,
				'type'    => 'helpdesk_reply',
				'orderby' => 'comment_date_gmt',
				'order'   => 'ASC',
			)
		);

		$out = array();
		if ( ! is_array( $comments ) ) {
			return $out;
		}

		foreach ( $comments as $c ) {
			if ( ! ( $c instanceof \WP_Comment ) ) {
				continue;
			}
			$author_id   = (int) $c->user_id;
			$author      = $author_id > 0 ? get_userdata( $author_id ) : null;
			$comment_id  = (int) $c->comment_ID;
			$meta_raw    = get_comment_meta( $comment_id, '_is_internal_note', true );
			$is_internal = \swh_is_internal_note_flag( $meta_raw );

			$attach_raw   = get_comment_meta( $comment_id, '_attachments', true );
			$attach_orig  = get_comment_meta( $comment_id, '_swh_reply_orignames', true );
			$attachments  = array();
			$attach_urls  = is_array( $attach_raw ) ? array_values( array_filter( $attach_raw, 'is_string' ) ) : array();
			$attach_names = is_array( $attach_orig ) ? array_values( $attach_orig ) : array();
			foreach ( $attach_urls as $i => $url ) {
				$proxy_url     = function_exists( 'swh_get_file_proxy_url' ) ? swh_get_file_proxy_url( $url, $id ) : $url;
				$attachments[] = array(
					'url'  => $proxy_url,
					'name' => isset( $attach_names[ $i ] ) && is_string( $attach_names[ $i ] ) ? $attach_names[ $i ] : basename( $url ),
				);
			}

			$out[] = array(
				'id'           => $comment_id,
				'author_name'  => $author ? $author->display_name : $c->comment_author,
				'author_email' => $author ? $author->user_email : $c->comment_author_email,
				'is_staff'     => $author_id > 0,
				'is_internal'  => $is_internal,
				'date_gmt'     => $c->comment_date_gmt,
				'content'      => $c->comment_content,
				'attachments'  => $attachments,
			);
		}
		return $out;
	}
}

add_action(
	'rest_api_init',
	static function (): void {
		( new TicketController() )->register_routes();
	}
);
