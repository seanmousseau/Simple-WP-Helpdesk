<?php
/**
 * Settings page: render, save handler, asset enqueue, and field helper.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders a settings field (text input or textarea) with a reset-to-default link.
 *
 * @since 2.0.0
 * @param string               $name The option name / input name attribute.
 * @param array<string, mixed> $defs The defaults array from swh_get_defaults().
 * @param string               $type Field type: 'text' (default) or 'textarea'.
 * @return void
 */
function swh_field( $name, $defs, $type = 'text' ) {
	$default = isset( $defs[ $name ] ) && is_scalar( $defs[ $name ] ) ? (string) $defs[ $name ] : '';
	$val     = swh_get_string_option( $name, $default );
	if ( 'textarea' === $type ) {
		echo '<textarea name="' . esc_attr( $name ) . '" rows="4" class="large-text" data-default="' . esc_attr( $default ) . '" data-field-name="' . esc_attr( $name ) . '">' . esc_textarea( $val ) . '</textarea>';
	} else {
		echo '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $val ) . '" class="regular-text" style="width:100%; max-width:500px;" data-default="' . esc_attr( $default ) . '" data-field-name="' . esc_attr( $name ) . '">';
	}
	echo '<br><a href="#" class="swh-reset-field" style="font-size:12px; color:#d63638;">' . esc_html__( 'Reset to default', 'simple-wp-helpdesk' ) . '</a>';
}

// Frontend CSS and JS are enqueued inside swh_ticket_frontend() only when the shortcode is rendered.

/**
 * Hooks into admin_enqueue_scripts to enqueue admin CSS and JS.
 *
 * @since 2.0.0
 * @see swh_enqueue_admin_assets()
 */
add_action( 'admin_enqueue_scripts', 'swh_enqueue_admin_assets' );
/**
 * Enqueues admin CSS and JS on the helpdesk settings page.
 *
 * @since 2.0.0
 * @param string $hook The current admin page hook suffix.
 * @return void
 */
function swh_enqueue_admin_assets( $hook ) {
	$is_settings = ( 'helpdesk_ticket_page_swh-settings' === $hook );
	$is_editor   = in_array( $hook, array( 'post.php', 'post-new.php' ), true );

	if ( $is_editor ) {
		$screen    = get_current_screen();
		$is_editor = $screen && 'helpdesk_ticket' === $screen->post_type;
	}

	if ( ! $is_settings && ! $is_editor ) {
		return;
	}

	add_filter(
		'admin_body_class',
		function ( $classes ) {
			$theme = swh_admin_color_is_dark() ? 'dark' : 'light';
			return $classes . ' swh-helpdesk-admin swh-admin-theme-' . $theme;
		}
	);

	wp_enqueue_style( 'swh-shared', SWH_PLUGIN_URL . 'assets/swh-shared.css', array(), SWH_VERSION );
	wp_enqueue_style( 'swh-admin', SWH_PLUGIN_URL . 'assets/swh-admin.css', array( 'swh-shared' ), SWH_VERSION );
	if ( is_rtl() ) {
		wp_enqueue_style( 'swh-rtl', SWH_PLUGIN_URL . 'assets/swh-rtl.css', array( 'swh-admin' ), SWH_VERSION );
	}
	swh_enqueue_toast_script();
	wp_enqueue_script( 'swh-admin', SWH_PLUGIN_URL . 'assets/swh-admin.js', array( 'swh-toast' ), SWH_VERSION, true );
	wp_localize_script(
		'swh-admin',
		'swhAdmin',
		array(
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			'testEmailNonce' => wp_create_nonce( 'swh_test_email_nonce' ),
			'i18n'           => array(
				/* translators: Placeholder text shown inside the canned response title input field. */
				'cannedTitlePlaceholder' => __( 'Response title...', 'simple-wp-helpdesk' ),
				'cannedTitleAriaLabel'   => __( 'Canned response title', 'simple-wp-helpdesk' ),
				'cannedBodyAriaLabel'    => __( 'Canned response body', 'simple-wp-helpdesk' ),
				'removeLabel'            => __( 'Remove', 'simple-wp-helpdesk' ),
				'testEmailSending'       => __( 'Sending…', 'simple-wp-helpdesk' ),
				/* translators: Shown after a test email is successfully dispatched. */
				'testEmailSuccess'       => __( 'Test email sent successfully.', 'simple-wp-helpdesk' ),
				'testEmailError'         => __( 'Failed to send test email.', 'simple-wp-helpdesk' ),
				'testEmailNetworkError'  => __( 'Network error. Please try again.', 'simple-wp-helpdesk' ),
				/* translators: Accessible label for the dismiss button on a toast notification. */
				'dismissNotification'    => __( 'Dismiss notification', 'simple-wp-helpdesk' ),
				/* translators: Brief success message shown in a toast after settings are saved. */
				'settingsSaved'          => __( 'Settings saved successfully.', 'simple-wp-helpdesk' ),
			),
		)
	);
}

/**
 * Hooks into admin_menu to register the Helpdesk Settings submenu page.
 *
 * @since 2.0.0
 * @see swh_register_settings_page()
 */
add_action( 'admin_menu', 'swh_register_settings_page' );
/**
 * Registers the Helpdesk Settings submenu page under the Tickets post type menu.
 *
 * @since 2.0.0
 * @return void
 */
function swh_register_settings_page() {
	add_submenu_page( 'edit.php?post_type=helpdesk_ticket', __( 'Helpdesk Settings', 'simple-wp-helpdesk' ), __( 'Settings', 'simple-wp-helpdesk' ), 'manage_options', 'swh-settings', 'swh_render_settings_page' );
}

/**
 * Logs why a deletion stopped, and returns to the Tools tab with an error notice.
 *
 * @since 4.2.0
 * @param RuntimeException      $e          What went wrong.
 * @param string                $notice     Notice key: `delete_failed`, or `reset_incomplete` once the tickets are gone.
 * @param array<string, string> $files_left Query args that carry the "files may remain" flag, if set.
 * @return never
 */
function swh_redirect_deletion_failed( RuntimeException $e, string $notice = 'delete_failed', array $files_left = array() ): void {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the notice points to this log.
	error_log( 'Simple WP Helpdesk: deletion stopped. ' . $e->getMessage() );
	wp_safe_redirect(
		add_query_arg(
			array(
				'swh_notice' => $notice,
				'swh_tab'    => 'tab-tools',
			) + $files_left,
			admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' )
		)
	);
	exit;
}

/**
 * Hooks into admin_init to process the settings form POST and save options.
 *
 * @since 2.0.0
 * @see swh_handle_settings_save()
 */
add_action( 'admin_init', 'swh_handle_settings_save' );
/**
 * Processes the settings form submission and saves options, then redirects back.
 *
 * Runs on admin_init. Handles both the main form and the Tools form (separate nonces).
 * Never put redirect logic in the render callback.
 *
 * @since 2.0.0
 * @return void
 */
function swh_handle_settings_save() {
	// Only process on the settings page.
    // phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ( ! isset( $_POST['swh_save_settings'] ) && ! isset( $_POST['swh_gdpr_delete'] ) && ! isset( $_POST['swh_purge_tickets'] ) && ! isset( $_POST['swh_factory_reset'] ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$defs         = swh_get_defaults();
	$options_list = swh_get_all_option_keys();
	$integer_opts = array( 'swh_autoclose_days', 'swh_max_upload_size', 'swh_max_upload_count', 'swh_retention_attachments_days', 'swh_retention_tickets_days', 'swh_ticket_page_id', 'swh_token_expiration_days', 'swh_sla_warn_hours', 'swh_sla_breach_hours' );

	// Set when an attachment list could not be read, so that files may remain.
	$files_left = array();

	// GDPR specific client delete.
	if ( isset( $_POST['swh_gdpr_delete'], $_POST['swh_danger_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_danger_nonce'] ) ? $_POST['swh_danger_nonce'] : '' ) ), 'swh_danger_action' ) ) {
		$gdpr_email = isset( $_POST['swh_gdpr_email'] ) && is_string( $_POST['swh_gdpr_email'] ) ? sanitize_email( wp_unslash( $_POST['swh_gdpr_email'] ) ) : '';
		if ( $gdpr_email ) {
			try {
				$ticket_ids = swh_find_client_ticket_ids( $gdpr_email );
				$count      = count( $ticket_ids );
				foreach ( $ticket_ids as $ticket_id ) {
					if ( ! swh_delete_ticket_and_files( $ticket_id ) ) {
						$files_left = array( 'swh_files_left' => '1' );
					}
				}
			} catch ( RuntimeException $e ) {
				swh_redirect_deletion_failed( $e );
			}
			wp_safe_redirect(
				add_query_arg(
					array(
						'swh_notice' => 'gdpr_done',
						'swh_count'  => $count,
						'swh_email'  => rawurlencode( $gdpr_email ),
						'swh_tab'    => 'tab-tools',
					) + $files_left,
					admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' )
				)
			);
			exit;
		} else {
			wp_safe_redirect(
				add_query_arg(
					array(
						'swh_notice' => 'gdpr_fail',
						'swh_tab'    => 'tab-tools',
					),
					admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' )
				)
			);
			exit;
		}
	}

	// Mass executions.
	if ( isset( $_POST['swh_purge_tickets'], $_POST['swh_danger_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_danger_nonce'] ) ? $_POST['swh_danger_nonce'] : '' ) ), 'swh_danger_action' ) ) {
		try {
			foreach ( swh_find_ticket_ids_in_any_status() as $ticket_id ) {
				if ( ! swh_delete_ticket_and_files( $ticket_id ) ) {
					$files_left = array( 'swh_files_left' => '1' );
				}
			}
		} catch ( RuntimeException $e ) {
			swh_redirect_deletion_failed( $e );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'swh_notice' => 'purged',
					'swh_tab'    => 'tab-tools',
				) + $files_left,
				admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' )
			)
		);
		exit;
	}

	if ( isset( $_POST['swh_factory_reset'], $_POST['swh_danger_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_danger_nonce'] ) ? $_POST['swh_danger_nonce'] : '' ) ), 'swh_danger_action' ) ) {
		try {
			foreach ( swh_find_ticket_ids_in_any_status() as $ticket_id ) {
				if ( ! swh_delete_ticket_and_files( $ticket_id ) ) {
					$files_left = array( 'swh_files_left' => '1' );
				}
			}
		} catch ( RuntimeException $e ) {
			swh_redirect_deletion_failed( $e );
		}
		// Webhook subscriptions hold signing secrets and are not in the defaults list.
		// Both run even when the first fails, so as much as possible is removed; the result says whether all of it went.
		$webhooks_purged   = \SWH\Webhooks\Subscriptions::purge_all();
		$deliveries_purged = \SWH\Webhooks\Deliveries::delete_all();
		if ( ! ( $webhooks_purged && $deliveries_purged ) ) {
			swh_redirect_deletion_failed( new RuntimeException( 'Webhook data could not be fully deleted.' ), 'reset_incomplete', $files_left );
		}
		if ( ! swh_reset_settings() ) {
			swh_redirect_deletion_failed( new RuntimeException( 'Settings could not be reset.' ), 'reset_incomplete', $files_left );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'swh_notice' => 'reset',
					'swh_tab'    => 'tab-tools',
				) + $files_left,
				admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' )
			)
		);
		exit;
	}

	// SAVE TOOLS/RETENTION SETTINGS (separate form with its own nonce).
	if ( isset( $_POST['swh_save_settings'], $_POST['swh_tools_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_tools_nonce'] ) ? $_POST['swh_tools_nonce'] : '' ) ), 'swh_save_tools_action' ) ) {
		swh_set_option( 'tools', 'retention_attachments_days', isset( $_POST['swh_retention_attachments_days'] ) && is_scalar( $_POST['swh_retention_attachments_days'] ) ? absint( $_POST['swh_retention_attachments_days'] ) : 0 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		swh_set_option( 'tools', 'retention_tickets_days', isset( $_POST['swh_retention_tickets_days'] ) && is_scalar( $_POST['swh_retention_tickets_days'] ) ? absint( $_POST['swh_retention_tickets_days'] ) : 0 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		swh_set_option( 'tools', 'delete_on_uninstall', isset( $_POST['swh_delete_on_uninstall'] ) ? 'yes' : 'no' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'swh_notice' => 'saved',
					'swh_tab'    => 'tab-tools',
				),
				admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' )
			)
		);
		exit;
	}

	// SAVE GENERAL SETTINGS (main form).
	if ( isset( $_POST['swh_save_settings'], $_POST['swh_settings_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_settings_nonce'] ) ? $_POST['swh_settings_nonce'] : '' ) ), 'swh_save_settings_action' ) ) {
		if ( ! isset( $_POST['swh_restrict_to_assigned'] ) ) {
			swh_set_option( 'routing', 'restrict_to_assigned', 'no' );
		}
		$violet_on = isset( $_POST['swh_use_violet_theme'] );
		swh_set_option( 'general', 'use_violet_theme', $violet_on );
		// CSAT enable/disable (v4.0.3 #471) — checkbox: absent = disabled.
		// Text fields (prompt/thanks/skip_label) are saved by the generic loop below.
		$csat_on = isset( $_POST['swh_csat_enabled'] );
		swh_set_option( 'portal', 'csat_enabled', $csat_on );
		// API access audit log toggle (v4.1.0 Phase 9 #369) — checkbox: absent = disabled.
		// Disabling the toggle does NOT delete existing _swh_api_access_log meta on
		// tickets; operators can re-enable and see prior entries. See
		// docs/internal/config-reference.md.
		$api_audit_on = isset( $_POST['swh_api_audit_log_enabled'] );
		swh_set_option( 'integrations', 'api_audit_log_enabled', $api_audit_on );
		$active_tab = isset( $_POST['swh_active_tab'] ) && is_string( $_POST['swh_active_tab'] ) ? sanitize_key( $_POST['swh_active_tab'] ) : 'tab-general';
		// Options excluded from the generic save loop (handled separately or by the Tools form).
		$tools_only = array( 'swh_retention_attachments_days', 'swh_retention_tickets_days', 'swh_delete_on_uninstall', 'swh_canned_responses', 'swh_ticket_templates', 'swh_assignment_rules' );

		// Set when a statuses or priorities list is refused because two labels mean the same thing (#599).
		$collision = array();
		foreach ( $options_list as $opt ) {
			if ( in_array( $opt, $tools_only, true ) || ! isset( $_POST[ $opt ] ) ) {
				continue;
			}
			if ( in_array( $opt, $integer_opts, true ) ) {
				$val = is_scalar( $_POST[ $opt ] ) ? absint( $_POST[ $opt ] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			} elseif ( strpos( $opt, '_body' ) !== false ) {
				$val = is_string( $_POST[ $opt ] ) ? wp_kses_post( wp_unslash( $_POST[ $opt ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			} elseif ( 'swh_email_logo_url' === $opt ) {
				$val = is_string( $_POST[ $opt ] ) ? esc_url_raw( wp_unslash( $_POST[ $opt ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			} elseif ( 'swh_portal_theme' === $opt ) {
				$raw = is_string( $_POST[ $opt ] ) ? sanitize_key( wp_unslash( $_POST[ $opt ] ) ) : 'auto'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$val = in_array( $raw, array( 'auto', 'light', 'dark' ), true ) ? $raw : 'auto';
			} elseif ( 'swh_admin_theme' === $opt ) {
				$raw = is_string( $_POST[ $opt ] ) ? sanitize_key( wp_unslash( $_POST[ $opt ] ) ) : 'light'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$val = in_array( $raw, array( 'auto', 'light', 'dark' ), true ) ? $raw : 'light';
			} else {
				$val = is_string( $_POST[ $opt ] ) ? sanitize_text_field( wp_unslash( $_POST[ $opt ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			}
			if ( in_array( $opt, array( 'swh_ticket_statuses', 'swh_ticket_priorities' ), true ) && is_string( $val ) ) {
				$pair = swh_find_label_collision( $val );
				if ( null !== $pair ) {
					// Keep the stored list; tell the admin which two labels collide.
					$collision = array() === $collision
						? array(
							'swh_notice'     => 'label_collision',
							'swh_label_list' => 'swh_ticket_statuses' === $opt ? 'statuses' : 'priorities',
							'swh_label_a'    => rawurlencode( $pair[0] ),
							'swh_label_b'    => rawurlencode( $pair[1] ),
						)
						// Both lists were refused: the notice names the lists, not the pairs.
						: array(
							'swh_notice'     => 'label_collision',
							'swh_label_list' => 'both',
						);
					continue;
				}
			}
			$entry = \SWH\Settings\Migration::group_for( $opt );
			if ( null !== $entry ) {
				swh_set_option( $entry[0], $entry[1], $val );
			} else {
				update_option( $opt, $val );
			}
		}
		// Save canned responses (structured option, not part of $options_list).
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in loop below.
		$raw_titles = isset( $_POST['swh_canned_titles'] ) ? (array) wp_unslash( $_POST['swh_canned_titles'] ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in loop below.
		$raw_bodies = isset( $_POST['swh_canned_bodies'] ) ? (array) wp_unslash( $_POST['swh_canned_bodies'] ) : array();
		$canned     = array();
		foreach ( $raw_titles as $ci => $raw_title ) {
			$ctitle = is_string( $raw_title ) ? sanitize_text_field( $raw_title ) : '';
			$cbody  = isset( $raw_bodies[ $ci ] ) && is_string( $raw_bodies[ $ci ] ) ? wp_kses_post( $raw_bodies[ $ci ] ) : '';
			if ( '' !== $ctitle ) {
				$canned[] = array(
					'title' => $ctitle,
					'body'  => $cbody,
				);
			}
		}
		swh_set_option( 'tools', 'canned_responses', $canned );

		// Save ticket templates (structured option, not part of $options_list).
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in loop below.
		$raw_tmpl_labels = isset( $_POST['swh_tmpl_labels'] ) ? (array) wp_unslash( $_POST['swh_tmpl_labels'] ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in loop below.
		$raw_tmpl_bodies = isset( $_POST['swh_tmpl_bodies'] ) ? (array) wp_unslash( $_POST['swh_tmpl_bodies'] ) : array();
		$templates       = array();
		foreach ( $raw_tmpl_labels as $ti => $raw_label ) {
			$tlabel = is_string( $raw_label ) ? sanitize_text_field( $raw_label ) : '';
			$tbody  = isset( $raw_tmpl_bodies[ $ti ] ) && is_string( $raw_tmpl_bodies[ $ti ] ) ? sanitize_textarea_field( $raw_tmpl_bodies[ $ti ] ) : '';
			if ( '' !== $tlabel ) {
				$templates[] = array(
					'label' => $tlabel,
					'body'  => $tbody,
				);
			}
		}
		swh_set_option( 'tools', 'ticket_templates', $templates );

		// Save assignment rules (array of {category_term_id, assignee_user_id}).
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by absint() in loop below.
		$raw_rule_cats = isset( $_POST['swh_rule_category'] ) ? (array) wp_unslash( $_POST['swh_rule_category'] ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by absint() in loop below.
		$raw_rule_users = isset( $_POST['swh_rule_assignee'] ) ? (array) wp_unslash( $_POST['swh_rule_assignee'] ) : array();
		$rules          = array();
		foreach ( $raw_rule_cats as $ri => $raw_cat ) {
			$cat_id  = is_scalar( $raw_cat ) ? absint( $raw_cat ) : 0;
			$user_id = isset( $raw_rule_users[ $ri ] ) && is_scalar( $raw_rule_users[ $ri ] ) ? absint( $raw_rule_users[ $ri ] ) : 0;
			if ( $cat_id > 0 && $user_id > 0 ) {
				$rules[] = array(
					'category_term_id' => $cat_id,
					'assignee_user_id' => $user_id,
				);
			}
		}
		swh_set_option( 'routing', 'assignment_rules', $rules );

		wp_safe_redirect(
			add_query_arg(
				array_merge(
					array(
						'swh_notice' => 'saved',
						'swh_tab'    => $active_tab,
					),
					$collision
				),
				admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' )
			)
		);
		exit;
	}
}

/**
 * Finds two entries of a comma-separated label list that normalize alike.
 *
 * "In Progress" and "in_progress" are one status to the REST API and the inbox, so a list
 * holding both cannot work. The settings save refuses such a list.
 *
 * @since 4.2.1
 * @param string $csv Comma-separated labels.
 * @return array{0: string, 1: string}|null The first colliding pair as typed, or null.
 */
function swh_find_label_collision( string $csv ): ?array {
	$seen = array();
	foreach ( explode( ',', $csv ) as $part ) {
		$label = trim( $part );
		$key   = swh_normalize_label( $label );
		if ( '' === $key ) {
			continue;
		}
		if ( isset( $seen[ $key ] ) ) {
			return array( $seen[ $key ], $label );
		}
		$seen[ $key ] = $label;
	}
	return null;
}

/**
 * Prints the notices that a redirect from the settings handler asks for.
 *
 * When the attachment-list warning is shown, a notice must not also say that all
 * files were deleted: it confirms only the tickets.
 *
 * @since 4.2.0
 * @return void
 */
function swh_render_settings_notices() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only GET params set by server redirect; used only for display.
	if ( ! isset( $_GET['swh_notice'] ) ) {
		return;
	}
	$notice     = sanitize_key( is_string( $_GET['swh_notice'] ) ? $_GET['swh_notice'] : '' );
	$files_left = isset( $_GET['swh_files_left'] );
	if ( $files_left ) {
		echo '<div class="notice notice-warning is-dismissible" role="alert"><p><strong>' . esc_html__( 'Some files may remain. A file of at least one deleted ticket could not be removed, or its attachment list was damaged and could not be read. Check the uploads folder; the PHP error log has the ticket numbers.', 'simple-wp-helpdesk' ) . '</strong></p></div>';
	}
	// 'saved' notice is handled by swhToast() in swh-admin.js (#334); no server-side notice needed.
	if ( 'reset' === $notice ) {
		$text = $files_left
			? __( 'Plugin Factory Reset Complete. All tickets were deleted and settings reverted to default.', 'simple-wp-helpdesk' )
			: __( 'Plugin Factory Reset Complete. All tickets/files purged and settings reverted to default.', 'simple-wp-helpdesk' );
		echo '<div class="updated error notice is-dismissible"><p><strong>' . esc_html( $text ) . '</strong></p></div>';
	} elseif ( 'purged' === $notice ) {
		$text = $files_left
			? __( 'All tickets have been deleted.', 'simple-wp-helpdesk' )
			: __( 'All tickets & files have been successfully purged.', 'simple-wp-helpdesk' );
		echo '<div class="updated error notice is-dismissible"><p><strong>' . esc_html( $text ) . '</strong></p></div>';
	} elseif ( 'gdpr_done' === $notice ) {
		$count = isset( $_GET['swh_count'] ) && is_scalar( $_GET['swh_count'] ) ? absint( $_GET['swh_count'] ) : 0;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_email + rawurldecode constitutes sanitization.
		$gdpr_email = isset( $_GET['swh_email'] ) && is_string( $_GET['swh_email'] ) ? sanitize_email( rawurldecode( wp_unslash( $_GET['swh_email'] ) ) ) : '';
		if ( $files_left ) {
			/* translators: 1: number of tickets deleted, 2: email address */
			$text = sprintf( __( 'Successfully deleted %1$s ticket(s) for %2$s.', 'simple-wp-helpdesk' ), (string) $count, $gdpr_email );
		} else {
			/* translators: 1: number of tickets deleted, 2: email address */
			$text = sprintf( __( 'Successfully deleted %1$s ticket(s) and all associated files for %2$s.', 'simple-wp-helpdesk' ), (string) $count, $gdpr_email );
		}
		echo '<div class="updated error notice is-dismissible"><p><strong>' . esc_html( $text ) . '</strong></p></div>';
	} elseif ( 'delete_failed' === $notice ) {
		echo '<div class="notice notice-error is-dismissible" role="alert"><p><strong>' . esc_html__( 'A database error stopped the deletion. Some tickets or files may be left, and your settings were not changed. Please try again, and check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' ) . '</strong></p></div>';
	} elseif ( 'reset_incomplete' === $notice ) {
		echo '<div class="notice notice-error is-dismissible" role="alert"><p><strong>' . esc_html__( 'All tickets were deleted, but the factory reset stopped before it finished. Some settings or webhook data may already be deleted. Run Factory Reset again, and check the PHP error log if it keeps happening.', 'simple-wp-helpdesk' ) . '</strong></p></div>';
	} elseif ( 'label_collision' === $notice ) {
		$kind = isset( $_GET['swh_label_list'] ) && 'priorities' === $_GET['swh_label_list'] ? 'priorities' : 'statuses';
		$a    = isset( $_GET['swh_label_a'] ) && is_string( $_GET['swh_label_a'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['swh_label_a'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$b    = isset( $_GET['swh_label_b'] ) && is_string( $_GET['swh_label_b'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['swh_label_b'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( isset( $_GET['swh_label_list'] ) && 'both' === $_GET['swh_label_list'] ) {
			$text = __( 'The statuses and the priorities were not saved: each list has two labels that mean the same thing (case, spaces, hyphens and underscores do not count). The earlier lists were kept. Your other settings were saved.', 'simple-wp-helpdesk' );
		} elseif ( 'priorities' === $kind ) {
			/* translators: 1: first label, 2: second label */
			$text = sprintf( __( 'The priorities were not saved: "%1$s" and "%2$s" mean the same priority (case, spaces, hyphens and underscores do not count). The earlier list was kept. Your other settings were saved.', 'simple-wp-helpdesk' ), $a, $b );
		} else {
			/* translators: 1: first label, 2: second label */
			$text = sprintf( __( 'The statuses were not saved: "%1$s" and "%2$s" mean the same status (case, spaces, hyphens and underscores do not count). The earlier list was kept. Your other settings were saved.', 'simple-wp-helpdesk' ), $a, $b );
		}
		echo '<div class="notice notice-error is-dismissible" role="alert"><p><strong>' . esc_html( $text ) . '</strong></p></div>';
	} elseif ( 'gdpr_fail' === $notice ) {
		echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__( 'Please enter a valid email address.', 'simple-wp-helpdesk' ) . '</strong></p></div>';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
}

/**
 * Prints the notice shown when the SLA warning time is not earlier than the breach time.
 *
 * In that case the hourly check skips the warning level (see swh_process_sla_check()),
 * so the admin is told. Nothing is printed when either threshold is off.
 *
 * @since 4.2.1
 * @param int $warn_hours   Warning threshold in hours (0 = off).
 * @param int $breach_hours Breach threshold in hours (0 = off).
 * @return void
 */
function swh_render_sla_order_notice( int $warn_hours, int $breach_hours ): void {
	if ( $warn_hours <= 0 || $breach_hours <= 0 || $warn_hours < $breach_hours ) {
		return;
	}
	echo '<p class="description swh-sla-order-notice" role="status">'
		. esc_html__( 'The warning time is not earlier than the breach time, so tickets get no SLA warning. Use fewer hours for the warning than for the breach.', 'simple-wp-helpdesk' )
		. '</p>';
}

/**
 * Renders the full Helpdesk Settings admin page HTML.
 *
 * Output only — do not place any redirect logic here. Use swh_handle_settings_save() instead.
 *
 * @since 2.0.0
 * @return void
 */
function swh_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$defs = swh_get_defaults();

	swh_render_settings_notices();

	$techs = get_users( array( 'role__in' => array( 'administrator', 'technician' ) ) );
	?>
	<div class="wrap">
		<a class="swh-skip-link" href="#swh-main-content"><?php esc_html_e( 'Skip to settings content', 'simple-wp-helpdesk' ); ?></a>
		<h1>
			<img src="<?php echo esc_url( SWH_ICON_1X ); ?>" alt="" style="width:32px;height:32px;vertical-align:middle;margin-right:6px;border-radius:4px;">
			<?php esc_html_e( 'Helpdesk Settings', 'simple-wp-helpdesk' ); ?>
		</h1>
		<div class="nav-tab-wrapper" id="swh-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Settings Sections', 'simple-wp-helpdesk' ); ?>">
			<button type="button" class="nav-tab nav-tab-active" role="tab" id="swh-tab-general" data-tab="tab-general" aria-selected="true" aria-controls="tab-general" tabindex="0"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span> <?php esc_html_e( 'General', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-routing" data-tab="tab-routing" aria-selected="false" aria-controls="tab-routing" tabindex="-1"><span class="dashicons dashicons-admin-users" aria-hidden="true"></span> <?php esc_html_e( 'Assignment & Routing', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-portal" data-tab="tab-portal" aria-selected="false" aria-controls="tab-portal" tabindex="-1"><span class="dashicons dashicons-admin-customizer" aria-hidden="true"></span> <?php esc_html_e( 'Portal', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-emails" data-tab="tab-emails" aria-selected="false" aria-controls="tab-emails" tabindex="-1"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span> <?php esc_html_e( 'Email Templates', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-messages" data-tab="tab-messages" aria-selected="false" aria-controls="tab-messages" tabindex="-1"><span class="dashicons dashicons-format-chat" aria-hidden="true"></span> <?php esc_html_e( 'Messages', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-spam" data-tab="tab-spam" aria-selected="false" aria-controls="tab-spam" tabindex="-1"><span class="dashicons dashicons-shield" aria-hidden="true"></span> <?php esc_html_e( 'Anti-Spam', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-integrations" data-tab="tab-integrations" aria-selected="false" aria-controls="tab-integrations" tabindex="-1"><span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span> <?php esc_html_e( 'Integrations', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-canned" data-tab="tab-canned" aria-selected="false" aria-controls="tab-canned" tabindex="-1"><span class="dashicons dashicons-text-page" aria-hidden="true"></span> <?php esc_html_e( 'Canned Responses', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab" role="tab" id="swh-tab-templates" data-tab="tab-templates" aria-selected="false" aria-controls="tab-templates" tabindex="-1"><span class="dashicons dashicons-layout" aria-hidden="true"></span> <?php esc_html_e( 'Templates', 'simple-wp-helpdesk' ); ?></button>
			<button type="button" class="nav-tab swh-tab-tools" role="tab" id="swh-tab-tools" data-tab="tab-tools" aria-selected="false" aria-controls="tab-tools" tabindex="-1"><span class="dashicons dashicons-admin-tools" aria-hidden="true"></span> <?php esc_html_e( 'Tools', 'simple-wp-helpdesk' ); ?></button>
		</div>
		<div id="swh-main-content" tabindex="-1">
		<form id="swh-settings-form" method="POST" action="">
			<?php wp_nonce_field( 'swh_save_settings_action', 'swh_settings_nonce' ); ?>
			<input type="hidden" name="swh_active_tab" id="swh_active_tab" value="tab-general">

			<div id="tab-general" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-general" tabindex="0">
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'Ticket Workflow', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table">
						<tr><th scope="row"><?php esc_html_e( 'Custom Priorities', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_ticket_priorities', $defs ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Default Priority', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_default_priority', $defs ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Custom Statuses', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_ticket_statuses', $defs ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Default New Status', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_default_status', $defs ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( '"Resolved" Status', 'simple-wp-helpdesk' ); ?> <br><small>(<?php esc_html_e( 'Triggers Auto-close', 'simple-wp-helpdesk' ); ?>)</small></th><td><?php swh_field( 'swh_resolved_status', $defs ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( '"Closed" Status', 'simple-wp-helpdesk' ); ?> <br><small>(<?php esc_html_e( 'Disables replies', 'simple-wp-helpdesk' ); ?>)</small></th><td><?php swh_field( 'swh_closed_status', $defs ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( '"Re-Opened" Status', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_reopened_status', $defs ); ?></td></tr>
					</table>
				</fieldset>
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'Auto-Close', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table">
						<tr><th scope="row"><?php esc_html_e( 'Auto-Close Days', 'simple-wp-helpdesk' ); ?></th><td><input type="number" name="swh_autoclose_days" value="<?php echo esc_attr( swh_get_string_option( 'swh_autoclose_days', '3' ) ); ?>" style="width:80px;"> <?php esc_html_e( 'days', 'simple-wp-helpdesk' ); ?> <p class="description"><?php esc_html_e( 'If a ticket is Resolved and the user doesn\'t reply in this many days, it automatically closes. Set to 0 to disable.', 'simple-wp-helpdesk' ); ?></p></td></tr>
					</table>
				</fieldset>
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'File Uploads', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table">
						<tr><th scope="row"><?php esc_html_e( 'Max File Upload Size', 'simple-wp-helpdesk' ); ?></th><td><input type="number" name="swh_max_upload_size" value="<?php echo esc_attr( swh_get_string_option( 'swh_max_upload_size', '5' ) ); ?>" style="width:80px;"> <?php esc_html_e( 'MB', 'simple-wp-helpdesk' ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Max Files Per Upload', 'simple-wp-helpdesk' ); ?></th><td><input type="number" name="swh_max_upload_count" value="<?php echo esc_attr( swh_get_string_option( 'swh_max_upload_count', '5' ) ); ?>" style="width:80px;"> <?php esc_html_e( 'files', 'simple-wp-helpdesk' ); ?> <p class="description"><?php esc_html_e( 'Maximum number of files a user can attach per submission. Set to 0 for unlimited.', 'simple-wp-helpdesk' ); ?></p></td></tr>
					</table>
				</fieldset>
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'Appearance', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Visual theme', 'simple-wp-helpdesk' ); ?></th>
							<td>
								<label><input type="checkbox" name="swh_use_violet_theme" value="1" <?php checked( swh_get_option( 'general', 'use_violet_theme', false ) ); ?>>
								<?php esc_html_e( 'Use new Violet theme (preview)', 'simple-wp-helpdesk' ); ?></label>
								<p class="description">
									<?php esc_html_e( 'Updated visual identity for the admin and client portal. Hard-refresh after enabling so the new fonts load.', 'simple-wp-helpdesk' ); ?>
								</p>
							</td>
						</tr>
					</table>
				</fieldset>
			</div>

			<div id="tab-routing" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-routing" tabindex="0" style="display:none;">
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'Routing', 'simple-wp-helpdesk' ); ?></legend>
				<table class="form-table">
					<tr><th scope="row"><?php esc_html_e( 'Default Assignee', 'simple-wp-helpdesk' ); ?></th>
						<td><select name="swh_default_assignee"><option value=""><?php echo '-- ' . esc_html__( 'Unassigned', 'simple-wp-helpdesk' ) . ' --'; ?></option>
						<?php foreach ( $techs as $t ) : ?>
							<option value="<?php echo esc_attr( $t->ID ); ?>" <?php selected( swh_get_option( 'routing', 'default_assignee' ), $t->ID ); ?>><?php echo esc_html( $t->display_name ); ?></option>
						<?php endforeach; ?></select></td>
					</tr>
					<tr><th scope="row"><?php esc_html_e( 'Fallback Alert Email', 'simple-wp-helpdesk' ); ?></th><td><input type="email" name="swh_fallback_email" value="<?php echo esc_attr( swh_get_string_option( 'swh_fallback_email' ) ); ?>" class="regular-text"></td></tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Helpdesk Page', 'simple-wp-helpdesk' ); ?> <br><small>(<?php esc_html_e( 'Client portal destination', 'simple-wp-helpdesk' ); ?>)</small></th>
						<td>
							<?php
							$pages        = get_pages( array( 'post_status' => 'publish' ) );
							$pages        = is_array( $pages ) ? $pages : array();
							$current_page = swh_get_int_option( 'swh_ticket_page_id', 0 );
							?>
							<select name="swh_ticket_page_id">
								<option value="0"><?php echo '-- ' . esc_html__( 'Select a page', 'simple-wp-helpdesk' ) . ' --'; ?></option>
								<?php foreach ( $pages as $page ) : ?>
									<?php
									$shortcode_hints = array();
									foreach ( array(
										'submit_ticket'   => '[submit_ticket]',
										'helpdesk_portal' => '[helpdesk_portal]',
									) as $shortcode => $label ) {
										if ( has_shortcode( $page->post_content, $shortcode ) ) {
											$shortcode_hints[] = $label;
										}
									}
									$page_label = $page->post_title . ( $shortcode_hints ? ' — ' . implode( ' ', $shortcode_hints ) : '' );
									?>
									<option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( $current_page, $page->ID ); ?>><?php echo esc_html( $page_label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'The page clients visit to view their ticket. Use the page containing [helpdesk_portal] if you have a dedicated portal page, or the page containing [submit_ticket] if you use a combined layout. All secure portal links will point here.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Portal Link Expiration', 'simple-wp-helpdesk' ); ?></th>
					<td>
						<input type="number" name="swh_token_expiration_days" value="<?php echo esc_attr( swh_get_string_option( 'swh_token_expiration_days', '90' ) ); ?>" style="width:80px;" min="0">
						<?php esc_html_e( 'days (0 = never expires)', 'simple-wp-helpdesk' ); ?>
						<p class="description"><?php esc_html_e( 'Ticket portal links expire after this many days. Clients can request fresh links via the lookup form.', 'simple-wp-helpdesk' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Restrict Technicians', 'simple-wp-helpdesk' ); ?></th>
					<td>
						<label><input type="checkbox" name="swh_restrict_to_assigned" value="yes" <?php checked( swh_get_option( 'routing', 'restrict_to_assigned', 'no' ), 'yes' ); ?>>
						<?php esc_html_e( 'Technicians can only view tickets assigned to them', 'simple-wp-helpdesk' ); ?></label>
					</td>
				</tr>
				</table>
				</fieldset>
				<fieldset class="swh-settings-group">
				<legend><?php esc_html_e( 'SLA Breach Alerts', 'simple-wp-helpdesk' ); ?></legend>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Warning Threshold', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<input type="number" name="swh_sla_warn_hours" value="<?php echo esc_attr( swh_get_string_option( 'swh_sla_warn_hours', '4' ) ); ?>" style="width:80px;" min="0">
							<?php esc_html_e( 'hours (0 = disabled)', 'simple-wp-helpdesk' ); ?>
							<p class="description"><?php esc_html_e( 'Mark open tickets as "warn" when older than this many hours.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Breach Threshold', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<input type="number" name="swh_sla_breach_hours" value="<?php echo esc_attr( swh_get_string_option( 'swh_sla_breach_hours', '8' ) ); ?>" style="width:80px;" min="0">
							<?php esc_html_e( 'hours (0 = disabled)', 'simple-wp-helpdesk' ); ?>
							<p class="description"><?php esc_html_e( 'Mark open tickets as "breach" and send alert when older than this many hours.', 'simple-wp-helpdesk' ); ?></p>
							<?php swh_render_sla_order_notice( swh_get_int_option( 'swh_sla_warn_hours', 4 ), swh_get_int_option( 'swh_sla_breach_hours', 8 ) ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Alert Recipient', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<input type="email" name="swh_sla_notify_email" value="<?php echo esc_attr( swh_get_string_option( 'swh_sla_notify_email' ) ); ?>" class="regular-text">
							<p class="description"><?php esc_html_e( 'Leave blank to use the default admin/assignee email.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
				</table>
				</fieldset>
				<fieldset class="swh-settings-group">
				<legend><?php esc_html_e( 'Auto-Assignment Rules', 'simple-wp-helpdesk' ); ?></legend>
				<p class="description"><?php esc_html_e( 'When a new ticket is submitted with a matching category, it is automatically assigned to the specified technician. Rules are evaluated in order; the first match wins.', 'simple-wp-helpdesk' ); ?></p>
				<?php
				$assignment_rules = swh_get_option( 'routing', 'assignment_rules', array() );
				$assignment_rules = is_array( $assignment_rules ) ? $assignment_rules : array();
				$categories       = get_terms(
					array(
						'taxonomy'   => 'helpdesk_category',
						'hide_empty' => false,
					)
				);
				$categories       = is_array( $categories ) ? $categories : array();
				?>
				<div class="swh-table-scroll" role="region" tabindex="0" aria-label="<?php esc_attr_e( 'Assignment rules', 'simple-wp-helpdesk' ); ?>">
				<table class="widefat" id="swh-rules-table" style="margin-bottom:10px;" aria-label="<?php esc_attr_e( 'Auto-assignment rules', 'simple-wp-helpdesk' ); ?>">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Category', 'simple-wp-helpdesk' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Assign To', 'simple-wp-helpdesk' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'simple-wp-helpdesk' ); ?></span></th>
					</tr></thead>
					<tbody id="swh-rules-body">
						<tr id="swh-rules-empty"<?php echo empty( $assignment_rules ) ? '' : ' hidden'; ?>><td colspan="3">
							<div class="swh-empty-state">
								<svg class="swh-empty-state-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>
								<p class="swh-empty-state-title"><?php esc_html_e( 'No rules configured', 'simple-wp-helpdesk' ); ?></p>
								<p class="swh-empty-state-desc"><?php esc_html_e( 'Tickets will use the default assignee.', 'simple-wp-helpdesk' ); ?></p>
							</div>
						</td></tr>
					<?php foreach ( $assignment_rules as $rule_index => $rule ) : ?>
						<?php
						$rule      = is_array( $rule ) ? $rule : array();
						$rule_cat  = isset( $rule['category_term_id'] ) && is_scalar( $rule['category_term_id'] ) ? intval( $rule['category_term_id'] ) : 0;
						$rule_user = isset( $rule['assignee_user_id'] ) && is_scalar( $rule['assignee_user_id'] ) ? intval( $rule['assignee_user_id'] ) : 0;
						/* translators: %d: 1-indexed rule number */
						$rule_label = sprintf( __( 'Rule %d', 'simple-wp-helpdesk' ), $rule_index + 1 );
						?>
						<tr class="swh-rule-item">
							<td>
								<select name="swh_rule_category[]" aria-label="<?php echo esc_attr( $rule_label . ' — ' . __( 'category', 'simple-wp-helpdesk' ) ); ?>">
									<option value=""><?php esc_html_e( '— Select category —', 'simple-wp-helpdesk' ); ?></option>
									<?php foreach ( $categories as $cat ) : ?>
										<option value="<?php echo esc_attr( (string) $cat->term_id ); ?>" <?php selected( $rule_cat, $cat->term_id ); ?>><?php echo esc_html( $cat->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td>
								<select name="swh_rule_assignee[]" aria-label="<?php echo esc_attr( $rule_label . ' — ' . __( 'assignee', 'simple-wp-helpdesk' ) ); ?>">
									<option value=""><?php esc_html_e( '— Select technician —', 'simple-wp-helpdesk' ); ?></option>
									<?php foreach ( $techs as $t ) : ?>
										<option value="<?php echo esc_attr( (string) $t->ID ); ?>" <?php selected( $rule_user, $t->ID ); ?>><?php echo esc_html( $t->display_name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
							<td><button type="button" class="button swh-remove-rule" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: rule number, e.g. 'Rule 1' */ __( 'Remove %s', 'simple-wp-helpdesk' ), $rule_label ) ); ?>"><?php esc_html_e( 'Remove', 'simple-wp-helpdesk' ); ?></button></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<button type="button" class="button" id="swh-add-rule"><?php esc_html_e( '+ Add Rule', 'simple-wp-helpdesk' ); ?></button>
				<script>
				(function() {
					var catOptions = 
					<?php
					echo wp_json_encode(
						array_map(
							function ( $c ) {
								return array(
									'id'   => $c->term_id,
									'name' => $c->name,
								);
							},
							$categories
						)
					);
					?>
										;
					var techOptions = 
					<?php
					echo wp_json_encode(
						array_map(
							function ( $t ) {
								return array(
									'id'   => $t->ID,
									'name' => $t->display_name,
								);
							},
							$techs
						)
					);
					?>
										;
					document.getElementById( 'swh-add-rule' ).addEventListener( 'click', function() {
						var tbody = document.getElementById( 'swh-rules-body' );
						// 1-indexed row label for aria-label — count existing rule rows.
						var ruleNum = tbody.querySelectorAll( 'tr.swh-rule-item' ).length + 1;
						var ruleLabel = '<?php echo esc_js( __( 'Rule', 'simple-wp-helpdesk' ) ); ?>' + ' ' + ruleNum;
						var tr = document.createElement( 'tr' );
						tr.className = 'swh-rule-item';
						var tdCat = document.createElement( 'td' );
						var selCat = document.createElement( 'select' );
						selCat.name = 'swh_rule_category[]';
						selCat.setAttribute( 'aria-label', ruleLabel + ' — ' + '<?php echo esc_js( __( 'category', 'simple-wp-helpdesk' ) ); ?>' );
						var optBlank = document.createElement( 'option' );
						optBlank.value = '';
						optBlank.textContent = '<?php echo esc_js( __( '— Select category —', 'simple-wp-helpdesk' ) ); ?>';
						selCat.appendChild( optBlank );
						catOptions.forEach( function( c ) {
							var opt = document.createElement( 'option' );
							opt.value = c.id;
							opt.textContent = c.name;
							selCat.appendChild( opt );
						} );
						tdCat.appendChild( selCat );
						var tdUser = document.createElement( 'td' );
						var selUser = document.createElement( 'select' );
						selUser.name = 'swh_rule_assignee[]';
						selUser.setAttribute( 'aria-label', ruleLabel + ' — ' + '<?php echo esc_js( __( 'assignee', 'simple-wp-helpdesk' ) ); ?>' );
						var optBlankU = document.createElement( 'option' );
						optBlankU.value = '';
						optBlankU.textContent = '<?php echo esc_js( __( '— Select technician —', 'simple-wp-helpdesk' ) ); ?>';
						selUser.appendChild( optBlankU );
						techOptions.forEach( function( t ) {
							var opt = document.createElement( 'option' );
							opt.value = t.id;
							opt.textContent = t.name;
							selUser.appendChild( opt );
						} );
						tdUser.appendChild( selUser );
						var tdBtn = document.createElement( 'td' );
						var btn = document.createElement( 'button' );
						btn.type = 'button';
						btn.className = 'button swh-remove-rule';
						btn.setAttribute( 'aria-label', '<?php echo esc_js( __( 'Remove', 'simple-wp-helpdesk' ) ); ?>' + ' ' + ruleLabel );
						btn.textContent = '<?php echo esc_js( __( 'Remove', 'simple-wp-helpdesk' ) ); ?>';
						tdBtn.appendChild( btn );
						tr.appendChild( tdCat );
						tr.appendChild( tdUser );
						tr.appendChild( tdBtn );
						document.getElementById( 'swh-rules-empty' ).hidden = true;
						tbody.appendChild( tr );
					} );
					document.getElementById( 'swh-rules-body' ).addEventListener( 'click', function( e ) {
						if ( e.target && e.target.classList.contains( 'swh-remove-rule' ) ) {
							e.target.closest( 'tr' ).remove();
							if ( ! document.querySelector( '#swh-rules-body tr.swh-rule-item' ) ) {
								document.getElementById( 'swh-rules-empty' ).hidden = false;
							}
						}
					} );
				}());
				</script>
				</fieldset>
			</div>

			<div id="tab-portal" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-portal" tabindex="0" style="display:none;">
				<p class="description"><?php esc_html_e( 'Frontend portal appearance and post-close customer-satisfaction (CSAT) widget.', 'simple-wp-helpdesk' ); ?></p>
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'Customer Satisfaction (CSAT)', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Show CSAT widget', 'simple-wp-helpdesk' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="swh_csat_enabled" id="swh_csat_enabled" value="1" <?php checked( (bool) swh_get_option( 'portal', 'csat_enabled', true ) ); ?>>
									<?php esc_html_e( 'Show 1–5 star rating after the customer closes a ticket', 'simple-wp-helpdesk' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'When disabled, only the close-success message is shown — no rating widget renders, and no AJAX endpoint is exposed.', 'simple-wp-helpdesk' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Prompt text', 'simple-wp-helpdesk' ); ?></th>
							<td><?php swh_field( 'swh_csat_prompt', $defs ); ?>
								<p class="description"><?php esc_html_e( 'Heading shown above the star rating buttons.', 'simple-wp-helpdesk' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Thank-you message', 'simple-wp-helpdesk' ); ?></th>
							<td><?php swh_field( 'swh_csat_thanks', $defs ); ?>
								<p class="description"><?php esc_html_e( 'Confirmation shown after the customer submits a rating.', 'simple-wp-helpdesk' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Skip link label', 'simple-wp-helpdesk' ); ?></th>
							<td><?php swh_field( 'swh_csat_skip_label', $defs ); ?>
								<p class="description"><?php esc_html_e( 'Text for the link that dismisses the widget without rating.', 'simple-wp-helpdesk' ); ?></p>
							</td>
						</tr>
					</table>
				</fieldset>
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'Theme', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Frontend portal theme', 'simple-wp-helpdesk' ); ?></th>
							<td>
								<?php $portal_theme = swh_get_string_option( 'swh_portal_theme', 'auto' ); ?>
								<label style="margin-right:15px;"><input type="radio" name="swh_portal_theme" value="auto" <?php checked( $portal_theme, 'auto' ); ?>> <?php esc_html_e( 'Auto (follow visitor)', 'simple-wp-helpdesk' ); ?></label>
								<label style="margin-right:15px;"><input type="radio" name="swh_portal_theme" value="light" <?php checked( $portal_theme, 'light' ); ?>> <?php esc_html_e( 'Light', 'simple-wp-helpdesk' ); ?></label>
								<label><input type="radio" name="swh_portal_theme" value="dark" <?php checked( $portal_theme, 'dark' ); ?>> <?php esc_html_e( 'Dark', 'simple-wp-helpdesk' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Admin theme', 'simple-wp-helpdesk' ); ?></th>
							<td>
								<?php $admin_theme = swh_get_string_option( 'swh_admin_theme', 'light' ); ?>
								<label style="margin-right:15px;"><input type="radio" name="swh_admin_theme" value="light" <?php checked( $admin_theme, 'light' ); ?>> <?php esc_html_e( 'Light', 'simple-wp-helpdesk' ); ?></label>
								<label style="margin-right:15px;"><input type="radio" name="swh_admin_theme" value="dark" <?php checked( $admin_theme, 'dark' ); ?>> <?php esc_html_e( 'Dark', 'simple-wp-helpdesk' ); ?></label>
								<label><input type="radio" name="swh_admin_theme" value="auto" <?php checked( $admin_theme, 'auto' ); ?>> <?php esc_html_e( 'Auto (follow WP admin color scheme)', 'simple-wp-helpdesk' ); ?></label>
							</td>
						</tr>
					</table>
				</fieldset>
			</div>

			<div id="tab-emails" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-emails" tabindex="0" style="display:none;">
				<p>
					<label for="swh-test-email-template"><?php esc_html_e( 'Template', 'simple-wp-helpdesk' ); ?></label>
					<select id="swh-test-email-template" aria-describedby="swh-test-email-help">
						<?php foreach ( swh_get_email_template_registry() as $swh_tpl_slug => $swh_tpl ) : ?>
							<option value="<?php echo esc_attr( $swh_tpl_slug ); ?>" <?php selected( $swh_tpl_slug, 'admin_new' ); ?>><?php echo esc_html( $swh_tpl['label'] ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" id="swh-test-email-btn" class="button"><?php esc_html_e( 'Send Test Email', 'simple-wp-helpdesk' ); ?></button>
					<span id="swh-test-email-msg" style="margin-left:10px; font-size:13px;" aria-live="polite"></span>
					<span id="swh-test-email-help" class="description" style="display:block; margin-top:4px; font-size:12px;"><?php esc_html_e( 'Sends a sample of the selected email to your account email address. Save your changes first: the sample uses the saved text.', 'simple-wp-helpdesk' ); ?></span>
				</p>
				<hr>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Email Format', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<?php $email_format = swh_get_option( 'email', 'email_format', 'html' ); ?>
							<select name="swh_email_format">
								<option value="html" <?php selected( $email_format, 'html' ); ?>><?php esc_html_e( 'HTML (Recommended)', 'simple-wp-helpdesk' ); ?></option>
								<option value="plain" <?php selected( $email_format, 'plain' ); ?>><?php esc_html_e( 'Plain Text', 'simple-wp-helpdesk' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'HTML emails include clickable links and a clean layout. Switch to Plain Text for basic SMTP setups.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email Header Logo URL', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<input type="url" name="swh_email_logo_url" value="<?php echo esc_attr( swh_get_string_option( 'swh_email_logo_url' ) ); ?>" class="regular-text" placeholder="https://">
							<p class="description"><?php esc_html_e( 'Optional. A logo image to display in the HTML email header. Leave blank to use the site icon (if set). Displayed at 32×32px.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
				</table>
				<hr>
				<p><strong><?php esc_html_e( 'Placeholders:', 'simple-wp-helpdesk' ); ?></strong> <code>{name}</code>, <code>{email}</code>, <code>{ticket_id}</code>, <code>{title}</code>, <code>{status}</code>, <code>{priority}</code>, <code>{message}</code>, <code>{ticket_url}</code>, <code>{admin_url}</code>, <code>{autoclose_days}</code>, <code>{ticket_links}</code> (<?php esc_html_e( 'lookup only', 'simple-wp-helpdesk' ); ?>)</p>
				<p><strong><?php esc_html_e( 'Conditional blocks:', 'simple-wp-helpdesk' ); ?></strong> <code>{if key}...{endif key}</code> — <?php esc_html_e( 'content is only included when the placeholder has a value.', 'simple-wp-helpdesk' ); ?></p><hr>
				<h2><?php esc_html_e( 'Emails Sent to Client', 'simple-wp-helpdesk' ); ?></h2>
				<table class="form-table">
					<tr><th scope="row"><?php esc_html_e( 'New Ticket (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_new_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'New Ticket (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_new_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Tech Replied (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_reply_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Tech Replied (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_reply_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Status Changed (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_status_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Status Changed (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_status_body', $defs, 'textarea' ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--muted"><th scope="row"><?php esc_html_e( 'Reply + Status Change (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_reply_status_sub', $defs ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--muted"><th scope="row"><?php esc_html_e( 'Reply + Status Change (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_reply_status_body', $defs, 'textarea' ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--info"><th scope="row"><?php esc_html_e( 'Ticket Resolved (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_resolved_sub', $defs ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--info"><th scope="row"><?php esc_html_e( 'Ticket Resolved (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_resolved_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Ticket Re-opened (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_reopen_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Ticket Re-opened (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_reopen_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Client Closed Ticket (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_closed_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Client Closed Ticket (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_closed_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Auto-Closed (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_autoclose_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Auto-Closed (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_autoclose_body', $defs, 'textarea' ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Ticket Merged (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_merged_sub', $defs ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Ticket Merged (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_merged_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Ticket Lookup (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_lookup_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Ticket Lookup (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_user_lookup_body', $defs, 'textarea' ); ?></td></tr>
				</table><hr>
				<h2><?php esc_html_e( 'Emails Sent to Technician/Admin', 'simple-wp-helpdesk' ); ?></h2>
				<table class="form-table">
					<tr><th scope="row"><?php esc_html_e( 'New Ticket (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_new_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'New Ticket (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_new_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Client Replied (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_reply_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Client Replied (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_reply_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Ticket Re-opened (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_reopen_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Ticket Re-opened (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_reopen_body', $defs, 'textarea' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Client Closed Ticket (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_closed_sub', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Client Closed Ticket (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_closed_body', $defs, 'textarea' ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--info"><th scope="row"><?php esc_html_e( 'Ticket Assigned to You (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_assigned_sub', $defs ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--info"><th scope="row"><?php esc_html_e( 'Ticket Assigned to You (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_assigned_body', $defs, 'textarea' ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--warning"><th scope="row"><?php esc_html_e( 'SLA Breach Alert (Subject)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_sla_breach_sub', $defs ); ?></td></tr>
					<tr class="swh-email-row swh-email-row--warning"><th scope="row"><?php esc_html_e( 'SLA Breach Alert (Body)', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_em_admin_sla_breach_body', $defs, 'textarea' ); ?></td></tr>
				</table>
			</div>

			<div id="tab-messages" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-messages" tabindex="0" style="display:none;">
				<fieldset class="swh-settings-group">
				<legend><?php esc_html_e( 'Success Messages', 'simple-wp-helpdesk' ); ?></legend>
				<table class="form-table">
					<tr><th scope="row"><?php esc_html_e( 'Success: Ticket Created', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_success_new', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Success: Reply Added', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_success_reply', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Success: Ticket Re-opened', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_success_reopen', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Success: Ticket Closed', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_success_closed', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Success: Ticket Links Sent', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_success_lookup', $defs ); ?></td></tr>
				</table>
				</fieldset>
				<fieldset class="swh-settings-group">
				<legend><?php esc_html_e( 'Error Messages', 'simple-wp-helpdesk' ); ?></legend>
				<table class="form-table">
					<tr><th scope="row"><?php esc_html_e( 'Error: Anti-Spam Failed', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_err_spam', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Error: Missing Fields', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_err_missing', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Error: Invalid Link', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_err_invalid', $defs ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Error: Expired Link', 'simple-wp-helpdesk' ); ?></th><td><?php swh_field( 'swh_msg_err_expired', $defs ); ?></td></tr>
				</table>
				</fieldset>
			</div>

			<div id="tab-spam" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-spam" tabindex="0" style="display:none;">
				<?php
				$spam_method    = swh_get_option( 'tools', 'spam_method', 'none' );
				$recaptcha_type = swh_get_option( 'tools', 'recaptcha_type', 'v2' );
				$is_enterprise  = ( 'enterprise' === $recaptcha_type );
				?>
				<fieldset class="swh-settings-group">
				<legend><?php esc_html_e( 'Spam Detection', 'simple-wp-helpdesk' ); ?></legend>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Spam Prevention', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<select name="swh_spam_method" id="swh_spam_method">
								<option value="none" <?php selected( $spam_method, 'none' ); ?>><?php esc_html_e( 'None', 'simple-wp-helpdesk' ); ?></option>
								<option value="honeypot" <?php selected( $spam_method, 'honeypot' ); ?>><?php esc_html_e( 'Honeypot', 'simple-wp-helpdesk' ); ?></option>
								<option value="recaptcha" <?php selected( $spam_method, 'recaptcha' ); ?>><?php esc_html_e( 'Google reCAPTCHA', 'simple-wp-helpdesk' ); ?></option>
								<option value="turnstile" <?php selected( $spam_method, 'turnstile' ); ?>><?php esc_html_e( 'Cloudflare Turnstile', 'simple-wp-helpdesk' ); ?></option>
							</select>
						</td>
					</tr>
					<tr class="swh-recaptcha-row">
						<th scope="row"><?php esc_html_e( 'reCAPTCHA Type', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<label style="margin-right:15px;"><input type="radio" name="swh_recaptcha_type" value="v2" <?php checked( $recaptcha_type, 'v2' ); ?>> <?php esc_html_e( 'v2 (Checkbox)', 'simple-wp-helpdesk' ); ?></label>
							<label><input type="radio" name="swh_recaptcha_type" value="enterprise" <?php checked( $recaptcha_type, 'enterprise' ); ?>> <?php esc_html_e( 'Enterprise (Score-based)', 'simple-wp-helpdesk' ); ?></label>
						</td>
					</tr>
					<tr class="swh-recaptcha-row">
						<th scope="row"><?php esc_html_e( 'reCAPTCHA Site Key', 'simple-wp-helpdesk' ); ?></th>
						<td><input type="text" name="swh_recaptcha_site_key" value="<?php echo esc_attr( swh_get_string_option( 'swh_recaptcha_site_key' ) ); ?>" class="regular-text"></td>
					</tr>
					<tr class="swh-recaptcha-row swh-recaptcha-v2-row" <?php echo $is_enterprise ? 'style="display:none;"' : ''; ?>>
						<th scope="row"><?php esc_html_e( 'reCAPTCHA Secret Key', 'simple-wp-helpdesk' ); ?></th>
						<td><input type="text" name="swh_recaptcha_secret_key" value="<?php echo esc_attr( swh_get_string_option( 'swh_recaptcha_secret_key' ) ); ?>" class="regular-text"></td>
					</tr>
					<tr class="swh-recaptcha-row swh-recaptcha-enterprise-row" <?php echo $is_enterprise ? '' : 'style="display:none;"'; ?>>
						<th scope="row"><?php esc_html_e( 'reCAPTCHA Project ID', 'simple-wp-helpdesk' ); ?></th>
						<td><input type="text" name="swh_recaptcha_project_id" value="<?php echo esc_attr( swh_get_string_option( 'swh_recaptcha_project_id' ) ); ?>" class="regular-text"></td>
					</tr>
					<tr class="swh-recaptcha-row swh-recaptcha-enterprise-row" <?php echo $is_enterprise ? '' : 'style="display:none;"'; ?>>
						<th scope="row"><?php esc_html_e( 'reCAPTCHA API Key', 'simple-wp-helpdesk' ); ?></th>
						<td><input type="text" name="swh_recaptcha_api_key" value="<?php echo esc_attr( swh_get_string_option( 'swh_recaptcha_api_key' ) ); ?>" class="regular-text"></td>
					</tr>
					<tr class="swh-recaptcha-row swh-recaptcha-enterprise-row" <?php echo $is_enterprise ? '' : 'style="display:none;"'; ?>>
						<th scope="row"><?php esc_html_e( 'Enterprise Score Threshold', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<input type="number" name="swh_recaptcha_threshold" value="<?php echo esc_attr( swh_get_string_option( 'swh_recaptcha_threshold', '0.5' ) ); ?>" class="small-text" min="0" max="1" step="0.1">
							<p class="description"><?php esc_html_e( 'Submissions with a score below this threshold are flagged as spam (0.0 = likely bot, 1.0 = likely human).', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
					<tr class="swh-turnstile-row"><th scope="row"><?php esc_html_e( 'Turnstile Site Key', 'simple-wp-helpdesk' ); ?></th><td><input type="text" name="swh_turnstile_site_key" value="<?php echo esc_attr( swh_get_string_option( 'swh_turnstile_site_key' ) ); ?>" class="regular-text"></td></tr>
					<tr class="swh-turnstile-row"><th scope="row"><?php esc_html_e( 'Turnstile Secret Key', 'simple-wp-helpdesk' ); ?></th><td><input type="text" name="swh_turnstile_secret_key" value="<?php echo esc_attr( swh_get_string_option( 'swh_turnstile_secret_key' ) ); ?>" class="regular-text"></td></tr>
				</table>
				<script>
				(function() {
					function swhUpdateSpamRows() {
						var method = document.getElementById('swh_spam_method').value;
						document.querySelectorAll('.swh-recaptcha-row').forEach(function(row) {
							row.style.display = ( 'recaptcha' === method ) ? '' : 'none';
						});
						document.querySelectorAll('.swh-turnstile-row').forEach(function(row) {
							row.style.display = ( 'turnstile' === method ) ? '' : 'none';
						});
						if ( 'recaptcha' === method ) {
							swhUpdateRecaptchaType();
						}
					}
					function swhUpdateRecaptchaType() {
						var isEnterprise = document.querySelector('input[name="swh_recaptcha_type"]:checked') &&
							document.querySelector('input[name="swh_recaptcha_type"]:checked').value === 'enterprise';
						document.querySelectorAll('.swh-recaptcha-enterprise-row').forEach(function(row) {
							row.style.display = isEnterprise ? '' : 'none';
						});
						document.querySelectorAll('.swh-recaptcha-v2-row').forEach(function(row) {
							row.style.display = isEnterprise ? 'none' : '';
						});
					}
					document.getElementById('swh_spam_method').addEventListener('change', swhUpdateSpamRows);
					document.querySelectorAll('input[name="swh_recaptcha_type"]').forEach(function(radio) {
						radio.addEventListener('change', swhUpdateRecaptchaType);
					});
					swhUpdateSpamRows();
				})();
				</script>
				</fieldset>
			</div>
			<div id="tab-integrations" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-integrations" tabindex="0" style="display:none;">
				<p class="description"><?php esc_html_e( 'Connect Simple WP Helpdesk to other systems: receive replies by email, call the REST API, and send signed webhooks to your own services.', 'simple-wp-helpdesk' ); ?></p>
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'Reply-by-Email Webhook', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Webhook URL', 'simple-wp-helpdesk' ); ?></th>
							<td>
								<code><?php echo esc_html( rest_url( 'swh/v1/inbound-email' ) ); ?></code>
								<p class="description"><?php esc_html_e( 'Point your email service (Mailgun, SendGrid, Postmark) inbound webhook here. Clients can reply to notification emails and the reply is attached to their ticket.', 'simple-wp-helpdesk' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Webhook secret', 'simple-wp-helpdesk' ); ?></th>
							<td>
								<input type="password" name="swh_inbound_secret" value="<?php echo esc_attr( swh_get_string_option( 'swh_inbound_secret' ) ); ?>" class="regular-text" autocomplete="off">
								<p class="description"><?php esc_html_e( 'Required. The inbound webhook is disabled when blank. Use a strong random string; your mail provider must send Authorization: Bearer <secret> in each POST request. Compared in constant time.', 'simple-wp-helpdesk' ); ?></p>
							</td>
						</tr>
					</table>
				</fieldset>
				<?php
				/**
				 * API key management UI (v4.1.0 Phase 6, #365).
				 *
				 * The plaintext key shown in the modal is returned ONLY in the
				 * AJAX response body; never server-rendered into this page.
				 * See docs/internal/contract-settings.md → API Keys.
				 */
				swh_render_api_keys_section();
				$api_audit_enabled = (bool) swh_get_option( 'integrations', 'api_audit_log_enabled', false );
				?>
				<fieldset class="swh-settings-group">
					<legend><?php esc_html_e( 'API access audit log', 'simple-wp-helpdesk' ); ?></legend>
					<table class="form-table">
						<tr>
							<th scope="row"><?php esc_html_e( 'Enable API access log', 'simple-wp-helpdesk' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="swh_api_audit_log_enabled" value="1" <?php checked( $api_audit_enabled, true ); ?>>
									<?php esc_html_e( 'Record the last 10 API requests against each ticket.', 'simple-wp-helpdesk' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'When enabled, records the last 10 API requests against each ticket (key label, route, action, timestamp). Off by default. Disabling the toggle does not delete existing log entries.', 'simple-wp-helpdesk' ); ?>
								</p>
							</td>
						</tr>
					</table>
				</fieldset>
				<?php
				/**
				 * Outbound webhook management UI (v4.2.0, #371 UI, #376).
				 *
				 * The signing secret is returned ONLY in the AJAX response to a create
				 * or a regenerate; never server-rendered into this page. See
				 * docs/internal/contract-settings.md → Outbound webhooks.
				 */
				swh_render_webhooks_section();
				?>
			</div>
			<div id="tab-canned" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-canned" tabindex="0" style="display:none;">
				<p class="description"><?php esc_html_e( 'Pre-written reply templates. Select one in the ticket editor to insert it into the reply field.', 'simple-wp-helpdesk' ); ?></p>
				<ul id="swh-canned-list" class="swh-settings-list" role="list" aria-label="<?php esc_attr_e( 'Canned responses', 'simple-wp-helpdesk' ); ?>">
				<?php
				$canned_responses = swh_get_option( 'tools', 'canned_responses', array() );
				if ( ! is_array( $canned_responses ) ) {
					$canned_responses = array();
				}
				if ( empty( $canned_responses ) ) :
					?>
					<div class="swh-empty-state">
						<svg class="swh-empty-state-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M14 2H6C4.9 2 4 2.9 4 4v16c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V8l-6-6zm4 18H6V4h7v5h5v11zM8 15h8v2H8zm0-4h8v2H8z"/></svg>
						<p class="swh-empty-state-title"><?php esc_html_e( 'No canned responses yet', 'simple-wp-helpdesk' ); ?></p>
						<p class="swh-empty-state-desc"><?php esc_html_e( 'Add a template below to speed up replies.', 'simple-wp-helpdesk' ); ?></p>
					</div>
					<?php
				endif;
				foreach ( $canned_responses as $canned_item ) :
					?>
					<li class="swh-canned-item" role="listitem" style="display:flex; gap:10px; align-items:flex-start; margin-bottom:10px; padding:10px; border-radius:4px;">
						<div style="flex:1;">
							<input type="text" name="swh_canned_titles[]" value="<?php echo esc_attr( is_array( $canned_item ) && isset( $canned_item['title'] ) && is_string( $canned_item['title'] ) ? $canned_item['title'] : '' ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Response title…', 'simple-wp-helpdesk' ); ?>" aria-label="<?php esc_attr_e( 'Canned response title', 'simple-wp-helpdesk' ); ?>" style="width:100%; margin-bottom:6px;">
							<textarea name="swh_canned_bodies[]" rows="3" class="large-text" aria-label="<?php esc_attr_e( 'Canned response body', 'simple-wp-helpdesk' ); ?>" style="width:100%;"><?php echo esc_textarea( is_array( $canned_item ) && isset( $canned_item['body'] ) && is_string( $canned_item['body'] ) ? $canned_item['body'] : '' ); ?></textarea>
						</div>
						<div>
							<button type="button" class="button swh-remove-canned"><?php esc_html_e( 'Remove', 'simple-wp-helpdesk' ); ?></button>
						</div>
					</li>
				<?php endforeach; ?>
				</ul>
				<p><button type="button" id="swh-add-canned" class="button"><?php esc_html_e( '+ Add Response', 'simple-wp-helpdesk' ); ?></button></p>
			</div>

			<div id="tab-templates" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-templates" tabindex="0" style="display:none;">
				<p class="description"><?php esc_html_e( 'Pre-configured submission types that pre-fill the ticket description on the frontend form. Clients select a "Request Type" to load the matching template.', 'simple-wp-helpdesk' ); ?></p>
				<ul id="swh-tmpl-list" class="swh-settings-list" role="list" aria-label="<?php esc_attr_e( 'Ticket templates', 'simple-wp-helpdesk' ); ?>">
				<?php
				$ticket_templates = swh_get_option( 'tools', 'ticket_templates', array() );
				if ( ! is_array( $ticket_templates ) ) {
					$ticket_templates = array();
				}
				foreach ( $ticket_templates as $tmpl_item ) :
					?>
					<li class="swh-tmpl-item" role="listitem" style="display:flex; gap:10px; align-items:flex-start; margin-bottom:10px; padding:10px; border-radius:4px;">
						<div style="flex:1;">
							<input type="text" name="swh_tmpl_labels[]" value="<?php echo esc_attr( is_array( $tmpl_item ) && isset( $tmpl_item['label'] ) && is_string( $tmpl_item['label'] ) ? $tmpl_item['label'] : '' ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Request type label…', 'simple-wp-helpdesk' ); ?>" aria-label="<?php esc_attr_e( 'Template label', 'simple-wp-helpdesk' ); ?>" style="width:100%; margin-bottom:6px;">
							<textarea name="swh_tmpl_bodies[]" rows="4" class="large-text" aria-label="<?php esc_attr_e( 'Template description', 'simple-wp-helpdesk' ); ?>" style="width:100%;" placeholder="<?php esc_attr_e( 'Description template text…', 'simple-wp-helpdesk' ); ?>"><?php echo esc_textarea( is_array( $tmpl_item ) && isset( $tmpl_item['body'] ) && is_string( $tmpl_item['body'] ) ? $tmpl_item['body'] : '' ); ?></textarea>
						</div>
						<div>
							<button type="button" class="button swh-remove-tmpl"><?php esc_html_e( 'Remove', 'simple-wp-helpdesk' ); ?></button>
						</div>
					</li>
				<?php endforeach; ?>
				</ul>
				<p><button type="button" id="swh-add-tmpl" class="button"><?php esc_html_e( '+ Add Template', 'simple-wp-helpdesk' ); ?></button></p>
				<script>
				(function() {
					var tmplI18n = {
						labelPlaceholder: <?php echo wp_json_encode( __( 'Request type label…', 'simple-wp-helpdesk' ) ); ?>,
						labelAriaLabel:   <?php echo wp_json_encode( __( 'Template label', 'simple-wp-helpdesk' ) ); ?>,
						bodyAriaLabel:    <?php echo wp_json_encode( __( 'Template description', 'simple-wp-helpdesk' ) ); ?>,
						bodyPlaceholder:  <?php echo wp_json_encode( __( 'Description template text…', 'simple-wp-helpdesk' ) ); ?>,
						removeLabel:      <?php echo wp_json_encode( __( 'Remove', 'simple-wp-helpdesk' ) ); ?>,
					};
					function swhCreateTmplItem() {
						var outer = document.createElement('li');
						outer.className = 'swh-tmpl-item';
						outer.setAttribute('role', 'listitem');
						outer.style.cssText = 'display:flex; gap:10px; align-items:flex-start; margin-bottom:10px; padding:10px; border-radius:4px;';
						var inner = document.createElement('div');
						inner.style.flex = '1';
						var lbl = document.createElement('input');
						lbl.type = 'text';
						lbl.name = 'swh_tmpl_labels[]';
						lbl.className = 'regular-text';
						lbl.placeholder = tmplI18n.labelPlaceholder;
						lbl.setAttribute('aria-label', tmplI18n.labelAriaLabel);
						lbl.style.cssText = 'width:100%; margin-bottom:6px;';
						var body = document.createElement('textarea');
						body.name = 'swh_tmpl_bodies[]';
						body.rows = 4;
						body.className = 'large-text';
						body.setAttribute('aria-label', tmplI18n.bodyAriaLabel);
						body.style.width = '100%';
						body.placeholder = tmplI18n.bodyPlaceholder;
						inner.appendChild(lbl);
						inner.appendChild(body);
						var btnWrap = document.createElement('div');
						var btn = document.createElement('button');
						btn.type = 'button';
						btn.className = 'button swh-remove-tmpl';
						btn.textContent = tmplI18n.removeLabel;
						btnWrap.appendChild(btn);
						outer.appendChild(inner);
						outer.appendChild(btnWrap);
						return outer;
					}
					document.getElementById('swh-add-tmpl').addEventListener('click', function() {
						document.getElementById('swh-tmpl-list').appendChild(swhCreateTmplItem());
					});
					document.addEventListener('click', function(e) {
						if ( e.target && e.target.classList.contains('swh-remove-tmpl') ) {
							e.target.closest('.swh-tmpl-item').remove();
						}
					});
				})();
				</script>
			</div>

			<p class="submit" id="save-btn-container"><input type="submit" name="swh_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Changes', 'simple-wp-helpdesk' ); ?>"></p>
		</form>

		<?php
		/**
		 * Anchor form for the API Keys "Generate" controls (PR #519 follow-up).
		 *
		 * The Generate Key inputs are visually rendered inside the Integrations
		 * tab (see swh_render_api_keys_section), but they carry an HTML5
		 * `form="swh-api-keys-generate-form"` attribute that associates them with
		 * THIS empty form instead of #swh-settings-form. That dissociation means
		 * any future HTML5 validation on those inputs (required, pattern,
		 * type=email, min/max) cannot block the parent settings form's
		 * "Save Changes" submission — the original Cliff 2 failure mode.
		 *
		 * `onsubmit="return false"` is belt-and-braces: the Generate button is
		 * type="button" and dispatches via AJAX, so this form should never
		 * actually submit.
		 */
		?>
		<form id="swh-api-keys-generate-form" onsubmit="return false;" hidden aria-hidden="true"></form>
		<?php swh_render_webhooks_anchor_form(); ?>

		<div id="tab-tools" class="swh-tab-content" role="tabpanel" aria-labelledby="swh-tab-tools" tabindex="0" style="display:none;">
			<h2><?php esc_html_e( 'Automated Data Retention', 'simple-wp-helpdesk' ); ?></h2>
			<form method="POST" action="">
				<?php wp_nonce_field( 'swh_save_tools_action', 'swh_tools_nonce' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Purge Old Attachments', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<input type="number" name="swh_retention_attachments_days" value="<?php echo esc_attr( swh_get_string_option( 'swh_retention_attachments_days', '0' ) ); ?>" style="width:80px;"> <?php esc_html_e( 'days', 'simple-wp-helpdesk' ); ?>
							<p class="description"><?php esc_html_e( 'Automatically delete physical file attachments older than this many days to save server space. Links to the files will be safely removed from the ticket. Set to 0 to disable.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Purge Old Tickets', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<input type="number" name="swh_retention_tickets_days" value="<?php echo esc_attr( swh_get_string_option( 'swh_retention_tickets_days', '0' ) ); ?>" style="width:80px;"> <?php esc_html_e( 'days', 'simple-wp-helpdesk' ); ?>
							<p class="description"><?php esc_html_e( 'Automatically delete entire tickets (and their files) that haven\'t been updated in this many days. Set to 0 to disable.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstallation Behavior', 'simple-wp-helpdesk' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="swh_delete_on_uninstall" value="yes" <?php checked( swh_get_option( 'tools', 'delete_on_uninstall' ), 'yes' ); ?>>
								<?php esc_html_e( 'Delete all Plugin Data when uninstalled', 'simple-wp-helpdesk' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'If checked, completely deleting this plugin from the WP Plugins screen will wipe all tickets, files, and settings. Leave unchecked to safely preserve data.', 'simple-wp-helpdesk' ); ?></p>
						</td>
					</tr>
				</table>
				<p><input type="submit" name="swh_save_settings" class="button button-primary" value="<?php esc_attr_e( 'Save Retention Settings', 'simple-wp-helpdesk' ); ?>"></p>
			</form>
			<hr>
			<div class="swh-danger-zone">
				<h2><?php esc_html_e( 'Danger Zone (Manual Cleanup)', 'simple-wp-helpdesk' ); ?></h2>
				<p><?php esc_html_e( 'These manual actions are permanent and cannot be undone.', 'simple-wp-helpdesk' ); ?></p>
				<form method="POST" action="">
					<?php wp_nonce_field( 'swh_danger_action', 'swh_danger_nonce' ); ?>
					<p>
						<strong><?php esc_html_e( 'GDPR / Client Data Purge:', 'simple-wp-helpdesk' ); ?></strong> <?php esc_html_e( 'Deletes all tickets, comments, and files associated with a specific email address, including tickets in the Trash.', 'simple-wp-helpdesk' ); ?><br>
						<input type="email" name="swh_gdpr_email" placeholder="client@example.com" class="regular-text" style="margin-top:5px; margin-bottom:5px;"><br>
						<button type="submit" name="swh_gdpr_delete" class="button" onclick="return confirm('<?php echo esc_js( __( 'Are you sure you want to delete all data for this email?', 'simple-wp-helpdesk' ) ); ?>');"><?php esc_html_e( 'Delete Client Data', 'simple-wp-helpdesk' ); ?></button>
					</p>
					<hr style="border-color:#f5c6cb;">
					<p>
						<strong><?php esc_html_e( 'Purge ALL Tickets:', 'simple-wp-helpdesk' ); ?></strong> <?php esc_html_e( 'Deletes all helpdesk tickets, conversation history, and associated file uploads for EVERYONE, including tickets in the Trash.', 'simple-wp-helpdesk' ); ?><br>
						<button type="submit" name="swh_purge_tickets" class="button" style="margin-top:5px;" onclick="return confirm('<?php echo esc_js( __( 'Are you sure you want to PURGE ALL TICKETS? This cannot be undone.', 'simple-wp-helpdesk' ) ); ?>');"><?php esc_html_e( 'Purge All Tickets', 'simple-wp-helpdesk' ); ?></button>
					</p>
					<hr style="border-color:#f5c6cb;">
					<p>
						<strong><?php esc_html_e( 'Factory Reset:', 'simple-wp-helpdesk' ); ?></strong> <?php esc_html_e( 'Purges all tickets AND resets all plugin settings back to original defaults. API keys, the inbound webhook secret and shared views are deleted.', 'simple-wp-helpdesk' ); ?><br>
						<button type="submit" name="swh_factory_reset" class="button button-primary" style="background:#d63638; border-color:#d63638; margin-top:5px;" onclick="return confirm('<?php echo esc_js( __( 'Are you sure you want to FACTORY RESET the plugin? This cannot be undone.', 'simple-wp-helpdesk' ) ); ?>');"><?php esc_html_e( 'Factory Reset Plugin', 'simple-wp-helpdesk' ); ?></button>
					</p>
				</form>
			</div>
		</div>
		</div><!-- #swh-main-content -->
	</div>

	<?php
}

// ==============================================================================
// AJAX: SEND TEST EMAIL
// ==============================================================================

add_action( 'wp_ajax_swh_send_test_email', 'swh_ajax_send_test_email' );
/**
 * Handles the AJAX "Send Test Email" request from the Settings → Email Templates tab.
 *
 * Sends a sample of the template named by the `template` POST field (a slug from
 * swh_get_email_template_registry(); default `admin_new`) to the requesting admin's own
 * email address (falls back to the site admin_email option) so the current administrator
 * can verify their email configuration is working. The recipient is never read from the request.
 *
 * @since 3.1.0
 * @return void
 */
function swh_ajax_send_test_email() {
	check_ajax_referer( 'swh_test_email_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'simple-wp-helpdesk' ) ), 403 );
	}
	$current_user = wp_get_current_user();
	$admin_email  = ( $current_user instanceof WP_User && is_email( $current_user->user_email ) )
		? $current_user->user_email
		: '';
	if ( ! $admin_email ) {
		$admin_email_raw = get_option( 'admin_email', '' );
		$admin_email     = is_string( $admin_email_raw ) ? $admin_email_raw : '';
	}
	if ( ! is_email( $admin_email ) ) {
		wp_send_json_error( array( 'message' => __( 'No valid email address found for your account.', 'simple-wp-helpdesk' ) ) );
	}
	$registry = swh_get_email_template_registry();
	// Absent means the default; a present value that is not a string is as unknown as a bad slug.
	$slug = 'admin_new';
	if ( isset( $_POST['template'] ) ) {
		$slug = is_string( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : '';
	}
	if ( ! isset( $registry[ $slug ] ) ) {
		wp_send_json_error( array( 'message' => __( 'Unknown email template.', 'simple-wp-helpdesk' ) ), 400 );
	}
	$test_data          = swh_get_email_test_data( $slug );
	$test_data['email'] = $admin_email;
	$result             = swh_send_email( $admin_email, $registry[ $slug ]['subject'], $registry[ $slug ]['body'], $test_data );
	if ( $result ) {
		/* translators: %s: recipient email address */
		wp_send_json_success( array( 'message' => sprintf( __( 'Test email sent to %s.', 'simple-wp-helpdesk' ), $admin_email ) ) );
	} else {
		wp_send_json_error( array( 'message' => __( 'Email dispatch failed. Check your server mail configuration.', 'simple-wp-helpdesk' ) ) );
	}
}

/**
 * Render the API Keys section inside the Integrations tab.
 *
 * Renders the form, table, and two modals (shown-once secret + revoke
 * confirmation). v4.1.0 Phase 6 (#365 UI half). The plaintext key is NEVER
 * server-rendered;
 * the table seeds existing entries (which carry only the prefix, never the
 * plaintext) and the modal is populated client-side from the AJAX response.
 *
 * @since 4.1.0
 * @return void
 */
function swh_render_api_keys_section(): void {
	$entries = swh_get_option( 'integrations', 'api_keys', array() );
	if ( ! is_array( $entries ) ) {
		$entries = array();
	}
	?>
	<fieldset class="swh-settings-group swh-api-keys-section" aria-labelledby="swh-api-keys-legend">
		<legend id="swh-api-keys-legend"><?php esc_html_e( 'REST API keys', 'simple-wp-helpdesk' ); ?></legend>
		<p class="description">
			<?php esc_html_e( 'Scoped bearer tokens for the public /swh/v1 REST API. Use these for service-to-service integrations (CI, automation, third-party tools). For per-user access, prefer built-in WordPress Application Passwords.', 'simple-wp-helpdesk' ); ?>
			<a href="<?php echo esc_url( 'https://seanmousseau.github.io/Simple-WP-Helpdesk/api-keys.html' ); ?>" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Learn more', 'simple-wp-helpdesk' ); ?>
				<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'simple-wp-helpdesk' ); ?></span>
			</a>
		</p>

		<div class="swh-api-keys-generate-form" role="group" aria-labelledby="swh-api-keys-generate-heading">
			<h4 id="swh-api-keys-generate-heading" class="swh-api-keys-subheading"><?php esc_html_e( 'Generate a new API key', 'simple-wp-helpdesk' ); ?></h4>
			<div class="swh-api-keys-form-row">
				<label for="swh-apikey-label" class="swh-api-keys-label-required">
					<?php esc_html_e( 'Label', 'simple-wp-helpdesk' ); ?>
					<span aria-hidden="true" class="swh-api-keys-required-marker">*</span>
				</label>
				<?php
				/**
				 * Generate Key controls are dissociated from #swh-settings-form
				 * via the HTML5 `form="swh-api-keys-generate-form"` attribute on
				 * EVERY input/radio in this block (PR #519 follow-up). The anchor
				 * <form id="swh-api-keys-generate-form"> element is rendered just
				 * outside (and after) #swh-settings-form. As a result:
				 *
				 *   - HTML5 validation attrs (required, pattern, min/max, type=email)
				 *     here CANNOT block the parent settings form's "Save Changes"
				 *     submission — the original Cliff 2 failure mode.
				 *   - The Generate button stays type="button" and dispatches via
				 *     AJAX (assets/swh-api-keys.js → ApiKeysAjax::generate).
				 *
				 * If you add new inputs/selects/radios here, KEEP the
				 * `form="swh-api-keys-generate-form"` attribute — that's the
				 * load-bearing piece.
				 */
				?>
				<input
					type="text"
					id="swh-apikey-label"
					form="swh-api-keys-generate-form"
					class="regular-text"
					maxlength="60"
					required
					aria-required="true"
					aria-describedby="swh-apikey-label-desc"
					placeholder="<?php esc_attr_e( 'e.g. CI integration', 'simple-wp-helpdesk' ); ?>">
				<p id="swh-apikey-label-desc" class="description"><?php esc_html_e( 'Display name only — operators see this in the table below. Max 60 characters.', 'simple-wp-helpdesk' ); ?></p>
			</div>

			<div class="swh-api-keys-form-row">
				<span class="swh-api-keys-radio-group-label" id="swh-apikey-scope-label"><?php esc_html_e( 'Scope', 'simple-wp-helpdesk' ); ?></span>
				<div role="radiogroup" aria-labelledby="swh-apikey-scope-label" class="swh-api-keys-radio-group">
					<label class="swh-api-keys-radio">
						<input type="radio" name="swh_apikey_scope" form="swh-api-keys-generate-form" value="read" checked>
						<span><strong><?php esc_html_e( 'Read', 'simple-wp-helpdesk' ); ?></strong> — <?php esc_html_e( 'list and view tickets', 'simple-wp-helpdesk' ); ?></span>
					</label>
					<label class="swh-api-keys-radio">
						<input type="radio" name="swh_apikey_scope" form="swh-api-keys-generate-form" value="write">
						<span><strong><?php esc_html_e( 'Read + Write', 'simple-wp-helpdesk' ); ?></strong> — <?php esc_html_e( 'also create, update, and post replies', 'simple-wp-helpdesk' ); ?></span>
					</label>
				</div>
			</div>

			<div class="swh-api-keys-form-row">
				<label for="swh-apikey-rate-limit">
					<?php esc_html_e( 'Rate limit override (optional)', 'simple-wp-helpdesk' ); ?>
				</label>
				<input
					type="number"
					id="swh-apikey-rate-limit"
					form="swh-api-keys-generate-form"
					class="small-text"
					min="1"
					max="10000"
					step="1"
					aria-describedby="swh-apikey-rate-limit-desc"
					placeholder="60">
				<span class="swh-api-keys-input-suffix"><?php esc_html_e( 'requests / minute', 'simple-wp-helpdesk' ); ?></span>
				<p id="swh-apikey-rate-limit-desc" class="description"><?php esc_html_e( 'Leave blank to use the default (60 / min). Accepts 1 to 10000.', 'simple-wp-helpdesk' ); ?></p>
			</div>

			<p class="swh-api-keys-form-actions">
				<button type="button" id="swh-apikey-generate" class="button button-primary">
					<?php esc_html_e( 'Generate API key', 'simple-wp-helpdesk' ); ?>
				</button>
			</p>
		</div>

		<h4 class="swh-api-keys-subheading"><?php esc_html_e( 'Existing keys', 'simple-wp-helpdesk' ); ?></h4>
		<div class="swh-table-scroll" role="region" tabindex="0" aria-label="<?php esc_attr_e( 'API keys', 'simple-wp-helpdesk' ); ?>">
		<table id="swh-api-keys-table" class="widefat striped swh-api-keys-table" aria-label="<?php esc_attr_e( 'Existing API keys', 'simple-wp-helpdesk' ); ?>">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Label', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Scope', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Prefix', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last used', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Rate limit', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'simple-wp-helpdesk' ); ?></th>
				</tr>
			</thead>
			<tbody id="swh-api-keys-tbody">
				<?php if ( empty( $entries ) ) : ?>
					<tr class="swh-api-keys-empty-row">
						<td colspan="7">
							<div class="swh-empty-state">
								<svg class="swh-empty-state-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M12 1L3 5v6c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V5l-9-4zm-2 16l-4-4 1.41-1.41L10 14.17l6.59-6.59L18 9l-8 8z"/></svg>
								<p class="swh-empty-state-title"><?php esc_html_e( 'No API keys yet', 'simple-wp-helpdesk' ); ?></p>
								<p class="swh-empty-state-desc"><?php esc_html_e( 'Generate your first key above to start using the /swh/v1 REST API.', 'simple-wp-helpdesk' ); ?></p>
							</div>
						</td>
					</tr>
				<?php else : ?>
					<?php
					foreach ( $entries as $entry ) {
						if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
							continue;
						}
						/**
						 * Narrow $entry for PHPStan after the is_array() guard.
						 *
						 * @var array<string,mixed> $entry
						 */
						swh_render_api_key_row( $entry );
					}
					?>
				<?php endif; ?>
			</tbody>
		</table>
		</div>
	</fieldset>

	<?php /* Shown-once secret modal (issue #365 UI half). Hidden by default. */ ?>
	<div
		id="swh-apikey-modal"
		class="swh-apikey-modal"
		role="dialog"
		aria-modal="true"
		aria-labelledby="swh-apikey-modal-heading"
		aria-describedby="swh-apikey-modal-warning"
		hidden>
		<div class="swh-apikey-modal-backdrop" data-swh-apikey-backdrop></div>
		<div class="swh-apikey-modal-dialog" role="document">
			<div class="swh-apikey-modal-warning" id="swh-apikey-modal-warning">
				<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" class="swh-apikey-modal-warning-icon"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg>
				<strong><?php esc_html_e( 'This is the only time you will see this key. Copy it now — it cannot be recovered later.', 'simple-wp-helpdesk' ); ?></strong>
			</div>

			<h2 id="swh-apikey-modal-heading"><?php esc_html_e( 'API key generated', 'simple-wp-helpdesk' ); ?></h2>

			<p class="swh-apikey-modal-help">
				<?php esc_html_e( 'Store this key in your password manager or secrets vault before closing this dialog. Once closed, only the hashed form is retained — there is no way to view it again.', 'simple-wp-helpdesk' ); ?>
			</p>

			<div class="swh-apikey-plaintext-wrap">
				<label for="swh-apikey-plaintext-input" class="screen-reader-text"><?php esc_html_e( 'Generated API key (copy now — you will not see this again)', 'simple-wp-helpdesk' ); ?></label>
				<input
					type="text"
					id="swh-apikey-plaintext-input"
					form="swh-api-keys-generate-form"
					class="swh-apikey-plaintext-input"
					readonly
					aria-label="<?php esc_attr_e( 'Generated API key (copy now — you will not see this again)', 'simple-wp-helpdesk' ); ?>"
					value="">
				<button type="button" id="swh-apikey-copy" class="button button-primary swh-apikey-copy-btn">
					<span class="swh-apikey-copy-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" focusable="false"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>
					</span>
					<span class="swh-apikey-copy-label"><?php esc_html_e( 'Copy', 'simple-wp-helpdesk' ); ?></span>
				</button>
			</div>

			<div class="swh-apikey-modal-live-region" aria-live="polite" aria-atomic="true" id="swh-apikey-modal-live"></div>

			<div class="swh-apikey-modal-confirm" id="swh-apikey-modal-confirm" hidden>
				<p><?php esc_html_e( 'You haven\'t copied the key yet. Close anyway?', 'simple-wp-helpdesk' ); ?></p>
				<p class="swh-apikey-modal-confirm-actions">
					<button type="button" class="button" id="swh-apikey-cancel-close"><?php esc_html_e( 'Cancel', 'simple-wp-helpdesk' ); ?></button>
					<button type="button" class="button button-link-delete" id="swh-apikey-confirm-close"><?php esc_html_e( 'Close anyway', 'simple-wp-helpdesk' ); ?></button>
				</p>
			</div>

			<div class="swh-apikey-modal-footer">
				<button type="button" class="button" id="swh-apikey-close"><?php esc_html_e( 'Close', 'simple-wp-helpdesk' ); ?></button>
			</div>
		</div>
	</div>

	<?php /* Revoke confirmation modal. Reused for every revoke click. */ ?>
	<div
		id="swh-apikey-revoke-modal"
		class="swh-apikey-modal swh-apikey-modal--revoke"
		role="dialog"
		aria-modal="true"
		aria-labelledby="swh-apikey-revoke-heading"
		aria-describedby="swh-apikey-revoke-desc"
		hidden>
		<div class="swh-apikey-modal-backdrop" data-swh-apikey-backdrop></div>
		<div class="swh-apikey-modal-dialog" role="document">
			<h2 id="swh-apikey-revoke-heading"><?php esc_html_e( 'Revoke API key?', 'simple-wp-helpdesk' ); ?></h2>
			<p id="swh-apikey-revoke-desc">
				<?php
				printf(
					/* translators: %s: API key label, wrapped in <strong>. */
					esc_html__( 'Revoking %s will immediately disable any integration using it. This cannot be undone.', 'simple-wp-helpdesk' ),
					'<strong id="swh-apikey-revoke-target-label"></strong>'
				);
				?>
			</p>
			<div class="swh-apikey-modal-footer">
				<button type="button" class="button" id="swh-apikey-revoke-cancel"><?php esc_html_e( 'Cancel', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" class="button button-link-delete" id="swh-apikey-revoke-confirm"><?php esc_html_e( 'Revoke key', 'simple-wp-helpdesk' ); ?></button>
			</div>
		</div>
	</div>

	<?php /* Delete confirmation modal. Reused for every delete click; revoked keys only. */ ?>
	<div
		id="swh-apikey-delete-modal"
		class="swh-apikey-modal swh-apikey-modal--delete"
		role="dialog"
		aria-modal="true"
		aria-labelledby="swh-apikey-delete-heading"
		aria-describedby="swh-apikey-delete-desc"
		hidden>
		<div class="swh-apikey-modal-backdrop" data-swh-apikey-backdrop></div>
		<div class="swh-apikey-modal-dialog" role="document">
			<h2 id="swh-apikey-delete-heading"><?php esc_html_e( 'Delete key permanently?', 'simple-wp-helpdesk' ); ?></h2>
			<p id="swh-apikey-delete-desc">
				<strong id="swh-apikey-delete-target-label"></strong>
				<?php esc_html_e( 'This removes the record. It cannot be undone.', 'simple-wp-helpdesk' ); ?>
			</p>
			<div class="swh-apikey-modal-footer">
				<button type="button" class="button" id="swh-apikey-delete-cancel"><?php esc_html_e( 'Cancel', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" class="button button-link-delete" id="swh-apikey-delete-confirm"><?php esc_html_e( 'Delete', 'simple-wp-helpdesk' ); ?></button>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Render a single API key row. Used at initial page render AND by the JS
 * (which builds equivalent markup client-side after a generate or revoke).
 *
 * @param array<string,mixed> $entry The persisted entry (without plaintext).
 * @return void
 */
function swh_render_api_key_row( array $entry ): void {
	$id           = isset( $entry['id'] ) && is_string( $entry['id'] ) ? $entry['id'] : '';
	$label        = isset( $entry['label'] ) && is_string( $entry['label'] ) ? $entry['label'] : '';
	$scope        = isset( $entry['scope'] ) && is_string( $entry['scope'] ) ? $entry['scope'] : 'read';
	$prefix       = isset( $entry['prefix'] ) && is_string( $entry['prefix'] ) ? $entry['prefix'] : '';
	$created_at   = isset( $entry['created_at'] ) && is_numeric( $entry['created_at'] ) ? (int) $entry['created_at'] : 0;
	$last_used_at = isset( $entry['last_used_at'] ) && is_numeric( $entry['last_used_at'] ) ? (int) $entry['last_used_at'] : 0;
	$rate_limit   = isset( $entry['rate_limit'] ) && is_numeric( $entry['rate_limit'] ) ? (int) $entry['rate_limit'] : null;
	$revoked_at   = isset( $entry['revoked_at'] ) && is_numeric( $entry['revoked_at'] ) ? (int) $entry['revoked_at'] : null;

	$is_revoked = ( null !== $revoked_at && $revoked_at > 0 );
	$row_class  = $is_revoked ? 'swh-api-key-row swh-api-key-row--revoked' : 'swh-api-key-row';
	$scope_text = ( 'write' === $scope )
		? __( 'Read + Write', 'simple-wp-helpdesk' )
		: __( 'Read', 'simple-wp-helpdesk' );
	$rate_text  = ( null === $rate_limit )
		? esc_html__( 'default (60/min)', 'simple-wp-helpdesk' )
		: sprintf(
			/* translators: %d: requests per minute. */
			esc_html__( '%d / min', 'simple-wp-helpdesk' ),
			$rate_limit
		);

	$date_format_raw = get_option( 'date_format', 'Y-m-d' );
	$date_format     = is_string( $date_format_raw ) ? $date_format_raw : 'Y-m-d';
	$created_str     = $created_at > 0 ? (string) wp_date( $date_format, $created_at ) : '—';
	$last_used       = $last_used_at > 0
		? (string) wp_date( $date_format, $last_used_at )
		: esc_html__( 'Never', 'simple-wp-helpdesk' );
	$revoked_str     = $is_revoked ? (string) wp_date( $date_format, (int) $revoked_at ) : '';
	?>
	<tr class="<?php echo esc_attr( $row_class ); ?>" data-swh-apikey-id="<?php echo esc_attr( $id ); ?>">
		<td class="swh-api-key-cell-label"><?php echo esc_html( $label ); ?></td>
		<td><?php echo esc_html( $scope_text ); ?></td>
		<td><code><?php echo esc_html( $prefix ); ?>…</code></td>
		<td><?php echo esc_html( $last_used ); ?></td>
		<td><?php echo esc_html( $rate_text ); ?></td>
		<td><?php echo esc_html( $created_str ); ?></td>
		<td>
			<?php if ( $is_revoked ) : ?>
				<span class="swh-api-key-revoked-label">
					<?php
					printf(
						/* translators: %s: revoked-at date string. */
						esc_html__( 'Revoked %s', 'simple-wp-helpdesk' ),
						esc_html( $revoked_str )
					);
					?>
				</span>
				<button
					type="button"
					class="button button-link-delete swh-api-key-delete-btn"
					data-swh-apikey-id="<?php echo esc_attr( $id ); ?>"
					data-swh-apikey-label="<?php echo esc_attr( $label ); ?>"
					aria-label="<?php echo esc_attr( sprintf( /* translators: %s: API key label. */ __( 'Delete revoked key %s', 'simple-wp-helpdesk' ), $label ) ); ?>">
					<?php esc_html_e( 'Delete', 'simple-wp-helpdesk' ); ?>
				</button>
			<?php else : ?>
				<button
					type="button"
					class="button button-link-delete swh-api-key-revoke-btn"
					data-swh-apikey-id="<?php echo esc_attr( $id ); ?>"
					data-swh-apikey-label="<?php echo esc_attr( $label ); ?>"
					aria-label="
					<?php
						printf(
							/* translators: %s: API key label. */
							esc_attr__( 'Revoke key %s', 'simple-wp-helpdesk' ),
							esc_attr( $label )
						);
					?>
					">
					<?php esc_html_e( 'Revoke', 'simple-wp-helpdesk' ); ?>
				</button>
			<?php endif; ?>
		</td>
	</tr>
	<?php
}

/**
 * Enqueue the API key management JS + CSS on the Helpdesk Settings page only.
 *
 * Conditional load — keeps this bundle off every other admin page.
 *
 * @since 4.1.0
 * @param string $hook Current admin page hook suffix.
 * @return void
 */
function swh_api_keys_enqueue( $hook ): void {
	if ( 'helpdesk_ticket_page_swh-settings' !== $hook ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	wp_enqueue_style(
		'swh-api-keys',
		SWH_PLUGIN_URL . 'assets/swh-api-keys.css',
		array( 'swh-admin' ),
		SWH_VERSION
	);

	wp_enqueue_script(
		'swh-api-keys',
		SWH_PLUGIN_URL . 'assets/swh-api-keys.js',
		array( 'swh-admin' ),
		SWH_VERSION,
		true
	);

	$date_format_raw = get_option( 'date_format', 'Y-m-d' );
	$date_format     = is_string( $date_format_raw ) ? $date_format_raw : 'Y-m-d';

	wp_localize_script(
		'swh-api-keys',
		'swhApiKeys',
		array(
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( \SWH\Admin\ApiKeysAjax::NONCE_ACTION ),
			'dateFormat' => $date_format,
			'i18n'       => array(
				'copy'             => __( 'Copy', 'simple-wp-helpdesk' ),
				'copied'           => __( 'Copied!', 'simple-wp-helpdesk' ),
				'copyFailed'       => __( 'Copy failed — select the field and copy manually.', 'simple-wp-helpdesk' ),
				'copyAnnounced'    => __( 'API key copied to clipboard.', 'simple-wp-helpdesk' ),
				'generating'       => __( 'Generating…', 'simple-wp-helpdesk' ),
				'generate'         => __( 'Generate API key', 'simple-wp-helpdesk' ),
				'revoking'         => __( 'Revoking…', 'simple-wp-helpdesk' ),
				'revoke'           => __( 'Revoke', 'simple-wp-helpdesk' ),
				'revokeKey'        => __( 'Revoke key', 'simple-wp-helpdesk' ),
				/* translators: %s is the revoked-at date string. */
				'revokedAt'        => __( 'Revoked %s', 'simple-wp-helpdesk' ),
				'never'            => __( 'Never', 'simple-wp-helpdesk' ),
				'rateLimitDefault' => __( 'default (60/min)', 'simple-wp-helpdesk' ),
				/* translators: %d is the rate-limit override. */
				'rateLimitFormat'  => __( '%d / min', 'simple-wp-helpdesk' ),
				'scopeRead'        => __( 'Read', 'simple-wp-helpdesk' ),
				'scopeWrite'       => __( 'Read + Write', 'simple-wp-helpdesk' ),
				'networkError'     => __( 'Network error. Please try again.', 'simple-wp-helpdesk' ),
				'genericError'     => __( 'Something went wrong.', 'simple-wp-helpdesk' ),
				/* translators: %s is the API key label. */
				'revokeAria'       => __( 'Revoke key %s', 'simple-wp-helpdesk' ),
				'noKeysTitle'      => __( 'No API keys yet', 'simple-wp-helpdesk' ),
				'noKeysDesc'       => __( 'Generate your first key above to start using the /swh/v1 REST API.', 'simple-wp-helpdesk' ),
				'generated'        => __( 'API key generated successfully.', 'simple-wp-helpdesk' ),
				'revoked'          => __( 'API key revoked.', 'simple-wp-helpdesk' ),
				'delete'           => __( 'Delete', 'simple-wp-helpdesk' ),
				'deleting'         => __( 'Deleting…', 'simple-wp-helpdesk' ),
				/* translators: %s is the API key label. */
				'deleteAria'       => __( 'Delete revoked key %s', 'simple-wp-helpdesk' ),
				'deleted'          => __( 'API key deleted.', 'simple-wp-helpdesk' ),
			),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'swh_api_keys_enqueue' );
