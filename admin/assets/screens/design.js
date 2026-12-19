/* Admin script of one screen: Design.
   Loaded on that screen only, after admin/assets/admin.js, which calls the start functions returned
   below at their usual place in its start-up sequence (see the screenKit there). */
window.ecomaiAdminScreens = window.ecomaiAdminScreens || [];
window.ecomaiAdminScreens.push( function ( kit ) {
	'use strict';
	const { updateLivePreview, updateContrastBadges, toast, ecomaiT } = kit;


	/* =========================================================
	   Design Tab — Live Preview
	========================================================= */

	/* =========================================================
	   Design Preview — live in-page fake widget
	========================================================= */

	// Captured initial form state for the "Revert Changes" button.
	let designInitialState = null;

	function initDesignPreview() {
		const form = document.getElementById( 'ecomai-design-settings-form' );
		if ( ! form ) return;

		const fake = document.getElementById( 'ecomai-fake-widget' );
		if ( ! fake ) return;

		// Snapshot initial form values for the Revert button.
		designInitialState = captureDesignFormState();

		// Run once to sync preview with current form state.
		updateLivePreview();
		updateContrastBadges();

		// Every form input drives the preview in real time.
		form.addEventListener( 'input',  () => { updateLivePreview(); updateContrastBadges(); } );
		form.addEventListener( 'change', () => { updateLivePreview(); updateContrastBadges(); } );

		// Presets — click to populate the whole form and re-preview.
		// v2.7.1 — Removed the "Preset applied — click Save Settings to publish"
		// toast. With v2.7.0 auto-save active on this page, the preset click
		// triggers `ecomai:settings-saved` shortly after the form values change,
		// which fires the canonical "Settings saved." toast via
		// initSaveForms() (admin.js line ~545). The two toasts together were
		// redundant AND misleading (the first told users to click Save when
		// auto-save was already handling it). Letting auto-save speak for
		// itself is cleaner. If auto-save ever gets disabled on this page,
		// users would get no toast on preset click — at which point we'd
		// need to restore something here, but right now it's strictly
		// redundant.
		document.querySelectorAll( '.ecomai-preset-card' ).forEach( card => {
			card.addEventListener( 'click', e => {
				e.preventDefault();
				let preset;
				try { preset = JSON.parse( card.dataset.preset ); } catch ( err ) { return; }
				applyDesignPreset( preset );
				document.querySelectorAll( '.ecomai-preset-card' ).forEach( c => c.classList.remove( 'active' ) );
				card.classList.add( 'active' );
			} );
		} );

		// Device toggle (desktop / mobile).
		document.querySelectorAll( '.ecomai-device-btn' ).forEach( btn => {
			btn.addEventListener( 'click', () => {
				document.querySelectorAll( '.ecomai-device-btn' ).forEach( b => b.classList.remove( 'active' ) );
				btn.classList.add( 'active' );
				const frame = document.getElementById( 'ecomai-preview-frame' );
				if ( frame ) frame.dataset.device = btn.dataset.device;
			} );
		} );

		// State tabs (open / closed / typing).
		document.querySelectorAll( '.ecomai-state-tab' ).forEach( tab => {
			tab.addEventListener( 'click', () => {
				document.querySelectorAll( '.ecomai-state-tab' ).forEach( t => t.classList.remove( 'active' ) );
				tab.classList.add( 'active' );
				setPreviewState( tab.dataset.state );
			} );
		} );

		// Let the user click the fake FAB to toggle open/closed.
		const fab   = document.getElementById( 'ecomai-fw-fab' );
		const close = fake.querySelector( '.ecomai-fw-close' );
		if ( fab )   fab.addEventListener( 'click',  () => setPreviewState( 'open' ) );
		if ( close ) close.addEventListener( 'click', () => setPreviewState( 'closed' ) );

		// Revert Changes button.
		const revertBtn = document.getElementById( 'ecomai-revert-design' );
		if ( revertBtn ) {
			revertBtn.addEventListener( 'click', e => {
				e.preventDefault();
				if ( ! designInitialState ) return;
				restoreDesignFormState( designInitialState );
				updateLivePreview();
				updateContrastBadges();
				toast( ecomaiT( 'Changes reverted.' ), 'success' );
			} );
		}
	}

	/**
	 * Set which state the fake widget shows (open / closed / typing).
	 */
	function setPreviewState( state ) {
		const fake = document.getElementById( 'ecomai-fake-widget' );
		if ( ! fake ) return;
		fake.dataset.state = state === 'closed' ? 'closed' : 'open';

		const typingRow = fake.querySelector( '.ecomai-fw-typing-row' );
		if ( typingRow ) {
			typingRow.style.display = state === 'typing' ? '' : 'none';
		}
	}

	/**
	 * Apply a design preset — populates form fields, then re-renders the preview.
	 */
	function applyDesignPreset( preset ) {
		const set = ( sel, val ) => {
			const el = document.querySelector( sel );
			if ( el ) {
				el.value = val;
				el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			}
		};

		set( '#ecomai-primary-color',   preset.primary_color );
		set( '#ecomai-secondary-color', preset.secondary_color );
		set( '#ecomai-bg-color',        preset.bg_color );
		set( '#ecomai-text-color',      preset.text_color );

		// Also sync hex text inputs next to each color picker.
		document.querySelectorAll( '.ecomai-color-text' ).forEach( input => {
			const target = document.getElementById( input.dataset.for );
			if ( target ) input.value = target.value;
		} );

		// Border radius (radio pill).
		const radiusRadio = document.querySelector( `[name="settings[ecomai_border_radius]"][value="${preset.border_radius}"]` );
		if ( radiusRadio ) {
			radiusRadio.checked = true;
			document.querySelectorAll( '[name="settings[ecomai_border_radius]"]' ).forEach( r => {
				r.closest( '.ecomai-radio-pill' )?.classList.toggle( 'selected', r.checked );
			} );
		}

		// Animation (radio pill).
		const animRadio = document.querySelector( `[name="settings[ecomai_animation]"][value="${preset.animation}"]` );
		if ( animRadio ) {
			animRadio.checked = true;
			document.querySelectorAll( '[name="settings[ecomai_animation]"]' ).forEach( r => {
				r.closest( '.ecomai-radio-pill' )?.classList.toggle( 'selected', r.checked );
			} );
		}

		// Theme tab — presets lock to "custom" so their colors actually take effect.
		if ( preset.theme ) {
			document.querySelectorAll( '.ecomai-theme-tab' ).forEach( t => {
				t.classList.toggle( 'active', t.dataset.theme === preset.theme );
			} );
			const hidden = document.getElementById( 'ecomai-theme-value' );
			if ( hidden ) hidden.value = preset.theme;
		}

		updateLivePreview();
		updateContrastBadges();
	}

	/**
	 * Capture the current state of all design form inputs (for Revert).
	 */
	function captureDesignFormState() {
		const form = document.getElementById( 'ecomai-design-settings-form' );
		if ( ! form ) return null;
		const state = {};
		form.querySelectorAll( 'input, select, textarea' ).forEach( el => {
			const key = el.name || el.id;
			if ( ! key ) return;
			if ( el.type === 'checkbox' || el.type === 'radio' ) {
				state[ el.name + '|' + el.value ] = el.checked;
			} else {
				state[ key ] = el.value;
			}
		} );
		// Also capture the theme hidden input.
		const themeHidden = document.getElementById( 'ecomai-theme-value' );
		if ( themeHidden ) state[ '__theme' ] = themeHidden.value;
		return state;
	}

	/**
	 * Restore form inputs to a previously-captured state.
	 */
	function restoreDesignFormState( state ) {
		const form = document.getElementById( 'ecomai-design-settings-form' );
		if ( ! form || ! state ) return;
		form.querySelectorAll( 'input, select, textarea' ).forEach( el => {
			const key = el.name || el.id;
			if ( ! key ) return;
			if ( el.type === 'checkbox' || el.type === 'radio' ) {
				const k = el.name + '|' + el.value;
				if ( k in state ) el.checked = !! state[ k ];
			} else if ( key in state ) {
				el.value = state[ key ];
			}
		} );

		// Restore theme tabs active state.
		if ( state[ '__theme' ] !== undefined ) {
			const themeHidden = document.getElementById( 'ecomai-theme-value' );
			if ( themeHidden ) themeHidden.value = state[ '__theme' ];
			document.querySelectorAll( '.ecomai-theme-tab' ).forEach( t => {
				t.classList.toggle( 'active', t.dataset.theme === state[ '__theme' ] );
			} );
		}

		// Resync .selected classes on radio pills and position cards.
		document.querySelectorAll( '.ecomai-radio-pill input[type="radio"]' ).forEach( r => {
			r.closest( '.ecomai-radio-pill' )?.classList.toggle( 'selected', r.checked );
		} );
		document.querySelectorAll( '.ecomai-position-card input[type="radio"]' ).forEach( r => {
			r.closest( '.ecomai-position-card' )?.classList.toggle( 'selected', r.checked );
		} );

		// Sync hex text inputs next to color pickers.
		document.querySelectorAll( '.ecomai-color-text' ).forEach( input => {
			const target = document.getElementById( input.dataset.for );
			if ( target ) input.value = target.value;
		} );
	}

	/* =========================================================
	   Design Tab — Interactive Controls
	========================================================= */

	function initDesignControls() {
		// --- Position cards (radio labels with .ecomai-position-card) ---
		document.querySelectorAll( '.ecomai-position-card input[type="radio"]' ).forEach( radio => {
			radio.addEventListener( 'change', () => {
				document.querySelectorAll( '.ecomai-position-card' ).forEach( c => c.classList.remove( 'selected' ) );
				radio.closest( '.ecomai-position-card' ).classList.add( 'selected' );
			} );
		} );

		// --- Radio pills (.ecomai-radio-pill) — used by Border Radius, Animation, Avatar ---
		document.querySelectorAll( '.ecomai-radio-pill input[type="radio"]' ).forEach( radio => {
			radio.addEventListener( 'change', () => {
				const group = radio.closest( '.ecomai-radio-pills' ) || radio.closest( '.ecomai-card-body' );
				if ( group ) {
					group.querySelectorAll( '.ecomai-radio-pill' ).forEach( p => p.classList.remove( 'selected' ) );
				}
				radio.closest( '.ecomai-radio-pill' ).classList.add( 'selected' );
			} );
		} );

		// --- Avatar type toggle: show/hide initials vs image rows ---
		document.querySelectorAll( 'input[name="settings[ecomai_avatar_type]"]' ).forEach( radio => {
			radio.addEventListener( 'change', () => {
				const initialsRow = document.getElementById( 'ecomai-avatar-initials-row' );
				const imageRow    = document.getElementById( 'ecomai-avatar-image-row' );
				if ( initialsRow ) initialsRow.classList.toggle( 'ecomai-hidden', radio.value !== 'initials' );
				if ( imageRow )    imageRow.classList.toggle( 'ecomai-hidden', radio.value !== 'image' );
			} );
		} );

		// --- Theme tabs ---
		document.querySelectorAll( '.ecomai-theme-tab' ).forEach( tab => {
			tab.addEventListener( 'click', () => {
				// Update active tab.
				document.querySelectorAll( '.ecomai-theme-tab' ).forEach( t => t.classList.remove( 'active' ) );
				tab.classList.add( 'active' );

				// Update hidden input value.
				const themeValue = tab.dataset.theme;
				const hiddenInput = document.getElementById( 'ecomai-theme-value' );
				if ( hiddenInput ) hiddenInput.value = themeValue;
			} );
		} );

		// --- Color picker sync: text input ↔ color input ---
		document.querySelectorAll( '.ecomai-color-text' ).forEach( textInput => {
			const colorId    = textInput.dataset.for;
			const colorInput = document.getElementById( colorId );
			if ( ! colorInput ) return;

			colorInput.addEventListener( 'input', () => {
				textInput.value = colorInput.value;
			} );

			textInput.addEventListener( 'input', () => {
				if ( /^#[0-9a-fA-F]{6}$/.test( textInput.value ) ) {
					colorInput.value = textInput.value;
				}
			} );
		} );

	}

	return { initDesignPreview, initDesignControls };
} );
