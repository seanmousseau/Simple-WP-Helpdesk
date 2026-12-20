<?php
/**
 * Site Health test: tickets whose attachment list was damaged.
 *
 * The retention jobs and the ticket delete helper record a damaged list in the option
 * `swh_damaged_attachment_lists` (see swh_record_damaged_attachment_list()). This test reads
 * it. Site Health itself decides who may see the page; nothing here widens that, and the only
 * write is the pruning of this plugin's own option.
 *
 * @package Simple_WP_Helpdesk
 * @since   4.2.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the test to Site Health.
 *
 * @since 4.2.3
 * @param array<string, mixed> $tests Site Health tests.
 * @return array<string, mixed>
 */
function swh_register_site_health_tests( array $tests ): array {
	$direct = isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array();

	$direct['swh_damaged_attachment_lists'] = array(
		'label' => __( 'Helpdesk attachment lists', 'simple-wp-helpdesk' ),
		'test'  => 'swh_site_health_damaged_lists',
	);
	$tests['direct']                        = $direct;
	return $tests;
}
add_filter( 'site_status_tests', 'swh_register_site_health_tests' );

/**
 * Tells whether the attachment lists of a ticket can be read now, without logging.
 *
 * @since 4.2.3
 * @param int $ticket_id Ticket post ID.
 * @return bool|null True when every stored list is readable, false when one is damaged, null
 *                   when the ticket and its replies have no list at all.
 * @throws RuntimeException When the database fails.
 */
function swh_attachment_lists_readable( int $ticket_id ): ?bool {
	global $wpdb;
	$values = array_merge(
		swh_deletion_query( (string) $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_ticket_attachments', '_ticket_attachment_url')", $ticket_id ) ),
		swh_deletion_query( (string) $wpdb->prepare( "SELECT m.meta_value FROM {$wpdb->commentmeta} m INNER JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE c.comment_post_ID = %d AND m.meta_key IN ('_attachments', '_attachment_url')", $ticket_id ) )
	);
	if ( array() === $values ) {
		return null;
	}
	foreach ( $values as $value ) {
		if ( null === swh_read_file_urls( $value ) ) {
			return false;
		}
	}
	return true;
}

/**
 * The Site Health result: tickets whose attachment list was damaged.
 *
 * Each listed ticket that still exists is read again, and an entry whose lists are readable
 * again is dropped. An entry whose list is gone (retention removed it) or whose ticket was deleted expires
 * after 90 days; one whose list is still damaged stays.
 *
 * @since 4.2.3
 * @return array<string, mixed> Site Health result.
 */
function swh_site_health_damaged_lists(): array {
	$result = array(
		'label'       => __( 'Helpdesk attachment lists', 'simple-wp-helpdesk' ),
		'status'      => 'good',
		'badge'       => array(
			'label' => __( 'Helpdesk', 'simple-wp-helpdesk' ),
			'color' => 'blue',
		),
		'description' => '<p>' . esc_html__( 'No attachment list is known to be damaged.', 'simple-wp-helpdesk' ) . '</p>',
		'actions'     => '',
		'test'        => 'swh_damaged_attachment_lists',
	);

	$stored = get_option( 'swh_damaged_attachment_lists', array() );
	$kept   = array();
	foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['ticket_id'], $entry['at'] ) ) {
			continue;
		}
		$ticket_id = (int) $entry['ticket_id'];
		if ( ! empty( $entry['deleted'] ) ) {
			if ( (int) $entry['at'] > time() - 90 * DAY_IN_SECONDS ) {
				$kept[] = $entry;
			}
			continue;
		}
		$ticket = get_post( $ticket_id );
		if ( ! $ticket instanceof WP_Post || 'helpdesk_ticket' !== $ticket->post_type ) {
			continue;
		}
		try {
			$readable = swh_attachment_lists_readable( $ticket_id );
			// Readable again: done. No list left (retention removed it): nothing to re-read, so it expires like a deleted ticket.
			if ( true === $readable || ( null === $readable && (int) $entry['at'] <= time() - 90 * DAY_IN_SECONDS ) ) {
				continue;
			}
		} catch ( RuntimeException $e ) {
			// The database could not answer. The entry stays and the next visit asks again.
			unset( $e );
		}
		$kept[] = $entry;
	}
	if ( is_array( $stored ) && $kept !== $stored ) {
		update_option( 'swh_damaged_attachment_lists', $kept, false );
	}
	if ( array() === $kept ) {
		return $result;
	}

	$items = '';
	foreach ( $kept as $entry ) {
		$ticket_id = (int) $entry['ticket_id'];
		/* translators: %d: ticket ID */
		$name = esc_html( sprintf( __( 'Ticket #%d', 'simple-wp-helpdesk' ), $ticket_id ) );
		$link = empty( $entry['deleted'] ) ? get_edit_post_link( $ticket_id ) : null;
		if ( is_string( $link ) && '' !== $link ) {
			$items .= '<li><a href="' . esc_url( $link ) . '">' . $name . '</a></li>';
		} else {
			$items .= '<li>' . $name . ( empty( $entry['deleted'] ) ? '' : ' ' . esc_html__( '(deleted)', 'simple-wp-helpdesk' ) ) . '</li>';
		}
	}
	$result['status']      = 'recommended';
	$result['description'] = '<p>' . esc_html__( 'An attachment list of these tickets was damaged and could not be read. Their files may remain in the uploads folder.', 'simple-wp-helpdesk' ) . '</p><ul>' . $items . '</ul>'
		. '<p>' . esc_html__( 'Check the uploads/swh-helpdesk folder for files that belong to these tickets.', 'simple-wp-helpdesk' ) . '</p>';
	return $result;
}
