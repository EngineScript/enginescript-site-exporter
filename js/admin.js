/*
 * EngineScript Site Exporter — Admin Scripts
 *
 * Enqueued only on the registered single-site or Network Admin exporter page.
 *
 * Package: EngineScript_Site_Exporter
 * Since:   2.0.0
 */

( () => {
	// biome-ignore lint/suspicious/noRedundantUseStrict: WordPress loads this file as a classic script, not a module, so the directive is needed.
	'use strict';

	const STATUS_INTERVAL = 5000;

	function handleDeleteSubmit( event ) {
		const confirmMessage = event.currentTarget?.dataset?.sseConfirmMessage;

		if ( ! confirmMessage ) {
			// eslint-disable-next-line no-console -- Tells a developer why the form refuses to submit.
			console.warn(
				'Site Exporter delete confirmation form is missing data-sse-confirm-message.',
			);
			event.preventDefault();
			return;
		}

		// eslint-disable-next-line no-alert -- Deleting an export cannot be undone, so the browser asks first.
		if ( ! globalThis.confirm( confirmMessage ) ) {
			event.preventDefault();
		}
	}

	// Send the export form once, and say that the export is starting.
	function handleExportSubmit( event ) {
		const form = event.currentTarget;

		if ( form.dataset.sseSubmitted === 'true' ) {
			event.preventDefault();
			return;
		}

		form.dataset.sseSubmitted = 'true';

		const button = form.querySelector( '[type="submit"]' );
		if ( button ) {
			button.disabled = true;
		}

		const status = form.querySelector( '.sse-export-status' );
		if ( status ) {
			status.textContent = form.dataset.sseBusyText || '';
		}
	}

	// A page restored from the back-forward cache keeps its disabled button; make the form usable again.
	function resetExportForms( event ) {
		if ( ! event.persisted ) {
			return;
		}

		document.querySelectorAll( '.sse-export-form' ).forEach( ( form ) => {
			delete form.dataset.sseSubmitted;

			const button = form.querySelector( '[type="submit"]' );
			if ( button ) {
				button.disabled = false;
			}

			const status = form.querySelector( '.sse-export-status' );
			if ( status ) {
				status.textContent = '';
			}
		} );
	}

	// Show the state of the export. Writing the same text again would make a screen reader repeat it.
	function showExportStatus( panel, message ) {
		const text = panel.querySelector( '.sse-export-status' );

		if ( text && message && text.textContent !== message ) {
			text.textContent = message;
		}
	}

	// Ask for the state of the running export until it has ended, then show the result.
	async function pollExportStatus( panel ) {
		let status = null;

		try {
			const response = await globalThis.fetch( panel.dataset.sseStatusUrl, {
				credentials: 'same-origin',
				cache: 'no-store',
			} );

			// Refused, for example because the login or the page's nonce has expired: only a new page load can help.
			if ( response.status === 400 || response.status === 403 ) {
				showExportStatus( panel, panel.dataset.sseExpiredText );
				panel.querySelector( '.spinner' )?.classList.remove( 'is-active' );
				panel.querySelector( '.sse-export-hint' )?.remove();
				return;
			}

			status = ( await response.json() )?.data;
		} catch {
			// A failed request says nothing about the export; ask again.
		}

		if ( status?.running === false ) {
			globalThis.location.reload();
			return;
		}

		showExportStatus( panel, status?.message );
		globalThis.setTimeout( pollExportStatus, STATUS_INTERVAL, panel );
	}

	document.querySelectorAll( '.sse-export-progress' ).forEach( ( panel ) => {
		globalThis.setTimeout( pollExportStatus, STATUS_INTERVAL, panel );
	} );

	document.querySelectorAll( '.sse-confirm-delete' ).forEach( ( form ) => {
		form.addEventListener( 'submit', handleDeleteSubmit );
	} );

	document.querySelectorAll( '.sse-export-form' ).forEach( ( form ) => {
		form.addEventListener( 'submit', handleExportSubmit );
	} );

	globalThis.addEventListener( 'pageshow', resetExportForms );
} )();
