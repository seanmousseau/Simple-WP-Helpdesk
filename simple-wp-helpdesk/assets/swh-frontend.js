/**
 * Simple WP Helpdesk — frontend ticket form interactions.
 *
 * Handles file type/size validation, inline error display, the
 * ticket lookup form toggle, CSAT widget, template selector,
 * drag-and-drop file upload, and upload progress.
 *
 * @since 2.0.0
 * @package Simple_WP_Helpdesk
 */

document.addEventListener( 'DOMContentLoaded', function () {
	if ( typeof swhConfig === 'undefined' ) {
		return;
	}

	/**
	 * Displays or clears a file validation error message below the given input.
	 *
	 * @param {HTMLInputElement} input   - The file input element.
	 * @param {string}           message - The error text to display, or empty string to clear.
	 */
	function swhShowFileError( input, message ) {
		const existing = input.parentNode.querySelector( '.swh-file-error' );
		if ( existing ) { existing.remove(); }
		if ( message ) {
			const div       = document.createElement( 'div' );
			div.className   = 'swh-file-error';
			div.textContent = message;
			div.setAttribute( 'role', 'alert' );
			input.setAttribute( 'aria-describedby', 'swh-file-error-' + input.name );
			div.id = 'swh-file-error-' + input.name;
			input.parentNode.insertBefore( div, input.nextSibling );
		} else {
			input.removeAttribute( 'aria-describedby' );
		}
	}

	const maxBytes = swhConfig.maxMb * 1024 * 1024;

	/**
	 * Returns an SVG DOM element for a file icon matching the given extension.
	 *
	 * Uses hardcoded SVG path data (no user input); built via DOM to avoid innerHTML.
	 *
	 * @param {string} ext - Lowercase file extension.
	 * @return {SVGElement} SVG element with aria-hidden.
	 */
	function swhFileIconEl( ext ) {
		const imgExts = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg' ];
		const docExts = [ 'doc', 'docx', 'txt', 'rtf', 'odt' ];
		let pathD;
		if ( imgExts.indexOf( ext ) !== -1 ) {
			pathD = 'M21 15l-5-5L5 21M3 3h18v18H3z M8.5 10a1.5 1.5 0 100-3 1.5 1.5 0 000 3z';
		} else if ( [ 'pdf' ].indexOf( ext ) !== -1 ) {
			pathD = 'M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm-1 1v5h5M8 13h8M8 17h8M8 9h2';
		} else if ( docExts.indexOf( ext ) !== -1 ) {
			pathD = 'M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm-1 1v5h5M8 13h8M8 17h5';
		} else {
			pathD = 'M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8l-6-6zm-1 1v5h5';
		}
		const ns  = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS( ns, 'svg' );
		svg.setAttribute( 'class', 'swh-file-icon' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '2' );
		svg.setAttribute( 'stroke-linecap', 'round' );
		svg.setAttribute( 'stroke-linejoin', 'round' );
		svg.setAttribute( 'aria-hidden', 'true' );
		const path = document.createElementNS( ns, 'path' );
		path.setAttribute( 'd', pathD );
		svg.appendChild( path );
		return svg;
	}

	/**
	 * Formats a byte count as a human-readable string.
	 *
	 * @param {number} bytes - File size in bytes.
	 * @return {string} E.g. "1.2 MB" or "340 KB".
	 */
	function swhFormatSize( bytes ) {
		if ( bytes >= 1048576 ) { return ( bytes / 1048576 ).toFixed( 1 ) + ' MB'; }
		if ( bytes >= 1024 )    { return Math.round( bytes / 1024 ) + ' KB'; }
		return bytes + ' B';
	}

	/**
	 * Validates the given FileList; calls swhShowFileError on failure.
	 *
	 * @param {HTMLInputElement} input - The file input.
	 * @param {FileList}         files - Files to validate.
	 * @return {boolean} True if all files pass validation.
	 */
	function swhValidateFiles( input, files ) {
		swhShowFileError( input, '' );
		if ( swhConfig.maxFiles > 0 && files.length > swhConfig.maxFiles ) {
			swhShowFileError( input, swhConfig.i18n.maxFilesError.replace( '%d', swhConfig.maxFiles ) );
			return false;
		}
		let errorMsg = '';
		for ( let i = 0; i < files.length; i++ ) {
			const file = files[ i ];
			const ext  = file.name.split( '.' ).pop().toLowerCase();
			if ( swhConfig.allowedExts.indexOf( ext ) === -1 ) {
				errorMsg += swhConfig.i18n.invalidType.replace( '%s', file.name ) + '\n';
			}
			if ( file.size > maxBytes ) {
				errorMsg += swhConfig.i18n.sizeExceeded.replace( '%s', file.name ).replace( '%d', swhConfig.maxMb ) + '\n';
			}
		}
		if ( errorMsg !== '' ) {
			swhShowFileError( input, errorMsg );
			return false;
		}
		return true;
	}

	/**
	 * Builds a file-summary line showing icon + name + size using safe DOM methods.
	 *
	 * @param {File} file - A File object from a FileList.
	 * @return {HTMLElement} A span containing the icon, name, and size.
	 */
	function swhBuildFileSummary( file ) {
		const ext  = file.name.split( '.' ).pop().toLowerCase();
		const span = document.createElement( 'span' );
		span.className = 'swh-attachment-item';
		span.appendChild( swhFileIconEl( ext ) );
		const name      = document.createElement( 'span' );
		name.textContent = file.name;
		const size      = document.createElement( 'span' );
		size.className  = 'swh-file-size';
		size.textContent = '(' + swhFormatSize( file.size ) + ')';
		span.appendChild( name );
		span.appendChild( size );
		return span;
	}

	/**
	 * Upgrades all .swh-file-input elements: drag-and-drop (#273),
	 * file summary with icons and sizes (#274), and validation.
	 */
	document.querySelectorAll( '.swh-file-input' ).forEach( function ( input ) {
		const wrap = input.parentNode;

		if ( wrap.classList.contains( 'swh-drop-zone' ) ) {
			return; // Already upgraded.
		}

		const zone      = document.createElement( 'div' );
		zone.className  = 'swh-drop-zone';

		const lbl       = document.createElement( 'div' );
		lbl.className   = 'swh-drop-zone-label';
		const strong    = document.createElement( 'strong' );
		strong.textContent = ( swhConfig.i18n && swhConfig.i18n.dropLabel ) || 'Choose files or drag & drop here';
		lbl.appendChild( strong );

		const selected      = document.createElement( 'div' );
		selected.className  = 'swh-drop-zone-selected';

		wrap.insertBefore( zone, input );
		zone.appendChild( input );
		zone.appendChild( lbl );
		zone.appendChild( selected );

		function updateSelected( files ) {
			while ( selected.firstChild ) { selected.removeChild( selected.firstChild ); }
			if ( ! files || files.length === 0 ) { return; }
			Array.from( files ).forEach( function ( f ) {
				selected.appendChild( swhBuildFileSummary( f ) );
			} );
		}

		input.addEventListener( 'change', function () {
			if ( swhValidateFiles( input, input.files ) ) {
				updateSelected( input.files );
			} else {
				input.value = '';
				updateSelected( null );
			}
		} );

		// Drag-and-drop events.
		zone.addEventListener( 'dragover', function ( e ) {
			e.preventDefault();
			zone.classList.add( 'swh-drop-zone--dragover' );
		} );

		zone.addEventListener( 'dragleave', function ( e ) {
			if ( ! zone.contains( e.relatedTarget ) ) {
				zone.classList.remove( 'swh-drop-zone--dragover' );
			}
		} );

		zone.addEventListener( 'drop', function ( e ) {
			e.preventDefault();
			zone.classList.remove( 'swh-drop-zone--dragover' );
			const dt = e.dataTransfer;
			if ( ! dt || ! dt.files || dt.files.length === 0 ) { return; }
			let attached = false;
			try {
				// Assign dropped files to the input (modern browsers support DataTransfer constructor).
				const transfer = new DataTransfer();
				Array.from( dt.files ).forEach( function ( f ) { transfer.items.add( f ); } );
				input.files = transfer.files;
				attached = input.files && input.files.length > 0;
			} catch ( err ) {
				// DataTransfer constructor not supported — files cannot be attached.
			}
			if ( attached && swhValidateFiles( input, input.files ) ) {
				updateSelected( input.files );
			} else {
				if ( attached ) { input.value = ''; }
				updateSelected( null );
			}
		} );
	} );

	/**
	 * Replaces .swh-timestamp text with a human-relative string ("3 hours ago", etc.).
	 */
	document.querySelectorAll( '.swh-timestamp' ).forEach( function ( el ) {
		const iso  = el.getAttribute( 'datetime' );
		if ( ! iso ) { return; }
		const then = new Date( iso ).getTime();
		const now  = Date.now();
		const diff = Math.floor( ( now - then ) / 1000 );
		let label;
		if ( diff < 60 ) {
			label = 'just now';
		} else if ( diff < 3600 ) {
			const m = Math.floor( diff / 60 );
			label = m + ' minute' + ( m === 1 ? '' : 's' ) + ' ago';
		} else if ( diff < 86400 ) {
			const h = Math.floor( diff / 3600 );
			label = h + ' hour' + ( h === 1 ? '' : 's' ) + ' ago';
		} else if ( diff < 172800 ) {
			label = 'Yesterday';
		} else {
			const d = Math.floor( diff / 86400 );
			label = d + ' days ago';
		}
		el.textContent = label;
	} );

	/**
	 * Lookup form toggle with CSS slide/fade transition (#272).
	 * The form starts hidden via CSS (max-height: 0); toggling the
	 * .swh-lookup-visible class triggers the transition.
	 */
	const toggleLink = document.getElementById( 'swh-toggle-lookup' );
	if ( toggleLink ) {
		const lookupForm = document.getElementById( 'swh-lookup-form' );
		toggleLink.setAttribute( 'aria-expanded', 'false' );

		toggleLink.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			const expanded = lookupForm.classList.contains( 'swh-lookup-visible' );
			if ( ! expanded ) {
				lookupForm.removeAttribute( 'hidden' );
				lookupForm.setAttribute( 'aria-hidden', 'false' );
				lookupForm.classList.add( 'swh-lookup-visible' );
			} else {
				lookupForm.classList.remove( 'swh-lookup-visible' );
				lookupForm.setAttribute( 'aria-hidden', 'true' );
				lookupForm.addEventListener(
					'transitionend',
					function onEnd( event ) {
						if ( event.target !== lookupForm ) { return; }
						lookupForm.removeEventListener( 'transitionend', onEnd );
						if ( ! lookupForm.classList.contains( 'swh-lookup-visible' ) ) {
							lookupForm.setAttribute( 'hidden', '' );
						}
					}
				);
			}
			toggleLink.setAttribute( 'aria-expanded', String( ! expanded ) );
		} );
	}

	/**
	 * CSAT star widget (#262 keyboard, #275 auto-dismiss).
	 *
	 * Radiogroup semantics: arrow keys cycle focus; Enter/Space selects.
	 * Auto-dismisses after 60 s if the client ignores the widget.
	 */
	const csatBox = document.getElementById( 'swh-csat' );
	if ( csatBox ) {
		const stars      = Array.from( csatBox.querySelectorAll( '.swh-csat-star' ) );
		const skipLink   = document.getElementById( 'swh-csat-skip' );
		const thanksBox  = document.getElementById( 'swh-csat-thanks' );
		const successBox = document.getElementById( 'swh-close-success' );

		// Apply radiogroup semantics to the star container (#262).
		const starsContainer = csatBox.querySelector( '.swh-csat-stars' );
		if ( starsContainer ) {
			starsContainer.setAttribute( 'role', 'radiogroup' );
			starsContainer.setAttribute( 'aria-label',
				( swhConfig.i18n && swhConfig.i18n.csatGroupLabel ) || 'Rate your support experience' );
		}
		stars.forEach( function ( btn, idx ) {
			btn.setAttribute( 'role', 'radio' );
			btn.setAttribute( 'aria-checked', 'false' );
			btn.setAttribute( 'tabindex', idx === 0 ? '0' : '-1' );
		} );

		function swhHighlightUpTo( upTo ) {
			stars.forEach( function ( s, i ) {
				s.classList.toggle( 'swh-csat-star--active', i <= upTo );
			} );
		}

		// Hover.
		stars.forEach( function ( btn, idx ) {
			btn.addEventListener( 'mouseenter', function () { swhHighlightUpTo( idx ); } );
		} );
		csatBox.addEventListener( 'mouseleave', function () {
			stars.forEach( function ( s ) { s.classList.remove( 'swh-csat-star--active' ); } );
		} );

		// Arrow-key navigation (#262).
		stars.forEach( function ( btn, idx ) {
			btn.addEventListener( 'keydown', function ( e ) {
				let next = idx;
				if ( e.key === 'ArrowRight' || e.key === 'ArrowUp' ) {
					next = Math.min( idx + 1, stars.length - 1 );
				} else if ( e.key === 'ArrowLeft' || e.key === 'ArrowDown' ) {
					next = Math.max( idx - 1, 0 );
				} else if ( e.key === 'Enter' || e.key === ' ' ) {
					e.preventDefault();
					btn.click();
					return;
				} else {
					return;
				}
				e.preventDefault();
				stars.forEach( function ( s, i ) { s.setAttribute( 'tabindex', i === next ? '0' : '-1' ); } );
				stars[ next ].focus();
				swhHighlightUpTo( next );
			} );
		} );

		// A busy (503) or failed (500) reply: say so in a live region and keep the stars usable for a retry.
		function swhCsatError( message ) {
			let err = csatBox.querySelector( '.swh-csat-error' );
			if ( ! err ) {
				err = document.createElement( 'p' );
				err.className = 'swh-csat-error';
				err.setAttribute( 'role', 'alert' );
				err.style.margin = '8px 0 0 0';
				csatBox.appendChild( err );
			}
			err.textContent = message || csatBox.getAttribute( 'data-error-text' ) || 'Your rating could not be saved. Please try again.';
		}

		function swhSubmitCsat( rating ) {
			const staleError = csatBox.querySelector( '.swh-csat-error' );
			if ( staleError ) { staleError.textContent = ''; }
			const ticketId = csatBox.getAttribute( 'data-ticket' );
			const nonce    = csatBox.getAttribute( 'data-nonce' );
			const ajaxUrl  = csatBox.getAttribute( 'data-ajaxurl' );
			const body     = 'action=swh_submit_csat&ticket_id=' + encodeURIComponent( ticketId ) +
				'&rating=' + encodeURIComponent( rating ) + '&nonce=' + encodeURIComponent( nonce );
			const xhr = new XMLHttpRequest();
			xhr.open( 'POST', ajaxUrl );
			xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
			xhr.onload = function () {
				try {
					const json = JSON.parse( xhr.responseText );
					if ( ! json.success && 409 === xhr.status && json.data ) {
						// Already rated for this closure: show the stored rating, not the thanks text.
						const kept = parseInt( json.data.rating, 10 );
						const text = ( json.data.message || '' ) + ( kept > 0 ? ' ' + ( csatBox.getAttribute( 'data-rated-text' ) || 'Your rating: %d of 5' ).replace( '%d', String( kept ) ) : '' );
						csatBox.style.display = 'none';
						if ( thanksBox ) {
							thanksBox.textContent   = text;
							thanksBox.style.display = '';
							thanksBox.focus( { preventScroll: false } );
						}
						return;
					}
					if ( json.success ) {
						csatBox.style.display = 'none';
						if ( thanksBox ) {
							thanksBox.style.display = '';
							// (#342) Move focus to the success message so AT users learn their submit worked.
							thanksBox.focus( { preventScroll: false } );
						}
						return;
					}
					swhCsatError( json.data && json.data.message ? String( json.data.message ) : '' );
				} catch ( err ) {
					// Malformed response: say so, leave the widget usable so the client can retry.
					swhCsatError( '' );
				}
			};
			xhr.onerror = function () {
				// Network failure: say so, leave the widget usable so the client can retry.
				swhCsatError( '' );
			};
			xhr.send( body );
		}

		stars.forEach( function ( btn, idx ) {
			btn.addEventListener( 'click', function () {
				stars.forEach( function ( s ) { s.setAttribute( 'aria-checked', 'false' ); } );
				btn.setAttribute( 'aria-checked', 'true' );
				swhHighlightUpTo( idx );
				swhSubmitCsat( btn.getAttribute( 'data-rating' ) );
			} );
		} );

		if ( skipLink ) {
			skipLink.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				csatBox.style.display = 'none';
				if ( successBox ) { successBox.style.display = ''; }
			} );
		}

		// (#342) Esc dismisses the CSAT widget — same behaviour as the 60-second auto-dismiss.
		csatBox.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' && csatBox.style.display !== 'none' ) {
				csatBox.style.display = 'none';
				if ( successBox ) { successBox.style.display = ''; }
			}
		} );

		// #275: Auto-dismiss after 60 s if the client ignores the widget.
		setTimeout( function () {
			if ( csatBox.style.display !== 'none' ) {
				csatBox.style.display = 'none';
				if ( successBox ) { successBox.style.display = ''; }
			}
		}, 60000 );
	}

	/**
	 * Ticket template selector — pre-fills the description textarea.
	 */
	const requestTypeSelect = document.getElementById( 'swh-request-type' );
	if ( requestTypeSelect && swhConfig.templates && swhConfig.templates.length > 0 ) {
		const descField = document.getElementById( 'swh-desc' );
		requestTypeSelect.addEventListener( 'change', function () {
			if ( ! descField ) { return; }
			const selected = this.value;
			if ( ! selected ) { return; }
			const tmpl = swhConfig.templates.find( function ( t ) { return t.label === selected; } );
			if ( tmpl ) {
				if ( descField.value === '' || swhConfig.templates.some( function ( t ) { return t.body === descField.value; } ) ) {
					descField.value = tmpl.body;
				}
			}
		} );
	}

	/**
	 * Upload progress indicator (#256) — determinate XHR bar when files are attached.
	 *
	 * Intercepts submit when files are selected. Uses XHR upload.onprogress for a
	 * real percentage bar (0–90% upload, 90–100% server processing). On completion,
	 * navigates to the server's response URL (follows redirects transparently).
	 * Falls back to standard form submit on XHR network error.
	 *
	 * Note: when server-side validation fails (same URL returned, no redirect), the
	 * browser navigates to the form URL via GET and the form renders without error
	 * detail — this is an intentional tradeoff to avoid injecting arbitrary server HTML.
	 */
	const ticketForm = document.getElementById( 'swh-ticket-form' );
	if ( ticketForm ) {
		ticketForm.addEventListener( 'submit', function ( e ) {
			const fileInput = ticketForm.querySelector( '.swh-file-input' );
			if ( ! fileInput || fileInput.files.length === 0 ) { return; } // No files — standard submit.

			e.preventDefault();

			const submitBtn = ticketForm.querySelector( '[type="submit"]' );
			if ( submitBtn ) {
				submitBtn.disabled = true;
				submitBtn.value    = ( swhConfig.i18n && swhConfig.i18n.uploading ) || 'Uploading\u2026';
			}

			const wrap     = document.createElement( 'div' );
			wrap.className = 'swh-progress-bar';
			const fill     = document.createElement( 'div' );
			fill.className = 'swh-progress-fill';
			fill.style.width = '0%';
			wrap.appendChild( fill );
			ticketForm.appendChild( wrap );

			const xhr = new XMLHttpRequest();

			xhr.upload.addEventListener( 'progress', function ( ev ) {
				if ( ev.lengthComputable ) {
					// Cap at 90%: last 10% reserved for server-side processing.
					fill.style.width = Math.round( ( ev.loaded / ev.total ) * 90 ) + '%';
				}
			} );

			xhr.addEventListener( 'load', function () {
				if ( xhr.status >= 200 && xhr.status < 300 ) {
					fill.style.width = '100%';
					// Replace the wrapper with the server-rendered response so the
					// inline success notice and ticket link are preserved.  If the
					// wrapper cannot be located in the response, fall back to a GET
					// reload of the same URL.
					var parser  = new window.DOMParser();
					var respDoc = parser.parseFromString( xhr.responseText, 'text/html' );
					var respWrap = respDoc.querySelector( '.swh-helpdesk-wrapper' );
					var curWrap  = ticketForm.closest( '.swh-helpdesk-wrapper' );
					if ( respWrap && curWrap ) {
						curWrap.replaceWith( document.adoptNode( respWrap ) );
					} else {
						window.location.href = xhr.responseURL || ticketForm.action;
					}
				} else {
					_xhrRestore();
					swhShowFileError( fileInput, ( swhConfig.i18n && swhConfig.i18n.uploadError ) || 'Upload failed. Please try again.' );
				}
			} );

			function _xhrRestore() {
				if ( submitBtn ) {
					submitBtn.disabled = false;
					submitBtn.value    = ( swhConfig.i18n && swhConfig.i18n.submitLabel ) || 'Submit Ticket';
				}
				wrap.remove();
			}

			xhr.addEventListener( 'error', function () {
				_xhrRestore();
				swhShowFileError( fileInput, ( swhConfig.i18n && swhConfig.i18n.uploadError ) || 'Upload failed. Please try again.' );
			} );

			xhr.addEventListener( 'timeout', function () {
				_xhrRestore();
				swhShowFileError( fileInput, ( swhConfig.i18n && swhConfig.i18n.uploadError ) || 'Upload timed out. Please try again.' );
			} );

			// FormData(form) omits submit buttons per spec; append manually so the
			// PHP handler's isset($_POST['swh_submit_ticket']) guard is satisfied.
			var formData = new FormData( ticketForm );
			if ( submitBtn && submitBtn.name ) {
				formData.append( submitBtn.name, submitBtn.value );
			}

			xhr.open( 'POST', ticketForm.action );
			xhr.timeout = 120000;
			xhr.send( formData );
		} );
	}

	// Focus the first error alert on page load so screen reader users hear it immediately (#336).
	var firstError = document.querySelector( '.swh-alert-error' );
	if ( firstError ) {
		firstError.setAttribute( 'tabindex', '-1' );
		firstError.focus( { preventScroll: false } );
	}
} );
