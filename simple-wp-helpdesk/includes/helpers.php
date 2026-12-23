<?php
/**
 * Global helpers: defaults, statuses, anti-spam, rate limiting, and ticket link utilities.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the plugin's complete default option values.
 *
 * Result is cached per request via a static variable to avoid repeated calls.
 *
 * @return array<string, mixed> Associative array of option keys to their default values.
 */
function swh_get_defaults() {
	static $defaults = null;
	if ( null === $defaults ) {
		$defaults = array(
			// General.
			'swh_ticket_priorities'          => 'Low, Medium, High',
			'swh_default_priority'           => 'Medium',
			'swh_ticket_statuses'            => 'Open, In Progress, Resolved, Closed',
			'swh_default_status'             => 'Open',
			'swh_resolved_status'            => 'Resolved',
			'swh_closed_status'              => 'Closed',
			'swh_reopened_status'            => 'Open',
			'swh_autoclose_days'             => 3,
			'swh_max_upload_size'            => 5,
			'swh_max_upload_count'           => 5,
			// Assignment & Routing.
			'swh_default_assignee'           => '',
			'swh_fallback_email'             => '',
			'swh_ticket_page_id'             => 0,
			'swh_token_expiration_days'      => 90,
			'swh_restrict_to_assigned'       => 'no',
			'swh_use_violet_theme'           => false,
			// Email Format.
			'swh_email_format'               => 'html',
			'swh_email_logo_url'             => '',
			// Anti-Spam.
			'swh_spam_method'                => 'honeypot',
			'swh_recaptcha_site_key'         => '',
			'swh_recaptcha_secret_key'       => '',
			'swh_recaptcha_type'             => 'v2',
			'swh_recaptcha_project_id'       => '',
			'swh_recaptcha_api_key'          => '',
			'swh_recaptcha_threshold'        => '0.5',
			'swh_turnstile_site_key'         => '',
			'swh_turnstile_secret_key'       => '',
			// Data Retention & Tools.
			'swh_retention_attachments_days' => 0,
			'swh_retention_tickets_days'     => 0,
			'swh_delete_on_uninstall'        => 'no',
			// Email Templates.
			'swh_em_user_new_sub'            => 'Ticket Received: [{ticket_id}] {title}',
			'swh_em_user_new_body'           => "Hi {name},\n\nWe have received your ticket (ID: {ticket_id}).\n\nYou can view your ticket status and reply to our technicians here:\n{ticket_url}",
			'swh_em_user_reply_sub'          => 'New Reply to Ticket [{ticket_id}] {title}',
			'swh_em_user_reply_body'         => "Hi {name},\n\nA technician has replied to your ticket.\n\n{if message}Reply:\n{message}\n\n{endif message}View conversation and reply here:\n{ticket_url}",
			'swh_em_user_status_sub'         => 'Status Updated: [{ticket_id}] {title}',
			'swh_em_user_status_body'        => "Hi {name},\n\nThe status of your ticket has been updated to: {status}\n\nView or reply to your ticket here:\n{ticket_url}",
			'swh_em_user_reply_status_sub'   => 'Ticket Updated: [{ticket_id}] {title}',
			'swh_em_user_reply_status_body'  => "Hi {name},\n\nA technician has replied to your ticket and the status is now: {status}.\n\n{if message}Reply:\n{message}\n\n{endif message}View conversation and reply here:\n{ticket_url}",
			'swh_em_user_resolved_sub'       => 'Ticket Resolved: [{ticket_id}] {title}',
			'swh_em_user_resolved_body'      => "Hi {name},\n\nYour ticket has been marked as resolved by a technician.\n\n{if message}Technician Note:\n{message}\n\n{endif message}{if autoclose_days}Please note: If we do not hear back from you, this ticket will be automatically closed in {autoclose_days} days.\n\n{endif autoclose_days}View or reply to your ticket here:\n{ticket_url}",
			'swh_em_user_reopen_sub'         => 'Ticket Re-Opened: [{ticket_id}] {title}',
			'swh_em_user_reopen_body'        => "Hi {name},\n\nYour ticket has been re-opened.\n\nView or reply to your ticket here:\n{ticket_url}",
			'swh_em_user_autoclose_sub'      => 'Ticket Auto-Closed: [{ticket_id}] {title}',
			'swh_em_user_autoclose_body'     => "Hi {name},\n\nSince we haven't heard from you recently, we have automatically closed your ticket.\n\nIf the problem still exists, you can re-open it by clicking the link below:\n{ticket_url}",
			'swh_em_user_closed_sub'         => 'Ticket Closed: [{ticket_id}] {title}',
			'swh_em_user_closed_body'        => "Hi {name},\n\nYou have successfully closed your ticket.\n\nView your ticket here:\n{ticket_url}",
			'swh_em_admin_new_sub'           => 'New Ticket Submitted: [{ticket_id}] {title}',
			'swh_em_admin_new_body'          => "A new ticket was submitted by {name}.\n\nPriority: {priority}\nTitle: {title}\n\nDescription:\n{message}\n\nView/Edit Ticket in Admin:\n{admin_url}",
			'swh_em_admin_reply_sub'         => 'Client Reply on Ticket [{ticket_id}] {title}',
			'swh_em_admin_reply_body'        => "{name} has replied to their ticket.\n\nReply:\n{message}\n\nView/Edit Ticket in Admin:\n{admin_url}",
			'swh_em_admin_reopen_sub'        => 'Ticket Re-Opened: [{ticket_id}] {title}',
			'swh_em_admin_reopen_body'       => "{name} has re-opened their ticket.\n\n{if message}Reason:\n{message}\n\n{endif message}View/Edit Ticket in Admin:\n{admin_url}",
			'swh_em_admin_closed_sub'        => 'Ticket Closed by Client: [{ticket_id}] {title}',
			'swh_em_admin_closed_body'       => "{name} has marked their ticket as closed.\n\nView/Edit Ticket in Admin:\n{admin_url}",
			'swh_em_assigned_sub'            => '[{ticket_id}] {title} Has Been Assigned to You',
			'swh_em_assigned_body'           => "Hi,\n\nTicket #{ticket_id} — {title} — has been assigned to you.\n\nPriority: {priority}\n\nView/Edit Ticket:\n{admin_url}",
			'swh_msg_success_new'            => 'Your ticket has been submitted successfully! Check your email for a secure link to track your ticket.',
			'swh_msg_success_reply'          => 'Your reply has been added.',
			'swh_msg_success_reopen'         => 'Your ticket has been successfully re-opened. Our team has been notified.',
			'swh_msg_success_closed'         => 'Your ticket has been successfully closed.',
			'swh_msg_err_spam'               => 'Anti-spam verification failed. Please try again.',
			'swh_msg_err_missing'            => 'Please fill in all required fields.',
			'swh_msg_err_invalid'            => 'Invalid or expired ticket link.',
			'swh_msg_err_expired'            => 'This ticket link has expired. Please use the lookup form below to receive a fresh link.',
			'swh_msg_success_lookup'         => 'If we have tickets on file for that email address, links have been sent.',
			// Lookup email template.
			'swh_em_user_lookup_sub'         => 'Your Open Tickets',
			'swh_em_user_lookup_body'        => "Hi,\n\nHere are links to your open helpdesk tickets:\n\n{ticket_links}\n\nIf you did not request this, you can safely ignore this email.",
			// Canned responses (structured array; registered here so factory reset + uninstall clean it up).
			'swh_canned_responses'           => array(),
			// Ticket templates (structured array; pre-configured submission types with pre-filled descriptions).
			'swh_ticket_templates'           => array(),
			// CC / Watchers.
			// (stored as _ticket_cc_emails post meta; no default option needed)
			// SLA.
			'swh_sla_warn_hours'             => '4',
			'swh_sla_breach_hours'           => '8',
			'swh_sla_notify_email'           => '',
			// Auto-assignment rules (JSON array of {category_term_id, assignee_user_id}).
			'swh_assignment_rules'           => array(),
			// Inbound email webhook.
			'swh_inbound_secret'             => '',
			// Email template: SLA breach digest.
			'swh_em_admin_sla_breach_sub'    => 'SLA Breach Alert: {sla_count} overdue ticket(s)',
			'swh_em_admin_sla_breach_body'   => "The following tickets have breached their SLA:\n\n{sla_list}",
			// Email templates: ticket merge notification.
			'swh_em_user_merged_sub'         => 'Your ticket has been merged: [{ticket_id}] {title}',
			'swh_em_user_merged_body'        => "Hi {name},\n\nYour ticket ({ticket_id}) has been merged into ticket {target_ticket_id}.\n\nYou can continue viewing your conversation here:\n{target_ticket_url}",
			// Frontend portal appearance.
			'swh_portal_theme'               => 'auto',
			// Admin theme (v4.0.0): light (default — Violet dark is incomplete),
			// dark (opt-in), auto (follow WP admin color scheme).
			'swh_admin_theme'                => 'light',
			// CSAT (Customer Satisfaction) — widget shown after a client closes a ticket.
			// v4.0.3 #471: previously hardcoded; now operator-configurable.
			'swh_csat_enabled'               => true,
			'swh_csat_prompt'                => 'How was your support experience?',
			'swh_csat_thanks'                => 'Thanks for your feedback!',
			'swh_csat_skip_label'            => 'Skip',
		);
	}
	return $defaults;
}

/**
 * Returns the email templates the "Send Test Email" picker can send.
 *
 * Maps a template slug to its label and the option keys that hold its subject and body.
 * The slug is the only value the test-email handler accepts from the request, and this
 * registry is the whitelist that turns it into option keys.
 *
 * @since 4.2.3
 * @return array<string, array{label: string, subject: string, body: string}> Slug => label and option-key pair.
 */
function swh_get_email_template_registry(): array {
	$labels   = array(
		'user_new'          => __( 'Client: ticket received', 'simple-wp-helpdesk' ),
		'user_reply'        => __( 'Client: new reply', 'simple-wp-helpdesk' ),
		'user_status'       => __( 'Client: status updated', 'simple-wp-helpdesk' ),
		'user_reply_status' => __( 'Client: reply and status updated', 'simple-wp-helpdesk' ),
		'user_resolved'     => __( 'Client: ticket resolved', 'simple-wp-helpdesk' ),
		'user_reopen'       => __( 'Client: ticket re-opened', 'simple-wp-helpdesk' ),
		'user_autoclose'    => __( 'Client: ticket auto-closed', 'simple-wp-helpdesk' ),
		'user_closed'       => __( 'Client: ticket closed', 'simple-wp-helpdesk' ),
		'user_lookup'       => __( 'Client: ticket lookup links', 'simple-wp-helpdesk' ),
		'user_merged'       => __( 'Client: ticket merged', 'simple-wp-helpdesk' ),
		'admin_new'         => __( 'Admin: new ticket', 'simple-wp-helpdesk' ),
		'admin_reply'       => __( 'Admin: client reply', 'simple-wp-helpdesk' ),
		'admin_reopen'      => __( 'Admin: ticket re-opened by client', 'simple-wp-helpdesk' ),
		'admin_closed'      => __( 'Admin: ticket closed by client', 'simple-wp-helpdesk' ),
		'admin_sla_breach'  => __( 'Admin: SLA breach alert', 'simple-wp-helpdesk' ),
		'assigned'          => __( 'Staff: ticket assigned', 'simple-wp-helpdesk' ),
	);
	$registry = array();
	foreach ( $labels as $slug => $label ) {
		$registry[ $slug ] = array(
			'label'   => $label,
			'subject' => 'swh_em_' . $slug . '_sub',
			'body'    => 'swh_em_' . $slug . '_body',
		);
	}
	return $registry;
}

/**
 * Returns the fake ticket data the test email fills a template with.
 *
 * Covers every placeholder any default template uses. All values are sample data
 * (example.com / example.test addresses); nothing is read from a real ticket. The
 * `email` key is left for the caller, which sets it to the recipient.
 *
 * @since 4.2.3
 * @param string $slug Template slug from {@see swh_get_email_template_registry()}.
 * @return array<string, string> Placeholder => sample value; empty for an unknown slug.
 */
function swh_get_email_test_data( string $slug ): array {
	if ( ! isset( swh_get_email_template_registry()[ $slug ] ) ) {
		return array();
	}
	$defs = swh_get_defaults();
	return array(
		'name'              => __( 'Test Client', 'simple-wp-helpdesk' ),
		'email'             => '',
		'ticket_id'         => 'TKT-0001',
		'title'             => __( 'Test Ticket — email configuration check', 'simple-wp-helpdesk' ),
		'status'            => swh_get_string_option( 'swh_default_status', is_string( $defs['swh_default_status'] ) ? $defs['swh_default_status'] : 'Open' ),
		'priority'          => swh_get_string_option( 'swh_default_priority', is_string( $defs['swh_default_priority'] ) ? $defs['swh_default_priority'] : 'Medium' ),
		'message'           => __( 'This is a test message sent from Simple WP Helpdesk settings to verify email delivery.', 'simple-wp-helpdesk' ),
		'ticket_url'        => home_url( '/' ),
		'admin_url'         => admin_url( 'edit.php?post_type=helpdesk_ticket' ),
		'autoclose_days'    => (string) swh_get_int_option( 'swh_autoclose_days', 3 ),
		'ticket_links'      => "https://example.test/support/?ticket=TKT-0001\nhttps://example.test/support/?ticket=TKT-0002",
		'sla_count'         => '2',
		'sla_list'          => "TKT-0001 — Test Ticket one (overdue 3h)\nTKT-0002 — Test Ticket two (overdue 1h)",
		'target_ticket_id'  => 'TKT-0002',
		'target_ticket_url' => home_url( '/' ),
	);
}

/**
 * Read a SWH setting from grouped storage.
 *
 * Reads `swh_settings_<group>` (an array option introduced in v4.0.0 #356)
 * and returns the value for $key, or $default if the group or key is absent.
 *
 * @since 3.7.0
 * @since 4.0.0 Body rewritten to read from `swh_settings_<group>` arrays.
 *              Signature is unchanged — callers are unaffected.
 * @param string $group   One of: 'general', 'email', 'portal', 'notifications',
 *                        'tools', 'routing', 'integrations'.
 * @param string $key     Setting key within the group, WITHOUT the 'swh_' prefix
 *                        (e.g. 'assignment_rules' → stored as key in swh_settings_routing).
 * @param mixed  $default Returned when the group or key is absent.
 * @return mixed
 */
function swh_get_option( string $group, string $key, $default = null ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Signature locked for v4.0 #356; $default name preserved to match WP core `get_option()`.
	$bag = get_option( 'swh_settings_' . $group, array() );
	return is_array( $bag ) && array_key_exists( $key, $bag )
		? $bag[ $key ]
		: $default;
}

/**
 * Write a SWH setting to grouped storage.
 *
 * Reads the `swh_settings_<group>` array, updates $key, and writes it back.
 * Do NOT add caching here — WordPress's options API already caches per-request.
 *
 * @since 4.0.0
 * @param string $group One of: 'general', 'email', 'portal', 'notifications',
 *                      'tools', 'routing', 'integrations'.
 * @param string $key   Setting key within the group.
 * @param mixed  $value New value.
 * @return bool True on success, false on failure (mirrors update_option()).
 */
function swh_set_option( string $group, string $key, $value ): bool {
	$bag = get_option( 'swh_settings_' . $group, array() );
	if ( ! is_array( $bag ) ) {
		$bag = array();
	}
	$bag[ $key ] = $value;
	$result      = (bool) update_option( 'swh_settings_' . $group, $bag );

	// Back-compat: mirror the write to the legacy flat key for any key that
	// has an entry in the migration MAP. Keeps `get_option('swh_xxx')` and
	// `swh_get_string_option('swh_xxx')` etc. returning current values, even
	// though grouped storage is the source of truth.
	$flat_key = 'swh_' . $key;
	if ( class_exists( '\\SWH\\Settings\\Migration' )
		&& null !== \SWH\Settings\Migration::group_for( $flat_key ) ) {
		update_option( $flat_key, $value );
	}

	return $result;
}

/**
 * Filter a @wordpress/scripts asset-manifest dependency list to only handles
 * that exist in the current WordPress version.
 *
 * `@wordpress/scripts` may emit dependencies that don't exist on older WP
 * floors (e.g. `react-jsx-runtime` was introduced in WP 6.6). When wp_enqueue_script
 * is called with any unregistered dep, WP silently skips the enqueue. This helper
 * strips unknown handles so the script still loads on older WP versions.
 *
 * @since 4.0.0
 * @param array<mixed> $deps Raw dependency list from the asset manifest.
 * @return list<non-empty-string> Filtered to only registered handles.
 */
function swh_filter_known_script_deps( array $deps ): array {
	$out = array();
	foreach ( $deps as $handle ) {
		if ( ! is_string( $handle ) || '' === $handle ) {
			continue;
		}
		if ( function_exists( 'wp_script_is' ) && wp_script_is( $handle, 'registered' ) ) {
			$out[] = $handle;
		}
	}
	return $out;
}

/**
 * Polyfill `window.ReactJSXRuntime` on WP < 6.6 by registering a fake
 * `react-jsx-runtime` script handle that depends on `wp-element` and
 * attaches the polyfill as an inline script.
 *
 * @wordpress/scripts compiles JSX to react-jsx-runtime imports that webpack
 * externalizes to `window.ReactJSXRuntime`. WP 6.6 ships a native handle;
 * earlier WP versions do not. Registering our own under the same handle
 * makes wp_enqueue_script work consistently across WP versions: the
 * dependency resolves, the inline polyfill runs after wp-element loads,
 * and the bundle finds window.ReactJSXRuntime when it executes.
 *
 * @since 4.0.0
 */
function swh_jsx_runtime_polyfill_register(): void {
	if ( ! function_exists( 'wp_register_script' ) ) {
		return;
	}
	if ( wp_script_is( 'react-jsx-runtime', 'registered' ) ) {
		return; // WP 6.6+ — native runtime present.
	}
	// `false` src — WP's documented virtual handle: it holds inline scripts and
	// propagates the wp-element dep without loading a file.
	wp_register_script( 'react-jsx-runtime', false, array( 'wp-element' ), SWH_VERSION, true );
	$polyfill = <<<'JS'
( function () {
    if ( window.ReactJSXRuntime || ! ( window.wp && window.wp.element ) ) return;
    var createElement = window.wp.element.createElement;
    var Fragment = window.wp.element.Fragment;
    function jsx( type, props, key ) {
        var rest = {};
        for ( var k in props ) if ( k !== 'children' ) rest[ k ] = props[ k ];
        if ( typeof key !== 'undefined' ) rest.key = key;
        var children = props.children;
        if ( children === undefined || children === null ) return createElement( type, rest );
        if ( Array.isArray( children ) ) return createElement.apply( null, [ type, rest ].concat( children ) );
        return createElement( type, rest, children );
    }
    window.ReactJSXRuntime = { jsx: jsx, jsxs: jsx, jsxDEV: jsx, Fragment: Fragment };
} )();
JS;
	wp_add_inline_script( 'react-jsx-runtime', $polyfill );
}
add_action( 'init', 'swh_jsx_runtime_polyfill_register', 1 );
add_action( 'admin_init', 'swh_jsx_runtime_polyfill_register', 1 );

/**
 * Fires a ticket lifecycle action: at once, or after the commit of a versioned write.
 *
 * Inside `TicketTransaction::run()` for this ticket the action is queued and runs after the whole change is stored, in
 * the order it was raised, so a listener sees every field of the write. A listener that throws stops the replay and the
 * exception propagates (the data is committed). A rolled-back write fires nothing. Outside a versioned write this is
 * `do_action( $tag, $ticket_id, ...$args )`.
 *
 * @since 4.2.3
 * @no-named-arguments
 * @param non-empty-string $tag       Action name.
 * @param int              $ticket_id Ticket post ID (the first argument of the action).
 * @param mixed            ...$args   The other arguments of the action.
 * @return void
 */
function swh_do_ticket_action( string $tag, int $ticket_id, mixed ...$args ): void {
	if ( \SWH\Concurrency\TicketTransaction::deferring( $ticket_id ) ) {
		\SWH\Concurrency\TicketTransaction::defer( $tag, array_merge( array( $ticket_id ), $args ) );
		return;
	}
	do_action( $tag, $ticket_id, ...$args );
}

/**
 * Updates a ticket's status meta and fires the appropriate lifecycle actions.
 *
 * Wraps `update_post_meta( $ticket_id, '_ticket_status', $new_status )` and
 * dispatches the v3.7.0 status-transition actions:
 *
 * - `swh_ticket_status_changed` — fires on any transition.
 * - `swh_ticket_closed`         — fires on a non-closed → closed transition.
 * - `swh_ticket_reopened`       — fires on a closed → non-closed transition.
 *
 * Does nothing when `$new_status` matches the existing value. Initial-create
 * sites (no prior `_ticket_status` meta) should call `update_post_meta()`
 * directly so the `swh_ticket_created` action remains the single source of
 * truth for ticket creation.
 *
 * @since 3.7.0
 * @param int    $ticket_id  Ticket post ID.
 * @param string $new_status New status label.
 * @return void
 */
function swh_set_ticket_status( int $ticket_id, string $new_status ): void {
	$old_status = swh_get_string_meta( $ticket_id, '_ticket_status' );
	if ( $old_status === $new_status ) {
		return;
	}
	$closed_statuses = swh_closed_statuses();

	$was_closed = in_array( $old_status, $closed_statuses, true );
	$is_closed  = in_array( $new_status, $closed_statuses, true );
	$reopens    = $ticket_id > 0 && '' !== $old_status && $was_closed && ! $is_closed;
	$locked     = false;
	if ( $reopens ) {
		// The rating belongs to one closure. The lock is taken before the status write, so that a rating cannot
		// hold it while it waits for this write's row locks. It is held until the reopen is committed, so a
		// rating sent meanwhile waits and then sees the ticket open (swh_record_csat()).
		$locked = swh_csat_lock( $ticket_id, 5 );
		if ( ! $locked ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; ID only.
			error_log( sprintf( 'SWH CSAT: could not take the rating lock while reopening ticket %d.', $ticket_id ) );
		}
	}

	try {
		update_post_meta( $ticket_id, '_ticket_status', $new_status );
		update_post_meta( $ticket_id, '_swh_last_activity_at', time() );
		// A request that claimed the version has already raised it once.
		if ( ! \SWH\Concurrency\TicketVersion::claimed( $ticket_id ) ) {
			\SWH\Concurrency\TicketVersion::bump( $ticket_id );
		}
		if ( $reopens ) {
			delete_post_meta( $ticket_id, '_ticket_csat' );
		}
	} finally {
		if ( $reopens ) {
			\SWH\Concurrency\TicketTransaction::on_end(
				$ticket_id,
				static function () use ( $ticket_id, $closed_statuses, $locked ): void {
					// A transaction's snapshot can hide a rating stored just before the lock was taken, so the
					// delete above may have missed it. Look again after COMMIT; after a rollback the ticket is
					// still closed and keeps its rating.
					wp_cache_delete( $ticket_id, 'post_meta' );
					if ( ! in_array( swh_get_string_meta( $ticket_id, '_ticket_status' ), $closed_statuses, true ) ) {
						delete_post_meta( $ticket_id, '_ticket_csat' );
					}
					if ( $locked ) {
						swh_csat_unlock( $ticket_id );
					}
				}
			);
		}
	}

	// Skip the change action when no prior status existed (initial create).
	if ( '' === $old_status ) {
		return;
	}

	/**
	 * Fires when a ticket's status changes.
	 *
	 * @since 3.7.0
	 * @param int    $ticket_id  Ticket post ID.
	 * @param string $old_status Previous status label.
	 * @param string $new_status New status label.
	 */
	swh_do_ticket_action( 'swh_ticket_status_changed', $ticket_id, $old_status, $new_status );

	if ( ! $was_closed && $is_closed ) {
		/**
		 * Fires when a ticket transitions from a non-closed status to a closed status.
		 *
		 * @since 3.7.0
		 * @param int    $ticket_id       Ticket post ID.
		 * @param string $previous_status Status the ticket transitioned from.
		 */
		swh_do_ticket_action( 'swh_ticket_closed', $ticket_id, $old_status );
	} elseif ( $was_closed && ! $is_closed ) {
		/**
		 * Fires when a ticket transitions from a closed status to a non-closed status.
		 *
		 * @since 3.7.0
		 * @param int    $ticket_id       Ticket post ID.
		 * @param string $previous_status Status the ticket transitioned from.
		 */
		swh_do_ticket_action( 'swh_ticket_reopened', $ticket_id, $old_status );
	}
}

/**
 * Tells whether a stored `_is_internal_note` value marks a note as staff-only.
 *
 * One rule for every client-facing reader, the same as swh_client_visible_reply_sql(): only
 * '', '0' (and 0, false, null) mean public; any other value, a list included, is internal.
 *
 * @since 4.2.3
 * @param mixed $value Value of the `_is_internal_note` comment meta.
 * @return bool True when the note must not be shown to a client.
 */
function swh_is_internal_note_flag( $value ): bool {
	if ( null === $value || is_scalar( $value ) ) {
		return ! in_array( (string) $value, array( '', '0' ), true );
	}
	return true;
}

/**
 * Stores the staff-only flag on a freshly inserted internal note.
 *
 * Every consumer treats a comment without `_is_internal_note` as public, so a note
 * whose flag was not stored must not survive: it is deleted and the caller stops
 * before any hook, webhook, email or version bump can see it.
 *
 * @since 4.2.0
 *
 * @param int $comment_id Comment ID returned by `wp_insert_comment()`.
 * @return bool True when the flag is stored; false when the note was deleted.
 */
function swh_store_internal_note_flag( int $comment_id ): bool {
	if ( false !== update_comment_meta( $comment_id, '_is_internal_note', '1' ) ) {
		return true;
	}
	if ( ! wp_delete_comment( $comment_id, true ) ) {
		// Neither marked nor deleted: the note may be shown as public. Log the ID only, never the text.
		error_log( sprintf( 'Simple WP Helpdesk: internal note %d could not be marked or deleted and may be visible to the requester.', $comment_id ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A rare data-integrity failure that must reach the site owner.
	}
	return false;
}

/**
 * Fires `swh_ticket_replied` after a helpdesk reply comment is inserted.
 *
 * Centralises the staff-detection logic: an author is treated as a staff
 * reply when the comment user has the `edit_post` capability on the ticket.
 * System-generated comments (cron auto-close, retention notes, merge
 * breadcrumbs, portal client replies) report `false`.
 *
 * @since 3.7.0
 * @param int            $ticket_id  Ticket post ID.
 * @param int|false|null $comment_id Comment ID returned by `wp_insert_comment()`.
 *                                   A falsy value (0, false, or null) short-circuits the action.
 * @param int            $author_id  User ID of the comment author. Use 0 for
 *                                   system-generated comments or guests.
 * @return void
 */
function swh_fire_ticket_replied( int $ticket_id, $comment_id, int $author_id = 0 ): void {
	if ( ! $comment_id ) {
		return;
	}
	$is_staff_reply = false;
	if ( $author_id > 0 ) {
		$is_staff_reply = (bool) user_can( $author_id, 'edit_post', $ticket_id );
	}
	/**
	 * Fires after a reply comment is inserted on a ticket.
	 *
	 * @since 3.7.0
	 * @param int  $ticket_id      Ticket post ID.
	 * @param int  $comment_id     The inserted comment ID.
	 * @param bool $is_staff_reply True when the comment author has the
	 *                             `edit_post` capability on the ticket
	 *                             (admins, technicians); false for client
	 *                             replies and system-generated comments.
	 */
	do_action( 'swh_ticket_replied', $ticket_id, (int) $comment_id, $is_staff_reply );
}

/**
 * Returns all plugin option keys managed by defaults (excludes swh_db_version).
 *
 * @return string[] List of option key names.
 */
function swh_get_all_option_keys() {
	// swh_db_version is managed separately and excluded from bulk operations.
	return array_keys( swh_get_defaults() );
}

/**
 * Normalizes a status or priority label for comparison.
 *
 * Lower case (multibyte aware, so `Открыт`, `Élevée` and `Überfällig` work), and every
 * run of spaces, hyphens and underscores becomes one underscore. The inbox JavaScript
 * builds the same key (`toLowerCase()`, `ς` to `σ`, and `/[\s_-]+/g`). Text that is not valid UTF-8
 * gives an empty string, which matches nothing.
 *
 * @since 4.2.0
 * @param string $label Label, key or token.
 * @return string Normalized form, or '' when empty or not valid UTF-8.
 */
function swh_normalize_label( string $label ): string {
	if ( '' === $label || 1 !== preg_match( '//u', $label ) ) {
		return '';
	}
	// Without mbstring only ASCII capitals are lowered; the rest must then match exactly.
	$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
	// Greek final sigma: PHP versions and cases differ on ς against σ, so fold it (not MB_CASE_FOLD: that maps ß to ss).
	$lower      = str_replace( 'ς', 'σ', $lower );
	$normalized = preg_replace( '/[\s_-]+/u', '_', $lower );
	return is_string( $normalized ) ? $normalized : '';
}

/**
 * Finds the configured label a status or priority value stands for.
 *
 * An exact label always wins. Otherwise exactly one label must have the same
 * normalized form (see swh_normalize_label()); two labels that normalize alike
 * make the value ambiguous and nothing matches.
 *
 * @since 4.2.0
 * @param string   $value  Label or token from a client.
 * @param string[] $labels Configured labels.
 * @return string The configured label, or '' when none or more than one matches.
 */
function swh_resolve_label( string $value, array $labels ): string {
	if ( '' === $value ) {
		return '';
	}
	$labels = array_values( array_filter( $labels, static fn( $label ): bool => is_string( $label ) && '' !== $label ) );
	if ( in_array( $value, $labels, true ) ) {
		return $value;
	}
	$wanted = swh_normalize_label( $value );
	if ( '' === $wanted ) {
		return '';
	}
	$matches = array_values( array_unique( array_filter( $labels, static fn( string $label ): bool => swh_normalize_label( $label ) === $wanted ) ) );
	return 1 === count( $matches ) ? $matches[0] : '';
}

/**
 * Returns the configured list of ticket statuses.
 *
 * @return string[] Trimmed status label strings.
 */
function swh_get_statuses() {
	$defs             = swh_get_defaults();
	$default_statuses = is_string( $defs['swh_ticket_statuses'] ) ? $defs['swh_ticket_statuses'] : '';
	$statuses         = array_map( 'trim', explode( ',', swh_get_string_option( 'swh_ticket_statuses', $default_statuses ) ) );
	/**
	 * Filters the list of available ticket statuses.
	 *
	 * @deprecated 4.0 Retained for back-compat through SWH 4.x (earliest removal: SWH 5.0).
	 * @since 2.1.0
	 * @param string[] $statuses Array of status label strings.
	 */
	return swh_apply_deprecated_filter(
		'swh_ticket_statuses',
		array( $statuses ),
		'4.0',
		'',
		'Filter is retained for back-compat through SWH 4.x (earliest removal: SWH 5.0); no direct replacement yet.'
	);
}

/**
 * Returns the status labels that close a ticket.
 *
 * The one place that decides "closed": the grouped setting, else the flat option, else `Closed`.
 *
 * @since 4.3.0
 * @return list<string> Empty when the stored setting is blank.
 */
function swh_closed_statuses(): array {
	$defs    = swh_get_defaults();
	$default = is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : 'Closed';
	$closed  = swh_get_option( 'general', 'closed_status' );
	$closed  = null === $closed ? swh_get_string_option( 'swh_closed_status', $default ) : $closed;
	$closed  = is_array( $closed ) ? $closed : array( is_scalar( $closed ) ? $closed : 'Closed' );
	$labels  = array();
	foreach ( $closed as $label ) {
		if ( is_scalar( $label ) && '' !== (string) $label ) {
			$labels[] = (string) $label;
		}
	}
	return $labels;
}

/**
 * Returns the configured resolved status label.
 *
 * Looked up like the closed one: grouped setting, else flat option, else `Resolved`.
 * An empty string means no resolved status is set.
 *
 * @since 4.3.0
 * @return string
 */
function swh_resolved_status(): string {
	$defs     = swh_get_defaults();
	$default  = is_string( $defs['swh_resolved_status'] ) ? $defs['swh_resolved_status'] : 'Resolved';
	$resolved = swh_get_option( 'general', 'resolved_status' );
	$resolved = null === $resolved ? swh_get_string_option( 'swh_resolved_status', $default ) : $resolved;
	return is_scalar( $resolved ) ? (string) $resolved : '';
}

/**
 * Returns the status labels of finished work: the resolved status and the closed ones.
 *
 * @since 4.3.0
 * @return list<string>
 */
function swh_done_statuses(): array {
	$resolved = swh_resolved_status();
	$done     = swh_closed_statuses();
	if ( '' !== $resolved ) {
		array_unshift( $done, $resolved );
	}
	return array_values( array_unique( $done ) );
}

/**
 * Returns the configured statuses of open tickets: every one that is neither resolved nor closed.
 *
 * The inbox views list these; the Reports "Open" KPI excludes the same swh_done_statuses().
 *
 * @since 4.3.0
 * @return list<string>
 */
function swh_open_statuses(): array {
	$done = array_map( 'swh_normalize_label', swh_done_statuses() ); // As the rating clean-up compares them.
	$open = array();
	// The cast guards against a `swh_ticket_statuses` filter that returns no array.
	foreach ( (array) swh_get_statuses() as $label ) {
		if ( is_string( $label ) && '' !== $label && ! in_array( swh_normalize_label( $label ), $done, true ) ) {
			$open[] = $label;
		}
	}
	return array_values( array_unique( $open ) );
}

/**
 * Returns the configured list of ticket priorities.
 *
 * @return string[] Trimmed priority label strings.
 */
function swh_get_priorities() {
	$defs               = swh_get_defaults();
	$default_priorities = is_string( $defs['swh_ticket_priorities'] ) ? $defs['swh_ticket_priorities'] : '';
	$priorities         = array_map( 'trim', explode( ',', swh_get_string_option( 'swh_ticket_priorities', $default_priorities ) ) );
	/**
	 * Filters the list of available ticket priorities.
	 *
	 * @deprecated 4.0 Retained for back-compat through SWH 4.x (earliest removal: SWH 5.0).
	 * @since 2.1.0
	 * @param string[] $priorities Array of priority label strings.
	 */
	return swh_apply_deprecated_filter(
		'swh_ticket_priorities',
		array( $priorities ),
		'4.0',
		'',
		'Filter is retained for back-compat through SWH 4.x (earliest removal: SWH 5.0); no direct replacement yet.'
	);
}

/**
 * Builds a secure client portal URL for a ticket using its token.
 *
 * Uses the configured helpdesk page ID if set; falls back to the stored _ticket_url meta.
 * Returns false if the ticket has no token or no base URL is available.
 *
 * @param int $ticket_id The ticket post ID.
 * @return string|false The full portal URL with token, or false on failure.
 */
function swh_get_secure_ticket_link( $ticket_id ) {
	$token = get_post_meta( $ticket_id, '_ticket_token', true );
	if ( ! $token ) {
		return false;
	}
	$page_id  = swh_get_int_option( 'swh_ticket_page_id', 0 );
	$base_url = $page_id ? get_permalink( $page_id ) : swh_get_string_meta( $ticket_id, '_ticket_url' );
	if ( ! $base_url ) {
		return false;
	}
	return add_query_arg(
		array(
			'swh_ticket' => $ticket_id,
			'token'      => $token,
		),
		$base_url
	);
}

/**
 * Checks whether a ticket's portal token has exceeded its configured TTL.
 *
 * Tickets created before v1.9.0 (without _ticket_token_created) are grandfathered
 * and never considered expired. A TTL of 0 also disables expiration.
 *
 * @param int $ticket_id The ticket post ID.
 * @return bool True if the token is expired, false otherwise.
 */
function swh_is_token_expired( $ticket_id ) {
	$days = swh_get_int_option( 'swh_token_expiration_days', 90 );
	if ( 0 === $days ) {
		return false;
	}
	$created = swh_get_int_meta( $ticket_id, '_ticket_token_created' );
	if ( ! $created ) {
		return false;
	}
	return ( time() - $created ) > ( $days * DAY_IN_SECONDS );
}

/**
 * Returns the client IP address, respecting Cloudflare and reverse proxy headers.
 *
 * Checks CF-Connecting-IP, X-Forwarded-For, then REMOTE_ADDR in order.
 * Never accesses REMOTE_ADDR directly.
 *
 * @return string The client IP address, or empty string if unavailable.
 */
function swh_get_client_ip() {
	// Proxy headers (`CF-Connecting-IP`, `X-Forwarded-For`) are trivially
	// spoofable by anyone connecting directly to the origin. Only honour them
	// when the operator has explicitly declared their install sits behind a
	// trusted reverse proxy via:
	//
	// define( 'SWH_TRUST_PROXY', true );
	//
	// in `wp-config.php`. Without that opt-in, fall back to `REMOTE_ADDR` so a
	// rate-limit-evading client can't rotate fake IPs by setting the header
	// themselves. Cloudflare-fronted installs SHOULD set the constant — the
	// IP would otherwise hash to the CF edge node's address and pool every
	// visitor behind that node into a single per-IP rate-limit bucket.
	$trust_proxy = defined( 'SWH_TRUST_PROXY' ) && SWH_TRUST_PROXY;

	if ( $trust_proxy && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && is_string( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
		return sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
	}
	if ( $trust_proxy && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
		$raw     = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
		$ips     = array_map( 'trim', explode( ',', $raw ) );
		$ips     = array_values(
			array_filter(
				$ips,
				static function ( $v ) {
					return '' !== $v;
				}
			)
		);
		$trusted = defined( 'SWH_TRUSTED_PROXIES' ) && is_string( SWH_TRUSTED_PROXIES ) ? (string) SWH_TRUSTED_PROXIES : '';
		if ( '' !== $trusted && ! empty( $ips ) ) {
			// Walk XFF right-to-left and pop entries that fall inside the
			// configured trusted-proxy set. The first untrusted hop wins —
			// that's the originating client per Symfony's
			// trusted_proxies handling. Leftmost (the spoofable value the
			// client could supply) is only returned when every hop is
			// trusted, which means the operator's proxy chain produced
			// every value in the header.
			$selected = swh_select_xff_hop( $ips, $trusted );
			if ( '' !== $selected ) {
				return $selected;
			}
		}
		return isset( $ips[0] ) ? $ips[0] : '';
	}
	return isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * Walk an X-Forwarded-For chain right-to-left, popping IPs that fall inside
 * a configured trusted-proxy set, and return the first untrusted hop.
 *
 * Pure function — no $_SERVER reads, no side effects — so the rightmost-hop
 * algorithm is unit-testable without a request context. Called from
 * {@see swh_get_client_ip()} when `SWH_TRUSTED_PROXIES` is defined.
 *
 * @param string[] $ips     XFF chain, already trimmed + non-empty. Leftmost first.
 * @param string   $trusted Comma-separated list of trusted IPs or CIDR blocks
 *                          (e.g. `10.0.0.0/8,192.168.0.0/16,203.0.113.5`).
 * @return string The first untrusted hop, or empty string when every entry
 *                is trusted (caller can fall back to leftmost in that case).
 *
 * @since 4.1.1
 */
function swh_select_xff_hop( array $ips, string $trusted ): string {
	$trusted_list = array_values(
		array_filter(
			array_map( 'trim', explode( ',', $trusted ) ),
			static function ( $v ) {
				return '' !== $v;
			}
		)
	);
	if ( empty( $trusted_list ) ) {
		return '';
	}
	for ( $i = count( $ips ) - 1; $i >= 0; $i-- ) {
		$ip = $ips[ $i ];
		if ( ! swh_ip_in_list( $ip, $trusted_list ) ) {
			return $ip;
		}
	}
	return '';
}

/**
 * Return true when `$ip` matches any entry in `$cidrs`. Each entry is either
 * a bare IP (v4 or v6) or a CIDR block.
 *
 * @param string   $ip    Single IP to test.
 * @param string[] $cidrs Bare IPs / CIDR blocks.
 *
 * @since 4.1.1
 */
function swh_ip_in_list( string $ip, array $cidrs ): bool {
	if ( '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	foreach ( $cidrs as $entry ) {
		$entry = trim( $entry );
		if ( '' === $entry ) {
			continue;
		}
		if ( false === strpos( $entry, '/' ) ) {
			if ( $entry === $ip ) {
				return true;
			}
			continue;
		}
		list( $subnet, $bits ) = explode( '/', $entry, 2 );
		$bits                  = (int) $bits;
		$ip_bin                = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton emits a warning on malformed input; we treat that as "no match".
		$subnet_bin            = @inet_pton( $subnet ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			continue;
		}
		$max_bits = strlen( $ip_bin ) * 8;
		if ( $bits < 0 || $bits > $max_bits ) {
			continue;
		}
		$full_bytes = intdiv( $bits, 8 );
		$rem_bits   = $bits % 8;
		if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
			continue;
		}
		if ( 0 === $rem_bits ) {
			return true;
		}
		$mask = chr( 0xff << ( 8 - $rem_bits ) & 0xff );
		if ( ( $ip_bin[ $full_bytes ] & $mask ) === ( $subnet_bin[ $full_bytes ] & $mask ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Runs the configured anti-spam check (honeypot, reCAPTCHA, or Turnstile).
 *
 * Returns true if spam is detected (i.e., the submission should be blocked).
 *
 * @param bool $check_captcha Whether to check CAPTCHA (skip on the lookup and portal forms, which show none).
 * @return bool True if the submission is spam, false if it is legitimate.
 */
function swh_check_antispam( $check_captcha = true ) {
	$method = swh_get_option( 'tools', 'spam_method', 'honeypot' );
	if ( 'honeypot' === $method && ! empty( $_POST['swh_website_url_hp'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return true;
	}
	if ( ! $check_captcha ) {
		return false;
	}
	if ( 'recaptcha' === $method ) {
		$recaptcha_type = swh_get_string_option( 'swh_recaptcha_type', 'v2' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- reCAPTCHA token has no nonce; validated server-side by Google's API.
		$token = isset( $_POST['g-recaptcha-response'] ) && is_string( $_POST['g-recaptcha-response'] ) ? sanitize_text_field( wp_unslash( $_POST['g-recaptcha-response'] ) ) : '';
		if ( 'enterprise' === $recaptcha_type ) {
			$project_id = swh_get_string_option( 'swh_recaptcha_project_id' );
			$api_key    = swh_get_string_option( 'swh_recaptcha_api_key' );
			$site_key   = swh_get_string_option( 'swh_recaptcha_site_key' );
			$threshold  = (float) swh_get_string_option( 'swh_recaptcha_threshold', '0.5' );
			if ( ! $project_id || ! $api_key ) {
				return true; // Fail closed: missing credentials → reject submission.
			}
			$body = wp_json_encode(
				array(
					'event' => array(
						'token'   => $token,
						'siteKey' => $site_key,
					),
				)
			);
			if ( false === $body ) {
				return true;
			}
			$resp = wp_remote_post(
				'https://recaptchaenterprise.googleapis.com/v1/projects/' . rawurlencode( $project_id ) . '/assessments?key=' . rawurlencode( $api_key ),
				array(
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => $body,
					'timeout' => 10,
				)
			);
			$json = json_decode( wp_remote_retrieve_body( $resp ) );
			if (
				! is_object( $json )
				|| empty( $json->tokenProperties->valid ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				|| empty( $json->riskAnalysis->score ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				|| (float) $json->riskAnalysis->score < $threshold // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			) {
				return true;
			}
		} else {
			$resp = wp_remote_post(
				'https://www.google.com/recaptcha/api/siteverify',
				array(
					'body'    => array(
						'secret'   => swh_get_string_option( 'swh_recaptcha_secret_key' ),
						'response' => $token,
					),
					'timeout' => 10,
				)
			);
			$json = json_decode( wp_remote_retrieve_body( $resp ) );
			if ( ! is_object( $json ) || empty( $json->success ) ) {
				return true;
			}
		}
	} elseif ( 'turnstile' === $method ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Turnstile token has no nonce; validated server-side by Cloudflare's API.
		$turnstile_token = isset( $_POST['cf-turnstile-response'] ) && is_string( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
		$resp            = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'body'    => array(
					'secret'   => swh_get_string_option( 'swh_turnstile_secret_key' ),
					'response' => $turnstile_token,
				),
				'timeout' => 10,
			)
		);
		$json            = json_decode( wp_remote_retrieve_body( $resp ) );
		if ( ! is_object( $json ) || empty( $json->success ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Returns a post meta value cast to string.
 *
 * Wrapper around get_post_meta() that guarantees a string return type for
 * PHPStan L9 compatibility.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key.
 * @return string
 */
function swh_get_string_meta( int $post_id, string $key ): string {
	$val = get_post_meta( $post_id, $key, true );
	return is_scalar( $val ) ? (string) $val : '';
}

/**
 * Returns a post meta value cast to int.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key.
 * @return int
 */
function swh_get_int_meta( int $post_id, string $key ): int {
	$val = get_post_meta( $post_id, $key, true );
	return is_scalar( $val ) ? intval( $val ) : 0;
}

/**
 * Returns an option value cast to string.
 *
 * @param string $key      Option name.
 * @param string $fallback Default value if option not set.
 * @return string
 */
function swh_get_string_option( string $key, string $fallback = '' ): string {
	$val = get_option( $key, $fallback );
	return is_scalar( $val ) ? (string) $val : $fallback;
}

/**
 * Returns an option value cast to int.
 *
 * @param string $key      Option name.
 * @param int    $fallback Default value if option not set.
 * @return int
 */
function swh_get_int_option( string $key, int $fallback = 0 ): int {
	$val = get_option( $key, $fallback );
	return is_scalar( $val ) ? intval( $val ) : $fallback;
}

/**
 * Returns a comment meta value cast to string.
 *
 * @param int    $comment_id Comment ID.
 * @param string $key        Meta key.
 * @return string
 */
function swh_get_string_comment_meta( int $comment_id, string $key ): string {
	$val = get_comment_meta( $comment_id, $key, true );
	return is_scalar( $val ) ? (string) $val : '';
}

/**
 * Returns CC/watcher email addresses for a ticket.
 *
 * Reads `_ticket_cc_emails` post meta (comma-separated), sanitizes each address,
 * and returns only valid email addresses.
 *
 * @since 3.0.0
 * @param int $ticket_id The ticket post ID.
 * @return string[] Array of sanitized, valid email addresses.
 */
function swh_get_cc_emails( int $ticket_id ): array {
	$raw = swh_get_string_meta( $ticket_id, '_ticket_cc_emails' );
	if ( ! $raw ) {
		return array();
	}
	$emails = array_map( 'sanitize_email', array_map( 'trim', explode( ',', $raw ) ) );
	return array_values(
		array_filter(
			$emails,
			function ( string $addr ): bool {
				return (bool) is_email( $addr );
			}
		)
	);
}

/**
 * Applies auto-assignment rules to a ticket, setting `_ticket_assigned_to`.
 *
 * Checks each configured rule ({category_term_id, assignee_user_id}) against
 * the ticket's `helpdesk_category` taxonomy terms. First matching rule wins.
 * Falls back to `swh_default_assignee` option if no rule matches.
 *
 * @since 3.0.0
 * @param int $ticket_id The ticket post ID.
 * @return void
 */
function swh_apply_assignment_rules( int $ticket_id ): void {
	$rules_raw = swh_get_option( 'routing', 'assignment_rules', array() );
	$rules     = is_array( $rules_raw ) ? $rules_raw : array();
	$assigned  = 0;

	if ( ! empty( $rules ) ) {
		$term_ids = wp_get_post_terms( $ticket_id, 'helpdesk_category', array( 'fields' => 'ids' ) );
		if ( is_array( $term_ids ) && ! empty( $term_ids ) ) {
			foreach ( $rules as $rule ) {
				if ( ! is_array( $rule ) || empty( $rule['category_term_id'] ) || empty( $rule['assignee_user_id'] ) ) {
					continue;
				}
				$cat_term_id = is_scalar( $rule['category_term_id'] ) ? (int) $rule['category_term_id'] : 0;
				$assignee_id = is_scalar( $rule['assignee_user_id'] ) ? (int) $rule['assignee_user_id'] : 0;
				if ( in_array( $cat_term_id, $term_ids, true ) ) {
					$assigned = $assignee_id;
					break;
				}
			}
		}
	}

	if ( ! $assigned ) {
		$default  = swh_get_option( 'routing', 'default_assignee' );
		$assigned = is_scalar( $default ) ? (int) $default : 0;
		if ( ! $assigned ) {
			// Back-compat: legacy flat key. Hit when grouped storage hasn't been
			// written through the settings UI (wp-cli `option update`, fresh sites
			// where the operator only touched the flat option, test fixtures).
			$assigned = swh_get_int_option( 'swh_default_assignee' );
		}
	}

	if ( $assigned > 0 ) {
		$old_assigned = swh_get_int_meta( $ticket_id, '_ticket_assigned_to' );
		update_post_meta( $ticket_id, '_ticket_assigned_to', $assigned );
		if ( $old_assigned !== $assigned ) {
			/**
			 * Fires when a ticket's assignee changes.
			 *
			 * @since 3.7.0
			 * @param int $ticket_id   Ticket post ID.
			 * @param int $old_user_id Previous assignee user ID (0 if unassigned).
			 * @param int $new_user_id New assignee user ID (0 if unassigned).
			 */
			do_action( 'swh_ticket_assigned', $ticket_id, $old_assigned, $assigned );
		}
	}
}

/**
 * The ID of the comment `swh_merge_tickets()` is moving right now (0 when none).
 *
 * @since 4.2.3
 * @param int|null $set New value, or null to only read.
 * @return int
 */
function swh_moving_comment_id( ?int $set = null ): int {
	static $id = 0;
	if ( null !== $set ) {
		$id = $set;
	}
	return $id;
}

/**
 * `wp_update_comment_data` callback used while a merge moves a comment: puts back the
 * stored content so kses cannot strip HTML that was allowed when it was first saved.
 * Acts only on the comment being moved.
 *
 * @since 4.2.3
 * @param mixed $data   Comment data about to be saved (unslashed).
 * @param mixed $stored The comment as currently stored (slashed by core).
 * @return mixed
 */
function swh_keep_stored_comment_content( $data, $stored ) {
	$moving = swh_moving_comment_id();
	if ( $moving > 0 && is_array( $data ) && is_array( $stored ) && isset( $stored['comment_ID'], $stored['comment_content'] ) && (int) $stored['comment_ID'] === $moving ) {
		// Core hands over the stored row slashed (it slashes the row, then unslashes the merged
		// data), so unslash it to match $data.
		$data['comment_content'] = is_string( $stored['comment_content'] ) ? wp_unslash( $stored['comment_content'] ) : $data['comment_content'];
	}
	return $data;
}

/**
 * Merges source ticket into target ticket.
 *
 * Moves all helpdesk_reply comments from source to target, consolidates attachment
 * origname maps, adds system notes to both tickets, closes the source with an
 * internal note, and sends the client a notification linking to the target.
 *
 * @since 3.0.0
 * @param int $source_id Ticket to merge from (will be closed).
 * @param int $target_id Ticket to merge into (receives all conversation).
 * @return bool True on success, false if either post is invalid or both are the same.
 */
function swh_merge_tickets( int $source_id, int $target_id ): bool {
	if ( $source_id < 1 || $target_id < 1 || $source_id === $target_id ) {
		return false;
	}
	$source = get_post( $source_id );
	$target = get_post( $target_id );
	if ( ! $source || ! $target || 'helpdesk_ticket' !== $source->post_type || 'helpdesk_ticket' !== $target->post_type ) {
		return false;
	}

	// Move all helpdesk_reply comments from source to target.
	$comments = get_comments(
		array(
			'post_id' => $source_id,
			'type'    => 'helpdesk_reply',
			'status'  => 'approve',
			'number'  => 0,
			'order'   => 'ASC',
		)
	);
	$comments = is_array( $comments ) ? $comments : array();

	// The source ticket's old link must keep opening the files it had, and only those
	// exact files. Record, before anything moves, a grant for each public file about to
	// move: its name, a fingerprint of the file as it is now, and the ID of the reply it
	// belongs to (0 for the ticket's own list). Internal notes never get a grant.
	// swh_merged_grant_holds() checks the grant again on every request.
	$grants    = array();
	$own_files = get_post_meta( $source_id, '_ticket_attachments', true );
	foreach ( is_array( $own_files ) ? $own_files : array() as $url ) {
		$grants[] = swh_make_file_grant( is_string( $url ) ? $url : '', 0 );
	}
	foreach ( $comments as $comment ) {
		if ( ! $comment instanceof WP_Comment ) {
			continue;
		}
		$comment_id = (int) $comment->comment_ID;
		$internal   = get_comment_meta( $comment_id, '_is_internal_note', true );
		if ( swh_is_internal_note_flag( $internal ) ) {
			continue;
		}
		$reply_files = get_comment_meta( $comment_id, '_attachments', true );
		foreach ( is_array( $reply_files ) ? $reply_files : array() as $url ) {
			$grants[] = swh_make_file_grant( is_string( $url ) ? $url : '', $comment_id );
		}
		$legacy_file = get_comment_meta( $comment_id, '_attachment_url', true );
		if ( is_string( $legacy_file ) ) {
			$grants[] = swh_make_file_grant( $legacy_file, $comment_id );
		}
	}
	$grants = array_values( array_filter( $grants ) );
	if ( array() !== $grants ) {
		$kept = get_post_meta( $source_id, '_swh_merged_files', true );
		// A merge that cannot keep the old link working must not move anything.
		if ( false === update_post_meta( $source_id, '_swh_merged_files', array_merge( is_array( $kept ) ? $kept : array(), $grants ) ) ) {
			return false;
		}
	}
	// Where the ticket went. A ticket merged again (chain) keeps the earlier targets.
	$targets = get_post_meta( $source_id, '_swh_merged_into', true );
	$targets = is_array( $targets ) ? $targets : array();
	if ( ! in_array( $target_id, $targets, true ) ) {
		$targets[] = $target_id;
		if ( false === update_post_meta( $source_id, '_swh_merged_into', $targets ) ) {
			return false;
		}
	}

	// wp_update_comment() runs the content through kses again, which strips the HTML of
	// replies and notes written by staff without unfiltered_html. The text was filtered
	// when it was first stored, so while one comment moves, put its stored content back.
	// The callback touches only the comment being moved and is always removed again.
	add_filter( 'wp_update_comment_data', 'swh_keep_stored_comment_content', 10, 2 );
	try {
		foreach ( $comments as $comment ) {
			if ( ! $comment instanceof WP_Comment ) {
				continue;
			}
			swh_moving_comment_id( (int) $comment->comment_ID );
			$result = wp_update_comment(
				array(
					'comment_ID'      => $comment->comment_ID,
					'comment_post_ID' => $target_id,
				)
			);
			// Stop before the notes and before the source is closed. Comments that already
			// moved stay on the target; a retry finds only the rest still on the source.
			if ( false === $result || is_wp_error( $result ) ) {
				return false;
			}
		}
	} finally {
		swh_moving_comment_id( 0 );
		remove_filter( 'wp_update_comment_data', 'swh_keep_stored_comment_content', 10 );
	}

	// Merge root-level attachment URLs (files attached to the ticket, not to a reply comment).
	$source_attach = get_post_meta( $source_id, '_ticket_attachments', true );
	$target_attach = get_post_meta( $target_id, '_ticket_attachments', true );
	$moved         = true;
	if ( is_array( $source_attach ) && ! empty( $source_attach ) ) {
		$merged_attach = is_array( $target_attach ) ? array_merge( $target_attach, $source_attach ) : $source_attach;
		// Only one ticket may list a file: deleting either would otherwise delete it for both.
		$moved = false !== update_post_meta( $target_id, '_ticket_attachments', $merged_attach );
		if ( $moved ) {
			delete_post_meta( $source_id, '_ticket_attachments' );
		}
	}

	// Merge attachment orignames (URL → original filename maps).
	$source_names = get_post_meta( $source_id, '_swh_attachment_orignames', true );
	$target_names = get_post_meta( $target_id, '_swh_attachment_orignames', true );
	if ( is_array( $source_names ) && ! empty( $source_names ) ) {
		$merged = is_array( $target_names ) ? array_merge( $target_names, $source_names ) : $source_names;
		if ( false !== update_post_meta( $target_id, '_swh_attachment_orignames', wp_slash( $merged ) ) && $moved ) {
			delete_post_meta( $source_id, '_swh_attachment_orignames' );
		}
	}

	// Add system notes.
	$source_uid = swh_get_string_meta( $source_id, '_ticket_uid' );
	$target_uid = swh_get_string_meta( $target_id, '_ticket_uid' );
	$notes      = array(
		$target_id => sprintf( 'Merged from ticket %s.', $source_uid ),
		$source_id => sprintf( 'Merged into ticket %s.', $target_uid ),
	);
	foreach ( $notes as $note_ticket_id => $note ) {
		swh_insert_helpdesk_reply(
			$note_ticket_id,
			array(
				'body'             => $note,
				'is_internal_note' => true,
				'is_system'        => true,
				'dispatch_email'   => false,
			),
			array(
				'source'   => 'merge',
				'actor_id' => get_current_user_id(),
			)
		);
	}

	// The target gained replies and files (the system note does not bump), so its version moves once.
	if ( ! \SWH\Concurrency\TicketVersion::claimed( $target_id ) ) {
		\SWH\Concurrency\TicketVersion::bump( $target_id );
	}

	// Close the source ticket.
	$defs          = swh_get_defaults();
	$closed_status = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : 'Closed' );
	swh_set_ticket_status( $source_id, $closed_status );

	// Notify source ticket client.
	$client_email = swh_get_string_meta( $source_id, '_ticket_email' );
	$client_name  = swh_get_string_meta( $source_id, '_ticket_name' );
	$target_link  = swh_get_secure_ticket_link( $target_id );
	if ( $client_email && $target_link ) {
		$mail_data = array(
			'name'              => $client_name,
			'ticket_id'         => $source_uid,
			'target_ticket_id'  => $target_uid,
			'target_ticket_url' => $target_link,
		);
		swh_send_email( $client_email, 'swh_em_user_merged_sub', 'swh_em_user_merged_body', $mail_data );
	}

	return true;
}

/**
 * Formats a comment's date/time string using the WP site timezone and locale.
 *
 * Uses `comment_date_gmt` (UTC) as the source so the result is correct
 * regardless of any mismatch between the PHP server timezone and the WP
 * site timezone setting.
 *
 * @since 3.1.0
 * @param WP_Comment $comment The comment object.
 * @return string Formatted date string in the site locale and timezone.
 */
function swh_format_comment_date( WP_Comment $comment ): string {
	$gmt       = $comment->comment_date_gmt;
	$utc_ts    = $gmt ? strtotime( $gmt . ' UTC' ) : false;
	$utc_ts    = false !== $utc_ts ? $utc_ts : time();
	$date_fmt  = get_option( 'date_format' );
	$time_fmt  = get_option( 'time_format' );
	$format    = ( is_string( $date_fmt ) ? $date_fmt : 'F j, Y' ) . ' ' . ( is_string( $time_fmt ) ? $time_fmt : 'g:i a' );
	$localized = wp_date( $format, $utc_ts );
	return is_string( $localized ) ? $localized : gmdate( 'Y-m-d H:i', $utc_ts );
}

/**
 * Returns the count of tickets with unread client replies.
 *
 * A ticket is "unread" when `_swh_unread` post meta equals `1`, set whenever
 * a client posts a reply via the portal or inbound email webhook.
 * Result is cached in a 5-minute transient to avoid per-request WP_Query overhead. A
 * technician restricted to assigned tickets gets their own count, uncached.
 *
 * @since 3.1.0
 * @return int Number of tickets with unread client replies.
 */
function swh_get_unread_reply_count(): int {
	// A technician restricted to assigned tickets counts only their own, so the
	// shared cached total (all tickets) is neither read nor written for them.
	$restricted = swh_is_restricted_to_assigned();
	$cached     = $restricted ? false : get_transient( 'swh_unread_count' );
	if ( false !== $cached ) {
		return is_scalar( $cached ) ? intval( $cached ) : 0;
	}
	$query = new WP_Query(
		array(
			'post_type'      => 'helpdesk_ticket',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array(
				array(
					'key'   => '_swh_unread',
					'value' => '1',
				),
			),
			'no_found_rows'  => true,
		)
	);
	$count = is_array( $query->posts ) ? count( $query->posts ) : 0;
	if ( ! $restricted ) {
		set_transient( 'swh_unread_count', $count, 5 * MINUTE_IN_SECONDS );
	}
	return $count;
}

/**
 * Checks and sets a rate-limit lock keyed by action name and client IP.
 *
 * Returns true if the client is currently rate-limited. When not limited,
 * sets the lock and returns false. Portal actions use per-action keys
 * (portal_close_, portal_reopen_, portal_reply_) to prevent interference.
 *
 * @param string $action A unique action identifier (e.g. 'portal_reply_42').
 * @param int    $ttl    Lock duration in seconds. Default 30.
 * @return bool True if rate-limited, false if the action is allowed.
 */
function swh_is_rate_limited( $action, $ttl = 30 ) {
	/**
	 * Filters the rate-limit TTL (in seconds) for a given action.
	 *
	 * @deprecated 4.0 Retained for back-compat through SWH 4.x (earliest removal: SWH 5.0).
	 * @since 2.1.0
	 * @param int    $ttl    Lock duration in seconds.
	 * @param string $action The action identifier being rate-limited.
	 */
	$filtered_ttl = swh_apply_deprecated_filter(
		'swh_rate_limit_ttl',
		array( $ttl, $action ),
		'4.0',
		'',
		'Filter is retained for back-compat through SWH 4.x (earliest removal: SWH 5.0); no direct replacement yet.'
	);
	$ttl          = is_scalar( $filtered_ttl ) ? intval( $filtered_ttl ) : $ttl;
	$key          = 'swh_rl_' . md5( $action . '_' . swh_get_client_ip() );
	$val          = get_option( $key );
	if ( false !== $val && is_scalar( $val ) && intval( $val ) > time() ) {
		return true;
	}
	$expires = time() + $ttl;
	update_option( $key, $expires, false );
	// Remember what this request locked, so swh_release_rate_limit() can only
	// release its own lock.
	$held                             = isset( $GLOBALS['_swh_held_rate_limits'] ) && is_array( $GLOBALS['_swh_held_rate_limits'] ) ? $GLOBALS['_swh_held_rate_limits'] : array();
	$held[ $key ]                     = $expires;
	$GLOBALS['_swh_held_rate_limits'] = $held;
	return false;
}

/**
 * Tells whether a reply or note body is longer than a comment can hold.
 *
 * Counts bytes, not characters: the limit is the size of a MySQL `TEXT` column, and
 * non-Latin text uses more than one byte per character.
 *
 * @since 4.2.3
 * @param string $content Reply or note body, as it would be stored.
 * @return bool True when the body is over `SWH_REPLY_MAX_BYTES`.
 */
function swh_reply_too_long( string $content ): bool {
	return strlen( $content ) > SWH_REPLY_MAX_BYTES;
}

/**
 * Message shown for a reply or note that is over the length limit.
 *
 * @since 4.2.3
 * @return string
 */
function swh_reply_too_long_message(): string {
	return __( 'This reply is too long. The limit is 64 KB (65,535 bytes), and non-Latin text uses more than one byte per character.', 'simple-wp-helpdesk' );
}

/**
 * Releases a rate-limit lock that this request took with swh_is_rate_limited().
 *
 * Call it when the action did not happen, so the client can try again at once.
 * Keep the lock while the request is processed and release it last: a client
 * then never has more than one attempt per action in progress.
 *
 * Does nothing when this request does not hold the lock, or when the lock has
 * expired and may belong to a later request.
 *
 * @since 4.2.0
 * @param string $action The action identifier passed to swh_is_rate_limited().
 * @return void
 */
function swh_release_rate_limit( string $action ): void {
	$key  = 'swh_rl_' . md5( $action . '_' . swh_get_client_ip() );
	$held = isset( $GLOBALS['_swh_held_rate_limits'] ) && is_array( $GLOBALS['_swh_held_rate_limits'] ) ? $GLOBALS['_swh_held_rate_limits'] : array();
	if ( ! isset( $held[ $key ] ) ) {
		return;
	}
	$expires = $held[ $key ];
	unset( $held[ $key ] );
	$GLOBALS['_swh_held_rate_limits'] = $held;
	if ( is_int( $expires ) && $expires > time() ) {
		delete_option( $key );
	}
}

if ( ! function_exists( 'swh_render_empty_state' ) ) {
	/**
	 * Renders the shared empty-state component with a configurable heading level.
	 *
	 * Use to keep heading hierarchy correct: pass 'h2' when the empty state
	 * stands in for a section that would otherwise have an h2; pass a deeper
	 * level when it sits inside a section that already has its own h2.
	 *
	 * @since 3.6.0
	 * @param string $title         Translated title text (will be escaped).
	 * @param string $desc          Translated description text (will be escaped).
	 * @param string $icon_svg_path SVG <path> markup contents (no <svg> wrapper).
	 * @param string $heading_level One of 'h1','h2','h3','h4','h5','h6'. Default 'h2'.
	 * @return void
	 */
	function swh_render_empty_state( $title, $desc, $icon_svg_path, $heading_level = 'h2' ) {
		$allowed = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' );
		$tag     = in_array( $heading_level, $allowed, true ) ? $heading_level : 'h2';
		echo '<div class="swh-empty-state">';
		echo '<svg class="swh-empty-state-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">' . wp_kses(
			$icon_svg_path,
			array(
				'path' => array(
					'd'         => array(),
					'fill-rule' => array(),
					'clip-rule' => array(),
				),
			)
		) . '</svg>';
		echo '<' . esc_attr( $tag ) . ' class="swh-empty-state-title">' . esc_html( $title ) . '</' . esc_attr( $tag ) . '>';
		echo '<p class="swh-empty-state-desc">' . esc_html( $desc ) . '</p>';
		echo '</div>';
	}
}

if ( ! function_exists( 'swh_admin_ticket_url' ) ) {
	/**
	 * Build the admin URL that opens a ticket. v4.0.0+ deep-links into the
	 * React inbox drawer; pre-v4 callers got the legacy post-editor URL.
	 *
	 * @since 4.0.0
	 * @param int $ticket_id Ticket post ID.
	 * @return string
	 */
	function swh_admin_ticket_url( $ticket_id ) {
		return admin_url( 'edit.php?post_type=helpdesk_ticket#ticket=' . (int) $ticket_id );
	}
}

if ( ! function_exists( 'swh_admin_color_is_dark' ) ) {
	/**
	 * Returns true when the current user's WP admin colour scheme is one of the
	 * dark variants we mirror for SWH admin pages (midnight, modern, ectoplasm).
	 *
	 * @since 3.6.0
	 * @return bool
	 */
	function swh_admin_color_is_dark() {
		// v4.0.0: admin_theme setting overrides the auto-detect.
		// Default 'light'; 'dark' and 'auto' opt in.
		$setting = swh_get_string_option( 'swh_admin_theme', 'light' );
		if ( 'light' === $setting ) {
			return false;
		}
		if ( 'dark' === $setting ) {
			return true;
		}
		// 'auto' — follow the WP admin colour scheme (midnight/modern/ectoplasm).
		$dark_schemes = array( 'midnight', 'modern', 'ectoplasm' );
		$user_id      = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		$scheme = get_user_option( 'admin_color', $user_id );
		if ( ! is_string( $scheme ) || '' === $scheme ) {
			$scheme = 'fresh';
		}
		return in_array( $scheme, $dark_schemes, true );
	}
}

if ( ! function_exists( 'swh_enqueue_toast_script' ) ) {
	/**
	 * Enqueue the built `swh-toast` script (built via @wordpress/scripts to
	 * `assets/dist/toast.js`) which exposes `window.swhToast()`.
	 *
	 * Reads the generated `toast.asset.php` for dependencies + hashed version
	 * so cache-busting and dep-management are automatic.
	 *
	 * @since 3.7.0
	 * @return void
	 */
	function swh_enqueue_toast_script() {
		// Build the asset manifest path through a variable so static analysers
		// (PHPStan) do not attempt to resolve the generated file at lint time.
		$asset_rel  = 'assets/dist/toast.asset.php';
		$asset_file = SWH_PLUGIN_DIR . $asset_rel;
		$deps       = array();
		$version    = SWH_VERSION;
		if ( file_exists( $asset_file ) ) {
			$asset = include $asset_file; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
			if ( is_array( $asset ) ) {
				if ( isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ) {
					$deps = swh_filter_known_script_deps( $asset['dependencies'] );
				}
				if ( isset( $asset['version'] ) && is_string( $asset['version'] ) ) {
					$version = $asset['version'];
				}
			}
		}
		wp_enqueue_script(
			'swh-toast',
			SWH_PLUGIN_URL . 'assets/dist/toast.js',
			$deps,
			$version,
			true
		);
	}
}

if ( ! function_exists( 'swh_rest_require' ) ) {
	/**
	 * Build a `permission_callback` that requires either a logged-in WP user
	 * with the `edit_posts` capability, or a valid `swhk_` bearer token whose
	 * scope satisfies `$scope`.
	 *
	 * This is the canonical permission_callback for every v4.1.0 `swh/v1`
	 * controller. Routes MUST go through this helper — no inline
	 * `current_user_can` checks in controllers (Phase 2 of the v4.1.0 plan,
	 * see docs/internal/archive/plan_v4.1.0.md).
	 *
	 * Implementation lives in {@see \SWH\Rest\Auth::require_scope()}. This
	 * thin global wrapper exists so route definitions stay readable
	 * (`'permission_callback' => swh_rest_require( 'read' )`) without
	 * requiring callers to `use` the namespaced class.
	 *
	 * @param string $scope 'read' or 'write'. `write` keys satisfy both.
	 * @return callable(\WP_REST_Request): (true|\WP_Error)
	 *
	 * @since 4.1.0
	 */
	function swh_rest_require( string $scope ): callable {
		return \SWH\Rest\Auth::require_scope( $scope );
	}
}

/**
 * Gives a new ticket its identity: UID, portal token and, when a portal page
 * is configured, the portal URL.
 *
 * Writes `_ticket_uid`, `_ticket_token`, `_ticket_token_created` and (only
 * when `swh_ticket_page_id` is set) `_ticket_url`. Does nothing and returns
 * false when the ticket already has a UID, so callers can use the return value
 * to tell a new ticket from one that is already set up.
 *
 * The token is stored here, before any caller builds a link with
 * {@see swh_get_secure_ticket_link()}.
 *
 * @since 4.2.0
 * @param int $ticket_id Ticket post ID.
 * @return bool True if identity was written, false if a UID already existed.
 */
function swh_bootstrap_ticket_identity( int $ticket_id ): bool {
	if ( '' !== swh_get_string_meta( $ticket_id, '_ticket_uid' ) ) {
		return false;
	}
	update_post_meta( $ticket_id, '_ticket_uid', 'TKT-' . str_pad( (string) $ticket_id, 4, '0', STR_PAD_LEFT ) );
	update_post_meta( $ticket_id, '_ticket_token', wp_generate_password( 20, false ) );
	update_post_meta( $ticket_id, '_ticket_token_created', time() );
	$portal_page_id = swh_get_int_option( 'swh_ticket_page_id', 0 );
	if ( $portal_page_id ) {
		update_post_meta( $ticket_id, '_ticket_url', get_permalink( $portal_page_id ) );
	}
	return true;
}

/**
 * Fires `swh_ticket_created` with the same data shape the public form sends.
 *
 * Values are read from the ticket (`name`, `email`, `title`, `message`,
 * `status`, `priority`, `ticket_id`, `ticket_url`, `admin_url`). Anything in
 * `$data` wins over what is read, and extra keys pass through. `ticket_url`
 * is an empty string when no portal link can be built.
 *
 * Call this once per new ticket, after its identity and defaults are saved.
 *
 * @since 4.2.0
 * @param int                  $ticket_id Ticket post ID.
 * @param array<string, mixed> $data      Values that override the ones read from the ticket.
 * @return void
 */
function swh_fire_ticket_created( int $ticket_id, array $data = array() ): void {
	$post       = get_post( $ticket_id );
	$secure_url = swh_get_secure_ticket_link( $ticket_id );
	$read       = array(
		'name'       => swh_get_string_meta( $ticket_id, '_ticket_name' ),
		'email'      => swh_get_string_meta( $ticket_id, '_ticket_email' ),
		'title'      => $post instanceof WP_Post ? $post->post_title : '',
		'message'    => $post instanceof WP_Post ? $post->post_content : '',
		'status'     => swh_get_string_meta( $ticket_id, '_ticket_status' ),
		'priority'   => swh_get_string_meta( $ticket_id, '_ticket_priority' ),
		'ticket_id'  => swh_get_string_meta( $ticket_id, '_ticket_uid' ),
		'ticket_url' => false !== $secure_url ? $secure_url : '',
		'admin_url'  => swh_admin_ticket_url( $ticket_id ),
	);
	// `$data + $read` keeps the caller's key order and lets its values win.
	$payload = $data + $read;

	/**
	 * Fires once for each new ticket, whatever its source, after the ticket's identity
	 * (UID, portal token) and default status and priority are saved. From the public form
	 * it also fires after attachments are stored, assignment rules are applied and the
	 * confirmation emails are sent; tickets created in wp-admin or through REST have no
	 * such guarantee (see docs/hooks.md). A ticket first saved as a draft in wp-admin
	 * fires at that first save, not when it is published later.
	 *
	 * @since 2.1.0
	 * @since 4.2.0 Also fires for tickets created in wp-admin and through REST v1.
	 * @param int                  $ticket_id The new ticket post ID.
	 * @param array<string, mixed> $data      Ticket data: name, email, title, message, status, priority, ticket_id, ticket_url, admin_url.
	 */
	do_action( 'swh_ticket_created', $ticket_id, $payload );
}
