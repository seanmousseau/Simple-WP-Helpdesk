<?php
/**
 * Client portal view: renders the single-ticket portal with reply, close, and reopen forms.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueue Portal v2 assets. Called from swh_render_client_portal() so
 * the bundle only loads on pages that actually render the portal.
 *
 * @since 4.0.0 (#354)
 */
function swh_portal_v2_enqueue_assets(): void {
	$asset_file = SWH_PLUGIN_DIR . 'assets/dist/portal-v2.asset.php';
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

	// wp-scripts names the CSS chunk after the SCSS filename (style.scss → style-portal-v2.css).
	wp_enqueue_style(
		'swh-portal-v2',
		SWH_PLUGIN_URL . 'assets/dist/style-portal-v2.css',
		array(),
		$version
	);
	wp_enqueue_script(
		'swh-portal-v2',
		SWH_PLUGIN_URL . 'assets/dist/portal-v2.js',
		$deps,
		$version,
		true
	);
}

/**
 * Reads the file URLs of one attachment meta value (an array, or one URL in the older formats).
 *
 * @since 4.2.3
 * @param mixed $value Meta value as WordPress returns it.
 * @return string[] URLs, no empty entries.
 */
function swh_portal_meta_file_urls( $value ): array {
	$list = is_array( $value ) ? $value : array( $value );
	return array_values( array_filter( $list, static fn( $url ): bool => is_string( $url ) && '' !== $url ) );
}

/**
 * The download chips of one message of the portal v2 thread.
 *
 * Keeps only files in the plugin's folder (swh_plugin_file_name()), the same files the file
 * gate can serve, and links each through the proxy that carries the ticket token; a raw uploads
 * URL is never returned. The caller applies the gate's reply rules (internal and parked rows).
 * The label is the original name when the map has one, else the stored name. The name maps are
 * passed in: swh_original_file_name() would query the replies once per file.
 *
 * @since 4.2.3
 * @param int              $ticket_id Ticket post ID.
 * @param array<int,mixed> $urls Stored file URLs of the message.
 * @param mixed            $names     Stored URL => original name map (anything else is ignored).
 * @return array<int,array{name:string,url:string}>
 */
function swh_portal_message_files( int $ticket_id, array $urls, $names ): array {
	$files = array();
	$seen  = array();
	foreach ( $urls as $url ) {
		if ( ! is_string( $url ) ) {
			continue;
		}
		$stored = swh_plugin_file_name( $url );
		if ( '' === $stored || isset( $seen[ $stored ] ) ) {
			continue;
		}
		$proxy = swh_get_file_proxy_url( $url, $ticket_id );
		if ( ! str_contains( (string) $proxy, 'swh_file=' ) ) {
			continue; // No ticket token: the helper returned the raw uploads URL, which is never shown.
		}
		$seen[ $stored ] = true;
		$label           = is_array( $names ) && isset( $names[ $url ] ) && is_string( $names[ $url ] ) && '' !== $names[ $url ] ? $names[ $url ] : $stored;
		$files[]         = array(
			'name' => $label,
			'url'  => (string) $proxy,
		);
	}
	return $files;
}

/**
 * Render the messenger-style thread for Portal v2.
 *
 * Treats the ticket's post body as the first synthetic customer message,
 * then loops over comment_type='helpdesk_reply' comments (skipping internal
 * notes) in chronological order. Returns the rendered HTML as a string.
 *
 * @since 4.0.0 (#354)
 *
 * @param int $ticket_id The ticket post ID.
 * @return string Rendered HTML, or empty string if the ticket doesn't exist.
 */
function swh_portal_render_thread( int $ticket_id ): string {
	$post = get_post( $ticket_id );
	if ( ! $post ) {
		return '';
	}

	$meta_email     = get_post_meta( $ticket_id, '_ticket_email', true );
	$customer_email = is_string( $meta_email ) ? $meta_email : '';

	// Same rule as the file gate: a ticket that retention parked offers no files.
	$parked = metadata_exists( 'post', $ticket_id, '_swh_retention_retry_after' );

	$messages = array(
		array(
			'id'       => 0,
			'author'   => $customer_email,
			'body'     => $post->post_content,
			'date_gmt' => $post->post_date_gmt,
			'is_staff' => false,
			'files'    => $parked ? array() : swh_portal_message_files(
				$ticket_id,
				array_merge(
					swh_portal_meta_file_urls( get_post_meta( $ticket_id, '_ticket_attachments', true ) ),
					swh_portal_meta_file_urls( get_post_meta( $ticket_id, '_ticket_attachment_url', true ) )
				),
				get_post_meta( $ticket_id, '_swh_attachment_orignames', true )
			),
		),
	);

	$comments = get_comments(
		array(
			'post_id' => $ticket_id,
			'type'    => 'helpdesk_reply',
			'orderby' => 'comment_date_gmt',
			'order'   => 'ASC',
		)
	);

	if ( is_array( $comments ) ) {
		foreach ( $comments as $c ) {
			if ( ! is_object( $c ) || ! property_exists( $c, 'comment_ID' ) ) {
				continue;
			}
			$internal_meta = get_comment_meta( (int) $c->comment_ID, '_is_internal_note', true );
			// Same rule as the file gate: any value but '' and '0' is a staff-only note.
			$is_internal = swh_is_internal_note_flag( $internal_meta );
			if ( $is_internal ) {
				continue;
			}
			$comment_id = (int) $c->comment_ID;
			// Files follow the file gate too: a parked reply shows none.
			$files = array();
			if ( ! $parked && ! metadata_exists( 'comment', $comment_id, '_swh_retention_retry_after' ) ) {
				$files = swh_portal_message_files(
					$ticket_id,
					array_merge(
						swh_portal_meta_file_urls( get_comment_meta( $comment_id, '_attachments', true ) ),
						swh_portal_meta_file_urls( get_comment_meta( $comment_id, '_attachment_url', true ) )
					),
					get_comment_meta( $comment_id, '_swh_reply_orignames', true )
				);
			}
			$messages[] = array(
				'id'       => $comment_id,
				'author'   => $c->comment_author,
				'body'     => $c->comment_content,
				'date_gmt' => $c->comment_date_gmt,
				'is_staff' => (int) $c->user_id > 0,
				'files'    => $files,
			);
		}
	}

	ob_start();
	foreach ( $messages as $msg ) {
		// @phpstan-ignore-next-line include.fileNotFound
		include SWH_PLUGIN_DIR . 'frontend/templates/portal-v2/_message.php';
	}
	return (string) ob_get_clean();
}

/**
 * The sanitized `token` parameter of a portal request, or ''.
 *
 * @since 4.3.0 (#662)
 * @return string
 */
function swh_portal_request_token(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-based auth; verified with hash_equals() in swh_portal_requested_ticket_id().
	return sanitize_text_field( wp_unslash( isset( $_GET['token'] ) && is_string( $_GET['token'] ) ? $_GET['token'] : '' ) );
}

/**
 * The ticket the request's `swh_ticket` and `token` parameters open.
 *
 * Expiry is not checked here: the caller does that with swh_is_token_expired().
 *
 * @since 4.3.0 (#662)
 * @return int<0, max> Ticket ID, or 0 when the parameters do not open a ticket.
 */
function swh_portal_requested_ticket_id(): int {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Token-based auth; params verified via hash_equals() below.
	$ticket_id = isset( $_GET['swh_ticket'] ) && is_scalar( $_GET['swh_ticket'] ) ? absint( $_GET['swh_ticket'] ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
	$token = swh_portal_request_token();
	if ( $ticket_id < 1 || '' === $token ) {
		return 0;
	}
	$post     = get_post( $ticket_id );
	$db_token = swh_get_string_meta( $ticket_id, '_ticket_token' );
	if ( ! $post || 'helpdesk_ticket' !== $post->post_type || '' === $db_token || ! hash_equals( $db_token, $token ) ) {
		return 0;
	}
	return $ticket_id;
}

/**
 * Names the ticket in the document title of its portal page (WCAG 2.4.2).
 *
 * Only a request carrying a valid, unexpired token gets the ticket's ID and
 * subject; any other keeps the page's own title.
 *
 * @since 4.3.0 (#662)
 * @param array<string, string> $parts Parts of the document title.
 * @return array<string, string>
 */
function swh_portal_document_title( array $parts ): array {
	static $titles = array();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked in swh_portal_requested_ticket_id().
	$requested = isset( $_GET['swh_ticket'] ) && is_scalar( $_GET['swh_ticket'] ) ? absint( $_GET['swh_ticket'] ) : 0;
	$key       = $requested . ':' . swh_portal_request_token();

	if ( ! isset( $titles[ $key ] ) ) {
		$titles[ $key ] = '';
		$ticket_id      = swh_portal_requested_ticket_id();
		$post           = $ticket_id ? get_post( $ticket_id ) : null;
		if ( $post && ! swh_is_token_expired( $ticket_id ) ) {
			$uid            = swh_get_string_meta( $ticket_id, '_ticket_uid' );
			$titles[ $key ] = esc_html( '' === $uid ? $post->post_title : sprintf( '[%s] %s', $uid, $post->post_title ) );
		}
	}
	if ( '' !== $titles[ $key ] ) {
		$parts['title'] = $titles[ $key ];
	}
	return $parts;
}
add_filter( 'document_title_parts', 'swh_portal_document_title' );

/**
 * Renders the client portal view for a single ticket.
 *
 * Called from the router (swh_ticket_frontend or swh_helpdesk_portal_shortcode)
 * inside an ob_start() context. Echoes HTML directly; the caller handles
 * ob_get_clean(). Validates the ticket token via hash_equals() before rendering.
 *
 * @return void
 */
function swh_render_client_portal() {
	$defs            = swh_get_defaults();
	$closed_status   = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' );
	$resolved_status = swh_get_string_option( 'swh_resolved_status', is_string( $defs['swh_resolved_status'] ) ? $defs['swh_resolved_status'] : '' );
	$reopened_status = swh_get_string_option( 'swh_reopened_status', is_string( $defs['swh_reopened_status'] ) ? $defs['swh_reopened_status'] : '' );
	$default_status  = swh_get_string_option( 'swh_default_status', is_string( $defs['swh_default_status'] ) ? $defs['swh_default_status'] : '' );
	$spam_method     = swh_get_string_option( 'swh_spam_method', 'none' );
	$theme_attr      = ( in_array( swh_get_string_option( 'swh_portal_theme', 'auto' ), array( 'light', 'dark' ), true ) ? ' data-swh-theme="' . esc_attr( swh_get_string_option( 'swh_portal_theme', 'auto' ) ) . '"' : '' );

	$ticket_id = swh_portal_requested_ticket_id();
	$post      = $ticket_id ? get_post( $ticket_id ) : null;
	$token     = swh_portal_request_token(); // The portal v2 templates read it.

	if ( ! $ticket_id || ! $post ) {
		echo '<div class="swh-helpdesk-wrapper"' . $theme_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded attribute string
		echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html( swh_get_string_option( 'swh_msg_err_invalid', is_string( $defs['swh_msg_err_invalid'] ) ? $defs['swh_msg_err_invalid'] : '' ) ) . '</div>';
		echo '</div>';
		return;
	}

	if ( swh_is_token_expired( $ticket_id ) ) {
		echo '<div class="swh-helpdesk-wrapper"' . $theme_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded attribute string
		echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html( swh_get_string_option( 'swh_msg_err_expired', is_string( $defs['swh_msg_err_expired'] ) ? $defs['swh_msg_err_expired'] : '' ) ) . '</div>';
		swh_render_lookup_form();
		// (#346) After token-expiry render, move focus to the lookup form so keyboard users
		// don't have to Tab past everything to reach the recovery input.
		echo '<script>document.addEventListener("DOMContentLoaded",function(){var i=document.getElementById("swh-lookup-email");if(i){i.focus({preventScroll:false});}});</script>';
		echo '</div>';
		return;
	}

	$ticket_name = swh_get_string_meta( $ticket_id, '_ticket_name' );
	$data        = array(
		'name'       => $ticket_name ? $ticket_name : 'Client',
		'email'      => swh_get_string_meta( $ticket_id, '_ticket_email' ),
		'ticket_id'  => swh_get_string_meta( $ticket_id, '_ticket_uid' ),
		'title'      => $post->post_title,
		'status'     => swh_get_string_meta( $ticket_id, '_ticket_status' ),
		'priority'   => swh_get_string_meta( $ticket_id, '_ticket_priority' ),
		'ticket_url' => swh_get_secure_ticket_link( $ticket_id ),
		'admin_url'  => swh_admin_ticket_url( $ticket_id ),
		'message'    => '',
	);

	// Rate-limit frontend POST actions to one per 30 seconds per action + ticket + IP.
	// Each action type has its own key so that closing a ticket does not block the
	// immediate reopen attempt (and vice-versa).
	$is_close       = isset( $_POST['swh_user_close_ticket_submit'] );
	$is_reopen      = isset( $_POST['swh_user_reopen_submit'] );
	$is_reply       = isset( $_POST['swh_user_reply_submit'] );
	$is_post_action = $is_close || $is_reopen || $is_reply;
	$rl_key         = '';
	if ( $is_post_action ) {
		$rl_key = ( $is_close ? 'portal_close_' : ( $is_reopen ? 'portal_reopen_' : 'portal_reply_' ) ) . $ticket_id;
		if ( swh_is_rate_limited( $rl_key, 30 ) ) {
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'Please wait a moment before submitting again.', 'simple-wp-helpdesk' ) . '</div>';
			$is_post_action = false;
		}
	}

	if ( $is_post_action && isset( $_POST['swh_user_close_ticket_submit'], $_POST['swh_close_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_close_nonce'] ) ? $_POST['swh_close_nonce'] : '' ) ), 'swh_user_close' ) ) {
		swh_set_ticket_status( $ticket_id, $closed_status );
		delete_post_meta( $ticket_id, '_resolved_timestamp' );
		swh_portal_insert_reply(
			$ticket_id,
			$data['name'],
			$data['email'],
			array(
				'body'             => __( 'TICKET CLOSED BY CLIENT', 'simple-wp-helpdesk' ),
				'is_status_marker' => true,
				'mark_unread'      => false,
			)
		);
		$admin_email = swh_get_admin_email( $ticket_id );
		swh_send_email( $admin_email, 'swh_em_admin_closed_sub', 'swh_em_admin_closed_body', $data );
		swh_send_email( $data['email'], 'swh_em_user_closed_sub', 'swh_em_user_closed_body', $data );
		$close_msg = esc_html( swh_get_string_option( 'swh_msg_success_closed', is_string( $defs['swh_msg_success_closed'] ) ? $defs['swh_msg_success_closed'] : '' ) );
		// CSAT widget — gated on portal.csat_enabled (v4.0.3 #471). When disabled,
		// only the close-success message renders — no DOM emission, no AJAX surface.
		$csat_enabled = (bool) swh_get_option( 'portal', 'csat_enabled', true );
		if ( $csat_enabled ) {
			/* translators: %d: the star rating the client gave, 1 to 5 */
			$csat_rated_text = __( 'Your rating: %d of 5', 'simple-wp-helpdesk' );
			$csat_nonce      = wp_create_nonce( 'swh_csat_' . $ticket_id );
			$csat_prompt     = swh_get_string_option( 'swh_csat_prompt', is_string( $defs['swh_csat_prompt'] ) ? $defs['swh_csat_prompt'] : '' );
			$csat_thanks     = swh_get_string_option( 'swh_csat_thanks', is_string( $defs['swh_csat_thanks'] ) ? $defs['swh_csat_thanks'] : '' );
			$csat_skip       = swh_get_string_option( 'swh_csat_skip_label', is_string( $defs['swh_csat_skip_label'] ) ? $defs['swh_csat_skip_label'] : '' );
			echo '<div id="swh-csat" class="swh-alert swh-alert-info" role="status" aria-label="' . esc_attr__( 'Customer satisfaction rating', 'simple-wp-helpdesk' ) . '" data-ticket="' . esc_attr( (string) $ticket_id ) . '" data-nonce="' . esc_attr( $csat_nonce ) . '" data-ajaxurl="' . esc_attr( admin_url( 'admin-ajax.php' ) ) . '" data-rated-text="' . esc_attr( $csat_rated_text ) . '" data-error-text="' . esc_attr( __( 'Your rating could not be saved. Please try again.', 'simple-wp-helpdesk' ) ) . '" data-success="' . esc_attr( $close_msg ) . '">';
			echo '<p style="margin:0 0 10px 0;"><strong>' . esc_html( $csat_prompt ) . '</strong></p>';
			echo '<div class="swh-csat-stars">';
			for ( $i = 1; $i <= 5; $i++ ) {
				/* translators: %d: star rating value */
				echo '<button type="button" class="swh-csat-star" data-rating="' . esc_attr( (string) $i ) . '" aria-label="' . esc_attr( sprintf( __( '%d star', 'simple-wp-helpdesk' ), $i ) ) . '">&#9733;</button>';
			}
			echo '</div>';
			echo '<p style="margin:8px 0 0 0;"><a href="#" id="swh-csat-skip">' . esc_html( $csat_skip ) . '</a></p>';
			echo '</div>';
			echo '<div id="swh-csat-thanks" class="swh-alert swh-alert-success" style="display:none;" role="status" tabindex="-1">' . esc_html( $csat_thanks ) . '</div>';
			echo '<div id="swh-close-success" class="swh-alert swh-alert-success" style="display:none;" role="status">' . $close_msg . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $close_msg already esc_html()'d above.
		} else {
			echo '<div id="swh-close-success" class="swh-alert swh-alert-success" role="status">' . $close_msg . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $close_msg already esc_html()'d above.
		}
		$data['status'] = $closed_status;
	} elseif ( $is_post_action && isset( $_POST['swh_user_reopen_submit'], $_POST['swh_reopen_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_reopen_nonce'] ) ? $_POST['swh_reopen_nonce'] : '' ) ), 'swh_user_reopen' ) ) {
		if ( swh_check_antispam( false ) ) {
			swh_release_rate_limit( $rl_key );
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html( swh_get_string_option( 'swh_msg_err_spam', is_string( $defs['swh_msg_err_spam'] ) ? $defs['swh_msg_err_spam'] : '' ) ) . '</div>';
		} elseif ( swh_reply_too_long( __( 'TICKET RE-OPENED:', 'simple-wp-helpdesk' ) . " \n" . ( isset( $_POST['ticket_reopen_text'] ) && is_string( $_POST['ticket_reopen_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ticket_reopen_text'] ) ) : '' ) ) ) {
			// Measured with the prefix the stored line gets. Refused before the ticket is
			// re-opened or any file is stored, so the ticket stays closed and the lock is released.
			swh_release_rate_limit( $rl_key );
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'Your reply is too long. The limit is 64 KB.', 'simple-wp-helpdesk' ) . '</div>';
		} else {
			$reply_text = isset( $_POST['ticket_reopen_text'] ) && is_string( $_POST['ticket_reopen_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ticket_reopen_text'] ) ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$reopen_files     = isset( $_FILES['swh_reopen_attachments'] ) && is_array( $_FILES['swh_reopen_attachments'] ) ? $_FILES['swh_reopen_attachments'] : array();
			$reopen_orignames = null;
			$reopen_skipped   = 0;
			$reopen_rejected  = array();
			// $_FILES array is validated and sanitized inside swh_handle_multiple_uploads(); cannot apply sanitize_text_field() to a file array.
			$attach_urls = swh_handle_multiple_uploads( $reopen_files, $reopen_orignames, $reopen_skipped, $reopen_rejected );
			$has_files   = ! empty( $attach_urls ); // Derive from actual upload result, not raw file names.
			swh_set_ticket_status( $ticket_id, $reopened_status );
			delete_post_meta( $ticket_id, '_resolved_timestamp' );
			if ( $reply_text ) {
				$comment_content = __( 'TICKET RE-OPENED:', 'simple-wp-helpdesk' ) . " \n" . $reply_text;
			} elseif ( $has_files ) {
				$comment_content = __( 'TICKET RE-OPENED:', 'simple-wp-helpdesk' ) . ' ' . __( 'Attached file(s)', 'simple-wp-helpdesk' );
			} else {
				$comment_content = __( 'TICKET RE-OPENED BY CLIENT', 'simple-wp-helpdesk' );
			}
			$has_message = $reply_text || $has_files;
			$comment_id  = swh_portal_insert_reply(
				$ticket_id,
				$data['name'],
				$data['email'],
				array(
					'body'             => $comment_content,
					'attachment_urls'  => $attach_urls,
					'attachment_names' => is_array( $reopen_orignames ) ? $reopen_orignames : array(),
					'is_status_marker' => ! $has_message,
				)
			);
			// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- dynamic fallback intentional
			$data['message']                  = $reply_text ? $reply_text : ( $has_files ? __( 'Attached file(s)', 'simple-wp-helpdesk' ) : '' );
			$admin_email                      = swh_get_admin_email( $ticket_id );
			list( $proxy_urls, $proxy_names ) = swh_proxy_attachments( $attach_urls, $ticket_id, is_array( $reopen_orignames ) ? $reopen_orignames : array() );
			if ( $comment_id || ! $has_message ) {
				swh_send_email( $admin_email, 'swh_em_admin_reopen_sub', 'swh_em_admin_reopen_body', $data, $proxy_urls, 0, $proxy_names );
				swh_send_email( $data['email'], 'swh_em_user_reopen_sub', 'swh_em_user_reopen_body', $data );
				echo '<div class="swh-alert swh-alert-success" role="status">' . esc_html( swh_get_string_option( 'swh_msg_success_reopen', is_string( $defs['swh_msg_success_reopen'] ) ? $defs['swh_msg_success_reopen'] : '' ) ) . '</div>';
			} else {
				// The ticket is open again and the admin email carries the text. It has no
				// file links, because the files are removed below.
				if ( swh_portal_may_email_unsaved( $rl_key ) ) {
					swh_send_email( $admin_email, 'swh_em_admin_reopen_sub', 'swh_em_admin_reopen_body', $data );
					swh_send_email( $data['email'], 'swh_em_user_reopen_sub', 'swh_em_user_reopen_body', $data );
				}
				swh_portal_discard_unsaved( $rl_key, $attach_urls );
				echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'Your ticket was re-opened, but your message could not be saved. Please send it again as a reply.', 'simple-wp-helpdesk' ) . '</div>';
			}
			$reopen_notice = swh_upload_rejection_message( $reopen_rejected );
			if ( '' !== $reopen_notice ) {
				echo '<div class="swh-alert swh-alert-warning" role="status">' . esc_html( $reopen_notice ) . '</div>';
			}
			$data['status'] = $reopened_status;
		} // end anti-spam else
	} elseif ( $is_post_action && isset( $_POST['swh_user_reply_submit'], $_POST['swh_reply_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_reply_nonce'] ) ? $_POST['swh_reply_nonce'] : '' ) ), 'swh_user_reply' ) ) {
		$reply_text = isset( $_POST['ticket_reply_text'] ) && is_string( $_POST['ticket_reply_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ticket_reply_text'] ) ) : '';
		if ( 0 === strcasecmp( swh_get_string_meta( $ticket_id, '_ticket_status' ), $closed_status ) ) {
			// A Closed ticket takes no reply; the client reopens it first. Nothing is stored.
			swh_release_rate_limit( $rl_key );
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'This ticket is closed. Reopen it to send a reply.', 'simple-wp-helpdesk' ) . '</div>';
		} elseif ( swh_check_antispam( false ) ) { // No CAPTCHA: the client has a private ticket link.
			swh_release_rate_limit( $rl_key );
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html( swh_get_string_option( 'swh_msg_err_spam', is_string( $defs['swh_msg_err_spam'] ) ? $defs['swh_msg_err_spam'] : '' ) ) . '</div>';
		} elseif ( swh_reply_too_long( $reply_text ) ) {
			// Refused before any file is stored; nothing was saved, so the lock is released.
			swh_release_rate_limit( $rl_key );
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'Your reply is too long. The limit is 64 KB.', 'simple-wp-helpdesk' ) . '</div>';
		} else {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$reply_files     = isset( $_FILES['swh_user_reply_attachments'] ) && is_array( $_FILES['swh_user_reply_attachments'] ) ? $_FILES['swh_user_reply_attachments'] : array();
			$reply_orignames = null;
			$reply_skipped   = 0;
			$reply_rejected  = array();
			// $_FILES array is validated and sanitized inside swh_handle_multiple_uploads(); cannot apply sanitize_text_field() to a file array.
			$attach_urls = swh_handle_multiple_uploads( $reply_files, $reply_orignames, $reply_skipped, $reply_rejected );
			$has_files   = ! empty( $attach_urls ); // Derive from actual upload result, not raw file names.
			if ( $reply_text || $has_files ) {
				$comment_content = $reply_text ? $reply_text : __( 'Attached file(s)', 'simple-wp-helpdesk' );
				$comment_id      = swh_portal_insert_reply(
					$ticket_id,
					$data['name'],
					$data['email'],
					array(
						'body'             => $comment_content,
						'attachment_urls'  => $attach_urls,
						'attachment_names' => is_array( $reply_orignames ) ? $reply_orignames : array(),
					)
				);
				// A reply to a resolved ticket re-opens it, but only when the reply is saved
				// and the ticket is still resolved now (it may have been closed meanwhile).
				if ( $comment_id && $resolved_status === $data['status'] && swh_portal_status_is( $ticket_id, $resolved_status ) ) {
					$data['status'] = $reopened_status;
					swh_set_ticket_status( $ticket_id, $reopened_status );
					delete_post_meta( $ticket_id, '_resolved_timestamp' );
				}
				$data['message']                  = $reply_text ? $reply_text : __( 'Attached file(s)', 'simple-wp-helpdesk' );
				$admin_email                      = swh_get_admin_email( $ticket_id );
				list( $proxy_urls, $proxy_names ) = swh_proxy_attachments( $attach_urls, $ticket_id, is_array( $reply_orignames ) ? $reply_orignames : array() );
				if ( $comment_id ) {
					swh_send_email( $admin_email, 'swh_em_admin_reply_sub', 'swh_em_admin_reply_body', $data, $proxy_urls, 0, $proxy_names );
					echo '<div class="swh-alert swh-alert-success" role="status">' . esc_html( swh_get_string_option( 'swh_msg_success_reply', is_string( $defs['swh_msg_success_reply'] ) ? $defs['swh_msg_success_reply'] : '' ) ) . '</div>';
				} else {
					// The admin email carries the text, so it is not lost. It has no file
					// links, because the files are removed below.
					if ( swh_portal_may_email_unsaved( $rl_key ) ) {
						swh_send_email( $admin_email, 'swh_em_admin_reply_sub', 'swh_em_admin_reply_body', $data );
					}
					swh_portal_discard_unsaved( $rl_key, $attach_urls );
					echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'Your reply could not be saved. Please try again.', 'simple-wp-helpdesk' ) . '</div>';
				}
				$reply_notice = swh_upload_rejection_message( $reply_rejected );
				if ( '' !== $reply_notice ) {
					echo '<div class="swh-alert swh-alert-warning" role="status">' . esc_html( $reply_notice ) . '</div>';
				}
			} else {
				swh_release_rate_limit( $rl_key );
				$refused = swh_upload_rejection_message( $reply_rejected );
				echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html( '' !== $refused ? $refused : __( 'Please type a message or attach a file.', 'simple-wp-helpdesk' ) ) . '</div>';
			}
		} // end anti-spam else
	} elseif ( $is_post_action ) {
		// The form is out of date (nonce missing or expired), so nothing was done.
		swh_release_rate_limit( $rl_key );
		echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'This page is out of date, so nothing was sent. Please reload it and try again.', 'simple-wp-helpdesk' ) . '</div>';
	}
	// v4.0.0 #354 — Portal v2 messenger layout.
	$meta_status = get_post_meta( $ticket_id, '_ticket_status', true );
	$meta_prio   = get_post_meta( $ticket_id, '_ticket_priority', true );
	$title       = $post->post_title;
	$status      = is_string( $meta_status ) ? $meta_status : '';
	$priority    = is_string( $meta_prio ) ? $meta_prio : '';
	// Only the explicit Closed status hides the "Close ticket" menu item.
	// A Resolved ticket still shows "Close ticket" so the customer can
	// confirm closure (matches legacy portal behavior). Case-insensitive
	// because settings store "Closed" but swh_set_ticket_status writes
	// the canonical lowercase form to the meta.
	$is_closed = ( 0 === strcasecmp( $status, $closed_status ) );

	swh_portal_v2_enqueue_assets();

	echo '<div id="swh-portal-app" class="swh-portal-v2 swh-helpdesk-wrapper"' . $theme_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $theme_attr is built with esc_attr() above
	// CSAT widget — render once a ticket is closed and the client hasn't rated yet.
	// (#477) Portal v2's close path is a server redirect; the legacy inline-render
	// branch above only fires on POST-back, so without this block the v4.0.3
	// portal.csat_enabled toggle has no effect for portal v2 users.
	$csat_enabled  = (bool) swh_get_option( 'portal', 'csat_enabled', true );
	$rated_meta    = get_post_meta( $ticket_id, '_ticket_csat', true );
	$already_rated = is_scalar( $rated_meta ) ? (string) $rated_meta : '';
	if ( $is_closed && $csat_enabled && '' === $already_rated ) {
		/* translators: %d: the star rating the client gave, 1 to 5 */
		$csat_rated_text = __( 'Your rating: %d of 5', 'simple-wp-helpdesk' );
		$csat_nonce      = wp_create_nonce( 'swh_csat_' . $ticket_id );
		$csat_prompt     = swh_get_string_option( 'swh_csat_prompt', is_string( $defs['swh_csat_prompt'] ) ? $defs['swh_csat_prompt'] : '' );
		$csat_thanks     = swh_get_string_option( 'swh_csat_thanks', is_string( $defs['swh_csat_thanks'] ) ? $defs['swh_csat_thanks'] : '' );
		$csat_skip       = swh_get_string_option( 'swh_csat_skip_label', is_string( $defs['swh_csat_skip_label'] ) ? $defs['swh_csat_skip_label'] : '' );
		echo '<div id="swh-csat" class="swh-alert swh-alert-info" role="status" aria-label="' . esc_attr__( 'Customer satisfaction rating', 'simple-wp-helpdesk' ) . '" data-ticket="' . esc_attr( (string) $ticket_id ) . '" data-nonce="' . esc_attr( $csat_nonce ) . '" data-ajaxurl="' . esc_attr( admin_url( 'admin-ajax.php' ) ) . '" data-rated-text="' . esc_attr( $csat_rated_text ) . '" data-error-text="' . esc_attr( __( 'Your rating could not be saved. Please try again.', 'simple-wp-helpdesk' ) ) . '">';
		echo '<p style="margin:0 0 10px 0;"><strong>' . esc_html( $csat_prompt ) . '</strong></p>';
		echo '<div class="swh-csat-stars">';
		for ( $i = 1; $i <= 5; $i++ ) {
			/* translators: %d: star rating value */
			echo '<button type="button" class="swh-csat-star" data-rating="' . esc_attr( (string) $i ) . '" aria-label="' . esc_attr( sprintf( __( '%d star', 'simple-wp-helpdesk' ), $i ) ) . '">&#9733;</button>';
		}
		echo '</div>';
		echo '<p style="margin:8px 0 0 0;"><a href="#" id="swh-csat-skip">' . esc_html( $csat_skip ) . '</a></p>';
		echo '</div>';
		echo '<div id="swh-csat-thanks" class="swh-alert swh-alert-success" style="display:none;" role="status" tabindex="-1">' . esc_html( $csat_thanks ) . '</div>';
	}
	// @phpstan-ignore-next-line include.fileNotFound
	include SWH_PLUGIN_DIR . 'frontend/templates/portal-v2/header.php';
	// @phpstan-ignore-next-line include.fileNotFound
	include SWH_PLUGIN_DIR . 'frontend/templates/portal-v2/thread.php';
	// A Closed ticket takes no reply: the client reopens it first (decision 9).
	if ( $is_closed ) {
		// @phpstan-ignore-next-line include.fileNotFound
		include SWH_PLUGIN_DIR . 'frontend/templates/portal-v2/closed.php';
	} else {
		// @phpstan-ignore-next-line include.fileNotFound
		include SWH_PLUGIN_DIR . 'frontend/templates/portal-v2/composer.php';
	}
	echo '</div>';
}

/**
 * Renders the portal no-token view.
 *
 * Logged-in WP users see a table of their open tickets with secure links.
 * Guests see the ticket lookup form so they can request their links by email.
 *
 * @return void
 */
function swh_render_portal_no_token() {
	$theme_attr = ( in_array( swh_get_string_option( 'swh_portal_theme', 'auto' ), array( 'light', 'dark' ), true ) ? ' data-swh-theme="' . esc_attr( swh_get_string_option( 'swh_portal_theme', 'auto' ) ) . '"' : '' );
	echo '<div class="swh-helpdesk-wrapper"' . $theme_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded attribute string

	if ( is_user_logged_in() ) {
		$current_user  = wp_get_current_user();
		$defs          = swh_get_defaults();
		$closed_status = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' );

		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$tickets = get_posts(
			array(
				'post_type'        => 'helpdesk_ticket',
				'swh_portal_query' => true, // Client view by email: not staff access, see swh_ticket_access_restrict_query().
				'posts_per_page'   => -1,
				'post_status'      => 'publish',
				'meta_query'       => array(
					'relation' => 'AND',
					array(
						'key'   => '_ticket_email',
						'value' => $current_user->user_email,
					),
					array(
						'key'     => '_ticket_status',
						'value'   => $closed_status,
						'compare' => '!=',
					),
				),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$tickets = is_array( $tickets ) ? $tickets : array();

		echo '<h2 class="swh-my-tickets-heading">' . esc_html__( 'My Open Tickets', 'simple-wp-helpdesk' ) . '</h2>';

		if ( empty( $tickets ) ) {
			echo '<div class="swh-empty-state">' .
				'<svg class="swh-empty-state-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">' .
				'<path d="M20 4H4C2.9 4 2 4.9 2 6v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 14H4v-6h16v6zM4 8V6h16v2H4z"/>' .
				'</svg>' .
				'<p class="swh-empty-state-title">' . esc_html__( 'No open tickets', 'simple-wp-helpdesk' ) . '</p>' .
				'<p class="swh-empty-state-desc">' . esc_html__( 'Submit a ticket to get started.', 'simple-wp-helpdesk' ) . '</p>' .
				'</div>';
		} else {
			echo '<ul class="swh-ticket-card-list" role="list" aria-label="' . esc_attr__( 'My open tickets', 'simple-wp-helpdesk' ) . '">';
			foreach ( $tickets as $ticket ) {
				$uid          = swh_get_string_meta( $ticket->ID, '_ticket_uid' );
				$status       = swh_get_string_meta( $ticket->ID, '_ticket_status' );
				$status_slug  = sanitize_title( $status );
				$unread       = get_post_meta( $ticket->ID, '_swh_unread', true );
				$link         = swh_get_secure_ticket_link( $ticket->ID );
				$modified_gmt = $ticket->post_modified_gmt;
				$utc_ts       = $modified_gmt ? strtotime( $modified_gmt . ' UTC' ) : false;
				$utc_ts       = false !== $utc_ts ? $utc_ts : time();
				$date_fmt     = get_option( 'date_format' );
				$time_fmt     = get_option( 'time_format' );
				$fmt          = ( is_string( $date_fmt ) ? $date_fmt : 'F j, Y' ) . ' ' . ( is_string( $time_fmt ) ? $time_fmt : 'g:i a' );
				$disp         = wp_date( $fmt, $utc_ts );
				$disp         = is_string( $disp ) ? $disp : gmdate( 'Y-m-d H:i', $utc_ts );
				$card_class   = 'swh-ticket-card' . ( $unread ? ' swh-ticket-card--unread' : '' );
				echo '<li class="' . esc_attr( $card_class ) . '">';
				echo '<span class="swh-badge swh-badge-' . esc_attr( $status_slug ) . '">' . esc_html( $status ) . '</span>';
				echo '<div class="swh-ticket-card-body">';
				echo '<p class="swh-ticket-card-title">' . esc_html( $ticket->post_title ) . '</p>';
				echo '<p class="swh-ticket-card-meta">' . esc_html( $uid ) . ' &middot; ';
				echo '<time class="swh-timestamp" datetime="' . esc_attr( gmdate( 'c', $utc_ts ) ) . '" title="' . esc_attr( $disp ) . '">' . esc_html( $disp ) . '</time>';
				echo '</p>';
				echo '</div>';
				if ( $link ) {
					/* translators: %s: ticket subject */
					echo '<a href="' . esc_url( $link ) . '" class="swh-btn swh-btn-sm" aria-label="' . esc_attr( sprintf( __( 'View ticket: %s', 'simple-wp-helpdesk' ), $ticket->post_title ) ) . '">' . esc_html__( 'View', 'simple-wp-helpdesk' ) . ' &rarr;</a>';
				} else {
					echo '<span class="swh-muted">' . esc_html__( 'Link unavailable', 'simple-wp-helpdesk' ) . '</span>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}
	} else {
		swh_render_lookup_form();
	}

	echo '</div>';
}

/**
 * Inserts a client reply or status marker from the portal.
 *
 * Thin wrapper around `swh_insert_helpdesk_reply()` (invariant #20) with the
 * values every portal action shares. Portal forms post plain text, and the
 * portal sends its own emails.
 *
 * @since 4.2.0
 * @param int                 $ticket_id Ticket post ID.
 * @param string              $name      Client display name.
 * @param string              $email     Client email; may be empty.
 * @param array<string,mixed> $data      Helper data for this action (`body`, attachments, flags).
 * @return int|false New comment ID, or false when the reply was not saved.
 */
function swh_portal_insert_reply( int $ticket_id, string $name, string $email, array $data ) {
	return swh_insert_helpdesk_reply(
		$ticket_id,
		array_merge(
			array(
				'author_name'        => $name,
				'author_email'       => $email,
				'body_is_plain_text' => true,
				'dispatch_email'     => false,
			),
			$data
		),
		array( 'source' => 'portal' )
	);
}

/**
 * Tells whether staff may be emailed about a portal message that could not be saved.
 *
 * A failed save releases the action's rate-limit lock, so a client who can make
 * saves fail on purpose could otherwise flood staff with email. This separate
 * lock keeps the limit at one such email per 30 seconds.
 *
 * @since 4.2.0
 * @param string $rl_key Rate-limit key of the action, e.g. `portal_reply_42`.
 * @return bool True when the email may be sent.
 */
function swh_portal_may_email_unsaved( string $rl_key ): bool {
	return ! swh_is_rate_limited( $rl_key . '_unsaved', 30 );
}

/**
 * Cleans up after a portal message that could not be saved, so the client can send
 * it again at once.
 *
 * @since 4.2.0
 * @param string   $rl_key    Rate-limit key to release.
 * @param string[] $file_urls Uploaded files that nothing links to.
 * @return void
 */
function swh_portal_discard_unsaved( string $rl_key, array $file_urls ): void {
	swh_discard_uploads( $file_urls );
	swh_release_rate_limit( $rl_key );
}

/**
 * Tells whether the portal v2 script sent this request and expects JSON.
 *
 * @since 4.2.0
 * @return bool
 */
function swh_portal_v2_wants_json(): bool {
	$accept_header = isset( $_SERVER['HTTP_ACCEPT'] ) && is_string( $_SERVER['HTTP_ACCEPT'] )
		? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) )
		: '';
	$xhr_header    = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) && is_string( $_SERVER['HTTP_X_REQUESTED_WITH'] )
		? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) )
		: '';
	return ( false !== strpos( $accept_header, 'application/json' ) ) || ( 'XMLHttpRequest' === $xhr_header );
}

/**
 * Ends a portal v2 request with a message: JSON for the script, a page otherwise.
 *
 * Never redirects to the portal. A redirect looks like success, both to the script
 * and to a client without JavaScript.
 *
 * @since 4.2.0
 * @param string       $message    Translated plain-text message.
 * @param int          $status     HTTP status code.
 * @param string|false $portal_url Optional. Portal link to offer on the page.
 * @return never
 */
function swh_portal_v2_refuse( string $message, int $status, $portal_url = '' ) {
	if ( swh_portal_v2_wants_json() ) {
		wp_send_json_error( array( 'message' => $message ), $status );
	}
	swh_portal_v2_message_page( $message, $status, $portal_url );
}

/**
 * Tells whether a ticket has the given status right now.
 *
 * Clears the post-meta cache for the ticket first, so the answer is read from the
 * database and not from a copy loaded earlier in this request.
 *
 * @since 4.2.1
 * @param int    $ticket_id Ticket ID.
 * @param string $status    Status to compare with.
 * @return bool
 */
function swh_portal_status_is( int $ticket_id, string $status ): bool {
	wp_cache_delete( $ticket_id, 'post_meta' );
	return swh_get_string_meta( $ticket_id, '_ticket_status' ) === $status;
}

/**
 * Ends a portal v2 request with a plain message page that links back to the ticket.
 *
 * @since 4.2.0
 * @param string       $message    Translated plain-text message.
 * @param int          $status     HTTP status code.
 * @param string|false $portal_url Portal link, or an empty value for no link.
 * @return never
 */
function swh_portal_v2_message_page( string $message, int $status, $portal_url ) {
	$args = array( 'response' => $status );
	if ( $portal_url ) {
		$args['link_url']  = $portal_url;
		$args['link_text'] = esc_html( __( 'Back to your ticket', 'simple-wp-helpdesk' ) );
	}
	wp_die( esc_html( $message ), '', $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $args holds a status code, a URL (escaped by wp_die()) and a label escaped above; WordPress 6.0 escapes link_url only.
}

// ── admin-post.php handlers for portal v2 actions ────────────────────────────
// These are registered as nopriv so unauthenticated portal visitors can
// submit without being redirected to wp-login.php.

add_action( 'admin_post_nopriv_swh_portal_reply', 'swh_handle_portal_v2_reply' );
add_action( 'admin_post_swh_portal_reply', 'swh_handle_portal_v2_reply' );

/**
 * Handles the portal v2 reply form submission (admin-post.php pathway).
 *
 * Validates the token and saves the reply. The portal script gets JSON; a client
 * without JavaScript is redirected back to the portal. Every request that saves
 * nothing ends with an error (see swh_portal_v2_refuse()).
 * Mirrors the inline POST logic in swh_render_client_portal() for the reply case.
 *
 * @return void
 */
function swh_handle_portal_v2_reply() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified via wp_verify_nonce() below.
	$ticket_id = isset( $_POST['ticket_id'] ) && is_scalar( $_POST['ticket_id'] ) ? absint( $_POST['ticket_id'] ) : 0;
	$token     = sanitize_text_field( wp_unslash( isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? $_POST['token'] : '' ) );
	$nonce_val = sanitize_text_field( wp_unslash( isset( $_POST['swh_portal_reply_nonce'] ) && is_string( $_POST['swh_portal_reply_nonce'] ) ? $_POST['swh_portal_reply_nonce'] : '' ) );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$post       = $ticket_id ? get_post( $ticket_id ) : null;
	$db_token   = $ticket_id ? swh_get_string_meta( $ticket_id, '_ticket_token' ) : '';
	$portal_url = $ticket_id ? swh_get_secure_ticket_link( $ticket_id ) : '';

	if (
		! $post ||
		'helpdesk_ticket' !== $post->post_type ||
		'' === $db_token ||
		'' === $token ||
		! hash_equals( $db_token, $token ) ||
		! wp_verify_nonce( $nonce_val, 'swh_portal_reply' )
	) {
		swh_portal_v2_refuse( __( 'Invalid request.', 'simple-wp-helpdesk' ), 403 );
	}

	if ( swh_is_token_expired( $ticket_id ) ) {
		swh_portal_v2_refuse( __( 'This link has expired. Please request a new link.', 'simple-wp-helpdesk' ), 403 );
	}

	$defs            = swh_get_defaults();
	$resolved_status = swh_get_string_option( 'swh_resolved_status', is_string( $defs['swh_resolved_status'] ) ? $defs['swh_resolved_status'] : '' );
	$reopened_status = swh_get_string_option( 'swh_reopened_status', is_string( $defs['swh_reopened_status'] ) ? $defs['swh_reopened_status'] : '' );
	$meta_status     = swh_get_string_meta( $ticket_id, '_ticket_status' );
	$meta_email      = swh_get_string_meta( $ticket_id, '_ticket_email' );
	$ticket_name     = swh_get_string_meta( $ticket_id, '_ticket_name' );
	$reply_text      = isset( $_POST['reply_body'] ) && is_string( $_POST['reply_body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reply_body'] ) ) : '';

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated inside swh_handle_multiple_uploads().
	$attach_files = isset( $_FILES['attachments'] ) && is_array( $_FILES['attachments'] ) ? $_FILES['attachments'] : array();

	// The lock is held while the request is processed and released when nothing was
	// saved. A client can retry at once, but only one attempt at a time.
	$rl_key = 'portal_reply_' . $ticket_id;
	if ( swh_is_rate_limited( 'portal_reply_' . $ticket_id, 30 ) ) {
		swh_portal_v2_refuse( __( 'Please wait a moment before submitting again.', 'simple-wp-helpdesk' ), 429, $portal_url );
	}

	// A Closed ticket takes no reply; the client reopens it first. Refused before any file is stored.
	$closed_status = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' );
	if ( 0 === strcasecmp( $meta_status, $closed_status ) ) {
		swh_release_rate_limit( $rl_key );
		swh_portal_v2_refuse( __( 'This ticket is closed. Reopen it to send a reply.', 'simple-wp-helpdesk' ), 409, $portal_url );
	}

	if ( '' === $reply_text && array() === swh_normalize_files_array( $attach_files ) ) {
		swh_release_rate_limit( $rl_key );
		swh_portal_v2_refuse( __( 'Please type a message or attach a file.', 'simple-wp-helpdesk' ), 400, $portal_url );
	}

	if ( swh_check_antispam( false ) ) { // No CAPTCHA: the client has a private ticket link.
		swh_release_rate_limit( $rl_key );
		swh_portal_v2_refuse( swh_get_string_option( 'swh_msg_err_spam', is_string( $defs['swh_msg_err_spam'] ) ? $defs['swh_msg_err_spam'] : '' ), 403, $portal_url );
	}

	// Refused before any file is stored; nothing was saved, so the lock is released.
	if ( swh_reply_too_long( $reply_text ) ) {
		swh_release_rate_limit( $rl_key );
		swh_portal_v2_refuse( __( 'Your reply is too long. The limit is 64 KB.', 'simple-wp-helpdesk' ), 400, $portal_url );
	}

	// Upload first so the helper stores the files before it fires the event.
	$attach_names  = null;
	$skipped       = 0;
	$rejected      = array();
	$attach_urls   = swh_handle_multiple_uploads( $attach_files, $attach_names, $skipped, $rejected );
	$upload_notice = swh_upload_rejection_message( $rejected );
	if ( '' === $reply_text && empty( $attach_urls ) ) {
		swh_release_rate_limit( $rl_key );
		swh_portal_v2_refuse( $upload_notice, 400, $portal_url );
	}
	$reply_body = '' !== $reply_text ? $reply_text : __( 'Attached file(s)', 'simple-wp-helpdesk' );

	$client_name = $ticket_name ? $ticket_name : 'Client';
	$comment_id  = swh_portal_insert_reply(
		$ticket_id,
		$client_name,
		$meta_email,
		array(
			'body'             => $reply_body,
			'attachment_urls'  => $attach_urls,
			'attachment_names' => is_array( $attach_names ) ? $attach_names : array(),
		)
	);

	// A reply to a resolved ticket re-opens it, but only once the reply is saved: a
	// request that saves nothing must leave the ticket as it was (#50).
	if ( $comment_id && $resolved_status === $meta_status && swh_portal_status_is( $ticket_id, $resolved_status ) ) {
		swh_set_ticket_status( $ticket_id, $reopened_status );
		delete_post_meta( $ticket_id, '_resolved_timestamp' );
	}

	$data        = array(
		'name'       => $client_name,
		'email'      => $meta_email,
		'ticket_id'  => swh_get_string_meta( $ticket_id, '_ticket_uid' ),
		'title'      => $post->post_title,
		'status'     => $meta_status,
		'priority'   => swh_get_string_meta( $ticket_id, '_ticket_priority' ),
		'ticket_url' => $portal_url,
		'admin_url'  => swh_admin_ticket_url( $ticket_id ),
		'message'    => $reply_body,
	);
	$admin_email = swh_get_admin_email( $ticket_id );
	if ( ! $comment_id ) {
		// This email carries the text but no file links, so the files are removed.
		if ( swh_portal_may_email_unsaved( $rl_key ) ) {
			swh_send_email( $admin_email, 'swh_em_admin_reply_sub', 'swh_em_admin_reply_body', $data );
		}
		swh_portal_discard_unsaved( $rl_key, $attach_urls );
		swh_portal_v2_refuse( __( 'Your reply could not be saved. Please try again.', 'simple-wp-helpdesk' ), 500, $portal_url );
	}
	swh_send_email( $admin_email, 'swh_em_admin_reply_sub', 'swh_em_admin_reply_body', $data );

	$notice = '';
	if ( '' !== $upload_notice ) {
		/* translators: %s: which files were refused and why */
		$notice = sprintf( __( 'Your reply was sent. %s', 'simple-wp-helpdesk' ), $upload_notice );
	}
	// The script sends Accept: application/json and treats anything but this
	// response as a failure.
	if ( swh_portal_v2_wants_json() ) {
		wp_send_json_success(
			array(
				'ticket_id'  => $ticket_id,
				'comment_id' => $comment_id,
				'body'       => $reply_body,
				'notice'     => $notice,
				'files'      => metadata_exists( 'post', $ticket_id, '_swh_retention_retry_after' ) ? array() : swh_portal_message_files( $ticket_id, $attach_urls, $attach_names ),
			)
		);
	}
	if ( '' !== $notice ) {
		swh_portal_v2_message_page( $notice, 200, $portal_url );
	}
	if ( $portal_url ) {
		wp_safe_redirect( $portal_url );
		exit;
	}
	wp_die( esc_html__( 'Reply sent.', 'simple-wp-helpdesk' ) );
}

add_action( 'admin_post_nopriv_swh_portal_close', 'swh_handle_portal_v2_close' );
add_action( 'admin_post_swh_portal_close', 'swh_handle_portal_v2_close' );

/**
 * Handles the portal v2 close-ticket action (admin-post.php pathway).
 *
 * @return void
 */
function swh_handle_portal_v2_close() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified via wp_verify_nonce() below.
	$ticket_id = isset( $_POST['ticket_id'] ) && is_scalar( $_POST['ticket_id'] ) ? absint( $_POST['ticket_id'] ) : 0;
	$token     = sanitize_text_field( wp_unslash( isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? $_POST['token'] : '' ) );
	$nonce_val = sanitize_text_field( wp_unslash( isset( $_POST['swh_portal_reply_nonce'] ) && is_string( $_POST['swh_portal_reply_nonce'] ) ? $_POST['swh_portal_reply_nonce'] : '' ) );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$post       = $ticket_id ? get_post( $ticket_id ) : null;
	$db_token   = $ticket_id ? swh_get_string_meta( $ticket_id, '_ticket_token' ) : '';
	$portal_url = $ticket_id ? swh_get_secure_ticket_link( $ticket_id ) : '';

	if (
		! $post ||
		'helpdesk_ticket' !== $post->post_type ||
		'' === $db_token ||
		'' === $token ||
		! hash_equals( $db_token, $token ) ||
		! wp_verify_nonce( $nonce_val, 'swh_portal_reply' )
	) {
		wp_die( esc_html__( 'Invalid request.', 'simple-wp-helpdesk' ), 403 );
	}

	// Same expiry rule as the reply handler: an expired link may not change the ticket.
	if ( swh_is_token_expired( $ticket_id ) ) {
		swh_portal_v2_refuse( __( 'This link has expired. Please request a new link.', 'simple-wp-helpdesk' ), 403 );
	}

	$defs          = swh_get_defaults();
	$closed_status = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' );
	if ( swh_is_rate_limited( 'portal_close_' . $ticket_id, 30 ) ) {
		// After a double click the ticket is already closed, so the portal shows the truth.
		if ( $portal_url && 0 === strcasecmp( swh_get_string_meta( $ticket_id, '_ticket_status' ), $closed_status ) ) {
			wp_safe_redirect( $portal_url );
			exit;
		}
		swh_portal_v2_refuse( __( 'Please wait a moment before submitting again.', 'simple-wp-helpdesk' ), 429, $portal_url );
	}

	if ( swh_check_antispam( false ) ) { // No CAPTCHA: the client has a private ticket link.
		swh_release_rate_limit( 'portal_close_' . $ticket_id );
		swh_portal_v2_refuse( swh_get_string_option( 'swh_msg_err_spam', is_string( $defs['swh_msg_err_spam'] ) ? $defs['swh_msg_err_spam'] : '' ), 403, $portal_url );
	}

	// The double-click shortcut above covers a repeat; any other wrong-state request is refused.
	if ( 0 === strcasecmp( swh_get_string_meta( $ticket_id, '_ticket_status' ), $closed_status ) ) {
		swh_release_rate_limit( 'portal_close_' . $ticket_id );
		swh_portal_v2_refuse( __( 'This ticket is already closed.', 'simple-wp-helpdesk' ), 403, $portal_url );
	}

	$ticket_name = swh_get_string_meta( $ticket_id, '_ticket_name' );
	$meta_email  = swh_get_string_meta( $ticket_id, '_ticket_email' );

	swh_set_ticket_status( $ticket_id, $closed_status );
	delete_post_meta( $ticket_id, '_resolved_timestamp' );

	$client_name = $ticket_name ? $ticket_name : 'Client';
	swh_portal_insert_reply(
		$ticket_id,
		$client_name,
		$meta_email,
		array(
			'body'             => __( 'TICKET CLOSED BY CLIENT', 'simple-wp-helpdesk' ),
			'is_status_marker' => true,
			'mark_unread'      => false,
		)
	);

	$data        = array(
		'name'       => $client_name,
		'email'      => $meta_email,
		'ticket_id'  => swh_get_string_meta( $ticket_id, '_ticket_uid' ),
		'title'      => $post->post_title,
		'status'     => $closed_status,
		'priority'   => swh_get_string_meta( $ticket_id, '_ticket_priority' ),
		'ticket_url' => $portal_url,
		'admin_url'  => swh_admin_ticket_url( $ticket_id ),
		'message'    => '',
	);
	$admin_email = swh_get_admin_email( $ticket_id );
	swh_send_email( $admin_email, 'swh_em_admin_closed_sub', 'swh_em_admin_closed_body', $data );
	swh_send_email( $meta_email, 'swh_em_user_closed_sub', 'swh_em_user_closed_body', $data );

	if ( $portal_url ) {
		wp_safe_redirect( $portal_url );
		exit;
	}
	wp_die( esc_html__( 'Ticket closed.', 'simple-wp-helpdesk' ) );
}

add_action( 'admin_post_nopriv_swh_portal_reopen', 'swh_handle_portal_v2_reopen' );
add_action( 'admin_post_swh_portal_reopen', 'swh_handle_portal_v2_reopen' );

/**
 * Handles the portal v2 reopen-ticket action (admin-post.php pathway).
 *
 * @return void
 */
function swh_handle_portal_v2_reopen() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified via wp_verify_nonce() below.
	$ticket_id = isset( $_POST['ticket_id'] ) && is_scalar( $_POST['ticket_id'] ) ? absint( $_POST['ticket_id'] ) : 0;
	$token     = sanitize_text_field( wp_unslash( isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? $_POST['token'] : '' ) );
	$nonce_val = sanitize_text_field( wp_unslash( isset( $_POST['swh_portal_reply_nonce'] ) && is_string( $_POST['swh_portal_reply_nonce'] ) ? $_POST['swh_portal_reply_nonce'] : '' ) );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$post       = $ticket_id ? get_post( $ticket_id ) : null;
	$db_token   = $ticket_id ? swh_get_string_meta( $ticket_id, '_ticket_token' ) : '';
	$portal_url = $ticket_id ? swh_get_secure_ticket_link( $ticket_id ) : '';

	if (
		! $post ||
		'helpdesk_ticket' !== $post->post_type ||
		'' === $db_token ||
		'' === $token ||
		! hash_equals( $db_token, $token ) ||
		! wp_verify_nonce( $nonce_val, 'swh_portal_reply' )
	) {
		wp_die( esc_html__( 'Invalid request.', 'simple-wp-helpdesk' ), 403 );
	}

	// Same expiry rule as the reply handler: an expired link may not change the ticket.
	if ( swh_is_token_expired( $ticket_id ) ) {
		swh_portal_v2_refuse( __( 'This link has expired. Please request a new link.', 'simple-wp-helpdesk' ), 403 );
	}

	$defs          = swh_get_defaults();
	$closed_status = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' );
	if ( swh_is_rate_limited( 'portal_reopen_' . $ticket_id, 30 ) ) {
		// After a double click the ticket is already open, so the portal shows the truth.
		if ( $portal_url && 0 !== strcasecmp( swh_get_string_meta( $ticket_id, '_ticket_status' ), $closed_status ) ) {
			wp_safe_redirect( $portal_url );
			exit;
		}
		swh_portal_v2_refuse( __( 'Please wait a moment before submitting again.', 'simple-wp-helpdesk' ), 429, $portal_url );
	}

	if ( swh_check_antispam( false ) ) { // No CAPTCHA: the client has a private ticket link.
		swh_release_rate_limit( 'portal_reopen_' . $ticket_id );
		swh_portal_v2_refuse( swh_get_string_option( 'swh_msg_err_spam', is_string( $defs['swh_msg_err_spam'] ) ? $defs['swh_msg_err_spam'] : '' ), 403, $portal_url );
	}

	// The double-click shortcut above covers a repeat; any other wrong-state request is refused.
	if ( 0 !== strcasecmp( swh_get_string_meta( $ticket_id, '_ticket_status' ), $closed_status ) ) {
		swh_release_rate_limit( 'portal_reopen_' . $ticket_id );
		swh_portal_v2_refuse( __( 'This ticket is not closed.', 'simple-wp-helpdesk' ), 403, $portal_url );
	}

	$reopened_status = swh_get_string_option( 'swh_reopened_status', is_string( $defs['swh_reopened_status'] ) ? $defs['swh_reopened_status'] : '' );
	$ticket_name     = swh_get_string_meta( $ticket_id, '_ticket_name' );
	$meta_email      = swh_get_string_meta( $ticket_id, '_ticket_email' );

	swh_set_ticket_status( $ticket_id, $reopened_status );
	delete_post_meta( $ticket_id, '_resolved_timestamp' );

	$client_name = $ticket_name ? $ticket_name : 'Client';
	swh_portal_insert_reply(
		$ticket_id,
		$client_name,
		$meta_email,
		array(
			'body'             => __( 'TICKET RE-OPENED BY CLIENT', 'simple-wp-helpdesk' ),
			'is_status_marker' => true,
		)
	);

	$data        = array(
		'name'       => $client_name,
		'email'      => $meta_email,
		'ticket_id'  => swh_get_string_meta( $ticket_id, '_ticket_uid' ),
		'title'      => $post->post_title,
		'status'     => $reopened_status,
		'priority'   => swh_get_string_meta( $ticket_id, '_ticket_priority' ),
		'ticket_url' => $portal_url,
		'admin_url'  => swh_admin_ticket_url( $ticket_id ),
		'message'    => '',
	);
	$admin_email = swh_get_admin_email( $ticket_id );
	swh_send_email( $admin_email, 'swh_em_admin_reopen_sub', 'swh_em_admin_reopen_body', $data );
	swh_send_email( $meta_email, 'swh_em_user_reopen_sub', 'swh_em_user_reopen_body', $data );

	if ( $portal_url ) {
		wp_safe_redirect( $portal_url );
		exit;
	}
	wp_die( esc_html__( 'Ticket re-opened.', 'simple-wp-helpdesk' ) );
}

add_action( 'admin_post_nopriv_swh_portal_csat', 'swh_handle_portal_v2_csat' );
add_action( 'admin_post_swh_portal_csat', 'swh_handle_portal_v2_csat' );

/**
 * Handles the portal v2 CSAT menu action — opens portal with CSAT widget visible.
 *
 * The CSAT widget already renders via AJAX (wp_ajax_nopriv_swh_submit_csat).
 * This handler just redirects to the portal URL so the menu action has somewhere
 * to go; the actual rating is submitted via the existing AJAX endpoint.
 *
 * @return void
 */
function swh_handle_portal_v2_csat() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- token auth only; no nonce needed for redirect.
	$ticket_id = isset( $_POST['ticket_id'] ) && is_scalar( $_POST['ticket_id'] ) ? absint( $_POST['ticket_id'] ) : 0;
	$token     = sanitize_text_field( wp_unslash( isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? $_POST['token'] : '' ) );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$post     = $ticket_id ? get_post( $ticket_id ) : null;
	$db_token = $ticket_id ? swh_get_string_meta( $ticket_id, '_ticket_token' ) : '';
	if ( ! $post || '' === $db_token || '' === $token || ! hash_equals( $db_token, $token ) ) {
		wp_die( esc_html__( 'Invalid request.', 'simple-wp-helpdesk' ), 403 );
	}
	$portal_url = swh_get_secure_ticket_link( $ticket_id );
	if ( $portal_url ) {
		wp_safe_redirect( $portal_url );
		exit;
	}
	wp_die( esc_html__( 'Invalid request.', 'simple-wp-helpdesk' ), 403 );
}

/**
 * Renders the ticket lookup form (request links by email).
 *
 * Extracted as a standalone function so it can be rendered both inside the
 * [submit_ticket] shortcode and in the portal no-token view for guests.
 *
 * @return void
 */
function swh_render_lookup_form() {
	$defs        = swh_get_defaults();
	$spam_method = swh_get_option( 'tools', 'spam_method', 'none' );

	if ( isset( $_POST['swh_ticket_lookup'], $_POST['swh_lookup_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_lookup_nonce'] ) ? $_POST['swh_lookup_nonce'] : '' ) ), 'swh_ticket_lookup' ) ) {
		if ( swh_is_rate_limited( 'lookup', 60 ) ) {
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html__( 'Please wait a moment before submitting again.', 'simple-wp-helpdesk' ) . '</div>';
		} elseif ( swh_check_antispam( false ) ) {
			echo '<div class="swh-alert swh-alert-error" role="alert">' . esc_html( swh_get_string_option( 'swh_msg_err_spam', is_string( $defs['swh_msg_err_spam'] ) ? $defs['swh_msg_err_spam'] : '' ) ) . '</div>';
		} else {
			$lookup_email = isset( $_POST['swh_lookup_email'] ) && is_string( $_POST['swh_lookup_email'] ) ? sanitize_email( wp_unslash( $_POST['swh_lookup_email'] ) ) : '';
			if ( $lookup_email ) {
				$closed_status = swh_get_option( 'general', 'closed_status', $defs['swh_closed_status'] );
				// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				$lookup_tickets = get_posts(
					array(
						'post_type'        => 'helpdesk_ticket',
						'swh_portal_query' => true, // Client view by email: not staff access, see swh_ticket_access_restrict_query().
						'posts_per_page'   => -1,
						'post_status'      => 'publish',
						'meta_query'       => array(
							'relation' => 'AND',
							array(
								'key'   => '_ticket_email',
								'value' => $lookup_email,
							),
							array(
								'key'     => '_ticket_status',
								'value'   => $closed_status,
								'compare' => '!=',
							),
						),
					)
				);
				// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				if ( ! empty( $lookup_tickets ) ) {
					$lookup_tickets = is_array( $lookup_tickets ) ? $lookup_tickets : array();
					$ticket_links   = '';
					foreach ( $lookup_tickets as $lt ) {
						$new_token = wp_generate_password( 20, false );
						update_post_meta( $lt->ID, '_ticket_token', $new_token );
						update_post_meta( $lt->ID, '_ticket_token_created', time() );
						$link = swh_get_secure_ticket_link( $lt->ID );
						if ( $link ) {
							$uid           = swh_get_string_meta( $lt->ID, '_ticket_uid' );
							$ticket_links .= '- ' . $uid . ': ' . $lt->post_title . "\n  " . $link . "\n\n";
						} else {
							// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs link generation failures for admin troubleshooting.
							error_log( 'SWH: swh_get_secure_ticket_link() returned false for ticket ' . $lt->ID . ' during lookup (email hash: ' . substr( md5( $lookup_email ), 0, 8 ) . ')' );
						}
					}
					if ( $ticket_links ) {
						$lookup_data = array(
							'email'        => $lookup_email,
							'ticket_links' => $ticket_links,
						);
						swh_send_email( $lookup_email, 'swh_em_user_lookup_sub', 'swh_em_user_lookup_body', $lookup_data );
					} else {
						// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs skipped lookup emails for admin troubleshooting.
						error_log( 'SWH: lookup email skipped (email hash: ' . substr( md5( $lookup_email ), 0, 8 ) . ') — no usable ticket links (portal page not configured or pre-v1.9.0 tickets without tokens).' );
					}
				}
			}
			// Always show the same message to prevent email enumeration.
			echo '<div class="swh-alert swh-alert-success" role="status">' . esc_html( swh_get_string_option( 'swh_msg_success_lookup', is_string( $defs['swh_msg_success_lookup'] ) ? $defs['swh_msg_success_lookup'] : '' ) ) . '</div>';
		}
	}
	?>
	<p><?php esc_html_e( 'Enter your email address to receive links to your open tickets.', 'simple-wp-helpdesk' ); ?></p>
	<form method="POST" action="">
		<?php wp_nonce_field( 'swh_ticket_lookup', 'swh_lookup_nonce' ); ?>
		<div class="swh-form-group">
			<label for="swh-lookup-email"><?php esc_html_e( 'Your Email Address:', 'simple-wp-helpdesk' ); ?></label>
			<input type="email" id="swh-lookup-email" name="swh_lookup_email" required class="swh-form-control">
		</div>
		<?php if ( 'honeypot' === $spam_method ) : ?>
			<div aria-hidden="true" style="clip-path:inset(50%);height:1px;overflow:hidden;position:absolute;white-space:nowrap;width:1px;"><label aria-hidden="true"><?php esc_html_e( 'Leave this empty', 'simple-wp-helpdesk' ); ?></label><input type="text" name="swh_website_url_hp" value="" tabindex="-1" autocomplete="off"></div>
		<?php endif; ?>
		<div class="swh-form-group">
			<input type="submit" name="swh_ticket_lookup" value="<?php esc_attr_e( 'Send My Ticket Links', 'simple-wp-helpdesk' ); ?>" class="swh-btn">
		</div>
	</form>
	<?php
}
