// util/bulk-action.js
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Text for one skipped ticket that was refused. A server message wins; otherwise
 * the reason comes from the error code.
 *
 * @param {{id: number, error?: string, message?: string}} conflict Skipped ticket.
 * @return {string} One line.
 */
const describeRefused = ( conflict ) => {
	let reason = conflict.message;
	if ( ! reason && conflict.error === 'not_found' ) {
		reason = __( 'The ticket no longer exists.', 'simple-wp-helpdesk' );
	} else if ( ! reason && conflict.error === 'forbidden' ) {
		reason = __(
			'You are not allowed to edit this ticket.',
			'simple-wp-helpdesk'
		);
	} else if ( ! reason && conflict.error === 'server_error' ) {
		// Older responses carry no message for a database error.
		reason = __(
			'The ticket could not be updated because of a database error. Try again.',
			'simple-wp-helpdesk'
		);
	} else if ( ! reason ) {
		reason = __( 'The ticket was not changed.', 'simple-wp-helpdesk' );
	}
	return `#${ conflict.id }: ${ reason }`;
};

/**
 * Text for the alert shown when some tickets were skipped. Only an entry without
 * an error code is a concurrent edit (a version mismatch). The others were
 * refused: a deleted ticket, one the user cannot edit, or an invalid value.
 *
 * @param {Array<{id: number, error?: string, message?: string}>} conflicts Skipped tickets.
 * @return {string} Alert text.
 */
export const describeSkipped = ( conflicts ) => {
	const concurrent = conflicts.filter( ( c ) => ! c.error );
	const refused = conflicts.filter( ( c ) => c.error );
	const parts = [];
	if ( concurrent.length ) {
		parts.push(
			__(
				'Some tickets had concurrent updates and were skipped.',
				'simple-wp-helpdesk'
			) +
				'\n' +
				concurrent.map( ( c ) => `#${ c.id }` ).join( ', ' )
		);
	}
	if ( refused.length ) {
		parts.push(
			__( 'Some tickets were not changed:', 'simple-wp-helpdesk' ) +
				'\n' +
				refused.map( describeRefused ).join( '\n' )
		);
	}
	return parts.join( '\n\n' );
};

/**
 * Dispatch a bulk action across selected tickets. Server applies optimistic
 * concurrency per ticket via TicketVersion::claim(); response separates
 * succeeded ids from conflicts.
 *
 * @param {string}   action     One of: status, assign, priority, tag, close.
 * @param {Object}   params     Action params (e.g. { status: 'resolved' }).
 * @param {number[]} ticketIds  Selected ticket ids (max 200).
 * @param {Object}   versionMap { [id]: version } — caller-supplied current versions.
 * @return {Promise<{ succeeded: number[], conflicts: Array<{id, version_now}> }>} Bulk result with succeeded ids and conflict objects.
 */
export const dispatchBulk = async ( action, params, ticketIds, versionMap ) => {
	if ( ! ticketIds.length ) {
		return { succeeded: [], conflicts: [] };
	}
	if ( ticketIds.length > 200 ) {
		throw new Error(
			`Bulk capped at 200 tickets (got ${ ticketIds.length })`
		);
	}
	return apiFetch( {
		path: '/swh/v1/bulk-action',
		method: 'POST',
		data: {
			action,
			params,
			ticket_ids: ticketIds,
			version_map: versionMap,
		},
	} );
};
