<?php
/**
 * Plugin lifecycle: activation, deactivation, uninstall, upgrade, CPT registration.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs on plugin activation: registers the Technician role, schedules cron events,
 * runs the upgrade routine, and ensures the upload directory is protected.
 *
 * @return void
 */
function swh_activate() {
	if ( ! get_role( 'technician' ) ) {
		add_role(
			'technician',
			'Technician',
			array(
				'read'                 => true,
				'edit_posts'           => true,
				'edit_others_posts'    => true,
				'edit_published_posts' => true,
				'publish_posts'        => true,
				'delete_posts'         => true,
				'upload_files'         => true,
			)
		);
	} else {
		// Ensure existing installs get the missing capabilities.
		$tech = get_role( 'technician' );
		foreach ( array( 'edit_others_posts', 'edit_published_posts', 'publish_posts', 'delete_posts' ) as $cap ) {
			if ( ! $tech->has_cap( $cap ) ) {
				$tech->add_cap( $cap );
			}
		}
	}
	swh_ensure_cron_events();
	// Deactivation cleared the webhook dispatch event. Bring it back now: a site that
	// only uses system cron has no admin request to do it.
	\SWH\Webhooks\Dispatcher::sync_schedule();
	swh_run_upgrade_routine();
	swh_ensure_upload_protection();
}

/**
 * Repairs ticket statuses and priorities that were stored in the wrong form.
 *
 * Before 4.2.0 the inbox bulk actions and command palette wrote tokens such as `closed`,
 * `in_progress` or `high` instead of the configured labels (`Closed`, `In Progress`,
 * `High`). A stored value is rewritten only when it is not a configured label and exactly
 * one configured label equals it once both are lower-cased and spaces, hyphens and
 * underscores are treated as the same. Anything else is left as it is; in particular
 * `closed` is not mapped to a renamed closed status.
 *
 * DELIBERATE EXCEPTION to invariants #1 and #19: this writes `_ticket_status` and
 * `_ticket_priority` with SQL, so no lifecycle hook, webhook or email fires, the ticket
 * version is not bumped and no status note is added. It also does not set
 * `_resolved_timestamp`. See docs/internal/design-document.md.
 *
 * Values are compared with CAST( ... AS BINARY ): MySQL's default collation treats `closed` and
 * `Closed` as equal, which would also hit correct rows and merge them in DISTINCT.
 * One UPDATE runs for each wrong value, not one per ticket.
 *
 * @since 4.2.0
 * @return bool True when the repair finished; false after a database error (try again later).
 */
function swh_repair_stored_ticket_labels(): bool {
	global $wpdb;
	$lists   = array(
		'_ticket_status'   => swh_get_statuses(),
		'_ticket_priority' => swh_get_priorities(),
	);
	$changed = false;
	try {
		foreach ( $lists as $meta_key => $configured ) {
			$labels = array_values( array_unique( array_filter( is_array( $configured ) ? $configured : array(), static fn( $label ): bool => is_string( $label ) && '' !== $label ) ) );
			$stored = swh_deletion_query(
				(string) $wpdb->prepare(
					"SELECT DISTINCT CAST( m.meta_value AS BINARY ) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = 'helpdesk_ticket' AND m.meta_key = %s",
					$meta_key
				)
			);
			foreach ( $stored as $value ) {
				if ( in_array( $value, $labels, true ) ) {
					continue;
				}
				$target = swh_resolve_label( $value, $labels );
				if ( '' === $target ) {
					continue; // None, or more than one label with the same normalized form.
				}
				$ids = swh_deletion_query(
					(string) $wpdb->prepare(
						"SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = 'helpdesk_ticket' AND m.meta_key = %s AND CAST( m.meta_value AS BINARY ) = CAST( %s AS BINARY )",
						$meta_key,
						$value
					)
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A single set-based UPDATE; the meta cache is cleared below.
				$done = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id SET m.meta_value = %s WHERE p.post_type = 'helpdesk_ticket' AND m.meta_key = %s AND CAST( m.meta_value AS BINARY ) = CAST( %s AS BINARY )",
						$target,
						$meta_key,
						$value
					)
				);
				if ( false === $done ) {
					swh_log_label_repair_failure();
					return false;
				}
				$changed = $changed || $done > 0;
				foreach ( $ids as $id ) {
					wp_cache_delete( (int) $id, 'post_meta' );
				}
			}
		}
	} catch ( RuntimeException $e ) {
		swh_log_label_repair_failure();
		return false;
	} finally {
		// On every exit, including a failure after the first change: cached ticket
		// queries must not keep the old values.
		if ( $changed && function_exists( 'wp_cache_set_posts_last_changed' ) ) {
			wp_cache_set_posts_last_changed();
		}
	}
	return true;
}

/**
 * Logs a failed label repair, at most once an hour (the repair runs again on every admin request until it works).
 *
 * Never includes ticket data.
 *
 * @since 4.2.0
 * @return void
 */
function swh_log_label_repair_failure(): void {
	if ( get_transient( 'swh_labels_repair_failed' ) ) {
		return;
	}
	set_transient( 'swh_labels_repair_failed', '1', HOUR_IN_SECONDS );
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only way to tell the site owner.
	error_log( 'Simple WP Helpdesk: the one-time repair of ticket statuses and priorities failed and will be tried again.' );
}

/**
 * Schedules the plugin's hourly events when they are missing.
 *
 * Called on activation and by the upgrade routine, so that a site that was updated
 * without ever being reactivated (an update does not run the activation hook) still
 * gets them. An event that is already scheduled is left as it is.
 *
 * @since 4.2.0
 * @return bool True when every event is scheduled afterwards; false when one could not be scheduled (try again later).
 */
function swh_ensure_cron_events(): bool {
	$events = array(
		'swh_autoclose_event'             => 0,
		'swh_retention_tickets_event'     => 1800,
		'swh_retention_attachments_event' => 3600,
		'swh_sla_check_event'             => 5400,
	);
	$ok     = true;
	foreach ( $events as $hook => $delay ) {
		if ( ! wp_next_scheduled( $hook ) && true !== wp_schedule_event( time() + $delay, 'hourly', $hook ) ) {
			$ok = false;
		}
	}
	return $ok;
}

/**
 * Runs on plugin deactivation: clears all scheduled cron events including legacy hook names.
 *
 * @return void
 */
function swh_deactivate() {
	wp_clear_scheduled_hook( 'swh_autoclose_event' );
	wp_clear_scheduled_hook( 'swh_retention_tickets_event' );
	wp_clear_scheduled_hook( 'swh_retention_attachments_event' );
	wp_clear_scheduled_hook( 'swh_sla_check_event' );
	wp_clear_scheduled_hook( 'swh_webhook_dispatch' );
	wp_clear_scheduled_hook( 'swh_seed_missing_versions' );
	// Clear legacy hooks just in case.
	wp_clear_scheduled_hook( 'swh_hourly_maintenance_event' );
	wp_clear_scheduled_hook( 'swh_daily_autoclose_event' );
}

/**
 * Runs upgrade routines and option migrations on admin_init after a plugin update.
 *
 * @see swh_run_upgrade_routine()
 */
add_action( 'admin_init', 'swh_run_upgrade_routine' );
/**
 * Removes old satisfaction ratings from tickets that are not closed (4.2.3, one time).
 *
 * Before 4.2.3 a reopen did not clear `_ticket_csat`, so a rated ticket that was
 * reopened still held its old rating: at its next close the portal showed it and
 * refused a new one, and Reports kept counting it. The maintainer approved deleting
 * those ratings once. The deletion is permanent.
 *
 * Only `_ticket_csat` of `helpdesk_ticket` posts whose stored `_ticket_status` is
 * positively one of the configured statuses and not a closed status is touched. A
 * status that is not in the configured list (an old label from before a rename, an
 * unknown value) and the default "Closed" keep their rating, as do all closed
 * tickets, merged-away sources included. Labels are compared with CAST( ... AS BINARY ), exactly,
 * not by column collation; the stored form was repaired in 4.2.0. Only rows the rule
 * deletes are selected, so kept tickets never refill a batch. At most `$batch`
 * tickets are handled per call, each cleared with `delete_post_meta()` so the meta
 * cache stays right.
 *
 * @since 4.2.3
 * @param int $batch Most tickets to clear in one call.
 * @return bool True when no matching ticket is left; false when more remain, a delete failed or after a database error (try again on the next request).
 */
function swh_cleanup_stale_csat( int $batch = 500 ): bool {
	global $wpdb;
	$batch  = max( 1, $batch );
	$defs   = swh_get_defaults();
	$closed = swh_get_option( 'general', 'closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : 'Closed' );
	$closed = is_array( $closed ) ? $closed : array( is_scalar( $closed ) ? (string) $closed : 'Closed' );
	$closed = array_values( array_filter( array_map( static fn( $label ): string => is_scalar( $label ) ? (string) $label : '', $closed ), static fn( string $label ): bool => '' !== $label ) );
	if ( array() === $closed ) {
		return false; // No closed status to compare with: delete nothing.
	}
	$closed[]    = 'Closed';
	$closed_norm = array_map( 'swh_normalize_label', $closed ); // Case and separators ignored: excluding more is the safe direction.
	$labels      = array();
	foreach ( swh_get_statuses() as $label ) {
		if ( is_string( $label ) && '' !== $label && ! in_array( swh_normalize_label( $label ), $closed_norm, true ) ) {
			$labels[ $label ] = $label;
		}
	}
	$labels = array_values( $labels );
	if ( array() === $labels ) {
		return true; // No configured open status: nothing to delete.
	}
	$marks = implode( ', ', array_fill( 0, count( $labels ), 'CAST( %s AS BINARY )' ) );
	$in    = $wpdb->prepare( "CAST( s.meta_value AS BINARY ) IN ( {$marks} )", ...$labels ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only %s placeholders are built.
	try {
		$ids = swh_deletion_query(
			(string) $wpdb->prepare(
				"SELECT DISTINCT c.post_id FROM {$wpdb->postmeta} c INNER JOIN {$wpdb->posts} p ON p.ID = c.post_id INNER JOIN {$wpdb->postmeta} s ON s.post_id = c.post_id WHERE p.post_type = 'helpdesk_ticket' AND c.meta_key = %s AND s.meta_key = %s AND " . $in . ' ORDER BY c.post_id LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $in is itself prepared.
				'_ticket_csat',
				'_ticket_status',
				$batch
			)
		);
	} catch ( RuntimeException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only way to tell the site owner.
		error_log( 'Simple WP Helpdesk: the one-time clean-up of old satisfaction ratings failed and will be tried again.' );
		return false;
	}
	$failed = 0;
	foreach ( $ids as $id ) {
		if ( (int) $id <= 0 || ! delete_post_meta( (int) $id, '_ticket_csat' ) ) {
			++$failed;
		}
	}
	if ( $failed > 0 ) {
		// One batch per call, so a batch that cannot delete stops for this request.
		// After five failing passes the clean-up gives up and sets the flag, so a
		// permanent failure does not retry on every admin request forever. A database
		// error on the SELECT above is transient and is not counted.
		$seen   = get_option( 'swh_csat_cleanup_failures', 0 );
		$passes = ( is_numeric( $seen ) ? (int) $seen : 0 ) + 1;
		if ( $passes >= 5 ) {
			delete_option( 'swh_csat_cleanup_failures' );
			update_option( 'swh_csat_cleanup_v1', '1' );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only way to tell the site owner.
			error_log( sprintf( 'Simple WP Helpdesk: the one-time clean-up of old satisfaction ratings gave up, %d ratings left.', $failed ) );
			return true;
		}
		update_option( 'swh_csat_cleanup_failures', $passes );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only way to tell the site owner.
		error_log( sprintf( 'Simple WP Helpdesk: the one-time clean-up of old satisfaction ratings could not remove %d rating(s) and will be tried again.', $failed ) );
		return false;
	}
	if ( count( $ids ) < $batch ) {
		delete_option( 'swh_csat_cleanup_failures' );
		return true;
	}
	return false;
}

/**
 * Runs database upgrade routines and option migrations when the plugin version advances.
 *
 * Hooked to admin_init so it runs automatically after updates. Also called directly
 * from swh_activate() to handle fresh installs.
 *
 * @return void
 */
function swh_run_upgrade_routine() {
	// One-time repair of statuses and priorities stored in a wrong form (4.2.0).
	// Before the version gate on purpose: a repair that failed must be retried on
	// the next request, and the gate would already be closed.
	if ( ! get_option( 'swh_labels_repaired_v1' ) && swh_repair_stored_ticket_labels() ) {
		update_option( 'swh_labels_repaired_v1', '1' );
	}

	// One-time removal of old ratings from tickets that are not closed (4.2.3).
	// Before the version gate for the same reason: a clean-up that failed or has
	// more tickets left than one batch is continued on the next admin request.
	// Only after the label repair above finished: it compares exact stored labels.
	if ( get_option( 'swh_labels_repaired_v1' ) && ! get_option( 'swh_csat_cleanup_v1' ) && swh_cleanup_stale_csat() ) {
		update_option( 'swh_csat_cleanup_v1', '1' );
	}

	// One-time first seeding of `_swh_version` on tickets that have none (4.2.3). Only
	// schedules the cron event: no admin request runs the backfill. Before the version
	// gate so a site that failed a batch is rescheduled on the next request.
	if ( ! get_option( 'swh_version_seeded_v1' ) && ! wp_next_scheduled( 'swh_seed_missing_versions' ) ) {
		wp_schedule_single_event( time(), 'swh_seed_missing_versions' );
	}

	// One-time migration: set comment_type on ALL comments attached to ticket posts.
	// Uses a fresh flag name (v2) so previous broken migration flags don't block it.
	// No WHERE on comment_type — catches NULL, empty, 'comment', or any other value.
	// The flag is the flat option written below. Reading the grouped setting
	// instead never finds it, and the UPDATE would run on every admin request.
	if ( ! get_option( 'swh_comment_type_v2' ) ) {
		global $wpdb;
		$converted = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->comments} c
             INNER JOIN {$wpdb->posts} p ON c.comment_post_ID = p.ID
             SET c.comment_type = %s
             WHERE p.post_type = %s",
				'helpdesk_reply',
				'helpdesk_ticket'
			)
		);
		// Zero changed rows is a success; only a failed query (false) is retried next request.
		if ( false !== $converted ) {
			update_option( 'swh_comment_type_v2', '1' );
		}
	}

	$db_version = swh_get_string_option( 'swh_db_version', '0.0' );
	if ( version_compare( $db_version, SWH_VERSION, '>=' ) ) {
		return;
	}
	// Add any missing options without overwriting existing values.
	foreach ( swh_get_defaults() as $key => $val ) {
		add_option( $key, $val );
	}
	// v2.0.0: Clean up old SWH_GitHub_Updater transients (replaced by plugin-update-checker).
	if ( version_compare( $db_version, '2.0.0', '<' ) ) {
		global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_swh_gh_release_%' OR option_name LIKE '_transient_timeout_swh_gh_release_%'" );
		// Migrate email templates to use conditional blocks (only if user hasn't customized them).
		$template_migrations = array(
			'swh_em_user_reply_body'        => array(
				"Hi {name},\n\nA technician has replied to your ticket.\n\nReply:\n{message}\n\nView conversation and reply here:\n{ticket_url}",
				"Hi {name},\n\nA technician has replied to your ticket.\n\n{if message}Reply:\n{message}\n\n{endif message}View conversation and reply here:\n{ticket_url}",
			),
			'swh_em_user_reply_status_body' => array(
				"Hi {name},\n\nA technician has replied to your ticket and the status is now: {status}.\n\nReply:\n{message}\n\nView conversation and reply here:\n{ticket_url}",
				"Hi {name},\n\nA technician has replied to your ticket and the status is now: {status}.\n\n{if message}Reply:\n{message}\n\n{endif message}View conversation and reply here:\n{ticket_url}",
			),
			'swh_em_user_resolved_body'     => array(
				"Hi {name},\n\nYour ticket has been marked as resolved by a technician.\n\nTechnician Note:\n{message}\n\nPlease note: If we do not hear back from you, this ticket will be automatically closed in {autoclose_days} days.\n\nView or reply to your ticket here:\n{ticket_url}",
				"Hi {name},\n\nYour ticket has been marked as resolved by a technician.\n\n{if message}Technician Note:\n{message}\n\n{endif message}{if autoclose_days}Please note: If we do not hear back from you, this ticket will be automatically closed in {autoclose_days} days.\n\n{endif autoclose_days}View or reply to your ticket here:\n{ticket_url}",
			),
			'swh_em_admin_reopen_body'      => array(
				"{name} has re-opened their ticket.\n\nReason:\n{message}\n\nView/Edit Ticket in Admin:\n{admin_url}",
				"{name} has re-opened their ticket.\n\n{if message}Reason:\n{message}\n\n{endif message}View/Edit Ticket in Admin:\n{admin_url}",
			),
		);
		foreach ( $template_migrations as $opt_key => $values ) {
			$current = get_option( $opt_key );
			if ( $current === $values[0] ) {
				update_option( $opt_key, $values[1] );
			}
		}
	}

	// v4.0.2 (#434 / #435) — consolidate the two assignee meta keys.
	// v4.0.0 REST controllers wrote `_ticket_assigned`, but the rest of the
	// plugin (email triggers, lifecycle hook, legacy editor, admin list) reads
	// `_ticket_assigned_to`. Copy any orphaned values to the canonical key,
	// then delete the orphan rows. Runs for a site older than 4.0.2, and once for
	// a site that updated past it without this step (#580); the flag records that.
	// It never overwrites an assignee that is already set, so it is safe to repeat.
	if ( ! get_option( 'swh_assignee_merge_v1' ) || version_compare( $db_version, '4.0.2', '<' ) ) {
		if ( ! swh_merge_orphan_assignees() ) {
			return; // Keep swh_db_version where it is: the next admin request retries.
		}
		update_option( 'swh_assignee_merge_v1', '1' );
	}

	// 4.2.0: sites that were never reactivated since before 3.0 have none of these events.
	// The version advances only when they are all scheduled; otherwise the next admin request retries (#589).
	if ( ! swh_ensure_cron_events() ) {
		return;
	}

	update_option( 'swh_db_version', SWH_VERSION );
}

/**
 * Moves the old `_ticket_assigned` meta key to `_ticket_assigned_to` (4.0.2 step).
 *
 * An assignee already stored under the current key is never replaced.
 *
 * @since 4.2.1
 * @return bool True when the step finished; false after a database error (try again later).
 */
function swh_merge_orphan_assignees(): bool {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$orphan_rows = $wpdb->get_results(
		"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_ticket_assigned' AND meta_value <> ''"
	);
	// A failed query can come back as an empty array. Copying nothing and then deleting the old keys would lose the assignments.
	if ( ! is_array( $orphan_rows ) || '' !== $wpdb->last_error ) {
		return false;
	}
	foreach ( $orphan_rows as $row ) {
		if ( ! is_object( $row ) || ! isset( $row->post_id, $row->meta_value ) ) {
			continue;
		}
		$pid = is_scalar( $row->post_id ) ? (int) $row->post_id : 0;
		$val = is_scalar( $row->meta_value ) ? (int) $row->meta_value : 0;
		if ( $pid <= 0 || $val <= 0 ) {
			continue;
		}
		if ( 0 === swh_get_int_meta( $pid, '_ticket_assigned_to' ) && false === update_post_meta( $pid, '_ticket_assigned_to', $val ) ) {
			return false; // The target was empty, so false is an error. Keep the old rows: they are the only copy.
		}
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return false !== $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_ticket_assigned'" );
}

/**
 * Ensures the Technician role has all required capabilities (one-time migration).
 *
 * @see swh_ensure_technician_caps()
 */
add_action( 'admin_init', 'swh_ensure_technician_caps' );
/**
 * One-time migration to add missing capabilities to the Technician role.
 *
 * Runs once on admin_init and marks itself complete with the swh_tech_caps_v2 option.
 *
 * @return void
 */
function swh_ensure_technician_caps() {
	// The flag is the flat option written below (see swh_run_upgrade_routine()).
	if ( get_option( 'swh_tech_caps_v2' ) ) {
		return;
	}
	$tech = get_role( 'technician' );
	if ( $tech ) {
		foreach ( array( 'edit_others_posts', 'edit_published_posts', 'publish_posts', 'delete_posts', 'upload_files' ) as $cap ) {
			if ( ! $tech->has_cap( $cap ) ) {
				$tech->add_cap( $cap );
			}
		}
	}
	update_option( 'swh_tech_caps_v2', '1' );
}

/**
 * Deletes every plugin setting: flat options, all `swh_settings_*` groups, shared
 * views and the version marker.
 *
 * @since 4.2.0
 * @return bool False when the group names could not be read, or an option is still there afterwards.
 */
function swh_delete_all_settings(): bool {
	global $wpdb;
	// Found by prefix, so a group added later is never left behind.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$grouped = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'swh_settings_' ) . '%' ) );
	if ( '' !== $wpdb->last_error ) {
		return false; // An empty answer from a failed query would leave every group behind.
	}
	// The backfill event of the ticket versions goes with its flag.
	wp_clear_scheduled_hook( 'swh_seed_missing_versions' );
	// The cached engine answer of the ticket write transactions.
	delete_transient( \SWH\Concurrency\TicketTransaction::TRANSIENT );
	$sentinel = new stdClass();
	$all      = array_merge( swh_get_all_option_keys(), $grouped, array( 'swh_global_views', 'swh_db_version', 'swh_settings_version', 'swh_assignee_merge_v1', 'swh_labels_repaired_v1', 'swh_csat_cleanup_v1', 'swh_csat_cleanup_failures', 'swh_version_seeded_v1', 'swh_damaged_attachment_lists' ) );
	// The Tools group holds "delete data on uninstall". It goes last, and only when everything
	// else is gone, so that a retry of the uninstall still knows it was asked to run. The flat
	// copy goes before the group, and the group stays if the flat copy does.
	$last = array( 'swh_delete_on_uninstall', 'swh_settings_tools' );
	$left = false;
	foreach ( array( array_diff( $all, $last ), $last ) as $batch ) {
		if ( $left ) {
			return false;
		}
		foreach ( array_unique( $batch ) as $opt ) {
			if ( is_string( $opt ) ) {
				delete_option( $opt );
				$left = $left || get_option( $opt, $sentinel ) !== $sentinel;
				if ( $left && $batch === $last ) {
					break;
				}
			}
		}
	}
	return ! $left;
}

/**
 * Resets every plugin setting to its default, in both the flat options and the
 * `swh_settings_*` groups.
 *
 * Writes the defaults at once. If that were left to the next request, the settings
 * migration would find no flat options and leave most groups empty.
 *
 * @since 4.2.0
 * @return bool False when the settings could not be deleted. The defaults are not written then.
 */
function swh_reset_settings(): bool {
	if ( ! swh_delete_all_settings() ) {
		return false;
	}
	foreach ( swh_get_defaults() as $key => $val ) {
		add_option( $key, $val );
	}
	( new \SWH\Settings\Migration() )->run();
	swh_run_upgrade_routine();
	return true;
}

/**
 * Tells whether the uploads folder holds anything besides the two protection files.
 *
 * @since 4.2.1
 * @param string $dir Real path of `uploads/swh-helpdesk`.
 * @return bool True when a file or folder is left, or when the folder cannot be read.
 */
function swh_uploads_folder_has_files( string $dir ): bool {
	$entries = scandir( $dir );
	if ( false === $entries ) {
		return true; // Unreadable: keep the guards.
	}
	return array() !== array_diff( $entries, array( '.', '..', '.htaccess', 'index.php' ) );
}

/**
 * Runs on plugin uninstall: deletes all tickets, files, options, cron events,
 * and the Technician role if the delete-on-uninstall setting is enabled.
 *
 * @return void
 */
function swh_uninstall() {
	if ( 'yes' !== swh_get_option( 'tools', 'delete_on_uninstall' ) ) {
		return;
	}
	// Delete all tickets and their files.
	$files_left = false;
	try {
		foreach ( swh_find_ticket_ids_in_any_status() as $ticket_id ) {
			if ( ! swh_delete_ticket_and_files( $ticket_id ) ) {
				$files_left = true;
			}
		}
	} catch ( RuntimeException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the message below points to this log.
		error_log( 'Simple WP Helpdesk: uninstall stopped. ' . $e->getMessage() );
		// Ending the request here keeps the plugin, so the admin can try again. WordPress
		// has already forgotten the uninstall hook; activating the plugin restores it.
		wp_die( esc_html__( 'A database error stopped the deletion of the helpdesk data. Some tickets or files may be left, and the plugin was not removed. To try again, activate the plugin, deactivate it, and delete it once more. Check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' ) );
	}
	// Personal views live in user meta. The keys carry no site prefix, so one call covers every
	// user on the network; on multisite no other site's helpdesk keeps its own copy.
	foreach ( array( \SWH\Views\ViewsRepository::META_PERSONAL, \SWH\Views\ViewsRepository::META_HIDDEN_GLOBALS, \SWH\Views\ViewsRepository::META_DEFAULT_VIEW ) as $view_meta_key ) {
		delete_metadata( 'user', 0, $view_meta_key, '', true );
	}
	// Ticket categories. The taxonomy is not registered this late in an uninstall request.
	if ( ! taxonomy_exists( 'helpdesk_category' ) ) {
		swh_register_ticket_taxonomy();
	}
	$category_ids = get_terms(
		array(
			'taxonomy'   => 'helpdesk_category',
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);
	foreach ( is_array( $category_ids ) ? $category_ids : array() as $category_id ) {
		$deleted = wp_delete_term( (int) $category_id, 'helpdesk_category' );
		if ( true !== $deleted && ! is_int( $deleted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the uninstall goes on.
			error_log( 'Simple WP Helpdesk: uninstall could not delete category ' . (int) $category_id . '.' );
		}
	}
	// Clear cron hooks (defensive; deactivation may have been skipped).
	wp_clear_scheduled_hook( 'swh_autoclose_event' );
	wp_clear_scheduled_hook( 'swh_retention_tickets_event' );
	wp_clear_scheduled_hook( 'swh_retention_attachments_event' );
	wp_clear_scheduled_hook( 'swh_sla_check_event' );
	wp_clear_scheduled_hook( 'swh_webhook_dispatch' );
	wp_clear_scheduled_hook( 'swh_seed_missing_versions' );
	wp_clear_scheduled_hook( 'swh_hourly_maintenance_event' );
	wp_clear_scheduled_hook( 'swh_daily_autoclose_event' );
	// Remove upload protection files and directory.
	// Paths are derived entirely from wp_get_upload_dir() + hardcoded suffixes — not user input.
	// Every folder a ticket file can be in (see swh_file_search_dirs()), so none is left half-open.
	foreach ( swh_file_search_dirs() as $uploads_base ) {
		$swh_dir = trailingslashit( $uploads_base ) . 'swh-helpdesk';
		// A link could lead anywhere: the guard files and the folder are removed only inside the tree.
		if ( is_link( $swh_dir ) ) {
			continue;
		}
		$real_swh_dir = realpath( $swh_dir );
		if ( ! $real_swh_dir ) {
			continue;
		}
		// Decide from what is on disk, not from this call alone: a retry after a partial failure
		// starts with $files_left false, but the file that could not be deleted is still there.
		$folder_has_files = swh_uploads_folder_has_files( $real_swh_dir );
		if ( $folder_has_files ) {
			$files_left = true;
		}
		if ( $folder_has_files || $files_left ) {
			// A file could not be deleted. Without these two files the folder would be open to the web.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; says why the folder was kept.
			error_log( 'Simple WP Helpdesk: files are left in ' . $real_swh_dir . '; folder protection kept.' );
			continue;
		}
		$htaccess = $real_swh_dir . DIRECTORY_SEPARATOR . '.htaccess';
		$index    = $real_swh_dir . DIRECTORY_SEPARATOR . 'index.php';
		// Confirm files are within the expected directory before removing.
		if ( str_starts_with( $htaccess, $real_swh_dir ) && file_exists( $htaccess ) ) {
			// Path validated via realpath() + str_starts_with() — not user input.
			@unlink( $htaccess ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- path validated above. nosemgrep: php.lang.security.unlink-use.unlink-use
		}
		if ( str_starts_with( $index, $real_swh_dir ) && file_exists( $index ) ) {
			// Path validated via realpath() + str_starts_with() — not user input.
			@unlink( $index ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- path validated above. nosemgrep: php.lang.security.unlink-use.unlink-use
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $real_swh_dir );
	}
	// Delete rate-limit options and transients.
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'swh\_rl\_%' OR option_name LIKE '\_swh\_rl\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_swh\_%' OR option_name LIKE '_transient_timeout_swh\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	// Outbound webhooks: subscriptions (they hold signing secrets), the pause threshold and
	// every state option, including ones left by an entry that no longer parses.
	$webhooks_purged = \SWH\Webhooks\Subscriptions::purge_all();
	// Deliveries hold ticket data. Those of deleted tickets are gone already; this takes the rest.
	$deliveries_purged = \SWH\Webhooks\Deliveries::delete_all();
	if ( ! ( $webhooks_purged && $deliveries_purged ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the message below points to this log.
		error_log( 'Simple WP Helpdesk: uninstall stopped. The webhook data could not be deleted.' );
		wp_die(
			$files_left
				? esc_html__( 'A database error stopped the deletion of the webhook data. The tickets are deleted, but some files are left in the uploads folder, and some webhook settings or delivery records are left. The plugin was not removed. To try again, activate the plugin, deactivate it, and delete it once more. Check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' )
				: esc_html__( 'A database error stopped the deletion of the webhook data. The tickets and files are deleted, but some webhook settings or delivery records are left, and the plugin was not removed. To try again, activate the plugin, deactivate it, and delete it once more. Check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' )
		);
	}
	// Delete migration flags.
	delete_option( 'swh_tech_caps_v2' );
	delete_option( 'swh_comment_type_migrated' );
	delete_option( 'swh_comment_type_v2' );
	// Reassign technician users to default role before removing role.
	$techs = get_users( array( 'role' => 'technician' ) );
	foreach ( $techs as $tech ) {
		$default_role = get_option( 'default_role', 'subscriber' );
		$tech->set_role( is_string( $default_role ) && '' !== $default_role ? $default_role : 'subscriber' );
	}
	remove_role( 'technician' );
	if ( ! swh_delete_all_settings() ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the message below points to this log.
		error_log( 'Simple WP Helpdesk: uninstall stopped. The settings could not be deleted.' );
		wp_die(
			$files_left
				? esc_html__( 'A database error stopped the deletion of the helpdesk settings. The tickets are deleted, but some files are left in the uploads folder, and some settings are left. The plugin was not removed. To try again, activate the plugin, deactivate it, and delete it once more. Check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' )
				: esc_html__( 'A database error stopped the deletion of the helpdesk settings. The tickets and files are deleted, but some settings are left, and the plugin was not removed. To try again, activate the plugin, deactivate it, and delete it once more. Check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' )
		);
	}
}

/**
 * Loads the plugin text domain for translations.
 *
 * @see swh_load_textdomain()
 */
add_action( 'init', 'swh_load_textdomain' );
/**
 * Loads the plugin text domain for translations.
 *
 * @return void
 */
function swh_load_textdomain() {
	load_plugin_textdomain( 'simple-wp-helpdesk', false, dirname( plugin_basename( SWH_PLUGIN_FILE ) ) . '/languages' );
}

/**
 * Registers the helpdesk_ticket custom post type.
 *
 * @see swh_register_ticket_cpt()
 */
add_action( 'init', 'swh_register_ticket_cpt' );
/**
 * Registers the helpdesk_ticket custom post type.
 *
 * @return void
 */
function swh_register_ticket_cpt() {
	register_post_type(
		'helpdesk_ticket',
		array(
			'labels'          => array(
				'name'               => __( 'Tickets', 'simple-wp-helpdesk' ),
				'singular_name'      => __( 'Ticket', 'simple-wp-helpdesk' ),
				'add_new_item'       => __( 'Add New Ticket', 'simple-wp-helpdesk' ),
				'edit_item'          => __( 'Edit Ticket', 'simple-wp-helpdesk' ),
				'all_items'          => __( 'Tickets', 'simple-wp-helpdesk' ),
				'view_item'          => __( 'View Ticket', 'simple-wp-helpdesk' ),
				'search_items'       => __( 'Search Tickets', 'simple-wp-helpdesk' ),
				'not_found'          => __( 'No tickets found.', 'simple-wp-helpdesk' ),
				'not_found_in_trash' => __( 'No tickets found in Trash.', 'simple-wp-helpdesk' ),
				'menu_name'          => __( 'Tickets', 'simple-wp-helpdesk' ),
			),
			'public'          => false,
			'show_ui'         => true,
			'menu_icon'       => SWH_MENU_ICON,
			'supports'        => array( 'title', 'editor' ),
			'capability_type' => 'post',
		)
	);
}

/**
 * Registers the helpdesk_category taxonomy.
 *
 * @see swh_register_ticket_taxonomy()
 */
add_action( 'init', 'swh_register_ticket_taxonomy' );
/**
 * Registers the helpdesk_category hierarchical taxonomy for helpdesk_ticket posts.
 *
 * @since 3.0.0
 * @return void
 */
function swh_register_ticket_taxonomy() {
	register_taxonomy(
		'helpdesk_category',
		'helpdesk_ticket',
		array(
			'labels'            => array(
				'name'          => __( 'Categories', 'simple-wp-helpdesk' ),
				'singular_name' => __( 'Category', 'simple-wp-helpdesk' ),
				'all_items'     => __( 'All Categories', 'simple-wp-helpdesk' ),
				'edit_item'     => __( 'Edit Category', 'simple-wp-helpdesk' ),
				'view_item'     => __( 'View Category', 'simple-wp-helpdesk' ),
				'update_item'   => __( 'Update Category', 'simple-wp-helpdesk' ),
				'add_new_item'  => __( 'Add New Category', 'simple-wp-helpdesk' ),
				'new_item_name' => __( 'New Category Name', 'simple-wp-helpdesk' ),
				'search_items'  => __( 'Search Categories', 'simple-wp-helpdesk' ),
				'not_found'     => __( 'No categories found.', 'simple-wp-helpdesk' ),
				'menu_name'     => __( 'Categories', 'simple-wp-helpdesk' ),
			),
			'hierarchical'      => true,
			'show_ui'           => true,
			'show_in_menu'      => true,
			'show_admin_column' => true,
			'show_in_rest'      => false,
			'rewrite'           => false,
			'query_var'         => false,
		)
	);
}

add_action( 'admin_head', 'swh_menu_icon_style' );
/**
 * Correct vertical alignment of the PNG menu icon.
 *
 * WordPress sets padding-top: 6px on .wp-menu-image img for SVG icons,
 * which pushes PNG images too low. Reset it for our CPT menu item only.
 *
 * @return void
 */
function swh_menu_icon_style() {
	echo '<style>#menu-posts-helpdesk_ticket .wp-menu-image img { padding-top: 0 !important; }</style>';
}
