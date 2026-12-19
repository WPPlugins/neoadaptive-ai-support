/* Admin script of one screen: Dashboard.
   Loaded on that screen only, after admin/assets/admin.js, which calls the start functions returned
   below at their usual place in its start-up sequence (see the screenKit there). */
window.ecomaiAdminScreens = window.ecomaiAdminScreens || [];
window.ecomaiAdminScreens.push( function ( kit ) {
	'use strict';
	const { ecomaiT, ajax, toast } = kit;


	/* =========================================================
	   Clear Cache
	========================================================= */

	function initClearCache() {
		// Both dashboard buttons: header button (ecomai-clear-cache-btn) and quick-action card (ecomai-clear-cache-btn2).
		const cacheButtons = [
			document.getElementById( 'ecomai-clear-cache-btn' ),
			document.getElementById( 'ecomai-clear-cache-btn2' ),
		];

		cacheButtons.forEach( btn => {
			if ( ! btn ) return;
			btn.addEventListener( 'click', async () => {
				btn.disabled    = true;
				const origText  = btn.textContent;
				btn.textContent = ecomaiT( 'Clearing…' );

				const res = await ajax( { action: 'ecomai_clear_cache', nonce: ECOMAI_Admin.nonce } );
				toast( res.success ? ecomaiT( 'Cache cleared!' ) : ecomaiT( 'Failed to clear cache.' ), res.success ? 'success' : 'error' );

				btn.disabled    = false;
				btn.textContent = origText;
			} );
		} );
	}

	/* =========================================================
	   Dashboard — Preview & Test Connection
	========================================================= */

	function initDashboardActions() {
		// Open Preview button — shows the preview modal with chatbot iframe.
		const previewBtn   = document.getElementById( 'ecomai-preview-btn' );
		const previewModal = document.getElementById( 'ecomai-preview-modal' );

		if ( previewBtn && previewModal ) {
			previewBtn.addEventListener( 'click', () => {
				previewModal.classList.remove( 'ecomai-hidden' );
				// Refresh the iframe to get a fresh preview.
				const iframe = document.getElementById( 'ecomai-preview-iframe' );
				if ( iframe ) iframe.src = iframe.src.split( '?' )[0] + '?ecomai_preview=1&t=' + Date.now();
			} );

			// Close modal button.
			previewModal.querySelector( '.ecomai-modal-close' )?.addEventListener( 'click', () => {
				previewModal.classList.add( 'ecomai-hidden' );
			} );

			// Close on backdrop click.
			previewModal.addEventListener( 'click', e => {
				if ( e.target === previewModal ) {
					previewModal.classList.add( 'ecomai-hidden' );
				}
			} );
		}

		// Dashboard Test Connection button.
		const testBtn    = document.getElementById( 'ecomai-test-connection-btn' );
		const testResult = document.getElementById( 'ecomai-connection-test-result' );

		if ( testBtn ) {
			testBtn.addEventListener( 'click', async () => {
				testBtn.disabled    = true;
				testBtn.textContent = ecomaiT( 'Testing…' );
				if ( testResult ) {
					testResult.textContent = '';
					testResult.className   = 'ecomai-badge';
				}

				const res = await ajax( { action: 'ecomai_test_api', nonce: ECOMAI_Admin.nonce } );

				testBtn.disabled    = false;
				testBtn.textContent = ecomaiT( 'Test Connection' );

				if ( res.success ) {
					toast( ecomaiT( 'Connected ({ms} ms)', { ms: res.data.latency_ms } ), 'success' );
					if ( testResult ) {
						testResult.textContent = ecomaiT( 'Connected: {ms} ms', { ms: res.data.latency_ms } );
						testResult.className   = 'ecomai-badge connected';
					}
				} else {
					const errMsg = res.data?.message || ecomaiT( 'Connection failed.' );
					toast( errMsg, 'error' );
					if ( testResult ) {
						testResult.textContent = errMsg;
						testResult.className   = 'ecomai-badge failed';
					}
				}
			} );
		}
	}

	return { initClearCache, initDashboardActions };
} );

// Review request card (ECOMAI_Admin_Review::render_card()): saves the answer and hides the card.
( function () {
	'use strict';
	function start() {
		var card = document.getElementById( 'ecomai-review-card' );
		if ( ! card || ! window.ECOMAI_Admin ) {
			return;
		}
		card.addEventListener( 'click', function ( e ) {
			var el = e.target.closest ? e.target.closest( '[data-ecomai-review]' ) : null;
			if ( ! el ) {
				return;
			}
			var body = new FormData();
			body.append( 'action', 'ecomai_review_request' );
			body.append( 'nonce', window.ECOMAI_Admin.nonce );
			body.append( 'answer', el.getAttribute( 'data-ecomai-review' ) );
			fetch( window.ECOMAI_Admin.ajax_url, { method: 'POST', body: body, credentials: 'same-origin' } ).catch( function () {} );
			card.hidden = true;
		} );
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
