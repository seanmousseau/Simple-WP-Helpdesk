// util/bulk-action.js
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Text for the alert shown when some tickets were skipped. Tickets refused
 * for an invalid value carry a server message; the rest were concurrent edits.
 *
 * @param {Array<{id: number, error?: string, message?: string}>} conflicts Skipped tickets.
 * @return {string} Alert text.
 */
export const describeSkipped = ( conflicts ) => {
	const refused = conflicts.filter( ( c ) => c.message );
	const concurrent = conflicts.filter( ( c ) => ! c.message );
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
				refused.map( ( c ) => `#${ c.id }: ${ c.message }` ).join( '\n' )
		);
	}
	return parts.join( '\n\n' );
};

/**
 * Dispatch a bulk action across selected tickets. Server applies optimistic
 * concurrency per ticket via TicketVersion::check(); response separates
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
