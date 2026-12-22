<?php
/**
 * Ticket helpers: file proxy, upload handling, comment exclusion filters.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ==============================================================================
// TICKET HELPERS: File handling, uploads, comment exclusion filters.
// ==============================================================================

/**
 * Returns the name in the plugin's folder that a stored file URL stands for.
 *
 * The URL may have another host or scheme (the site moved). Anything outside
 * `swh-helpdesk/`, with a query string or with an extra path is no name.
 *
 * @since 4.2.0
 * @param string $url Stored file URL.
 * @return string File name, or '' when the URL is not a file of the plugin's folder.
 */
function swh_plugin_file_name( string $url ): string {
	if ( 1 !== preg_match( '#^swh-helpdesk/([^/]+)$#', swh_upload_url_to_relative_path( $url, (string) wp_get_upload_dir()['baseurl'] ), $match ) ) {
		return '';
	}
	return rawurldecode( $match[1] );
}

/**
 * Tells whether a real path is a file inside a real folder.
 *
 * Both paths come from realpath(). The check adds the directory separator to the folder, so a
 * sibling such as `swh-helpdesk-old/` is outside `swh-helpdesk/`. A path that failed realpath()
 * is passed as '' and is refused.
 *
 * @since 4.2.1
 * @param string $real_path Resolved path of the file.
 * @param string $real_dir  Resolved path of the folder.
 * @return bool True only for an existing file below the folder.
 */
function swh_file_is_inside( string $real_path, string $real_dir ): bool {
	if ( '' === $real_path || '' === $real_dir ) {
		return false;
	}
	return str_starts_with( $real_path, rtrim( $real_dir, '/\\' ) . DIRECTORY_SEPARATOR ) && is_file( $real_path );
}

/**
 * Lists the uploads folders that may hold the plugin's `swh-helpdesk/` folder, best first.
 *
 * The current uploads folder comes first. After the uploads folder was renamed, or the site
 * became multisite, older files can still be in the main site's folder, in
 * `wp-content/blogs.dir/<id>/files` or in `wp-content/uploads`. The list is built once per
 * request. Folders that do not exist are left out, and so are duplicates (compared by realpath).
 * Only decides WHERE an already authorised file lives; it never grants access.
 *
 * @since 4.2.3
 * @param bool $refresh True to build the list again (tests, or after the uploads folder moved).
 * @return string[] Real paths of the uploads folders.
 */
function swh_file_search_dirs( bool $refresh = false ): array {
	static $cache = null;
	static $for   = '';
	$base         = (string) wp_get_upload_dir()['basedir'];
	// Built once per request; built again only if the current uploads folder is another one now.
	if ( null !== $cache && ! $refresh && $for === $base ) {
		return $cache;
	}
	$dirs    = array( $base );
	$content = defined( 'WP_CONTENT_DIR' ) ? rtrim( (string) WP_CONTENT_DIR, '/\\' ) : '';
	$multi   = is_multisite();
	$subsite = $multi && ! is_main_site();
	if ( $multi && '' !== $content ) {
		$dirs[] = $content . '/blogs.dir/' . get_current_blog_id() . '/files';
	}
	// A subsite never looks in another site's folder: the access check only knows this site's
	// tickets, so a bare name such as `screenshot.png` could otherwise open or delete a file of
	// the main site. The main site's own folder is wp-content/uploads already.
	if ( ! $subsite && '' !== $content ) {
		$dirs[] = $content . '/uploads';
	}
	/**
	 * Filters the uploads folders searched for ticket files.
	 *
	 * Each folder must contain a `swh-helpdesk/` folder. A file is served only from inside that
	 * folder, whichever folder it is found in.
	 *
	 * @since 4.2.3
	 * @param string[] $dirs Uploads folders, the current one first.
	 */
	$dirs  = apply_filters( 'swh_file_search_dirs', $dirs );
	$found = array();
	foreach ( is_array( $dirs ) ? $dirs : array() as $dir ) {
		$real = is_string( $dir ) && '' !== $dir ? realpath( $dir ) : false;
		if ( false !== $real && ! in_array( $real, $found, true ) ) {
			$found[] = $real;
		}
	}
	$for   = $base;
	$cache = $found;
	return $cache;
}

/**
 * Finds where a ticket file lives on disk.
 *
 * Call only after the access decision (swh_ticket_has_file(), token, expiry) was made. The name
 * must be a bare file name. Folders are tried in the order of swh_file_search_dirs(); a later
 * folder is consulted only when the file does not exist in the earlier ones. A file that exists
 * but resolves outside its `swh-helpdesk/` folder (a link out of the tree) is refused, and the
 * search stops there.
 *
 * @since 4.2.3
 * @param string $name File name in `swh-helpdesk/`.
 * @return string Real path of the file, or '' when it is not found or not allowed.
 */
function swh_locate_plugin_file( string $name ): string {
	if ( '' === $name || '.' === $name || '..' === $name || basename( $name ) !== $name
		|| str_contains( $name, '/' ) || str_contains( $name, '\\' ) || str_contains( $name, chr( 0 ) ) ) {
		return '';
	}
	foreach ( swh_file_search_dirs() as $dir ) {
		$candidate = $dir . '/swh-helpdesk/' . $name;
		// Looked up on disk first: PHP's realpath cache can still hold a path that has moved away.
		if ( ! file_exists( $candidate ) && ! is_link( $candidate ) ) {
			continue; // Not in this folder: try the next.
		}
		$real = realpath( $candidate );
		return false !== $real && swh_file_is_inside( $real, (string) realpath( $dir . '/swh-helpdesk' ) ) ? $real : '';
	}
	return '';
}

/**
 * Lists the response headers for a served attachment, in the order they are sent.
 *
 * Cache-Control and nosniff come first. The file is private: a shared cache or the browser
 * must not keep it after the ticket access ends.
 *
 * @since 4.2.1
 * @param string $filename Clean file name for Content-Disposition.
 * @param string $mimetype Content type.
 * @param int    $size     File size in bytes.
 * @param string $original Optional. Original file name to offer to the browser instead of the stored one.
 * @return array<int, string> Header lines.
 */
function swh_file_response_headers( string $filename, string $mimetype, int $size, string $original = '' ): array {
	return array(
		'Cache-Control: no-store, private',
		'X-Content-Type-Options: nosniff',
		'Content-Type: ' . $mimetype,
		'Content-Disposition: ' . swh_content_disposition( 'inline', $filename, $original ),
		'Content-Length: ' . $size,
	);
}

/**
 * Builds a Content-Disposition value that offers the original file name.
 *
 * Control characters (CR, LF), quotes and semicolons are removed by the regex; slashes and
 * backslashes by str_replace(). A name with
 * non-ASCII characters gets an ASCII `filename` plus an RFC 5987 `filename*`. Falls back to the
 * stored name when there is no original name.
 *
 * @since 4.2.2
 * @param string $disposition `inline` or `attachment`.
 * @param string $stored      Stored file name.
 * @param string $original    Original file name, or an empty string.
 * @return string Header value, without the header name.
 */
function swh_content_disposition( string $disposition, string $stored, string $original = '' ): string {
	$clean = static function ( string $name ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F"\\;]/', '', $name ) );
	};
	$name  = $clean( $original );
	if ( '' === $name ) {
		$name = $clean( $stored );
	}
	$name  = str_replace( array( '/', '\\' ), '', $name );
	$ascii = (string) preg_replace( '/[^\x20-\x7E]/u', '_', $name );
	$value = $disposition . '; filename="' . $ascii . '"';
	if ( $ascii !== $name ) {
		$value .= "; filename*=UTF-8''" . rawurlencode( $name );
	}
	return $value;
}

/**
 * Finds the original name of a stored file in one ticket's own name maps (its list and its replies').
 *
 * A key matches only when it is the same file in the plugin's folder (swh_plugin_file_name()),
 * not just a file with the same last part: the served file always lives in `swh-helpdesk/`, so a
 * media-library file of an internal note with the same base name never matches. For a client the
 * replies marked as internal notes are skipped as well, so their labels are never offered.
 *
 * @since 4.2.2
 * @param int    $ticket_id        Ticket post ID.
 * @param string $stored           Stored file name (the file in `swh-helpdesk/`).
 * @param bool   $include_internal True for staff; false skips internal notes.
 * @return string The original name, or an empty string when none is recorded.
 */
function swh_original_file_name_in( int $ticket_id, string $stored, bool $include_internal ): string {
	$maps     = array( get_post_meta( $ticket_id, '_swh_attachment_orignames', true ) );
	$comments = get_comments(
		array(
			'post_id'  => $ticket_id,
			'type'     => 'helpdesk_reply',
			'status'   => 'all',
			'fields'   => 'ids',
			'meta_key' => '_swh_reply_orignames', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Narrow lookup of one ticket's replies.
		)
	);
	foreach ( is_array( $comments ) ? $comments : array() as $comment_id ) {
		$comment_id = $comment_id instanceof WP_Comment ? (int) $comment_id->comment_ID : absint( $comment_id );
		if ( ! $include_internal && swh_is_internal_note_flag( get_comment_meta( $comment_id, '_is_internal_note', true ) ) ) {
			continue;
		}
		$maps[] = get_comment_meta( $comment_id, '_swh_reply_orignames', true );
	}
	foreach ( $maps as $map ) {
		if ( ! is_array( $map ) ) {
			continue;
		}
		foreach ( $map as $url => $name ) {
			if ( is_string( $url ) && is_string( $name ) && '' !== $name && swh_plugin_file_name( $url ) === $stored ) {
				return $name;
			}
		}
	}
	return '';
}

/**
 * Finds the original name of a stored file for a ticket.
 *
 * Looks in the ticket's own name maps first. A merged source ticket no longer holds the maps (the
 * merge moved them), so when nothing is found and the ticket has a merge grant for this very file,
 * the tickets it was merged into (the chain, at most 25) are searched the same way, with the same
 * internal-note rule. This only chooses the label: access was decided before, by swh_serve_file(),
 * and nothing here grants or widens it.
 *
 * @since 4.2.2
 * @param int    $ticket_id        Ticket post ID.
 * @param string $stored           Stored file name (the file in `swh-helpdesk/`).
 * @param bool   $include_internal True for staff; false skips internal notes.
 * @return string The original name, or an empty string when none is recorded.
 */
function swh_original_file_name( int $ticket_id, string $stored, bool $include_internal = false ): string {
	$name = swh_original_file_name_in( $ticket_id, $stored, $include_internal );
	if ( '' !== $name ) {
		return $name;
	}
	// Only the grant list is read, not swh_merged_grant_holds(): access is already decided.
	$grants = get_post_meta( $ticket_id, '_swh_merged_files', true );
	$named  = false;
	foreach ( is_array( $grants ) ? $grants : array() as $grant ) {
		if ( is_array( $grant ) && ( $grant['name'] ?? null ) === $stored ) {
			$named = true;
			break;
		}
	}
	if ( ! $named ) {
		return '';
	}
	foreach ( swh_merge_chain( $ticket_id ) ?? array() as $target_id ) {
		$name = swh_original_file_name_in( $target_id, $stored, $include_internal );
		if ( '' !== $name ) {
			return $name;
		}
	}
	return '';
}

/**
 * Turns stored upload URLs into proxy URLs and a proxy URL => original name map for emails.
 *
 * @since 4.2.2
 * @param string[]             $urls      Stored file URLs.
 * @param int                  $ticket_id Ticket post ID.
 * @param array<string,string> $names     Stored URL => original name map.
 * @return array{0: string[], 1: array<string,string>} Proxy URLs, and the label map for swh_send_email().
 */
function swh_proxy_attachments( array $urls, int $ticket_id, array $names ): array {
	$proxy_urls  = array();
	$proxy_names = array();
	foreach ( $urls as $url ) {
		$proxy        = swh_get_file_proxy_url( $url, $ticket_id );
		$proxy_urls[] = $proxy;
		if ( ! empty( $names[ $url ] ) && is_string( $names[ $url ] ) ) {
			$proxy_names[ $proxy ] = $names[ $url ];
		}
	}
	return array( $proxy_urls, $proxy_names );
}

/**
 * Fingerprint of a file in the plugin's folder: SHA-1 of its content.
 *
 * @since 4.2.0
 * @param string $name File name in `swh-helpdesk/`.
 * @return string Hex digest, or '' when there is no such readable file.
 */
function swh_file_fingerprint( string $name ): string {
	$path = swh_locate_plugin_file( $name ); // Also refuses a name that is not a bare file name.
	if ( '' === $path ) {
		return '';
	}
	$hash = sha1_file( $path );
	return false === $hash ? '' : $hash;
}

/**
 * Builds the grant that lets a merged source ticket's old link open one moved file.
 *
 * @since 4.2.0
 * @param string $url        Stored file URL.
 * @param int    $comment_id Reply the file belongs to, 0 for the ticket's own list.
 * @return array{name: string, sha1: string, comment: int}|null Null when the file cannot be fingerprinted.
 */
function swh_make_file_grant( string $url, int $comment_id ): ?array {
	$name = swh_plugin_file_name( $url );
	$sha1 = swh_file_fingerprint( $name );
	if ( '' === $sha1 ) {
		return null;
	}
	return array(
		'name'    => $name,
		'sha1'    => $sha1,
		'comment' => $comment_id,
	);
}

/**
 * Tells whether a list of stored file URLs names a file.
 *
 * @since 4.2.0
 * @param string[] $urls Stored URLs.
 * @param string   $name File name in `swh-helpdesk/`, as requested.
 * @return bool
 */
function swh_file_urls_name( array $urls, string $name ): bool {
	foreach ( $urls as $url ) {
		if ( swh_plugin_file_name( $url ) === $name ) {
			return true;
		}
	}
	return false;
}

/**
 * SQL condition for replies that clients can see.
 *
 * The rule of the portal's conversation list (swh_portal_render_thread()): its
 * `get_comments()` call uses the default status "all", which is approved and
 * waiting-for-approval replies, so Trash and spam are left out; and notes marked
 * internal are skipped. Here the internal flag is stricter than the portal: any
 * value except '' and '0' counts as internal.
 *
 * @since 4.2.0
 * @param string $comment_alias Alias of the comments table in the query.
 * @return string Condition, to be joined with AND.
 */
function swh_client_visible_reply_sql( string $comment_alias = 'c' ): string {
	global $wpdb;
	$c = $comment_alias;
	return "{$c}.comment_type = 'helpdesk_reply' AND {$c}.comment_approved IN ('0', '1') AND NOT EXISTS ( SELECT 1 FROM {$wpdb->commentmeta} i WHERE i.comment_id = {$c}.comment_ID AND i.meta_key = '_is_internal_note' AND i.meta_value NOT IN ('', '0') )";
}

/**
 * The tickets a merged ticket went into, and the ones they went into.
 *
 * @since 4.2.0
 * @param int $source_id Ticket post ID.
 * @return int[]|null Every ticket reached, the source excluded; null when a link is
 *                    broken (a ticket was deleted, is not a ticket, or the chain is
 *                    too long), so that nothing may be granted through it.
 */
function swh_merge_chain( int $source_id ): ?array {
	$seen  = array( $source_id => true );
	$queue = array( $source_id );
	while ( $queue ) {
		$id      = array_shift( $queue );
		$targets = get_post_meta( $id, '_swh_merged_into', true );
		foreach ( is_array( $targets ) ? $targets : array() as $target ) {
			$target = is_scalar( $target ) ? (int) $target : 0;
			if ( $target <= 0 || isset( $seen[ $target ] ) ) {
				continue; // A loop ends here.
			}
			$post = get_post( $target );
			if ( ! $post || 'helpdesk_ticket' !== $post->post_type || count( $seen ) > 25 ) {
				return null;
			}
			$seen[ $target ] = true;
			$queue[]         = $target;
		}
	}
	unset( $seen[ $source_id ] );
	return array_keys( $seen );
}

/**
 * Tells whether a merged source ticket's grant for a file still holds.
 *
 * All of these must be true: the grant exists; the file is unchanged since the merge
 * (same fingerprint, so a new upload under the same name does not match); every ticket
 * of the chain still exists; and a ticket of the chain still lists the file publicly,
 * through the very reply the grant names, or through its own list for a ticket-level file.
 *
 * @since 4.2.0
 * @param int    $ticket_id Source ticket post ID.
 * @param string $name      File name in `swh-helpdesk/`.
 * @param bool   $staff     True for a technician who may open the ticket's files: rows that retention marked
 *                          are then not skipped (the grant and the fingerprint still have to hold).
 * @return bool
 * @throws RuntimeException When a query fails.
 */
function swh_merged_grant_holds( int $ticket_id, string $name, bool $staff = false ): bool {
	global $wpdb;
	$grants = get_post_meta( $ticket_id, '_swh_merged_files', true );
	if ( ! is_array( $grants ) ) {
		return false;
	}
	$fingerprint = '';
	$chain       = null;
	foreach ( $grants as $grant ) {
		if ( ! is_array( $grant ) || ( $grant['name'] ?? null ) !== $name || ! is_string( $grant['sha1'] ?? null ) || '' === $grant['sha1'] ) {
			continue;
		}
		$fingerprint = '' === $fingerprint ? swh_file_fingerprint( $name ) : $fingerprint;
		if ( '' === $fingerprint || ! hash_equals( $grant['sha1'], $fingerprint ) ) {
			continue;
		}
		$chain = $chain ?? swh_merge_chain( $ticket_id );
		if ( null === $chain || array() === $chain ) {
			return false;
		}
		$ids     = implode( ',', array_map( 'intval', $chain ) );
		$damaged = false;
		$comment = is_scalar( $grant['comment'] ?? null ) ? (int) $grant['comment'] : 0;
		if ( $comment > 0 ) {
			$urls = swh_query_file_urls(
				(string) $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $ids is a list of integers; the visibility condition is built from literals.
					"SELECT m.meta_value FROM {$wpdb->commentmeta} m INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_ID = %d AND c.comment_post_ID IN ($ids) AND m.meta_key IN ('_attachments', '_attachment_url') AND " . swh_client_visible_reply_sql( 'c' ) . ( $staff ? '' : ' AND ' . swh_not_parked_reply_sql( 'c' ) . " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pt WHERE pt.post_id = c.comment_post_ID AND pt.meta_key = '_swh_retention_retry_after' )" ),
					$comment
				),
				$ticket_id,
				$damaged
			);
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids is a list of integers.
			$not_parked = $staff ? '' : " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} parked WHERE parked.post_id = {$wpdb->postmeta}.post_id AND parked.meta_key = '_swh_retention_retry_after' )";
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ids is a list of integers; the rest is literal.
			$urls = swh_query_file_urls( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($ids) AND meta_key IN ('_ticket_attachments', '_ticket_attachment_url'){$not_parked}", $ticket_id, $damaged );
		}
		if ( swh_file_urls_name( $urls, $name ) ) {
			return true;
		}
	}
	return false;
}

/**
 * SQL condition for a reply that retention has not parked.
 *
 * A row is parked (`_swh_retention_retry_after`) only after its retention date, when its files
 * are meant to be gone. If cutting its list failed, the list may still name a deleted file whose
 * name another ticket's upload has taken, so the client path does not trust a parked row.
 *
 * @since 4.2.1
 * @param string $alias Alias of the comments table. Must be a literal, never input.
 * @return string SQL condition.
 */
function swh_not_parked_reply_sql( string $alias ): string {
	global $wpdb;
	return "NOT EXISTS ( SELECT 1 FROM {$wpdb->commentmeta} parked WHERE parked.comment_id = {$alias}.comment_ID AND parked.meta_key = '_swh_retention_retry_after' )";
}

/**
 * Tells whether a file belongs to a ticket, for a client who only has the ticket link.
 *
 * A file belongs to a ticket when the ticket's own attachment list (including the legacy
 * key) or the attachments of its replies that clients can see (see
 * swh_client_visible_reply_sql()) name it, or when the ticket was merged away and still
 * holds a grant for it (swh_merged_grant_holds()). Stored values may be full URLs of
 * another host or scheme; only the name in the plugin's folder counts.
 *
 * Names left in a list after a file is gone are not a risk for merged tickets (the
 * fingerprint changes). For a ticket's own list they are cleared by every deletion
 * path of the plugin; a file removed outside the plugin and the name reused is the
 * remaining case (see docs/internal/security-model.md).
 *
 * @since 4.2.0
 * @param int    $ticket_id Ticket post ID.
 * @param string $name      File name in the `swh-helpdesk/` folder, as requested.
 * @param bool   $include_internal Also count the files of internal notes and of replies in the Trash or marked as spam (staff only).
 * @return bool False when the file is not the ticket's, and also when the database or a
 *              stored value is damaged: the answer must never be "yes" by mistake.
 */
function swh_ticket_has_file( int $ticket_id, string $name, bool $include_internal = false ): bool {
	global $wpdb;
	if ( '' === $name || $ticket_id <= 0 ) {
		return false;
	}
	$damaged = false;
	try {
		// Fail closed for the client path: a parked ticket's files are meant to be gone (staff are not affected).
		if ( ! $include_internal && array() !== swh_deletion_query( (string) $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_swh_retention_retry_after' LIMIT 1", $ticket_id ) ) ) {
			return false;
		}
		$urls = array_merge(
			swh_query_file_urls( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_ticket_attachments', '_ticket_attachment_url')", $ticket_id ), $ticket_id, $damaged ),
			swh_query_file_urls(
				(string) $wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The condition is built from literals.
					"SELECT m.meta_value FROM {$wpdb->commentmeta} m INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_post_ID = %d AND m.meta_key IN ('_attachments', '_attachment_url') AND " . ( $include_internal ? "c.comment_type = 'helpdesk_reply'" : swh_client_visible_reply_sql( 'c' ) . ' AND ' . swh_not_parked_reply_sql( 'c' ) ),
					$ticket_id
				),
				$ticket_id,
				$damaged
			)
		);
		return swh_file_urls_name( $urls, $name ) || swh_merged_grant_holds( $ticket_id, $name, $include_internal );
	} catch ( RuntimeException $e ) {
		return false;
	}
}

/**
 * Decides a file request: who may read which file.
 *
 * Staff (`edit_posts`) may read every file in the plugin's folder. Anyone else needs the
 * ticket's token, an unexpired link, and the file must belong to that ticket; see
 * swh_ticket_has_file(). A file of another ticket and a file that does not exist get the
 * same answer, so a valid link cannot be used to probe for file names.
 *
 * @since 4.2.0
 * @param int    $ticket_id Ticket post ID from the link.
 * @param string $filename  Sanitized file name from the link.
 * @param string $token     Ticket token from the link.
 * @return array{status: int, message: string, path: string} Status 200 with the real path, or the error.
 */
function swh_resolve_file_request( int $ticket_id, string $filename, string $token ): array {
	$deny = static function ( int $status, string $message ): array {
		return array(
			'status'  => $status,
			'message' => $message,
			'path'    => '',
		);
	};

	$post = get_post( $ticket_id );
	if ( ! $post || 'helpdesk_ticket' !== $post->post_type ) {
		return $deny( 404, __( 'Invalid ticket.', 'simple-wp-helpdesk' ) );
	}

	// Staff skip the token, except a technician restricted to assigned tickets, who may open only
	// the files of a ticket that is theirs: the file must belong to the ticket in the link, or a
	// link to their own ticket would open the files of every other ticket.
	$is_staff = current_user_can( 'edit_posts' ) && swh_user_can_access_ticket( $ticket_id );
	if ( $is_staff && swh_is_restricted_to_assigned() && ! swh_ticket_has_file( $ticket_id, $filename, true ) ) {
		return $deny( 404, __( 'File not found.', 'simple-wp-helpdesk' ) );
	}
	if ( ! $is_staff ) {
		$db_token = swh_get_string_meta( $ticket_id, '_ticket_token' );
		if ( ! $db_token || ! hash_equals( $db_token, $token ) ) {
			return $deny( 403, __( 'Access denied.', 'simple-wp-helpdesk' ) );
		}
		if ( swh_is_token_expired( $ticket_id ) ) {
			return $deny( 403, __( 'This link has expired.', 'simple-wp-helpdesk' ) );
		}
		if ( ! swh_ticket_has_file( $ticket_id, $filename ) ) {
			return $deny( 404, __( 'File not found.', 'simple-wp-helpdesk' ) );
		}
	}

	// Where the file lives is decided only now, for a name the checks above allowed.
	// Path traversal prevention: swh_locate_plugin_file() uses realpath() and the folder boundary.
	$real_path = swh_locate_plugin_file( $filename );
	if ( '' === $real_path ) {
		return $deny( 404, __( 'File not found.', 'simple-wp-helpdesk' ) );
	}
	return array(
		'status'  => 200,
		'message' => '',
		'path'    => $real_path,
	);
}

/**
 * Serves protected attachment files via token-based auth before WordPress bootstraps fully.
 *
 * @see swh_serve_file()
 */
add_action( 'init', 'swh_serve_file', 1 );
/**
 * Serves a protected helpdesk attachment file via token-based or capability-based access.
 *
 * Validates the request against the ticket token (hash_equals) or edit_posts capability.
 * Enforces path traversal prevention with realpath() before reading the file.
 * Hooked to init at priority 1 to fire before most other code.
 *
 * @return void Outputs file content and exits, or dies on access failure.
 */
function swh_serve_file() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- File proxy uses token-based auth (hash_equals) instead of nonces.
	if ( ! isset( $_GET['swh_file'], $_GET['swh_ticket'], $_GET['token'] ) ) {
		return;
	}
	$filename  = sanitize_file_name( wp_unslash( is_string( $_GET['swh_file'] ) ? $_GET['swh_file'] : '' ) );
	$ticket_id = is_scalar( $_GET['swh_ticket'] ) ? absint( $_GET['swh_ticket'] ) : 0;
	$token     = sanitize_text_field( wp_unslash( is_string( $_GET['token'] ) ? $_GET['token'] : '' ) );

	if ( ! $filename || ! $ticket_id ) {
		wp_die( esc_html__( 'Invalid request.', 'simple-wp-helpdesk' ), 403 );
	}

	// One decision for every outcome; see swh_resolve_file_request().
	$decision = swh_resolve_file_request( $ticket_id, $filename, $token );
	if ( 200 !== $decision['status'] ) {
		wp_die( esc_html( $decision['message'] ), (int) $decision['status'] );
	}
	// The decision already checked the path. Checked again here, next to the read,
	// so that a change in the decision code can never serve a file from outside the folder.
	$real_path = (string) realpath( $decision['path'] );
	$inside    = false;
	foreach ( swh_file_search_dirs() as $search_dir ) {
		$expected_dir = (string) realpath( $search_dir . '/swh-helpdesk' );
		if ( swh_file_is_inside( $real_path, $expected_dir ) ) {
			$inside = true;
			break;
		}
	}
	if ( ! $inside ) {
		wp_die( esc_html__( 'File not found.', 'simple-wp-helpdesk' ), 404 );
	}

	$filetype = wp_check_filetype( $filename );
	$mimetype = $filetype['type'] ? $filetype['type'] : 'application/octet-stream';

	$filename = str_replace( array( "\r", "\n", '"', ';' ), '', $filename );
	foreach ( swh_file_response_headers( $filename, $mimetype, (int) filesize( $real_path ), swh_original_file_name( $ticket_id, $filename, current_user_can( 'edit_posts' ) && swh_user_can_access_ticket( $ticket_id ) ) ) as $line ) {
		header( $line );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
	readfile( $real_path );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	exit;
}

/**
 * Adds multipart/form-data enctype to the post edit form for ticket posts.
 *
 * @see swh_add_enctype_to_post_form()
 */
add_action( 'post_edit_form_tag', 'swh_add_enctype_to_post_form' );
/**
 * Adds multipart/form-data enctype to the post edit form for ticket posts.
 *
 * @return void
 */
function swh_add_enctype_to_post_form() {
	global $post;
	if ( $post && 'helpdesk_ticket' === $post->post_type ) {
		echo ' enctype="multipart/form-data"';
	}
}

/**
 * Normalizes a multi-file $_FILES sub-array into an array of individual file entries.
 *
 * @param mixed $files A $_FILES entry for a file[] input (keys: name, type, tmp_name, error, size).
 * @return array<int, array<string, mixed>> Array of per-file associative arrays.
 */
function swh_normalize_files_array( $files ) {
	$normalized = array();
	if (
		is_array( $files )
		&& isset( $files['name'] ) && is_array( $files['name'] )
		&& isset( $files['type'] ) && is_array( $files['type'] )
		&& isset( $files['tmp_name'] ) && is_array( $files['tmp_name'] )
		&& isset( $files['error'] ) && is_array( $files['error'] )
		&& isset( $files['size'] ) && is_array( $files['size'] )
	) {
		foreach ( $files['name'] as $key => $name ) {
			if ( $name ) {
				$normalized[] = array(
					'name'     => $files['name'][ $key ],
					'type'     => $files['type'][ $key ],
					'tmp_name' => $files['tmp_name'][ $key ],
					'error'    => $files['error'][ $key ],
					'size'     => $files['size'][ $key ],
				);
			}
		}
	}
	return $normalized;
}

/**
 * Redirects WordPress uploads to the protected swh-helpdesk subdirectory.
 *
 * Used as a temporary filter around the store loop in swh_store_files().
 *
 * @param array<string, string> $dirs The current upload directory info array.
 * @return array<string, string> Modified upload directory info pointing to swh-helpdesk/.
 */
function swh_custom_upload_dir( $dirs ) {
	$dirs['subdir'] = '/swh-helpdesk';
	$dirs['path']   = $dirs['basedir'] . '/swh-helpdesk';
	$dirs['url']    = $dirs['baseurl'] . '/swh-helpdesk';
	return $dirs;
}

/**
 * Creates the swh-helpdesk upload directory with an .htaccess and index.php guard.
 *
 * Safe to call on every activation and upload — creates files only if they don't exist.
 *
 * @return void
 */
function swh_ensure_upload_protection() {
	$upload_dir = wp_get_upload_dir();
	$dir        = $upload_dir['basedir'] . '/swh-helpdesk';
	wp_mkdir_p( $dir );
	$htaccess = trailingslashit( $dir ) . '.htaccess';
	if ( ! file_exists( $htaccess ) ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
	}
	$index = trailingslashit( $dir ) . 'index.php';
	if ( ! file_exists( $index ) ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $index, "<?php\n// Silence is golden.\n" );
	}
}

/**
 * Converts a raw file URL into a token-authenticated proxy URL.
 *
 * The proxy URL routes through swh_serve_file() which validates access before serving.
 * Returns the original URL unchanged if no token exists for the ticket.
 *
 * @param string $url       The raw upload file URL.
 * @param int    $ticket_id The ticket post ID.
 * @return string The proxy URL, or the original URL as a fallback.
 */
function swh_get_file_proxy_url( $url, $ticket_id ) {
	$token = swh_get_string_meta( $ticket_id, '_ticket_token' );
	if ( ! $token ) {
		return $url;
	}
	return add_query_arg(
		array(
			'swh_file'   => rawurlencode( basename( $url ) ),
			'swh_ticket' => $ticket_id,
			'token'      => $token,
		),
		site_url( '/' )
	);
}

/**
 * Cuts a string to at most $bytes bytes without splitting a UTF-8 character.
 *
 * Uses mb_strcut() when the mbstring extension is loaded (WordPress has no polyfill for it),
 * otherwise swh_utf8_cut_bytes().
 *
 * @since 4.2.2
 * @param string $text  Text to cut.
 * @param int    $bytes Maximum length in bytes.
 * @return string The longest valid prefix that fits.
 */
function swh_utf8_cut( string $text, int $bytes ): string {
	if ( function_exists( 'mb_strcut' ) ) {
		return mb_strcut( $text, 0, $bytes, 'UTF-8' );
	}
	return swh_utf8_cut_bytes( $text, $bytes );
}

/**
 * Byte cut that drops a trailing incomplete UTF-8 sequence (fallback of swh_utf8_cut()).
 *
 * @since 4.2.2
 * @param string $text  Text to cut.
 * @param int    $bytes Maximum length in bytes.
 * @return string Prefix of at most $bytes bytes that does not end inside a character.
 */
function swh_utf8_cut_bytes( string $text, int $bytes ): string {
	$cut = substr( $text, 0, max( 0, $bytes ) );
	if ( strlen( $cut ) === strlen( $text ) ) {
		return $cut;
	}
	// Walk back over continuation bytes to the lead byte of the last character.
	$len = strlen( $cut );
	$i   = $len - 1;
	while ( $i >= 0 && ( ord( $cut[ $i ] ) & 0xC0 ) === 0x80 && $len - $i < 4 ) {
		--$i;
	}
	if ( $i < 0 ) {
		return '';
	}
	$lead = ord( $cut[ $i ] );
	if ( $lead < 0x80 ) {
		return $cut;
	}
	$need = $lead >= 0xF0 ? 4 : ( $lead >= 0xE0 ? 3 : ( $lead >= 0xC0 ? 2 : 1 ) );
	return ( $len - $i ) >= $need ? $cut : substr( $cut, 0, $i );
}

/**
 * Picks the stored name of a new upload: `<sanitized stem>-<16 hex><ext>`.
 *
 * Used as the `unique_filename_callback` of wp_handle_upload() and wp_handle_sideload(). The random suffix means a name
 * that was issued once (and whose file retention later deleted) is never issued again, so an old
 * link can never open a different ticket's file that happens to carry the same name (#619).
 * Draws again up to 5 times if the name already exists in $dir, then falls back to
 * wp_unique_filename(). Files stored before 4.2.2 keep their names.
 *
 * @since 4.2.2
 * @param string $dir  Destination directory.
 * @param string $name Original file name, without a directory.
 * @param string $ext  Extension including the leading dot, or an empty string.
 * @return string The file name to store.
 */
function swh_unique_upload_name( $dir, $name, $ext ) {
	$ext  = (string) $ext;
	$stem = sanitize_file_name( pathinfo( (string) $name, PATHINFO_FILENAME ) );
	$stem = pathinfo( $stem, PATHINFO_FILENAME );
	if ( '' === $stem ) {
		$stem = 'file';
	}
	// 255-byte file name limit: keep room for "-", 16 hex characters and the extension.
	$room = 255 - 17 - strlen( $ext );
	if ( strlen( $stem ) > $room ) {
		$stem = rtrim( swh_utf8_cut( $stem, max( 1, $room ) ), '-._ ' );
		if ( '' === $stem ) {
			$stem = 'file';
		}
	}
	$dir = trailingslashit( (string) $dir );
	for ( $i = 0; $i < 5; $i++ ) {
		$candidate = $stem . '-' . bin2hex( random_bytes( 8 ) ) . $ext;
		if ( ! file_exists( $dir . $candidate ) ) {
			return $candidate;
		}
	}
	return wp_unique_filename( $dir, $stem . $ext );
}

/**
 * Handles uploading one or more files from a $_FILES sub-array to the protected directory.
 *
 * Normalizes the sub-array and stores it with swh_store_files().
 *
 * Pass a reference as $orig_names to receive a url→original_name map for display purposes.
 * Pass a reference as $skipped_count to receive the number of files skipped due to size limit.
 * Pass a reference as $rejected to receive every refused file by reason; see swh_upload_rejection_message().
 *
 * @param mixed                      $file_array    The $_FILES sub-array for the file input.
 * @param array<string, string>|null $orig_names    Optional. Populated with url→original_name map on return.
 * @param-out array<string, string> $orig_names
 * @param int                        $skipped_count Optional. Populated with the number of files skipped due to the size limit.
 * @param array<string, int>|null    $rejected      Optional. Populated with the number of refused files per reason:
 *                                                  `size`, `count` (too many files) and `other` (type or upload error).
 * @param-out array{size: int, count: int, other: int} $rejected
 * @return string[] Array of successfully uploaded file URLs.
 */
function swh_handle_multiple_uploads( $file_array, &$orig_names = null, &$skipped_count = 0, &$rejected = null ) {
	return swh_store_files( swh_normalize_files_array( $file_array ), 'upload', $orig_names, $rejected, $skipped_count );
}

/**
 * The file types the helpdesk accepts.
 *
 * @since 4.3.0
 * @return array<string, string> Extension pattern => MIME type, as wp_handle_upload() takes it.
 */
function swh_allowed_upload_mimes() {
	return array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'gif'          => 'image/gif',
		'png'          => 'image/png',
		'pdf'          => 'application/pdf',
		'doc'          => 'application/msword',
		'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'txt'          => 'text/plain',
	);
}

/**
 * Stores files in the protected directory: the one path for form uploads and sideloads.
 *
 * Validates file count, size, and MIME type, with a temporary upload_dir filter to route files
 * into swh-helpdesk/. Logs errors via error_log().
 *
 * @since 4.3.0
 * @param array<int, array<string, mixed>> $files         Per-file arrays with name, type, tmp_name, error, size.
 * @param string                           $mode          'upload' (wp_handle_upload) for files PHP received,
 *                                                        'sideload' (wp_handle_sideload) for files the plugin wrote itself.
 * @param array<string, string>|null       $orig_names    Populated with url→original_name map, unless $files is empty.
 * @param-out array<string, string> $orig_names
 * @param array<string, int>|null          $rejected      Populated with the number of refused files per reason.
 * @param-out array{size: int, count: int, other: int} $rejected
 * @param int                              $skipped_count Optional. Increased by the files over the plugin's size limit.
 * @return string[] Array of stored file URLs.
 */
function swh_store_files( array $files, string $mode, ?array &$orig_names, ?array &$rejected, &$skipped_count = 0 ) {
	$rejected = array(
		'size'  => 0,
		'count' => 0,
		'other' => 0,
	);
	if ( empty( $files ) ) {
		return array();
	}
	$max_count = swh_get_int_option( 'swh_max_upload_count', 5 );
	if ( $max_count > 0 && count( $files ) > $max_count ) {
		$rejected['count'] = count( $files ) - $max_count;
		$files             = array_slice( $files, 0, $max_count );
	}
	if ( ! function_exists( 'wp_handle_' . $mode ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$max_size_mb = swh_get_int_option( 'swh_max_upload_size', 5 );
	$max_bytes   = $max_size_mb * 1048576;
	$overrides   = array(
		'test_form'                => false,
		'mimes'                    => swh_allowed_upload_mimes(),
		'unique_filename_callback' => 'swh_unique_upload_name',
	);
	/* @var string[] $uploaded_urls */ // phpcs:ignore Squiz.PHP.CommentedOutCode.Found -- PHPStan type annotation
	$uploaded_urls = array();
	/* @var array<string, string> $url_name_map */ // phpcs:ignore Squiz.PHP.CommentedOutCode.Found -- PHPStan type annotation
	$url_name_map = array();
	swh_ensure_upload_protection();
	add_filter( 'upload_dir', 'swh_custom_upload_dir' );
	try {
		foreach ( $files as $file ) {
			$file_size = is_scalar( $file['size'] ) ? intval( $file['size'] ) : 0;
			if ( $file_size > $max_bytes ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs oversized uploads for admin troubleshooting.
				error_log( sprintf( 'SWH upload skipped: "%1$s" exceeds %2$dMB limit.', is_string( $file['name'] ) ? $file['name'] : '', $max_size_mb ) );
				++$skipped_count;
				++$rejected['size'];
				continue;
			}
			$original_name = is_string( $file['name'] ) ? sanitize_text_field( $file['name'] ) : '';
			$typed_file    = array(
				'name'     => is_string( $file['name'] ) ? $file['name'] : '',
				'type'     => is_string( $file['type'] ) ? $file['type'] : '',
				'tmp_name' => is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '',
				'error'    => is_scalar( $file['error'] ) ? intval( $file['error'] ) : UPLOAD_ERR_NO_FILE,
				'size'     => $file_size,
			);
			// PHP refuses files above its own limit before the plugin sees their size.
			$over_php_limit = in_array( $typed_file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true );
			$movefile       = 'sideload' === $mode
				? wp_handle_sideload( $typed_file, $overrides )
				: wp_handle_upload( $typed_file, $overrides );
			if ( $movefile && ! isset( $movefile['error'] ) && isset( $movefile['url'] ) && is_string( $movefile['url'] ) ) {
				$file_url                  = $movefile['url'];
				$uploaded_urls[]           = $file_url;
				$url_name_map[ $file_url ] = $original_name;
				continue;
			}
			++$rejected[ $over_php_limit ? 'size' : 'other' ];
			if ( isset( $movefile['error'] ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; logs upload failures for admin troubleshooting.
				error_log( 'SWH upload failed for "' . $original_name . '": ' . $movefile['error'] );
			}
		}
	} finally {
		// A throwing upload filter must not leave later uploads of the request in the plugin's folder.
		remove_filter( 'upload_dir', 'swh_custom_upload_dir' );
	}
	$orig_names = $url_name_map;
	return $uploaded_urls;
}

/**
 * Tells the client which files were refused and which limit applied.
 *
 * @since 4.2.0
 * @param array<string, int> $rejected Refused files per reason, from swh_handle_multiple_uploads().
 * @return string Translated plain text, or an empty string when no file was refused.
 */
function swh_upload_rejection_message( array $rejected ): string {
	$messages = array();
	$size     = $rejected['size'] ?? 0;
	$count    = $rejected['count'] ?? 0;
	$other    = $rejected['other'] ?? 0;
	if ( $size > 0 ) {
		// The server can have a lower limit than the plugin setting.
		$max_mb     = max( 1, min( swh_get_int_option( 'swh_max_upload_size', 5 ), (int) floor( wp_max_upload_size() / 1048576 ) ) );
		$messages[] = sprintf(
			/* translators: 1: number of skipped files, 2: upload size limit in MB */
			_n( '%1$d file was not uploaded because it exceeds the %2$dMB size limit.', '%1$d files were not uploaded because they exceed the %2$dMB size limit.', $size, 'simple-wp-helpdesk' ),
			$size,
			$max_mb
		);
	}
	if ( $count > 0 ) {
		$messages[] = sprintf(
			/* translators: 1: number of skipped files, 2: maximum number of files per message */
			_n( '%1$d file was not uploaded because the limit is %2$d files per message.', '%1$d files were not uploaded because the limit is %2$d files per message.', $count, 'simple-wp-helpdesk' ),
			$count,
			swh_get_int_option( 'swh_max_upload_count', 5 )
		);
	}
	if ( $other > 0 ) {
		$messages[] = sprintf(
			/* translators: %d: number of refused files */
			_n( '%d file could not be uploaded. Allowed types: JPG, PNG, GIF, PDF, DOC, DOCX, TXT.', '%d files could not be uploaded. Allowed types: JPG, PNG, GIF, PDF, DOC, DOCX, TXT.', $other, 'simple-wp-helpdesk' ),
			$other
		);
	}
	return implode( ' ', $messages );
}

/**
 * Returns the part of a stored file URL after the uploads folder.
 *
 * Ignores the scheme, the host and any folder before the uploads folder, because the
 * site may have moved since the URL was stored.
 *
 * @since 4.2.0
 * @param string $url      Stored file URL.
 * @param string $base_url Current URL of the uploads folder.
 * @return string Relative path such as `swh-helpdesk/a.txt`, or '' when the URL has no uploads folder.
 *                Not checked for `..`.
 */
function swh_upload_url_to_relative_path( string $url, string $base_url ): string {
	// The plugin's own folder is enough, also when the uploads folder got another name.
	if ( preg_match( '#/(swh-helpdesk/[^/]+)$#', $url, $match ) ) {
		return $match[1];
	}
	$host = '#^(?:[a-z][a-z0-9+.-]*:)?//[^/]*#i';
	$path = (string) preg_replace( $host, '', $url );
	$base = trim( (string) preg_replace( $host, '', $base_url ), '/' );
	if ( '' === $base ) {
		return ltrim( $path, '/' );
	}
	// Longest first: the site may have moved into or out of a subfolder.
	$folders = explode( '/', $base );
	while ( $folders ) {
		$marker = '/' . implode( '/', $folders ) . '/';
		$found  = strpos( $path, $marker );
		if ( false !== $found ) {
			return substr( $path, $found + strlen( $marker ) );
		}
		if ( 'uploads' === array_shift( $folders ) ) {
			break; // On multisite the rest is `sites/2`, which does not name the uploads folder.
		}
	}
	return '';
}

/**
 * Resolves the stored URL of an uploaded file to the file on disk.
 *
 * Only for deciding what to delete. Downloads use their own check in swh_serve_file().
 *
 * @since 4.2.0
 * @param string $url File URL, under the current or an earlier address of the site.
 * @return array{path: string, name: string, stored: string}|null The real path, the name relative to the
 *                                                uploads folder, such as `swh-helpdesk/a.txt`, and that
 *                                                name as the URL has it, which differs when a folder is a link.
 *                                                Null when there is no such file in that folder.
 */
function swh_resolve_upload_url( string $url ): ?array {
	$upload_dir = wp_get_upload_dir();
	$relative   = swh_upload_url_to_relative_path( $url, $upload_dir['baseurl'] );
	// No `..` segment, backslash or NUL, before any filesystem call.
	if ( '' === $relative || str_contains( $relative, '\\' ) || str_contains( $relative, chr( 0 ) ) || in_array( '..', explode( '/', $relative ), true ) ) {
		return null;
	}
	// A plugin file is exactly `swh-helpdesk/<bare name>`. It is looked for in every folder of
	// swh_file_search_dirs(), always inside that folder's `swh-helpdesk/`.
	if ( 1 === preg_match( '#^swh-helpdesk/([^/]+)$#', $relative, $match ) ) {
		$path = swh_locate_plugin_file( $match[1] );
		return '' === $path ? null : array(
			'path'   => $path,
			'name'   => 'swh-helpdesk/' . $match[1],
			'stored' => $relative,
		);
	}
	// Anything else (a Media Library file) is looked for in the current uploads folder alone.
	$base = realpath( $upload_dir['basedir'] );
	$path = false === $base ? false : realpath( $base . '/' . $relative );
	if ( false === $path || ! swh_file_is_inside( $path, $base ) ) {
		return null;
	}
	return array(
		'path'   => $path,
		'name'   => str_replace( DIRECTORY_SEPARATOR, '/', substr( $path, strlen( $base ) + 1 ) ),
		'stored' => $relative,
	);
}

/**
 * Deletes a file that this request has just uploaded and that nothing refers to.
 *
 * Only deletes files in the plugin's own `swh-helpdesk/` folder. For a file of an
 * existing ticket or reply use swh_delete_ticket_file(), which checks for other users.
 *
 * @param string $url The file URL to delete.
 * @return void
 */
function swh_delete_file_by_url( $url ) {
	$file = swh_resolve_upload_url( $url );
	if ( $file && str_starts_with( $file['name'], 'swh-helpdesk/' ) ) {
		wp_delete_file( $file['path'] );
	}
}

/**
 * Deletes files that this request has just uploaded, because the save they belong to failed.
 *
 * Only files in the plugin's own folder are touched; see swh_delete_file_by_url(). Pass
 * only the URLs this request uploaded, never a Media Library item or a file of an
 * existing ticket.
 *
 * @since 4.2.1
 * @param string[] $urls File URLs returned by swh_handle_multiple_uploads().
 * @return void
 */
function swh_discard_uploads( array $urls ): void {
	foreach ( $urls as $url ) {
		swh_delete_file_by_url( $url );
	}
}

/**
 * Runs a SELECT for a tool that deletes data, and stops that tool on a database error.
 *
 * `$wpdb->get_col()` returns an empty list on an error, which looks like "nothing to
 * delete" or "nobody else uses this file". Both are wrong answers here.
 *
 * @since 4.2.0
 * @param string $sql Prepared query.
 * @return string[] First column of the result.
 * @throws RuntimeException When the query fails.
 */
function swh_deletion_query( string $sql ): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare the query; a cached answer could delete the wrong data.
	if ( false === $wpdb->query( $sql ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only logged, never shown.
		throw new RuntimeException( 'Database error while deleting data: ' . $wpdb->last_error );
	}
	return array_map( 'strval', $wpdb->get_col() );
}

/**
 * Reads the file URLs from one stored attachment value.
 *
 * @since 4.2.0
 * @param string $value Raw `meta_value`: a serialized list of URLs, or one URL in older formats.
 * @return string[]|null File URLs, or null when the value is damaged and may name files.
 */
function swh_read_file_urls( string $value ): ?array {
	$stored = maybe_unserialize( $value );
	// A list that was cut off comes back as the raw text, and one with wrong lengths as false.
	if ( is_string( $stored ) && ! preg_match( '/^\s*[a-zA-Z]:\d+:/', $stored ) ) {
		$stored = array( $stored );
	}
	if ( ! is_array( $stored ) ) {
		return str_contains( $value, '/' ) ? null : array();
	}
	return array_values( array_filter( $stored, static fn( $url ): bool => is_string( $url ) && '' !== $url ) );
}

/**
 * Remembers that the attachment list of a ticket was damaged, so Site Health can show it.
 *
 * Called only where files are deleted (the retention jobs and the ticket delete helper), never
 * from a read path. The option keeps the 50 newest tickets, one entry each; it holds IDs and
 * times only, never a file name.
 *
 * @since 4.2.3
 * @param int  $ticket_id Ticket post ID.
 * @param bool $deleted   True when the ticket is deleted, so that it has no edit screen.
 */
function swh_record_damaged_attachment_list( int $ticket_id, bool $deleted ): void {
	if ( $ticket_id < 1 ) {
		return;
	}
	$stored = get_option( 'swh_damaged_attachment_lists', array() );
	$record = array();
	foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
		if ( is_array( $entry ) && isset( $entry['ticket_id'] ) && is_numeric( $entry['ticket_id'] ) && (int) $entry['ticket_id'] !== $ticket_id ) {
			$record[] = $entry;
		}
	}
	$record[] = array(
		'ticket_id' => $ticket_id,
		'at'        => time(),
		'deleted'   => $deleted,
	);
	update_option( 'swh_damaged_attachment_lists', array_slice( $record, -50 ), false );
}

/**
 * Runs a query that selects the attachment values of one ticket or reply, and returns
 * the URLs in them. Logs a damaged value without its content.
 *
 * @since 4.2.0
 * @param string $sql       Prepared query that selects `meta_value`.
 * @param int    $ticket_id Ticket post ID, for the log.
 * @param bool   $damaged   Set to true when a value could not be read, so that files may remain.
 * @return string[] File URLs.
 * @throws RuntimeException When the query fails.
 */
function swh_query_file_urls( string $sql, int $ticket_id, bool &$damaged ): array {
	$urls = array();
	foreach ( swh_deletion_query( $sql ) as $value ) {
		$found = swh_read_file_urls( $value );
		if ( null === $found ) {
			$damaged = true;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the admin notice points to this log.
			error_log( sprintf( 'Simple WP Helpdesk: an attachment list of ticket %d is damaged and could not be read. Its files may remain in the uploads folder.', $ticket_id ) );
			continue;
		}
		array_push( $urls, ...$found );
	}
	return $urls;
}

/**
 * Tells whether any other ticket or reply, in any status, still refers to a file.
 *
 * Tickets merged before 4.2.0 share their files: both list the same URLs.
 *
 * @since 4.2.0
 * @param string                                             $name   File name relative to the uploads folder.
 * @param array{ticket?: int, replies_of?: int, reply?: int} $except What is being cleaned up and does not count:
 *                                                                   a ticket's own files, the replies of a ticket, or one reply.
 * @return bool
 * @throws RuntimeException When a query fails.
 */
function swh_is_ticket_file_in_use( string $name, array $except ): bool {
	global $wpdb;
	$like   = '%' . $wpdb->esc_like( '/' . $name ) . '%';
	$values = array_merge(
		swh_deletion_query(
			(string) $wpdb->prepare(
				"SELECT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = 'helpdesk_ticket' AND p.ID <> %d AND m.meta_key IN ('_ticket_attachments', '_ticket_attachment_url') AND m.meta_value LIKE %s",
				$except['ticket'] ?? 0,
				$like
			)
		),
		swh_deletion_query(
			(string) $wpdb->prepare(
				"SELECT m.meta_value FROM {$wpdb->commentmeta} m INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_post_ID <> %d AND c.comment_ID <> %d AND m.meta_key IN ('_attachments', '_attachment_url') AND m.meta_value LIKE %s",
				$except['replies_of'] ?? 0,
				$except['reply'] ?? 0,
				$like
			)
		)
	);
	foreach ( $values as $value ) {
		$urls = swh_read_file_urls( $value );
		if ( null === $urls ) {
			return true; // Damaged, but the query found the name in it.
		}
		foreach ( $urls as $url ) {
			// Compare without the address: the site may have moved to another domain or to https.
			if ( str_ends_with( $url, '/' . $name ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Tells whether a file belongs to the Media Library: as an item, or as a size or the
 * original of an item in the same folder.
 *
 * @since 4.2.0
 * @param string $name File name relative to the uploads folder, such as `2026/01/a.jpg`.
 * @return bool
 * @throws RuntimeException When a query fails.
 */
function swh_is_media_library_file( string $name ): bool {
	global $wpdb;
	$file   = basename( $name );
	$folder = substr( $name, 0, -strlen( $file ) );
	// WordPress stores the path relative to the uploads folder, but also accepts a full path.
	foreach ( array( '', wp_get_upload_dir()['basedir'] . '/' ) as $prefix ) {
		$items = swh_deletion_query( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $prefix . $name ) );
		if ( in_array( $prefix . $name, $items, true ) ) {
			return true;
		}
		// Sizes and originals are stored by name only, next to the item's own file.
		$values = swh_deletion_query(
			(string) $wpdb->prepare(
				"SELECT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->postmeta} a ON a.post_id = m.post_id WHERE a.meta_key = '_wp_attached_file' AND a.meta_value LIKE %s AND a.meta_value NOT LIKE %s AND m.meta_key IN ('_wp_attachment_metadata', '_wp_attachment_backup_sizes') AND m.meta_value LIKE %s",
				$wpdb->esc_like( $prefix . $folder ) . '%',
				$wpdb->esc_like( $prefix . $folder ) . '%/%',
				'%' . $wpdb->esc_like( $file ) . '%'
			)
		);
		foreach ( $values as $value ) {
			$names = maybe_unserialize( $value );
			if ( ! is_array( $names ) ) {
				return true; // Damaged, but the query found the name in it.
			}
			$found = false;
			array_walk_recursive(
				$names,
				static function ( $item ) use ( $file, &$found ): void {
					$found = $found || $item === $file;
				}
			);
			if ( $found ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Decides whether a file of a ticket or reply is to be deleted, and changes nothing.
 *
 * The file stays when another ticket or reply refers to it, or when it belongs to the
 * Media Library (a REST reply can attach an existing item). The caller always drops
 * its own reference.
 *
 * Versions before 1.8 uploaded to the normal `YYYY/MM/` folders without adding a Media
 * Library item, so a file outside `swh-helpdesk/` is deleted only when it is not in
 * the Media Library; see swh_is_media_library_file().
 *
 * @since 4.2.1
 * @param string                                             $url    File URL.
 * @param array{ticket?: int, replies_of?: int, reply?: int} $except See swh_is_ticket_file_in_use().
 * @return string|null The real path to delete, or null to keep the file (or when it is already gone).
 * @throws RuntimeException When a query fails.
 */
function swh_plan_ticket_file_deletion( string $url, array $except ): ?string {
	$file = swh_resolve_upload_url( $url );
	if ( ! $file ) {
		return null;
	}
	foreach ( array_unique( array( $file['name'], $file['stored'] ) ) as $name ) {
		if ( ! str_starts_with( $file['name'], 'swh-helpdesk/' ) && swh_is_media_library_file( $name ) ) {
			return null;
		}
		if ( swh_is_ticket_file_in_use( $name, $except ) ) {
			return null;
		}
	}
	return $file['path'];
}

/**
 * Deletes a file of a ticket or reply, unless something else needs it.
 *
 * Every tool that deletes one file at a time goes through here; see
 * swh_plan_ticket_file_deletion() for the rules.
 *
 * @since 4.2.0
 * @param string                                             $url    File URL.
 * @param array{ticket?: int, replies_of?: int, reply?: int} $except See swh_is_ticket_file_in_use().
 * @return bool False when the file is still there afterwards.
 * @throws RuntimeException When a query fails. The file is then still there.
 */
function swh_delete_ticket_file( string $url, array $except ): bool {
	$path = swh_plan_ticket_file_deletion( $url, $except );
	if ( null === $path ) {
		return true;
	}
	wp_delete_file( $path );
	clearstatcache( true, $path );
	return ! file_exists( $path );
}

/**
 * Decides whether the Media Library item that versions before 1.0 created for a ticket's
 * file is to be deleted, and changes nothing.
 *
 * Keeps an item that is attached to another post, or whose file another ticket or
 * reply uses.
 *
 * @since 4.2.1
 * @param int                                                $attachment_id Attachment post ID from `_ticket_attachment_id`.
 * @param int                                                $ticket_id     Ticket post ID.
 * @param array{ticket?: int, replies_of?: int, reply?: int} $except        See swh_is_ticket_file_in_use().
 * @return bool True when the item is to be deleted.
 * @throws RuntimeException When a query fails.
 */
function swh_plan_legacy_attachment_deletion( int $attachment_id, int $ticket_id, array $except ): bool {
	$item = get_post( $attachment_id );
	if ( ! $item || 'attachment' !== $item->post_type || ! in_array( (int) $item->post_parent, array( 0, $ticket_id ), true ) ) {
		return false;
	}
	$file = swh_resolve_upload_url( (string) wp_get_attachment_url( $attachment_id ) );
	return ! ( $file && swh_is_ticket_file_in_use( $file['name'], $except ) );
}

/**
 * Deletes the Media Library item that versions before 1.0 created for a ticket's file.
 *
 * @since 4.2.0
 * @param int                                                $attachment_id Attachment post ID from `_ticket_attachment_id`.
 * @param int                                                $ticket_id     Ticket post ID.
 * @param array{ticket?: int, replies_of?: int, reply?: int} $except        See swh_is_ticket_file_in_use().
 * @return bool False when the item is still there afterwards.
 * @throws RuntimeException When a query fails.
 */
function swh_delete_legacy_attachment( int $attachment_id, int $ticket_id, array $except ): bool {
	if ( ! swh_plan_legacy_attachment_deletion( $attachment_id, $ticket_id, $except ) ) {
		return true;
	}
	return (bool) wp_delete_attachment( $attachment_id, true );
}

/**
 * Builds the SQL condition "older than", for a pair of date columns.
 *
 * Uses the UTC column, because the limit is UTC and site time can be hours off. Drafts
 * have no UTC date (`0000-00-00 00:00:00`); then the site-time column is used with 12
 * hours to spare, the most that site time can be behind UTC. A row without any date is
 * never old.
 *
 * @since 4.2.0
 * @param string $column Site-time column, such as `p.post_modified`. Must be a literal, never input.
 * @param string $limit  UTC time as `Y-m-d H:i:s`.
 * @return string SQL condition in parentheses.
 */
function swh_older_than_sql( string $column, string $limit ): string {
	global $wpdb;
	$epoch = '1970-01-01 00:00:00';
	return (string) $wpdb->prepare(
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column names are literals in this plugin.
		"( ( {$column}_gmt >= %s AND {$column}_gmt < %s ) OR ( {$column}_gmt < %s AND {$column} >= %s AND {$column} < %s ) )",
		$epoch,
		$limit,
		$epoch,
		$epoch,
		gmdate( 'Y-m-d H:i:s', (int) strtotime( $limit . ' UTC' ) - 12 * HOUR_IN_SECONDS )
	);
}

/**
 * Finds ticket IDs in every post status, for tools that delete data.
 *
 * Reads the database directly. `WP_Query` is not safe here: `post_status => 'any'`
 * leaves out Trash, auto-drafts and every status excluded from search, and other
 * plugins can narrow the query through `pre_get_posts`.
 *
 * @since 4.2.0
 * @param array{modified_before?: string, no_reply_since?: string, meta_key?: string, meta_keys?: string[], meta_value?: string, limit?: int, id?: int, not_parked?: int} $args {
 *     Optional conditions. All of them must match. Without any, every ticket is returned.
 *
 *     @type string $modified_before Only tickets last modified before this UTC time (`Y-m-d H:i:s`).
 *     @type string $no_reply_since  Only tickets without any reply or note since this UTC time. Notes about
 *                                   automatic clean-up do not count.
 *     @type string $meta_key        Only tickets that have this post meta.
 *     @type string[] $meta_keys     Only tickets that have at least one of these post meta keys.
 *     @type string $meta_value      Only tickets whose `meta_key` has this value.
 *     @type int    $limit           Maximum number of tickets, lowest ID first.
 *     @type int    $id              Only this ticket.
 *     @type int    $not_parked      Not tickets that attachment retention parked until after this Unix time (`_swh_retention_retry_after`).
 * }
 * @return int[] Ticket post IDs.
 * @throws RuntimeException When the query fails.
 */
function swh_find_ticket_ids_in_any_status( array $args = array() ): array {
	global $wpdb;
	$join  = '';
	$where = "p.post_type = 'helpdesk_ticket'";
	if ( isset( $args['id'] ) ) {
		$where .= $wpdb->prepare( ' AND p.ID = %d', $args['id'] );
	}
	if ( isset( $args['not_parked'] ) ) {
		$where .= $wpdb->prepare( " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} r WHERE r.post_id = p.ID AND r.meta_key = '_swh_retention_retry_after' AND r.meta_value + 0 > %d )", $args['not_parked'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	if ( isset( $args['modified_before'] ) ) {
		$where .= ' AND ' . swh_older_than_sql( 'p.post_modified', $args['modified_before'] );
	}
	if ( isset( $args['no_reply_since'] ) ) {
		$where .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->comments} c WHERE c.comment_post_ID = p.ID AND NOT " . swh_older_than_sql( 'c.comment_date', $args['no_reply_since'] )
			. " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->commentmeta} n WHERE n.comment_id = c.comment_ID AND n.meta_key = '_swh_retention_note' ) )";
	}
	if ( isset( $args['meta_key'] ) ) {
		$join   = " INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID";
		$where .= $wpdb->prepare( ' AND m.meta_key = %s', $args['meta_key'] );
		if ( isset( $args['meta_value'] ) ) {
			$where .= $wpdb->prepare( ' AND m.meta_value = %s', $args['meta_value'] );
		}
	}
	if ( isset( $args['meta_keys'] ) && array() !== $args['meta_keys'] ) {
		$join   = " INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID";
		$marks  = implode( ', ', array_fill( 0, count( $args['meta_keys'] ), '%s' ) );
		$where .= $wpdb->prepare( " AND m.meta_key IN ( {$marks} )", ...array_values( $args['meta_keys'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only %s placeholders are built.
	}
	$limit = isset( $args['limit'] ) ? ' LIMIT ' . (int) $args['limit'] : '';
	return array_map( 'intval', swh_deletion_query( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p{$join} WHERE {$where} ORDER BY p.ID ASC{$limit}" ) );
}

/**
 * Finds every ticket of one client, in every post status.
 *
 * @since 4.2.0
 * @param string $email Client email address. An empty address matches nothing.
 * @return int[] Ticket post IDs.
 * @throws RuntimeException When a query fails.
 */
function swh_find_client_ticket_ids( string $email ): array {
	global $wpdb;
	if ( '' === $email ) {
		return array();
	}
	$ids = swh_find_ticket_ids_in_any_status(
		array(
			'meta_key'   => '_ticket_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	// Database collations can treat different characters as equal (é and e). The
	// result is used for permanent deletion, so compare again.
	return array_values(
		array_filter(
			$ids,
			static function ( int $id ) use ( $email, $wpdb ): bool {
				$stored = swh_deletion_query( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_ticket_email' ORDER BY meta_id ASC LIMIT 1", $id ) );
				return 0 === strcasecmp( $stored[0] ?? '', $email );
			}
		)
	);
}

/**
 * Deletes the files of a ticket and of its replies (internal notes too), and changes nothing else.
 *
 * Works in every post status. Handles both the current multi-URL meta format and
 * legacy single-URL meta keys. A file that another ticket or reply uses stays; see
 * swh_plan_ticket_file_deletion(). The ticket itself does not count as a user of its files.
 *
 * Every file and legacy item is planned first, so that a database error changes
 * nothing. Then `$proceed` gets the last word, then the files go.
 *
 * @since 4.2.3
 * @param int           $ticket_id The ticket post ID.
 * @param callable|null $proceed   Called after planning and before the first deletion. When it
 *                                 returns false, nothing is deleted and the result is null.
 * @return bool|null False when an attachment list was damaged or a file could not be deleted, so
 *                   that files may remain. Null when `$proceed` stopped the delete.
 * @throws RuntimeException When the database fails. Nothing is deleted when this happens.
 */
function swh_delete_ticket_files( int $ticket_id, ?callable $proceed = null ): ?bool {
	global $wpdb;
	$except = array(
		'ticket'     => $ticket_id,
		'replies_of' => $ticket_id,
	);
	// Plan everything before the first deletion, so that an error here changes nothing.
	$damaged = false;
	$urls    = array_merge(
		swh_query_file_urls( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_ticket_attachments', '_ticket_attachment_url')", $ticket_id ), $ticket_id, $damaged ),
		swh_query_file_urls( (string) $wpdb->prepare( "SELECT m.meta_value FROM {$wpdb->commentmeta} m INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_post_ID = %d AND m.meta_key IN ('_attachments', '_attachment_url')", $ticket_id ), $ticket_id, $damaged )
	);
	$items   = swh_deletion_query( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_ticket_attachment_id'", $ticket_id ) );
	$paths   = array();
	foreach ( $urls as $url ) {
		$path = swh_plan_ticket_file_deletion( $url, $except );
		if ( null !== $path ) {
			$paths[ $path ] = true;
		}
	}
	$legacy = array();
	foreach ( $items as $item ) {
		if ( swh_plan_legacy_attachment_deletion( (int) $item, $ticket_id, $except ) ) {
			$legacy[] = (int) $item;
		}
	}
	if ( null !== $proceed && false === $proceed() ) {
		return null;
	}
	if ( $damaged ) {
		swh_record_damaged_attachment_list( $ticket_id, true );
	}
	$left = $damaged;
	foreach ( array_keys( $paths ) as $path ) {
		wp_delete_file( $path );
		clearstatcache( true, $path );
		if ( file_exists( $path ) ) {
			$left = true;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the settings notice points to this log. Ticket ID only.
			error_log( sprintf( 'Simple WP Helpdesk: a file of ticket %d could not be deleted. Check the uploads folder.', $ticket_id ) );
		}
	}
	foreach ( $legacy as $item_id ) {
		if ( ! wp_delete_attachment( $item_id, true ) ) {
			$left = true;
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the settings notice points to this log. IDs only.
			error_log( sprintf( 'Simple WP Helpdesk: Media Library item %d of ticket %d could not be deleted.', $item_id, $ticket_id ) );
		}
	}
	return ! $left;
}

/**
 * Tells whether swh_delete_ticket_and_files() is deleting a ticket right now, or marks it so.
 *
 * Scoped to one ticket ID, so that a failure cannot leave other tickets of the request unhandled.
 *
 * @since 4.2.3
 * @param int       $ticket_id Ticket post ID.
 * @param bool|null $set       True to mark the ticket, false to clear the mark, null to only read it.
 * @return bool Whether the ticket is marked.
 */
function swh_ticket_delete_in_progress( int $ticket_id, ?bool $set = null ): bool {
	static $active = array();
	if ( true === $set ) {
		$active[ $ticket_id ] = true;
	} elseif ( false === $set ) {
		unset( $active[ $ticket_id ] );
	}
	return isset( $active[ $ticket_id ] );
}

/**
 * Permanently deletes a ticket post and all associated files (main and reply attachments).
 *
 * See swh_delete_ticket_files() for which files go. Then the ticket is deleted.
 *
 * @param int           $ticket_id The ticket post ID.
 * @param callable|null $proceed   Called after planning and before the first deletion. When it
 *                                 returns false, nothing is deleted and the result is true.
 * @return bool False when an attachment list was damaged or a file could not be deleted, so that
 *              files may remain. The ticket is deleted anyway.
 * @throws RuntimeException When the database fails or the ticket cannot be deleted. Nothing
 *                          is deleted when this happens while planning.
 */
function swh_delete_ticket_and_files( $ticket_id, ?callable $proceed = null ): bool {
	$ticket_id = (int) $ticket_id;
	$clean     = swh_delete_ticket_files( $ticket_id, $proceed );
	if ( null === $clean ) {
		return true;
	}
	// The files are gone: core's delete must not look for them again.
	swh_ticket_delete_in_progress( $ticket_id, true );
	try {
		$deleted = wp_delete_post( $ticket_id, true );
	} finally {
		swh_ticket_delete_in_progress( $ticket_id, false );
	}
	if ( ! ( $deleted instanceof WP_Post ) ) {
		throw new RuntimeException( sprintf( 'Ticket %d could not be deleted.', (int) $ticket_id ) );
	}
	return $clean;
}

/**
 * Deletes the files of a ticket that is being deleted for good (Delete permanently, Empty trash,
 * `wp post delete --force`, any permanent `wp_delete_post()` of a ticket; custom post types are
 * never sent to the trash by it).
 *
 * Runs before core removes the post, so the attachment lists of the ticket and of every reply
 * (internal notes too) can still be read. Trashing does not run this hook: the files stay until
 * the ticket is deleted for good. A database error is logged with the ticket ID only and core's
 * delete goes on; the files then stay for a manual clean-up.
 *
 * @since 4.2.3
 * @param int     $post_id Post ID.
 * @param WP_Post $post    The post that is about to be deleted.
 * @return void
 */
function swh_delete_files_before_ticket_delete( $post_id, $post ): void {
	if ( ! ( $post instanceof WP_Post ) || 'helpdesk_ticket' !== $post->post_type ) {
		return;
	}
	$ticket_id = (int) $post_id;
	if ( swh_ticket_delete_in_progress( $ticket_id ) ) {
		return;
	}
	try {
		swh_delete_ticket_files( $ticket_id );
	} catch ( RuntimeException $e ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional. Ticket ID only.
		error_log( sprintf( 'Simple WP Helpdesk: the files of ticket %d could not be checked before it was deleted. Check the uploads folder.', $ticket_id ) );
	}
}
add_action( 'before_delete_post', 'swh_delete_files_before_ticket_delete', 9, 2 );

/**
 * Excludes helpdesk reply comments from standard WordPress comment queries.
 *
 * @see swh_exclude_helpdesk_comments()
 */
add_filter( 'comments_clauses', 'swh_exclude_helpdesk_comments', 10, 2 );
/**
 * Excludes helpdesk reply comments from standard WordPress comment queries.
 *
 * Does not exclude when querying a specific ticket post (admin editor, cron) or when
 * the query explicitly requests helpdesk_reply type (client portal).
 *
 * @param string[]         $clauses SQL clause array from WP_Comment_Query.
 * @param WP_Comment_Query $query   The comment query object.
 * @return string[] Modified clauses.
 */
function swh_exclude_helpdesk_comments( $clauses, $query ) {
	global $wpdb;
	// Don't exclude when querying a specific helpdesk ticket (admin editor, cron).
	$post_id = isset( $query->query_vars['post_id'] ) ? (int) $query->query_vars['post_id'] : 0;
	if ( $post_id && 'helpdesk_ticket' === get_post_type( $post_id ) ) {
		return $clauses;
	}
	// Don't exclude when the query explicitly requests helpdesk replies (client portal).
	$requested_type = isset( $query->query_vars['type'] ) ? $query->query_vars['type'] : '';
	if ( 'helpdesk_reply' === $requested_type ) {
		return $clauses;
	}
	// Exclude comments on helpdesk_ticket posts by post type — works regardless
	// of whether comment_type was migrated.
	$clauses['where'] .= $wpdb->prepare(
		" AND {$wpdb->comments}.comment_post_ID NOT IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s )",
		'helpdesk_ticket'
	);
	return $clauses;
}

/** Result of swh_record_csat(): the per-ticket lock could not be taken, nothing was stored. */
const SWH_CSAT_BUSY = -1;
/** Result of swh_record_csat(): the write failed and no rating is on file. */
const SWH_CSAT_FAILED = -2;

/** Result of swh_record_csat(): the ticket was no longer closed once the lock was held, nothing was stored. */
const SWH_CSAT_NOT_CLOSED = -3;

/**
 * Takes the per-ticket (and per-site) database lock that a rating and a reopen share. Each successful call needs one
 * swh_csat_unlock().
 *
 * @since 4.3.0
 * @param int $ticket_id Ticket post ID.
 * @param int $timeout   Seconds to wait.
 * @return bool False on timeout or database error.
 */
function swh_csat_lock( int $ticket_id, int $timeout ): bool {
	global $wpdb;
	return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $wpdb->prefix . 'swh_csat_' . $ticket_id, $timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Releases the lock of swh_csat_lock().
 *
 * @since 4.3.0
 * @param int $ticket_id Ticket post ID.
 */
function swh_csat_unlock( int $ticket_id ): void {
	global $wpdb;
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $wpdb->prefix . 'swh_csat_' . $ticket_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Stores a ticket's CSAT rating once per closure and fires `swh_csat_submitted`.
 *
 * The first rating is final: a second one is refused and changes nothing. Leaving
 * Closed removes the rating (swh_set_ticket_status()), so the next closure can be
 * rated again.
 *
 * @since 4.2.3
 * @param int $ticket_id Ticket post ID.
 * @param int $rating    Rating, 1 to 5.
 * @return int 0 when this call stored the rating; 1 to 5 when a rating was already stored (that rating);
 *             SWH_CSAT_BUSY when the lock could not be taken (nothing stored); SWH_CSAT_FAILED when the
 *             write failed with no rating on file; SWH_CSAT_NOT_CLOSED when the ticket is not closed any more.
 */
function swh_record_csat( int $ticket_id, int $rating ): int {
	// add_post_meta( ..., true ) checks and then inserts, so two first ratings sent together
	// could both be stored. A database lock per ticket (and per site) makes them take turns.
	// A reopen holds the same lock until it has committed (swh_set_ticket_status()).
	if ( ! swh_csat_lock( $ticket_id, 5 ) ) {
		// Without the lock the one-rating rule cannot be kept, so nothing is stored.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; a rating was not stored.
		error_log( sprintf( 'SWH CSAT: could not take the rating lock for ticket %d.', $ticket_id ) );
		return SWH_CSAT_BUSY;
	}
	// The status may have changed since the caller looked: read it again, past this request's cache.
	wp_cache_delete( $ticket_id, 'post_meta' );
	$defs   = swh_get_defaults();
	$closed = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' );
	if ( swh_get_string_meta( $ticket_id, '_ticket_status' ) !== $closed ) {
		swh_csat_unlock( $ticket_id );
		return SWH_CSAT_NOT_CLOSED;
	}
	$added = add_post_meta( $ticket_id, '_ticket_csat', $rating, true );
	swh_csat_unlock( $ticket_id );
	if ( ! $added ) {
		wp_cache_delete( $ticket_id, 'post_meta' );
		$kept = get_post_meta( $ticket_id, '_ticket_csat', true );
		if ( is_scalar( $kept ) && (int) $kept >= 1 && (int) $kept <= 5 ) {
			return (int) $kept;
		}
		// No rating on file: the insert failed (database error or a filter), so this is not "already rated".
		return SWH_CSAT_FAILED;
	}
	/**
	 * Fires after a client submits a CSAT satisfaction rating for a closed ticket.
	 *
	 * Once per closure: a ticket that is already rated refuses a second rating, and
	 * reopening the ticket clears the rating.
	 *
	 * @since 3.7.0
	 * @param int $ticket_id Ticket post ID.
	 * @param int $rating    Submitted rating (1–5).
	 */
	do_action( 'swh_csat_submitted', $ticket_id, $rating );
	return 0;
}

/**
 * Handles the AJAX request to submit a CSAT satisfaction rating after a ticket is closed.
 *
 * @see swh_submit_csat_ajax()
 */
add_action( 'wp_ajax_swh_submit_csat', 'swh_submit_csat_ajax' );
add_action( 'wp_ajax_nopriv_swh_submit_csat', 'swh_submit_csat_ajax' );
/**
 * Saves a CSAT rating (1–5) to ticket post meta after the client closes a ticket.
 *
 * Verifies a per-ticket nonce before writing. Responds with JSON.
 *
 * @return void Outputs JSON and exits.
 */
function swh_submit_csat_ajax() {
	$ticket_id = isset( $_POST['ticket_id'] ) && is_scalar( $_POST['ticket_id'] ) ? absint( $_POST['ticket_id'] ) : 0;
	$rating    = isset( $_POST['rating'] ) && is_scalar( $_POST['rating'] ) ? absint( $_POST['rating'] ) : 0;
	$nonce     = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

	if ( ! $ticket_id || $rating < 1 || $rating > 5 || ! wp_verify_nonce( $nonce, 'swh_csat_' . $ticket_id ) ) {
		wp_send_json_error( array( 'message' => 'Invalid request.' ), 400 );
	}

	$post = get_post( $ticket_id );
	if ( ! $post || 'helpdesk_ticket' !== $post->post_type ) {
		wp_send_json_error( array( 'message' => 'Invalid ticket.' ), 400 );
	}

	$defs          = swh_get_defaults();
	$closed_status = swh_get_string_option( 'swh_closed_status', is_string( $defs['swh_closed_status'] ) ? $defs['swh_closed_status'] : '' );
	$ticket_status = swh_get_string_meta( $ticket_id, '_ticket_status' );
	if ( $ticket_status !== $closed_status ) {
		wp_send_json_error( array( 'message' => __( 'Ticket is not closed.', 'simple-wp-helpdesk' ) ), 400 );
	}

	$stored = swh_record_csat( $ticket_id, $rating );
	if ( SWH_CSAT_NOT_CLOSED === $stored ) {
		wp_send_json_error( array( 'message' => __( 'Ticket is not closed.', 'simple-wp-helpdesk' ) ), 400 );
	}
	if ( SWH_CSAT_BUSY === $stored ) {
		wp_send_json_error( array( 'message' => __( 'Please try again in a moment.', 'simple-wp-helpdesk' ) ), 503 );
	}
	if ( SWH_CSAT_FAILED === $stored ) {
		wp_send_json_error( array( 'message' => __( 'Your rating could not be saved. Please try again.', 'simple-wp-helpdesk' ) ), 500 );
	}
	if ( 0 !== $stored ) {
		wp_send_json_error(
			array(
				'message' => __( 'This ticket has already been rated.', 'simple-wp-helpdesk' ),
				'rating'  => $stored,
			),
			409
		);
	}
	wp_send_json_success();
}

/**
 * Excludes helpdesk ticket comments from the site's comment RSS feed.
 *
 * @see swh_exclude_helpdesk_from_feed()
 */
add_filter( 'comment_feed_where', 'swh_exclude_helpdesk_from_feed', 10, 2 );
/**
 * Excludes helpdesk ticket comments from the site's comment RSS feed.
 *
 * @param string           $where The WHERE clause for the comment feed query.
 * @param WP_Comment_Query $query The comment query object (not used directly).
 * @return string Modified WHERE clause.
 */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature requires $query; not needed here.
function swh_exclude_helpdesk_from_feed( $where, $query ) {
	global $wpdb;
	$where .= $wpdb->prepare(
		" AND {$wpdb->comments}.comment_post_ID NOT IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = %s )",
		'helpdesk_ticket'
	);
	return $where;
}
