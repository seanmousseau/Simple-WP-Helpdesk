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
	swh_run_upgrade_routine();
	swh_ensure_upload_protection();
}

/**
 * Schedules the plugin's hourly events when they are missing.
 *
 * Called on activation and by the upgrade routine, so that a site that was updated
 * without ever being reactivated (an update does not run the activation hook) still
 * gets them. An event that is already scheduled is left as it is.
 *
 * @since 4.2.0
 * @return void
 */
function swh_ensure_cron_events(): void {
	$events = array(
		'swh_autoclose_event'             => 0,
		'swh_retention_tickets_event'     => 1800,
		'swh_retention_attachments_event' => 3600,
		'swh_sla_check_event'             => 5400,
	);
	foreach ( $events as $hook => $delay ) {
		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + $delay, 'hourly', $hook );
		}
	}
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
 * Runs database upgrade routines and option migrations when the plugin version advances.
 *
 * Hooked to admin_init so it runs automatically after updates. Also called directly
 * from swh_activate() to handle fresh installs.
 *
 * @return void
 */
function swh_run_upgrade_routine() {
	// One-time migration: set comment_type on ALL comments attached to ticket posts.
	// Uses a fresh flag name (v2) so previous broken migration flags don't block it.
	// No WHERE on comment_type — catches NULL, empty, 'comment', or any other value.
	// The flag is the flat option written below. Reading the grouped setting
	// instead never finds it, and the UPDATE would run on every admin request.
	if ( ! get_option( 'swh_comment_type_v2' ) ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->comments} c
             INNER JOIN {$wpdb->posts} p ON c.comment_post_ID = p.ID
             SET c.comment_type = %s
             WHERE p.post_type = %s",
				'helpdesk_reply',
				'helpdesk_ticket'
			)
		);
		update_option( 'swh_comment_type_v2', '1' );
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
	// then delete the orphan rows. Idempotent — guarded by the version compare
	// above and the empty-target check inside the loop.
	if ( version_compare( $db_version, '4.0.2', '<' ) ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$orphan_rows = $wpdb->get_results(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_ticket_assigned' AND meta_value <> ''"
		);
		if ( is_array( $orphan_rows ) ) {
			foreach ( $orphan_rows as $row ) {
				if ( ! is_object( $row ) || ! isset( $row->post_id, $row->meta_value ) ) {
					continue;
				}
				$pid = is_scalar( $row->post_id ) ? (int) $row->post_id : 0;
				$val = is_scalar( $row->meta_value ) ? (int) $row->meta_value : 0;
				if ( $pid <= 0 || $val <= 0 ) {
					continue;
				}
				$existing = swh_get_int_meta( $pid, '_ticket_assigned_to' );
				if ( 0 === $existing ) {
					update_post_meta( $pid, '_ticket_assigned_to', $val );
				}
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_ticket_assigned'" );
	}

	// 4.2.0: sites that were never reactivated since before 3.0 have none of these events.
	swh_ensure_cron_events();

	update_option( 'swh_db_version', SWH_VERSION );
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
 * @return void
 */
function swh_delete_all_settings(): void {
	global $wpdb;
	// Found by prefix, so a group added later is never left behind.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$grouped = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'swh_settings_' ) . '%' ) );
	foreach ( array_merge( swh_get_all_option_keys(), $grouped, array( 'swh_global_views', 'swh_db_version' ) ) as $opt ) {
		if ( is_string( $opt ) ) {
			delete_option( $opt );
		}
	}
}

/**
 * Resets every plugin setting to its default, in both the flat options and the
 * `swh_settings_*` groups.
 *
 * Writes the defaults at once. If that were left to the next request, the settings
 * migration would find no flat options and leave most groups empty.
 *
 * @since 4.2.0
 * @return void
 */
function swh_reset_settings(): void {
	swh_delete_all_settings();
	foreach ( swh_get_defaults() as $key => $val ) {
		add_option( $key, $val );
	}
	( new \SWH\Settings\Migration() )->run();
	swh_run_upgrade_routine();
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
	try {
		foreach ( swh_find_ticket_ids_in_any_status() as $ticket_id ) {
			swh_delete_ticket_and_files( $ticket_id );
		}
	} catch ( RuntimeException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the message below points to this log.
		error_log( 'Simple WP Helpdesk: uninstall stopped. ' . $e->getMessage() );
		// Ending the request here keeps the plugin, so the admin can try again. WordPress
		// has already forgotten the uninstall hook; activating the plugin restores it.
		wp_die( esc_html__( 'A database error stopped the deletion of the helpdesk data. Some tickets or files may be left, and the plugin was not removed. To try again, activate the plugin, deactivate it, and delete it once more. Check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' ) );
	}
	// Clear cron hooks (defensive; deactivation may have been skipped).
	wp_clear_scheduled_hook( 'swh_autoclose_event' );
	wp_clear_scheduled_hook( 'swh_retention_tickets_event' );
	wp_clear_scheduled_hook( 'swh_retention_attachments_event' );
	wp_clear_scheduled_hook( 'swh_sla_check_event' );
	wp_clear_scheduled_hook( 'swh_webhook_dispatch' );
	wp_clear_scheduled_hook( 'swh_hourly_maintenance_event' );
	wp_clear_scheduled_hook( 'swh_daily_autoclose_event' );
	// Remove upload protection files and directory.
	// Paths are derived entirely from wp_get_upload_dir() + hardcoded suffixes — not user input.
	$upload_dir   = wp_get_upload_dir();
	$swh_dir      = trailingslashit( $upload_dir['basedir'] ) . 'swh-helpdesk';
	$real_swh_dir = realpath( $swh_dir );
	if ( $real_swh_dir ) {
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
	\SWH\Webhooks\Subscriptions::purge_all();
	// Deliveries hold ticket data. Those of deleted tickets are gone already; this takes the rest.
	\SWH\Webhooks\Deliveries::delete_all();
	// Delete migration flags.
	delete_option( 'swh_tech_caps_v2' );
	delete_option( 'swh_comment_type_migrated' );
	delete_option( 'swh_comment_type_v2' );
	// Reassign technician users to default role before removing role.
	$techs = get_users( array( 'role' => 'technician' ) );
	foreach ( $techs as $tech ) {
		$tech->set_role( get_option( 'default_role', 'subscriber' ) );
	}
	remove_role( 'technician' );
	swh_delete_all_settings();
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
