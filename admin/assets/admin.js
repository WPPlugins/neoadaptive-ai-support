/**
 * NeoAdaptive AI Support — Admin Panel JS
 *
 * Vanilla JS, no jQuery dependency.
 * @package ECOMAI
 */

( function () {
	'use strict';

	// Diagnostic lines are written to the browser console only when WP_DEBUG is on.
	const ecomaiDebugLog = ( window.ECOMAI_Admin && window.ECOMAI_Admin.debug ) ? console.log.bind( console ) : function () {};

	/* =========================================================
	   Helpers
	========================================================= */

	/**
	 * Text in the admin's language: looked up by its English wording in ECOMAI_Admin.t (filled
	 * with __() in PHP), English when missing. {name} tokens are replaced from `replacements`.
	 */
	function ecomaiT( text, replacements = {} ) {
		const map = ( window.ECOMAI_Admin && window.ECOMAI_Admin.t ) || {};
		let value = map[ text ] || text;
		Object.keys( replacements || {} ).forEach( token => {
			value = String( value ).split( '{' + token + '}' ).join( replacements[ token ] );
		} );
		return value;
	}

	function ecomaiAdminText( key, fallback = '', replacements = {} ) {
		const i18n = ( window.ECOMAI_Admin && window.ECOMAI_Admin.i18n ) || {};
		let value = i18n[ key ] || fallback || '';
		Object.keys( replacements || {} ).forEach( token => {
			value = String( value ).split( '{' + token + '}' ).join( replacements[ token ] );
		} );
		return value;
	}

	/**
	 * Show a toast notification.
	 *
	 * @param {string} message
	 * @param {string} type  'success' | 'error' | 'info'
	 */
	function toast( message, type = 'success' ) {
		const el = document.createElement( 'div' );
		el.className = `ecomai-toast ecomai-toast--${type}`;
		el.textContent = message;
		document.body.appendChild( el );
		// v2.8.16 — Sync dark-mode class so .ecomai-dark .ecomai-toast overrides
		// match. Mostly cosmetic for toasts (the variant rules already
		// carry explicit colors), but consistent with every other body-
		// mounted overlay in the plugin.
		if ( window.ecomaiSyncDarkMode ) window.ecomaiSyncDarkMode( el );
		setTimeout( () => el.classList.add( 'ecomai-toast--visible' ), 10 );
		setTimeout( () => {
			el.classList.remove( 'ecomai-toast--visible' );
			setTimeout( () => el.remove(), 300 );
		}, 3500 );
	}

	/**
	 * v2.8.16 — Sync dark-mode class onto a body-mounted overlay.
	 *
	 * The plugin's dark-mode toggle adds `.ecomai-dark` to `#ecomai-admin-wrapper`,
	 * NOT to <body>. Any overlay/modal appended directly to document.body
	 * therefore lives OUTSIDE the wrapper, so CSS rules scoped as
	 * `.ecomai-dark .ecomai-confirm-overlay` (or any descendant selector with
	 * `.ecomai-dark` as ancestor) never match — the modal stays in light
	 * mode even when the rest of the admin is dark.
	 *
	 * The fix: add `.ecomai-dark` directly to the overlay element when the
	 * wrapper has it. Then descendant selectors like
	 * `.ecomai-dark .ecomai-confirm-box` match because the box IS a descendant
	 * of the overlay.
	 *
	 * Used by ecomaiConfirm (global confirm modal) — every body-mounted overlay
	 * needs this sync to render correctly in dark mode.
	 *
	 * Idempotent: safe to call repeatedly. Toggling state away from dark
	 * also removes the class, so flipping the global toggle ON then OFF
	 * mid-modal (rare but possible) keeps the modal in sync.
	 *
	 * @param {HTMLElement} el  The overlay to sync.
	 */
	function ecomaiSyncDarkMode( el ) {
		if ( ! el ) return;
		const wrapper = document.getElementById( 'ecomai-admin-wrapper' );
		const isDark  = wrapper && wrapper.classList.contains( 'ecomai-dark' );
		el.classList.toggle( 'ecomai-dark', !! isDark );
	}
	window.ecomaiSyncDarkMode = ecomaiSyncDarkMode;

	/**
	 * AJAX helper.
	 *
	 * @param {Object} data   POST params (action, nonce, …)
	 * @returns {Promise}
	 */
	function ajax( data ) {
		const body = new FormData();
		Object.keys( data ).forEach( k => {
			if ( data[ k ] !== undefined && data[ k ] !== null ) {
				body.append( k, data[ k ] );
			}
		} );
		return fetch( ECOMAI_Admin.ajax_url, { method: 'POST', body } )
			.then( r => r.json() )
			.catch( err => ( { success: false, data: { message: 'Request failed: ' + err.message } } ) );
	}

	/* =========================================================
	   Global Confirmation Modal
	========================================================= */

	let _confirmResolve = null;

	/**
	 * Show a styled confirmation modal (replaces browser confirm()).
	 *
	 * @param {string}  title        Modal title.
	 * @param {string}  message      Body text.
	 * @param {string}  confirmLabel Button label (default "Confirm").
	 * @param {string}  type         'danger' | 'warning' | 'info' (default 'danger').
	 * @returns {Promise<boolean>}
	 */
	function ecomaiConfirm( title, message, confirmLabel, type ) {
		return new Promise( resolve => {
			_confirmResolve = resolve;

			// Create modal on first call.
			let overlay = document.getElementById( 'ecomai-global-confirm' );
			if ( ! overlay ) {
				overlay = document.createElement( 'div' );
				overlay.id = 'ecomai-global-confirm';
				overlay.className = 'ecomai-confirm-overlay';
				overlay.innerHTML =
					'<div class="ecomai-confirm-box">' +
						'<div class="ecomai-confirm-icon" id="ecomai-confirm-icon"></div>' +
						'<h3 class="ecomai-confirm-title" id="ecomai-confirm-title"></h3>' +
						'<p class="ecomai-confirm-message" id="ecomai-confirm-message"></p>' +
						'<div class="ecomai-confirm-actions">' +
							'<button class="ecomai-btn ecomai-btn-ghost" id="ecomai-confirm-cancel"></button>' +
							'<button class="ecomai-btn" id="ecomai-confirm-ok"></button>' +
						'</div>' +
					'</div>';
				document.body.appendChild( overlay );

				document.getElementById( 'ecomai-confirm-cancel' ).addEventListener( 'click', () => {
					overlay.style.display = 'none';
					if ( _confirmResolve ) { _confirmResolve( false ); _confirmResolve = null; }
				} );
				document.getElementById( 'ecomai-confirm-ok' ).addEventListener( 'click', () => {
					overlay.style.display = 'none';
					if ( _confirmResolve ) { _confirmResolve( true ); _confirmResolve = null; }
				} );
				overlay.addEventListener( 'click', e => {
					if ( e.target === overlay ) {
						overlay.style.display = 'none';
						if ( _confirmResolve ) { _confirmResolve( false ); _confirmResolve = null; }
					}
				} );
			}

			const t = type || 'danger';
			const icons = {
				danger:  '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
				warning: '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
				info:    '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>',
			};
			const btnColors = { danger: '#ef4444', warning: '#f59e0b', info: '#6366f1' };
			const bgColors  = { danger: '#fef2f2', warning: '#fffbeb', info: '#eef2ff' };

			document.getElementById( 'ecomai-confirm-icon' ).innerHTML = icons[ t ] || icons.danger;
			document.getElementById( 'ecomai-confirm-icon' ).style.background = bgColors[ t ] || bgColors.danger;
			document.getElementById( 'ecomai-confirm-title' ).textContent = title || ecomaiAdminText( 'confirm_confirm', 'Confirm' );
			document.getElementById( 'ecomai-confirm-message' ).textContent = message || '';
			document.getElementById( 'ecomai-confirm-cancel' ).textContent = ecomaiAdminText( 'confirm_cancel', 'Cancel' );
			const okBtn = document.getElementById( 'ecomai-confirm-ok' );
			okBtn.textContent = confirmLabel || ecomaiAdminText( 'confirm_confirm', 'Confirm' );
			okBtn.style.background = btnColors[ t ] || btnColors.danger;
			okBtn.style.borderColor = btnColors[ t ] || btnColors.danger;
			okBtn.style.color = '#fff';

			ecomaiSyncDarkMode( overlay );  // v2.8.16 — copy :is(.ecomai-dark, body.ecomai-admin-dark) from wrapper.
			overlay.style.display = 'flex';
		} );
	}

	// Expose globally so inline scripts in view files can use it.
	window.ecomaiConfirm = ecomaiConfirm;
	window.ecomaiShowToast = toast;

	/* =========================================================
	   Toggle Auto-Save Helper (v2.7.36)
	   Every admin enable/disable toggle uses the standard 44×24 pattern.
	   This helper wires up the change event to:
	     - Optimistically flip the visible Active/Inactive label
	     - POST to ecomai_save_settings with the option key + section
	     - Show a green "Saved!" toast on success
	     - Revert (checkbox + label) on failure
	   Usage in any screen script:
	     window.ecomaiToggleAutoSave('ecomai-toggle-id', 'ecomai_option_key', 'section_name');
	   The status label element is found via the convention:
	     class="<toggleId>-status-text" (replace dashes with the input ID).
	   Pre-condition: input must have `class="ecomai-auto-toggle"` so the
	   shared CSS in admin.css drives the slider color + circle slide.
	========================================================= */

	function ecomaiToggleAutoSave( toggleId, optionKey, section ) {
		const toggle = document.getElementById( toggleId );
		if ( ! toggle ) return;

		const statusEl = document.querySelector( '.' + toggleId + '-status-text' );

		// Green/red On/Off label shown next to the switch (translated through ECOMAI_Admin.t).
		const ACTIVE_HTML = '<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;">' + ecomaiT( 'On' ) + '</span>';
		const INACTIVE_HTML = '<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;">' + ecomaiT( 'Off' ) + '</span>';

		function applyLabel( on ) {
			if ( ! statusEl ) return;
			statusEl.innerHTML = on ? ACTIVE_HTML : INACTIVE_HTML;
		}

		toggle.addEventListener( 'change', function() {
			const newState = toggle.checked;
			toggle.disabled = true;
			applyLabel( newState );

			const body = new FormData();
			body.append( 'action', 'ecomai_save_settings' );
			body.append( 'nonce', ECOMAI_Admin.nonce );
			if ( section ) {
				body.append( '_section', section );
			}
			// Always send _single_setting=1 so the PHP handler saves this one switch only
			// and leaves every other checkbox as it is.
			body.append( '_single_setting', '1' );
			body.append( 'settings[' + optionKey + ']', newState ? '1' : '0' );

			fetch( ECOMAI_Admin.ajax_url, { method: 'POST', body: body } )
				.then( function( r ) { return r.json(); } )
				.then( function( res ) {
					toggle.disabled = false;
					if ( res && res.success ) {
						toast( ecomaiT( 'Saved!' ), 'success' );
					} else {
						// Revert on server-side failure.
						toggle.checked = ! newState;
						applyLabel( ! newState );
						toast( ( res && res.data && res.data.message ) || ecomaiT( 'Save failed.' ), 'error' );
					}
				} )
				.catch( function() {
					toggle.disabled = false;
					toggle.checked = ! newState;
					applyLabel( ! newState );
					toast( ecomaiT( 'Network error.' ), 'error' );
				} );
		} );
	}

	window.ecomaiToggleAutoSave = ecomaiToggleAutoSave;

	/* =========================================================
	   Sidebar Tab Navigation
	========================================================= */

	/* =========================================================
	   Toggle Switches
	========================================================= */

	/* =========================================================
	   Range Sliders — live value
	========================================================= */

	function initSliders() {
		document.querySelectorAll( '.ecomai-range' ).forEach( range => {
			// Support both data-display="element-id" and data-range-for="range-id" patterns.
			const displayId = range.dataset.display || range.dataset.rangeFor;
			const display   = displayId ? document.getElementById( displayId ) : null;
			if ( ! display ) return;
			display.textContent = range.value;
			range.addEventListener( 'input', () => { display.textContent = range.value; } );
		} );
	}

	/* =========================================================
	   API Key Reveal / Hide
	========================================================= */

	function setApiStatus( state, detail ) {
		const badge = document.getElementById( 'ecomai-api-live-status' );
		if ( ! badge ) return;
		// Remove all state classes then apply the new one.
		badge.classList.remove( 'connected', 'failed', 'checking' );
		const labels = { connected: ecomaiT( 'Connected' ), failed: ecomaiT( 'Error' ), checking: ecomaiT( 'Checking…' ), nokey: ecomaiT( 'No key yet' ) };
		badge.textContent = detail || labels[ state ] || '';
		badge.title       = detail || '';
		if ( state === 'connected' || state === 'failed' || state === 'checking' ) {
			badge.classList.add( state );
		}
	}

	/* =========================================================
	   Accordion Panels (Advanced Settings)
	========================================================= */

	/**
	 * Save collapse state to localStorage.
	 * @param {string} sectionId
	 * @param {boolean} isCollapsed
	 */
	function saveCollapseState( sectionId, isCollapsed ) {
		if ( ! sectionId ) return;
		try {
			const key = 'ecomai_collapse_state';
			const state = JSON.parse( localStorage.getItem( key ) || '{}' );
			state[ sectionId ] = isCollapsed;
			localStorage.setItem( key, JSON.stringify( state ) );
		} catch ( e ) { /* localStorage unavailable */ }
	}

	/**
	 * Restore collapse states from localStorage on page load.
	 */
	function restoreCollapseStates() {
		try {
			const state = JSON.parse( localStorage.getItem( 'ecomai_collapse_state' ) || '{}' );
			Object.keys( state ).forEach( id => {
				const card = document.getElementById( id );
				if ( ! card || ! card.classList.contains( 'ecomai-card--collapsible' ) ) return;
				if ( state[ id ] ) {
					card.classList.add( 'ecomai-collapsed' );
				} else {
					card.classList.remove( 'ecomai-collapsed' );
				}
			} );
		} catch ( e ) { /* localStorage unavailable */ }
	}

	function initAccordions() {
		document.querySelectorAll( '.ecomai-accordion-header' ).forEach( header => {
			const targetId = header.dataset.accordion;
			if ( ! targetId ) return;
			const body = document.getElementById( targetId );
			if ( ! body ) return;

			header.addEventListener( 'click', () => {
				const isOpen = body.classList.contains( 'open' );
				body.classList.toggle( 'open', ! isOpen );
				header.classList.toggle( 'open', ! isOpen );
			} );
		} );

		// Restore saved collapse states (overrides the HTML defaults).
		restoreCollapseStates();

		// Collapsible cards — click the card-header to toggle + persist.
		document.querySelectorAll( '.ecomai-card--collapsible > .ecomai-card-header' ).forEach( header => {
			header.addEventListener( 'click', ( e ) => {
				// Don't collapse when clicking links/buttons/inputs inside the header.
				if ( e.target.closest( 'a, button, input, select, textarea, .ecomai-toggle' ) ) return;
				const card = header.closest( '.ecomai-card--collapsible' );
				card.classList.toggle( 'ecomai-collapsed' );
				saveCollapseState( card.id, card.classList.contains( 'ecomai-collapsed' ) );
			} );
		} );
	}

	/* =========================================================
	   Save Settings (all forms)
	========================================================= */

	function initSaveForms() {
		document.querySelectorAll( '.ecomai-save-btn' ).forEach( btn => {
			btn.addEventListener( 'click', async e => {
				e.preventDefault();
				const form = btn.closest( 'form' ) || document.querySelector( `#${btn.dataset.form}` );
				if ( ! form ) return;

				btn.disabled    = true;
				btn.textContent = ecomaiT( 'Saving…' );

				const formData = new FormData( form );
				formData.append( 'action', 'ecomai_save_settings' );
				formData.append( 'nonce',  ECOMAI_Admin.nonce );

				// Send the form section so the PHP handler knows which checkboxes to reset.
				const section = form.dataset.section || '';
				if ( section ) {
					formData.append( '_section', section );
				}

				// If the API key input has a value, piggyback it onto the same save request
				// so the user doesn't have to click two separate save buttons.
				const keyInput = document.getElementById( 'ecomai-api-key-input' );
				const keyValue = keyInput ? keyInput.value.trim() : '';
				if ( keyValue ) {
					formData.append( 'api_key', keyValue );
				}

				const res = await fetch( ECOMAI_Admin.ajax_url, { method: 'POST', body: formData } ).then( r => r.json() ).catch( () => ( { success: false, data: {} } ) );

				btn.disabled    = false;
				btn.textContent = btn.dataset.label || ecomaiT( 'Save Settings' );

				if ( res.success ) {
					toast( res.data?.message || ecomaiT( 'Settings saved.' ), 'success' );
					refreshPreview();
					// If a key was submitted, show the stored indicator and clear the field.
					if ( keyValue ) {
						const indicator = document.getElementById( 'ecomai-key-stored-indicator' );
						if ( indicator ) indicator.classList.remove( 'ecomai-hidden' );
						if ( keyInput ) keyInput.value = '';
					}
					// Let page-specific UI react (e.g., refresh API Health card after provider change).
					document.dispatchEvent( new CustomEvent( 'ecomai:settings-saved', { detail: { section } } ) );
				} else {
					toast( res.data?.message || ecomaiT( 'Save failed.' ), 'error' );
				}
			} );
		} );
	}

	/* =========================================================
	   Document Upload (Knowledge Base)
	========================================================= */

	/**
	 * v2.8.21 — Clean a filename into a readable title default.
	 *   - Strip the extension (.pdf, .docx, .txt)
	 *   - Strip leading sort prefixes like "0-", "01-", "1_", "1 - "
	 *   - Replace remaining underscores/hyphens with spaces
	 *   - Collapse multi-spaces, trim
	 * Examples:
	 *   "0- Clients Sites.pdf"       → "Clients Sites"
	 *   "Guide_dutilisation.pdf"     → "Guide dutilisation"
	 *   "01_Onboarding_Doc.docx"     → "Onboarding Doc"
	 *   "Notes.txt"                  → "Notes"
	 * Defensive: empty / unsupported input falls through to the raw name.
	 */
	function cleanFileNameForTitle( name ) {
		if ( ! name || typeof name !== 'string' ) return '';
		var out = name;
		// Strip extension (last dot + chars).
		out = out.replace( /\.[^.]+$/, '' );
		// Strip leading sort prefix: digits + optional separator at the start.
		out = out.replace( /^\s*\d+\s*[-_.\s]\s*/, '' );
		// Replace underscores / hyphens with spaces.
		out = out.replace( /[_-]+/g, ' ' );
		// Collapse multi-spaces, trim.
		out = out.replace( /\s+/g, ' ' ).trim();
		return out || name;
	}

	async function reloadSnippets() {
		const res = await ajax( { action: 'ecomai_get_snippets', nonce: ECOMAI_Admin.nonce } );
		const tbody = document.getElementById( 'ecomai-snippets-tbody' );
		if ( ! tbody || ! res.success ) return;
		// Same columns and button classes as the PHP-rendered table.
		tbody.innerHTML = res.data.snippets.map( function( s ) {
			// Escape title + content text so untrusted snippet text can't
			// break out of the cell. Browsers handle the HTML inside the
			// data-* attributes via attribute escaping (the existing pattern
			// uses encodeURIComponent for `data-content`); we mirror that.
			var safeTitle   = ( s.title || '' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
			var safeContent = ( s.content || '' ).substring( 0, 80 ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );

			// v2.8.21 — data-source-chars carries the FULL char count of the
			// snippet content for the Sources list rebuild to read.
			var srcChars = ( s.content || '' ).length;
			// v2.8.26 (H3) — Detect __REPLACE_ME_*__ placeholders so the
			// JS-rebuilt rows surface the same warning badge as the PHP
			// initial render. Mirror of ECOMAI_KB_Templates::content_has_placeholder()
			// (single source of truth via the same regex).
			var hasPlaceholder = /__REPLACE_ME(_[A-Z0-9_]+)?__/.test( s.content || '' );
			var placeholderBadge = hasPlaceholder
				? '<span class="ecomai-kb-placeholder-warn" title="' + escapeHtml( ecomaiT( 'This snippet contains __REPLACE_ME_*__ placeholders. Edit it to fill in your store-specific values — placeholder-bearing snippets are skipped at runtime so customers never see literal placeholder text.' ) ).replace( /"/g, '&quot;' ) + '" style="display:inline-flex;align-items:center;gap:4px;margin-left:6px;padding:2px 7px;border-radius:999px;font-size:10px;font-weight:600;background:#fef3c7;color:#92400e;white-space:nowrap;">⚠ ' + escapeHtml( ecomaiT( 'Needs customization' ) ) + '</span>'
				: '';
			var tplId = s.template_id || '';
			return '<tr data-id="' + s.id + '" data-title="' + ( s.title || '' ).replace( /"/g, '&quot;' ) + '" data-content="' + encodeURIComponent( s.content || '' ) + '" data-weight="' + s.weight + '" data-template-id="' + tplId + '" data-has-placeholder="' + ( hasPlaceholder ? '1' : '0' ) + '" data-source-chars="' + srcChars + '">'
				+ '<td><strong>' + safeTitle + '</strong>' + placeholderBadge + '</td>'
				+ '<td class="ecomai-text-muted">' + safeContent + '…</td>'
				+ '<td><span class="ecomai-badge">' + s.weight + '/10</span></td>'
				+ '<td style="white-space:nowrap;">'
					+ '<button class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-edit-snippet" data-id="' + s.id + '">' + escapeHtml( ecomaiT( 'Edit' ) ) + '</button> '
					+ '<button class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-delete-snippet" data-id="' + s.id + '">' + escapeHtml( ecomaiT( 'Delete' ) ) + '</button>'
				+ '</td>'
				+ '</tr>';
		} ).join( '' );
	}

	// v2.8.26 (H3) — Expose reloadSnippets so the KB Templates install/
	// restore IIFE in admin/views/knowledge-base.php can refresh the
	// snippet table after a bulk install. Avoids duplicating the row-
	// rendering logic in two places. Same exposure pattern as window
	// .ecomaiShowToast / window.ecomaiConfirm / window.ecomaiSyncDarkMode.
	window.ecomaiKbReloadSnippets = reloadSnippets;

	// Filename cleanup helper, shared by every upload zone.

	/**
	 * refreshPreview — legacy entry point still called after save.
	 * Re-syncs the in-page preview from current form values.
	 *
	 * v2.7.2 — Removed `designInitialState = captureDesignFormState()` line.
	 * Pre-v2.7.2 the Revert snapshot was re-captured after every save (including
	 * v2.7.0 auto-save). With auto-save firing on every input change, the
	 * snapshot was always "current state", making Revert a no-op after the
	 * first change. Now the snapshot is taken ONCE at page load (in
	 * `initDesignPreview`) and never re-captured. Revert always means
	 * "undo everything I've done since opening this page" — predictable.
	 * After Revert fires, auto-save persists the reverted state to the
	 * server, so Revert IS effective; the snapshot just doesn't move.
	 */
	function refreshPreview() {
		updateLivePreview();
		updateContrastBadges();
	}

	/**
	 * Read every form input and update the fake widget preview + CSS vars.
	 */
	function updateLivePreview() {
		const fake = document.getElementById( 'ecomai-fake-widget' );
		if ( ! fake ) return;

		const get = ( sel ) => {
			const el = document.querySelector( sel );
			return el ? el.value : '';
		};

		const primary   = get( '#ecomai-primary-color' )   || '#6366f1';
		const secondary = get( '#ecomai-secondary-color' ) || '#8b5cf6';
		const bg        = get( '#ecomai-bg-color' )        || '#ffffff';
		const text      = get( '#ecomai-text-color' )      || '#1f2937';
		const font      = get( '[name="settings[ecomai_font_family]"]' ) || ecomaiT( 'Inter' );
		const width     = get( '[name="settings[ecomai_widget_width]"]' )  || 380;
		const height    = get( '[name="settings[ecomai_widget_height]"]' ) || 520;
		const bubble    = 56;
		const radius    = ( document.querySelector( '[name="settings[ecomai_border_radius]"]:checked' ) || {} ).value || 'rounded';
		const position  = ( document.querySelector( '[name="settings[ecomai_widget_position]"]:checked' ) || {} ).value || 'bottom-right';
		const theme     = get( '#ecomai-theme-value' ) || 'light';
		const initials  = get( '#ecomai-avatar-initials-input' ) || 'AI';
		const avatarUrl = get( '#ecomai-avatar-url-input' ) || '';
		const avatarTy  = ( document.querySelector( '[name="settings[ecomai_avatar_type]"]:checked' ) || {} ).value || 'initials';
		const poweredTx = get( '[name="settings[ecomai_powered_by_text]"]' ) || '';
		const poweredOn = !! document.querySelector( '[name="settings[ecomai_powered_by_show]"]:checked' );

		// Theme presets — light/dark/auto override the custom colors in the preview
		// so users see what each base theme actually looks like.
		let effectivePrimary = primary, effectiveSecondary = secondary, effectiveBg = bg, effectiveText = text;
		if ( theme === 'dark' ) {
			effectiveBg = '#111827'; effectiveText = '#f3f4f6';
		} else if ( theme === 'light' ) {
			effectiveBg = '#ffffff'; effectiveText = '#1f2937';
		}
		// 'auto' and 'custom' use the user-picked values as-is.

		// Scale widget/bubble size proportionally for the preview frame.
		// The preview area is ~380px wide desktop / ~260px mobile — clamp so it fits.
		const clamp = ( v, min, max ) => Math.max( min, Math.min( max, v ) );
		const previewWidth  = clamp( parseInt( width, 10 ) * 0.8, 220, 320 );
		const previewHeight = clamp( parseInt( height, 10 ) * 0.8, 300, 440 );
		const previewBubble = clamp( parseInt( bubble, 10 ), 36, 60 );

		// Apply CSS custom properties to the fake widget root.
		fake.style.setProperty( '--fw-primary',     effectivePrimary );
		fake.style.setProperty( '--fw-secondary',   effectiveSecondary );
		fake.style.setProperty( '--fw-bg',          effectiveBg );
		fake.style.setProperty( '--fw-text',        effectiveText );
		fake.style.setProperty( '--fw-font',        `'${font}', system-ui, sans-serif` );
		fake.style.setProperty( '--fw-width',       previewWidth + 'px' );
		fake.style.setProperty( '--fw-height',      previewHeight + 'px' );
		fake.style.setProperty( '--fw-bubble-size', previewBubble + 'px' );

		// Position and shape via data attributes so CSS can key off them.
		fake.dataset.position = position;
		fake.dataset.radius   = radius;

		// Update avatar.
		const avatarEl = document.getElementById( 'ecomai-fw-avatar' );
		if ( avatarEl ) {
			if ( avatarTy === 'image' && avatarUrl ) {
				avatarEl.textContent = '';
				avatarEl.style.backgroundImage = `url("${avatarUrl}")`;
			} else {
				avatarEl.textContent = initials || 'AI';
				avatarEl.style.backgroundImage = '';
			}
		}

		// Update powered-by footer.
		// v2.8.45 — Use innerHTML (NOT textContent) so admin-saved or
		// live-typed HTML links (e.g. `<a href="...">Powered by Brand</a>`)
		// render as actual clickable links in the preview, matching what
		// the live chat widget does. Server-side wp_kses runs at save time
		// (ECOMAI_Admin_Settings_Actions::ajax_save_settings) using the shared allowlist
		// (`ECOMAI_Chat_Widget::footer_html_allowlist()`), so the persisted
		// value is sanitized HTML. The live-typing case briefly renders
		// admin-typed raw input — only self-XSS surface (admin on their
		// own admin page), no third-party attack vector since this is
		// behind manage_options.
		const poweredEl = document.getElementById( 'ecomai-fw-powered' );
		if ( poweredOn && poweredTx ) {
			if ( poweredEl ) {
				poweredEl.innerHTML = poweredTx;
				poweredEl.style.display = '';
			} else {
				// Re-insert if it was removed.
				const panel = fake.querySelector( '.ecomai-fw-panel' );
				if ( panel ) {
					const el = document.createElement( 'div' );
					el.className = 'ecomai-fw-powered-by';
					el.id = 'ecomai-fw-powered';
					el.innerHTML = poweredTx;
					panel.appendChild( el );
				}
			}
		} else if ( poweredEl ) {
			poweredEl.style.display = 'none';
		}

		// AI notice line (EU AI Act, Article 50): empty text means the default sentence.
		const aiNoticeEl = document.getElementById( 'ecomai-fw-ai-notice' );
		if ( aiNoticeEl ) {
			const aiNoticeIn = document.getElementById( 'ecomai-design-ai-notice-text' );
			const aiNoticeOn = !! document.querySelector( '[name="settings[ecomai_ai_notice_show]"]:checked' );
			const aiNoticeTx = aiNoticeIn ? ( aiNoticeIn.value.trim() || aiNoticeIn.dataset.default || '' ) : aiNoticeEl.textContent;
			aiNoticeEl.textContent = aiNoticeTx;
			aiNoticeEl.style.display = aiNoticeOn && aiNoticeTx ? '' : 'none';
		}

		// Show/hide the colors-only-when-custom note.
		const note = document.getElementById( 'ecomai-theme-color-note' );
		if ( note ) note.style.display = ( theme === 'custom' ) ? 'none' : '';
	}

	/**
	 * Calculate WCAG contrast ratio between two hex colors.
	 * Returns the numeric ratio (1.0 to 21.0).
	 */
	function wcagContrast( hexA, hexB ) {
		const parse = ( hex ) => {
			const h = ( hex || '' ).replace( '#', '' );
			if ( h.length !== 6 ) return null;
			return [ 0, 2, 4 ].map( i => parseInt( h.substr( i, 2 ), 16 ) );
		};
		const rel = ( rgb ) => {
			const [ r, g, b ] = rgb.map( c => {
				const s = c / 255;
				return s <= 0.03928 ? s / 12.92 : Math.pow( ( s + 0.055 ) / 1.055, 2.4 );
			} );
			return 0.2126 * r + 0.7152 * g + 0.0722 * b;
		};

		const a = parse( hexA );
		const b = parse( hexB );
		if ( ! a || ! b ) return 1;

		const la = rel( a );
		const lb = rel( b );
		const light = Math.max( la, lb );
		const dark  = Math.min( la, lb );
		return ( light + 0.05 ) / ( dark + 0.05 );
	}

	/**
	 * The text color the chat writes ON a brand color: white while white stays readable (3:1),
	 * a near-black on a light color. Same rule as ECOMAI_Chat_Widget::text_on_color().
	 */
	function inkOnColor( hex ) {
		return wcagContrast( '#ffffff', hex ) >= 3 ? '#ffffff' : '#0f172a';
	}

	/**
	 * Update all contrast badges on the page based on current color values.
	 * Each badge has data-fg and either data-bg or data-ink="auto" (the color
	 * carries text: it is measured against the ink the chat really writes on it).
	 */
	function updateContrastBadges() {
		document.querySelectorAll( '.ecomai-contrast-badge' ).forEach( badge => {
			const fgInput = document.getElementById( badge.dataset.fg );
			const fg = fgInput ? fgInput.value : '';
			let bg;
			// On a brand color the chat writes large text and icons as well as small text: 3:1 is
			// the WCAG floor for those, and is shown as a grade of its own, between AA and a fail.
			const onBrand = badge.dataset.ink === 'auto';
			if ( onBrand ) {
				bg = inkOnColor( fg );
			} else if ( badge.dataset.bg ) {
				const bgInput = document.getElementById( badge.dataset.bg );
				bg = bgInput ? bgInput.value : '';
			} else {
				bg = '#ffffff';
			}
			const ratio = wcagContrast( fg, bg );
			// Rounded down, so a ratio just under a threshold (4.46) never reads as the threshold (4.5) while failing.
			const r = ( Math.floor( ratio * 10 ) / 10 ).toFixed( 1 );

			badge.classList.remove( 'pass-aaa', 'pass-aa', 'pass-large', 'fail' );
			if ( ratio >= 7 ) {
				badge.classList.add( 'pass-aaa' );
				badge.textContent = `AAA ${r}:1`;
			} else if ( ratio >= 4.5 ) {
				badge.classList.add( 'pass-aa' );
				badge.textContent = `AA ${r}:1`;
			} else if ( onBrand && ratio >= 3 ) {
				badge.classList.add( 'pass-large' );
				badge.textContent = `${ecomaiT( 'AA large' )} ${r}:1`;
			} else {
				badge.classList.add( 'fail' );
				badge.textContent = `✗ ${r}:1`;
			}
		} );
	}

	function escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	/* =========================================================
	   Takeover Functionality - Global Function
	========================================================= */

	window.ecomaiTakeoverConversation = function( btn ) {
		ecomaiDebugLog( '>>> ecomaiTakeoverConversation called! btn:', btn );
		const convId = btn.getAttribute( 'data-id' );
		const sessionId = btn.getAttribute( 'data-session' );
		const custEmail = btn.getAttribute( 'data-email' );
		const custName = btn.getAttribute( 'data-name' );
		const custPhone = btn.getAttribute( 'data-phone' ) || '';

		ecomaiDebugLog( 'Taking over conversation:', { convId, sessionId, custEmail, custName } );

		// Create agent session and open modal
		ecomaiDebugLog( 'Calling ajax to create agent session...' );
		ajax( {
			action: 'ecomai_take_over_conversation',
			nonce: ECOMAI_Admin.nonce,
			conversation_id: convId
		} ).then( res => {
			ecomaiDebugLog( 'Agent session response:', res );
			if ( res.success ) {
				const agentName = res.data?.agent_name || '';
				ecomaiDebugLog( 'Success! Opening modal with:', { convId, sessionId, custEmail, custName, agentName } );
				ecomaiOpenTakeoverModal( convId, sessionId, custEmail, custName, custPhone, agentName );
				toast( ecomaiAdminText( 'take_session_opened', 'Agent session created - Chat opened' ), 'success' );
				// Immediately refresh the conversations table to show updated status.
				if ( typeof updateConversationsTableDynamically === 'function' ) {
					updateConversationsTableDynamically();
				}
			} else {
				console.error( 'Session creation failed:', res.data?.message );
				toast( res.data?.message || ecomaiAdminText( 'take_failed_session', 'Failed to create session' ), 'error' );
			}
		} ).catch( err => {
			console.error( 'AJAX Error:', err );
			toast( ecomaiAdminText( 'take_error_prefix', 'Error:' ) + ' ' + err.message, 'error' );
		} );
	};

	/* =========================================================
	   Escalation Sound Notification
	========================================================= */

	// Lazy-init AudioContext shared across all chime calls. A single context
	// is cheaper than spinning a new one per beep and keeps the user's
	// browser-autoplay-resume state intact between firings.
	let _ecomaiChimeCtx = null;

	// Shared mute gate — every admin chime (escalation bell, new-message
	// ping, agent dashboard chime) routes through this. Persisted in
	// sessionStorage so a tab refresh keeps the agent's choice but new
	// tabs / sessions start unmuted (chimes are the primary audio signal).
	// Exposed on `window` so the scripts of a screen can call it without
	// re-implementing.
	window.ecomaiAdminChimeMuted = function() {
		try { return sessionStorage.getItem( 'ecomai_admin_chime_muted' ) === '1'; } catch ( e ) { return false; }
	};
	window.ecomaiAdminSetChimeMuted = function( v ) {
		try { sessionStorage.setItem( 'ecomai_admin_chime_muted', v ? '1' : '0' ); } catch ( e ) {}
		// Notify any bell buttons mounted on the current page so they
		// re-render their pressed state. The handler swaps 🔔/🔕 and
		// updates aria-pressed + title.
		document.querySelectorAll( '.ecomai-admin-chime-mute' ).forEach( function( btn ) {
			btn.setAttribute( 'aria-pressed', v ? 'true' : 'false' );
			btn.textContent = v ? '🔕' : '🔔';
			btn.title = v
				? ( btn.dataset.titleMuted   || ecomaiT( 'Sound muted — click to unmute' ) )
				: ( btn.dataset.titleUnmuted || ecomaiT( 'Sound on — click to mute' ) );
		} );
	};

	// Click delegation: any element carrying `.ecomai-admin-chime-mute` flips
	// the gate. Pages just have to drop the button into their markup; no
	// per-page wiring needed. Idempotent — runs once at module init.
	document.addEventListener( 'click', function( e ) {
		var btn = e.target.closest && e.target.closest( '.ecomai-admin-chime-mute' );
		if ( ! btn ) return;
		e.preventDefault();
		var wasMuted = window.ecomaiAdminChimeMuted();
		window.ecomaiAdminSetChimeMuted( ! wasMuted );
		// v2.6.45 — when unmuting (was muted, now ON), play one immediate
		// confirmation chime so the agent hears the sound is alive and
		// confirms the AudioContext got resumed by this gesture. Also
		// covers the case where the user clicks the bell BEFORE any
		// chime has fired — they get instant feedback that audio works.
		if ( wasMuted && typeof window.playEscalationSound === 'function' ) {
			window.playEscalationSound();
		}
	} );

	// Sync any bell buttons rendered on the page (after dynamic AJAX
	// rebuilds, etc.). Pages call this themselves; admin.js exposes it.
	window.ecomaiSyncChimeMuteButtons = function() {
		var muted = window.ecomaiAdminChimeMuted();
		document.querySelectorAll( '.ecomai-admin-chime-mute' ).forEach( function( btn ) {
			btn.setAttribute( 'aria-pressed', muted ? 'true' : 'false' );
			btn.textContent = muted ? '🔕' : '🔔';
			btn.title = muted
				? ( btn.dataset.titleMuted   || ecomaiT( 'Sound muted — click to unmute' ) )
				: ( btn.dataset.titleUnmuted || ecomaiT( 'Sound on — click to mute' ) );
		} );
	};

	function playEscalationSound() {
		// One chime for the whole admin: a single sine-wave tone at 660 Hz (E5),
		// ~140 ms with a 10 ms attack and exponential decay, gain 0.06. Present
		// but never loud.
		// The shared mute flag lets the bell button of the Conversations page
		// silence all admin chimes (escalation bell + new-message ping) in one click.
		if ( window.ecomaiAdminChimeMuted && window.ecomaiAdminChimeMuted() ) return;
		try {
			const Ctx = window.AudioContext || window.webkitAudioContext;
			if ( ! Ctx ) return;
			if ( ! _ecomaiChimeCtx ) _ecomaiChimeCtx = new Ctx();
			if ( _ecomaiChimeCtx.state === 'suspended' ) {
				_ecomaiChimeCtx.resume().catch( () => {} );
			}
			const ctx  = _ecomaiChimeCtx;
			const now  = ctx.currentTime;
			const osc  = ctx.createOscillator();
			const gain = ctx.createGain();
			osc.type            = 'sine';
			osc.frequency.value = 660;
			gain.gain.setValueAtTime( 0.0001, now );
			gain.gain.exponentialRampToValueAtTime( 0.06, now + 0.01 );
			gain.gain.exponentialRampToValueAtTime( 0.0001, now + 0.14 );
			osc.connect( gain );
			gain.connect( ctx.destination );
			osc.start( now );
			osc.stop( now + 0.16 );
		} catch ( e ) { /* silent — never let audio break the admin */ }
	}

	// v2.6.44 — expose to window so the takeover modal's poll loop
	// (loadTakeoverMessages) can fire the same chime when a customer
	// message arrives while the agent is chatting. Keeps every admin
	// chime on the same single source of truth — same tone, same gate.
	window.playEscalationSound = playEscalationSound;

	function startEscalationSoundLoop( convId ) {
		// Play sound immediately
		playEscalationSound();

		// Then loop every 5 seconds until stopped, the same rhythm as the
		// WordPress dashboard widget.
		const loopId = setInterval( () => {
			playEscalationSound();
		}, 5000 );

		// Store the loop ID so we can stop it later
		escalationSoundLoops.set( convId, loopId );
	}

	/* =========================================================
	   Takeover Modal
	========================================================= */

	window.ecomaiOpenTakeoverModal = function( convId, sessionId, custEmail, custName, custPhone, agentName ) {
		ecomaiDebugLog( 'openTakeoverModal called with:', { convId, sessionId, custEmail, custName, custPhone, agentName } );
		custPhone = custPhone || '';
		agentName = agentName || '';
		// Create modal HTML
		const modal = document.createElement( 'div' );
		modal.className = 'ecomai-takeover-modal ecomai-modal-overlay';
		modal.id = `ecomai-takeover-modal-${convId}`;
		modal.innerHTML = `
			<div class="ecomai-modal ecomai-modal--with-canned">
				<div class="ecomai-modal-header">
					<div class="ecomai-modal-header-left">
						<div>
							<h2>${ecomaiEscapeHtml( custName || '' )} <span class="ecomai-presence-badge" id="ecomai-presence-${convId}" data-presence="offline">●</span></h2>
							<p>${ecomaiEscapeHtml( custEmail || '' )} <span class="ecomai-presence-label" id="ecomai-presence-label-${convId}">${ecomaiEscapeHtml( ecomaiAdminText( 'take_offline', 'Offline' ) )}</span></p>
						</div>
						<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-takeover-block" data-id="${convId}" title="${ecomaiEscapeAttr( ecomaiAdminText( 'take_block_user', 'Block User' ) )}">🚫 ${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_user', 'Block User' ) )}</button>
					</div>
					<div class="ecomai-modal-header-right">
						<button
							type="button"
							class="ecomai-admin-chime-mute"
							aria-pressed="false"
							title="${ecomaiEscapeAttr( ecomaiAdminText( 'take_sound_on_title', 'Notification sound on — click to mute' ) )}"
							aria-label="${ecomaiEscapeAttr( ecomaiAdminText( 'take_toggle_sound', 'Toggle notification sound' ) )}">🔔</button>
						<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-modal-close" aria-label="${ecomaiEscapeAttr( ecomaiAdminText( 'modal_close', 'Close' ) )}">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
								<line x1="18" y1="6" x2="6" y2="18"></line>
								<line x1="6" y1="6" x2="18" y2="18"></line>
							</svg>
						</button>
					</div>
				</div>
				<div class="ecomai-takeover-order-banner ecomai-hidden" id="ecomai-takeover-orders-${convId}"></div>
				<div class="ecomai-modal-content ecomai-modal-content--flex">
					<div class="ecomai-messages-area" id="ecomai-takeover-messages-${convId}">
						<div class="ecomai-loading-modal">${ecomaiEscapeHtml( ecomaiAdminText( 'take_loading_conversation', 'Loading conversation...' ) )}</div>
					</div>
					<div class="ecomai-canned-panel" id="ecomai-canned-panel-${convId}">
						<div class="ecomai-canned-header">
							<h3>${ecomaiEscapeHtml( ecomaiAdminText( 'take_quick_responses', 'Quick Responses' ) )}</h3>
							<input type="text" class="ecomai-canned-search" id="ecomai-canned-search-${convId}" placeholder="${ecomaiEscapeAttr( ecomaiAdminText( 'take_search', 'Search...' ) )}">
						</div>
						<div class="ecomai-canned-list" id="ecomai-canned-list-${convId}">
							<div class="ecomai-loading">${ecomaiEscapeHtml( ecomaiAdminText( 'take_loading_responses', 'Loading responses...' ) )}</div>
						</div>
					</div>
				</div>
				<div class="ecomai-modal-input-area">
					<textarea class="ecomai-input ecomai-input-textarea" id="ecomai-takeover-input-${convId}" placeholder="${ecomaiEscapeAttr( ecomaiAdminText( 'take_type_message', 'Type your message...' ) )}"></textarea>
					<div class="ecomai-modal-actions">
						<button type="button" class="ecomai-btn ecomai-btn-sm ecomai-btn-ghost ecomai-takeover-close-conv" data-id="${convId}">${ecomaiEscapeHtml( ecomaiAdminText( 'take_close', 'Close conversation' ) )}</button>
						<button type="button" class="ecomai-btn ecomai-btn-sm ecomai-btn-secondary ecomai-takeover-handback" data-id="${convId}">${ecomaiEscapeHtml( ecomaiAdminText( 'take_hand_back', 'Hand Back to Bot' ) )}</button>
						<button type="button" class="ecomai-btn ecomai-btn-sm ecomai-btn-primary ecomai-takeover-send" data-id="${convId}">${ecomaiEscapeHtml( ecomaiAdminText( 'take_send', 'Send' ) )}</button>
					</div>
				</div>
			</div>
		`;

		document.body.appendChild( modal );

		// Mark that this modal has an active agent session that should be handed back on close
		modal.dataset.hasAgentSession = '1';

		// Store customer and agent data on modal for canned response variable replacement.
		modal.dataset.custName  = custName || '';
		modal.dataset.custEmail = custEmail || '';
		modal.dataset.custPhone = custPhone || '';
		modal.dataset.agentName = agentName || '';

		// Add event listeners
		modal.querySelector( '.ecomai-modal-close' ).addEventListener( 'click', () => window.ecomaiCloseModal( convId ) );
		modal.querySelector( '.ecomai-takeover-send' ).addEventListener( 'click', () => window.ecomaiSendTakeoverMessage( convId ) );
		modal.querySelector( '.ecomai-takeover-handback' ).addEventListener( 'click', () => window.ecomaiHandBackToBot( convId ) );
		modal.querySelector( '.ecomai-takeover-close-conv' ).addEventListener( 'click', () => window.ecomaiCloseConversation( convId ) );
		modal.querySelector( '.ecomai-takeover-block' ).addEventListener( 'click', () => window.ecomaiBlockUser( convId ) );

		// v2.6.44 — sync the bell icon's visual state to the shared mute
		// gate. Click delegation (in admin.js DOMContentLoaded) already
		// catches `.ecomai-admin-chime-mute` clicks page-wide, so the bell
		// flips every other admin chime in lockstep — no per-modal
		// listener needed. We only need to paint the initial icon to
		// match the persisted sessionStorage state when the modal opens.
		if ( typeof window.ecomaiSyncChimeMuteButtons === 'function' ) {
			window.ecomaiSyncChimeMuteButtons();
		}

		// v2.6.45 — eagerly create + resume the AudioContext on modal
		// open. The takeover click that opens this modal is a confirmed
		// user gesture, so the browser's autoplay policy lets us resume
		// a suspended AudioContext here. Pre-v2.6.45 the context was
		// only created lazily inside playEscalationSound(), which calls
		// .resume() asynchronously — the chime would then fire BEFORE
		// the resume promise settled, producing silence the first time
		// (and sometimes consistently if the tab had been backgrounded).
		// Eager resume here means by the time any chime fires later
		// (new escalation in another tab / new customer message in this
		// modal), the context is already running. Wrapped in try/catch
		// because Safari's webkitAudioContext can throw on construction
		// in private mode — silent fallback is correct, audio is
		// optional UX, never a hard failure.
		try {
			const Ctx = window.AudioContext || window.webkitAudioContext;
			if ( Ctx ) {
				if ( ! _ecomaiChimeCtx ) {
					_ecomaiChimeCtx = new Ctx();
				}
				if ( _ecomaiChimeCtx.state === 'suspended' ) {
					_ecomaiChimeCtx.resume().catch( () => {} );
				}
			}
		} catch ( e ) { /* silent — audio is optional */ }

		// Track agent typing in textarea
		const agentInput = modal.querySelector( `.ecomai-input-textarea[id="ecomai-takeover-input-${convId}"]` );
		if ( agentInput ) {
			let agentTypingTimeout = null;
			let agentIsTyping = false;

			agentInput.addEventListener( 'input', () => {
				// Mark as typing
				if ( ! agentIsTyping && agentInput.value.trim() !== '' ) {
					agentIsTyping = true;
					ecomaiDebugLog( '[ECOMAI Admin] Agent started typing' );
					updateAgentTypingStatus( convId, true );
				}

				// Clear existing timeout
				if ( agentTypingTimeout ) {
					clearTimeout( agentTypingTimeout );
				}

				// Set new timeout to mark as not typing after 1.5 seconds of inactivity
				agentTypingTimeout = setTimeout( () => {
					if ( agentInput.value.trim() === '' ) {
						agentIsTyping = false;
						ecomaiDebugLog( '[ECOMAI Admin] Agent stopped typing' );
						updateAgentTypingStatus( convId, false );
					}
				}, 1500 );
			} );

			// Mark as not typing when input is cleared or blurred
			agentInput.addEventListener( 'blur', () => {
				if ( agentIsTyping && agentInput.value.trim() === '' ) {
					agentIsTyping = false;
					ecomaiDebugLog( '[ECOMAI Admin] Agent cleared input' );
					updateAgentTypingStatus( convId, false );
				}
			} );
		}

		// Close on overlay click
		modal.addEventListener( 'click', e => {
			if ( e.target === modal ) window.ecomaiCloseModal( convId );
		} );

		// Load initial messages - reset timestamp to load all messages (fresh or resumed)
		window[`ecomai_last_ts_${convId}`] = 0;
		window[`ecomai_loaded_${convId}`] = false;
		loadTakeoverMessages( convId, sessionId );

		// Load deterministic order banner (SQL-based, no LLM).
		( async function() {
			const bannerEl = document.getElementById( `ecomai-takeover-orders-${convId}` );
			if ( ! bannerEl ) return;
			try {
				const res = await ajax( {
					action: 'ecomai_get_session_orders',
					nonce: ECOMAI_Admin.nonce,
					session_id: sessionId,
				} );
				if ( res.success && res.data && Array.isArray( res.data.orders ) && res.data.orders.length > 0 ) {
					const orders = res.data.orders;
					const iconFor = ( s ) => {
						switch ( s ) {
							case 'completed':  return '✅';
							case 'processing': return '🟢';
							case 'on-hold':    return '⏸️';
							case 'pending':    return '⏳';
							case 'cancelled':  return '❌';
							case 'refunded':   return '↩️';
							case 'failed':     return '⚠️';
							default:           return '🧾';
						}
					};
					const esc = ( s ) => String( s ).replace( /[&<>"']/g, ( c ) => ( { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c] ) );
					const items = orders.map( ( o ) => {
						return `<li class="ecomai-order-banner-item ecomai-order-status--${ esc( o.status ) }">
							<span class="ecomai-order-banner-icon">${ iconFor( o.status ) }</span>
							<a class="ecomai-order-banner-link" href="${ esc( o.edit_url ) }" target="_blank" rel="noopener noreferrer">Order #${ esc( o.number ) } — ${ esc( o.status_label ) } — ${ esc( o.total_formatted ) } — ${ esc( o.date_created ) }</a>
						</li>`;
					} ).join( '' );
					bannerEl.innerHTML = `
						<div class="ecomai-order-banner">
							<div class="ecomai-order-banner-title">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3l8-8"></path><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9"></path></svg>
								${ orders.length === 1 ? '1 order attributed to this conversation' : `${ orders.length } orders attributed to this conversation` }
							</div>
							<ul class="ecomai-order-banner-list">${ items }</ul>
						</div>`;
					bannerEl.classList.remove( 'ecomai-hidden' );
				}
			} catch ( err ) {
				console.warn( '[ECOMAI] Takeover order banner load failed:', err );
			}
		} )();

		// Load canned responses
		loadCannedResponses( convId );

		// Setup auto-scroll pause: disable auto-scroll while user is scrolling
		const messagesArea = document.getElementById( `ecomai-takeover-messages-${convId}` );
		if ( messagesArea ) {
			let scrollTimeoutId;

			messagesArea.addEventListener( 'scroll', () => {
				// Pause auto-scroll while user is actively scrolling
				window[`ecomai_scrolling_timeout_${convId}`] = true;

				// Clear previous timeout
				clearTimeout( scrollTimeoutId );

				// Re-enable auto-scroll 1 second after user stops scrolling
				scrollTimeoutId = setTimeout( () => {
					window[`ecomai_scrolling_timeout_${convId}`] = false;
					ecomaiDebugLog( '[ECOMAI Admin] User stopped scrolling - auto-scroll re-enabled' );
				}, 1000 );
			} );
		}

		// Create agent session and start polling
		createAgentSession( convId, sessionId );

		// Read receipts (v2.6.11): the moment an agent opens the takeover
		// modal, every customer message in the thread should flip from ✓
		// (delivered) to ✓✓ (read) on the customer's side. Stamp once
		// immediately, then heartbeat every 15s so messages the customer
		// sends mid-takeover also flip while the agent is reading. The
		// 15s cadence is intentionally gentler than the 2s message poll —
		// the watermark is a low-frequency truth, not a per-message event.
		const stampRead = () => {
			const modalEl = document.getElementById( `ecomai-takeover-modal-${convId}` );
			if ( ! modalEl ) return;
			ajax( {
				action: 'ecomai_mark_conversation_read',
				nonce: ECOMAI_Admin.nonce,
				conversation_id: convId
			} ).catch( () => { /* silent — read receipts are best-effort */ } );
		};
		stampRead();
		const readHeartbeat = setInterval( stampRead, 15000 );

		// Poll for updates every 2 seconds
		const pollInterval = setInterval( () => {
			const modalEl = document.getElementById( `ecomai-takeover-modal-${convId}` );
			if ( ! modalEl ) {
				clearInterval( pollInterval );
				return;
			}
			loadTakeoverMessages( convId, sessionId );
		}, 2000 );

		// Store intervals on modal for cleanup
		modal.dataset.pollInterval = pollInterval;
		modal.dataset.readHeartbeatInterval = readHeartbeat;
	}

	window.ecomaiCloseModal = function( convId ) {
		const modal = document.getElementById( `ecomai-takeover-modal-${convId}` );
		if ( ! modal ) return;

		// Prevent double-closing
		if ( modal.dataset.closing === '1' ) return;
		modal.dataset.closing = '1';

		// Reset agent typing when closing modal
		updateAgentTypingStatus( convId, false );

		clearInterval( parseInt( modal.dataset.pollInterval ) );
		// Read receipts (v2.6.11): clear the read-watermark heartbeat too
		// so closed modals don't keep stamping reads in the background.
		if ( modal.dataset.readHeartbeatInterval ) {
			clearInterval( parseInt( modal.dataset.readHeartbeatInterval ) );
		}

		// X icon just closes the modal, doesn't end the session
		// Conversation status stays "with_agent" so agent can reopen it later
		ecomaiDebugLog( '[ECOMAI] Modal closed, conversation session remains active' );
		modal.remove();
	};

	async function createAgentSession( convId, sessionId ) {
		const res = await ajax( {
			action: 'ecomai_take_over_conversation',
			nonce: ECOMAI_Admin.nonce,
			conversation_id: convId
		} );

		if ( ! res.success ) {
			toast( res.data?.message || ecomaiT( 'Failed to create agent session' ), 'error' );
		}
	}

	async function updateAgentTypingStatus( convId, isTyping ) {
		const res = await ajax( {
			action: 'ecomai_update_agent_typing',
			nonce: ECOMAI_Admin.nonce,
			conversation_id: convId,
			is_typing: isTyping ? '1' : '0'
		} );

		if ( ! res.success ) {
			console.warn( '[ECOMAI Admin] Failed to update agent typing status:', res.data?.message );
		} else {
			ecomaiDebugLog( '[ECOMAI Admin] Agent typing status updated:', isTyping );
		}
	}

	/**
	 * Replace canned response variables with actual customer and agent data.
	 * Supported: {user_name}, {user_email}, {user_phone}, {agent_name}
	 */
	function replaceCannedVariables( text, convId ) {
		const modal = document.getElementById( `ecomai-takeover-modal-${convId}` );
		if ( ! modal ) return text;

		const name      = modal.dataset.custName  || '';
		const email     = modal.dataset.custEmail || '';
		const phone     = modal.dataset.custPhone || '';
		const agentName = modal.dataset.agentName || '';

		return text
			.replace( /\{user_name\}/gi, name )
			.replace( /\{user_email\}/gi, email )
			.replace( /\{user_phone\}/gi, phone )
			.replace( /\{agent_name\}/gi, agentName );
	}

	async function loadCannedResponses( convId ) {
		const res = await ajax( {
			action: 'ecomai_get_canned_responses',
			nonce: ECOMAI_Admin.nonce
		} );

		if ( ! res.success ) {
			console.warn( '[ECOMAI Admin] Failed to load canned responses:', res.data?.message );
			return;
		}

		const responses = res.data?.responses || [];
		const listEl = document.getElementById( `ecomai-canned-list-${convId}` );
		const searchEl = document.getElementById( `ecomai-canned-search-${convId}` );
		const inputEl = document.getElementById( `ecomai-takeover-input-${convId}` );

		if ( ! listEl ) return;

		// Render canned responses
		function renderResponses( filter = '' ) {
			listEl.innerHTML = '';

			const filtered = responses.filter( r =>
				r.title.toLowerCase().includes( filter.toLowerCase() ) ||
				r.content.toLowerCase().includes( filter.toLowerCase() )
			);

			if ( filtered.length === 0 ) {
				listEl.innerHTML = '<div style="padding: 12px; color: #999;">' + ecomaiEscapeHtml( ecomaiAdminText( 'take_no_responses_found', 'No responses found' ) ) + '</div>';
				return;
			}

			filtered.forEach( response => {
				const item = document.createElement( 'div' );
				item.className = 'ecomai-canned-item';
				item.innerHTML = `
					<div class="ecomai-canned-title">${ecomaiEscapeHtml( response.title )}</div>
					<div class="ecomai-canned-preview">${ecomaiEscapeHtml( response.preview || response.content )}</div>
					<div class="ecomai-canned-actions">
						<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-canned-insert" data-id="${response.id}">${ecomaiEscapeHtml( ecomaiAdminText( 'take_insert', 'Insert' ) )}</button>
						<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-primary ecomai-canned-send" data-id="${response.id}">${ecomaiEscapeHtml( ecomaiAdminText( 'take_send', 'Send' ) )}</button>
					</div>
				`;
				listEl.appendChild( item );
			} );

			// Add event listeners for insert/send buttons
			listEl.querySelectorAll( '.ecomai-canned-insert' ).forEach( btn => {
				btn.addEventListener( 'click', () => {
					const id = btn.dataset.id;
					const responseItem = responses.find( r => r.id == id );
					if ( responseItem ) {
						inputEl.value = replaceCannedVariables( responseItem.content, convId );
						inputEl.style.height = 'auto';
						inputEl.style.height = Math.min( inputEl.scrollHeight, 100 ) + 'px';
						inputEl.focus();
						ajax( {
							action: 'ecomai_use_canned_response',
							nonce: ECOMAI_Admin.nonce,
							id: id
						} );
					}
				} );
			} );

			listEl.querySelectorAll( '.ecomai-canned-send' ).forEach( btn => {
				btn.addEventListener( 'click', async () => {
					const id = btn.dataset.id;
					const responseItem = responses.find( r => r.id == id );
					if ( responseItem ) {
						// Fetch full content to ensure we have the complete text
						const contentRes = await ajax( {
							action: 'ecomai_get_canned_response',
							nonce: ECOMAI_Admin.nonce,
							id: id
						} );

						if ( contentRes.success && contentRes.data?.content ) {
							inputEl.value = replaceCannedVariables( contentRes.data.content, convId );
							window.ecomaiSendTakeoverMessage( convId );
							ajax( {
								action: 'ecomai_use_canned_response',
								nonce: ECOMAI_Admin.nonce,
								id: id
							} );
						} else {
							console.error( '[ECOMAI Admin] Failed to fetch canned response content:', contentRes );
						}
					}
				} );
			} );
		}

		// Initial render
		renderResponses();

		// Search functionality
		if ( searchEl ) {
			searchEl.addEventListener( 'input', () => {
				renderResponses( searchEl.value );
			} );
		}
	}

	function ecomaiEscapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}

	function ecomaiEscapeAttr( text ) {
		return String( text == null ? '' : text )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	async function loadTakeoverMessages( convId, sessionId ) {
		ecomaiDebugLog( 'loadTakeoverMessages called for convId:', convId );
		const res = await ajax( {
			action: 'ecomai_get_agent_conversation_updates',
			nonce: ECOMAI_Admin.nonce,
			conversation_id: convId,
			last_message_timestamp: window[`ecomai_last_ts_${convId}`] || 0
		} );

		ecomaiDebugLog( 'Messages response:', res );
		if ( ! res.success ) {
			console.warn( 'Failed to load messages:', res.data?.message );
			return;
		}

		const messagesContainer = document.getElementById( `ecomai-takeover-messages-${convId}` );
		if ( ! messagesContainer ) return;

		// Track first-load vs subsequent polls. The chime should ONLY fire on
		// subsequent polls (a customer message arrived live while the modal
		// is open) — not when the modal first opens and the historical
		// transcript is replayed.
		const isFirstLoad = ! window[`ecomai_loaded_${convId}`];

		// Clear loading state on first load
		if ( isFirstLoad ) {
			messagesContainer.innerHTML = '';
			window[`ecomai_loaded_${convId}`] = true;
		}

		// Add new messages
		if ( res.data?.messages && Array.isArray( res.data.messages ) ) {
			let newCustomerMessageReceived = false;
			res.data.messages.forEach( msg => {
				if ( msg.timestamp && msg.timestamp > ( window[`ecomai_last_ts_${convId}`] || 0 ) ) {
					const msgEl = createMessageElement( msg );
					messagesContainer.appendChild( msgEl );
					window[`ecomai_last_ts_${convId}`] = msg.timestamp;
					// Detect a fresh customer message so we can chime once
					// per polling batch (not once per message — if the
					// customer fires off three messages in a 2 s window
					// they'd all arrive in the same poll response and we
					// don't want three overlapping chimes).
					if ( ! isFirstLoad && msg.role === 'user' ) {
						newCustomerMessageReceived = true;
					}
				}
			} );

			// v2.6.44 — fire the shared admin chime when a customer message
			// lands in this modal while the agent is chatting. Same 660 Hz
			// soft tone used everywhere else in the admin.
			// Mute state is shared via window.ecomaiAdminChimeMuted() — the
			// bell button in the modal header toggles the same gate that
			// silences every other admin chime on the same tab.
			if ( newCustomerMessageReceived && typeof window.playEscalationSound === 'function' ) {
				window.playEscalationSound();
			}

			// Auto-scroll to bottom UNLESS user is actively scrolling
			const isUserScrolling = window[`ecomai_scrolling_timeout_${convId}`] || false;

			if ( ! isUserScrolling ) {
				// Use requestAnimationFrame to ensure DOM is updated before scrolling
				requestAnimationFrame( () => {
					messagesContainer.scrollTop = messagesContainer.scrollHeight;
				} );
			}
		}

		// Handle user typing indicator
		const typingId = `ecomai-user-typing-${convId}`;
		let typingEl = document.getElementById( typingId );

		ecomaiDebugLog( '[ECOMAI Admin] user_typing status:', res.data?.user_typing, 'typing element exists:', !!typingEl );

		if ( res.data?.user_typing ) {
			ecomaiDebugLog( '[ECOMAI Admin] Showing typing indicator' );
			// Show typing indicator if not already present
			if ( ! typingEl ) {
				typingEl = document.createElement( 'div' );
				typingEl.id = typingId;
				typingEl.className = 'ecomai-takeover-typing';
				typingEl.innerHTML = `
					<div class="ecomai-takeover-bubble ecomai-takeover-bubble--typing">
						<div class="ecomai-typing-dots">
							<span></span><span></span><span></span>
						</div>
					</div>
				`;
				messagesContainer.appendChild( typingEl );

				// Auto-scroll to show typing indicator UNLESS user is actively scrolling
				const isUserScrolling = window[`ecomai_scrolling_timeout_${convId}`] || false;

				if ( ! isUserScrolling ) {
					requestAnimationFrame( () => {
						messagesContainer.scrollTop = messagesContainer.scrollHeight;
					} );
				}
			}
		} else {
			// Hide typing indicator if present
			if ( typingEl ) {
				ecomaiDebugLog( '[ECOMAI Admin] Hiding typing indicator' );
				typingEl.remove();
			}
		}

		// Update user presence badge.
		if ( res.data?.user_presence ) {
			updatePresenceBadge( convId, res.data.user_presence );
		}
	}

	/**
	 * Updates the presence dot + label in the takeover modal header.
	 * States: online (green), idle (yellow), away (orange), offline (gray)
	 */
	function updatePresenceBadge( convId, presence ) {
		const badge = document.getElementById( `ecomai-presence-${convId}` );
		const label = document.getElementById( `ecomai-presence-label-${convId}` );
		if ( ! badge ) return;

		badge.setAttribute( 'data-presence', presence );

		const labels = {
			online:  ecomaiAdminText( 'take_presence_online', 'Online' ),
			idle:    ecomaiAdminText( 'take_presence_idle_switched_tab', 'Idle — switched tab' ),
			away:    ecomaiAdminText( 'take_presence_away_minimized_chat', 'Away — minimized chat' ),
			offline: ecomaiAdminText( 'take_presence_offline_left_page', 'Offline — left page' ),
		};

		if ( label ) {
			label.textContent = labels[ presence ] || ecomaiAdminText( 'take_offline', 'Offline' );
			label.setAttribute( 'data-presence', presence );
		}
	}

	function createMessageElement( msg ) {
		const div = document.createElement( 'div' );
		const roleClass = msg.role === 'user' ? 'user' : 'agent';
		div.className = `ecomai-takeover-message ecomai-takeover-message--${roleClass}`;

		let ts = msg.timestamp;
		if ( typeof ts === 'string' ) ts = parseInt( ts );
		if ( ts < 10000000000 ) ts = ts * 1000;
		const timeStr = new Date( ts ).toLocaleTimeString();

		// v2.8.104 — Smart label for role='human' (agent reply): "You" when
		// the current viewing agent is the one who sent it (compares
		// msg.sent_by against ECOMAI_Admin.current_user_id), otherwise the
		// actual sender's agent_name. Falls back to "Agent"
		// when neither field is present (legacy pre-v2.8.104 messages).
		// The takeover modal can show messages from prior handovers when
		// re-engaging a returning customer, so this disambiguation matters.
		let roleLabel;
		if ( msg.role === 'user' ) {
			roleLabel = escapeHtml( ecomaiT( 'Customer' ) );
		} else if ( msg.role === 'human' ) {
			const me = ( typeof ECOMAI_Admin !== 'undefined' && ECOMAI_Admin.current_user_id ) ? parseInt( ECOMAI_Admin.current_user_id, 10 ) : 0;
			const sender = msg.sent_by ? parseInt( msg.sent_by, 10 ) : 0;
			const agentName = ( msg.agent_name && typeof msg.agent_name === 'string' ) ? msg.agent_name.trim() : '';
			if ( me && sender && me === sender ) {
				roleLabel = escapeHtml( ecomaiT( 'You' ) );
			} else if ( agentName ) {
				// roleLabel goes into an innerHTML template below, so it is escaped.
				roleLabel = escapeHtml( agentName );
			} else {
				roleLabel = escapeHtml( ecomaiT( 'Agent' ) );
			}
		} else {
			roleLabel = escapeHtml( ecomaiT( 'AI' ) );
		}

		// Convert newlines to <br> tags to preserve formatting in agent messages
		const contentHtml = escapeHtml( msg.content ).replace( /\n/g, '<br>' );

		div.innerHTML = `
			<div class="ecomai-takeover-bubble">
				<div class="ecomai-takeover-content">${contentHtml}</div>
				<div class="ecomai-takeover-time">${roleLabel} • ${timeStr}</div>
			</div>
		`;

		return div;
	}

	window.ecomaiSendTakeoverMessage = async function( convId ) {
		const input = document.getElementById( `ecomai-takeover-input-${convId}` );
		if ( ! input ) return;

		const message = input.value.trim();
		if ( ! message ) return;

		input.disabled = true;
		input.value = '';

		// Reset agent typing when sending message
		updateAgentTypingStatus( convId, false );

		ecomaiDebugLog( '[ECOMAI Admin] Sending message for convId:', convId, 'message length:', message.length );

		const res = await ajax( {
			action: 'ecomai_send_agent_message',
			nonce: ECOMAI_Admin.nonce,
			conversation_id: convId,
			message: message
		} );

		ecomaiDebugLog( '[ECOMAI Admin] Send message response:', res );

		input.disabled = false;

		if ( res.success ) {
			ecomaiDebugLog( '[ECOMAI Admin] Message sent successfully, loading messages' );
			loadTakeoverMessages( convId );
		} else {
			console.error( '[ECOMAI Admin] Failed to send message:', res.data?.message );
			toast( res.data?.message || ecomaiAdminText( 'take_send_failed', 'Failed to send message' ), 'error' );
		}
	}

	window.ecomaiHandBackToBot = async function( convId ) {
		// Show confirmation modal instead of native confirm
		if ( ! showConfirmModal( ecomaiAdminText( 'take_hand_back_confirm', 'Hand back to bot?' ), () => doHandBackToBot( convId ) ) ) return;
	}

	async function doHandBackToBot( convId ) {
		ecomaiDebugLog( 'Handing back conversation to bot:', convId );
		const res = await ajax( {
			action: 'ecomai_hand_back_to_bot',
			nonce: ECOMAI_Admin.nonce,
			conversation_id: convId
		} );

		ecomaiDebugLog( 'Hand back response:', res );
		if ( res.success ) {
			ecomaiDebugLog( 'Successfully handed back to bot, closing modal' );
			// Clear the flag so closing the modal doesn't hand back again
			const modal = document.getElementById( `ecomai-takeover-modal-${convId}` );
			if ( modal ) modal.dataset.hasAgentSession = '0';
			window.ecomaiCloseModal( convId );
			toast( ecomaiAdminText( 'take_handed_back', 'Handed back to bot' ), 'success' );
			// Refresh table to update status.
			if ( typeof updateConversationsTableDynamically === 'function' ) {
				updateConversationsTableDynamically();
			}
		} else {
			console.error( 'Failed to hand back:', res.data?.message );
			toast( res.data?.message || ecomaiAdminText( 'take_error', 'Error' ), 'error' );
		}
	}

	window.ecomaiCloseConversation = async function( convId ) {
		// Show confirmation modal instead of native confirm
		if ( ! showConfirmModal( ecomaiAdminText( 'take_close_confirm', 'Close conversation?' ), () => doCloseConversation( convId ) ) ) return;
	}

	async function doCloseConversation( convId ) {
		const res = await ajax( {
			action: 'ecomai_admin_close_conversation',
			nonce: ECOMAI_Admin.nonce,
			conversation_id: convId
		} );

		if ( res.success ) {
			// Clear the flag so closing the modal doesn't hand back
			const modal = document.getElementById( `ecomai-takeover-modal-${convId}` );
			if ( modal ) modal.dataset.hasAgentSession = '0';
			window.ecomaiCloseModal( convId );
			toast( ecomaiAdminText( 'take_closed', 'Conversation closed' ), 'success' );
			// Refresh table to update status.
			if ( typeof updateConversationsTableDynamically === 'function' ) {
				updateConversationsTableDynamically();
			}
		} else {
			toast( res.data?.message || ecomaiAdminText( 'take_error', 'Error' ), 'error' );
		}
	}

	window.ecomaiBlockUser = async function( convId ) {
		ecomaiDebugLog( '[ECOMAI Admin] ecomaiBlockUser called with convId:', convId );

		// Show block user modal with reason selection
		const modal = document.createElement( 'div' );
		modal.className = 'ecomai-modal-overlay ecomai-block-user-modal';
		modal.innerHTML = `
			<div class="ecomai-modal ecomai-modal-confirm" style="max-width: 400px;">
				<h3 style="margin-top: 0;">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_user', 'Block User' ) )}</h3>
				<p>${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_body', 'Are you sure you want to BLOCK this user? They will no longer be able to use the chat.' ) )}</p>
				<div style="margin: 15px 0;">
					<label style="display: block; margin-bottom: 8px;"><strong>${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_reason_label', 'Reason (optional):' ) )}</strong></label>
					<select id="ecomai-block-reason-${convId}" class="ecomai-input" style="width: 100%; padding: 6px 8px;">
						<option value="">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_select_reason', 'Select a reason...' ) )}</option>
						<option value="Abusive Behavior">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_abusive', 'Abusive Behavior' ) )}</option>
						<option value="Spam">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_spam', 'Spam' ) )}</option>
						<option value="Fraud Attempt">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_fraud', 'Fraud Attempt' ) )}</option>
						<option value="Harassment">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_harassment', 'Harassment' ) )}</option>
						<option value="other">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_other', 'Other' ) )}</option>
					</select>
				</div>
				<div id="ecomai-block-other-reason-${convId}" style="margin: 15px 0; display: none;">
					<label style="display: block; margin-bottom: 8px;"><strong>${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_specify', 'Please specify:' ) )}</strong></label>
					<textarea id="ecomai-block-other-text-${convId}" class="ecomai-input" style="width: 100%; padding: 6px 8px; min-height: 80px; font-family: inherit; resize: vertical;" placeholder="${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_placeholder', 'Enter the reason for blocking this user...' ) )}"></textarea>
				</div>
				<div style="display: flex; gap: 8px; justify-content: flex-end;">
					<button class="ecomai-btn ecomai-btn-sm ecomai-btn-ghost ecomai-block-cancel-${convId}">${ecomaiEscapeHtml( ecomaiAdminText( 'confirm_cancel', 'Cancel' ) )}</button>
					<button class="ecomai-btn ecomai-btn-sm ecomai-btn-danger ecomai-block-confirm-${convId}">${ecomaiEscapeHtml( ecomaiAdminText( 'take_block_user', 'Block User' ) )}</button>
				</div>
			</div>
		`;

		document.body.appendChild( modal );

		const confirmBtn = modal.querySelector( `.ecomai-block-confirm-${convId}` );
		const cancelBtn = modal.querySelector( `.ecomai-block-cancel-${convId}` );
		const reasonSelect = modal.querySelector( `#ecomai-block-reason-${convId}` );
		const otherReasonDiv = modal.querySelector( `#ecomai-block-other-reason-${convId}` );
		const otherReasonText = modal.querySelector( `#ecomai-block-other-text-${convId}` );

		ecomaiDebugLog( '[ECOMAI Admin] Modal elements:', { confirmBtn, cancelBtn, reasonSelect, otherReasonDiv, otherReasonText } );

		// Show/hide custom reason text field when "Other" is selected
		reasonSelect.addEventListener( 'change', () => {
			if ( reasonSelect.value === 'other' ) {
				otherReasonDiv.style.display = 'block';
				otherReasonText.focus();
			} else {
				otherReasonDiv.style.display = 'none';
				otherReasonText.value = '';
			}
		} );

		const closeModal = () => {
			ecomaiDebugLog( '[ECOMAI Admin] Closing block user modal' );
			modal.remove();
		};

		cancelBtn.addEventListener( 'click', () => {
			ecomaiDebugLog( '[ECOMAI Admin] Cancel button clicked' );
			closeModal();
		} );

		confirmBtn.addEventListener( 'click', async () => {
			let reason = reasonSelect.value;

			// If "Other" is selected, use the custom text
			if ( reason === 'other' ) {
				const customReason = otherReasonText.value.trim();
				if ( ! customReason ) {
					alert( ecomaiAdminText( 'take_block_reason_required', 'Please enter a reason for blocking this user.' ) );
					return;
				}
				reason = customReason;
			}

			ecomaiDebugLog( '[ECOMAI Admin] Block confirm clicked with reason:', reason );
			closeModal();
			await doBlockUser( convId, reason );
		} );

		ecomaiDebugLog( '[ECOMAI Admin] Block user modal shown' );
	}

	async function doBlockUser( convId, reason ) {
		ecomaiDebugLog( '[ECOMAI Admin] doBlockUser called with convId:', convId, 'reason:', reason );

		try {
			const res = await ajax( {
				action: 'ecomai_block_user',
				nonce: ECOMAI_Admin.nonce,
				conversation_id: convId,
				reason: reason
			} );

			ecomaiDebugLog( '[ECOMAI Admin] doBlockUser FULL response:', JSON.stringify( res ) );
			ecomaiDebugLog( '[ECOMAI Admin] res.success:', res.success );
			ecomaiDebugLog( '[ECOMAI Admin] res.data:', res.data );

			if ( res && res.success === true ) {
				ecomaiDebugLog( '[ECOMAI Admin] SUCCESS - User blocked' );
				// Clear the flag so closing the modal doesn't hand back
				const modal = document.getElementById( `ecomai-takeover-modal-${convId}` );
				if ( modal ) modal.dataset.hasAgentSession = '0';
				window.ecomaiCloseModal( convId );
				toast( res.data?.message || ecomaiAdminText( 'take_block_success', 'User blocked successfully' ), 'success' );
			} else {
				ecomaiDebugLog( '[ECOMAI Admin] FAILED - res.success is:', res.success );
				toast( res?.data?.message || ecomaiAdminText( 'take_block_error', 'Error blocking user' ), 'error' );
			}
		} catch ( err ) {
			console.error( '[ECOMAI Admin] Error in doBlockUser:', err );
			toast( ecomaiAdminText( 'take_error_prefix', 'Error:' ) + ' ' + err.message, 'error' );
		}
	}

	function showConfirmModal( message, onConfirm ) {
		const modal = document.createElement( 'div' );
		modal.className = 'ecomai-modal-overlay ecomai-confirm-modal';
		modal.innerHTML = `
			<div class="ecomai-modal ecomai-modal-confirm">
				<p>${escapeHtml( message )}</p>
				<div style="display: flex; gap: 8px; justify-content: flex-end;">
					<button class="ecomai-btn ecomai-btn-sm ecomai-btn-ghost ecomai-confirm-cancel">${escapeHtml( ecomaiAdminText( 'confirm_cancel', 'Cancel' ) )}</button>
					<button class="ecomai-btn ecomai-btn-sm ecomai-btn-danger ecomai-confirm-ok">${escapeHtml( ecomaiAdminText( 'confirm_confirm', 'Confirm' ) )}</button>
				</div>
			</div>
		`;

		document.body.appendChild( modal );

		const okBtn = modal.querySelector( '.ecomai-confirm-ok' );
		const cancelBtn = modal.querySelector( '.ecomai-confirm-cancel' );
		const closeModal = () => modal.remove();

		okBtn.addEventListener( 'click', () => {
			closeModal();
			onConfirm();
		} );

		cancelBtn.addEventListener( 'click', closeModal );
		modal.addEventListener( 'click', e => {
			if ( e.target === modal ) closeModal();
		} );

		return true;
	}

	/* =========================================================
	   Auto-Refresh Conversations List
	========================================================= */

	let conversationsPollInterval = null;
	let escalationSoundPollInterval = null;
	let previousEscalatedCount = -1; // -1 means first poll (skip sound on initial load)
	let previousAgentCount = 0;
	let previousTotalCount = -1; // -1 means first poll
	let previousRatedCount = -1; // -1 means first poll
	let previousDisplayedIds = new Set();
	let previousStatusFingerprint = null; // md5 hash of all conversation statuses
	let escalationSoundLoops = new Map(); // Track sound loops for each escalated conversation

	// v2.8.53 — Adaptive polling cadence to reduce DB pressure during quiet
	// periods. The two polling loops below (pollEscalationSound runs on every
	// admin page; checkForNewEscalations runs on the Conversations admin page
	// only) used to fire at a fixed 5-second cadence indefinitely. On a busy
	// site with one or more admins logged in, that's 12 fetches per minute per
	// loop, each doing 1-10 SQL queries. On connection-limited shared hosts
	// (`max_connections` typically 25-50 per account), that constant drumbeat contributes to the "Error establishing
	// a database connection" pattern. The fix: stretch the cadence to 15s
	// when nothing has changed for 5+ minutes; snap back to 5s the moment
	// activity resumes. Activity = escalation count change for the sound
	// loop, fingerprint/count/agent change for the table refresh loop.
	const POLL_CADENCE_FAST_MS    = 5000;
	const POLL_CADENCE_SLOW_MS    = 15000;
	const POLL_QUIET_THRESHOLD_MS = 5 * 60 * 1000;
	let escalationSoundLastActivityAt = Date.now();
	let conversationsLastActivityAt   = Date.now();

	function getEscalationSoundCadence() {
		return ( Date.now() - escalationSoundLastActivityAt > POLL_QUIET_THRESHOLD_MS )
			? POLL_CADENCE_SLOW_MS : POLL_CADENCE_FAST_MS;
	}
	function markEscalationSoundActivity() {
		escalationSoundLastActivityAt = Date.now();
	}
	function getConversationsCadence() {
		return ( Date.now() - conversationsLastActivityAt > POLL_QUIET_THRESHOLD_MS )
			? POLL_CADENCE_SLOW_MS : POLL_CADENCE_FAST_MS;
	}
	function markConversationsActivity() {
		conversationsLastActivityAt = Date.now();
	}

	/**
	 * Starts the global escalation sound polling.
	 * This runs on ALL admin pages so the sound persists when navigating.
	 * Also resumes sound loops for already-escalated conversations on page load.
	 */
	function startGlobalEscalationPolling() {
		// Needs the admin nonce: without it there is nothing to ask the server with.
		if ( ! ECOMAI_Admin?.nonce ) return;

		// v2.8.53 — Reset to fast cadence on every fresh start (page nav, etc.)
		// so admins always get the snappy 5s poll on first paint, then the
		// adaptive logic stretches it after 5 min of quiet.
		markEscalationSoundActivity();

		// v2.8.53 — Switched from setInterval (fixed 5s cadence forever) to
		// setTimeout chain so each tick can recompute the next interval based
		// on whether anything is actually changing. clearTimeout works on
		// either kind of timer ID, so the existing teardown logic is fine.
		if ( escalationSoundPollInterval ) clearTimeout( escalationSoundPollInterval );
		// First poll immediately to resume sounds on page load.
		pollEscalationSound();
	}

	async function pollEscalationSound() {
		let activityDetected = false;
		try {
			const escalRes = await ajax( {
				action: 'ecomai_get_escalated_conversations',
				nonce: ECOMAI_Admin.nonce
			} );

			if ( escalRes.success && escalRes.data?.conversations ) {
				const escalatedList = escalRes.data.conversations;
				const escalatedCount = escalatedList.length;

				// On first poll, just record baseline — but STILL start loops for
				// already-escalated conversations so sound persists across page loads.
				if ( previousEscalatedCount === -1 ) {
					previousEscalatedCount = escalatedCount;
					// Resume sound for already-escalated conversations.
					escalatedList.forEach( conv => {
						if ( ! escalationSoundLoops.has( conv.id ) ) {
							startEscalationSoundLoop( conv.id );
							activityDetected = true;
						}
					} );
				} else {
					// New escalations detected.
					if ( escalatedCount > previousEscalatedCount ) {
						activityDetected = true;
						toast( ecomaiT( 'New escalated conversation(s) detected!' ), 'info' );
						escalatedList.forEach( conv => {
							if ( ! escalationSoundLoops.has( conv.id ) ) {
								startEscalationSoundLoop( conv.id );
							}
						} );
					} else if ( escalatedCount !== previousEscalatedCount ) {
						// Count dropped (escalation handled / cancelled) — also activity.
						activityDetected = true;
					}
					previousEscalatedCount = escalatedCount;
				}

				// Stop sound loops for conversations that are no longer escalated.
				escalationSoundLoops.forEach( ( loopId, convId ) => {
					const isStillEscalated = escalatedList.some( c => c.id == convId );
					if ( ! isStillEscalated ) {
						clearInterval( loopId );
						escalationSoundLoops.delete( convId );
						activityDetected = true;
					}
				} );
			}
		} catch ( e ) {
			// Silent — don't break the polling loop.
		} finally {
			// v2.8.53 — Adaptive cadence: any change in escalated count or
			// sound-loop set marks activity (snap back to 5s); 5 min of no
			// change stretches to 15s. Snap back happens automatically on the
			// next change because markEscalationSoundActivity() resets the
			// quiet-threshold clock.
			if ( activityDetected ) markEscalationSoundActivity();
			if ( escalationSoundPollInterval ) clearTimeout( escalationSoundPollInterval );
			escalationSoundPollInterval = setTimeout( pollEscalationSound, getEscalationSoundCadence() );
		}
	}

	function startConversationsPolling() {
		// Only on the Conversations page.
		if ( ! document.getElementById( 'ecomai-conv-filter-form' ) && ! ( window.ECOMAI_Admin && ECOMAI_Admin.current_page === 'conversations' ) ) return;

		ecomaiDebugLog( '[ECOMAI] Starting conversations polling...' );
		// Track currently displayed conversations
		updateDisplayedConversationIds();

		// v2.8.53 — Reset to fast cadence on every fresh start so admins
		// always get the snappy 5s poll on first paint of the conversations
		// page. Adaptive logic stretches to 15s after 5 min of no detected
		// change (no new conversations, no status fingerprint shift, no
		// agent count change).
		markConversationsActivity();

		// v2.8.53 — Switched from setInterval to setTimeout chain so the
		// next interval can be recomputed adaptively per tick.
		if ( conversationsPollInterval ) clearTimeout( conversationsPollInterval );
		// Kick off the first poll immediately, then it self-schedules.
		checkForNewEscalations();
	}

	function updateDisplayedConversationIds() {
		previousDisplayedIds.clear();
		document.querySelectorAll( 'tr[data-id]' ).forEach( tr => {
			const id = tr.getAttribute( 'data-id' );
			if ( id ) previousDisplayedIds.add( id );
		} );
		ecomaiDebugLog( '[ECOMAI] Tracking', previousDisplayedIds.size, 'displayed conversations' );
	}

	async function checkForNewEscalations() {
		try {
			// Sound is handled by startGlobalEscalationPolling() — this function
			// only handles table refresh logic for the conversations page.

			// Get ALL conversations (not filtered) to detect new ones
			const allRes = await ajax( {
				action: 'ecomai_get_all_conversations',
				nonce: ECOMAI_Admin.nonce
			} );

			// Get conversations with active agents to detect hand back/take over
			const agentRes = await ajax( {
				action: 'ecomai_get_agent_conversations',
				nonce: ECOMAI_Admin.nonce
			} );

			let shouldUpdateTable = false;

			if ( allRes.success && allRes.data?.total_count !== undefined ) {
				const totalCount = allRes.data.total_count;
				const ratedCount = allRes.data?.rated_count || 0;
				ecomaiDebugLog( '[ECOMAI] Total conversations: ', totalCount, 'Previous: ', previousTotalCount );
				ecomaiDebugLog( '[ECOMAI] Rated conversations: ', ratedCount, 'Previous: ', previousRatedCount );

				// On first poll, just record baseline.
				if ( previousTotalCount === -1 ) {
					previousTotalCount = totalCount;
					previousRatedCount = ratedCount;
					ecomaiDebugLog( '[ECOMAI] Initial conversation count baseline:', totalCount, 'rated:', ratedCount );
				} else {
					// If there are NEW conversations (any status) → UPDATE TABLE DYNAMICALLY
					if ( totalCount > previousTotalCount ) {
						ecomaiDebugLog( '[ECOMAI] NEW CONVERSATION DETECTED!' );
						previousTotalCount = totalCount;
						shouldUpdateTable = true;
					} else {
						previousTotalCount = totalCount;
					}

					// If there are NEW RATINGS → UPDATE TABLE DYNAMICALLY
					if ( ratedCount > previousRatedCount ) {
						ecomaiDebugLog( '[ECOMAI] NEW RATING DETECTED!' );
						previousRatedCount = ratedCount;
						shouldUpdateTable = true;
					} else {
						previousRatedCount = ratedCount;
					}
				}

				// Check status fingerprint — catches ALL status changes (e.g. active→closed)
				const fingerprint = allRes.data?.status_fingerprint;
				if ( fingerprint && previousStatusFingerprint !== null && fingerprint !== previousStatusFingerprint ) {
					ecomaiDebugLog( '[ECOMAI] STATUS CHANGE DETECTED (fingerprint changed)!' );
					shouldUpdateTable = true;
				}
				if ( fingerprint ) {
					previousStatusFingerprint = fingerprint;
				}
			}

			if ( agentRes.success && agentRes.data?.agent_count !== undefined ) {
				const agentCount = agentRes.data.agent_count;
				ecomaiDebugLog( '[ECOMAI] Conversations with agent: ', agentCount, 'Previous: ', previousAgentCount );

				// If agent count changed (take over or hand back) → UPDATE TABLE
				if ( agentCount !== previousAgentCount ) {
					ecomaiDebugLog( '[ECOMAI] AGENT STATUS CHANGED! (take over or hand back)' );
					shouldUpdateTable = true;
				}

				previousAgentCount = agentCount;
			}

			// Update table once if ANY change detected
			if ( shouldUpdateTable ) {
				updateConversationsTableDynamically();
				// v2.8.53 — A real DOM change happened: mark activity so the
				// adaptive poller stays at fast cadence (5s) for at least
				// the next 5 minutes.
				markConversationsActivity();
			}
		} catch ( err ) {
			console.error( '[ECOMAI] Error checking for escalations:', err );
		} finally {
			// v2.8.53 — Self-schedule next poll with adaptive cadence
			// (5s while there's recent activity, 15s after 5 min of no
			// detected changes — see v2.8.53 module-level state above).
			if ( conversationsPollInterval ) clearTimeout( conversationsPollInterval );
			conversationsPollInterval = setTimeout( checkForNewEscalations, getConversationsCadence() );
		}
	}

	async function updateConversationsTableDynamically() {
		try {
			ecomaiDebugLog( '[ECOMAI] Fetching updated conversations...' );

			// Save which detail rows are currently expanded + their loaded thread HTML.
			const savedExpanded = new Set();
			const savedThreads  = new Map();
			document.querySelectorAll( '.ecomai-conv-detail-row' ).forEach( row => {
				if ( ! row.classList.contains( 'ecomai-hidden' ) ) {
					const id = row.id.replace( 'ecomai-detail-', '' );
					savedExpanded.add( id );
					const thread = document.getElementById( `ecomai-thread-${id}` );
					if ( thread && thread.dataset.loaded === '1' ) {
						savedThreads.set( id, thread.innerHTML );
					}
				}
			} );

			// The filters and the page in force are those of the page address: a field changed
			// in the filter card counts only once "Apply filters" is pressed.
			const entries = new URLSearchParams( window.location.search ).entries();
			const data = { action: 'ecomai_refresh_conversations_table', nonce: ECOMAI_Admin.nonce };
			for ( const [ key, value ] of entries ) {
				if ( key !== '_wpnonce' && key !== 'page' ) data[ key ] = value;
			}

			const res = await ajax( data );

			if ( res.success && res.data?.html ) {
				// Find all table rows in the conversations table
				const tableRows = document.querySelectorAll( 'tr[data-conv-id]' );
				ecomaiDebugLog( '[ECOMAI] Currently displayed:', tableRows.length, 'conversations' );

				// Replace table body with new HTML (without page reload)
				// Try multiple possible selectors for robustness
				let replaced = false;
				const selectors = [ '.ecomai-table-conversations tbody', '.ecomai-conversations__table tbody', 'table tbody', '.conversations-table tbody' ];

				for ( const selector of selectors ) {
					const tableBodies = document.querySelectorAll( selector );
					if ( tableBodies.length > 0 ) {
						ecomaiDebugLog( '[ECOMAI] Updating table rows dynamically using selector:', selector );
						tableBodies[ 0 ].innerHTML = res.data.html;
						replaced = true;
						break;
					}
				}

				if ( replaced ) {
					updateDisplayedConversationIds();

					// v2.8.38 — Update the filter-aware summary
					// tile values from the polling response. Pre-v2.8.38
					// the tiles only refreshed on page load; admins relying
					// on the 5-second auto-refresh saw stale counts. The
					// tile DOM is { #ecomai-conv-tile-{key} > .ecomai-conv-tile-value }
					// for each tile; we read res.data.summary by the same
					// keys the get_all() aggregator returns.
					if ( res.data.summary && typeof res.data.summary === 'object' ) {
						const s = res.data.summary;
						const tileMap = {
							'matches':             res.data.total !== undefined ? Number( res.data.total ).toLocaleString() : null,
							'escalated':           s.escalated,
							'escalated_cancelled': s.escalated_cancelled,
							'with_agent':          s.with_agent,
							'active':              s.active_fresh,
							'today':               s.today_started,
							'avg_rating':          s.rated_count > 0 ? ( s.avg_rating + '★' ) : '—',
							'low_rated':           s.low_rated,
						};
						Object.keys( tileMap ).forEach( key => {
							const el = document.querySelector( `[data-tile-key="${key}"] .ecomai-conv-tile-value` );
							if ( el && tileMap[ key ] !== null && tileMap[ key ] !== undefined ) {
								el.textContent = tileMap[ key ];
							}
						} );
					}

					// Restore previously-expanded detail rows and loaded threads
					// so the refresh doesn't collapse what the user was reading.
					if ( savedExpanded.size > 0 ) {
						savedExpanded.forEach( id => {
							const mainRow = document.querySelector( `.ecomai-conv-row[data-id="${id}"]` );
							if ( mainRow ) {
								mainRow.classList.add( 'ecomai-conv-row--open' );
								mainRow.setAttribute( 'aria-expanded', 'true' );
								mainRow.querySelector( '.ecomai-expand-conv' )?.setAttribute( 'aria-expanded', 'true' );
							}
							const detail = document.getElementById( `ecomai-detail-${id}` );
							if ( detail ) detail.classList.remove( 'ecomai-hidden' );
							if ( savedThreads.has( id ) ) {
								const thread = document.getElementById( `ecomai-thread-${id}` );
								if ( thread ) {
									thread.innerHTML = savedThreads.get( id );
									thread.dataset.loaded = '1';
								}
							}
						} );
					}

					ecomaiDebugLog( '[ECOMAI] Table updated successfully, total rows:', document.querySelectorAll( 'tr[data-id]' ).length );
				} else {
					console.warn( '[ECOMAI] Could not find table tbody element, falling back to form submit' );
					reloadConversationsTable();
				}
			} else {
				console.warn( '[ECOMAI] No HTML response from server, falling back to form submit' );
				reloadConversationsTable();
			}
		} catch ( err ) {
			console.error( '[ECOMAI] Error updating conversations table:', err );
			ecomaiDebugLog( '[ECOMAI] Falling back to form submit due to error' );
			reloadConversationsTable();
		}
	}

	function reloadConversationsTable() {
		// Fallback method (submits form) - used only when necessary
		const filterForm = document.getElementById( 'ecomai-conv-filter-form' );
		if ( filterForm ) {
			ecomaiDebugLog( '[ECOMAI] Reloading conversations table via form...' );
			filterForm.submit();
		} else {
			window.location.reload();
		}
	}

	/* =========================================================
	   Auto-detect API status on dashboard
	========================================================= */

	async function checkApiStatus() {
		const badge = document.getElementById( 'ecomai-api-live-status' );
		if ( ! badge ) return;

		setApiStatus( 'checking' );
		const res = await ajax( { action: 'ecomai_test_api', nonce: ECOMAI_Admin.nonce } );
		// No key saved yet is the normal start, not an error.
		setApiStatus( res.success ? 'connected' : ( res.data && 'no_api_key' === res.data.code ? 'nokey' : 'failed' ) );
	}

	/**
	 * Render any <span class="ecomai-local-time" data-utc-ms="..."> into the
	 * admin's browser-local timezone. This bypasses the WP site-timezone
	 * setting so the admin always sees their actual wall-clock time.
	 *
	 * Runs on load, on conversation-table refreshes, and after AJAX
	 * renders via MutationObserver.
	 */
	function initLocalTimeFormatting() {
		const format = ( ms ) => {
			const d = new Date( ms );
			if ( isNaN( d.getTime() ) ) return '';
			const pad = ( n ) => String( n ).padStart( 2, '0' );
			return pad( d.getDate() ) + '/' + pad( d.getMonth() + 1 ) + '/' + d.getFullYear()
				+ ' ' + pad( d.getHours() ) + ':' + pad( d.getMinutes() );
		};
		const renderAll = ( root = document ) => {
			root.querySelectorAll( '.ecomai-local-time[data-utc-ms]:not([data-ecomai-localized])' ).forEach( ( el ) => {
				const ms = parseInt( el.dataset.utcMs, 10 );
				if ( ! ms ) return;
				const txt = format( ms );
				if ( txt ) {
					el.textContent = txt;
					el.setAttribute( 'data-ecomai-localized', '1' );
				}
			} );
		};
		renderAll();
		// Re-apply after dynamic DOM changes (AJAX-refreshed tables, polling).
		const observer = new MutationObserver( ( mutations ) => {
			for ( const mut of mutations ) {
				if ( mut.addedNodes && mut.addedNodes.length ) renderAll();
			}
		} );
		observer.observe( document.body, { childList: true, subtree: true } );
	}

	/**
	 * Initialize mobile hamburger menu.
	 */
	function initMobileMenu() {
		const toggle = document.getElementById( 'ecomai-mobile-menu-toggle' );
		const sidebar = document.querySelector( '.ecomai-admin-sidebar' );
		const wrapper = document.querySelector( '.ecomai-admin-wrapper' );

		if ( ! toggle || ! sidebar ) {
			return;
		}

		// Force show button on mobile via JavaScript as fallback
		function updateButtonVisibility() {
			const isMobile = window.innerWidth <= 600;
			if ( isMobile ) {
				toggle.classList.add( 'visible' );
				sidebar.classList.add( 'mobile-mode' );
			} else {
				toggle.classList.remove( 'visible' );
				sidebar.classList.remove( 'active' );
				sidebar.classList.remove( 'mobile-mode' );
				wrapper.classList.remove( 'sidebar-open' );
			}
		}

		// Initial check and listener
		updateButtonVisibility();
		window.addEventListener( 'resize', updateButtonVisibility );

		// Toggle sidebar on button click
		toggle.addEventListener( 'click', function( e ) {
			e.stopPropagation();
			sidebar.classList.toggle( 'active' );
			wrapper.classList.toggle( 'sidebar-open' );
		} );

		// Close sidebar when a nav item is clicked
		const navItems = sidebar.querySelectorAll( '.ecomai-nav-item' );
		navItems.forEach( item => {
			item.addEventListener( 'click', function() {
				sidebar.classList.remove( 'active' );
				wrapper.classList.remove( 'sidebar-open' );
			} );
		} );

		// Close sidebar when clicking outside
		document.addEventListener( 'click', function( e ) {
			if ( ! sidebar.contains( e.target ) && ! toggle.contains( e.target ) ) {
				sidebar.classList.remove( 'active' );
				wrapper.classList.remove( 'sidebar-open' );
			}
		} );

		// Close sidebar on window resize if larger than mobile
		window.addEventListener( 'resize', function() {
			if ( window.innerWidth > 600 ) {
				sidebar.classList.remove( 'active' );
				wrapper.classList.remove( 'sidebar-open' );
			}
		} );
	}

	/* =========================================================
	   Init all
	========================================================= */

	/* =========================================================
	   Tables that fit their card (no sideways scrolling)
	=========================================================
	   A plugin screen must never scroll sideways. A table that would be
	   wider than the box it sits in first lets its cells wrap
	   (.ecomai-table-fit--wrap); if it is still too wide, each row becomes
	   a small card whose cells are labelled with their column header
	   (.ecomai-table-fit--stacked, labels in data-label). It is checked
	   again whenever its box changes size or the table is redrawn, so it
	   works the same with the WordPress menu open, folded or hidden
	   (Focus mode). The conversations table has its own column-hiding
	   layout (admin/assets/views/conversations.css) and is left alone,
	   as is any table marked data-ecomai-fit="off". */
	function initFittingTables() {
		const root = document.querySelector( '.ecomai-admin-content' );
		if ( ! root || typeof ResizeObserver === 'undefined' ) return;

		const SELECTOR = 'table:not(.ecomai-table-conversations):not([data-ecomai-fit="off"])';
		const observed = new WeakSet();
		let queued     = false;

		function labelCells( table ) {
			const headRow = table.querySelector( 'thead tr:last-of-type' ) || table.querySelector( 'tr' );
			if ( ! headRow || ! headRow.querySelector( 'th' ) ) return;
			const labels = [];
			headRow.querySelectorAll( 'th, td' ).forEach( th => {
				const span = parseInt( th.getAttribute( 'colspan' ) || '1', 10 ) || 1;
				const text = ( th.textContent || '' ).replace( /\s+/g, ' ' ).trim();
				for ( let i = 0; i < span; i++ ) labels.push( text );
			} );
			table.querySelectorAll( 'tbody tr, tfoot tr' ).forEach( tr => {
				let col = 0;
				Array.prototype.forEach.call( tr.children, cell => {
					const span = parseInt( cell.getAttribute( 'colspan' ) || '1', 10 ) || 1;
					if ( span === 1 && labels[ col ] && ! cell.hasAttribute( 'data-label' ) ) {
						cell.setAttribute( 'data-label', labels[ col ] );
					}
					col += span;
				} );
			} );
		}

		function tooWide( table ) {
			const box = table.parentElement;
			if ( ! box ) return false;
			const cs    = getComputedStyle( box );
			const inner = box.clientWidth - ( parseFloat( cs.paddingLeft ) || 0 ) - ( parseFloat( cs.paddingRight ) || 0 );
			return table.offsetWidth > inner + 1;
		}

		function fit( table ) {
			if ( ! table.offsetParent && ! table.getClientRects().length ) return; // Hidden: checked again when shown.
			table.classList.remove( 'ecomai-table-fit--wrap', 'ecomai-table-fit--stacked' );
			if ( ! tooWide( table ) ) return;
			table.classList.add( 'ecomai-table-fit--wrap' );
			if ( ! tooWide( table ) ) return;
			labelCells( table );
			table.classList.add( 'ecomai-table-fit--stacked' );
		}

		const resizeObserver = new ResizeObserver( () => schedule() );

		function run() {
			queued = false;
			root.querySelectorAll( SELECTOR ).forEach( table => {
				if ( ! observed.has( table ) && table.parentElement ) {
					observed.add( table );
					resizeObserver.observe( table.parentElement );
				}
				fit( table );
			} );
		}

		function schedule() {
			if ( queued ) return;
			queued = true;
			window.requestAnimationFrame( run );
		}

		// Tables drawn or redrawn by the screens' own scripts.
		new MutationObserver( schedule ).observe( root, { childList: true, subtree: true } );
		window.addEventListener( 'resize', schedule );
		run();
	}

	/* =========================================================
	   Dark Mode Toggle
	========================================================= */

	function initDarkMode() {
		const btn = document.getElementById( 'ecomai-dark-mode-toggle' );
		if ( ! btn ) return;

		// v2.8.88 — State-aware tooltip + aria-pressed. The button's
		// title + aria-label tell the admin what clicking will do RIGHT
		// NOW (per the v2.8.88 design choice — option B from the spec
		// conversation). Standard convention on iOS/macOS/GitHub etc.
		// i18n strings come from ECOMAI_Admin.i18n with safe fallbacks.
		const i18n = ( window.ECOMAI_Admin && ECOMAI_Admin.i18n ) || {};
		const strSwitchToDark  = i18n.darkModeSwitchToDark  || ecomaiT( 'Switch to dark mode' );
		const strSwitchToLight = i18n.darkModeSwitchToLight || ecomaiT( 'Switch to light mode' );

		const syncTooltip = () => {
			const wrapper = document.getElementById( 'ecomai-admin-wrapper' );
			if ( ! wrapper ) return;
			const isDark = wrapper.classList.contains( 'ecomai-dark' );
			// The button is a role="switch" with a visible "Dark mode"
			// label: aria-checked carries the state, the title says what a
			// click will do.
			const tip = isDark ? strSwitchToLight : strSwitchToDark;
			btn.setAttribute( 'title', tip );
			if ( btn.getAttribute( 'role' ) === 'switch' ) {
				btn.setAttribute( 'aria-checked', isDark ? 'true' : 'false' );
			} else {
				btn.setAttribute( 'aria-label', tip );
				btn.setAttribute( 'aria-pressed', isDark ? 'true' : 'false' );
			}
		};
		// Sync once on init — respects the early script at the top of
		// the wrapper that pre-applied .ecomai-dark from localStorage before
		// admin.js even ran, so the very first paint of the tooltip
		// matches reality.
		syncTooltip();

		btn.addEventListener( 'click', () => {
			const wrapper = document.getElementById( 'ecomai-admin-wrapper' );
			if ( ! wrapper ) return;

			// v2.8.107 — Smooth color transition during dark/light
			// flip. Pre-v2.8.107 the toggle was instant and was harsh on the
			// eye because every surface, text, border,
			// and SVG color flipped in one paint frame. Apply a temporary
			// class .ecomai-dark-mode-transitioning that sets a 0.9s ease
			// transition on background-color / color / border-color /
			// box-shadow / fill / stroke for everything inside the wrapper
			// AND on body-mounted overlays. Remove the class after 950ms
			// so subsequent in-page state changes (e.g. button hover,
			// dropdown opens) keep their normal fast feel — the transition
			// is opt-in for the dark-mode flip moment only.
			//
			// 0.9s matches the v2.8.88 sun/moon pill toggle's internal
			// animation duration so the visual change is in lockstep with
			// the toggle's slide animation.
			const TRANSITION_MS = 900;
			document.body.classList.add( 'ecomai-dark-mode-transitioning' );
			wrapper.classList.add( 'ecomai-dark-mode-transitioning' );

			const isDark = wrapper.classList.toggle( 'ecomai-dark' );
			localStorage.setItem( 'ecomai_dark_mode', isDark ? '1' : '0' );

			// v2.8.88 — Update tooltip + aria-pressed in lockstep with the
			// class change so screen readers announce the new state and
			// hover tooltips show what clicking will now do.
			syncTooltip();

			// v2.8.16 — Sync the new dark-mode state onto any body-mounted
			// overlays that might be open right now (ecomaiConfirm, etc.).
			// They live OUTSIDE #ecomai-admin-wrapper so
			// their .ecomai-dark class doesn't propagate from the wrapper —
			// we have to copy it onto each overlay individually. This
			// handles the rare edge case where the admin flips dark mode
			// while a modal is already visible.
			[
				'ecomai-global-confirm',
			].forEach( id => {
				const el = document.getElementById( id );
				if ( el ) {
					el.classList.add( 'ecomai-dark-mode-transitioning' );
					ecomaiSyncDarkMode( el );
				}
			} );

			// Remove the transition class after the animation completes so
			// subsequent state changes don't carry the slow transition.
			setTimeout( () => {
				document.body.classList.remove( 'ecomai-dark-mode-transitioning' );
				wrapper.classList.remove( 'ecomai-dark-mode-transitioning' );
				[
					'ecomai-global-confirm',
				].forEach( id => {
					const el = document.getElementById( id );
					if ( el ) el.classList.remove( 'ecomai-dark-mode-transitioning' );
				} );
			}, TRANSITION_MS + 50 );
		} );
	}

	/**
	 * Chart colours.
	 *
	 * Reads the localized ecomaiChartColors object (from class-ecomai-admin.php's
	 * wp_localize_script call) and injects every value into the :root element
	 * as a CSS custom property. This means every CSS rule that references
	 * --ecomai-chart-trend-positive, --ecomai-chart-heatmap-N
	 * picks up the user's saved colors automatically — no per-rule overrides.
	 *
	 * Idempotent: safe to call multiple times. The first call populates the
	 * variables before the first paint of any chart; subsequent calls (after
	 * the user saves new colors via AJAX) update them live without a reload.
	 */
	function injectChartColors() {
		if ( typeof window.ecomaiChartColors === 'undefined' || ! window.ecomaiChartColors ) return;
		const root = document.documentElement;
		const c    = window.ecomaiChartColors;

		if ( c.trend_positive ) {
			root.style.setProperty( '--ecomai-chart-trend-positive', c.trend_positive );
		}
		if ( c.trend_escalation ) {
			root.style.setProperty( '--ecomai-chart-trend-escalation', c.trend_escalation );
		}
		if ( Array.isArray( c.heatmap_hourly ) ) {
			for ( let i = 0; i < c.heatmap_hourly.length && i < 5; i++ ) {
				root.style.setProperty( '--ecomai-chart-heatmap-' + ( i + 1 ), c.heatmap_hourly[ i ] );
			}
		}
	}
	// Expose for the settings page so it can re-inject after a successful save
	// (the colors flow through the AJAX response so we update live without a
	// page reload — see settings-design.php form submit handler).
	window.ecomaiInjectChartColors = injectChartColors;

	// Helpers this script lends to the screen scripts (admin/assets/screens/*.js). Each screen
	// script is loaded only on its own screen (ECOMAI_Admin::enqueue_assets()) and hands back its
	// start functions, which the start-up sequence below calls in their usual order.
	const screenKit = { ajax, cleanFileNameForTitle, ecomaiAdminText, ecomaiConfirm, ecomaiT, escapeHtml, reloadSnippets, saveCollapseState, setApiStatus, toast, updateContrastBadges, updateLivePreview };

	document.addEventListener( 'DOMContentLoaded', () => {
		// The start functions of this screen's own script (admin/assets/screens/), if it has one.
		const screen = {};
		( window.ecomaiAdminScreens || [] ).forEach( make => Object.assign( screen, make( screenKit ) || {} ) );
		injectChartColors();
		initDarkMode();
		initSliders();
		initAccordions();
		screen.initTestConnection?.();
		screen.initProviderCards?.();
		screen.initSaveApiKey?.();
		initSaveForms();
		screen.initSortableStarters?.();
		screen.initDocumentUpload?.();
		screen.initDocuments?.();
		screen.initSnippets?.();
		screen.initDesignPreview?.();
		screen.initDesignControls?.();
		screen.initConversations?.();
		screen.initClearCache?.();
		screen.initDashboardActions?.();
		screen.initTestEscalation?.();
		initMobileMenu();
		initLocalTimeFormatting();
		initFittingTables();

		// Sync bell mute buttons to current sessionStorage state so the
		// pressed state is reflected on first paint. Pages that drop a
		// .ecomai-admin-chime-mute button into their markup (Conversations)
		// get correct visuals without
		// per-page wiring.
		if ( window.ecomaiSyncChimeMuteButtons ) window.ecomaiSyncChimeMuteButtons();

		// Start global escalation sound polling (runs on ALL admin pages).
		startGlobalEscalationPolling();

		// Start conversations table polling (only runs on conversations page).
		startConversationsPolling();

		if ( document.getElementById( 'ecomai-api-live-status' ) ) {
			checkApiStatus();
		}
	} );

} )();


/* Side menu: the pin keeps it open, or lets it fold to a strip of icons (see "Side menu as a rail" in admin.css). */
( function () {
	'use strict';
	function ready( fn ) {
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}
	ready( function () {
		var wrap = document.getElementById( 'ecomai-admin-wrapper' );
		var pin  = document.getElementById( 'ecomai-rail-pin' );
		if ( ! wrap || ! pin ) {
			return;
		}
		function paint() {
			var pinned = ! wrap.classList.contains( 'ecomai-rail' );
			var label  = pin.getAttribute( pinned ? 'data-label-unpin' : 'data-label-pin' ) || '';
			pin.setAttribute( 'aria-pressed', pinned ? 'true' : 'false' );
			pin.setAttribute( 'title', label );
			pin.setAttribute( 'aria-label', label );
		}
		paint();
		pin.addEventListener( 'click', function () {
			var pinned = wrap.classList.toggle( 'ecomai-rail' ) === false;
			try {
				window.localStorage.setItem( 'ecomai_menu_pinned', pinned ? '1' : '0' );
			} catch ( e ) { /* private window: the choice lasts for this page only */ }
			paint();
			if ( ! pinned ) {
				pin.blur(); // so the menu folds as soon as the pointer leaves, not only when focus moves on
			}
			// The page gained or lost width: let charts, tabs and tables measure again once the menu has settled.
			window.setTimeout( function () {
				window.dispatchEvent( new Event( 'resize' ) );
			}, 420 );
		} );
	} );
}() );

// "Take Over" button of a conversation row, including rows redrawn by the list refresh.
document.addEventListener( 'click', function ( e ) {
	var btn = e.target && e.target.closest ? e.target.closest( '.ecomai-takeover-conv' ) : null;
	if ( ! btn || 'function' !== typeof window.ecomaiTakeoverConversation ) {
		return;
	}
	e.preventDefault();
	window.ecomaiTakeoverConversation( btn );
} );
