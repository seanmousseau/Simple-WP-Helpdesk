/**
 * Simple WP Helpdesk — outbound webhook management UI.
 *
 * v4.2.0 (#371 UI, #376 test ping). Draws the webhook table and runs the add/edit
 * form, the test button, pause and resume, delete, the new-secret flow and the
 * auto-pause threshold against the `swh_webhook_*` admin-AJAX endpoints.
 *
 * v4.2.0 (#375) adds the delivery log: each webhook row has a Deliveries button that
 * opens a table of its newest deliveries, loaded when it opens, with a Resend button
 * where a resend can work. The log holds no payload, headers or secret.
 *
 * Security invariants:
 *  - The signing secret exists only in a closure variable and the readonly input of
 *    the secret modal while it is open. It is wiped on close and never stored in the
 *    page, `localStorage`, `sessionStorage` or `window`.
 *  - Everything an admin typed (label, URL) is shown with textContent or an
 *    element property. There is no innerHTML.
 *  - The nonce and URLs come from the localized `swhWebhooks` global.
 *
 * Accessibility: one request runs at a time and every control is disabled while it
 * does; results go to a polite live region as well as a toast; modals trap focus,
 * close on Escape and return focus to the control that opened them.
 *
 * @since 4.2.0
 * @package Simple_WP_Helpdesk
 */

/* global swhWebhooks, swhToast */

( function () {
	'use strict';

	if ( typeof swhWebhooks === 'undefined' ) {
		return;
	}

	var i18n = swhWebhooks.i18n || {};

	/** Webhooks as last reported by the server, in table order. No secrets. */
	var rows = ( swhWebhooks.rows || [] ).slice();

	/** Result of the last test per webhook ID, until the page reloads. */
	var pings = {};

	/**
	 * The delivery log of each webhook, by ID, until the page reloads.
	 * `open` is whether its panel is shown; `state` is `loading`, `ready` or `error`;
	 * `rows` are the deliveries as the server reported them, with no body.
	 */
	var logs = {};

	/** True while a request runs. */
	var busy = false;

	/** `enabled` of the form when it was opened, or last followed its row. Only a change is sent. */
	var formEnabled = true;
	var formLabel   = '';
	var formUrl     = '';
	var formEvents  = '';

	/** Where focus goes when the running request ends. Controls are disabled until then, so they cannot take it. */
	var pendingFocus = null;

	/** The webhook being edited, or null when the form adds one. */
	var editing = null;

	/** Secret modal state. The secret is wiped on close. */
	var secretModal = { secret: null, copied: false, opener: null, session: 0 };

	/** Confirm modal state. */
	var confirmState = { onOk: null, opener: null };

	var refs = {};

	// ---------------------------------------------------------------------
	// Utilities
	// ---------------------------------------------------------------------

	function format( template, value ) {
		return typeof template === 'string' ? template.replace( /%[sd]/, function () {
			return String( value );
		} ) : '';
	}

	/**
	 * Create an element. Text goes in as textContent; attributes as attributes.
	 *
	 * @param {string} tag
	 * @param {Object} [attrs]
	 * @param {string} [text]
	 * @returns {Element}
	 */
	function el( tag, attrs, text ) {
		var node = document.createElement( tag );
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( key ) {
				if ( key === 'className' ) {
					node.className = attrs[ key ];
				} else {
					node.setAttribute( key, attrs[ key ] );
				}
			} );
		}
		if ( text !== undefined && text !== null ) {
			node.textContent = text;
		}
		return node;
	}

	function byId( id ) {
		return document.getElementById( id );
	}

	function findRow( id ) {
		for ( var i = 0; i < rows.length; i++ ) {
			if ( rows[ i ].id === id ) {
				return rows[ i ];
			}
		}
		return null;
	}

	function itemFor( id ) {
		var items = refs.table.querySelectorAll( 'tbody.swh-webhook-item' );
		for ( var i = 0; i < items.length; i++ ) {
			if ( items[ i ].getAttribute( 'data-swh-webhook-id' ) === id ) {
				return items[ i ];
			}
		}
		return null;
	}

	/**
	 * POST to admin-ajax. Resolves with { ok, status, body }; rejects on a network error.
	 *
	 * @param {string} action
	 * @param {Object} payload Values may be arrays, sent as `key[]`.
	 */
	function ajax( action, payload ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( '_nonce', swhWebhooks.nonce );
		Object.keys( payload || {} ).forEach( function ( key ) {
			var value = payload[ key ];
			if ( value === null || value === undefined ) {
				return;
			}
			if ( Array.isArray( value ) ) {
				// An empty list is still sent, so the server can tell "none" from "not sent".
				if ( value.length === 0 ) {
					body.append( key + '[]', '' );
				}
				value.forEach( function ( item ) {
					body.append( key + '[]', String( item ) );
				} );
				return;
			}
			body.append( key, String( value ) );
		} );
		return window.fetch( swhWebhooks.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		} ).then( function ( res ) {
			return res.json().then( function ( data ) {
				return { ok: res.ok, status: res.status, body: data };
			} );
		} );
	}

	/** Focus a control now, or when the running request ends if it is disabled until then. */
	function moveFocus( node ) {
		if ( busy ) {
			pendingFocus = node;
		} else {
			node.focus();
		}
	}

	/** A test result as one sentence: the message says what happened, a failure says it failed. */
	function pingLine( ping ) {
		return ping.outcome === 'delivered' ? ping.message : format( i18n.testFailed, ping.message );
	}

	function succeeded( res ) {
		return res.ok && res.body && res.body.success;
	}

	function errorData( res ) {
		return ( res.body && res.body.data ) || {};
	}

	/** Say it to screen readers. Clearing first makes a repeated message announce again. */
	function announce( message ) {
		refs.live.textContent = '';
		window.setTimeout( function () {
			refs.live.textContent = message;
		}, 50 );
	}

	function toast( message, type ) {
		if ( typeof swhToast === 'function' ) {
			swhToast( message, type );
			// The live region announces the result. Stop the toast announcing it a second time;
			// its text stays readable and its dismiss button stays reachable.
			var toasts = document.querySelectorAll( '.swh-toast' );
			var latest = toasts[ toasts.length - 1 ];
			if ( latest ) {
				latest.removeAttribute( 'role' );
				latest.removeAttribute( 'aria-live' );
				latest.removeAttribute( 'aria-atomic' );
			}
		}
	}

	function notifyOk( message ) {
		announce( message );
		toast( message, 'success' );
	}

	function notifyError( message ) {
		announce( message );
		toast( message, 'error' );
	}

	function notifyWarning( message ) {
		announce( message );
		toast( message, 'warning' );
	}

	/** The warnings of a success answer as one string, or ''. Plain text; it is never inserted as HTML. */
	function warningText( data ) {
		return ( ( data && data.warnings ) || [] ).map( function ( warning ) {
			return warning.message;
		} ).join( ' ' );
	}

	/** A success with warnings is announced and shown as a warning toast, so the warning is not missed. */
	function notifyWithWarnings( message, data ) {
		var extra = warningText( data );
		if ( extra ) {
			notifyWarning( message + ' ' + extra );
		} else {
			notifyOk( message );
		}
	}

	/**
	 * Run a request with every control disabled, then restore them and the focus.
	 * Ignored while another request runs, so enables and saves cannot overlap.
	 *
	 * @param {Function} work Returns a promise.
	 */
	function run( work ) {
		if ( busy ) {
			return Promise.resolve();
		}
		busy = true;
		var focused = document.activeElement;
		var marked  = [];
		Array.prototype.forEach.call( refs.section.querySelectorAll( 'button, input' ), function ( node ) {
			if ( ! node.disabled ) {
				node.disabled = true;
				marked.push( node );
			}
		} );
		[ refs.confirmCancel, refs.confirmOk ].forEach( function ( node ) {
			if ( ! node.disabled ) {
				node.disabled = true;
				marked.push( node );
			}
		} );
		refs.section.setAttribute( 'aria-busy', 'true' );

		function done() {
			busy = false;
			refs.section.removeAttribute( 'aria-busy' );
			marked.forEach( function ( node ) {
				node.disabled = false;
			} );
			// A disabled control drops focus to <body>. Put it where the flow wanted it, or back where it was.
			var target = pendingFocus;
			pendingFocus = null;
			if ( target && target.isConnected ) {
				target.focus();
			} else if ( focused && focused.isConnected && focused.offsetParent !== null && ( ! document.activeElement || document.activeElement === document.body ) ) {
				focused.focus();
			}
		}

		return Promise.resolve().then( work ).then( done, function ( err ) {
			done();
			notifyError( i18n.networkError );
			throw err;
		} ).catch( function () {} );
	}

	// ---------------------------------------------------------------------
	// Table
	// ---------------------------------------------------------------------

	function eventsText( row ) {
		var labels = swhWebhooks.eventLabels || {};
		var all    = Object.keys( labels );
		var events = row.events || [];
		if ( all.length > 0 && events.length === all.length ) {
			return i18n.allEvents;
		}
		return events.map( function ( name ) {
			return labels[ name ] || name;
		} ).join( ', ' );
	}

	function actionButton( cls, text, ariaTemplate, row, extra ) {
		var attrs = {
			type: 'button',
			className: 'button button-small swh-webhook-btn ' + cls,
			'data-swh-webhook-id': row.id,
			'aria-label': format( ariaTemplate, row.label ),
		};
		Object.keys( extra || {} ).forEach( function ( key ) {
			attrs[ key ] = extra[ key ];
		} );
		return el( 'button', attrs, text );
	}

	/**
	 * One webhook as a tbody: the main row, and a hidden detail row the delivery log opens (#375).
	 *
	 * @param {Object} row
	 * @returns {HTMLTableSectionElement}
	 */
	function buildItem( row ) {
		var body = el( 'tbody', { className: 'swh-webhook-item', 'data-swh-webhook-id': row.id, id: 'swh-webhook-item-' + row.id } );
		var tr   = el( 'tr', { className: 'swh-webhook-row swh-webhook-row--' + row.status, id: 'swh-webhook-row-' + row.id } );

		var labelCell = el( 'th', { scope: 'row', className: 'swh-webhook-cell-label', 'data-label': i18n.colLabel } );
		labelCell.appendChild( el( 'strong', null, row.label ) );
		tr.appendChild( labelCell );

		var host = row.target_host || '';
		tr.appendChild( el( 'td', { className: 'swh-webhook-cell-target', 'data-label': i18n.colTarget }, host ? host + '/…' : '' ) );
		tr.appendChild( el( 'td', { className: 'swh-webhook-cell-events', 'data-label': i18n.colEvents }, eventsText( row ) ) );

		var statusCell = el( 'td', { className: 'swh-webhook-cell-status', 'data-label': i18n.colStatus } );
		var badge      = el( 'span', { className: 'swh-webhook-status swh-webhook-status--' + row.status } );
		badge.appendChild( el( 'span', { className: 'swh-webhook-status-mark', 'aria-hidden': 'true' } ) );
		badge.appendChild( el( 'span', { className: 'swh-webhook-status-text' }, row.status_label ) );
		statusCell.appendChild( badge );
		if ( row.status === 'auto_paused' && row.failures > 0 ) {
			statusCell.appendChild( el( 'span', { className: 'swh-webhook-status-note' }, format( i18n.failureCount, row.failures ) ) );
		}
		var ping = pings[ row.id ];
		if ( ping ) {
			statusCell.appendChild( el( 'span', {
				className: 'swh-webhook-ping-result swh-webhook-ping-result--' + ( ping.outcome === 'delivered' ? 'ok' : 'fail' ),
			}, pingLine( ping ) ) );
		}
		tr.appendChild( statusCell );

		tr.appendChild( el( 'td', { className: 'swh-webhook-cell-last', 'data-label': i18n.colLast }, row.last_delivery_text || i18n.never ) );

		var actions = el( 'td', { className: 'swh-webhook-cell-actions' } );
		actions.appendChild( deliveriesButton( row ) );
		actions.appendChild( actionButton( 'swh-webhook-test', i18n.test, i18n.testAria, row ) );
		actions.appendChild( actionButton( 'swh-webhook-edit', i18n.edit, i18n.editAria, row ) );
		actions.appendChild( row.active
			? actionButton( 'swh-webhook-pause', i18n.pause, i18n.pauseAria, row )
			: actionButton( 'swh-webhook-resume', i18n.resume, i18n.resumeAria, row ) );
		actions.appendChild( actionButton( 'swh-webhook-regenerate', i18n.newSecret, i18n.newSecretAria, row ) );
		actions.appendChild( actionButton( 'swh-webhook-delete button-link-delete', i18n.delete, i18n.deleteAria, row ) );
		tr.appendChild( actions );
		body.appendChild( tr );

		// Hidden until the Deliveries button opens it; the log fills it.
		var detail = el( 'tr', { className: 'swh-webhook-detail', id: 'swh-webhook-detail-' + row.id, hidden: '' } );
		var cell   = el( 'td', { colspan: '6' } );
		detail.appendChild( cell );
		body.appendChild( detail );
		showLog( row, expanderIn( actions ), detail, cell );
		return body;
	}

	// ---------------------------------------------------------------------
	// Delivery log (#375)
	// ---------------------------------------------------------------------

	function logOf( id ) {
		return logs[ id ] || null;
	}

	/** The button that shows or hides the log. A real button: expanded state and the panel it controls. */
	function deliveriesButton( row ) {
		var open = !! ( logOf( row.id ) && logOf( row.id ).open );
		var btn  = actionButton( 'swh-webhook-deliveries', i18n.deliveries, i18n.deliveriesAria, row, {
			'aria-expanded': open ? 'true' : 'false',
			'aria-controls': 'swh-webhook-detail-' + row.id,
		} );
		btn.insertBefore( el( 'span', { className: 'swh-webhook-chevron', 'aria-hidden': 'true' } ), btn.firstChild );
		return btn;
	}

	function expanderIn( actions ) {
		return actions.querySelector( '.swh-webhook-deliveries' );
	}

	/** A dash for an empty cell, with a word for screen readers. */
	function dash() {
		var span = el( 'span', { className: 'swh-webhook-log-none' } );
		span.appendChild( el( 'span', { 'aria-hidden': 'true' }, '\u2014' ) );
		span.appendChild( el( 'span', { className: 'screen-reader-text' }, i18n.none ) );
		return span;
	}

	function eventName( event ) {
		var labels = swhWebhooks.eventLabels || {};
		return event === 'ping' ? i18n.testPing : ( labels[ event ] || event );
	}

	/**
	 * Why a delivery cannot be resent now: the server's reason, kept in step with the
	 * webhook being paused or resumed since the log was loaded. '' when it can.
	 *
	 * @param {Object}  delivery
	 * @param {boolean} active   The log's own copy of the state: its latest response, or a local Pause or Resume since.
	 */
	function blockedReason( delivery, active ) {
		if ( delivery.resend_blocked === 'ping' || delivery.resend_blocked === 'pending' ) {
			return delivery.resend_blocked;
		}
		return active ? '' : 'paused';
	}

	function logCell( tag, label, className ) {
		return el( tag, { className: 'swh-webhook-log-cell ' + className, 'data-label': label } );
	}

	function logRow( delivery, row, active ) {
		var tr = el( 'tr', { className: 'swh-webhook-log-row swh-webhook-log-row--' + delivery.status, 'data-swh-delivery-id': String( delivery.id ) } );

		tr.appendChild( logCell( 'td', i18n.colWhen, 'swh-webhook-log-time' ) ).textContent = delivery.time_text;

		var event = tr.appendChild( logCell( 'td', i18n.colEvent, 'swh-webhook-log-event' ) );
		if ( ! delivery.event ) {
			event.appendChild( dash() );
		} else {
			event.appendChild( el( 'span', null, eventName( delivery.event ) ) );
			if ( delivery.event !== 'ping' ) {
				event.appendChild( el( 'code', null, delivery.event ) );
			}
		}

		tr.appendChild( logCell( 'td', i18n.colDeliveryId, 'swh-webhook-log-uuid' ) ).textContent = delivery.delivery_id;

		var status = tr.appendChild( logCell( 'td', i18n.colDeliveryStatus, 'swh-webhook-log-status' ) );
		var badge  = el( 'span', { className: 'swh-webhook-log-badge swh-webhook-log-badge--' + delivery.status } );
		badge.appendChild( el( 'span', { className: 'swh-webhook-status-mark', 'aria-hidden': 'true' } ) );
		badge.appendChild( el( 'span', null, delivery.status_label ) );
		status.appendChild( badge );
		if ( delivery.error_text ) {
			status.appendChild( el( 'span', { className: 'swh-webhook-log-error' }, delivery.error_text ) );
		}

		var code = tr.appendChild( logCell( 'td', i18n.colResponse, 'swh-webhook-log-code' ) );
		if ( delivery.code > 0 ) {
			code.textContent = String( delivery.code );
		} else {
			code.appendChild( dash() );
		}

		tr.appendChild( logCell( 'td', i18n.colAttempts, 'swh-webhook-log-attempts' ) ).textContent = String( delivery.attempts );

		var took = tr.appendChild( logCell( 'td', i18n.colDuration, 'swh-webhook-log-duration' ) );
		if ( delivery.attempts > 0 && delivery.status !== 'sending' ) {
			took.textContent = format( i18n.ms, delivery.duration_ms );
		} else {
			took.appendChild( dash() );
		}

		var next = tr.appendChild( logCell( 'td', i18n.colNext, 'swh-webhook-log-next' ) );
		if ( delivery.next_retry_text ) {
			next.textContent = delivery.next_retry_text;
		} else {
			next.appendChild( dash() );
		}

		var action  = tr.appendChild( logCell( 'td', i18n.colResend, 'swh-webhook-log-action' ) );
		var blocked = blockedReason( delivery, active );
		if ( blocked === '' ) {
			action.appendChild( actionButton( 'swh-webhook-resend', i18n.resend, i18n.resendAria, { id: row.id, label: delivery.time_text }, { 'data-swh-delivery': String( delivery.id ) } ) );
		} else {
			var reasons = { ping: i18n.blockedPing, pending: i18n.blockedPending, paused: i18n.blockedPaused };
			action.appendChild( el( 'span', { className: 'swh-webhook-log-blocked' }, reasons[ blocked ] ) );
		}
		return tr;
	}

	function logTable( state, row ) {
		var wrap  = el( 'div', { className: 'swh-webhook-log-scroll' } );
		var table = el( 'table', { className: 'swh-webhook-log-table' } );
		table.appendChild( el( 'caption', { className: 'screen-reader-text' }, format( i18n.logCaption, row.label ) ) );
		var head = el( 'tr' );
		[ i18n.colWhen, i18n.colEvent, i18n.colDeliveryId, i18n.colDeliveryStatus, i18n.colResponse, i18n.colAttempts, i18n.colDuration, i18n.colNext, i18n.colResend ].forEach( function ( label ) {
			head.appendChild( el( 'th', { scope: 'col' }, label ) );
		} );
		table.appendChild( el( 'thead' ) ).appendChild( head );
		var body = el( 'tbody' );
		state.rows.forEach( function ( delivery ) {
			body.appendChild( logRow( delivery, row, state.active ) );
		} );
		table.appendChild( body );
		wrap.appendChild( table );
		return wrap;
	}

	/** The content of a log panel: header, then loading, error, empty or the table. */
	function logPanel( row, state ) {
		var panel  = el( 'div', { className: 'swh-webhook-log', role: 'region', 'aria-label': format( i18n.deliveriesAria, row.label ) } );
		var header = el( 'div', { className: 'swh-webhook-log-header' } );
		header.appendChild( el( 'h4', { className: 'swh-webhook-log-heading' }, i18n.logHeading ) );
		header.appendChild( actionButton( 'swh-webhook-log-refresh', i18n.refresh, i18n.refreshAria, row ) );
		panel.appendChild( header );

		if ( state.state === 'loading' ) {
			panel.appendChild( el( 'p', { className: 'swh-webhook-log-state' }, i18n.logLoading ) );
			return panel;
		}
		if ( state.state === 'error' ) {
			var failed = el( 'div', { className: 'swh-webhook-log-state swh-webhook-log-state--error' } );
			failed.appendChild( el( 'p', null, state.message ) );
			failed.appendChild( actionButton( 'swh-webhook-log-retry', i18n.retry, i18n.retryAria, row ) );
			panel.appendChild( failed );
			return panel;
		}
		if ( ! state.active ) {
			panel.appendChild( el( 'p', { className: 'swh-webhook-log-note' }, i18n.pausedNote ) );
		}
		if ( state.rows.length === 0 ) {
			panel.appendChild( el( 'p', { className: 'swh-webhook-log-state' }, i18n.logEmpty ) );
			return panel;
		}
		panel.appendChild( el( 'p', { className: 'swh-webhook-log-note' }, format( i18n.logNote, state.limit ) ) );
		panel.appendChild( logTable( state, row ) );
		return panel;
	}

	/** Show or hide a webhook's log panel from its state, and keep its button in step. */
	function showLog( row, button, detail, cell ) {
		var state = logOf( row.id );
		var open  = !! ( state && state.open );
		button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		detail.hidden = ! open;
		while ( cell.firstChild ) {
			cell.removeChild( cell.firstChild );
		}
		if ( open ) {
			cell.appendChild( logPanel( row, state ) );
		}
	}

	function redrawLog( id ) {
		var row  = findRow( id );
		var item = itemFor( id );
		if ( ! row || ! item ) {
			return;
		}
		showLog( row, item.querySelector( '.swh-webhook-deliveries' ), item.querySelector( '.swh-webhook-detail' ), item.querySelector( '.swh-webhook-detail > td' ) );
	}

	/** Put focus on a control of an open log, once the request that redrew it ends. */
	function focusLogControl( id, cls ) {
		var item = itemFor( id );
		var node = item && item.querySelector( '.swh-webhook-detail .' + cls );
		var fallback = item && ( item.querySelector( '.swh-webhook-detail .swh-webhook-log-refresh' ) || item.querySelector( '.swh-webhook-deliveries' ) );
		moveFocus( node || fallback || refs.addBtn );
	}

	/**
	 * Load the log of a webhook into its open panel. Call inside run(). Says nothing itself.
	 *
	 * @param {string}  id
	 * @param {boolean} [quiet] Keep showing the old rows while it loads, as after a resend.
	 * @returns {Promise<boolean>} Whether it loaded.
	 */
	function loadLog( id, quiet ) {
		var state = logOf( id );
		if ( ! state || ! findRow( id ) ) {
			return Promise.resolve( false );
		}
		if ( ! quiet ) {
			state.state = 'loading';
			state.rows  = [];
			redrawLog( id );
		}
		return ajax( 'swh_webhook_log', { id: id } ).then( function ( res ) {
			var current = logOf( id );
			if ( ! current ) {
				return false;
			}
			if ( ! succeeded( res ) ) {
				current.state   = 'error';
				current.message = errorData( res ).message || i18n.logFailed;
				redrawLog( id );
				return false;
			}
			current.state = 'ready';
			if ( typeof res.body.data.active === 'boolean' ) {
				// The answer is newer than the row: a webhook paused in another tab is paused here too.
				current.active = res.body.data.active;
			}
			current.rows  = res.body.data.deliveries || [];
			current.limit = res.body.data.limit || current.rows.length;
			redrawLog( id );
			return true;
		}, function ( err ) {
			var current = logOf( id );
			if ( current ) {
				current.state   = 'error';
				current.message = i18n.logFailed;
				redrawLog( id );
			}
			throw err;
		} );
	}

	/** Say what a load found. One message per load; the panel itself is not a live region. */
	function announceLog( id, loaded ) {
		var state = logOf( id );
		if ( ! state ) {
			return;
		}
		if ( ! loaded ) {
			notifyError( state.message );
		} else if ( state.rows.length === 0 ) {
			announce( i18n.logEmpty );
		} else {
			announce( format( state.rows.length === 1 ? i18n.logCountOne : i18n.logCountMany, state.rows.length ) );
		}
	}

	/** Open the log and load it, or close it. */
	function onDeliveries( id ) {
		var state = logOf( id );
		if ( state && state.open ) {
			state.open = false;
			redrawLog( id );
			return Promise.resolve();
		}
		var shown = findRow( id );
		logs[ id ] = { open: true, state: 'loading', rows: [], limit: 0, message: '', active: !! ( shown && shown.active ) };
		return run( function () {
			return loadLog( id ).then( function ( loaded ) {
				announceLog( id, loaded );
				if ( ! loaded ) {
					focusLogControl( id, 'swh-webhook-log-retry' );
				}
			}, function ( err ) {
				focusLogControl( id, 'swh-webhook-log-retry' );
				throw err;
			} );
		} );
	}

	/** Load it again: Refresh, and Try again after a failure. */
	function onLogReload( id ) {
		return run( function () {
			return loadLog( id ).then( function ( loaded ) {
				announceLog( id, loaded );
				focusLogControl( id, loaded ? 'swh-webhook-log-refresh' : 'swh-webhook-log-retry' );
			}, function ( err ) {
				// No usable answer. The panel shows its error state, so focus goes to Try again, not <body>.
				focusLogControl( id, 'swh-webhook-log-retry' );
				throw err;
			} );
		} );
	}

	function onResend( id, deliveryId ) {
		var selector = '.swh-webhook-resend[data-swh-delivery="' + String( deliveryId ).replace( /[^0-9]/g, '' ) + '"]';
		var item     = itemFor( id );
		var btn      = item && item.querySelector( selector );
		return run( function () {
			if ( btn ) {
				btn.textContent = i18n.resending;
			}
			return ajax( 'swh_webhook_redeliver', { id: id, delivery: deliveryId } ).then( function ( res ) {
				var data = errorData( res );
				var ok   = succeeded( res );
				var text = ok ? res.body.data.message : ( data.message || i18n.genericError );
				if ( data.code === 'swh_webhook_rate_limited' || ! logOf( id ) ) {
					// Nothing changed, so there is nothing to refresh.
					if ( btn ) {
						btn.textContent = i18n.resend;
					}
					notifyError( text );
					focusLogControl( id, selector.slice( 1 ) );
					return;
				}
				// The copy, or what stopped it, is in the log now. The one result is announced once, after it.
				// A failed reload shows the log's own error state with Retry. It must not hide this result: the
				// admin would resend a copy that was already queued.
				return loadLog( id, true ).catch( function () {
					return false;
				} ).then( function ( loaded ) {
					if ( ok ) {
						notifyOk( text );
					} else {
						notifyError( text );
					}
					focusLogControl( id, loaded ? selector.slice( 1 ) : 'swh-webhook-log-retry' );
				} );
			}, function () {
				// No answer came back, so the outcome is unknown: the copy may already be queued. Reload the
				// log so the admin can see, say so, and never resend on their behalf.
				if ( btn ) {
					btn.textContent = i18n.resend;
				}
				if ( ! logOf( id ) ) {
					notifyError( i18n.resendUnknown );
					return;
				}
				return loadLog( id, true ).catch( function () {
					return false;
				} ).then( function ( loaded ) {
					notifyError( i18n.resendUnknown );
					focusLogControl( id, loaded ? selector.slice( 1 ) : 'swh-webhook-log-retry' );
				} );
			} );
		} );
	}

	function syncEmptyState() {
		refs.emptyBody.hidden = rows.length > 0;
	}

	function renderAll() {
		Array.prototype.forEach.call( refs.table.querySelectorAll( 'tbody.swh-webhook-item' ), function ( node ) {
			node.parentNode.removeChild( node );
		} );
		rows.forEach( function ( row ) {
			refs.table.appendChild( buildItem( row ) );
		} );
		syncEmptyState();
	}

	/** Add or replace a webhook from a server row. */
	function upsert( row ) {
		if ( ! row ) {
			return;
		}
		var existing = itemFor( row.id );
		if ( logs[ row.id ] ) {
			// A local Pause or Resume is the newest state the log knows.
			logs[ row.id ].active = !! row.active;
		}
		var fresh    = buildItem( row );
		var at       = -1;
		rows.forEach( function ( candidate, index ) {
			if ( candidate.id === row.id ) {
				at = index;
			}
		} );
		if ( at >= 0 ) {
			rows[ at ] = row;
		} else {
			rows.push( row );
		}
		if ( existing ) {
			existing.parentNode.replaceChild( fresh, existing );
		} else {
			refs.table.appendChild( fresh );
		}
		syncEmptyState();
		followForm( row );
	}

	/**
	 * Keep an open edit form in step with its row. When the row was paused or resumed
	 * elsewhere, an untouched box follows it; a box the admin changed stays as they set it.
	 * Either way the baseline moves, so only a real change is sent on save.
	 */
	function followForm( row ) {
		if ( editing !== row.id || refs.panel.hidden ) {
			return;
		}
		var touched = refs.enabledBox.checked !== formEnabled;
		formEnabled = !! row.active;
		if ( ! touched ) {
			refs.enabledBox.checked = formEnabled;
		}
	}

	function removeRow( id ) {
		rows = rows.filter( function ( row ) {
			return row.id !== id;
		} );
		delete pings[ id ];
		delete logs[ id ];
		var node = itemFor( id );
		if ( node ) {
			node.parentNode.removeChild( node );
		}
		syncEmptyState();
	}

	/** Focus a control of a webhook after its row was redrawn. */
	function focusRowControl( id, cls ) {
		var node = refs.table.querySelector( '.' + cls + '[data-swh-webhook-id="' + String( id ).replace( /"/g, '' ) + '"]' );
		moveFocus( node || refs.addBtn );
	}

	// ---------------------------------------------------------------------
	// Add / edit form
	// ---------------------------------------------------------------------

	var FIELD_NODES = function () {
		return {
			label: [ refs.labelInput, refs.labelError ],
			target_url: [ refs.urlInput, refs.urlError ],
			events: [ refs.eventsBox, refs.eventsError ],
			threshold: [ refs.thresholdInput, refs.thresholdError ],
		};
	};

	function setFieldError( field, message ) {
		var pair = FIELD_NODES()[ field ];
		if ( ! pair ) {
			return false;
		}
		pair[ 1 ].textContent = message;
		pair[ 1 ].hidden = false;
		pair[ 0 ].setAttribute( 'aria-invalid', 'true' );
		return true;
	}

	function clearFieldErrors() {
		var nodes = FIELD_NODES();
		Object.keys( nodes ).forEach( function ( field ) {
			nodes[ field ][ 1 ].textContent = '';
			nodes[ field ][ 1 ].hidden = true;
			nodes[ field ][ 0 ].removeAttribute( 'aria-invalid' );
		} );
		refs.formError.textContent = '';
		refs.formError.hidden = true;
	}

	function eventBoxes() {
		return Array.prototype.slice.call( refs.eventsBox.querySelectorAll( 'input[type="checkbox"]' ) );
	}

	function openForm( row, opener ) {
		editing = row ? row.id : null;
		clearFieldErrors();
		refs.formHeading.textContent = row ? format( i18n.editHeading, row.label ) : i18n.addHeading;
		refs.labelInput.value = row ? row.label : '';
		refs.urlInput.value = row ? row.target_url : '';
		var chosen = row ? row.events : null;
		eventBoxes().forEach( function ( box ) {
			box.checked = chosen === null ? true : chosen.indexOf( box.value ) !== -1;
		} );
		refs.enabledBox.checked = row ? !! row.active : true;
		formEnabled = refs.enabledBox.checked;
		formLabel   = refs.labelInput.value;
		formUrl     = refs.urlInput.value;
		formEvents  = checkedEvents().join( ',' );
		refs.saveBtn.textContent = i18n.save;
		refs.panel.hidden = false;
		refs.addBtn.setAttribute( 'aria-expanded', 'true' );
		refs.panel.setAttribute( 'data-opener', opener ? 'row' : 'add' );
		refs.panel.scrollIntoView( { block: 'nearest' } );
		refs.labelInput.focus();
	}

	/**
	 * Close the form.
	 *
	 * @param {Element|null} focusTarget Where focus goes; the control that opened it by default.
	 */
	function closeForm( focusTarget ) {
		var id = editing;
		editing = null;
		refs.panel.hidden = true;
		refs.addBtn.setAttribute( 'aria-expanded', 'false' );
		clearFieldErrors();
		var target = focusTarget;
		if ( ! target ) {
			target = id ? ( refs.table.querySelector( '.swh-webhook-edit[data-swh-webhook-id="' + id + '"]' ) || refs.addBtn ) : refs.addBtn;
		}
		moveFocus( target );
	}

	function checkedEvents() {
		return eventBoxes().filter( function ( box ) {
			return box.checked;
		} ).map( function ( box ) {
			return box.value;
		} );
	}

	function onSave() {
		clearFieldErrors();
		var payload = {
			label: refs.labelInput.value.trim(),
			target_url: refs.urlInput.value.trim(),
			events: checkedEvents(),
		};
		if ( editing ) {
			payload.id = editing;
			// An edit sends only what the admin changed, so a change made elsewhere since the form opened
			// (a new URL, say) is not written back over with the old value.
			if ( refs.labelInput.value === formLabel ) {
				delete payload.label;
			}
			if ( refs.urlInput.value === formUrl ) {
				delete payload.target_url;
			}
			if ( payload.events.join( ',' ) === formEvents ) {
				delete payload.events;
			}
			// An edit sends `enabled` only when the admin changed the box. Otherwise the server leaves
			// the state alone, so a pause or auto-pause since the form opened is not undone.
			if ( refs.enabledBox.checked !== formEnabled ) {
				payload.enabled = refs.enabledBox.checked ? '1' : '0';
			}
		} else {
			payload.enabled = refs.enabledBox.checked ? '1' : '0';
		}
		var editedId = editing;
		if ( editing && Object.keys( payload ).length === 1 ) {
			// Only the id is left: nothing changed, so there is nothing to send.
			notifyOk( i18n.nothingToSave );
			return Promise.resolve();
		}
		refs.saveBtn.textContent = i18n.saving;

		return run( function () {
			return ajax( 'swh_webhook_save', payload ).then( function ( res ) {
				refs.saveBtn.textContent = i18n.save;
				if ( ! succeeded( res ) ) {
					var data = errorData( res );
					upsert( data.subscription );
					var shown = data.field && setFieldError( data.field, data.message || i18n.genericError );
					// role="alert": show the element first, then set its text, so it is announced.
					refs.formError.hidden = false;
					refs.formError.textContent = shown ? i18n.fixFields : ( data.message || i18n.genericError );
					// Not announced here: the alert above says it, and focus reads the field's own error.
					if ( shown ) {
						var pair = FIELD_NODES()[ data.field ];
						window.requestAnimationFrame( function () {
							( pair[ 0 ].tagName === 'FIELDSET' ? pair[ 0 ].querySelector( 'input' ) : pair[ 0 ] ).focus();
						} );
					}
					return;
				}
				var result = res.body.data;
				var saved  = result.subscription || null;
				// The secret first: nothing after this may stop it being shown, as it cannot be shown again.
				if ( result.created && result.secret ) {
					closeForm( refs.addBtn );
					openSecretModal( result.secret, i18n.secretCreated, { kind: 'row', cls: 'swh-webhook-edit', id: saved ? saved.id : '' } );
				}
				upsert( saved );
				reportSave( result, saved );
				if ( ! ( result.created && result.secret ) ) {
					closeForm( null );
					focusRowControl( editedId, 'swh-webhook-edit' );
				}
			} );
		} ).then( function () {
			refs.saveBtn.textContent = i18n.save;
		} );
	}

	/** Say what a save did, and how the test went. */
	function reportSave( result, saved ) {
		var parts = [ result.created ? i18n.savedCreated : i18n.savedUpdated ];
		( result.warnings || [] ).forEach( function ( warning ) {
			parts.push( warning.message );
		} );
		var ping = result.ping;
		if ( ping ) {
			if ( saved ) {
				pings[ saved.id ] = ping;
				upsert( saved );
			}
			if ( ping.outcome === 'delivered' ) {
				parts.push( ping.message );
				notifyOk( parts.join( ' ' ) );
			} else {
				notifyError( format( i18n.savedTestFailed, ping.message ) + ( parts.length > 1 ? ' ' + parts.slice( 1 ).join( ' ' ) : '' ) );
			}
			return;
		}
		notifyOk( parts.join( ' ' ) );
	}

	// ---------------------------------------------------------------------
	// Row actions
	// ---------------------------------------------------------------------

	function onTest( id ) {
		var btn = refs.table.querySelector( '.swh-webhook-test[data-swh-webhook-id="' + id + '"]' );
		return run( function () {
			if ( btn ) {
				btn.textContent = i18n.testing;
			}
			return ajax( 'swh_webhook_ping', { id: id } ).then( function ( res ) {
				if ( ! succeeded( res ) ) {
					if ( btn ) {
						btn.textContent = i18n.test;
					}
					notifyError( errorData( res ).message || i18n.genericError );
					return;
				}
				pings[ id ] = res.body.data.ping;
				upsert( res.body.data.subscription );
				var text = pingLine( res.body.data.ping );
				if ( res.body.data.ping.outcome === 'delivered' ) {
					notifyOk( text );
				} else {
					notifyError( text );
				}
				// A test adds a delivery. Show it if the log is open. The test is finished and announced:
				// a failed reload shows the log's own Try again, and must not replace that result.
				var open = logOf( id ) && logOf( id ).open;
				return ( open ? loadLog( id, true ).catch( function () {
					return false;
				} ) : Promise.resolve() ).then( function () {
					focusRowControl( id, 'swh-webhook-test' );
				} );
			}, function ( err ) {
				// The request never produced an answer: the test did not run, so the label must not say it does.
				if ( btn ) {
					btn.textContent = i18n.test;
				}
				throw err;
			} );
		} );
	}

	function onToggle( id, enable ) {
		return run( function () {
			return ajax( 'swh_webhook_save', { id: id, enabled: enable ? '1' : '0' } ).then( function ( res ) {
				if ( ! succeeded( res ) ) {
					var data = errorData( res );
					upsert( data.subscription );
					notifyError( data.message || i18n.genericError );
					focusRowControl( id, enable ? 'swh-webhook-resume' : 'swh-webhook-pause' );
					return;
				}
				upsert( res.body.data.subscription );
				notifyWithWarnings( enable ? i18n.resumed : i18n.paused, res.body.data );
				// Pausing fails the queued deliveries and resuming can change the log: show an open log as it is now.
				// A failed reload shows the log's own Try again, and must not replace the result of the toggle.
				var open = logOf( id ) && logOf( id ).open;
				return ( open ? loadLog( id, true ).catch( function () {
					return false;
				} ) : Promise.resolve() ).then( function () {
					focusRowControl( id, enable ? 'swh-webhook-pause' : 'swh-webhook-resume' );
				} );
			} );
		} );
	}

	function onDelete( id ) {
		return run( function () {
			return ajax( 'swh_webhook_delete', { id: id } ).then( function ( res ) {
				if ( ! succeeded( res ) ) {
					notifyError( errorData( res ).message || i18n.genericError );
					closeConfirm( true );
					return;
				}
				if ( editing === id ) {
					closeForm( refs.addBtn );
				}
				removeRow( id );
				closeConfirm( false );
				moveFocus( refs.addBtn );
				notifyWithWarnings( i18n.deleted, res.body.data );
			} );
		} );
	}

	function onRegenerate( id ) {
		return run( function () {
			return ajax( 'swh_webhook_regenerate', { id: id } ).then( function ( res ) {
				if ( ! succeeded( res ) ) {
					notifyError( errorData( res ).message || i18n.genericError );
					closeConfirm( true );
					return;
				}
				upsert( res.body.data.subscription );
				closeConfirm( false );
				announce( i18n.secretRenewed );
				openSecretModal( res.body.data.secret, i18n.secretRegenerated, { kind: 'row', cls: 'swh-webhook-regenerate', id: id } );
			} );
		} );
	}

	function onThreshold() {
		clearFieldErrors();
		var value = refs.thresholdInput.value.trim();
		return run( function () {
			return ajax( 'swh_webhook_threshold', { value: value } ).then( function ( res ) {
				if ( ! succeeded( res ) ) {
					var data = errorData( res );
					if ( ! ( data.field && setFieldError( data.field, data.message ) ) ) {
						notifyError( data.message || i18n.genericError );
					} else {
						// Focus reads the field's own error; no second announcement.
						moveFocus( refs.thresholdInput );
					}
					return;
				}
				refs.thresholdInput.value = String( res.body.data.threshold );
				notifyOk( i18n.thresholdSaved );
			} );
		} );
	}

	// ---------------------------------------------------------------------
	// Modals
	// ---------------------------------------------------------------------

	function lockScroll( on ) {
		document.body.classList.toggle( 'swh-apikey-modal-open', on );
	}

	function resolveOpener( opener ) {
		if ( opener && opener.kind === 'row' ) {
			return refs.table.querySelector( '.' + opener.cls + '[data-swh-webhook-id="' + String( opener.id ).replace( /"/g, '' ) + '"]' ) || refs.addBtn;
		}
		return refs.addBtn;
	}

	function openSecretModal( secret, heading, opener ) {
		secretModal.session += 1;
		secretModal.secret = secret;
		secretModal.copied = false;
		secretModal.opener = opener;
		refs.secretHeading.textContent = heading;
		refs.secretInput.value = secret;
		refs.copyBtn.classList.remove( 'is-copied' );
		refs.copyLabel.textContent = i18n.copy;
		refs.secretLive.textContent = '';
		refs.secretConfirm.hidden = true;
		refs.secretModal.hidden = false;
		lockScroll( true );
		window.requestAnimationFrame( function () {
			refs.copyBtn.focus();
		} );
	}

	function closeSecretModal() {
		var opener = secretModal.opener;
		secretModal.session += 1;
		secretModal.secret = null;
		secretModal.copied = false;
		secretModal.opener = null;
		refs.secretInput.value = '';
		refs.secretLive.textContent = '';
		refs.secretConfirm.hidden = true;
		refs.secretModal.hidden = true;
		lockScroll( false );
		resolveOpener( opener ).focus();
	}

	function attemptCloseSecret() {
		if ( secretModal.copied ) {
			closeSecretModal();
			return;
		}
		refs.secretConfirm.hidden = false;
		window.requestAnimationFrame( function () {
			refs.secretStay.focus();
		} );
	}

	function doCopy() {
		var text    = secretModal.secret;
		var session = secretModal.session;
		if ( ! text ) {
			return;
		}
		// A clipboard answer can arrive after this dialog was closed, or after another one opened.
		function stale() {
			return session !== secretModal.session;
		}
		function afterCopy() {
			if ( stale() ) {
				return;
			}
			secretModal.copied = true;
			refs.copyBtn.classList.add( 'is-copied' );
			refs.copyLabel.textContent = i18n.copied;
			refs.secretLive.textContent = i18n.copyAnnounced;
			window.setTimeout( function () {
				if ( ! stale() && ! refs.secretModal.hidden ) {
					refs.copyBtn.classList.remove( 'is-copied' );
					refs.copyLabel.textContent = i18n.copy;
				}
			}, 2000 );
		}
		function copyFailed() {
			// The secret stays visible and selectable. The live region tells a screen reader what to do.
			refs.secretLive.textContent = i18n.copyFailedLive;
			toast( i18n.copyFailed, 'error' );
		}
		function fallback() {
			if ( stale() ) {
				return;
			}
			try {
				refs.secretInput.select();
				refs.secretInput.setSelectionRange( 0, text.length );
				if ( document.execCommand( 'copy' ) ) {
					afterCopy();
				} else {
					copyFailed();
				}
			} catch ( e ) {
				copyFailed();
			}
		}
		if ( window.navigator && window.navigator.clipboard && window.navigator.clipboard.writeText ) {
			window.navigator.clipboard.writeText( text ).then( afterCopy, fallback );
		} else {
			fallback();
		}
	}

	function openConfirm( heading, body, okText, onOk, opener ) {
		confirmState.onOk = onOk;
		confirmState.opener = opener;
		refs.confirmHeading.textContent = heading;
		refs.confirmDesc.textContent = body;
		refs.confirmOk.textContent = okText;
		refs.confirmModal.hidden = false;
		lockScroll( true );
		window.requestAnimationFrame( function () {
			refs.confirmCancel.focus();
		} );
	}

	/**
	 * @param {boolean} restoreFocus Return focus to the control that opened it.
	 */
	function closeConfirm( restoreFocus ) {
		var opener = confirmState.opener;
		confirmState.onOk = null;
		confirmState.opener = null;
		refs.confirmModal.hidden = true;
		lockScroll( false );
		if ( restoreFocus && opener && opener.isConnected ) {
			moveFocus( opener );
		}
	}

	function trapTab( ev, focusables ) {
		focusables = focusables.filter( function ( node ) {
			return node && ! node.disabled && node.offsetParent !== null;
		} );
		if ( ! focusables.length ) {
			ev.preventDefault();
			return;
		}
		var first = focusables[ 0 ];
		var last  = focusables[ focusables.length - 1 ];
		if ( ev.shiftKey && document.activeElement === first ) {
			ev.preventDefault();
			last.focus();
		} else if ( ! ev.shiftKey && document.activeElement === last ) {
			ev.preventDefault();
			first.focus();
		}
	}

	function onKeydown( ev ) {
		if ( ev.key !== 'Escape' && ev.key !== 'Tab' ) {
			return;
		}
		if ( ! refs.secretModal.hidden ) {
			if ( ev.key === 'Escape' ) {
				ev.preventDefault();
				attemptCloseSecret();
			} else {
				// DOM order, so Tab and Shift+Tab reach the secret field. The confirmation controls are
				// skipped while it is hidden.
				trapTab( ev, [ refs.secretInput, refs.copyBtn, refs.secretStay, refs.secretLeave, refs.secretClose ] );
			}
			return;
		}
		if ( ! refs.confirmModal.hidden ) {
			if ( ev.key === 'Escape' ) {
				ev.preventDefault();
				if ( ! busy ) {
					closeConfirm( true );
				}
			} else {
				trapTab( ev, [ refs.confirmCancel, refs.confirmOk ] );
			}
			return;
		}
		if ( ev.key === 'Escape' && ! refs.panel.hidden && refs.panel.contains( document.activeElement ) && ! busy ) {
			ev.preventDefault();
			closeForm( null );
		}
	}

	// ---------------------------------------------------------------------
	// Bind
	// ---------------------------------------------------------------------

	function bind() {
		refs.section = document.querySelector( '.swh-webhooks-section' );
		if ( ! refs.section ) {
			return;
		}
		var ids = {
			table: 'swh-webhooks-table', emptyBody: 'swh-webhooks-empty-body', addBtn: 'swh-webhooks-add', panel: 'swh-webhooks-form-panel',
			formHeading: 'swh-webhooks-form-heading', formError: 'swh-webhooks-form-error', labelInput: 'swh-webhook-label', labelError: 'swh-webhook-label-error',
			urlInput: 'swh-webhook-url', urlError: 'swh-webhook-url-error', eventsError: 'swh-webhook-events-error', enabledBox: 'swh-webhook-enabled',
			saveBtn: 'swh-webhook-save', cancelBtn: 'swh-webhook-cancel', allBtn: 'swh-webhook-events-all', noneBtn: 'swh-webhook-events-none',
			thresholdInput: 'swh-webhook-threshold', thresholdError: 'swh-webhook-threshold-error', thresholdSave: 'swh-webhook-threshold-save', live: 'swh-webhooks-live',
			secretModal: 'swh-webhook-secret-modal', secretHeading: 'swh-webhook-secret-heading', secretInput: 'swh-webhook-secret-input', copyBtn: 'swh-webhook-secret-copy',
			secretLive: 'swh-webhook-secret-live', secretConfirm: 'swh-webhook-secret-confirm', secretStay: 'swh-webhook-secret-stay', secretLeave: 'swh-webhook-secret-leave',
			secretClose: 'swh-webhook-secret-close', confirmModal: 'swh-webhook-confirm-modal', confirmHeading: 'swh-webhook-confirm-heading', confirmDesc: 'swh-webhook-confirm-desc',
			confirmCancel: 'swh-webhook-confirm-cancel', confirmOk: 'swh-webhook-confirm-ok',
		};
		Object.keys( ids ).forEach( function ( key ) {
			refs[ key ] = byId( ids[ key ] );
		} );
		refs.eventsBox = refs.section.querySelector( '.swh-webhooks-events' );
		refs.copyLabel = refs.copyBtn.querySelector( '.swh-webhook-secret-copy-label' );

		renderAll();

		refs.addBtn.addEventListener( 'click', function () {
			if ( ! refs.panel.hidden && editing === null ) {
				refs.labelInput.focus();
				return;
			}
			openForm( null, null );
		} );
		refs.cancelBtn.addEventListener( 'click', function () {
			closeForm( null );
		} );
		refs.saveBtn.addEventListener( 'click', onSave );
		[ refs.labelInput, refs.urlInput ].forEach( function ( input ) {
			input.addEventListener( 'keydown', function ( ev ) {
				if ( ev.key === 'Enter' ) {
					ev.preventDefault();
					onSave();
				}
			} );
		} );
		refs.thresholdInput.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key === 'Enter' ) {
				ev.preventDefault();
				onThreshold();
			}
		} );
		refs.allBtn.addEventListener( 'click', function () {
			eventBoxes().forEach( function ( box ) {
				box.checked = true;
			} );
		} );
		refs.noneBtn.addEventListener( 'click', function () {
			eventBoxes().forEach( function ( box ) {
				box.checked = false;
			} );
		} );
		refs.thresholdSave.addEventListener( 'click', onThreshold );

		refs.table.addEventListener( 'click', function ( ev ) {
			var btn = ev.target.closest && ev.target.closest( '.swh-webhook-btn' );
			if ( ! btn || busy ) {
				return;
			}
			var id  = btn.getAttribute( 'data-swh-webhook-id' );
			var row = findRow( id );
			if ( ! row ) {
				return;
			}
			if ( btn.classList.contains( 'swh-webhook-deliveries' ) ) {
				onDeliveries( id );
			} else if ( btn.classList.contains( 'swh-webhook-log-refresh' ) || btn.classList.contains( 'swh-webhook-log-retry' ) ) {
				onLogReload( id );
			} else if ( btn.classList.contains( 'swh-webhook-resend' ) ) {
				onResend( id, btn.getAttribute( 'data-swh-delivery' ) );
			} else if ( btn.classList.contains( 'swh-webhook-test' ) ) {
				onTest( id );
			} else if ( btn.classList.contains( 'swh-webhook-edit' ) ) {
				openForm( row, btn );
			} else if ( btn.classList.contains( 'swh-webhook-pause' ) ) {
				onToggle( id, false );
			} else if ( btn.classList.contains( 'swh-webhook-resume' ) ) {
				onToggle( id, true );
			} else if ( btn.classList.contains( 'swh-webhook-delete' ) ) {
				openConfirm( i18n.deleteHeading, format( i18n.deleteBody, row.label ), i18n.deleteConfirm, function () {
					onDelete( id );
				}, btn );
			} else if ( btn.classList.contains( 'swh-webhook-regenerate' ) ) {
				openConfirm( i18n.regenHeading, format( i18n.regenBody, row.label ), i18n.regenConfirm, function () {
					onRegenerate( id );
				}, btn );
			}
		} );

		// Secret modal.
		// A readonly field still submits its form on Enter. It must do nothing, or the secret could be lost.
		refs.secretInput.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key === 'Enter' ) {
				ev.preventDefault();
			}
		} );
		refs.copyBtn.addEventListener( 'click', doCopy );
		refs.secretClose.addEventListener( 'click', attemptCloseSecret );
		refs.secretStay.addEventListener( 'click', function () {
			refs.secretConfirm.hidden = true;
			refs.copyBtn.focus();
		} );
		refs.secretLeave.addEventListener( 'click', closeSecretModal );
		refs.secretModal.querySelector( '[data-swh-webhook-backdrop]' ).addEventListener( 'click', attemptCloseSecret );

		// Confirm modal. Its confirm button runs the stored action; a second click while busy does nothing.
		refs.confirmCancel.addEventListener( 'click', function () {
			closeConfirm( true );
		} );
		refs.confirmOk.addEventListener( 'click', function () {
			if ( confirmState.onOk && ! busy ) {
				confirmState.onOk();
			}
		} );
		refs.confirmModal.querySelector( '[data-swh-webhook-backdrop]' ).addEventListener( 'click', function () {
			if ( ! busy ) {
				closeConfirm( true );
			}
		} );

		document.addEventListener( 'keydown', onKeydown );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', bind );
	} else {
		bind();
	}
}() );
