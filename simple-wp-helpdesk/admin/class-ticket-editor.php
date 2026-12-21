<?php
/**
 * Ticket editor: meta boxes, save handler, and conversation UI for the admin ticket edit screen.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks into admin_notices to display the Helpdesk Page configuration warning.
 *
 * @since 2.0.0
 * @see swh_admin_helpdesk_page_notice()
 */
add_action( 'admin_notices', 'swh_admin_helpdesk_page_notice' );
/**
 * Displays an admin notice when the Helpdesk Page setting is not configured.
 *
 * @since 2.0.0
 * @return void
 */
function swh_admin_helpdesk_page_notice() {
	$screen = get_current_screen();
	if ( ! $screen || false === strpos( $screen->id, 'helpdesk_ticket' ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$page_id = swh_get_int_option( 'swh_ticket_page_id', 0 );
	if ( $page_id && get_post( $page_id ) ) {
		return;
	}
	echo '<div class="notice notice-warning is-dismissible"><p>';
	echo '<strong>' . esc_html__( 'Simple WP Helpdesk:', 'simple-wp-helpdesk' ) . '</strong> ' . esc_html__( 'The Helpdesk Page setting is not configured. Admin-created tickets will not have a client portal URL.', 'simple-wp-helpdesk' ) . ' ';
	echo '<a href="' . esc_url( admin_url( 'edit.php?post_type=helpdesk_ticket&page=swh-settings' ) ) . '">' . esc_html__( 'Configure it under Settings &rarr; Assignment & Routing.', 'simple-wp-helpdesk' ) . '</a>';
	echo '</p></div>';
}

/**
 * Hooks into admin_notices to display the post-reassignment success notice.
 *
 * @since 2.0.0
 * @see swh_reassigned_notice()
 */
add_action( 'admin_notices', 'swh_reassigned_notice' );
/**
 * Displays an admin notice after a ticket is successfully reassigned.
 *
 * Reads the `swh_reassigned` GET parameter set by the post-save redirect.
 *
 * @since 2.0.0
 * @return void
 */
function swh_reassigned_notice() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET param set by server redirect; used only for display.
	if ( ! isset( $_GET['swh_reassigned'] ) ) {
		return;
	}
	echo '<div class="notice notice-success is-dismissible"><p>';
	echo esc_html__( 'Ticket reassigned successfully.', 'simple-wp-helpdesk' );
	echo '</p></div>';
}

/**
 * Adds the flag that makes the editor show the "note not saved" notice after the save redirect.
 *
 * @since 4.2.0
 * @param mixed $location Redirect location.
 * @return string
 */
function swh_add_note_failed_arg( $location ) {
	return add_query_arg( array( 'swh_note_failed' => '1' ), is_string( $location ) ? $location : '' );
}

/**
 * Adds the flag that makes the editor show the "reply not saved" notice after the save redirect.
 *
 * @since 4.2.1
 * @param mixed $location Redirect location.
 * @return string
 */
function swh_add_reply_failed_arg( $location ) {
	return add_query_arg( array( 'swh_reply_failed' => '1' ), is_string( $location ) ? $location : '' );
}

/**
 * Adds the flag that makes the editor say the internal note was too long.
 *
 * @since 4.2.3
 * @param mixed $location Redirect location.
 * @return string
 */
function swh_add_note_too_long_arg( $location ) {
	return add_query_arg( array( 'swh_note_failed' => 'too_long' ), is_string( $location ) ? $location : '' );
}

/**
 * Adds the flag that makes the editor say the reply was too long.
 *
 * @since 4.2.3
 * @param mixed $location Redirect location.
 * @return string
 */
function swh_add_reply_too_long_arg( $location ) {
	return add_query_arg( array( 'swh_reply_failed' => 'too_long' ), is_string( $location ) ? $location : '' );
}

/**
 * Tells whether the last reply insert was refused for length.
 *
 * @since 4.2.3
 * @return bool
 */
function swh_last_reply_error_is_too_long(): bool {
	$error = swh_insert_helpdesk_reply_last_error();
	return isset( $error['body'] ) && swh_reply_too_long_message() === $error['body'];
}

/**
 * Hooks into admin_notices to tell staff that an internal note was not saved.
 *
 * @since 4.2.0
 * @see swh_note_not_saved_notice()
 */
add_action( 'admin_notices', 'swh_note_not_saved_notice' );
/**
 * Displays an error notice after the post-save redirect when the internal note could not be saved.
 *
 * Reads the `swh_note_failed` GET parameter set by `swh_save_ticket_data()`.
 *
 * @since 4.2.0
 * @return void
 */
function swh_note_not_saved_notice() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET param set by server redirect; used only for display.
	if ( ! isset( $_GET['swh_note_failed'] ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET param set by server redirect; used only for display.
	$reason = is_string( $_GET['swh_note_failed'] ) ? sanitize_key( wp_unslash( $_GET['swh_note_failed'] ) ) : '';
	echo '<div class="notice notice-error is-dismissible"><p>';
	if ( 'too_long' === $reason ) {
		echo esc_html__( 'The note is too long (limit 64 KB). Shorten it and save it again.', 'simple-wp-helpdesk' );
	} else {
		echo esc_html__( 'The internal note was not saved. Please add it again.', 'simple-wp-helpdesk' );
	}
	echo '</p></div>';
}

add_action( 'admin_notices', 'swh_reply_not_saved_notice' );
/**
 * Displays an error notice after the post-save redirect when the reply could not be saved.
 *
 * Reads the `swh_reply_failed` GET parameter set by `swh_save_ticket_data()`.
 *
 * @since 4.2.1
 * @return void
 */
function swh_reply_not_saved_notice() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET param set by server redirect; used only for display.
	if ( ! isset( $_GET['swh_reply_failed'] ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET param set by server redirect; used only for display.
	$reason = is_string( $_GET['swh_reply_failed'] ) ? sanitize_key( wp_unslash( $_GET['swh_reply_failed'] ) ) : '';
	echo '<div class="notice notice-error is-dismissible"><p>';
	if ( 'too_long' === $reason ) {
		echo esc_html__( 'The reply is too long (limit 64 KB). Shorten it and send it again.', 'simple-wp-helpdesk' );
	} else {
		echo esc_html__( 'The reply was not saved or sent. Please send it again.', 'simple-wp-helpdesk' );
	}
	echo '</p></div>';
}

/**
 * Hooks into add_meta_boxes to register the Ticket Details and Conversation & Reply meta boxes.
 *
 * @since 2.0.0
 * @see swh_add_ticket_meta_boxes()
 */
add_action( 'add_meta_boxes', 'swh_add_ticket_meta_boxes' );
/**
 * Registers the Ticket Details (side) and Conversation & Reply (normal) meta boxes.
 * Also clears the unread flag for the ticket being viewed.
 *
 * @since 2.0.0
 * @return void
 */
function swh_add_ticket_meta_boxes() {
	add_meta_box( 'swh_ticket_status', __( 'Ticket Details', 'simple-wp-helpdesk' ), 'swh_status_meta_box_html', 'helpdesk_ticket', 'side', 'high' );
	add_meta_box( 'swh_ticket_conversation', __( 'Conversation & Reply', 'simple-wp-helpdesk' ), 'swh_conversation_meta_box_html', 'helpdesk_ticket', 'normal', 'high' );

	// Mark ticket as read when an admin/technician opens the edit screen.
	$screen = get_current_screen();
	if ( $screen && 'helpdesk_ticket' === $screen->post_type ) {
		global $post;
		if ( $post instanceof WP_Post && $post->ID > 0 && '1' === get_post_meta( $post->ID, '_swh_unread', true ) ) {
			delete_post_meta( $post->ID, '_swh_unread' );
			delete_transient( 'swh_unread_count' );
		}
	}
}

/**
 * Renders the Ticket Details side meta box.
 *
 * Displays ticket UID, client name/email, all attachments, assigned-to selector,
 * priority selector, and status selector. Outputs a nonce field for save_post.
 *
 * @since 2.0.0
 * @param WP_Post $post The current ticket post object.
 * @return void
 */
function swh_status_meta_box_html( $post ) {
	$defs         = swh_get_defaults();
	$uid          = swh_get_string_meta( $post->ID, '_ticket_uid' );
	$raw_status   = swh_get_string_meta( $post->ID, '_ticket_status' );
	$status       = $raw_status ? $raw_status : swh_get_string_option( 'swh_default_status', is_string( $defs['swh_default_status'] ) ? $defs['swh_default_status'] : '' );
	$raw_priority = swh_get_string_meta( $post->ID, '_ticket_priority' );
	$priority     = $raw_priority ? $raw_priority : swh_get_string_option( 'swh_default_priority', is_string( $defs['swh_default_priority'] ) ? $defs['swh_default_priority'] : '' );
	$assignee     = swh_get_int_meta( $post->ID, '_ticket_assigned_to' );
	$raw_name     = swh_get_string_meta( $post->ID, '_ticket_name' );
	$name         = $raw_name ? $raw_name : 'Unknown User';
	$email        = swh_get_string_meta( $post->ID, '_ticket_email' );

	$statuses   = swh_get_statuses();
	$priorities = swh_get_priorities();
	$techs      = get_users( array( 'role__in' => array( 'administrator', 'technician' ) ) );

	if ( $status && ! in_array( $status, $statuses, true ) ) {
		$statuses[] = $status;
	}
	if ( $priority && ! in_array( $priority, $priorities, true ) ) {
		$priorities[] = $priority;
	}
	wp_nonce_field( 'swh_save_ticket', 'swh_ticket_nonce' );
	$is_new_ticket        = empty( $uid );
	$main_attachments_raw = get_post_meta( $post->ID, '_ticket_attachments', true );
	$main_attachments     = is_array( $main_attachments_raw ) ? $main_attachments_raw : array();
	$main_orignames       = get_post_meta( $post->ID, '_swh_attachment_orignames', true );
	$main_orignames       = is_array( $main_orignames ) ? $main_orignames : array();
	$comments             = get_comments(
		array(
			'post_id' => $post->ID,
			'order'   => 'ASC',
		)
	);
	$comments             = is_array( $comments ) ? $comments : array();
	$reply_attachments    = array();
	$reply_orignames      = array();
	foreach ( $comments as $c ) {
		if ( ! $c instanceof WP_Comment ) {
			continue; }
		$atts = get_comment_meta( (int) $c->comment_ID, '_attachments', true );
		if ( ! empty( $atts ) && is_array( $atts ) ) {
			$reply_attachments = array_merge( $reply_attachments, $atts ); }
		$c_names = get_comment_meta( (int) $c->comment_ID, '_swh_reply_orignames', true );
		if ( ! empty( $c_names ) && is_array( $c_names ) ) {
			$reply_orignames = array_merge( $reply_orignames, $c_names ); }
	}
	$all_attachments   = array_merge( $main_attachments, $reply_attachments );
	$all_orignames     = array_merge( $main_orignames, $reply_orignames );
	$ticket_tmpl       = swh_get_string_meta( $post->ID, '_ticket_template' );
	$first_response_ts = swh_get_int_meta( $post->ID, '_ticket_first_response_at' );
	$sla_status        = swh_get_string_meta( $post->ID, '_ticket_sla_status' );
	?>
	<div class="swh-ticket-panel">

		<div class="swh-panel-group">
			<span class="swh-panel-group-label"><?php esc_html_e( 'Ticket', 'simple-wp-helpdesk' ); ?></span>
			<div class="swh-ticket-uid">
				<?php echo $is_new_ticket ? esc_html__( 'New Ticket', 'simple-wp-helpdesk' ) : esc_html__( 'ID:', 'simple-wp-helpdesk' ) . ' ' . esc_html( $uid ); ?>
			</div>
			<p><label for="swh-status"><?php esc_html_e( 'Status:', 'simple-wp-helpdesk' ); ?> <span class="swh-status-dot" id="swh-status-dot" aria-hidden="true"></span></label></p>
			<select id="swh-status" name="ticket_status" class="swh-select">
				<?php foreach ( $statuses as $s ) : ?>
					<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $status, $s ); ?>><?php echo esc_html( $s ); ?></option>
				<?php endforeach; ?>
			</select>
			<p><label for="swh-priority"><?php esc_html_e( 'Priority:', 'simple-wp-helpdesk' ); ?></label></p>
			<select id="swh-priority" name="ticket_priority" class="swh-select">
				<?php foreach ( $priorities as $p ) : ?>
					<option value="<?php echo esc_attr( $p ); ?>" <?php selected( $priority, $p ); ?>><?php echo esc_html( $p ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php if ( $sla_status ) : ?>
				<?php
				$sla_class = 'breach' === $sla_status ? 'swh-badge-sla-breach' : 'swh-badge-sla-warn';
				$sla_label = 'breach' === $sla_status ? __( 'SLA Breach', 'simple-wp-helpdesk' ) : __( 'SLA Warning', 'simple-wp-helpdesk' );
				?>
				<div class="swh-sla-badge-wrap" aria-live="polite" aria-atomic="true"><span class="swh-badge <?php echo esc_attr( $sla_class ); ?>"><?php echo esc_html( $sla_label ); ?></span></div>
			<?php endif; ?>
		</div>

		<div class="swh-panel-group">
			<span class="swh-panel-group-label"><?php esc_html_e( 'Client', 'simple-wp-helpdesk' ); ?></span>
			<p><label for="swh-client-name"><?php esc_html_e( 'Name:', 'simple-wp-helpdesk' ); ?></label></p>
			<input type="text" id="swh-client-name" name="ticket_client_name" value="<?php echo esc_attr( 'Unknown User' !== $name ? $name : '' ); ?>" placeholder="<?php esc_attr_e( 'Client name', 'simple-wp-helpdesk' ); ?>" style="width:100%; margin-bottom:8px;">
			<p><label for="swh-client-email"><?php esc_html_e( 'Email:', 'simple-wp-helpdesk' ); ?></label></p>
			<input type="email" id="swh-client-email" name="ticket_client_email" value="<?php echo esc_attr( $email ); ?>" placeholder="client@example.com" style="width:100%; margin-bottom:8px;">
			<?php if ( $is_new_ticket ) : ?>
			<p><label><input type="checkbox" name="swh_send_client_email" value="1"> <?php esc_html_e( 'Send confirmation email to client', 'simple-wp-helpdesk' ); ?></label></p>
			<?php elseif ( $email ) : ?>
			<p class="swh-panel-meta"><a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a></p>
			<?php endif; ?>
			<?php if ( $ticket_tmpl ) : ?>
			<p class="swh-panel-meta"><strong><?php esc_html_e( 'Type:', 'simple-wp-helpdesk' ); ?></strong> <?php echo esc_html( $ticket_tmpl ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $all_attachments ) ) : ?>
			<p><strong><?php esc_html_e( 'Attachments:', 'simple-wp-helpdesk' ); ?></strong><br>
				<?php foreach ( $all_attachments as $url ) : ?>
					<?php
					if ( ! is_string( $url ) ) {
						continue; }
					?>
					<?php $label = ! empty( $all_orignames[ $url ] ) && is_string( $all_orignames[ $url ] ) ? $all_orignames[ $url ] : basename( $url ); ?>
				<a href="<?php echo esc_url( swh_get_file_proxy_url( $url, $post->ID ) ); ?>" target="_blank" class="button button-secondary button-small" style="margin-top:5px; margin-right:5px;"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?></p>
			<?php endif; ?>
		</div>

		<div class="swh-panel-group">
			<span class="swh-panel-group-label"><?php esc_html_e( 'Assignment', 'simple-wp-helpdesk' ); ?></span>
			<p><label for="swh-assigned-to"><?php esc_html_e( 'Assigned To:', 'simple-wp-helpdesk' ); ?></label></p>
			<select id="swh-assigned-to" name="ticket_assigned_to" class="swh-select">
				<option value=""><?php echo '-- ' . esc_html__( 'Unassigned', 'simple-wp-helpdesk' ) . ' --'; ?></option>
				<?php foreach ( $techs as $t ) : ?>
					<option value="<?php echo esc_attr( $t->ID ); ?>" <?php selected( $assignee, $t->ID ); ?>><?php echo esc_html( $t->display_name ); ?></option>
				<?php endforeach; ?>
			</select>
			<p><label for="swh-cc-emails"><?php esc_html_e( 'CC / Watchers:', 'simple-wp-helpdesk' ); ?></label></p>
			<input type="text" id="swh-cc-emails" name="ticket_cc_emails" value="<?php echo esc_attr( swh_get_string_meta( $post->ID, '_ticket_cc_emails' ) ); ?>" placeholder="cc@example.com, manager@example.com" style="width:100%; margin-bottom:8px;">
			<p class="description swh-field-hint" style="font-size:11px;"><?php esc_html_e( 'Comma-separated email addresses to CC on all client notifications for this ticket.', 'simple-wp-helpdesk' ); ?></p>
			<?php if ( $first_response_ts ) : ?>
				<?php $submitted_ts = (int) get_post_time( 'U', true, $post ); ?>
				<p class="swh-panel-meta"><strong><?php esc_html_e( 'First Response:', 'simple-wp-helpdesk' ); ?></strong> <?php echo esc_html( human_time_diff( $submitted_ts, $first_response_ts ) ); ?> <?php esc_html_e( 'after submission', 'simple-wp-helpdesk' ); ?></p>
			<?php endif; ?>
		</div>

	</div><!-- .swh-ticket-panel -->
	<?php if ( ! $is_new_ticket ) : ?>
	<hr>
	<button type="button" id="swh-merge-toggle" class="button" aria-expanded="false" aria-controls="swh-merge-section" style="width:100%; text-align:left;"><?php esc_html_e( '▶ Merge Ticket', 'simple-wp-helpdesk' ); ?></button>
	<div id="swh-merge-section" class="swh-merge-body" hidden aria-hidden="true">
	<p class="description swh-field-hint" style="font-size:11px; margin-bottom:8px; margin-top:8px;"><?php esc_html_e( 'Move all replies from this ticket into another. This ticket will be closed after merging.', 'simple-wp-helpdesk' ); ?></p>
	<input type="number" id="swh-merge-target-id" placeholder="<?php esc_attr_e( 'Target ticket ID', 'simple-wp-helpdesk' ); ?>" style="width:100%; margin-bottom:6px;" min="1">
	<button type="button" id="swh-merge-btn" class="button" style="width:100%;"><?php esc_html_e( 'Merge into Target', 'simple-wp-helpdesk' ); ?></button>
	<p id="swh-merge-msg" style="margin-top:6px; font-size:12px;"></p>
	</div>
	<script>
	(function() {
		document.getElementById('swh-merge-btn').addEventListener('click', function() {
			var targetId = parseInt(document.getElementById('swh-merge-target-id').value, 10);
			var msgEl = document.getElementById('swh-merge-msg');
			if (!targetId || targetId < 1) {
				msgEl.textContent = '<?php echo esc_js( __( 'Please enter a valid ticket ID.', 'simple-wp-helpdesk' ) ); ?>';
				return;
			}
			msgEl.textContent = '<?php echo esc_js( __( 'Merging…', 'simple-wp-helpdesk' ) ); ?>';
			var data = new URLSearchParams();
			data.append('action', 'swh_merge_ticket');
			data.append('nonce', '<?php echo esc_js( wp_create_nonce( 'swh_merge_ticket' ) ); ?>');
			data.append('source_id', '<?php echo esc_js( (string) $post->ID ); ?>');
			data.append('target_id', targetId.toString());
			fetch(ajaxurl, { method: 'POST', body: data })
				.then(function(r) { return r.json(); })
				.then(function(json) {
					if (json.success) {
						msgEl.style.color = 'green';
						msgEl.textContent = json.data && json.data.message ? json.data.message : '<?php echo esc_js( __( 'Merged.', 'simple-wp-helpdesk' ) ); ?>';
					} else {
						msgEl.style.color = 'red';
						msgEl.textContent = json.data && json.data.message ? json.data.message : '<?php echo esc_js( __( 'Merge failed.', 'simple-wp-helpdesk' ) ); ?>';
					}
				} )
				.catch(function() {
					msgEl.style.color = 'red';
					msgEl.textContent = '<?php echo esc_js( __( 'Network error. Please try again.', 'simple-wp-helpdesk' ) ); ?>';
				} );
		} );
	}());
	</script>
	<?php endif; ?>
	<?php
}

/**
 * Renders the Conversation & Reply meta box.
 *
 * Shows all ticket comments (replies, internal notes, system messages) in a scrollable log,
 * then two side-by-side textareas for adding a public reply or internal note.
 * Attachments on individual replies are displayed as download links.
 *
 * @since 2.0.0
 * @param WP_Post $post The current ticket post object.
 * @return void
 */
function swh_conversation_meta_box_html( $post ) {
	$comments = get_comments(
		array(
			'post_id' => $post->ID,
			'order'   => 'ASC',
		)
	);
	$comments = is_array( $comments ) ? $comments : array();
	echo '<div class="swh-conversation-wrap" role="log" aria-label="' . esc_attr__( 'Ticket Conversation', 'simple-wp-helpdesk' ) . '">';
	if ( $comments ) {
		foreach ( $comments as $comment ) {
			if ( ! $comment instanceof WP_Comment ) {
				continue;
			}
			$is_internal = get_comment_meta( (int) $comment->comment_ID, '_is_internal_note', true );
			$is_user     = get_comment_meta( (int) $comment->comment_ID, '_is_user_reply', true );

			if ( $is_internal ) {
				/* translators: %s: comment author name */
				$author_label = sprintf( __( 'Internal Note (%s)', 'simple-wp-helpdesk' ), $comment->comment_author );
				$bubble_class = 'swh-bubble-note';
			} else {
				/* translators: %s: comment author name */
				$author_label = $is_user ? sprintf( __( 'Client (%s)', 'simple-wp-helpdesk' ), $comment->comment_author ) : sprintf( __( 'Technician (%s)', 'simple-wp-helpdesk' ), $comment->comment_author );
				$bubble_class = $is_user ? 'swh-bubble-user' : 'swh-bubble-tech';
			}

			echo '<div class="swh-bubble ' . esc_attr( $bubble_class ) . '">';
			echo '<strong class="swh-bubble-meta">' . esc_html( $author_label ) . ' <span class="swh-bubble-timestamp">(' . esc_html( swh_format_comment_date( $comment ) ) . ')</span></strong>';
			echo nl2br( esc_html( $comment->comment_content ) );

			$attachments = get_comment_meta( (int) $comment->comment_ID, '_attachments', true );
			if ( ! empty( $attachments ) && is_array( $attachments ) ) {
				$reply_names = get_comment_meta( (int) $comment->comment_ID, '_swh_reply_orignames', true );
				$reply_names = is_array( $reply_names ) ? $reply_names : array();
				echo '<div class="swh-bubble-attachments">';
				foreach ( $attachments as $url ) {
					if ( ! is_string( $url ) ) {
						continue;
					}
					echo '<a href="' . esc_url( swh_get_file_proxy_url( $url, $post->ID ) ) . '" target="_blank" class="button button-small" style="margin-right:5px;">' . esc_html( ! empty( $reply_names[ $url ] ) && is_string( $reply_names[ $url ] ) ? $reply_names[ $url ] : basename( $url ) ) . '</a>';
				}
				echo '</div>';
			}
			echo '</div>';
		}
	} else {
		echo '<p class="swh-conversation-empty">' . esc_html__( 'No replies yet. Use the boxes below to start the conversation.', 'simple-wp-helpdesk' ) . '</p>';
	}
	echo '</div>';
	?>
	<div class="swh-reply-note-wrap">
		<div class="swh-reply-area">
			<h4 style="margin-top:0;"><label for="swh-tech-reply-text"><?php esc_html_e( 'Add a Public Reply', 'simple-wp-helpdesk' ); ?></label></h4>
			<p style="font-size:12px;"><?php esc_html_e( 'This will be emailed to the client.', 'simple-wp-helpdesk' ); ?></p>
			<?php
			$swh_canned = swh_get_option( 'tools', 'canned_responses', array() );
			if ( is_array( $swh_canned ) && ! empty( $swh_canned ) ) :
				?>
			<p style="margin-bottom:6px;">
				<label for="swh-canned-select" style="font-size:12px; font-weight:600;"><?php esc_html_e( 'Insert Canned Response:', 'simple-wp-helpdesk' ); ?></label><br>
				<select id="swh-canned-select" style="max-width:300px; margin-right:6px; margin-top:3px;">
					<option value=""><?php esc_html_e( '— Select a response —', 'simple-wp-helpdesk' ); ?></option>
					<?php foreach ( $swh_canned as $swh_cr_item ) : ?>
						<?php
						if ( ! is_array( $swh_cr_item ) ) {
							continue; }
						?>
						<option value="<?php echo esc_attr( isset( $swh_cr_item['body'] ) && is_string( $swh_cr_item['body'] ) ? $swh_cr_item['body'] : '' ); ?>"><?php echo esc_html( isset( $swh_cr_item['title'] ) && is_string( $swh_cr_item['title'] ) ? $swh_cr_item['title'] : '' ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="button" id="swh-canned-insert" class="button button-small"><?php esc_html_e( 'Insert', 'simple-wp-helpdesk' ); ?></button>
			</p>
			<?php endif; ?>
			<textarea id="swh-tech-reply-text" name="swh_tech_reply_text" style="width: 100%;" rows="5" placeholder="<?php esc_attr_e( 'Type reply here...', 'simple-wp-helpdesk' ); ?>"></textarea>
			<p><label for="swh-tech-reply-files"><strong><?php esc_html_e( 'Attach Files (Optional):', 'simple-wp-helpdesk' ); ?></strong></label><br>
			<input type="file" id="swh-tech-reply-files" name="swh_tech_reply_attachments[]" multiple accept=".jpg,.jpeg,.png,.gif,.pdf,.doc,.docx,.txt">
			<br><small class="swh-field-hint"><?php esc_html_e( 'Allowed file types: JPG, JPEG, PNG, GIF, PDF, DOC, DOCX, TXT.', 'simple-wp-helpdesk' ); ?></small>
			</p>
			<p style="margin-top:10px;">
				<button type="button" id="swh-send-reply-btn" class="button button-primary"><?php esc_html_e( 'Send Reply', 'simple-wp-helpdesk' ); ?></button>
			</p>
		</div>
		<div class="swh-note-area">
			<h4 style="margin-top:0;"><label for="swh-tech-note-text"><?php esc_html_e( 'Add Internal Note', 'simple-wp-helpdesk' ); ?></label></h4>
			<p style="font-size:12px;"><?php esc_html_e( 'Hidden from client. For staff only.', 'simple-wp-helpdesk' ); ?></p>
			<textarea id="swh-tech-note-text" name="swh_tech_note_text" style="width: 100%;" rows="5" placeholder="<?php esc_attr_e( 'Type private note here...', 'simple-wp-helpdesk' ); ?>"></textarea>
			<p style="margin-top:10px;">
				<button type="button" id="swh-save-note-btn" class="button swh-note-btn"><?php esc_html_e( 'Save Note', 'simple-wp-helpdesk' ); ?></button>
			</p>
		</div>
	</div>
	<?php
}

/**
 * Hooks into save_post_helpdesk_ticket to save ticket meta, replies, uploads, and send emails.
 *
 * @since 2.0.0
 * @see swh_save_ticket_data()
 */
add_action( 'save_post_helpdesk_ticket', 'swh_save_ticket_data', 10, 3 );

/**
 * The values remembered by `swh_capture_ticket_before_save()`, by ticket ID.
 *
 * @since 4.2.0
 * @return array<int, array{fields: array<string, mixed>, bumps: int}>
 */
function swh_ticket_save_states(): array {
	$states = $GLOBALS['swh_ticket_save_state'] ?? array();
	// phpcs:ignore Generic.Commenting.DocComment.MissingShort -- Type hint for static analysis.
	/** @var array<int, array{fields: array<string, mixed>, bumps: int}> $states */
	return is_array( $states ) ? $states : array();
}

/**
 * Remember a ticket's stored values before core writes the edit form.
 *
 * Core writes the title, content and categories before `save_post_helpdesk_ticket`
 * runs, so only this earlier hook can see what they were. It does nothing unless
 * the request is an editor save, Quick Edit or Bulk Edit of this very ticket: a REST
 * PATCH, a merge or other code that calls `wp_update_post()` raises the version itself.
 * It does not fire for a new post, which starts at version 1. When another plugin saves
 * the ticket again inside `save_post`, the values from before the first write are kept.
 *
 * @since 4.2.0
 * @param int $post_id Ticket post ID.
 * @return void
 */
function swh_capture_ticket_before_save( $post_id ) {
	$post_id = (int) $post_id;
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only compares IDs; nothing is stored from them.
	$edited = isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? array( (int) $_POST['post_ID'] ) : array();
	if ( isset( $_REQUEST['bulk_edit'], $_REQUEST['post'] ) && is_array( $_REQUEST['post'] ) ) {
		// Core's Bulk Edit sends the selected tickets in `post[]` and no `post_ID`.
		$edited = array_merge( $edited, array_map( 'intval', array_filter( $_REQUEST['post'], 'is_scalar' ) ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	if ( $post_id <= 0 || ! in_array( $post_id, $edited, true ) || 'helpdesk_ticket' !== get_post_type( $post_id ) ) {
		return;
	}
	if ( isset( swh_ticket_save_states()[ $post_id ] ) ) {
		return;
	}
	// The first save of a new ticket turns an auto-draft into a ticket. It is not an edit.
	if ( 'auto-draft' === get_post_status( $post_id ) ) {
		return;
	}
	$GLOBALS['swh_ticket_save_state'] = array_replace(
		swh_ticket_save_states(),
		array(
			$post_id => array(
				'fields' => swh_ticket_fields_snapshot( $post_id ),
				'bumps'  => \SWH\Concurrency\TicketVersion::bumps_so_far( $post_id ),
			),
		)
	);
}
add_action( 'pre_post_update', 'swh_capture_ticket_before_save', 10, 1 );

/**
 * Raise the version once when an editor save, Quick Edit or Bulk Edit changed the ticket.
 *
 * Runs after `swh_save_ticket_data()` so that the status, priority, assignee and
 * requester changes made there count too. A save that changed nothing, an
 * autosave, or a save during which something else already bumped adds nothing.
 *
 * @since 4.2.0
 * @param int $post_id Ticket post ID.
 * @return void
 */
function swh_finish_ticket_save( $post_id ) {
	$post_id = (int) $post_id;
	$states  = swh_ticket_save_states();
	$state   = $states[ $post_id ] ?? null;
	unset( $states[ $post_id ] );
	$GLOBALS['swh_ticket_save_state'] = $states;
	if ( null === $state || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
		return;
	}
	swh_bump_version_if_fields_changed( $post_id, $state['fields'], $state['bumps'] );
}
add_action( 'save_post_helpdesk_ticket', 'swh_finish_ticket_save', 99, 1 );
/**
 * Handles saving ticket meta, reply comments, file uploads, and outbound emails on post save.
 *
 * Validates nonce and capability, then:
 * - Updates status, priority, assignee (with whitelist validation).
 * - Bootstraps UID/token for new admin-created tickets.
 * - Inserts public reply comment and/or internal note comment.
 * - Handles file uploads for reply attachments.
 * - Sends appropriate email (reply, status change, resolved, reassignment, confirmation).
 * - Sets/clears `_resolved_timestamp` when ticket enters/leaves resolved status.
 *
 * @since 2.0.0
 * @param int     $post_id The ticket post ID.
 * @param WP_Post $post    The ticket post object.
 * @param bool    $update  True if this is an update, false for a new post.
 * @return void
 */
function swh_save_ticket_data( $post_id, $post, $update ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	if ( ! isset( $_POST['swh_ticket_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( is_string( $_POST['swh_ticket_nonce'] ) ? $_POST['swh_ticket_nonce'] : '' ) ), 'swh_save_ticket' ) ) {
		return;
	}
	// A technician restricted to assigned tickets who creates a ticket here: it is theirs, but it
	// is still unassigned when core and this handler check access, so it is let through once and
	// assigned to them below when they chose nobody. See includes/ticket-access.php.
	$restricted_new = swh_is_restricted_to_assigned()
		&& get_current_user_id() === (int) $post->post_author
		&& 0 === swh_get_int_meta( $post_id, '_ticket_assigned_to' )
		&& '' === swh_get_string_meta( $post_id, '_ticket_status' )
		&& '' === swh_get_string_meta( $post_id, '_ticket_uid' );
	if ( ! $restricted_new && ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	// An auto-draft or revision is not a ticket yet; give it no identity and fire nothing.
	if ( 'auto-draft' === $post->post_status || wp_is_post_revision( $post_id ) ) {
		return;
	}

	// Read before this save writes a status: a ticket with no status and no UID
	// is new. A ticket created through REST in v4.1 has a status but no UID, so
	// it gets its identity below without being announced as created.
	$defs            = swh_get_defaults();
	$old_status      = swh_get_string_meta( $post_id, '_ticket_status' );
	$is_new_ticket   = '' === $old_status && '' === swh_get_string_meta( $post_id, '_ticket_uid' );
	$old_assigned_to = swh_get_int_meta( $post_id, '_ticket_assigned_to' );

	// v4.1.0 Phase 3: status/priority/assignee mutations route through the
	// context-neutral helper so the admin path, internal REST drawer, and the
	// new public REST v1 surface all share one mutation choke point. This is
	// the *only* correct way to mutate these fields (invariant — see
	// docs/internal/design-document.md).
	$_field_patch = array();
	if ( isset( $_POST['ticket_status'] ) && is_string( $_POST['ticket_status'] ) ) {
		$_field_patch['status'] = sanitize_text_field( wp_unslash( $_POST['ticket_status'] ) );
	}
	if ( isset( $_POST['ticket_priority'] ) && is_string( $_POST['ticket_priority'] ) ) {
		$_field_patch['priority'] = sanitize_text_field( wp_unslash( $_POST['ticket_priority'] ) );
	}
	if ( isset( $_POST['ticket_assigned_to'] ) && is_scalar( $_POST['ticket_assigned_to'] ) ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint() is sufficient.
		$_field_patch['assignee'] = absint( $_POST['ticket_assigned_to'] );
	}
	if ( $restricted_new && empty( $_field_patch['assignee'] ) ) {
		// Keeps the new ticket reachable for the technician who created it.
		$_field_patch['assignee'] = get_current_user_id();
	}

	swh_update_ticket_fields(
		$post_id,
		$_field_patch,
		array(
			'source'   => 'admin_save',
			'actor_id' => get_current_user_id(),
		)
	);

	// Recompute post-update values for the rest of the legacy save flow.
	$new_status   = swh_get_string_meta( $post_id, '_ticket_status' );
	$new_priority = swh_get_string_meta( $post_id, '_ticket_priority' );
	$assigned_to  = swh_get_int_meta( $post_id, '_ticket_assigned_to' );

	// When ticket is reassigned, clear the post lock and suppress lock reads for
	// 3 minutes. A simple delete_post_meta is not enough because the previous
	// editor's browser heartbeat can re-set the lock before the page reloads.
	if ( $post_id > 0 && $assigned_to !== $old_assigned_to ) {
		delete_post_meta( $post_id, '_edit_lock' );
		set_transient( 'swh_lock_clear_' . $post_id, 1, 3 * MINUTE_IN_SECONDS );
		add_filter(
			'redirect_post_location',
			function () {
				return admin_url( 'edit.php?post_type=helpdesk_ticket&swh_reassigned=1' );
			}
		);
	}

	// Save editable client name/email + CC list through the helper. Kept as
	// a separate call from the status/priority/assignee patch above because the
	// legacy admin flow relies on these values being current before the
	// ticket-identity bootstrap below runs (the email template parser reads
	// _ticket_name / _ticket_email for the confirmation email).
	$client_name   = isset( $_POST['ticket_client_name'] ) && is_string( $_POST['ticket_client_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket_client_name'] ) ) : '';
	$client_email  = isset( $_POST['ticket_client_email'] ) && is_string( $_POST['ticket_client_email'] ) ? sanitize_email( wp_unslash( $_POST['ticket_client_email'] ) ) : '';
	$_client_patch = array();
	if ( $client_name ) {
		$_client_patch['requester_name'] = $client_name;
	}
	if ( $client_email ) {
		$_client_patch['requester_email'] = $client_email;
	}
	if ( isset( $_POST['ticket_cc_emails'] ) && is_string( $_POST['ticket_cc_emails'] ) ) {
		$_client_patch['cc_emails'] = sanitize_text_field( wp_unslash( $_POST['ticket_cc_emails'] ) );
	}
	if ( ! empty( $_client_patch ) ) {
		swh_update_ticket_fields(
			$post_id,
			$_client_patch,
			array(
				'source'   => 'admin_save',
				'actor_id' => get_current_user_id(),
			)
		);
	}

	// The version is raised once for the whole save by swh_finish_ticket_save().

	// For admin-created tickets that have no UID yet, bootstrap the ticket identity.
	// Must run before the assignment notification so _ticket_token exists when
	// swh_get_secure_ticket_link() is called to build the portal URL.
	if ( swh_bootstrap_ticket_identity( $post_id ) ) {
		$uid = swh_get_string_meta( $post_id, '_ticket_uid' );
		// Send confirmation email to client if email is set and checkbox is checked.
		if ( isset( $_POST['swh_send_client_email'] ) && $client_email ) {
			$ticket_link = swh_get_secure_ticket_link( $post_id );
			if ( $ticket_link ) {
				$new_data = array(
					'name'           => $client_name ? $client_name : 'Client',
					'email'          => $client_email,
					'ticket_id'      => $uid,
					'title'          => $post->post_title,
					'status'         => $new_status,
					'priority'       => $new_priority,
					'ticket_url'     => $ticket_link,
					'admin_url'      => swh_admin_ticket_url( $post_id ),
					'message'        => '',
					'autoclose_days' => swh_get_int_option( 'swh_autoclose_days', 3 ),
				);
				swh_send_email( $client_email, 'swh_em_user_new_sub', 'swh_em_user_new_body', $new_data );
			}
		}
		if ( $is_new_ticket ) {
			swh_fire_ticket_created( $post_id );
		}
	}

	// Assignment email is dispatched via the swh_ticket_assigned action listener
	// (swh_send_assignment_email in class-email.php), fired by the do_action
	// call above. Before v4.0.2 it was inlined here, which meant drawer +
	// bulk assignments never sent the email — see #434/#435 RC follow-up.

	// Resolved-timestamp bookkeeping is owned by swh_update_ticket_fields()
	// (status branch). $resolved_status is still needed below for the reply
	// email branching.
	$resolved_status = swh_get_string_option( 'swh_resolved_status', is_string( $defs['swh_resolved_status'] ) ? $defs['swh_resolved_status'] : '' );

	$data_name = swh_get_string_meta( $post_id, '_ticket_name' );
	$data      = array(
		'name'           => $data_name ? $data_name : 'Client',
		'email'          => swh_get_string_meta( $post_id, '_ticket_email' ),
		'ticket_id'      => swh_get_string_meta( $post_id, '_ticket_uid' ),
		'title'          => $post->post_title,
		'status'         => $new_status,
		'priority'       => $new_priority,
		'autoclose_days' => swh_get_int_option( 'swh_autoclose_days', 3 ),
		'ticket_url'     => swh_get_secure_ticket_link( $post_id ),
		'admin_url'      => swh_admin_ticket_url( $post_id ),
		'message'        => '',
	);

	$current_user       = wp_get_current_user();
	$current_user_name  = is_string( $current_user->display_name ) ? $current_user->display_name : '';
	$current_user_email = is_string( $current_user->user_email ) ? $current_user->user_email : '';

	if ( ! empty( $_POST['swh_tech_note_text'] ) && is_string( $_POST['swh_tech_note_text'] ) ) {
		$note_text = sanitize_textarea_field( wp_unslash( $_POST['swh_tech_note_text'] ) );
		// v4.1.0 Phase 4: route through the canonical reply-insert helper so
		// the admin path, the internal REST drawer, the portal, and the new
		// public REST v1 surface all share one insertion choke point
		// (invariant #20, design-document.md). dispatch_email=false because
		// internal notes never email the requester.
		$note_saved = swh_insert_helpdesk_reply(
			$post_id,
			array(
				'body'             => $note_text,
				'is_internal_note' => true,
				'author_user_id'   => get_current_user_id(),
				'author_name'      => $current_user_name,
				'author_email'     => $current_user_email,
				'dispatch_email'   => false,
			),
			array(
				'source'   => 'admin_form',
				'actor_id' => get_current_user_id(),
			)
		);
		if ( ! $note_saved ) {
			// Tell the staff member after the redirect; the note text is gone with the request.
			add_filter( 'redirect_post_location', swh_last_reply_error_is_too_long() ? 'swh_add_note_too_long_arg' : 'swh_add_note_failed_arg', 20 );
		}
	}

	$just_replied   = false;
	$attach_urls    = array();
	$tech_orignames = null;
	$reply_text     = isset( $_POST['swh_tech_reply_text'] ) && is_string( $_POST['swh_tech_reply_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['swh_tech_reply_text'] ) ) : '';

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$files_raw  = isset( $_FILES['swh_tech_reply_attachments'] ) && is_array( $_FILES['swh_tech_reply_attachments'] ) ? $_FILES['swh_tech_reply_attachments'] : array();
	$files_name = isset( $files_raw['name'] ) && is_array( $files_raw['name'] ) ? $files_raw['name'] : array();
	$has_files  = ! empty( $files_name[0] );

	if ( $reply_text || $has_files ) {
		// $_FILES handling stays in the admin path — the admin form posts
		// multipart uploads through swh_handle_multiple_uploads() and the
		// resulting URLs feed BOTH the comment meta AND the composite email
		// below (reply + status-change branching). The helper accepts the
		// pre-uploaded URL set so the admin path remains the one place that
		// owns the $_FILES pipeline.
		$tech_skipped = 0;
		// Measured as the helper stores it; refused before any file is uploaded.
		$reply_too_long = swh_reply_too_long( wp_kses_post( $reply_text ) );
		// $_FILES array is validated and sanitized inside swh_handle_multiple_uploads(); cannot apply sanitize_text_field() to a file array.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$attach_urls = ! empty( $files_raw ) && ! $reply_too_long ? swh_handle_multiple_uploads( $files_raw, $tech_orignames, $tech_skipped ) : array();

		// v4.1.0 Phase 4: route through the canonical reply-insert helper
		// (invariant #20). dispatch_email=false because the admin path emits
		// its own composite "reply + status-change" email below.
		// Only mark $just_replied true when the canonical insert helper
		// confirms success — otherwise email branching below would fire
		// "user reply" messages without an actual reply persisted.
		$reply_result = $reply_too_long ? false : swh_insert_helpdesk_reply(
			$post_id,
			array(
				'body'             => $reply_text,
				'is_internal_note' => false,
				'author_user_id'   => get_current_user_id(),
				'author_name'      => $current_user_name,
				'author_email'     => $current_user_email,
				'attachment_urls'  => $attach_urls,
				'attachment_names' => is_array( $tech_orignames ) ? $tech_orignames : array(),
				'dispatch_email'   => false,
			),
			array(
				'source'   => 'admin_form',
				'actor_id' => get_current_user_id(),
			)
		);

		if ( $reply_result && ! is_wp_error( $reply_result ) ) {
			$just_replied    = true;
			$data['message'] = $reply_text ? $reply_text : __( 'Attached file(s)', 'simple-wp-helpdesk' );
		} else {
			// Nothing links to this request's uploads, so remove them.
			swh_discard_uploads( $attach_urls );
			$attach_urls = array();
			// Tell the staff member after the redirect; the reply text is gone with the request.
			add_filter( 'redirect_post_location', $reply_too_long || swh_last_reply_error_is_too_long() ? 'swh_add_reply_too_long_arg' : 'swh_add_reply_failed_arg', 20 );
		}
	}

	$status_changed = ( $update && $old_status !== $new_status );
	$is_resolving   = ( $resolved_status === $new_status );

	list( $proxy_attach_urls, $proxy_attach_names ) = swh_proxy_attachments( $attach_urls, $post_id, is_array( $tech_orignames ) ? $tech_orignames : array() );

	if ( $data['email'] ) {
		if ( $just_replied && $status_changed && $is_resolving ) {
			swh_send_email( $data['email'], 'swh_em_user_resolved_sub', 'swh_em_user_resolved_body', $data, $proxy_attach_urls, $post_id, $proxy_attach_names );
		} elseif ( $just_replied && $status_changed ) {
			swh_send_email( $data['email'], 'swh_em_user_reply_status_sub', 'swh_em_user_reply_status_body', $data, $proxy_attach_urls, $post_id, $proxy_attach_names );
		} elseif ( $just_replied ) {
			swh_send_email( $data['email'], 'swh_em_user_reply_sub', 'swh_em_user_reply_body', $data, $proxy_attach_urls, $post_id, $proxy_attach_names );
		} elseif ( $status_changed ) {
			$data['message'] = __( 'No additional notes provided.', 'simple-wp-helpdesk' );
			if ( $is_resolving ) {
				swh_send_email( $data['email'], 'swh_em_user_resolved_sub', 'swh_em_user_resolved_body', $data, array(), $post_id );
			} elseif ( swh_get_string_option( 'swh_reopened_status', is_string( $defs['swh_reopened_status'] ) ? $defs['swh_reopened_status'] : '' ) === $new_status && swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' ) === $old_status ) {
				swh_send_email( $data['email'], 'swh_em_user_reopen_sub', 'swh_em_user_reopen_body', $data, array(), $post_id );
			} else {
				swh_send_email( $data['email'], 'swh_em_user_status_sub', 'swh_em_user_status_body', $data, array(), $post_id );
			}
		}
	}
}
