<?php
declare(strict_types=1);

namespace SWH\Rest\V1;

use SWH\Admin\ApiAccessLog;
use SWH\Concurrency\HookFailedAfterCommit;
use SWH\Concurrency\TicketTransaction;
use SWH\Concurrency\TicketVersion;
use SWH\Rest\Bootstrap;
use SWH\Rest\Errors;
use SWH\Rest\RequestState;
use SWH\Rest\V1\Schemas\Ticket as TicketSchema;
use WP_Post;
use WP_Query;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function get_post;
use function get_current_user_id;
use function register_rest_route;
use function sanitize_email;
use function sanitize_text_field;
use function swh_bootstrap_ticket_identity;
use function swh_bump_version_if_fields_changed;
use function swh_validate_ticket_fields;
use function swh_fire_ticket_created;
use function swh_get_defaults;
use function swh_get_string_meta;
use function swh_get_string_option;
use function swh_rest_require;
use function swh_set_ticket_status;
use function swh_ticket_fields_snapshot;
use function swh_user_can_access_ticket;
use function swh_update_ticket_fields;
use function update_post_meta;
use function wp_delete_post;
use function wp_insert_post;
use function wp_kses_post;

/**
 * Public REST controller for `swh/v1/tickets`.
 *
 * Phase 3 of the v4.1.0 plan. Implements CRUD over the helpdesk_ticket CPT
 * with the locked schema from {@see TicketSchema}. Every route is gated by
 * {@see swh_rest_require()}; mutations route through
 * {@see swh_update_ticket_fields()} (invariant #19, design-document.md).
 *
 * Routes:
 *
 *  - GET    /swh/v1/tickets         — list (filters + pagination headers)
 *  - GET    /swh/v1/tickets/{id}    — single ticket / 404
 *  - POST   /swh/v1/tickets         — create (201)
 *  - PATCH  /swh/v1/tickets/{id}    — update (200) / 404
 *
 * @since 4.1.0
 */
final class TicketsController extends WP_REST_Controller {

	/**
	 * Public REST namespace for this controller.
	 *
	 * Mirrors {@see Bootstrap::NAMESPACE} so consumers (and static-analysis tools)
	 * can reference the namespace without traversing the bootstrap. Used by the
	 * cross-class namespace-isolation assertion in
	 * SWH\Tests\Unit\Rest\InboxControllerTest (PR #519 follow-up).
	 */
	public const NAMESPACE = Bootstrap::NAMESPACE;

	public const REST_BASE = 'tickets';

	/** Maximum allowed `per_page` for list requests. */
	private const PER_PAGE_MAX = 100;

	/** Default `per_page` for list requests. */
	private const PER_PAGE_DEFAULT = 20;

	public function __construct() {
		$this->namespace = Bootstrap::NAMESPACE;
		$this->rest_base = self::REST_BASE;
	}

	/**
	 * Register `/tickets` collection + `/tickets/{id}` singular routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			Bootstrap::NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => swh_rest_require( 'read' ),
					'args'                => $this->get_collection_params(),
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
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				'args'   => array(
					'id' => array(
						'description' => 'Ticket ID.',
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => swh_rest_require( 'read' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => swh_rest_require( 'write' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Locked item schema — single source of truth via {@see TicketSchema::schema()}.
	 *
	 * @return array<string,mixed>
	 */
	public function get_item_schema(): array {
		if ( null !== $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}
		$this->schema = TicketSchema::schema();
		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Query parameters for the list collection.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_collection_params(): array {
		return array(
			'status'   => array(
				'description' => 'Filter by one or more status labels.',
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
			),
			'priority' => array(
				'description' => 'Filter by priority label.',
				'type'        => 'string',
			),
			'assignee' => array(
				'description' => 'Filter by assigned user ID.',
				'type'        => 'integer',
			),
			'category' => array(
				'description' => 'Filter by helpdesk_category term ID.',
				'type'        => 'integer',
			),
			'after'    => array(
				'description' => 'Filter to tickets created at or after this ISO-8601 timestamp.',
				'type'        => 'string',
				'format'      => 'date-time',
			),
			'before'   => array(
				'description' => 'Filter to tickets created at or before this ISO-8601 timestamp.',
				'type'        => 'string',
				'format'      => 'date-time',
			),
			'search'   => array(
				'description' => 'Full-text search over subject + body.',
				'type'        => 'string',
			),
			'page'     => array(
				'description' => 'Page of results.',
				'type'        => 'integer',
				'default'     => 1,
				'minimum'     => 1,
			),
			'per_page' => array(
				'description' => 'Maximum items per page (clamped to ' . self::PER_PAGE_MAX . ').',
				'type'        => 'integer',
				'default'     => self::PER_PAGE_DEFAULT,
				'minimum'     => 1,
				'maximum'     => self::PER_PAGE_MAX,
			),
		);
	}

	/**
	 * GET /swh/v1/tickets — paginated list.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ): WP_REST_Response {
		$page_raw = $request->get_param( 'page' );
		$page     = max( 1, is_numeric( $page_raw ) ? (int) $page_raw : 1 );
		$pp_raw   = $request->get_param( 'per_page' );
		$per_page = is_numeric( $pp_raw ) ? (int) $pp_raw : 0;
		if ( $per_page <= 0 ) {
			$per_page = self::PER_PAGE_DEFAULT;
		}
		if ( $per_page > self::PER_PAGE_MAX ) {
			$per_page = self::PER_PAGE_MAX;
		}

		$query_args = array(
			'post_type'      => 'helpdesk_ticket',
			'post_status'    => 'any',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);

		// Status[] filter.
		$status = $request->get_param( 'status' );
		if ( is_array( $status ) && ! empty( $status ) ) {
			$query_args['meta_query'][] = array(
				'key'     => '_ticket_status',
				'value'   => array_values( array_map( 'sanitize_text_field', array_filter( $status, 'is_string' ) ) ),
				'compare' => 'IN',
			);
		}

		// Priority filter.
		$priority = $request->get_param( 'priority' );
		if ( is_string( $priority ) && '' !== $priority ) {
			$query_args['meta_query'][] = array(
				'key'   => '_ticket_priority',
				'value' => sanitize_text_field( $priority ),
			);
		}

		// Assignee filter.
		$assignee = $request->get_param( 'assignee' );
		if ( is_numeric( $assignee ) && (int) $assignee > 0 ) {
			$query_args['meta_query'][] = array(
				'key'   => '_ticket_assigned_to',
				'value' => (int) $assignee,
			);
		}

		// Category filter (term ID).
		$category = $request->get_param( 'category' );
		if ( is_numeric( $category ) && (int) $category > 0 ) {
			$query_args['tax_query'][] = array(
				'taxonomy' => 'helpdesk_category',
				'field'    => 'term_id',
				'terms'    => (int) $category,
			);
		}

		// After/before filters (ISO-8601 timestamps).
		$after      = $request->get_param( 'after' );
		$before     = $request->get_param( 'before' );
		$date_query = array();
		if ( is_string( $after ) && '' !== $after ) {
			$date_query['after']     = $after;
			$date_query['inclusive'] = true;
		}
		if ( is_string( $before ) && '' !== $before ) {
			$date_query['before']    = $before;
			$date_query['inclusive'] = true;
		}
		if ( ! empty( $date_query ) ) {
			$query_args['date_query'] = array( $date_query );
		}

		// Free-text search filter.
		$search = $request->get_param( 'search' );
		if ( is_string( $search ) && '' !== $search ) {
			$query_args['s'] = sanitize_text_field( $search );
		}

		$query = new WP_Query( $query_args );
		$items = array();
		foreach ( (array) $query->posts as $p ) {
			if ( $p instanceof WP_Post ) {
				$items[] = TicketSchema::from_post( $p );
			}
		}

		$total       = (int) $query->found_posts;
		$total_pages = (int) ceil( $total / $per_page );

		$response = new WP_REST_Response( $items, 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $total_pages );
		return ResponseDecorator::with_rate_limit_headers( $response, $request );
	}

	/**
	 * GET /swh/v1/tickets/{id}.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function get_item( $request ) {
		$id_raw = $request->get_param( 'id' );
		$id     = is_numeric( $id_raw ) ? (int) $id_raw : 0;
		$post   = $this->resolve_ticket( $id );
		if ( null === $post ) {
			return Errors::respond( Errors::NOT_FOUND, 404, __( 'Ticket not found.', 'simple-wp-helpdesk' ) );
		}
		$response = ResponseDecorator::with_rate_limit_headers(
			new WP_REST_Response( TicketSchema::from_post( $post ), 200 ),
			$request
		);
		$this->record_access( (int) $post->ID, 'read', $request );
		return $response;
	}

	/**
	 * POST /swh/v1/tickets — create.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function create_item( $request ) {
		$subject = $request->get_param( 'subject' );
		$body    = $request->get_param( 'body' );
		$email   = $request->get_param( 'requester_email' );

		$errors = array();
		if ( ! is_string( $subject ) || '' === trim( $subject ) ) {
			$errors['subject'] = __( 'Subject is required.', 'simple-wp-helpdesk' );
		}
		if ( ! is_string( $email ) || '' === sanitize_email( $email ) ) {
			$errors['requester_email'] = __( 'A valid requester_email is required.', 'simple-wp-helpdesk' );
		}
		if ( ! empty( $errors ) ) {
			return $this->validation_error( $errors );
		}

		$insert_result = wp_insert_post(
			array(
				'post_type'    => 'helpdesk_ticket',
				'post_status'  => 'publish',
				'post_title'   => sanitize_text_field( is_string( $subject ) ? $subject : '' ),
				'post_content' => wp_kses_post( is_string( $body ) ? $body : '' ),
				// Seed the version row, so the first compare-and-set has a row to match.
				'meta_input'   => array( TicketVersion::META_KEY => 1 ),
			),
			true
		);
		if ( is_wp_error( $insert_result ) || ! is_numeric( $insert_result ) || (int) $insert_result <= 0 ) {
			return Errors::respond( Errors::VALIDATION_FAILED, 400, __( 'Failed to create ticket.', 'simple-wp-helpdesk' ) );
		}
		$ticket_id = (int) $insert_result;

		// Identity before the field patch: the patch can send an assignment
		// email whose portal link needs the token. A rollback below deletes
		// the post and with it this meta.
		swh_bootstrap_ticket_identity( $ticket_id );

		// Apply optional fields through the canonical helper. If the field
		// patch fails validation, hard-rollback the inserted post so we
		// never leave an orphan ticket whose status/priority/assignee never
		// got applied — that would surface in the inbox as a half-created
		// ticket the caller never saw a successful 201 for.
		$fields = $this->build_field_patch( $request );
		if ( ! empty( $fields ) ) {
			$result = swh_update_ticket_fields( $ticket_id, $fields, $this->context_for( $request ) );
			if ( ! $result['ok'] ) {
				wp_delete_post( $ticket_id, true );
				return $this->validation_error( $result['errors'] );
			}
		}

		// Seed configured defaults for status/priority when the caller didn't
		// supply them. Without this the post-create response reads back empty
		// strings from `_ticket_status` / `_ticket_priority` until a
		// subsequent admin save fills them in.
		$defs = swh_get_defaults();
		if ( '' === swh_get_string_meta( $ticket_id, '_ticket_status' ) ) {
			$default_status = swh_get_string_option(
				'swh_default_status',
				is_string( $defs['swh_default_status'] ) ? $defs['swh_default_status'] : ''
			);
			if ( '' !== $default_status ) {
				swh_set_ticket_status( $ticket_id, $default_status );
			}
		}
		if ( '' === swh_get_string_meta( $ticket_id, '_ticket_priority' ) ) {
			$default_priority = swh_get_string_option(
				'swh_default_priority',
				is_string( $defs['swh_default_priority'] ) ? $defs['swh_default_priority'] : ''
			);
			if ( '' !== $default_priority ) {
				update_post_meta( $ticket_id, '_ticket_priority', $default_priority );
			}
		}

		$post = get_post( $ticket_id );
		if ( ! $post instanceof WP_Post ) {
			// Defensive — if the post vanished between insert and get_post,
			// surface as not-found rather than 500. No orphan to clean since
			// it's already gone.
			return Errors::respond( Errors::NOT_FOUND, 404, __( 'Ticket not found after create.', 'simple-wp-helpdesk' ) );
		}
		// Defaults are seeded and the post exists, so the event sees a complete ticket.
		swh_fire_ticket_created( $ticket_id );
		$response = ResponseDecorator::with_rate_limit_headers(
			new WP_REST_Response( TicketSchema::from_post( $post ), 201 ),
			$request
		);
		$this->record_access( $ticket_id, 'write', $request );
		return $response;
	}

	/**
	 * PATCH /swh/v1/tickets/{id} — update.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	public function update_item( $request ) {
		$id_raw = $request->get_param( 'id' );
		$id     = is_numeric( $id_raw ) ? (int) $id_raw : 0;
		$post   = $this->resolve_ticket( $id );
		if ( null === $post ) {
			return Errors::respond( Errors::NOT_FOUND, 404, __( 'Ticket not found.', 'simple-wp-helpdesk' ) );
		}

		// Optional optimistic lock. It runs before anything is written, and before the
		// empty-patch shortcut, so a stale client learns it is stale even when it sent no
		// fields. A patch with an invalid value is refused (400) before the version is taken.
		$expected = $this->parse_expected_version( $request );
		if ( $expected instanceof \WP_Error ) {
			return $expected;
		}

		$fields = $this->build_field_patch( $request );
		$result = null; // The helper's answer, once the fields were written.
		if ( null !== $expected && empty( $fields ) ) {
			// Q4: a patch with nothing to change only reads the version; it does not claim it.
			try {
				$current = TicketVersion::check( $id, $expected );
			} catch ( \RuntimeException $e ) {
				// A database error reading the version is not a stale version: never a 409.
				return Errors::respond( Errors::SERVER_ERROR, 500, __( 'The ticket could not be read. Please try again.', 'simple-wp-helpdesk' ) );
			}
			if ( ! $current ) {
				return $this->version_conflict( $id );
			}
		} elseif ( null !== $expected ) {
			// A request refused for bad input never moves the version: validate before claiming.
			$invalid = swh_validate_ticket_fields( $fields );
			if ( ! empty( $invalid ) ) {
				return $this->validation_error( $invalid );
			}
			// One compare-and-set, committed with the field writes (#590, invariant #18): of two requests
			// holding the same version exactly one wins, the other gets the 409 and writes nothing.
			// run() releases the claim when the PATCH is done.
			try {
				$outcome = TicketTransaction::run(
					$id,
					$expected,
					function () use ( $id, $fields, $request, &$result ): void {
						$result = $this->write_fields( $id, $fields, $request );
					}
				);
			} catch ( HookFailedAfterCommit $e ) {
				$outcome = $e->outcome(); // The change is stored (and logged): a listener's failure is not the client's (#652).
			} catch ( \RuntimeException $e ) {
				// A database failure is not a conflict: the client must not retry as if it lost a race.
				return Errors::respond( Errors::SERVER_ERROR, 500, __( 'The ticket could not be updated. Please try again.', 'simple-wp-helpdesk' ) );
			}
			if ( ! $outcome['won'] ) {
				return $this->version_conflict( $id );
			}
		} elseif ( ! empty( $fields ) ) {
			$result = $this->write_fields( $id, $fields, $request ); // Unversioned: the helpers bump on their own.
		}

		if ( empty( $fields ) ) {
			// Nothing to do — return the current ticket. Audit-log this as a
			// `write` attempt: the caller used a write-scope route, even if
			// the patch was empty.
			$response = ResponseDecorator::with_rate_limit_headers(
				new WP_REST_Response( TicketSchema::from_post( $post ), 200 ),
				$request
			);
			$this->record_access( $id, 'write', $request );
			return $response;
		}

		if ( null !== $result && ! $result['ok'] ) {
			return $this->validation_error( $result['errors'] );
		}

		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return Errors::respond( Errors::NOT_FOUND, 404, __( 'Ticket not found after update.', 'simple-wp-helpdesk' ) );
		}
		$response = ResponseDecorator::with_rate_limit_headers(
			new WP_REST_Response( TicketSchema::from_post( $post ), 200 ),
			$request
		);
		$this->record_access( $id, 'write', $request );
		return $response;
	}

	/**
	 * The field writes of a PATCH: the body of the TicketTransaction::run() callback (also the unversioned path).
	 *
	 * @param int                 $id      Ticket post ID.
	 * @param array<string,mixed> $fields  Fields for the helper.
	 * @param WP_REST_Request     $request Request object.
	 * @return array{ok: bool, errors: array<string,string>, applied: array<int,string>} The helper's result.
	 */
	private function write_fields( int $id, array $fields, WP_REST_Request $request ): array {
		$before       = swh_ticket_fields_snapshot( $id );
		$bumps_before = TicketVersion::bumps_so_far( $id ); // After the claim, right before the write.
		$result       = swh_update_ticket_fields( $id, $fields, $this->context_for( $request ) );

		// A stored change must move the version, or a client holding the old one would
		// pass the next check; a request that stored the same values must not. A status
		// change has already bumped inside swh_set_ticket_status(), and a claimed request
		// raised it when it won the claim (the helper then adds nothing). This also covers a
		// partial patch: the helper writes the valid fields before it reports the invalid
		// ones, and an unannounced write would defeat the check.
		swh_bump_version_if_fields_changed( $id, $before, $bumps_before );
		return $result;
	}

	/**
	 * Read the optional `expected_version` body field.
	 *
	 * Deliberately not registered with a type on the route: core would reject a bad
	 * value as `rest_invalid_param` before this runs, outside the locked error envelope.
	 * Accepts a JSON integer, an integral float (`5.0`) or a string of digits; anything
	 * else, and anything below 1 (versions start at 1), is a validation error. A key that
	 * is present with a `null` value is also an error; only a missing key skips the check.
	 *
	 * @return int|null|\WP_Error Version, null when omitted, or the validation error.
	 */
	private function parse_expected_version( WP_REST_Request $request ) {
		// has_param() is true for a key sent as null (JSON body, form or query); get_param() cannot tell.
		if ( ! $request->has_param( 'expected_version' ) ) {
			return null;
		}
		$raw   = $request->get_param( 'expected_version' );
		$value = null;
		if ( is_int( $raw ) ) {
			$value = $raw;
		} elseif ( is_float( $raw ) && floor( $raw ) === $raw && abs( $raw ) < PHP_INT_MAX ) {
			$value = (int) $raw;
		} elseif ( is_string( $raw ) && 1 === preg_match( '/^[0-9]{1,18}$/', $raw ) ) {
			$value = (int) $raw;
		}
		if ( null === $value || $value < 1 ) {
			return $this->validation_error( array( 'expected_version' => __( 'expected_version must be a whole number of 1 or more.', 'simple-wp-helpdesk' ) ) );
		}
		return $value;
	}

	/**
	 * Build the 409 returned when `expected_version` is stale. `data.current_version`
	 * lets the client refetch and retry.
	 */
	private function version_conflict( int $id ): \WP_Error {
		return new \WP_Error(
			Errors::VERSION_CONFLICT,
			__( 'The ticket was changed by someone else. Reload it and try again.', 'simple-wp-helpdesk' ),
			array(
				'status'          => 409,
				'current_version' => TicketVersion::current( $id ),
			)
		);
	}

	/**
	 * Fire-and-forget audit-log write. No-op when the toggle is off. Called
	 * AFTER the response has been built but BEFORE returning it on the success
	 * path of every single-ticket-scoped route. Collection GETs (`get_items`)
	 * deliberately do NOT call this — see Phase 9 contract.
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
	 * Build the helper field patch from a REST request body. Only keys
	 * recognised by {@see swh_update_ticket_fields()} are forwarded.
	 *
	 * @return array<string,mixed>
	 */
	private function build_field_patch( WP_REST_Request $request ): array {
		$fields = array();
		foreach ( array( 'status', 'priority', 'assignee', 'category', 'subject', 'body', 'requester_email', 'requester_name', 'cc_emails' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$fields[ $key ] = $value;
			}
		}
		return $fields;
	}

	/**
	 * Build the context array passed to {@see swh_update_ticket_fields()}.
	 * Phase 9's audit log will consume this — pass the API key entry that
	 * {@see \SWH\Rest\Auth::check_request()} stashed on the request, when
	 * present, so the audit attribution can name the key.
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
	 * Resolve a post ID to a `helpdesk_ticket` post, or return null when not
	 * found or wrong type.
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
	 * Build a `swh_rest_validation_failed` error response with the helper's
	 * field-keyed error array attached as `data.errors`.
	 *
	 * @param array<string,string> $errors
	 */
	private function validation_error( array $errors ): \WP_Error {
		$err = Errors::respond( Errors::VALIDATION_FAILED, 400, __( 'Validation failed.', 'simple-wp-helpdesk' ) );
		// WP_Error stores data array — append fields. The Errors helper stored
		// `status` already; preserve it.
		$data = $err->get_error_data();
		if ( ! is_array( $data ) ) {
			$data = array( 'status' => 400 );
		}
		$data['errors'] = $errors;
		// WP_Error has no setter for data in WP core but supports add_data;
		// the stub used in tests exposes the data array via the constructor —
		// re-create the error with the merged data for portability.
		return new \WP_Error( Errors::VALIDATION_FAILED, $err->get_error_message(), $data );
	}
}

// Register the controller with the v4.1.0 namespace bootstrap. Bootstrap's
// own rest_api_init listener (priority 10) dispatches register_routes() on
// every queued controller.
Bootstrap::register_controller( new TicketsController() );
