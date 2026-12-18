<?php
/**
 * Per-ticket access for the "Restrict technicians to assigned tickets" setting.
 *
 * One definition of who is restricted and which tickets they may open, used by
 * every path that lists, counts, searches or opens a ticket for a staff user:
 * the classic ticket screens, the React inbox and drawer (`swh-admin/v1`), the
 * public REST API (`swh/v1`) and anything that asks `current_user_can( 'edit_post', $id )`.
 *
 * The setting only narrows a logged-in technician. Administrators, a site with
 * the setting off, and requests that have no technician as the current user
 * (cron, inbound email, webhooks, the client portal) are never affected.
 *
 * @package Simple_WP_Helpdesk
 * @since   4.2.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the user is a technician who may only see tickets assigned to them.
 *
 * True only when the "Restrict technicians to assigned tickets" setting is on,
 * the user has the `technician` role and does not also have the `administrator`
 * role.
 *
 * @since 4.2.0
 * @param int|null $user_id User ID; null means the current user. 0 or no user is never restricted.
 * @return bool
 */
function swh_is_restricted_to_assigned( ?int $user_id = null ): bool {
	// Setting first: with it off (the default) nothing else is read.
	if ( 'yes' !== swh_get_option( 'routing', 'restrict_to_assigned', 'no' ) ) {
		return false;
	}
	$user_id = null === $user_id ? (int) get_current_user_id() : $user_id;
	if ( $user_id <= 0 ) {
		return false;
	}
	$user = get_userdata( $user_id );
	if ( ! is_object( $user ) ) {
		return false;
	}
	$roles = (array) $user->roles;
	return in_array( 'technician', $roles, true ) && ! in_array( 'administrator', $roles, true );
}

/**
 * Whether the user may open this ticket under the restriction setting.
 *
 * False only for a restricted technician (see swh_is_restricted_to_assigned())
 * and a ticket that is not assigned to them. An ID that is not a ticket is not
 * this function's business and answers true.
 *
 * @since 4.2.0
 * @param int      $ticket_id Ticket post ID.
 * @param int|null $user_id   User ID; null means the current user.
 * @return bool
 */
function swh_user_can_access_ticket( int $ticket_id, ?int $user_id = null ): bool {
	if ( $ticket_id <= 0 || ! swh_is_restricted_to_assigned( $user_id ) ) {
		return true;
	}
	if ( 'helpdesk_ticket' !== get_post_type( $ticket_id ) ) {
		return true;
	}
	$user_id = null === $user_id ? (int) get_current_user_id() : $user_id;
	// Classic "Add New": the technician's own auto-draft is theirs until it is saved and assigned.
	if ( 'auto-draft' === get_post_status( $ticket_id ) && (int) get_post_field( 'post_author', $ticket_id ) === $user_id ) {
		return true;
	}
	return swh_get_int_meta( $ticket_id, '_ticket_assigned_to' ) === $user_id;
}

add_filter( 'map_meta_cap', 'swh_ticket_access_map_meta_cap', 10, 4 );
/**
 * Denies reading, editing and deleting a ticket the restricted technician may not open.
 *
 * Covers the drawer, the bulk actions and every `current_user_can( 'edit_post', $id )`
 * check, including core's comment and REST capability checks that resolve to the ticket.
 *
 * @since 4.2.0
 * @param string[] $caps    Primitive capabilities required.
 * @param string   $cap     Capability being checked.
 * @param int      $user_id User ID.
 * @param mixed[]  $args    Context; the first item is the post ID for the post capabilities.
 * @return string[]
 */
function swh_ticket_access_map_meta_cap( $caps, $cap, $user_id, $args ) {
	if ( ! in_array( $cap, array( 'read_post', 'edit_post', 'delete_post' ), true ) ) {
		return $caps;
	}
	$post_id = is_array( $args ) && isset( $args[0] ) && is_numeric( $args[0] ) ? (int) $args[0] : 0;
	if ( $post_id <= 0 || ! is_numeric( $user_id ) ) {
		return $caps;
	}
	if ( ! swh_user_can_access_ticket( $post_id, (int) $user_id ) ) {
		return array( 'do_not_allow' );
	}
	return $caps;
}

// Priority 99: after swh_ticket_list_query(), which rebuilds the list screen's meta_query.
add_action( 'pre_get_posts', 'swh_ticket_access_restrict_query', 99 );
/**
 * Limits ticket queries to the restricted technician's own tickets.
 *
 * Runs for every query in every context (admin screens, REST, `get_posts()`).
 * Existing meta clauses are kept: they become one group joined to the new
 * clause with AND, whatever relation they used.
 *
 * @since 4.2.0
 * @param WP_Query $query The query being built.
 * @return void
 */
function swh_ticket_access_restrict_query( $query ) {
	if ( ! $query instanceof WP_Query ) {
		return;
	}
	$post_type = $query->get( 'post_type' );
	$is_ticket = is_array( $post_type )
		? in_array( 'helpdesk_ticket', $post_type, true )
		: 'helpdesk_ticket' === $post_type;
	if ( ! $is_ticket || ! swh_is_restricted_to_assigned() ) {
		return;
	}
	if ( $query->get( 'swh_assigned_only' ) ) {
		return; // Already applied to this query object.
	}
	if ( $query->get( 'swh_portal_query' ) ) {
		return; // The client portal's "my tickets" and lookup lists: a client view by email, not staff access.
	}

	$user_id  = (int) get_current_user_id();
	$clause   = array(
		'key'     => '_ticket_assigned_to',
		'value'   => (string) $user_id,
		'compare' => '=',
	);
	$existing = $query->get( 'meta_query' );
	$combined = is_array( $existing ) && ! empty( $existing )
		? array(
			'relation' => 'AND',
			$existing,
			$clause,
		)
		: array( $clause );

	$query->set( 'meta_query', $combined ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The restriction is a meta condition by definition.
	$query->set( 'swh_assigned_only', 1 );
}

add_filter( 'comments_list_table_query_args', 'swh_ticket_access_comment_list_args' );
/**
 * Keeps ticket replies and internal notes out of the classic Comments screen for a restricted technician.
 *
 * The helpdesk comment filter steps aside for `comment_type=helpdesk_reply` and for a ticket's
 * `p=<id>`, and core's list table fills both from the request. Restricted technicians use the
 * inbox for replies, so neither is honoured for them.
 *
 * @since 4.2.0
 * @param array<string,mixed> $args Comment query args built by the list table.
 * @return array<string,mixed>
 */
function swh_ticket_access_comment_list_args( $args ) {
	if ( ! is_array( $args ) || ! swh_is_restricted_to_assigned() ) {
		return $args;
	}
	$args['type']    = '';
	$args['post_id'] = 0;
	return $args;
}

add_filter( 'wp_count_comments', 'swh_ticket_access_count_comments', 10, 2 );
/**
 * Counts comments without ticket replies for a restricted technician (the Comments screen's totals).
 *
 * @since 4.2.0
 * @param mixed $stats   Counts so far (empty when nothing has filtered them).
 * @param int   $post_id Post the counts are for; 0 means the whole site.
 * @return mixed
 */
function swh_ticket_access_count_comments( $stats, $post_id ) {
	if ( (int) $post_id > 0 || ! swh_is_restricted_to_assigned() ) {
		return $stats;
	}
	// The Comments menu bubble asks on every admin page; count once per request.
	static $cached = null;
	if ( null !== $cached ) {
		return $cached;
	}
	global $wpdb;
	$rows  = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT comment_approved, COUNT(*) AS num FROM {$wpdb->comments} WHERE comment_post_ID NOT IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s ) GROUP BY comment_approved",
			'helpdesk_ticket'
		),
		ARRAY_A
	);
	$map   = array(
		'0'            => 'moderated',
		'1'            => 'approved',
		'spam'         => 'spam',
		'trash'        => 'trash',
		'post-trashed' => 'post-trashed',
	);
	$count = array_fill_keys( array_values( $map ), 0 );
	$total = 0;
	foreach ( (array) $rows as $row ) {
		$key = (string) $row['comment_approved'];
		if ( isset( $map[ $key ] ) ) {
			$count[ $map[ $key ] ] = (int) $row['num'];
			if ( ! in_array( $key, array( 'trash', 'post-trashed', 'spam' ), true ) ) {
				$total += (int) $row['num'];
			}
		}
	}
	$count['all'] = $total;
	// As core: total_comments leaves out Trash and comments on trashed posts.
	$count['total_comments'] = $count['moderated'] + $count['approved'] + $count['spam'];
	$cached                  = (object) $count;
	return $cached;
}
