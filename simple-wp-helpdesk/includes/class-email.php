<?php
/**
 * Email utilities: template parsing, HTML wrapping, and email dispatch.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses a template string by processing conditional blocks and replacing placeholders.
 *
 * Steps: evaluate {if key}...{endif key} blocks, replace {placeholder} tokens,
 * clean up unreplaced placeholders, and collapse excess newlines.
 *
 * @param string               $template The raw template string.
 * @param array<string, mixed> $data     Key-value pairs for placeholder substitution.
 * @return string The fully rendered template string.
 */
function swh_parse_template( $template, $data ) {
	// 1. Process conditional blocks: {if key}...{endif key}
	$result = preg_replace_callback(
		'/\{if (\w+)\}(.*?)\{endif \1\}/s',
		function ( $matches ) use ( $data ) {
			$key = $matches[1];
			if ( isset( $data[ $key ] ) && '' !== $data[ $key ] ) {
				return $matches[2];
			}
			return '';
		},
		$template
	);
	if ( null === $result ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs PCRE failures for admin troubleshooting.
		error_log( 'Simple WP Helpdesk: preg_replace_callback() returned null in swh_parse_template (step 1) — PCRE error ' . preg_last_error() );
	} else {
		$template = $result;
	}
	// 2. Replace placeholders with data values.
	foreach ( $data as $key => $value ) {
		$template = str_replace( '{' . $key . '}', is_scalar( $value ) ? (string) $value : '', $template );
	}
	// 3. Clean up any unreplaced placeholders.
	$result = preg_replace( '/\{[a-zA-Z_]+\}/', '', $template );
	if ( null === $result ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs PCRE failures for admin troubleshooting.
		error_log( 'Simple WP Helpdesk: preg_replace() returned null in swh_parse_template (step 3) — PCRE error ' . preg_last_error() );
	} else {
		$template = $result;
	}
	// 4. Collapse runs of 3+ newlines down to 2.
	$result = preg_replace( '/\n{3,}/', "\n\n", $template );
	if ( null === $result ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs PCRE failures for admin troubleshooting.
		error_log( 'Simple WP Helpdesk: preg_replace() returned null in swh_parse_template (step 4) — PCRE error ' . preg_last_error() );
	} else {
		$template = $result;
	}
	$template = trim( $template );
	/**
	 * Filters the fully-rendered email template string.
	 *
	 * @deprecated 4.0 Retained for back-compat through SWH 4.x (earliest removal: SWH 5.0).
	 * @since 2.1.0
	 * @param string               $template The rendered template output.
	 * @param array<string, mixed> $data     The template data array.
	 */
	return swh_apply_deprecated_filter(
		'swh_parse_template',
		array( $template, $data ),
		'4.0',
		'',
		'Filter is retained for back-compat through SWH 4.x (earliest removal: SWH 5.0); no direct replacement yet.'
	);
}

/**
 * Sends a helpdesk email using a stored template key pair.
 *
 * Fetches the subject and body templates from options, parses them with $data,
 * and wraps the body in HTML if the email format is set to HTML.
 * Logs wp_mail() failures via error_log().
 *
 * When $ticket_id > 0, CC addresses from `_ticket_cc_emails` meta are added
 * as Cc: headers so watchers receive a copy of all client-facing notifications.
 *
 * @param string               $to          Recipient email address.
 * @param string               $subject_key Option key for the subject template.
 * @param string               $body_key    Option key for the body template.
 * @param array<string, mixed> $data        Template data for placeholder substitution.
 * @param string[]             $attachments Optional. Array of attachment file proxy URLs.
 * @param int                  $ticket_id   Optional. Ticket post ID for CC email resolution. Default 0.
 * @param array<string,string> $attachment_names Optional. Attachment proxy URL => original file name, used as the label.
 * @return bool True if wp_mail() succeeded, false otherwise.
 */
function swh_send_email( $to, $subject_key, $body_key, $data, $attachments = array(), $ticket_id = 0, $attachment_names = array() ) {
	$defs        = swh_get_defaults();
	$subject_dfl = isset( $defs[ $subject_key ] ) && is_string( $defs[ $subject_key ] ) ? $defs[ $subject_key ] : '';
	$body_dfl    = isset( $defs[ $body_key ] ) && is_string( $defs[ $body_key ] ) ? $defs[ $body_key ] : '';
	$subject     = swh_parse_template( swh_get_string_option( $subject_key, $subject_dfl ), $data );
	$body        = swh_parse_template( swh_get_string_option( $body_key, $body_dfl ), $data );
	$headers     = array();
	$format      = swh_get_option( 'email', 'email_format', 'html' );
	if ( 'html' === $format ) {
		$headers[] = 'Content-Type: text/html; charset=UTF-8';
	}
	/**
	 * Filters the email headers array before sending.
	 *
	 * @deprecated 4.0 Retained for back-compat through SWH 4.x (earliest removal: SWH 5.0).
	 * @since 2.1.0
	 * @param string[] $headers Array of header strings (e.g. 'Content-Type: text/html; charset=UTF-8').
	 * @param string   $to      Recipient email address.
	 * @param string   $subject Rendered email subject.
	 */
	$headers = swh_apply_deprecated_filter(
		'swh_email_headers',
		array( $headers, $to, $subject ),
		'4.0',
		'',
		'Filter is retained for back-compat through SWH 4.x (earliest removal: SWH 5.0); no direct replacement yet.'
	);
	if ( 'html' === $format ) {
		$body = swh_wrap_html_email( $body, $attachments, $attachment_names );
	} elseif ( ! empty( $attachments ) ) {
			$lines = array();
		foreach ( $attachments as $url ) {
			$query_string = wp_parse_url( $url, PHP_URL_QUERY );
			parse_str( is_string( $query_string ) ? $query_string : '', $qs );
			$name    = ! empty( $attachment_names[ $url ] ) ? $attachment_names[ $url ] : ( ! empty( $qs['swh_file'] ) && is_string( $qs['swh_file'] ) ? rawurldecode( $qs['swh_file'] ) : basename( $url ) );
			$lines[] = $name . ' — ' . $url;
		}
			$body .= "\n\nAttachments:\n" . implode( "\n", $lines );
	}
	// Add CC emails from ticket watchers.
	if ( $ticket_id > 0 ) {
		foreach ( swh_get_cc_emails( $ticket_id ) as $cc ) {
			$headers[] = 'Cc: ' . $cc;
		}
	}
	$sent = wp_mail( $to, $subject, $body, $headers );
	if ( ! $sent ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs wp_mail() failures for site admin troubleshooting.
		error_log( 'Simple WP Helpdesk: wp_mail() failed — to: ' . $to . ', subject: ' . $subject );
	}
	return $sent;
}

/**
 * Wraps a plain-text email body in a styled HTML email table layout.
 *
 * Converts newlines to <br>, auto-links bare URLs, and appends an attachment list.
 *
 * @param string               $body        The plain-text email body.
 * @param string[]             $attachments Optional. Array of attachment file proxy URLs.
 * @param array<string,string> $attachment_names Optional. Attachment proxy URL => original file name, used as the label.
 * @return string A complete HTML email document string.
 */
function swh_wrap_html_email( $body, $attachments = array(), $attachment_names = array() ) {
	$html_body = nl2br( esc_html( $body ) );
	// Auto-link URLs that are not already inside HTML tags.
	$html_body       = preg_replace(
		'~(?<!href=["\'])(?<!">)(https?://[^\s<]+)~i',
		'<a href="$1" style="color:#0073aa;">$1</a>',
		$html_body
	);
	$attachment_html = '';
	if ( ! empty( $attachments ) ) {
		$attachment_html = '<p style="margin-top:15px;"><strong>Attachments:</strong><br>';
		foreach ( $attachments as $url ) {
			$query_string = wp_parse_url( $url, PHP_URL_QUERY );
			parse_str( is_string( $query_string ) ? $query_string : '', $qs );
			$label            = ! empty( $attachment_names[ $url ] ) ? $attachment_names[ $url ] : ( ! empty( $qs['swh_file'] ) && is_string( $qs['swh_file'] ) ? rawurldecode( $qs['swh_file'] ) : basename( $url ) );
			$attachment_html .= '<a href="' . esc_url( $url ) . '" style="color:#0073aa;">' . esc_html( $label ) . '</a><br>';
		}
		$attachment_html .= '</p>';
	}

	$site_name   = get_bloginfo( 'name' );
	$logo_url    = swh_get_string_option( 'swh_email_logo_url' );
	$icon_url    = $logo_url ? $logo_url : get_site_icon_url( 48 );
	$header_logo = $icon_url
		? '<img src="' . esc_url( $icon_url ) . '" alt="" width="32" height="32" style="vertical-align:middle;margin-right:10px;border-radius:4px;">'
		: '';
	$footer_note = sprintf(
		/* translators: %s: site name */
		__( 'You received this email because a helpdesk ticket was submitted at %s.', 'simple-wp-helpdesk' ),
		esc_html( $site_name )
	);

	$dark_styles = '@media (prefers-color-scheme: dark) {'
		. ' body { background:#0f172a !important; color:#f1f5f9 !important; }'
		. ' table.swh-email-shell { background:#0f172a !important; }'
		. ' table.swh-email-card { border-color:#334155 !important; background:#1e293b !important; }'
		. ' td.swh-email-header { background:#1d4ed8 !important; }'
		. ' td.swh-email-body { background:#1e293b !important; color:#f1f5f9 !important; }'
		. ' td.swh-email-footer { background:#0f172a !important; color:#94a3b8 !important; border-top-color:#334155 !important; }'
		. ' td.swh-email-body a, td.swh-email-footer a { color:#93c5fd !important; }'
		. '}';

	return '<!DOCTYPE html><html><head>'
		. '<meta charset="UTF-8">'
		. '<meta name="color-scheme" content="light dark">'
		. '<meta name="supported-color-schemes" content="light dark">'
		. '<style>' . $dark_styles . '</style>'
		. '</head>'
		. '<body style="margin:0;padding:0;background:#f5f5f5;color-scheme:light dark;">'
		. '<table class="swh-email-shell" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;padding:20px 0;color-scheme:light dark;">'
		. '<tr><td align="center">'
		. '<table class="swh-email-card" width="600" cellpadding="0" cellspacing="0" style="border:1px solid #ddd;border-radius:4px;overflow:hidden;font-family:Arial,sans-serif;background:#ffffff;">'
		. '<tr><td class="swh-email-header" style="background:#0073aa;padding:20px 30px;">'
		. $header_logo
		. '<span style="color:#ffffff;font-size:18px;font-weight:600;vertical-align:middle;">' . esc_html( $site_name ) . '</span>'
		. '</td></tr>'
		. '<tr><td class="swh-email-body" style="background:#ffffff;padding:30px;font-size:15px;line-height:1.6;color:#333333;">'
		. $html_body . $attachment_html
		. '</td></tr>'
		. '<tr><td class="swh-email-footer" style="background:#f5f5f5;padding:16px 30px;font-size:12px;color:#767676;border-top:1px solid #ddd;">'
		. $footer_note
		. '</td></tr>'
		. '</table>'
		. '</td></tr></table></body></html>';
}

/**
 * Handles the inbound email REST endpoint (POST /wp-json/swh/v1/inbound-email).
 *
 * Extracts ticket ID from subject [TKT-XXXX], validates sender against `_ticket_email`,
 * strips quoted-reply lines, stores any attached files, saves the reply through
 * swh_insert_helpdesk_reply(), and notifies admin.
 * Validates an optional Bearer token via `swh_inbound_secret` option.
 *
 * @since 3.0.0
 * @param WP_REST_Request $request The REST request object.
 * @return WP_REST_Response|WP_Error
 * @throws \Throwable Whatever stopped the files or the reply from being saved; unused files are deleted first.
 */
function swh_handle_inbound_email( $request ) {
	// Require a shared secret — the webhook is disabled when none is configured.
	$secret = swh_get_string_option( 'swh_inbound_secret' );
	if ( ! $secret ) {
		return new WP_Error( 'swh_not_configured', __( 'Inbound email is not configured. Set a Webhook Secret in Simple WP Helpdesk settings.', 'simple-wp-helpdesk' ), array( 'status' => 503 ) );
	}
	$auth   = $request->get_header( 'Authorization' );
	$bearer = '';
	if ( is_string( $auth ) && preg_match( '/^Bearer\s+(\S+)$/i', trim( $auth ), $m ) ) {
		$bearer = $m[1];
	}
	if ( ! hash_equals( $secret, $bearer ) ) {
		return new WP_Error( 'swh_unauthorized', __( 'Unauthorized.', 'simple-wp-helpdesk' ), array( 'status' => 401 ) );
	}
	// Checked after the secret, so an unauthenticated caller learns nothing about the server.
	if ( swh_inbound_payload_too_large() ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; tells the site admin an email was refused.
		error_log( 'Simple WP Helpdesk: an inbound email was refused because it is larger than post_max_size.' );
		return new WP_REST_Response(
			array(
				'success' => false,
				'error'   => 'payload_too_large',
				'message' => __( 'The email is larger than this server accepts (post_max_size). Ask the site administrator to raise the limit.', 'simple-wp-helpdesk' ),
			),
			413
		);
	}

	$params = $request->get_params();
	// Postmark's names (Subject, TextBody, From) are read only when ours are absent.
	$subject = isset( $params['subject'] ) && is_string( $params['subject'] ) ? sanitize_text_field( $params['subject'] ) : (
		isset( $params['Subject'] ) && is_string( $params['Subject'] ) ? sanitize_text_field( $params['Subject'] ) : ''
	);
	$body    = isset( $params['body-plain'] ) && is_string( $params['body-plain'] ) ? $params['body-plain'] : (
		isset( $params['text'] ) && is_string( $params['text'] ) ? $params['text'] : (
			isset( $params['TextBody'] ) && is_string( $params['TextBody'] ) ? $params['TextBody'] : ''
		)
	);
	$from    = isset( $params['sender'] ) && is_string( $params['sender'] ) ? $params['sender'] : (
		isset( $params['from'] ) && is_string( $params['from'] ) ? $params['from'] : (
			isset( $params['From'] ) && is_string( $params['From'] ) ? $params['From'] : ''
		)
	);

	// Display name is kept separately so that each reply is attributed to its
	// actual sender (#438) — important when CC'd parties reply to
	// a ticket whose primary _ticket_email belongs to someone else.
	$sender    = swh_inbound_parse_sender( $from );
	$from      = $sender['email'];
	$from_name = $sender['name'];

	// Parse ticket UID from subject: [TKT-XXXX] where XXXX is the numeric portion.
	if ( ! preg_match( '/\[(TKT-\d+)\]/i', $subject, $tm ) ) {
		return rest_ensure_response(
			array(
				'success' => false,
				'error'   => 'no_ticket_id',
			)
		);
	}
	$ticket_uid = strtoupper( $tm[1] );

	// Find ticket by UID.
	$tickets = get_posts(
		array(
			'post_type'      => 'helpdesk_ticket',
			'posts_per_page' => 1,
			'post_status'    => 'any',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array(
				array(
					'key'   => '_ticket_uid',
					'value' => $ticket_uid,
				),
			),
		)
	);
	if ( empty( $tickets ) ) {
		return rest_ensure_response(
			array(
				'success' => false,
				'error'   => 'ticket_not_found',
			)
		);
	}
	$ticket    = $tickets[0];
	$ticket_id = $ticket->ID;

	// Validate sender matches ticket's client email.
	$ticket_email = swh_get_string_meta( $ticket_id, '_ticket_email' );
	if ( ! $ticket_email || ! hash_equals( strtolower( $ticket_email ), strtolower( $from ) ) ) {
		return rest_ensure_response(
			array(
				'success' => false,
				'error'   => 'sender_mismatch',
			)
		);
	}

	// Strip quoted-reply lines (lines starting with ">").
	$lines       = explode( "\n", $body );
	$clean_lines = array_filter(
		$lines,
		function ( $line ) {
			return 0 !== strpos( trim( $line ), '>' );
		}
	);
	$clean_body  = trim( implode( "\n", $clean_lines ) );

	// Files are decoded only now, after the secret, the ticket and the sender have all passed.
	$stored = swh_inbound_store_attachments( swh_inbound_parse_attachments( $params ) );
	$urls   = array();
	// Set as soon as the reply's row exists, so that a listener that throws after it does not lose the id.
	$saved_id  = 0;
	$recovered = false;
	$mail_body = '';
	$capture   = static function ( $id, $comment ) use ( &$saved_id, $ticket_id ): void {
		if ( ! $saved_id && $comment instanceof WP_Comment && 'helpdesk_reply' === $comment->comment_type && (int) $comment->comment_post_ID === (int) $ticket_id ) {
			$saved_id = (int) $id;
		}
	};
	try {
		$urls         = $stored['urls'];
		$refused      = $stored['refused'];
		$refusal_note = $refused ? "\n\n" . swh_inbound_refusal_note( $refused ) : '';
		// A reply with files and no text says so, ahead of any refusal note.
		if ( $urls && '' === trim( wp_kses_post( $clean_body ) ) ) {
			$clean_body = __( 'Attached file(s)', 'simple-wp-helpdesk' );
		}

		// Measured after kses, which can grow the body: what is stored must fit a comment.
		$stored_body = wp_kses_post( ltrim( $clean_body . $refusal_note ) );
		$mail_body   = ltrim( $clean_body . $refusal_note );
		if ( '' === trim( $stored_body ) ) {
			return rest_ensure_response(
				array(
					'success' => false,
					'error'   => 'empty_body',
				)
			);
		}
		if ( swh_reply_too_long( $stored_body ) ) {
			$text = wp_kses_post( $clean_body );
			$tail = "\n\n" . sprintf(
				/* translators: %s: size in bytes of the original email body */
				__( '[Message shortened: the original was %s bytes, and only the first part is shown.]', 'simple-wp-helpdesk' ),
				(string) strlen( $text )
			) . $refusal_note;
			// The email is kept, shortened, rather than lost; staff are notified as for any reply.
			// The helper runs kses again, which can grow a tag the cut left open, so measure after it.
			$budget = SWH_REPLY_MAX_BYTES - strlen( $tail );
			do {
				$stored_body = wp_kses_post( swh_utf8_cut( $text, max( 0, $budget ) ) . $tail );
				$budget     -= strlen( $stored_body ) - SWH_REPLY_MAX_BYTES;
			} while ( swh_reply_too_long( $stored_body ) && $budget >= 0 );
			// Staff see the same shortened text, with its note, and the mail stays bounded.
			$mail_body = $stored_body;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; tells the site admin an email was shortened.
			error_log( sprintf( 'Simple WP Helpdesk: an inbound email on ticket %d was over the length limit and was shortened.', (int) $ticket_id ) );
		}

		// Attribute to the parsed sender (#438): display name when present, else the bare address;
		// never the ticket-level _ticket_name, which would mis-attribute CC replies.
		add_action( 'wp_insert_comment', $capture, PHP_INT_MIN, 2 );
		$comment_id = swh_insert_helpdesk_reply(
			(int) $ticket_id,
			array(
				'body'             => $stored_body,
				'author_email'     => $from,
				'author_name'      => '' !== $from_name ? $from_name : $from,
				'attachment_urls'  => $urls,
				'attachment_names' => $stored['names'],
				'dispatch_email'   => false,
			)
		);
	} catch ( \Throwable $e ) {
		$saved = $saved_id > 0 && null !== get_comment( $saved_id );
		if ( ! $saved ) {
			// Files with no saved reply are removed. When that cannot be told, they are kept.
			foreach ( $urls as $url ) {
				$on_reply = swh_inbound_file_on_reply( (int) $ticket_id, $url );
				if ( true === $on_reply ) {
					$saved = true;
				} elseif ( false === $on_reply ) {
					swh_discard_uploads( array( $url ) );
				}
			}
		}
		if ( ! $saved ) {
			throw $e;
		}
		// The reply is stored. An error answer would make the sender retry and store it again.
		swh_inbound_log_failure( 'a listener failed after the reply was saved', (int) $ticket_id, $e );
		if ( $saved_id > 0 ) {
			swh_inbound_complete_reply( (int) $ticket_id, $saved_id, $urls, $stored['names'] );
		}
		$recovered = true;
	} finally {
		remove_filter( 'wp_insert_comment', $capture, PHP_INT_MIN );
	}
	if ( ! $recovered && empty( $comment_id ) ) {
		swh_discard_uploads( $urls );
		return rest_ensure_response(
			array(
				'success' => false,
				'error'   => 'comment_insert_failed',
			)
		);
	}

	// The reply is saved: neither step below may fail the request, and neither may stop the other.

	// Reopen ticket if resolved/closed.
	try {
		$defs            = swh_get_defaults();
		$closed_status   = swh_get_option( 'general', 'closed_status', $defs['swh_closed_status'] );
		$resolved_status = swh_get_option( 'general', 'resolved_status', $defs['swh_resolved_status'] );
		$statuses        = swh_get_statuses();
		$open_status     = ! empty( $statuses ) ? $statuses[0] : 'Open';
		$current_status  = swh_get_string_meta( $ticket_id, '_ticket_status' );
		if ( $current_status === $closed_status || $current_status === $resolved_status ) {
			swh_set_ticket_status( (int) $ticket_id, (string) $open_status );
		}
	} catch ( \Throwable $e ) {
		swh_inbound_log_failure( 'the ticket could not be reopened', (int) $ticket_id, $e );
	}

	// Notify admin.
	try {
		$data = array(
			'name'       => swh_get_string_meta( $ticket_id, '_ticket_name' ),
			'email'      => $ticket_email,
			'ticket_id'  => $ticket_uid,
			'title'      => $ticket->post_title,
			'status'     => swh_get_string_meta( $ticket_id, '_ticket_status' ),
			'priority'   => swh_get_string_meta( $ticket_id, '_ticket_priority' ),
			'message'    => $mail_body,
			'admin_url'  => swh_admin_ticket_url( $ticket_id ),
			'ticket_url' => '',
		);
		// Admin-only notification — do not inject watcher Cc: headers.
		swh_send_email( swh_get_admin_email( $ticket_id ), 'swh_em_admin_reply_sub', 'swh_em_admin_reply_body', $data );
	} catch ( \Throwable $e ) {
		swh_inbound_log_failure( 'the staff notification failed', (int) $ticket_id, $e );
	}

	return rest_ensure_response(
		array(
			'success'             => true,
			'attachments_saved'   => count( $urls ),
			'attachments_refused' => count( $refused ),
		)
	);
}

/**
 * Tells whether a stored inbound file is listed on a saved reply of the ticket.
 *
 * @since 4.3.0
 * @param int    $ticket_id Ticket post ID.
 * @param string $url       URL of the stored file.
 * @return bool|null Null when the database could not answer.
 */
function swh_inbound_file_on_reply( int $ticket_id, string $url ): ?bool {
	global $wpdb;
	try {
		if ( swh_ticket_has_file( $ticket_id, basename( $url ), true ) ) {
			return true;
		}
	} catch ( \Throwable $e ) {
		swh_inbound_log_failure( 'a stored file could not be checked and was kept', $ticket_id, $e );
		return null;
	}
	// swh_ticket_has_file() answers false for a failed query too.
	return empty( $wpdb->last_error ) ? false : null;
}

/**
 * Writes what swh_insert_helpdesk_reply() had not yet written when a listener stopped it just after the insert.
 *
 * @since 4.3.0
 * @param int                   $ticket_id  Ticket post ID.
 * @param int                   $comment_id The saved reply.
 * @param string[]              $urls       Stored files.
 * @param array<string, string> $names      URL => original name.
 */
function swh_inbound_complete_reply( int $ticket_id, int $comment_id, array $urls, array $names ): void {
	try {
		if ( $urls && ! get_comment_meta( $comment_id, '_attachments', true ) ) {
			update_comment_meta( $comment_id, '_attachments', $urls );
			update_comment_meta( $comment_id, '_swh_reply_orignames', wp_slash( $names ) );
		}
		if ( '' === get_comment_meta( $comment_id, '_is_user_reply', true ) ) {
			update_comment_meta( $comment_id, '_is_user_reply', '1' );
			update_post_meta( $ticket_id, '_swh_last_activity_at', time() );
			update_post_meta( $ticket_id, '_swh_unread', '1' );
			delete_transient( 'swh_unread_count' ); // Invariant #17.
			\SWH\Concurrency\TicketVersion::bump( $ticket_id );
		}
	} catch ( \Throwable $e ) {
		swh_inbound_log_failure( 'the saved reply could not be completed', $ticket_id, $e );
	}
}

/**
 * Logs a failure that does not fail the inbound request. The plugin never logs the email body.
 *
 * The exception message comes from whoever threw it (a third-party listener among them) and may
 * hold any text, so only its first 200 bytes are logged, on one line.
 *
 * @since 4.3.0
 * @param string     $what      What failed.
 * @param int        $ticket_id Ticket post ID.
 * @param \Throwable $e         What was thrown.
 */
function swh_inbound_log_failure( string $what, int $ticket_id, \Throwable $e ): void {
	$message = swh_utf8_cut( str_replace( array( "\r", "\n" ), ' ', $e->getMessage() ), 200 );
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the request still succeeds, so this is the only trace.
	error_log( sprintf( 'Simple WP Helpdesk: inbound email on ticket %d: %s: %s: %s', $ticket_id, $what, get_class( $e ), $message ) );
}

/**
 * Splits a sender value into its address and display name.
 *
 * A display name can itself hold an address, so only the last `<…>`, at the end of the value, names
 * the sender, and only one mailbox is accepted. An address that sanitize_email() would have to change is refused, not repaired.
 *
 * @since 4.3.0
 * @param string $from `email@example.com` or `Name <email@example.com>`.
 * @return array{email: string, name: string} `email` is '' when the sender is refused.
 */
function swh_inbound_parse_sender( string $from ): array {
	// No real sender value is this long; refused before any pattern runs on it.
	if ( strlen( $from ) > 1000 ) {
		return array(
			'email' => '',
			'name'  => '',
		);
	}
	$from    = trim( $from );
	$address = $from;
	$name    = '';
	if ( false !== strpbrk( $from, '<>' ) ) {
		$address = '';
		if ( preg_match( '/^(.*)<([^<>]+)>$/s', $from, $m ) ) {
			$name = trim( $m[1], " \t\r\n\"'" );
			// The whole of what precedes it must be nothing, one quoted string, or a plain phrase.
			// Anything else could be a second mailbox. A failed match (false) refuses too.
			if ( 1 === preg_match( '/^\s*+(?:"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|[^"()<>,;:@\\\\]*+)\s*+$/s', $m[1] ) ) {
				$address = trim( $m[2] );
			}
		}
	}
	return array(
		'email' => sanitize_email( $address ) === $address ? $address : '',
		'name'  => $name,
	);
}

/**
 * Whether this request is longer than post_max_size, the size limit for an inbound email.
 *
 * PHP can still hand over a JSON body over that limit, so the body is not looked at.
 *
 * @since 4.3.0
 * @return bool
 */
function swh_inbound_payload_too_large(): bool {
	$limit  = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
	$length = isset( $_SERVER['CONTENT_LENGTH'] ) && is_numeric( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
	// A limit of 0 means none.
	return $limit > 0 && $length > $limit;
}

/**
 * The note added to an inbound reply, naming each file that was not added.
 *
 * The list and each name are cut short, so that the note always fits in a comment.
 *
 * @since 4.3.0
 * @param array<int, array{name: string, reason: string}> $refused From swh_inbound_store_attachments().
 * @return string
 */
function swh_inbound_refusal_note( array $refused ): string {
	$reasons = array(
		'type'   => __( 'the file type is not allowed', 'simple-wp-helpdesk' ),
		/* translators: %s: size limit in megabytes */
		'size'   => sprintf( __( 'the file is larger than %s MB', 'simple-wp-helpdesk' ), (string) swh_get_int_option( 'swh_max_upload_size', 5 ) ),
		/* translators: %d: most files accepted in one email */
		'count'  => sprintf( __( 'more than %d files were attached', 'simple-wp-helpdesk' ), swh_get_int_option( 'swh_max_upload_count', 5 ) ),
		'decode' => __( 'the file could not be read', 'simple-wp-helpdesk' ),
		'save'   => __( 'the file could not be saved', 'simple-wp-helpdesk' ),
	);
	$lines   = array( __( '[Some attached files were not added to this reply:]', 'simple-wp-helpdesk' ) );
	foreach ( array_slice( $refused, 0, 20 ) as $file ) {
		$name = '' !== $file['name'] ? swh_utf8_cut( $file['name'], 255 ) : __( '(unnamed file)', 'simple-wp-helpdesk' );
		/* translators: 1: file name, 2: why it was not added */
		$lines[] = sprintf( __( '- %1$s: %2$s', 'simple-wp-helpdesk' ), $name, $reasons[ $file['reason'] ] ?? $reasons['save'] );
	}
	if ( count( $refused ) > 20 ) {
		/* translators: %d: number of further files that were not added */
		$lines[] = sprintf( __( '- and %d more', 'simple-wp-helpdesk' ), count( $refused ) - 20 );
	}
	return implode( "\n", $lines );
}

/**
 * Decodes the inbound JSON's base64 attachments to temp files.
 *
 * Reads `attachments[].filename|content_type|content`, or Postmark's `Attachments[].Name|ContentType|Content`
 * when ours is absent. The count and size limits are applied before anything is decoded. The caller owns
 * the temp files and deletes the ones it does not store.
 *
 * @since 4.3.0
 * @param array<mixed> $params Request parameters.
 * @return array{files: array<int, array{name: string, type: string, tmp_name: string, error: int, size: int}>, refused: array<int, array{name: string, reason: string}>} `reason` is decode, size, count or save.
 * @throws \Throwable Whatever stopped the parse, after the temp files written so far are deleted.
 */
function swh_inbound_parse_attachments( array $params ): array {
	$files   = array();
	$refused = array();
	$ours    = isset( $params['attachments'] );
	$items   = $ours ? $params['attachments'] : ( $params['Attachments'] ?? null );
	if ( ! is_array( $items ) ) {
		return compact( 'files', 'refused' );
	}
	list( $name_key, $type_key, $content_key ) = $ours ? array( 'filename', 'content_type', 'content' ) : array( 'Name', 'ContentType', 'Content' );

	$max_count = swh_get_int_option( 'swh_max_upload_count', 5 );
	$max_bytes = swh_get_int_option( 'swh_max_upload_size', 5 ) * 1048576;
	if ( ! function_exists( 'wp_tempnam' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	try {
		foreach ( array_values( $items ) as $index => $item ) {
			$item    = is_array( $item ) ? $item : array();
			$name    = isset( $item[ $name_key ] ) && is_string( $item[ $name_key ] ) ? $item[ $name_key ] : '';
			$content = isset( $item[ $content_key ] ) && is_string( $item[ $content_key ] ) ? $item[ $content_key ] : '';
			$refusal = array( 'name' => sanitize_text_field( $name ) );
			if ( $max_count > 0 && $index >= $max_count ) {
				$refused[] = $refusal + array( 'reason' => 'count' );
				continue;
			}
			$content = str_replace( array( ' ', "\t", "\r", "\n" ), '', $content );
			if ( '' === $name || '' === $content ) {
				$refused[] = $refusal + array( 'reason' => 'decode' );
				continue;
			}
			// The decoded length, from the encoded one, so an oversized file is never decoded.
			$size = intdiv( strlen( rtrim( $content, '=' ) ) * 3, 4 );
			if ( $size > $max_bytes ) {
				$refused[] = $refusal + array( 'reason' => 'size' );
				continue;
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Email attachments arrive base64-encoded; strict mode, bytes are only written to a temp file.
			$bytes = base64_decode( $content, true );
			unset( $content );
			if ( false === $bytes || '' === $bytes ) {
				$refused[] = $refusal + array( 'reason' => 'decode' );
				continue;
			}
			// No name argument: a sent file name must not shape a path, and a very long one would fail.
			$tmp = wp_tempnam();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temp file that wp_handle_sideload() then moves.
			if ( '' === $tmp || strlen( $bytes ) !== file_put_contents( $tmp, $bytes ) ) {
				if ( '' !== $tmp ) {
					wp_delete_file( $tmp );
				}
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; tells the site admin the temp folder failed.
				error_log( 'SWH inbound attachment could not be written to a temp file.' );
				$refused[] = $refusal + array( 'reason' => 'save' );
				unset( $bytes );
				continue;
			}
			$files[] = array(
				'name'     => $name,
				'type'     => isset( $item[ $type_key ] ) && is_string( $item[ $type_key ] ) ? $item[ $type_key ] : '',
				'tmp_name' => $tmp,
				'error'    => UPLOAD_ERR_OK,
				'size'     => strlen( $bytes ),
			);
			unset( $bytes );
		}
	} catch ( \Throwable $e ) {
		array_map( 'wp_delete_file', array_column( $files, 'tmp_name' ) );
		throw $e;
	}
	return compact( 'files', 'refused' );
}

/**
 * Stores parsed inbound files with the portal's checks, and deletes their temp files.
 *
 * Files are stored one at a time so that each refusal can be named. The sent content type has no say:
 * WordPress decides the type from the name and the bytes.
 *
 * @since 4.3.0
 * @param array{files: array<int, array{name: string, type: string, tmp_name: string, error: int, size: int}>, refused: array<int, array{name: string, reason: string}>} $parsed From swh_inbound_parse_attachments().
 * @return array{urls: string[], names: array<string, string>, refused: array<int, array{name: string, reason: string}>} `names` is url => original name. `reason` is also type or save.
 * @throws \Throwable Whatever stopped the store, after the files stored so far are deleted.
 */
function swh_inbound_store_attachments( array $parsed ): array {
	$urls      = array();
	$names     = array();
	$refused   = $parsed['refused'];
	$max_count = swh_get_int_option( 'swh_max_upload_count', 5 );
	try {
		foreach ( array_values( $parsed['files'] ) as $index => $file ) {
			// JSON can carry control characters in a name, which a form upload cannot.
			$file['name'] = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $file['name'] );
			$refusal      = array( 'name' => sanitize_text_field( $file['name'] ) );
			// swh_store_files() sees one file at a time, so the count limit is held here.
			if ( $max_count > 0 && $index >= $max_count ) {
				$refused[] = $refusal + array( 'reason' => 'count' );
				continue;
			}
			$orig_names = array();
			$rejected   = null;
			$stored     = swh_store_files( array( $file ), 'sideload', $orig_names, $rejected );
			if ( $stored ) {
				$urls[]              = $stored[0];
				$names[ $stored[0] ] = $orig_names[ $stored[0] ];
				continue;
			}
			if ( $rejected['size'] > 0 ) {
				$refused[] = $refusal + array( 'reason' => 'size' );
				continue;
			}
			// A failed sideload leaves the temp file, so WordPress can be asked which check it was.
			$check     = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], swh_allowed_upload_mimes() );
			$refused[] = $refusal + array( 'reason' => $check['type'] && $check['ext'] ? 'save' : 'type' );
		}
	} catch ( \Throwable $e ) {
		// The caller never learns of these files, so they are removed here.
		swh_discard_uploads( $urls );
		throw $e;
	} finally {
		// A stored file's temp copy is already gone.
		foreach ( array_column( $parsed['files'], 'tmp_name' ) as $tmp ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}
	return compact( 'urls', 'names', 'refused' );
}

/**
 * Returns the best notification email address for a given ticket.
 *
 * Priority: assigned technician → default assignee setting → fallback email setting → admin_email.
 *
 * @param int $ticket_id Optional. Ticket post ID. Default 0 (skips assigned-tech lookup).
 * @return string The resolved email address.
 */
function swh_get_admin_email( $ticket_id = 0 ) {
	if ( $ticket_id ) {
		$assigned = swh_get_int_meta( $ticket_id, '_ticket_assigned_to' );
		if ( $assigned ) {
			$user = get_userdata( $assigned );
			if ( $user ) {
				return $user->user_email;
			}
		}
	}
	$default_assignee = swh_get_int_option( 'swh_default_assignee' );
	if ( $default_assignee ) {
		$user = get_userdata( $default_assignee );
		if ( $user ) {
			return $user->user_email;
		}
	}
	$fallback = swh_get_string_option( 'swh_fallback_email' );
	if ( $fallback ) {
		return $fallback;
	}
	return swh_get_string_option( 'admin_email' );
}

/**
 * Dispatch the "Ticket Assigned to You" email when the assignee changes.
 *
 * Hooked to `swh_ticket_assigned` so every assignment path — legacy editor,
 * v4.0 drawer PATCH, bulk action, automatic assignment rule — fires the same
 * email. Before v4.0.2 this only fired from the legacy editor (inline at the
 * save site), so drawer assignments were silent.
 *
 * @since 4.0.2
 *
 * @param int $ticket_id   Ticket post ID.
 * @param int $old_user_id Previous assignee user ID (0 if unassigned).
 * @param int $new_user_id New assignee user ID (0 if unassigned).
 * @return void
 */
function swh_send_assignment_email( $ticket_id, $old_user_id, $new_user_id ) {
	$ticket_id   = (int) $ticket_id;
	$new_user_id = (int) $new_user_id;
	if ( $ticket_id <= 0 || $new_user_id <= 0 ) {
		return; // Unassign (new=0) does not send an email.
	}
	if ( (int) $old_user_id === $new_user_id ) {
		return;
	}
	$ticket = get_post( $ticket_id );
	if ( ! $ticket || 'helpdesk_ticket' !== $ticket->post_type ) {
		return;
	}
	$assignee_user = get_userdata( $new_user_id );
	if ( ! $assignee_user || ! $assignee_user->user_email ) {
		return;
	}
	$ticket_uid = swh_get_string_meta( $ticket_id, '_ticket_uid' );
	$data       = array(
		'name'           => swh_get_string_meta( $ticket_id, '_ticket_name' ) ? swh_get_string_meta( $ticket_id, '_ticket_name' ) : 'Client',
		'email'          => swh_get_string_meta( $ticket_id, '_ticket_email' ),
		'ticket_id'      => $ticket_uid ? $ticket_uid : 'TKT-' . str_pad( (string) $ticket_id, 4, '0', STR_PAD_LEFT ),
		'title'          => $ticket->post_title,
		'status'         => swh_get_string_meta( $ticket_id, '_ticket_status' ),
		'priority'       => swh_get_string_meta( $ticket_id, '_ticket_priority' ),
		'ticket_url'     => swh_get_secure_ticket_link( $ticket_id ),
		'admin_url'      => swh_admin_ticket_url( $ticket_id ),
		'message'        => '',
		'autoclose_days' => swh_get_int_option( 'swh_autoclose_days', 3 ),
	);
	swh_send_email( $assignee_user->user_email, 'swh_em_assigned_sub', 'swh_em_assigned_body', $data );
}
add_action( 'swh_ticket_assigned', 'swh_send_assignment_email', 10, 3 );
