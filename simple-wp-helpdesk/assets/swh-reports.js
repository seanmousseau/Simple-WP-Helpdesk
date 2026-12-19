/**
 * Simple WP Helpdesk — reporting dashboard charts.
 *
 * Renders report payloads onto the Reports admin page. This file never
 * fetches: the reports-v2 bundle owns the range bar and the swh_report_data
 * requests, then dispatches `swh:report-refresh` on `document` with
 * detail = { type, payload }, where payload is { data, range, prior,
 * prior_range } or { __error: string }.
 *
 * @since 3.0.0
 * @package Simple_WP_Helpdesk
 */

/* global Chart, swhReports */

document.addEventListener( 'DOMContentLoaded', function () {
	if ( typeof swhReports === 'undefined' || typeof Chart === 'undefined' ) {
		return;
	}

	/**
	 * Formats a duration in seconds as a human-readable string ("2h 14m").
	 *
	 * @param {number} seconds - Duration in seconds.
	 * @returns {string} Formatted duration.
	 */
	function formatDuration( seconds ) {
		if ( ! seconds || seconds <= 0 ) {
			return 'N/A';
		}
		var h = Math.floor( seconds / 3600 );
		var m = Math.floor( ( seconds % 3600 ) / 60 );
		return ( h > 0 ? h + 'h ' : '' ) + m + 'm';
	}

	var i18n = swhReports.i18n || {};
	var kpiIds = [ 'total', 'open', 'resolution', 'first-response', 'csat' ];

	/**
	 * Shows the empty-state placeholder and hides the canvas for a chart.
	 *
	 * @param {HTMLElement} canvas  - The chart canvas element.
	 * @param {HTMLElement} emptyEl - The empty-state paragraph element.
	 */
	function hideChartSkeleton( canvas ) {
		if ( ! canvas ) { return; }
		var skel = document.getElementById( canvas.id + '-skeleton' );
		if ( skel ) { skel.setAttribute( 'hidden', '' ); }
	}

	/**
	 * Shows the empty-state placeholder and hides the canvas for a chart.
	 * Restores the original empty text if an error message replaced it.
	 *
	 * @param {HTMLElement} canvas  - The chart canvas element.
	 * @param {HTMLElement} emptyEl - The empty-state paragraph element.
	 */
	function showEmpty( canvas, emptyEl ) {
		hideChartSkeleton( canvas );
		if ( canvas ) { canvas.hidden = true; }
		if ( emptyEl ) {
			if ( emptyEl.hasAttribute( 'data-original-text' ) ) {
				emptyEl.textContent = emptyEl.getAttribute( 'data-original-text' );
			}
			emptyEl.hidden = false;
		}
	}

	function showError( canvas, emptyEl, message ) {
		hideChartSkeleton( canvas );
		if ( canvas ) { canvas.hidden = true; }
		if ( emptyEl ) {
			if ( ! emptyEl.hasAttribute( 'data-original-text' ) ) {
				emptyEl.setAttribute( 'data-original-text', emptyEl.textContent );
			}
			emptyEl.hidden = false;
			emptyEl.textContent = message || i18n.loadError || 'Could not load report data.';
		}
	}

	function hideKpiSkeleton() {
		var errEl = document.getElementById( 'swh-kpi-error' );
		if ( errEl ) { errEl.hidden = true; }
		var grid = document.getElementById( 'swh-kpi-grid' );
		if ( grid ) { grid.setAttribute( 'aria-busy', 'false' ); }
		kpiIds.forEach( function ( id ) {
			var skel = document.getElementById( 'swh-kpi-' + id + '-skeleton' );
			var val  = document.getElementById( 'swh-kpi-' + id );
			if ( skel ) { skel.setAttribute( 'hidden', '' ); }
			if ( val )  { val.removeAttribute( 'hidden' ); }
		} );
		var csatCount = document.getElementById( 'swh-kpi-csat-count' );
		if ( csatCount ) { csatCount.removeAttribute( 'hidden' ); }
	}

	/**
	 * Fills the Satisfaction tile and shows it only while ratings exist in the
	 * range (it renders visible when CSAT is on, hidden when off).
	 *
	 * @param {Object} data - KPI payload with csat_avg and csat_count.
	 */
	function renderCsat( data ) {
		var val   = document.getElementById( 'swh-kpi-csat' );
		var cnt   = document.getElementById( 'swh-kpi-csat-count' );
		var card  = document.getElementById( 'swh-kpi-csat-card' );
		var count = Number( data.csat_count ) || 0;
		if ( ! val || ! cnt ) { return; }
		var valText;
		var cntText;
		if ( count > 0 ) {
			valText = ( i18n.csat_value || '%s / 5' ).replace( '%s', Number( data.csat_avg ).toFixed( 1 ) );
			var tpl = count === 1 ? ( i18n.csat_count_one || '%d rating' ) : ( i18n.csat_count_other || '%d ratings' );
			cntText = tpl.replace( '%d', count );
			if ( card ) { card.hidden = false; }
		} else {
			valText = '\u2014';
			cntText = i18n.csat_none || 'No ratings yet';
			// Hidden with CSAT off, visible (and empty) with CSAT on.
			if ( card && card.dataset.csatEnabled !== '1' ) { card.hidden = true; }
		}
		val.textContent = valText;
		cnt.textContent = cntText;
		announce( 'csat', valText + ', ' + cntText );
	}

	function announce( metricKey, displayValue ) {
		if ( ! window.swhAnnounce ) { return; }
		var liveWrap = document.querySelector( '[data-metric="' + metricKey + '"]' );
		if ( liveWrap ) {
			window.swhAnnounce( liveWrap, String( displayValue ) );
		}
	}

	function setBusy( type, busy ) {
		var card = document.querySelector( '.swh-report-card[data-report-type="' + type + '"]' );
		if ( card ) { card.setAttribute( 'aria-busy', busy ? 'true' : 'false' ); }
	}

	// Chart instances are kept so a range change updates in place instead of
	// stacking a second chart on the canvas.
	var charts = {};

	/**
	 * Creates the chart on first use, then updates its data in place.
	 *
	 * @param {string}      key    - Chart registry key.
	 * @param {HTMLElement} ctx    - Canvas element.
	 * @param {Object}      config - Chart.js configuration.
	 */
	function paintChart( key, ctx, config ) {
		ctx.hidden = false;
		var chart = charts[ key ];
		if ( chart ) {
			chart.data = config.data;
			chart.update();
			return;
		}
		charts[ key ] = new Chart( ctx, config );
	}

	function renderKpi( data ) {
		hideKpiSkeleton();
		var total = document.getElementById( 'swh-kpi-total' );
		var open  = document.getElementById( 'swh-kpi-open' );
		var res   = document.getElementById( 'swh-kpi-resolution' );
		var frt   = document.getElementById( 'swh-kpi-first-response' );
		if ( total ) { total.textContent = data.total; announce( 'total', data.total ); }
		if ( open )  { open.textContent  = data.open; announce( 'open', data.open ); }
		if ( res )   {
			var resVal = formatDuration( data.avg_resolution );
			res.textContent = resVal;
			announce( 'resolution', resVal );
		}
		if ( frt )   {
			var frtVal = formatDuration( data.avg_first_response );
			frt.textContent = frtVal;
			announce( 'first-response', frtVal );
		}
		renderCsat( data );
	}

	function renderStatus( data ) {
		var ctx     = document.getElementById( 'swh-chart-status' );
		var emptyEl = document.getElementById( 'swh-chart-status-empty' );
		var skel    = document.getElementById( 'swh-chart-status-skeleton' );
		if ( skel ) { skel.setAttribute( 'hidden', '' ); }
		var isEmpty = ! data || ! Object.keys( data ).length || Object.values( data ).every( function ( v ) { return v === 0; } );
		if ( ! ctx || isEmpty ) { showEmpty( ctx, emptyEl ); return; }
		if ( emptyEl ) { emptyEl.hidden = true; }
		var labels = Object.keys( data );
		paintChart( 'status', ctx, {
			type: 'doughnut',
			data: {
				labels: labels,
				datasets: [ { data: labels.map( function ( k ) { return data[ k ]; } ) } ],
			},
			options: { plugins: { legend: { position: 'bottom' } } },
		} );
	}

	function renderTrend( data ) {
		var ctx     = document.getElementById( 'swh-chart-trend' );
		var emptyEl = document.getElementById( 'swh-chart-trend-empty' );
		var skel    = document.getElementById( 'swh-chart-trend-skeleton' );
		if ( skel ) { skel.setAttribute( 'hidden', '' ); }
		if ( ! ctx || ! Array.isArray( data ) || ! data.length ) { showEmpty( ctx, emptyEl ); return; }
		if ( emptyEl ) { emptyEl.hidden = true; }
		paintChart( 'trend', ctx, {
			type: 'bar',
			data: {
				labels: data.map( function ( d ) { return d.week; } ),
				datasets: [
					{ label: i18n.opened || 'Opened', data: data.map( function ( d ) { return d.opened; } ), backgroundColor: '#0073aa' },
					{ label: i18n.closed || 'Closed', data: data.map( function ( d ) { return d.closed; } ), backgroundColor: '#00a32a' },
				],
			},
			options: { plugins: { legend: { position: 'bottom' } }, scales: { x: { stacked: false } } },
		} );
	}

	function renderAverage( elId, data ) {
		var el = document.getElementById( elId );
		if ( ! el ) { return; }
		el.textContent = data ? formatDuration( data.avg_seconds ) + ( data.count ? ' (' + data.count + ' tickets)' : '' ) : 'N/A';
	}

	/**
	 * Renders one report payload. Reads payload.data only.
	 *
	 * @param {string} type    - Report type key.
	 * @param {Object} payload - { data, range, prior, prior_range } or { __error }.
	 */
	function render( type, payload ) {
		var failed = ! payload || payload.__error;
		var message = ( payload && typeof payload.__error === 'string' ) ? payload.__error : null;
		var data = failed ? null : payload.data;
		switch ( type ) {
			case 'kpi':
				if ( failed ) {
					hideKpiSkeleton();
					var kpiErr = document.getElementById( 'swh-kpi-error' );
					if ( kpiErr ) { kpiErr.textContent = message || i18n.loadError || 'Could not load report data.'; kpiErr.hidden = false; }
				} else { renderKpi( data ); }
				break;
			case 'status_breakdown':
				if ( failed ) {
					showError( document.getElementById( 'swh-chart-status' ), document.getElementById( 'swh-chart-status-empty' ), message );
				} else {
					renderStatus( data );
				}
				break;
			case 'weekly_trend':
				if ( failed ) {
					showError( document.getElementById( 'swh-chart-trend' ), document.getElementById( 'swh-chart-trend-empty' ), message );
				} else {
					renderTrend( data );
				}
				break;
			case 'avg_resolution_time':
				renderAverage( 'swh-avg-resolution', failed ? null : data );
				break;
			case 'first_response_time':
				renderAverage( 'swh-avg-first-response', failed ? null : data );
				break;
			default:
				return;
		}
		setBusy( type, false );
	}

	document.addEventListener( 'swh:report-refresh', function ( e ) {
		if ( e.detail && e.detail.type ) {
			render( e.detail.type, e.detail.payload );
		}
	} );
} );
