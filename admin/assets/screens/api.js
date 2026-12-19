/* Admin script of one screen: AI Provider.
   Loaded on that screen only, after admin/assets/admin.js, which calls the start functions returned
   below at their usual place in its start-up sequence (see the screenKit there). */
window.ecomaiAdminScreens = window.ecomaiAdminScreens || [];
window.ecomaiAdminScreens.push( function ( kit ) {
	'use strict';
	const { ecomaiT, setApiStatus, toast, ajax } = kit;


	/* =========================================================
	   Test API Connection
	========================================================= */

	function initTestConnection() {
		const btn = document.getElementById( 'ecomai-test-api-btn' );
		if ( ! btn ) return;

		btn.addEventListener( 'click', async () => {
			btn.disabled = true;
			btn.textContent = ecomaiT( 'Testing…' );
			setApiStatus( 'checking' );

			try {
					const usesOpenAI = !!( ECOMAI_Admin && Number( ECOMAI_Admin.provider_unavailable ) === 1 );
					const provider = usesOpenAI ? 'openai' : document.querySelector( 'input[name="settings[ecomai_provider]"]:checked' )?.value;
				if ( ! provider ) {
					setApiStatus( 'failed', ecomaiT( 'No provider selected' ) );
					toast( ecomaiT( 'Please select a provider first.' ), 'error' );
					btn.disabled    = false;
					btn.textContent = ecomaiT( 'Test Connection' );
					return;
				}

				const res = await ajax( {
					action   : 'ecomai_test_api',
					nonce    : ECOMAI_Admin.nonce,
					provider : provider,
				} );

				btn.disabled    = false;
				btn.textContent = ecomaiT( 'Test Connection' );

				if ( res.success ) {
					setApiStatus( 'connected' );
					toast( ecomaiT( 'Connected to {provider} ({ms} ms)', { provider: ( ECOMAI_Admin.providerLabels || {} )[ provider ] || provider, ms: res.data.latency_ms } ), 'success' );
					loadModels();
				} else {
					const errMsg = res.data?.message || ecomaiT( 'Connection failed.' );
					setApiStatus( 'failed', errMsg );
					toast( errMsg, 'error' );
				}
			} catch ( e ) {
				btn.disabled    = false;
				btn.textContent = ecomaiT( 'Test Connection' );
				setApiStatus( 'failed', e.message );
				toast( ecomaiT( 'Connection test error: ' ) + e.message, 'error' );
			}
		} );
	}

	/**
	 * Fills a model dropdown from the server's answer.
	 *
	 * The chosen model stays in the list even when the provider no longer lists it, marked
	 * as such: opening the page must never change the setting by itself. Under the dropdown,
	 * one line says where the list comes from (the provider, or the built-in list).
	 */
	function fillModelSelect( select, data, current ) {
		const safe = ( value ) => String( value ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ] ) );
		const rows = data.models.slice();
		if ( current && ! rows.some( ( m ) => m.id === current ) ) {
			rows.unshift( { id: current, name: data.live && data.unlisted ? data.unlisted.replace( '%s', current ) : current } );
		}
		select.innerHTML = rows.map( ( m ) =>
			`<option value="${ safe( m.id ) }" ${ m.id === current ? 'selected' : '' }>${ safe( m.name || m.id ) }</option>`
		).join( '' );
		const row = select.closest( '.ecomai-form-row' ) || select.parentNode.parentNode;
		let note  = row.querySelector( '.ecomai-model-source' );
		if ( ! note ) {
			note           = document.createElement( 'p' );
			note.className = 'ecomai-help ecomai-model-source';
			row.appendChild( note );
		}
		note.textContent = data.source || '';
	}

	/* =========================================================
	   Load Models from API
	========================================================= */

	async function loadModels( refresh ) {
		const select = document.getElementById( 'ecomai-model-select' );
		if ( ! select ) return;

		// Remembered before the list is emptied, or "Loading…" would be taken for the choice.
		select.dataset.current = select.dataset.current || select.value || '';
		select.innerHTML = '';
		select.appendChild( new Option( ecomaiT( 'Loading…' ) ) );
		select.disabled  = true;

		// When the saved provider is not one this site can use (provider_unavailable=1),
		// the assistant answers with OpenAI, so the Model card lists OpenAI's models.
		// The server applies the same rule in ajax_get_models().
		const usesOpenAI = !!( ECOMAI_Admin && Number( ECOMAI_Admin.provider_unavailable ) === 1 );
		const radioProvider  = document.querySelector( 'input[name="settings[ecomai_provider]"]:checked' )?.value;
		const effectiveProvider = usesOpenAI ? 'openai' : radioProvider;

		const res = await ajax( {
			action   : 'ecomai_get_models',
			nonce    : ECOMAI_Admin.nonce,
			provider : effectiveProvider,
			refresh  : refresh ? 1 : '',
		} );

			// The list is loaded: the select can be used again.
			select.disabled = false;

		if ( res.success && Array.isArray( res.data.models ) ) {
				const current = select.dataset.current || '';
				fillModelSelect( select, res.data, current );
				select.dataset.current = select.value || current;
		} else {
			select.innerHTML = '';
			select.appendChild( new Option( ecomaiT( 'Could not load models' ), '' ) );
		}
	}

	function initProviderCards() {
		document.querySelectorAll( '.ecomai-provider-card' ).forEach( card => {
			card.addEventListener( 'click', ( e ) => {
				// The "Get API key" link opens the provider's site; it does not choose the provider.
				if ( e.target && e.target.closest && e.target.closest( '.ecomai-provider-card-link' ) ) {
					return;
				}
				// One card selected at a time.
				const grid = card.closest( '.ecomai-provider-grid' );
				if ( grid ) {
					grid.querySelectorAll( '.ecomai-provider-card' ).forEach( c => c.classList.remove( 'selected' ) );
				}
				card.classList.add( 'selected' );
				const radio = card.querySelector( 'input[type="radio"]' );
				if ( radio ) radio.checked = true;

				// A new provider: its own model list replaces the previous one.
				if ( radio && radio.name === 'settings[ecomai_provider]' ) {
					const modelSelect = document.getElementById( 'ecomai-model-select' );
					if ( modelSelect ) {
						modelSelect.dataset.current = ''; // The other provider's model must not follow.
						modelSelect.innerHTML = '';
						modelSelect.appendChild( new Option( ecomaiT( '— select after entering API key —' ), '' ) );
					}
				}
			} );
		} );
	}

	/* =========================================================
	   Save API Key
	========================================================= */

	function initSaveApiKey() {
		const btn = document.getElementById( 'ecomai-save-key-btn' );
		if ( ! btn ) return;

		btn.addEventListener( 'click', async () => {
			const keyInput = document.getElementById( 'ecomai-api-key-input' );
			const key      = keyInput?.value?.trim();

			if ( ! key ) {
				toast( ecomaiT( 'Please enter an API key first.' ), 'error' );
				return;
			}

				const usesOpenAI = !!( ECOMAI_Admin && Number( ECOMAI_Admin.provider_unavailable ) === 1 );
				const provider = usesOpenAI ? 'openai' : ( document.querySelector( 'input[name="settings[ecomai_provider]"]:checked' )?.value || 'openai' );

			btn.disabled    = true;
			btn.textContent = ecomaiT( 'Saving…' );

			const res = await ajax( {
				action  : 'ecomai_save_api_key',
				nonce   : ECOMAI_Admin.nonce,
				provider: provider,
				api_key : key,
			} );

			btn.disabled    = false;
			btn.textContent = ecomaiT( 'Save Key' );

			if ( res.success ) {
				toast( res.data?.message || ecomaiT( 'API key saved!' ), 'success' );
				// Show the "✓ Key saved" indicator and clear the input field for security.
				const indicator = document.getElementById( 'ecomai-key-stored-indicator' );
				if ( indicator ) indicator.classList.remove( 'ecomai-hidden' );
				if ( keyInput ) keyInput.value = '';
			} else {
				toast( res.data?.message || ecomaiT( 'Failed to save API key.' ), 'error' );
			}
		} );

		// Load Models button.
		// The lists are shown as soon as the page opens (from the copy kept for 12 hours, so
		// this costs nothing); the refresh buttons ask the provider again.
		if ( document.getElementById( 'ecomai-model-select' ) ) {
			loadModels();
		}
		document.getElementById( 'ecomai-model-select' )?.addEventListener( 'change', ( e ) => { e.target.dataset.current = e.target.value; } );
		document.getElementById( 'ecomai-load-models-btn' )?.addEventListener( 'click', () => {
			loadModels( true );
		} );

		// API key show/hide toggle.
		document.getElementById( 'ecomai-api-key-toggle' )?.addEventListener( 'click', () => {
			const input   = document.getElementById( 'ecomai-api-key-input' );
			if ( ! input ) return;
			const visible = input.type === 'text';
			input.type    = visible ? 'password' : 'text';
			document.querySelector( '.ecomai-eye-show' )?.classList.toggle( 'ecomai-hidden', ! visible );
			document.querySelector( '.ecomai-eye-hide' )?.classList.toggle( 'ecomai-hidden', visible );
		} );
	}

	return { initTestConnection, initProviderCards, initSaveApiKey };
} );
