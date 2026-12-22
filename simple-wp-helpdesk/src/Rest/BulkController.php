<?php
/**
 * REST controller for bulk ticket actions (v4.0.0 #353).
 *
 * Endpoint: POST /swh/v1/bulk-action
 * Capability: edit_posts
 *
 * @package Simple_WP_Helpdesk
 */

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
use function __;
use function current_user_can;
use function get_current_user_id;
use function swh_get_defaults;
use function swh_get_option;
use function swh_update_ticket_fields;
use function swh_validate_ticket_fields;
use function register_rest_route;
use function wp_set_post_terms;

/**
 * REST controller: POST /swh/v1/bulk-action
 *
 * Applies status/assign/priority/tag/close across selected tickets.
 * Per-ticket optimistic concurrency: TicketTransaction::run() takes each ticket's version and writes it in one transaction.
 * Returns { succeeded[], conflicts: [{id, version_now}] }.
 * Cap: 200 tickets per request.
 */
class BulkController extends WP_REST_Controller {

	public const NAMESPACE   = 'swh/v1';
	public const REST_BASE   = 'bulk-action';
	public const MAX_TICKETS = 200;

	/**
	 * Register REST routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/' . self::REST_BASE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk_action' ),
				'permission_callback' => array( $this, 'permissions_check' ),
				'args'                => array(
					'action'      => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'status', 'assign', 'priority', 'tag', 'close' ),
					),
					'params'      => array(
						'type'     => 'object',
						'required' => true,
					),
					'ticket_ids'  => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'integer' ),
					),
					'version_map' => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Check that the current user can perform bulk ticket operations.
	 *
	 * @param WP_REST_Request $request REST request (unused — capability is global).
	 * @return bool
	 */
	public function permissions_check( WP_REST_Request $request ): bool {
		unset( $request );
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Apply a bulk action across selected tickets.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function bulk_action( $request ): WP_REST_Response {
		$raw_action  = $request->get_param( 'action' );
		$action      = is_scalar( $raw_action ) ? (string) $raw_action : '';
		$params      = (array) $request->get_param( 'params' );
		$raw_ids     = (array) $request->get_param( 'ticket_ids' );
		$ticket_ids  = array_map( static fn( $v ) => is_scalar( $v ) ? (int) $v : 0, $raw_ids );
		$version_map = (array) $request->get_param( 'version_map' );

		if ( count( $ticket_ids ) > self::MAX_TICKETS ) {
			return new WP_REST_Response(
				array(
					'error' => 'too_many_tickets',
					'max'   => self::MAX_TICKETS,
				),
				400
			);
		}

		$succeeded = array();
		$conflicts = array();

		foreach ( $ticket_ids as $id ) {
			// Per-ticket authorization: ensure the post exists, is the correct type,
			// and the current user can edit it.
			$post = get_post( $id );
			if ( ! $post || 'helpdesk_ticket' !== $post->post_type ) {
				$conflicts[] = array(
					'id'          => $id,
					'version_now' => 0,
					'error'       => 'not_found',
				);
				continue;
			}
			if ( ! current_user_can( 'edit_post', $id ) ) {
				$conflicts[] = array(
					'id'          => $id,
					'version_now' => 0, // No ticket data for a ticket the caller may not open.
					'error'       => 'forbidden',
				);
				continue;
			}
			// A refused value never moves the version: validate before claiming (like the single-ticket paths).
			$fields = $this->fields_for( $action, $params );
			if ( null !== $fields ) {
				$invalid = swh_validate_ticket_fields( $fields );
				if ( ! empty( $invalid ) ) {
					$conflicts[] = array(
						'id'          => $id,
						'version_now' => TicketVersion::current( $id ),
						'error'       => 'invalid_value',
						'message'     => $this->first_message( $invalid ),
					);
					continue;
				}
			}
			$raw_expected = isset( $version_map[ $id ] ) ? $version_map[ $id ] : 0;
			$expected     = is_scalar( $raw_expected ) ? (int) $raw_expected : 0;
			// One compare-and-set per ticket, committed with its write (#590). run() releases the claim when the
			// ticket is done, also when the write throws, so no claim outlives its ticket.
			$failure = null;
			try {
				$outcome = TicketTransaction::run(
					$id,
					$expected,
					function () use ( $action, $id, $params, &$failure ): void {
						$failure = $this->apply( $action, $id, $params );
					}
				);
			} catch ( HookFailedAfterCommit $e ) {
				$outcome = $e->outcome(); // Stored (and logged): report the ticket as for any won outcome (#652).
			} catch ( \RuntimeException $e ) {
				// Not a stale version: the caller must not retry it as one.
				$conflicts[] = array(
					'id'          => $id,
					'version_now' => TicketVersion::current( $id ),
					'error'       => 'server_error',
					'message'     => __( 'The ticket could not be updated because of a database error. Try again.', 'simple-wp-helpdesk' ),
				);
				continue;
			}
			if ( ! $outcome['won'] ) {
				$conflicts[] = array(
					'id'          => $id,
					'version_now' => TicketVersion::current( $id ),
				);
				continue;
			}
			if ( null !== $failure ) {
				// Refused for this ticket (unknown status/priority/assignee):
				// nothing was stored. Reported like not_found/forbidden.
				$conflicts[] = array(
					'id'          => $id,
					'version_now' => TicketVersion::current( $id ),
					'error'       => 'invalid_value',
					'message'     => $failure,
				);
				continue;
			}
			$succeeded[] = $id;
		}

		return new WP_REST_Response(
			array(
				'succeeded' => $succeeded,
				'conflicts' => $conflicts,
			),
			200
		);
	}

	/**
	 * Apply a single action to a single ticket.
	 *
	 * Status, close, priority and assign go through swh_update_ticket_fields()
	 * (invariant #19) so values are validated against the configured lists and
	 * the lifecycle hooks and resolved-timestamp bookkeeping run.
	 *
	 * @param string  $action Action key.
	 * @param int     $id     Ticket post ID.
	 * @param mixed[] $params Action parameters.
	 * @return string|null Reason the ticket was refused (nothing stored), or null.
	 */
	protected function apply( string $action, int $id, array $params ): ?string {
		$fields = $this->fields_for( $action, $params );
		if ( null !== $fields ) {
			return $this->update_fields( $id, $fields );
		}
		if ( 'tag' === $action ) {
			$raw_tags = isset( $params['tags'] ) && is_array( $params['tags'] ) ? $params['tags'] : array();
			$tags     = array_map( static fn( $v ) => sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ), $raw_tags );
			$append   = ! empty( $params['append'] );
			// bulk_action() claimed the version before this runs, so the change is already counted.
			wp_set_post_terms( $id, $tags, 'helpdesk_category', $append );
		}
		return null;
	}

	/**
	 * The helper fields an action writes, or null when it writes none (tag, unknown action).
	 *
	 * @param string  $action Action key.
	 * @param mixed[] $params Action parameters.
	 * @return array<string,mixed>|null
	 */
	private function fields_for( string $action, array $params ): ?array {
		switch ( $action ) {
			case 'status':
				return array( 'status' => isset( $params['status'] ) && is_string( $params['status'] ) ? $params['status'] : '' );
			case 'close':
				return array( 'status' => $this->closed_status_label() );
			case 'assign':
				$raw_assignee = isset( $params['assignee'] ) ? $params['assignee'] : 0;
				return array( 'assignee' => is_scalar( $raw_assignee ) ? $raw_assignee : 0 );
			case 'priority':
				return array( 'priority' => isset( $params['priority'] ) && is_string( $params['priority'] ) ? $params['priority'] : '' );
		}
		return null;
	}

	/**
	 * First non-empty message of a field-error map.
	 *
	 * @param array<string,string> $errors Field key => reason.
	 */
	private function first_message( array $errors ): string {
		$message = reset( $errors );
		return is_string( $message ) && '' !== $message ? $message : __( 'The ticket could not be updated.', 'simple-wp-helpdesk' );
	}

	/**
	 * Run one field change through swh_update_ticket_fields().
	 *
	 * The version was claimed by bulk_action() before this runs, so nothing
	 * here bumps it (swh_set_ticket_status() skips its bump for a claimed ticket).
	 *
	 * @param int                 $id     Ticket post ID.
	 * @param array<string,mixed> $fields Fields for the helper.
	 * @return string|null First error message, or null on success.
	 */
	private function update_fields( int $id, array $fields ): ?string {
		$result = swh_update_ticket_fields(
			$id,
			$fields,
			array(
				'source'   => 'rest_bulk',
				'actor_id' => get_current_user_id(),
			)
		);
		if ( ! $result['ok'] ) {
			return $this->first_message( $result['errors'] );
		}
		return null;
	}

	/**
	 * The configured closed status label (first one when several are set).
	 *
	 * @return string
	 */
	private function closed_status_label(): string {
		$defs    = swh_get_defaults();
		$default = is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : 'Closed';
		$closed  = swh_get_option( 'general', 'closed_status', $default );
		if ( is_array( $closed ) ) {
			$closed = reset( $closed );
		}
		return is_scalar( $closed ) && '' !== (string) $closed ? (string) $closed : $default;
	}
}

add_action(
	'rest_api_init',
	static function (): void {
		( new BulkController() )->register_routes();
	}
);
