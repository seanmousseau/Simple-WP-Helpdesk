/**
 * Reports v2 progressive enhancement.
 *
 * - Persists selected range in localStorage (swh_reports_range).
 * - Re-fetches each report when range changes.
 * - Paints delta chips on each card (good/bad/neutral coloring per report type).
 * - Wires drill-down click handlers: chart segment → inbox URL hash navigation.
 */

import './style.scss';

const STORAGE_KEY = 'swh_reports_range';
const PRESETS = {
	'7d': () => ( { start: daysAgo( 7 ), end: today(), mode: 'shift' } ),
	'30d': () => ( { start: daysAgo( 30 ), end: today(), mode: 'shift' } ),
	'90d': () => ( { start: daysAgo( 90 ), end: today(), mode: 'shift' } ),
	ytd: () => ( { start: yearStart(), end: today(), mode: 'ytd' } ),
};

// Report types where a lower number is better (green on a decrease). Everything
// else (total and weekly volume) stays neutral grey whichever way it moves.
const LOWER_IS_BETTER = [
	'avg_resolution_time',
	'first_response_time',
	'status_breakdown',
];

// A change smaller than this many percent reads as "no change".
const NO_CHANGE_PCT = 0.05;

const today = () => new Date().toISOString().slice( 0, 10 );
const daysAgo = ( n ) => {
	const d = new Date();
	d.setUTCDate( d.getUTCDate() - n );
	return d.toISOString().slice( 0, 10 );
};
const yearStart = () => new Date().toISOString().slice( 0, 4 ) + '-01-01';

const getSavedRange = () => {
	try {
		return JSON.parse( localStorage.getItem( STORAGE_KEY ) || 'null' );
	} catch {
		return null;
	}
};
const saveRange = ( range ) => {
	try {
		localStorage.setItem( STORAGE_KEY, JSON.stringify( range ) );
	} catch {
		// Silently ignore storage errors (private browsing, quota exceeded).
	}
};

const deltaArrow = ( pct ) => {
	if ( pct > 0 ) {
		return '↑';
	}
	if ( pct < 0 ) {
		return '↓';
	}
	return '→';
};

const getI18n = () => ( window.swhReports && window.swhReports.i18n ) || {};

const directionClass = ( key, pct ) => {
	if (
		typeof pct !== 'number' ||
		! Number.isFinite( pct ) ||
		Math.abs( pct ) < NO_CHANGE_PCT ||
		! LOWER_IS_BETTER.includes( key )
	) {
		return 'is-neutral';
	}
	return pct < 0 ? 'is-good' : 'is-bad';
};

const fetchReport = async ( type, range ) => {
	const url =
		( window.swhReports && window.swhReports.ajaxUrl ) ||
		window.ajaxurl ||
		'/wp-admin/admin-ajax.php';
	const nonce = ( window.swhReports && window.swhReports.nonce ) || '';
	const params = new URLSearchParams( {
		action: 'swh_report_data',
		nonce,
		type,
		range_start: range.start,
		range_end: range.end,
		compare_to_prior: '1',
		// Pass range_mode so the PHP handler can use the correct prior-window
		// calculation (ytd = same period last year; shift = length-shifted window).
		range_mode: range.mode || 'shift',
	} );
	const response = await fetch( url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
		body: params.toString(),
	} );
	if ( ! response.ok ) {
		throw new Error( `HTTP ${ response.status }` );
	}
	const json = await response.json();
	if ( ! json.success ) {
		const i18n = getI18n();
		throw new Error( ( json.data && json.data.message ) || i18n.serverError || 'Server error' );
	}
	return json.data;
};

const setNoPriorData = ( slot ) => {
	slot.textContent = '— no prior data';
	slot.className = 'swh-report-delta is-neutral';
};

// Paint a chip: "<prefix>arrow pct%" plus hidden text saying whether the change
// is better, worse or none, so direction never rests on colour alone.
const paintChip = ( slot, key, pct, prefix = '' ) => {
	const cls = directionClass( key, pct );
	const i18n = getI18n();
	const same = Math.abs( pct ) < NO_CHANGE_PCT;
	let hidden = '';
	if ( same ) {
		hidden = i18n.delta_same || ' — no change';
	} else if ( cls === 'is-good' ) {
		hidden = i18n.delta_better || ' — better';
	} else if ( cls === 'is-bad' ) {
		hidden = i18n.delta_worse || ' — worse';
	}
	slot.textContent = `${ prefix }${ deltaArrow(
		same ? 0 : pct
	) } ${ Math.abs( pct ).toFixed( 1 ) }%`;
	if ( hidden ) {
		const sr = document.createElement( 'span' );
		sr.className = 'screen-reader-text';
		sr.textContent = hidden;
		slot.appendChild( sr );
	}
	slot.className = `swh-report-delta ${ cls }`;
};

const pctChange = ( current, prior ) =>
	prior === 0 ? null : ( ( current - prior ) / prior ) * 100;

// Sum of a status_breakdown map over exactly the statuses the Open KPI counts:
// everything except the closed and resolved statuses (swhReports.doneStatuses).
const openCount = ( counts ) => {
	const done = ( window.swhReports && window.swhReports.doneStatuses ) || [];
	return Object.entries( counts ).reduce(
		( sum, [ status, n ] ) =>
			done.includes( status ) ? sum : sum + ( Number( n ) || 0 ),
		0
	);
};

const sumOpened = ( weeks ) =>
	weeks.reduce( ( sum, w ) => sum + ( Number( w && w.opened ) || 0 ), 0 );

const renderDeltaChip = ( reportType, payload ) => {
	const slot = document.querySelector( `[data-delta-for="${ reportType }"]` );
	if ( ! slot ) {
		return;
	}

	const data = payload && payload.data;
	const prior = payload && payload.prior;
	let current = null;
	let before = null;
	let prefix = '';

	if ( typeof data === 'number' ) {
		current = data;
		before = typeof prior === 'number' ? prior : null;
	} else if ( Array.isArray( data ) ) {
		// weekly_trend: [ { week, opened, closed } ]; volume, so always neutral.
		prefix = `${ getI18n().opened || 'Opened' } `;
		current = sumOpened( data );
		before = Array.isArray( prior ) ? sumOpened( prior ) : null;
	} else if ( data && typeof data === 'object' && 'avg_seconds' in data ) {
		// avg_resolution_time / first_response_time: { avg_seconds, count }.
		current = data.avg_seconds;
		before =
			prior && typeof prior === 'object' && 'avg_seconds' in prior
				? prior.avg_seconds
				: null;
	} else if ( data && typeof data === 'object' ) {
		// status_breakdown: { status: count }; compares the Open KPI's set.
		prefix = `${ getI18n().open || 'Open' } `;
		current = openCount( data );
		before =
			prior && typeof prior === 'object' && ! Array.isArray( prior )
				? openCount( prior )
				: null;
	}

	const pct =
		current === null || before === null
			? null
			: pctChange( current, before );
	if ( pct === null ) {
		setNoPriorData( slot );
		return;
	}
	paintChip( slot, reportType, pct, prefix );
};

const getPriorSpan = () => document.querySelector( '[data-prior]' );
const getCurrentSpan = () => document.querySelector( '[data-current]' );

const KPI_IDS = [ 'total', 'open', 'resolution', 'first-response', 'csat' ];

// Mark a report as loading: KPI skeletons + aria-busy on the grid, aria-busy
// on a card. Cleared by the swh-reports.js renderer when the event arrives.
const markLoading = ( type, card ) => {
	if ( type === 'kpi' ) {
		const grid = document.getElementById( 'swh-kpi-grid' );
		if ( grid ) {
			grid.setAttribute( 'aria-busy', 'true' );
		}
		KPI_IDS.forEach( ( id ) => {
			const skel = document.getElementById( `swh-kpi-${ id }-skeleton` );
			const val = document.getElementById( `swh-kpi-${ id }` );
			if ( skel ) {
				skel.removeAttribute( 'hidden' );
			}
			if ( val ) {
				val.setAttribute( 'hidden', '' );
			}
		} );
		const csatCount = document.getElementById( 'swh-kpi-csat-count' );
		if ( csatCount ) {
			csatCount.setAttribute( 'hidden', '' );
		}
	} else if ( card ) {
		card.setAttribute( 'aria-busy', 'true' );
	}
};

// Bumped by every refreshAll(); a response from an older generation is dropped
// so a slow 7d reply can't overwrite a newer 90d paint or clear its aria-busy.
let generation = 0;

// Single fetcher for the page: swh-reports.js only renders what this
// dispatches (detail = { type, payload }; payload is the server envelope or
// { __error }).
const refreshReport = async ( type, card, range, priSpan, gen ) => {
	markLoading( type, card );
	let payload;
	try {
		payload = await fetchReport( type, range );
		if ( gen !== generation ) {
			return;
		}
	} catch ( err ) {
		if ( gen !== generation ) {
			return;
		}
		// eslint-disable-next-line no-console
		console.error( '[swh-reports] report fetch failed', { type, err } );
		const i18n = ( window.swhReports && window.swhReports.i18n ) || {};
		payload = {
			__error:
				( err && err.message ) ||
				i18n.requestFailed ||
				'Request failed.',
		};
	}
	if ( ! payload.__error ) {
		// A chip failure must not stop the chart/tile render below.
		try {
			renderDeltaChip( type, payload );
			if ( payload.prior_range && priSpan ) {
				priSpan.textContent = `${ payload.prior_range.start } → ${ payload.prior_range.end }`;
			}
		} catch ( err ) {
			// eslint-disable-next-line no-console
			console.error( '[swh-reports] delta chip failed', { type, err } );
		}
	}
	document.dispatchEvent(
		new CustomEvent( 'swh:report-refresh', { detail: { type, payload } } )
	);
};

const refreshAll = async ( range ) => {
	const gen = ++generation;
	const cards = Array.from(
		document.querySelectorAll( '.swh-report-card[data-report-type]' )
	);
	const curSpan = getCurrentSpan();
	const priSpan = getPriorSpan();
	if ( curSpan ) {
		curSpan.textContent = `${ range.start } → ${ range.end }`;
	}
	if ( priSpan ) {
		priSpan.textContent = '…';
	}

	await Promise.all( [
		refreshReport( 'kpi', null, range, priSpan, gen ),
		...cards.map( ( card ) =>
			refreshReport(
				card.getAttribute( 'data-report-type' ),
				card,
				range,
				priSpan,
				gen
			)
		),
	] );
};

const setActiveRange = ( key, range ) => {
	document.querySelectorAll( '.swh-range-btn' ).forEach( ( b ) => {
		b.classList.toggle(
			'is-active',
			b.getAttribute( 'data-range' ) === key
		);
	} );
	const custom = document.querySelector( '.swh-range-custom' );
	if ( custom ) {
		custom.hidden = key !== 'custom';
	}
	refreshAll( range ).catch( ( err ) => {
		// eslint-disable-next-line no-console
		console.error( '[swh-reports] refresh failed', err );
	} );
};

const wireRangeSelector = () => {
	document.querySelectorAll( '.swh-range-btn' ).forEach( ( btn ) => {
		btn.addEventListener( 'click', () => {
			const key = btn.getAttribute( 'data-range' );
			if ( ! key ) {
				return;
			}
			if ( key === 'custom' ) {
				setActiveRange( key, getSavedRange() || PRESETS[ '30d' ]() );
				return;
			}
			const preset = PRESETS[ key ];
			const range = preset ? preset() : PRESETS[ '30d' ]();
			saveRange( { ...range, preset: key } );
			setActiveRange( key, range );
		} );
	} );

	const applyBtn = document.querySelector( '.swh-range-apply' );
	if ( applyBtn ) {
		applyBtn.addEventListener( 'click', () => {
			const fromEl = document.querySelector( '.swh-range-from' );
			const toEl = document.querySelector( '.swh-range-to' );
			const start = fromEl ? fromEl.value : '';
			const end = toEl ? toEl.value : '';
			if ( ! start || ! end ) {
				return;
			}
			const range = { start, end, mode: 'shift' };
			saveRange( { ...range, preset: 'custom' } );
			setActiveRange( 'custom', range );
		} );
	}
};

const wireDrillDown = () => {
	document
		.querySelectorAll(
			'.swh-report-card[data-filter-key] [data-clickable="1"]'
		)
		.forEach( ( chart ) => {
			chart.addEventListener( 'click', ( e ) => {
				const card = chart.closest(
					'.swh-report-card[data-filter-key]'
				);
				if ( ! card ) {
					return;
				}
				const targetEl = e.target.closest( '[data-filter-value]' );
				const filterValue = targetEl
					? targetEl.getAttribute( 'data-filter-value' )
					: null;
				if ( ! filterValue ) {
					return;
				}
				const filterKey = card.getAttribute( 'data-filter-key' );
				const range = getSavedRange() || PRESETS[ '30d' ]();
				const hash = `#filter=${ filterKey }:${ filterValue }&range_start=${ range.start }&range_end=${ range.end }`;
				const fallbackBase = window.location.pathname.replace(
					/\/wp-admin\/.*/,
					'/wp-admin/'
				);
				const inboxUrl =
					( window.swhReports && window.swhReports.inboxUrl ) ||
					fallbackBase + 'edit.php?post_type=helpdesk_ticket';
				window.location.assign( inboxUrl + hash );
			} );
		} );
};

const init = () => {
	if ( ! document.querySelector( '.swh-reports-range-bar' ) ) {
		return;
	}
	wireRangeSelector();
	wireDrillDown();

	// Initial fetch using saved or default range.
	const saved = getSavedRange();
	const initialKey = ( saved && saved.preset ) || '30d';
	if ( initialKey === 'custom' && saved ) {
		const fromEl = document.querySelector( '.swh-range-from' );
		const toEl = document.querySelector( '.swh-range-to' );
		if ( fromEl ) {
			fromEl.value = saved.start;
		}
		if ( toEl ) {
			toEl.value = saved.end;
		}
		setActiveRange( 'custom', saved );
	} else {
		const preset = PRESETS[ initialKey ];
		setActiveRange( initialKey, preset ? preset() : PRESETS[ '30d' ]() );
	}
};

// Pure helpers exposed for the Playwright suite (no JS unit runner here).
window.swhReportsV2 = { directionClass, LOWER_IS_BETTER };

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
