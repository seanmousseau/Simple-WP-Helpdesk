<?php
/**
 * Background cron tasks: auto-close, attachment retention, ticket retention, and SLA breach alerts.
 *
 * All tasks are micro-batched (1–2 tickets per run) to prevent cURL error 28 timeouts.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ==============================================================================
// BACKGROUND CRON TASKS (Micro-Batched to prevent cURL error 28)
// ==============================================================================

/**
 * Processes the auto-close cron event: closes resolved tickets past the inactivity threshold.
 *
 * @see swh_process_autoclose()
 */
add_action( 'swh_autoclose_event', 'swh_process_autoclose' );
/**
 * Auto-closes tickets that have been in Resolved status longer than the configured threshold.
 *
 * Also purges expired rate-limit entries on each run. Processes 2 tickets per invocation.
 * Uses a transient lock to prevent concurrent runs.
 *
 * @return void
 */
function swh_process_autoclose() {
	// Clean up expired rate-limit entries.
	global $wpdb;
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
			'swh\_rl\_%',
			time()
		)
	);

	$defs = swh_get_defaults();
	$days = swh_get_int_option( 'swh_autoclose_days', 3 );
	/**
	 * Filters the number of days before a resolved ticket is automatically closed.
	 *
	 * @deprecated 4.0 Retained for back-compat through SWH 4.x (earliest removal: SWH 5.0).
	 * @since 2.1.0
	 * @param int $days Number of inactivity days. 0 disables auto-close.
	 */
	$filtered_days = swh_apply_deprecated_filter(
		'swh_autoclose_threshold',
		array( $days ),
		'4.0',
		'',
		'Filter is retained for back-compat through SWH 4.x (earliest removal: SWH 5.0); no direct replacement yet.'
	);
	$days          = is_scalar( $filtered_days ) ? intval( $filtered_days ) : $days;
	if ( $days <= 0 ) {
		return;
	}
	$lock_key = 'swh_lock_autoclose';
	if ( get_transient( $lock_key ) ) {
		return;
	}
	set_transient( $lock_key, 1, 5 * MINUTE_IN_SECONDS );
	$resolved_status = swh_get_option( 'general', 'resolved_status', $defs['swh_resolved_status'] );
	$closed_status   = swh_get_option( 'general', 'closed_status', $defs['swh_closed_status'] );
	$threshold       = time() - ( $days * DAY_IN_SECONDS );

    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	$tickets = get_posts(
		array(
			'post_type'      => 'helpdesk_ticket',
			'posts_per_page' => 2,
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'   => '_ticket_status',
					'value' => $resolved_status,
				),
				array(
					'key'     => '_resolved_timestamp',
					'value'   => $threshold,
					'compare' => '<=',
					'type'    => 'NUMERIC',
				),
			),
		)
	);
	if ( ! empty( $tickets ) ) {
		update_meta_cache( 'post', wp_list_pluck( $tickets, 'ID' ) );
	}
	foreach ( $tickets as $ticket ) {
		swh_set_ticket_status( (int) $ticket->ID, is_scalar( $closed_status ) ? (string) $closed_status : 'Closed' );
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'  => $ticket->ID,
				'comment_author'   => __( 'System Auto-Close', 'simple-wp-helpdesk' ),
				/* translators: %d: number of days of inactivity */
				'comment_content'  => sprintf( __( 'Ticket automatically closed due to inactivity (%d days).', 'simple-wp-helpdesk' ), $days ),
				'comment_approved' => 1,
				'comment_type'     => 'helpdesk_reply',
			)
		);
		// The note is announced only when it is stored as staff-only.
		if ( $comment_id && swh_store_internal_note_flag( (int) $comment_id ) ) {
			swh_fire_ticket_replied( (int) $ticket->ID, $comment_id, 0 );
		}

		$ticket_email = swh_get_string_meta( $ticket->ID, '_ticket_email' );
		$ticket_name  = swh_get_string_meta( $ticket->ID, '_ticket_name' );
		$data         = array(
			'name'           => $ticket_name ? $ticket_name : 'Client',
			'email'          => $ticket_email,
			'ticket_id'      => swh_get_string_meta( $ticket->ID, '_ticket_uid' ),
			'title'          => $ticket->post_title,
			'status'         => $closed_status,
			'priority'       => swh_get_string_meta( $ticket->ID, '_ticket_priority' ),
			'ticket_url'     => swh_get_secure_ticket_link( $ticket->ID ),
			'admin_url'      => swh_admin_ticket_url( $ticket->ID ),
			'autoclose_days' => $days,
			'message'        => '',
		);
		if ( $ticket_email && $data['ticket_url'] ) {
			swh_send_email( $ticket_email, 'swh_em_user_autoclose_sub', 'swh_em_user_autoclose_body', $data );
		}
	}
	delete_transient( $lock_key );
}

/**
 * Processes the attachment retention cron event: deletes files older than the threshold.
 *
 * @see swh_process_retention_attachments()
 */
add_action( 'swh_retention_attachments_event', 'swh_process_retention_attachments' );
/**
 * Purges attachments from tickets and replies older than the retention threshold.
 *
 * Processes 1 ticket and 1 reply batch per invocation. Uses a transient lock.
 * Records each clean-up in an internal note and never changes a reply.
 *
 * @return void
 */
function swh_process_retention_attachments() {
	$days = swh_get_int_option( 'swh_retention_attachments_days', 0 );
	if ( $days <= 0 ) {
		return;
	}
	$lock_key = 'swh_lock_retention_att';
	if ( get_transient( $lock_key ) ) {
		return;
	}
	set_transient( $lock_key, 1, 5 * MINUTE_IN_SECONDS );
	$threshold_date = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
	try {
		// Every status: files of a trashed ticket are personal data too.
		$query = array(
			'modified_before' => $threshold_date,
			'meta_keys'       => array( '_ticket_attachments', '_ticket_attachment_url', '_ticket_attachment_id' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'not_parked'      => time(),
			'limit'           => 1,
		);
		// A ticket or reply whose file cannot be deleted is parked for a day (see swh_park_retention_row()),
		// so the job goes on to the next one in the same run instead of waiting behind it.
		swh_clear_orphan_retention_markers();
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$ticket_ids = swh_find_ticket_ids_in_any_status( $query );
			if ( array() === $ticket_ids || swh_purge_ticket_attachments( $ticket_ids[0], $days ) ) {
				break;
			}
		}
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			if ( swh_purge_next_reply_attachments( $threshold_date, $days ) ) {
				break;
			}
		}
	} catch ( RuntimeException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job. The next run tries again.
		error_log( 'Simple WP Helpdesk: attachment retention stopped. ' . $e->getMessage() );
	} finally {
		delete_transient( $lock_key );
	}
}

/**
 * Deletes the files that were sent with a ticket, and leaves an internal note.
 *
 * @since 4.2.0
 * @param int $ticket_id Ticket post ID.
 * @param int $days      Retention period, for the note.
 * @return bool False when a file could not be deleted. The ticket then still lists it.
 * @throws RuntimeException When the database fails. The ticket then still lists its files.
 */
function swh_purge_ticket_attachments( int $ticket_id, int $days ): bool {
	if ( $ticket_id < 1 ) {
		return false;
	}
	global $wpdb;
	$except  = array( 'ticket' => $ticket_id );
	$damaged = false;
	// A cached copy of the meta may hide a key that the database has. Decide from the database.
	wp_cache_delete( $ticket_id, 'post_meta' );
	$urls      = swh_query_file_urls( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_ticket_attachments', '_ticket_attachment_url')", $ticket_id ), $ticket_id, $damaged );
	$deleted   = true;
	$failed    = array();
	$legacy_id = swh_get_int_meta( $ticket_id, '_ticket_attachment_id' );
	// Mark the ticket before the first deletion. While the marker is there, the client token path
	// opens none of its files, so a list that cannot be cut later cannot expose a freed name.
	// A marker of 0 keeps the ticket selectable for this run (see swh_find_ticket_ids_in_any_status()).
	if ( ! swh_mark_retention_row( 'post', $ticket_id, 0 ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
		error_log( sprintf( 'Simple WP Helpdesk: attachment retention skipped ticket %d because it could not be marked; no file was deleted.', $ticket_id ) );
		return false;
	}
	foreach ( $urls as $i => $url ) {
		try {
			if ( ! swh_delete_ticket_file( $url, $except ) ) {
				$deleted  = false;
				$failed[] = $url;
			}
		} catch ( RuntimeException $e ) {
			// Earlier files may be gone already. Only this one and the rest are still listed, and the marker stays.
			swh_defer_retention_row( 'post', $ticket_id, swh_keep_only_failed_files( 'post', $ticket_id, array_merge( $failed, array_slice( $urls, $i ) ), $damaged ) );
			throw $e;
		}
	}
	if ( $legacy_id ) {
		try {
			$deleted = swh_delete_legacy_attachment( $legacy_id, $ticket_id, $except ) && $deleted;
		} catch ( RuntimeException $e ) {
			swh_defer_retention_row( 'post', $ticket_id, swh_keep_only_failed_files( 'post', $ticket_id, $failed, $damaged ) );
			throw $e;
		}
	}
	if ( ! $deleted ) {
		// Only the files that are still there stay listed. A name that was deleted is free again,
		// and another ticket's upload may take it; this ticket's token must not open that file.
		swh_park_retention_row( 'post', $ticket_id, 0, swh_keep_only_failed_files( 'post', $ticket_id, $failed, $damaged ) );
		return false;
	}
	// Clear exactly the keys this run processed. A ticket that only has the oldest
	// keys is cleaned up too, and none of them is selected again.
	$had_keys = false;
	foreach ( array( '_ticket_attachments', '_ticket_attachment_url', '_ticket_attachment_id' ) as $key ) {
		if ( ! metadata_exists( 'post', $ticket_id, $key ) ) {
			continue;
		}
		$had_keys = true;
		if ( ! delete_post_meta( $ticket_id, $key ) ) {
			return true; // The reference and the marker stay, so the next run tries again.
		}
	}
	// The marker goes only after the lists are cleared. If it stays, swh_clear_orphan_retention_markers() removes it later.
	if ( ! delete_post_meta( $ticket_id, '_swh_retention_retry_after' ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
		error_log( sprintf( 'Simple WP Helpdesk: the retention marker of ticket %d could not be removed; a later run tries again.', $ticket_id ) );
	}
	if ( ! $had_keys ) {
		return true;
	}
	if ( $damaged ) {
		swh_record_damaged_attachment_list( $ticket_id, false );
		swh_add_retention_note( $ticket_id, swh_damaged_list_note() );
	} elseif ( $urls || $legacy_id ) {
		/* translators: %d: number of days for retention */
		swh_add_retention_note( $ticket_id, sprintf( __( 'Original ticket attachments automatically purged (older than %d days).', 'simple-wp-helpdesk' ), $days ) );
	}
	return true;
}

/**
 * Removes retention markers from rows that have no attachment key left.
 *
 * A marker is deleted after the lists are cleared. If that delete failed, the row keeps a marker
 * that the purge queries never select again (they need an attachment key), and the client path
 * would hide the files of later replies. A marker that is due and has nothing left to protect goes.
 *
 * @since 4.2.1
 * @return void
 * @throws RuntimeException When a query fails.
 */
function swh_clear_orphan_retention_markers(): void {
	global $wpdb;
	$now = time();
	// The transient only gates work (where the last run stopped); it is not a lock. A row whose
	// delete keeps failing is passed in the same run and the next run starts after it, so ten such
	// rows cannot keep every later orphan from being cleared.
	$cursor = get_transient( 'swh_orphan_marker_cursor' );
	$cursor = is_array( $cursor ) ? $cursor : array();
	$next   = array();
	$tables = array(
		'post'    => array(
			'm'    => $wpdb->postmeta,
			'id'   => 'post_id',
			'keys' => "'_ticket_attachments', '_ticket_attachment_url', '_ticket_attachment_id'",
		),
		'comment' => array(
			'm'    => $wpdb->commentmeta,
			'id'   => 'comment_id',
			'keys' => "'_attachments', '_attachment_url'",
		),
	);
	foreach ( $tables as $type => $t ) {
		$after = isset( $cursor[ $type ] ) && is_numeric( $cursor[ $type ] ) ? (int) $cursor[ $type ] : 0;
		$rows  = swh_deletion_query( (string) $wpdb->prepare( "SELECT r.meta_id FROM {$t['m']} r WHERE r.meta_key = '_swh_retention_retry_after' AND r.meta_id > %d AND r.meta_value + 0 <= %d AND NOT EXISTS ( SELECT 1 FROM {$t['m']} k WHERE k.{$t['id']} = r.{$t['id']} AND k.meta_key IN ( {$t['keys']} ) ) ORDER BY r.meta_id ASC LIMIT 10", $after, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $rows as $meta_id ) {
			foreach ( swh_deletion_query( (string) $wpdb->prepare( "SELECT {$t['id']} FROM {$t['m']} WHERE meta_id = %d", (int) $meta_id ) ) as $owner ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( (int) $owner < 1 ) {
					continue;
				}
				$ok = 'post' === $type ? delete_post_meta( (int) $owner, '_swh_retention_retry_after' ) : delete_comment_meta( (int) $owner, '_swh_retention_retry_after' );
				if ( ! $ok ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
					error_log( sprintf( 'Simple WP Helpdesk: the retention marker of %s %d could not be removed; a later run tries again.', 'post' === $type ? 'ticket' : 'reply', (int) $owner ) );
				}
			}
		}
		// A full batch may have more behind it: the next run starts after the last row seen.
		if ( 10 === count( $rows ) ) {
			$next[ $type ] = (int) $rows[9];
		}
	}
	if ( array() === $next ) {
		delete_transient( 'swh_orphan_marker_cursor' );
	} else {
		set_transient( 'swh_orphan_marker_cursor', $next, DAY_IN_SECONDS );
	}
}

/**
 * Returns the note for an attachment list that could not be read.
 *
 * @since 4.2.0
 * @return string
 */
function swh_damaged_list_note(): string {
	return __( 'An attachment list of this ticket was damaged and has been removed. Its files may remain in the uploads folder. An administrator should check it.', 'simple-wp-helpdesk' );
}

/**
 * Deletes the files of one reply that is older than the limit, and leaves an internal
 * note. The text of the reply stays exactly as it was written.
 *
 * @since 4.2.0
 * @param string $threshold_date UTC time as `Y-m-d H:i:s`.
 * @param int    $days           Retention period, for the note.
 * @return bool False when a file could not be deleted. The reply then still lists it.
 * @throws RuntimeException When the database fails. The reply then still lists its files.
 */
function swh_purge_next_reply_attachments( string $threshold_date, int $days ): bool {
	global $wpdb;
	// Direct SQL, like the ticket query: every status, and the date in UTC.
	$comment_ids = swh_deletion_query(
		"SELECT c.comment_ID FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID WHERE p.post_type = 'helpdesk_ticket' AND c.comment_type = 'helpdesk_reply' AND m.meta_key IN ( '_attachments', '_attachment_url' ) AND NOT EXISTS ( SELECT 1 FROM {$wpdb->commentmeta} r WHERE r.comment_id = c.comment_ID AND r.meta_key = '_swh_retention_retry_after' AND r.meta_value + 0 > " . time() . ' ) AND '
		. swh_older_than_sql( 'c.comment_date', $threshold_date ) . ' ORDER BY c.comment_ID ASC LIMIT 1'
	);
	foreach ( $comment_ids as $id ) {
		$comment_id = (int) $id;
		if ( $comment_id < 1 ) {
			continue;
		}
		$comment   = get_comment( $comment_id );
		$ticket_id = $comment instanceof WP_Comment ? (int) $comment->comment_post_ID : 0;
		$damaged   = false;
		$urls      = swh_query_file_urls( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->commentmeta} WHERE comment_id = %d AND meta_key IN ( '_attachments', '_attachment_url' )", $comment_id ), $ticket_id, $damaged );
		$deleted   = true;
		$failed    = array();
		// Mark the reply before the first deletion; see swh_purge_ticket_attachments().
		if ( ! swh_mark_retention_row( 'comment', $comment_id, 0 ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
			error_log( sprintf( 'Simple WP Helpdesk: attachment retention skipped reply %d (ticket %d) because it could not be marked; no file was deleted.', $comment_id, $ticket_id ) );
			return false;
		}
		foreach ( $urls as $i => $url ) {
			try {
				if ( ! swh_delete_ticket_file( $url, array( 'reply' => $comment_id ) ) ) {
					$deleted  = false;
					$failed[] = $url;
				}
			} catch ( RuntimeException $e ) {
				// Earlier files may be gone already. Only this one and the rest are still listed.
				swh_defer_retention_row( 'comment', $comment_id, swh_keep_only_failed_files( 'comment', $comment_id, array_merge( $failed, array_slice( $urls, $i ) ), $damaged ), $ticket_id );
				throw $e;
			}
		}
		if ( ! $deleted ) {
			// The reply keeps only the files that are still there, so a later run tries again
			// and a freed name cannot be opened through this reply.
			swh_park_retention_row( 'comment', $comment_id, $ticket_id, swh_keep_only_failed_files( 'comment', $comment_id, $failed, $damaged ) );
			return false;
		}
		// Clear exactly the keys that were read; a reply with only the oldest key is not picked again.
		// A cached copy of the meta may hide a key that the database has, so drop it first.
		wp_cache_delete( $comment_id, 'comment_meta' );
		$cleared = true;
		foreach ( array( '_attachments', '_attachment_url' ) as $key ) {
			if ( metadata_exists( 'comment', $comment_id, $key ) && ! delete_comment_meta( $comment_id, $key ) ) {
				$cleared = false;
			}
		}
		if ( ! $cleared ) {
			continue; // The marker stays, so the next run tries again.
		}
		// The marker goes only after the lists are cleared. If it stays, swh_clear_orphan_retention_markers() removes it later.
		if ( ! delete_comment_meta( $comment_id, '_swh_retention_retry_after' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
			error_log( sprintf( 'Simple WP Helpdesk: the retention marker of reply %d (ticket %d) could not be removed; a later run tries again.', $comment_id, $ticket_id ) );
		}
		if ( ! $comment instanceof WP_Comment ) {
			continue;
		}
		if ( $damaged ) {
			swh_record_damaged_attachment_list( $ticket_id, false );
			swh_add_retention_note( $ticket_id, swh_damaged_list_note() );
		} elseif ( $urls ) {
			/* translators: 1: date and time of the reply, 2: number of days for retention */
			swh_add_retention_note( $ticket_id, sprintf( __( 'Attachments of the reply from %1$s automatically purged (older than %2$d days).', 'simple-wp-helpdesk' ), swh_format_comment_date( $comment ), $days ) );
		}
	}
	return true;
}

/**
 * Cuts the stored file lists of a ticket or reply down to the files that could not be deleted.
 *
 * Each readable list keeps only those URLs, and so does the original-name map. A damaged
 * value is never rewritten: it may still name files. When a write fails, the old list
 * stays and the failure is logged by ID.
 *
 * @since 4.2.1
 * @param string   $type    `post` (a ticket) or `comment` (a reply).
 * @param int      $id      Ticket or reply ID.
 * @param string[] $failed  URLs of the files that are still on disk.
 * @param bool     $damaged True when a stored value could not be read; the name map is then left as it is.
 * @return bool False when a list could not be written.
 */
function swh_keep_only_failed_files( string $type, int $id, array $failed, bool $damaged = false ): bool {
	if ( $id < 1 ) {
		return false;
	}
	$post = 'post' === $type;
	$keys = $post
		? array(
			'list'  => '_ticket_attachments',
			'url'   => '_ticket_attachment_url',
			'names' => '_swh_attachment_orignames',
		)
		: array(
			'list'  => '_attachments',
			'url'   => '_attachment_url',
			'names' => '_swh_reply_orignames',
		);
	$ok   = true;
	$get  = static fn( string $key ) => $post ? get_post_meta( $id, $key, true ) : get_comment_meta( $id, $key, true );
	// Meta values are unslashed on write: slash first so a backslash in a kept name survives.
	$put  = static fn( string $key, $value ): bool => $post ? false !== update_post_meta( $id, $key, wp_slash( $value ) ) : false !== update_comment_meta( $id, $key, wp_slash( $value ) );
	$drop = static fn( string $key ): bool => $post ? delete_post_meta( $id, $key ) : delete_comment_meta( $id, $key );

	$failed = array_values( array_unique( $failed ) );
	// A list: keep the failed URLs. A single-URL value: keep it only when it failed.
	$current = $get( $keys['list'] );
	if ( is_array( $current ) ) {
		$kept = array_values( array_intersect( array_filter( $current, 'is_string' ), $failed ) );
		if ( $kept !== $current ) {
			$ok = ( array() === $kept ? $drop( $keys['list'] ) : $put( $keys['list'], $kept ) );
		}
	}
	$single = $get( $keys['url'] );
	if ( is_string( $single ) && '' !== $single ) {
		$urls = swh_read_file_urls( $single );
		if ( null !== $urls && array() !== $urls && array() === array_intersect( $urls, $failed ) ) {
			$ok = $drop( $keys['url'] ) && $ok;
		}
	}
	$names = $get( $keys['names'] );
	if ( ! $damaged && is_array( $names ) ) {
		$kept = array_intersect_key( $names, array_flip( $failed ) );
		if ( $kept !== $names ) {
			$ok = ( array() === $kept ? $drop( $keys['names'] ) : $put( $keys['names'], $kept ) ) && $ok;
		}
	}
	if ( ! $ok ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
		error_log( sprintf( 'Simple WP Helpdesk: the file list of %s %d could not be cut down to the files left; it stays as it was.', $post ? 'ticket' : 'reply', $id ) );
	}
	return $ok;
}

/**
 * Parks a ticket or reply whose file could not be deleted, and logs its ID once.
 *
 * Attachment retention skips a parked row for a day, so one file that can never be
 * deleted does not stop the job for everyone else. The row keeps its references. The
 * marker is never removed here: when the list could not be cut or the day cannot be
 * stored, the marker written before the purge stays and keeps the files from clients.
 *
 * @since 4.2.1
 * @param string $type      `post` (a ticket) or `comment` (a reply).
 * @param int    $id        Ticket or reply ID.
 * @param int    $ticket_id Ticket ID, for the log. Defaults to `$id`.
 * @param bool   $trimmed   False when the file list could not be cut down to the files left (v4.2.2).
 * @return void
 */
function swh_park_retention_row( string $type, int $id, int $ticket_id = 0, bool $trimmed = true ): void {
	$what = 'post' === $type ? 'ticket' : 'reply';
	swh_defer_retention_row( $type, $id, $trimmed, $ticket_id );
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
	error_log( sprintf( 'Simple WP Helpdesk: a file of %s %d (ticket %d) could not be deleted; retention will try again in a day.', $what, $id, 0 === $ticket_id ? $id : $ticket_id ) );
}

/**
 * Sets the retention marker of a row one day ahead and logs by ID when that fails.
 *
 * A failed trim or a failed write never removes the marker: the value written before the
 * purge (0) stays, so the row stays selectable and its files stay hidden from clients.
 * A failed trim is logged once, by swh_keep_only_failed_files(); this function logs only a failed write.
 *
 * @since 4.2.2
 * @param string $type      `post` (a ticket) or `comment` (a reply).
 * @param int    $id        Ticket or reply ID.
 * @param bool   $trimmed   False when the file list could not be cut down to the files left.
 * @param int    $ticket_id Ticket ID, for the log. Defaults to `$id`.
 * @return void
 */
function swh_defer_retention_row( string $type, int $id, bool $trimmed, int $ticket_id = 0 ): void {
	$what = 'post' === $type ? 'ticket' : 'reply';
	// A failed trim was logged by swh_keep_only_failed_files(); only the retry-time write is logged here.
	if ( ! swh_mark_retention_row( $type, $id, time() + DAY_IN_SECONDS ) ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
		error_log( sprintf( 'Simple WP Helpdesk: the retry time of %1$s %2$d (ticket %3$d) could not be stored; it is tried again on the next run.%4$s', $what, $id, 0 === $ticket_id ? $id : $ticket_id, $trimmed ? '' : ' Its file list is not cut either, so its files stay hidden from clients.' ) );
	}
}

/**
 * Writes the retention marker of a ticket or reply and checks that it holds the value.
 *
 * The marker (`_swh_retention_retry_after`) means "purge in progress or parked". A value in
 * the future keeps the row out of the selection queries until then; 0 keeps it selectable.
 * While it exists, the client token path opens none of the row's files.
 *
 * @since 4.2.1
 * @param string $type  `post` (a ticket) or `comment` (a reply).
 * @param int    $id    Ticket or reply ID.
 * @param int    $value Unix time, or 0.
 * @return bool False when the marker could not be stored.
 */
function swh_mark_retention_row( string $type, int $id, int $value ): bool {
	$written = 'post' === $type
		? update_post_meta( $id, '_swh_retention_retry_after', $value )
		: update_comment_meta( $id, '_swh_retention_retry_after', $value );
	if ( false !== $written ) {
		return true;
	}
	// WordPress also answers false when the value is already stored.
	$stored = 'post' === $type
		? get_post_meta( $id, '_swh_retention_retry_after', true )
		: get_comment_meta( $id, '_swh_retention_retry_after', true );
	return is_scalar( $stored ) && '' !== (string) $stored && (int) $stored === $value;
}

/**
 * Adds an internal "System Maintenance" note about an automatic clean-up.
 *
 * The note is marked with `_swh_retention_note`, because it is not activity: it must
 * not postpone the deletion of the ticket.
 *
 * @since 4.2.0
 * @param int    $ticket_id Ticket post ID.
 * @param string $text      Note text.
 * @return void
 */
function swh_add_retention_note( int $ticket_id, string $text ): void {
	// A note longer than a comment can hold is cut (never splitting a character) rather than lost.
	$text       = swh_utf8_cut( $text, SWH_REPLY_MAX_BYTES );
	$comment_id = wp_insert_comment(
		array(
			'comment_post_ID'  => $ticket_id,
			'comment_author'   => __( 'System Maintenance', 'simple-wp-helpdesk' ),
			'comment_content'  => $text,
			'comment_approved' => 1,
			'comment_type'     => 'helpdesk_reply',
		)
	);
	if ( ! $comment_id ) {
		return;
	}
	if ( ! swh_store_internal_note_flag( (int) $comment_id ) ) {
		return;
	}
	if ( false === update_comment_meta( $comment_id, '_swh_retention_note', '1' ) ) {
		// Without its marker the note would count as activity and postpone deletion.
		wp_delete_comment( (int) $comment_id, true );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
		error_log( sprintf( 'Simple WP Helpdesk: the maintenance note %d on ticket %d could not be marked and was removed.', (int) $comment_id, $ticket_id ) );
		return;
	}
	swh_fire_ticket_replied( $ticket_id, $comment_id, 0 );
}

/**
 * Processes the ticket retention cron event: permanently deletes old tickets and their files.
 *
 * @see swh_process_retention_tickets()
 */
add_action( 'swh_retention_tickets_event', 'swh_process_retention_tickets' );
/**
 * Permanently deletes tickets (and their files) that were not changed and got no reply
 * within the retention period.
 *
 * Processes 1 ticket per invocation. Uses a transient lock to prevent concurrent runs.
 *
 * @return void
 */
function swh_process_retention_tickets() {
	$days = swh_get_int_option( 'swh_retention_tickets_days', 0 );
	if ( $days <= 0 ) {
		return;
	}
	$lock_key = 'swh_lock_retention_tkt';
	if ( get_transient( $lock_key ) ) {
		return;
	}
	set_transient( $lock_key, 1, 5 * MINUTE_IN_SECONDS );
	$threshold_date = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
	try {
		// Every status, so that a ticket in the Trash does not outlive the retention period.
		$ticket_ids = swh_find_ticket_ids_in_any_status(
			array(
				'modified_before' => $threshold_date,
				'no_reply_since'  => $threshold_date,
				'limit'           => 1,
			)
		);
		foreach ( $ticket_ids as $ticket_id ) {
			// A reply can arrive between the first query and the deletion. Ask again, with the same conditions.
			$still_old = static fn(): bool => in_array(
				$ticket_id,
				swh_find_ticket_ids_in_any_status(
					array(
						'modified_before' => $threshold_date,
						'no_reply_since'  => $threshold_date,
						'id'              => $ticket_id,
					)
				),
				true
			);
			if ( ! swh_delete_ticket_and_files( $ticket_id, $still_old ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job.
				error_log( sprintf( 'Simple WP Helpdesk: a file of deleted ticket %d could not be deleted or read. Check the uploads folder.', $ticket_id ) );
			}
		}
	} catch ( RuntimeException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; nobody watches a cron job. The next run tries again.
		error_log( 'Simple WP Helpdesk: ticket retention stopped. ' . $e->getMessage() );
	} finally {
		delete_transient( $lock_key );
	}
}

/**
 * Processes the SLA check cron event: detects breach/warn thresholds and sends digest alerts.
 *
 * @see swh_process_sla_check()
 */
add_action( 'swh_sla_check_event', 'swh_process_sla_check' );
/**
 * Finds open tickets older than a UTC time, oldest first, for one SLA pass.
 *
 * With `$unlabelled_only` the tickets must have no SLA level yet (the warning pass).
 * Without it, only tickets already at 'breach' are left out (the breach pass). Each pass
 * has its own query, so tickets that are already warned never fill the warning batch and
 * warned tickets stay reachable for the breach pass.
 *
 * @since 4.2.1
 * @param int  $before_ts       Unix time; only tickets created before it are returned.
 * @param bool $unlabelled_only True to return only tickets with no `_ticket_sla_status`.
 * @param int  $limit           Maximum number of tickets.
 * @return \WP_Post[]
 */
function swh_sla_find_tickets( int $before_ts, bool $unlabelled_only, int $limit = 20 ): array {
	$open_statuses = array( 'Open', 'In Progress', 'Pending' );
	/**
	 * Filters the ticket statuses considered "open" for SLA purposes.
	 *
	 * @since 3.0.0
	 * @param string[] $open_statuses Array of status strings.
	 */
	$open_statuses = apply_filters( 'swh_sla_open_statuses', $open_statuses );

	if ( $unlabelled_only ) {
		$level_clause = array(
			'key'     => '_ticket_sla_status',
			'compare' => 'NOT EXISTS',
		);
	} else {
		$level_clause = array(
			'relation' => 'OR',
			array(
				'key'     => '_ticket_sla_status',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => '_ticket_sla_status',
				'value'   => array( 'breach' ),
				'compare' => 'NOT IN',
			),
		);
	}

	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	$tickets = get_posts(
		array(
			'post_type'      => 'helpdesk_ticket',
			'posts_per_page' => $limit,
			// Oldest first: the tickets closest to (or past) the limit come first.
			'orderby'        => 'date',
			'order'          => 'ASC',
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'     => '_ticket_status',
					'value'   => $open_statuses,
					'compare' => 'IN',
				),
				$level_clause,
			),
			'date_query'     => array(
				array(
					// The limits are UTC times; `post_date` is site time and east of UTC
					// it runs ahead, so a breach would be found hours late.
					'column' => 'post_date_gmt',
					'before' => gmdate( 'Y-m-d H:i:s', $before_ts ),
				),
			),
		)
	);
	// get_posts() returns WP_Post[] here (no `fields` argument).
	return $tickets;
}

/**
 * Checks open tickets against SLA warn and breach thresholds.
 *
 * Updates `_ticket_sla_status` to 'warn' or 'breach' on first detection.
 * Sends a digest email on first breach detection.
 * Uses a transient lock to prevent concurrent runs.
 *
 * Two passes, each with its own query (see swh_sla_find_tickets()), up to 20 tickets each:
 * 1. Breach (when breach hours > 0): open tickets older than the breach time that are not
 *    yet at 'breach', whatever their level. Warned tickets are included, so they reach breach.
 * 2. Warning (when warn hours > 0 and earlier than breach, or breach is off): open tickets
 *    older than the warn time with no level yet. Warned tickets cannot fill this batch.
 * When warn hours are not earlier than breach hours the warning pass is skipped; the
 * settings screen tells the admin. Oldest tickets come first, dates are compared in UTC,
 * and busy sites catch up over the following hourly runs.
 *
 * @since 3.0.0
 * @return void
 */
function swh_process_sla_check() {
	$warn_hours   = swh_get_int_option( 'swh_sla_warn_hours', 4 );
	$breach_hours = swh_get_int_option( 'swh_sla_breach_hours', 8 );
	if ( $warn_hours <= 0 && $breach_hours <= 0 ) {
		return;
	}
	$lock_key = 'swh_lock_sla';
	if ( get_transient( $lock_key ) ) {
		return;
	}
	set_transient( $lock_key, 1, 5 * MINUTE_IN_SECONDS );

	$now            = time();
	$breach_time    = $breach_hours > 0 ? $now - ( $breach_hours * HOUR_IN_SECONDS ) : 0;
	$warn_time      = $warn_hours > 0 ? $now - ( $warn_hours * HOUR_IN_SECONDS ) : 0;
	$breach_count   = 0;
	$newly_breached = array();

	// Pass 1: breaches. Runs first, so a ticket that just breached is no longer unlabelled for pass 2.
	if ( $breach_time > 0 ) {
		$breach_tickets = swh_sla_find_tickets( $breach_time, false );
		if ( ! empty( $breach_tickets ) ) {
			update_meta_cache( 'post', wp_list_pluck( $breach_tickets, 'ID' ) );
		}
		foreach ( $breach_tickets as $ticket ) {
			// Already announced: never again, even if the query returned it.
			if ( 'breach' === swh_get_string_meta( $ticket->ID, '_ticket_sla_status' ) ) {
				continue;
			}
			// A breach that cannot be stored is not announced; the next run tries again.
			if ( false === update_post_meta( $ticket->ID, '_ticket_sla_status', 'breach' ) ) {
				error_log( sprintf( 'Simple WP Helpdesk: SLA level of ticket %d could not be stored.', (int) $ticket->ID ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				continue;
			}
			$post_date_ts     = strtotime( $ticket->post_date_gmt );
			$newly_breached[] = $ticket;
			++$breach_count;
			$minutes_over = (int) floor( ( $breach_time - $post_date_ts ) / MINUTE_IN_SECONDS );
			/**
			 * Fires the first time a ticket transitions to SLA breach state.
			 *
			 * @since 3.7.0
			 * @param int $ticket_id    Ticket post ID.
			 * @param int $minutes_over How many minutes the ticket has been overdue.
			 */
			do_action( 'swh_sla_breached', (int) $ticket->ID, $minutes_over );
		}
	}

	// Pass 2: warnings, only when the warning time is earlier than the breach time.
	if ( $warn_time > 0 && ( 0 === $breach_time || $warn_time > $breach_time ) ) {
		foreach ( swh_sla_find_tickets( $warn_time, true ) as $ticket ) {
			update_post_meta( $ticket->ID, '_ticket_sla_status', 'warn' );
		}
	}

	if ( ! empty( $newly_breached ) ) {
		$notify_email = swh_get_string_option( 'swh_sla_notify_email' );
		if ( ! $notify_email ) {
			$notify_email = swh_get_admin_email();
		}
		if ( is_email( $notify_email ) ) {
			$sla_lines = array();
			foreach ( $newly_breached as $breached_ticket ) {
				$uid         = swh_get_string_meta( $breached_ticket->ID, '_ticket_uid' );
				$title       = $breached_ticket->post_title;
				$url         = swh_admin_ticket_url( $breached_ticket->ID );
				$sla_lines[] = ( $uid ? $uid . ': ' : '' ) . $title . ' — ' . $url;
			}
			$data = array(
				'sla_count' => $breach_count,
				'sla_list'  => implode( "\n", $sla_lines ),
			);
			swh_send_email( $notify_email, 'swh_em_admin_sla_breach_sub', 'swh_em_admin_sla_breach_body', $data );
		}
	}

	delete_transient( $lock_key );
}

// ==============================================================================
// FIRST SEEDING OF TICKET VERSIONS (4.2.3, #630)
// ==============================================================================

/**
 * Seeds `_swh_version` = 1 on up to $batch helpdesk tickets that have no row.
 *
 * Only tickets without a row get one, so a second run changes nothing. A ticket seeded at the
 * same moment by a claim can end up with two rows: the next claim or bump reduces them to the
 * lowest (`TicketVersion::prepare_row()`).
 *
 * @since 4.2.3
 * @param int $batch Most rows to insert.
 * @return int|false Rows inserted, or false on a database error.
 */
function swh_seed_missing_versions( int $batch = 1000 ) {
	global $wpdb;
	// A plain read first, then a plain insert: an INSERT ... SELECT over postmeta would read the table inside a write (the shape that deadlocked in 4.2.2).
	$ids         = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s ) ORDER BY p.ID LIMIT %d",
			'helpdesk_ticket',
			'_swh_version',
			max( 1, $batch )
		)
	);
	$read_failed = swh_wpdb_failed();
	if ( $read_failed || ! is_array( $ids ) ) {
		swh_log_version_seeding_failure();
		return false;
	}
	if ( array() === $ids ) {
		return 0;
	}
	$values = array();
	foreach ( $ids as $id ) {
		$values[] = $wpdb->prepare( '(%d, %s, %s)', is_scalar( $id ) ? (int) $id : 0, '_swh_version', '1' );
	}
	$inserted = $wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Each row is prepared above.
	if ( false === $inserted || swh_wpdb_failed() ) {
		swh_log_version_seeding_failure();
		return false;
	}
	return count( $ids );
}

/** True when the last database statement left an error. */
function swh_wpdb_failed(): bool {
	global $wpdb;
	return '' !== (string) $wpdb->last_error;
}

/** Logs a failed ticket version backfill (no ticket data). */
function swh_log_version_seeding_failure(): void {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the cron event retries.
	error_log( 'Simple WP Helpdesk: seeding ticket versions failed with a database error.' );
}

/**
 * Cron callback: seeds one batch, then reschedules itself or finishes.
 *
 * A full batch (1000) or a database error schedules the next run 60 seconds later; a smaller
 * batch means no ticket is left without a row, and sets the flag.
 *
 * @since 4.2.3
 * @return void
 */
function swh_process_seed_missing_versions() {
	$count = swh_seed_missing_versions( 1000 );
	if ( false === $count || $count >= 1000 ) {
		if ( ! wp_next_scheduled( 'swh_seed_missing_versions' ) ) {
			wp_schedule_single_event( time() + 60, 'swh_seed_missing_versions' );
		}
		return;
	}
	update_option( 'swh_version_seeded_v1', '1' );
}
add_action( 'swh_seed_missing_versions', 'swh_process_seed_missing_versions' );
