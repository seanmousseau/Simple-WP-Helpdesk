/**
 * Simple WP Helpdesk — Toast notifications.
 *
 * v3.7.0 proof-of-concept consumer for the @wordpress/scripts build system
 * (issue #390). Ports the existing inline `swhToast()` function out of
 * `assets/swh-admin.js` so future v4.x JS work can be authored as ES modules
 * and bundled via `@wordpress/scripts`.
 *
 * The public global `window.swhToast` retains its original signature; CSS
 * lives in `assets/swh-admin.css`. Since 4.3.0 the timer pauses while the toast
 * is hovered or focused, and warnings and errors have no timer (WCAG 2.2.1).
 *
 * @since 3.7.0
 * @package Simple_WP_Helpdesk
 */

/* global swhAdmin */

// Where focus was before it last entered a toast.
let focusBeforeToasts = null;

/**
 * Displays a toast notification in the bottom-right corner.
 *
 * @param {string}                     message    Text to display.
 * @param {'success'|'error'|'info'|'warning'} [type] Visual variant. Defaults to 'success'.
 * @param {number}                     [duration] Auto-dismiss delay for 'success' and 'info', in milliseconds. Defaults to 4000.
 *                                               'warning' and 'error' stay until dismissed.
 */
function swhToast( message, type, duration ) {
	const allowed = [ 'success', 'error', 'info', 'warning' ];
	type = ( allowed.indexOf( type ) !== -1 ) ? type : 'success';
	const activeAtCreation = document.body.ownerDocument.activeElement;
	const persistent = 'warning' === type || 'error' === type;

	const dismissLabel = ( typeof swhAdmin !== 'undefined' && swhAdmin.i18n && swhAdmin.i18n.dismissNotification )
		? swhAdmin.i18n.dismissNotification
		: 'Dismiss';

	const toast = document.createElement( 'div' );
	toast.className = 'swh-toast swh-toast--' + type;
	toast.setAttribute( 'role', 'status' );
	toast.setAttribute( 'aria-live', 'polite' );
	toast.setAttribute( 'aria-atomic', 'true' );

	const msg = document.createElement( 'span' );
	msg.className = 'swh-toast__message';
	msg.textContent = message;

	const btn = document.createElement( 'button' );
	btn.className = 'swh-toast__dismiss';
	btn.type = 'button';
	btn.setAttribute( 'aria-label', dismissLabel );
	btn.textContent = '×';

	toast.appendChild( msg );
	toast.appendChild( btn );
	document.body.appendChild( toast );

	let timer;
	let startedAt;
	let remaining = duration || 4000;
	let hovered = false;
	let focused = false;
	let dismissed = false;

	function pause() {
		if ( undefined !== timer ) {
			clearTimeout( timer );
			timer = undefined;
			remaining = Math.max( 0, remaining - ( Date.now() - startedAt ) );
		}
	}

	function resume() {
		if ( persistent || dismissed || hovered || focused || undefined !== timer ) {
			return;
		}
		startedAt = Date.now();
		timer = setTimeout( dismiss, remaining );
	}

	// Removing the focused toast would drop focus to <body>.
	function moveFocus() {
		if ( ! toast.contains( toast.ownerDocument.activeElement ) ) {
			return;
		}
		const next = document.querySelector( '.swh-toast:not([data-swh-dismissed]) .swh-toast__dismiss' );
		const target = next || [ focusBeforeToasts, activeAtCreation ].find(
			( el ) => el && el.isConnected && el !== document.body && ! el.closest( '.swh-toast' )
		);
		if ( target ) {
			target.focus();
		}
	}

	function dismiss() {
		dismissed = true;
		clearTimeout( timer );
		toast.dataset.swhDismissed = '1';
		moveFocus();
		toast.classList.remove( 'swh-toast--visible' );
		toast.addEventListener( 'transitionend', function () { toast.remove(); }, { once: true } );
	}

	btn.addEventListener( 'click', dismiss );
	toast.addEventListener( 'mouseenter', function () {
		hovered = true;
		pause();
	} );
	toast.addEventListener( 'mouseleave', function () {
		hovered = false;
		resume();
	} );
	toast.addEventListener( 'focusin', function ( event ) {
		const from = event.relatedTarget;
		if ( from && ! from.closest( '.swh-toast' ) ) {
			focusBeforeToasts = from;
		}
		focused = true;
		pause();
	} );
	toast.addEventListener( 'focusout', function ( event ) {
		if ( ! toast.contains( event.relatedTarget ) ) {
			focused = false;
			resume();
		}
	} );

	requestAnimationFrame( function () {
		requestAnimationFrame( function () {
			toast.classList.add( 'swh-toast--visible' );
		} );
	} );

	resume();
}

// Expose globally for legacy callers (inline scripts, swh-admin.js, etc.).
window.swhToast = swhToast;

export { swhToast };
