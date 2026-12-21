// components/TicketDrawer.jsx
import { useEffect, useRef } from '@wordpress/element';
import { useConstrainedTabbing, useMergeRefs } from '@wordpress/compose';
import { useSelect, useDispatch } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { SWH_DRAWER_STORE } from '../store/drawer';
import { DrawerHeader } from './DrawerHeader';
import { MetaRow } from './MetaRow';
import { Thread } from './Thread';
import { Composer } from './Composer';
import { ConflictBanner } from './ConflictBanner';

export const TicketDrawer = () => {
	const { isOpen, ticketId, ticket, loading, error, conflict, draftBody } = useSelect(
		( s ) => ( {
			isOpen: s( SWH_DRAWER_STORE ).isOpen(),
			ticketId: s( SWH_DRAWER_STORE ).getTicketId(),
			ticket: s( SWH_DRAWER_STORE ).getTicket(),
			loading: s( SWH_DRAWER_STORE ).getLoading(),
			error: s( SWH_DRAWER_STORE ).getError(),
			conflict: s( SWH_DRAWER_STORE ).getConflict(),
			draftBody: s( SWH_DRAWER_STORE ).getDraftBody(),
		} ),
		[]
	);
	const { fetchTicket, close } = useDispatch( SWH_DRAWER_STORE );
	const asideRef = useRef( null );
	const openerRef = useRef( null );
	const lastTicketIdRef = useRef( null );

	// Runs after every close path (Esc, backdrop, x button, store CLOSE):
	// the opener if it is still attached and is not another ticket's row,
	// else the row for the current ticket, else the first row, else the root.
	const returnFocus = () => {
		const opener = openerRef.current;
		const id = lastTicketIdRef.current;
		const openerRow = opener?.closest?.( '.swh-inbox-row' );
		const openerOk =
			opener &&
			opener !== document.body &&
			opener.isConnected &&
			( ! openerRow || String( openerRow.dataset.ticketId ) === String( id ) );
		const target =
			( openerOk && opener ) ||
			( id &&
				document.querySelector(
					`.swh-inbox-row[data-ticket-id="${ id }"]`
				) ) ||
			document.querySelector( '.swh-inbox-row' ) ||
			document.getElementById( 'swh-inbox-root' );
		target?.focus();
	};
	const trapRef = useConstrainedTabbing();
	const drawerRef = useMergeRefs( [ asideRef, trapRef ] );

	useEffect( () => {
		// OPEN reducer presets loading:true, so a `!loading` guard would
		// skip the fetch and leave the drawer stuck on "Loading ticket…".
		// Guard against ticket already present (re-open) and error state.
		if ( isOpen && ! ticket && ! error ) {
			fetchTicket();
		}
	}, [ isOpen ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Shared close handler: applies the draft-body guard before closing so that
	// the backdrop, the Escape key and the x button share one confirmation flow.
	const requestClose = () => {
		if ( draftBody ) {
			const before = document.activeElement;
			// eslint-disable-next-line no-alert
			const confirmed = window.confirm(
				__( 'Discard draft?', 'simple-wp-helpdesk' )
			);
			if ( ! confirmed ) {
				// Put focus back inside the drawer after the dialog.
				const node = asideRef.current;
				if ( node && before && node.contains( before ) ) {
					before.focus();
				} else if ( node ) {
					node.focus();
				}
				return;
			}
		}
		close();
	};

	useEffect( () => {
		const onKey = ( e ) => {
			if ( e.key !== 'Escape' || ! isOpen ) {
				return;
			}
			// The palette sits above the drawer: its Escape closes only itself.
			if (
				e.defaultPrevented ||
				document.querySelector( '.swh-palette-modal' )
			) {
				return;
			}
			requestClose();
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [ isOpen, draftBody ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Take focus once when the drawer opens (while it still says "Loading
	// ticket…"); remember who had it so close can give it back.
	useEffect( () => {
		if ( isOpen ) {
			openerRef.current = document.activeElement;
			asideRef.current?.focus();
		}
	}, [ isOpen ] );

	// One place gives focus back, whichever way the drawer closed.
	const wasOpenRef = useRef( false );
	useEffect( () => {
		if ( wasOpenRef.current && ! isOpen ) {
			returnFocus();
		}
		wasOpenRef.current = isOpen;
	}, [ isOpen ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( isOpen ) {
		lastTicketIdRef.current = ticketId;
	}

	if ( ! isOpen ) {
		return null;
	}

	return (
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
		<div
			className="swh-drawer-backdrop"
			onClick={ ( e ) => {
				if ( e.target === e.currentTarget ) {
					requestClose();
				}
			} }
		>
			<aside
				ref={ drawerRef }
				tabIndex={ -1 }
				className="swh-drawer"
				role="dialog"
				aria-modal="true"
				aria-label={
					ticket
						? `${ __(
								'Ticket',
								'simple-wp-helpdesk'
						  ) } #${ ticket.id }`
						: __( 'Ticket drawer', 'simple-wp-helpdesk' )
				}
			>
				{ loading && ! ticket && (
					<div className="swh-drawer-loading">
						{ __( 'Loading ticket…', 'simple-wp-helpdesk' ) }
					</div>
				) }
				{ error && (
					<div className="swh-drawer-error" role="alert">
						{ error }
					</div>
				) }
				{ ticket && (
					<>
						<DrawerHeader ticket={ ticket } />
						{ conflict && <ConflictBanner /> }
						<MetaRow ticket={ ticket } />
						<Thread ticket={ ticket } />
						<Composer />
					</>
				) }
			</aside>
		</div>
	);
};
