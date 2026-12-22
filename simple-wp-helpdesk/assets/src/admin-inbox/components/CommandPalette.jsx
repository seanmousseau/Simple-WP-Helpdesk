// components/CommandPalette.jsx
import { useEffect, useRef, useState } from '@wordpress/element';
import { useSelect, useDispatch } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';
import { Modal, TextControl } from '@wordpress/components';
import { SWH_PALETTE_STORE } from '../store/palette';
import { SWH_INBOX_STORE } from '../store/inbox';
import { SWH_DRAWER_STORE } from '../store/drawer';
import { DEFAULT_VIEWS } from '../views/defaults';
import { fuzzyMatch } from '../util/fuzzy';
import { dispatchBulk, describeSkipped } from '../util/bulk-action';

// Statuses offered as "Mark selected as ..." come from the site's settings
// (renamed or removed statuses included). The closed status has its own
// "Close" command, so it is left out here.
const markableStatuses = () => {
	const bag = ( typeof window !== 'undefined' && window.swhInbox ) || {};
	const labels = Array.isArray( bag.statusLabels ) ? bag.statusLabels : [];
	const closed = Array.isArray( bag.closedStatuses ) ? bag.closedStatuses : [];
	return labels.filter(
		( l ) => typeof l === 'string' && l !== '' && ! closed.includes( l )
	);
};

// The rows of an earlier answer that still match the longer query, judged the
// way the server does: a number is a ticket ID, otherwise every word must be in
// the title. The server also searches the message text, so its answer may hold
// more.
const narrow = ( rows, query ) => {
	const q = query.trim().toLowerCase();
	if ( /^\d+$/.test( q ) ) {
		return rows.filter( ( t ) => t.id === Number( q ) );
	}
	const words = q.split( /\s+/ );
	return rows.filter( ( t ) => {
		const title = String( t.title ).toLowerCase();
		return words.every( ( w ) => title.includes( w ) );
	} );
};

export const CommandPalette = () => {
	const { isOpen, query, tickets, ticketsQuery, loading, error } = useSelect(
		( s ) => ( {
			isOpen: s( SWH_PALETTE_STORE ).isOpen(),
			query: s( SWH_PALETTE_STORE ).getQuery(),
			tickets: s( SWH_PALETTE_STORE ).getTickets(),
			ticketsQuery: s( SWH_PALETTE_STORE ).getTicketsQuery(),
			loading: s( SWH_PALETTE_STORE ).getLoading(),
			error: s( SWH_PALETTE_STORE ).getError(),
		} ),
		[]
	);

	// `tickets` answers `ticketsQuery`. While the user types on from it, the rows
	// that still match are shown at once as options. Otherwise the old rows are
	// stale: still shown (dimmed, inert) so the list does not jump, but not
	// options, so Enter acts only on a match.
	const fresh = ticketsQuery === query;
	const narrowed =
		! fresh && ticketsQuery !== null && query.startsWith( ticketsQuery )
			? narrow( tickets, query )
			: [];
	const selectable = fresh || narrowed.length > 0;
	const rows = ! fresh && selectable ? narrowed : tickets;

	const selectedIds = useSelect(
		( s ) => s( SWH_INBOX_STORE ).getSelectedIds(),
		[]
	);
	const inboxTickets = useSelect(
		( s ) => s( SWH_INBOX_STORE ).getTickets(),
		[]
	);

	const { close, setQuery, fetchSuggestions } =
		useDispatch( SWH_PALETTE_STORE );
	const { setView, clearSelected, fetchTickets } =
		useDispatch( SWH_INBOX_STORE );
	const { open: openDrawer } = useDispatch( SWH_DRAWER_STORE );

	// Debounced refetch on query change.
	useEffect( () => {
		if ( ! isOpen ) {
			return;
		}
		const t = setTimeout( () => {
			fetchSuggestions();
		}, 80 );
		return () => clearTimeout( t );
	}, [ query, isOpen ] ); // eslint-disable-line react-hooks/exhaustive-deps

	// Prevent double-clicks from triggering duplicate bulk submissions.
	const [ bulkRunning, setBulkRunning ] = useState( false );

	// Keyboard cursor over the flat list of results (aria-activedescendant).
	// Held by item ID, so the choice stays when the server's answer reorders
	// the list. null, or an item that has gone, means the first one.
	const [ activeId, setActiveId ] = useState( null );
	const resultsRef = useRef( null );
	useEffect( () => {
		setActiveId( null );
	}, [ query, isOpen ] );

	// Keep the active option visible while arrowing through a long list.
	useEffect( () => {
		const el = resultsRef.current?.querySelector(
			'[aria-selected="true"]'
		);
		if ( el && typeof el.scrollIntoView === 'function' ) {
			el.scrollIntoView( { block: 'nearest' } );
		}
	}, [ activeId, tickets, isOpen ] );

	if ( ! isOpen ) {
		return null;
	}

	const matchedViews = fuzzyMatch( query, DEFAULT_VIEWS, ( v ) => v.label );

	// Build version map for selected tickets so palette bulk commands can run.
	const versionMap = {};
	for ( const t of inboxTickets ) {
		if ( selectedIds.includes( t.id ) ) {
			versionMap[ t.id ] = t.version || 1;
		}
	}

	const runBulk = async ( action, params ) => {
		if ( bulkRunning ) {
			return;
		}
		setBulkRunning( true );
		try {
			const result = await dispatchBulk(
				action,
				params,
				selectedIds,
				versionMap
			);
			close();
			clearSelected();
			fetchTickets();
			if ( result.conflicts?.length ) {
				// eslint-disable-next-line no-alert
				window.alert( describeSkipped( result.conflicts ) );
			}
		} catch ( err ) {
			// eslint-disable-next-line no-alert
			window.alert( err.message );
		} finally {
			setBulkRunning( false );
		}
	};

	// One ordered list, in visual order, shared by mouse and keyboard.
	const statuses = markableStatuses();
	const items = [];
	if ( selectedIds.length > 0 ) {
		items.push( {
			id: 'bulk-close',
			run: () => runBulk( 'close', {} ),
		} );
		statuses.forEach( ( label, i ) =>
			items.push( {
				id: `bulk-status-${ i }`,
				run: () => runBulk( 'status', { status: label } ),
			} )
		);
	}
	( selectable ? rows : [] ).forEach( ( t ) =>
		items.push( {
			id: `ticket-${ t.id }`,
			run: () => {
				openDrawer( t.id );
				close();
			},
		} )
	);
	matchedViews.forEach( ( v ) =>
		items.push( {
			id: `view-${ String( v.key ).replace( /[^A-Za-z0-9_-]/g, '-' ) }`,
			run: () => {
				setView( v.key );
				close();
			},
		} )
	);
	const current = items.length
		? Math.max(
				0,
				items.findIndex( ( it ) => it.id === activeId )
			)
		: -1;
	const optionProps = ( id ) => {
		const idx = items.findIndex( ( it ) => it.id === id );
		const item = items[ idx ];
		return {
			id: `swh-palette-opt-${ id }`,
			role: 'option',
			'aria-selected': idx === current,
			tabIndex: -1,
			onClick: item.run,
			onMouseMove: () => id !== activeId && setActiveId( id ),
		};
	};

	const onKeyDown = ( e ) => {
		if ( e.nativeEvent?.isComposing ) {
			return;
		}
		if ( e.key === 'Enter' ) {
			e.preventDefault();
			if ( ! bulkRunning ) {
				items[ current ]?.run();
			}
			return;
		}
		if ( items.length === 0 ) {
			return;
		}
		const last = items.length - 1;
		let next = null;
		if ( e.key === 'ArrowDown' ) {
			next = current >= last ? 0 : current + 1;
		} else if ( e.key === 'ArrowUp' ) {
			next = current <= 0 ? last : current - 1;
		} else if ( e.key === 'Home' ) {
			next = 0;
		} else if ( e.key === 'End' ) {
			next = last;
		}
		if ( next !== null ) {
			e.preventDefault();
			setActiveId( items[ next ].id );
		}
	};

	return (
		<Modal
			title={ __( 'Command palette', 'simple-wp-helpdesk' ) }
			contentLabel={ __( 'Command palette', 'simple-wp-helpdesk' ) }
			onRequestClose={ close }
			shouldCloseOnEsc
			shouldCloseOnClickOutside
			className="swh-palette-modal"
			__experimentalHideHeader
		>
			<TextControl
				value={ query }
				onChange={ setQuery }
				placeholder={ __(
					'Type a ticket, view, or command…',
					'simple-wp-helpdesk'
				) }
				// eslint-disable-next-line jsx-a11y/no-autofocus
				autoFocus
				__nextHasNoMarginBottom
				onKeyDown={ onKeyDown }
				role="combobox"
				aria-expanded="true"
				aria-controls="swh-palette-listbox"
				aria-autocomplete="list"
				aria-activedescendant={
					items.length > 0
						? `swh-palette-opt-${ items[ current ].id }`
						: undefined
				}
			/>

			<div
				className="swh-palette-results"
				id="swh-palette-listbox"
				role="listbox"
				aria-label={ __( 'Results', 'simple-wp-helpdesk' ) }
				aria-busy={ fresh || error ? undefined : 'true' }
				ref={ resultsRef }
			>
				{ selectedIds.length > 0 && (
					<div
						className="swh-palette-group"
						role="group"
						aria-labelledby="swh-palette-grp-bulk"
					>
						<div
							className="swh-palette-group-label"
							id="swh-palette-grp-bulk"
						>
							{ __( 'Bulk commands', 'simple-wp-helpdesk' ) } (
							{ selectedIds.length })
						</div>
						<button
							type="button"
							className="swh-palette-item swh-palette-item-primary"
							{ ...optionProps( 'bulk-close' ) }
							disabled={ bulkRunning }
						>
							<span>&#9889;</span>{ ' ' }
							<strong>
								{ __( 'Close', 'simple-wp-helpdesk' ) }
							</strong>{ ' ' }
							{ __( 'selected tickets', 'simple-wp-helpdesk' ) }
						</button>
						{ statuses.map( ( label, i ) => (
							<button
								key={ label }
								type="button"
								className="swh-palette-item"
								{ ...optionProps( `bulk-status-${ i }` ) }
								disabled={ bulkRunning }
							>
								<span>&#9889;</span>{ ' ' }
								{ sprintf(
									/* translators: %s: configured ticket status label, e.g. Resolved */
									__(
										'Mark selected as %s',
										'simple-wp-helpdesk'
									),
									label
								) }
							</button>
						) ) }
					</div>
				) }

				<div
					className="swh-palette-group"
					role="group"
					aria-labelledby="swh-palette-grp-tickets"
				>
					<div
						className="swh-palette-group-label"
						id="swh-palette-grp-tickets"
					>
						{ __( 'Tickets', 'simple-wp-helpdesk' ) }
					</div>
					{ loading && (
						<div className="swh-palette-loading" role="status">
							{ __( 'Loading…', 'simple-wp-helpdesk' ) }
						</div>
					) }
					{ rows.map( ( t ) => {
						const row = (
							<>
								<span>&#128233;</span>
								<span className="swh-palette-id">#{ t.id }</span>
								<span className="swh-palette-title">
									{ t.title }
								</span>
								<span className="swh-palette-meta">
									{ t.status }
								</span>
							</>
						);
						return selectable ? (
							<button
								key={ t.id }
								type="button"
								className="swh-palette-item"
								{ ...optionProps( `ticket-${ t.id }` ) }
							>
								{ row }
							</button>
						) : (
							<div
								key={ t.id }
								role="presentation"
								className="swh-palette-item swh-palette-item-stale"
							>
								{ row }
							</div>
						);
					} ) }
				</div>

				{ matchedViews.length > 0 && (
					<div
						className="swh-palette-group"
						role="group"
						aria-labelledby="swh-palette-grp-views"
					>
						<div
							className="swh-palette-group-label"
							id="swh-palette-grp-views"
						>
							{ __( 'Saved views', 'simple-wp-helpdesk' ) }
						</div>
						{ matchedViews.map( ( v ) => (
							<button
								key={ v.key }
								type="button"
								className="swh-palette-item"
								{ ...optionProps(
									`view-${ String( v.key ).replace(
										/[^A-Za-z0-9_-]/g,
										'-'
									) }`
								) }
							>
								<span>&#128193;</span>{ ' ' }
								{ __(
									'Switch to view:',
									'simple-wp-helpdesk'
								) }{ ' ' }
								<strong>{ v.label }</strong>
							</button>
						) ) }
					</div>
				) }
			</div>

			<div className="swh-palette-footer">
				<span>
					{ __(
						'↑↓ navigate · ↵ select · esc close',
						'simple-wp-helpdesk'
					) }
				</span>
				{ selectedIds.length > 0 && (
					<span>
						{ selectedIds.length }{ ' ' }
						{ __( 'tickets selected', 'simple-wp-helpdesk' ) }
					</span>
				) }
			</div>
		</Modal>
	);
};
