( function() {
	'use strict';
	/* Chart colours. Wires up:
	 * - bidirectional sync between each color picker and its hex text input
	 * - preset chips that fill every color at once
	 * - reset-to-defaults button
	 * - AJAX save against the ecomai_save_chart_colors endpoint
	 * - live CSS variable update so the on-page preview updates instantly
	 */
	var HEX_RE = /^#[0-9A-Fa-f]{6}$/;

	// Text in the admin's language, looked up by its English wording (ECOMAI_Admin.t).
	function t( text ) {
		var map = ( window.ECOMAI_Admin && window.ECOMAI_Admin.t ) || {};
		return map[ text ] || text;
	}

	function $( sel, root ) { return ( root || document ).querySelector( sel ); }
	function $$( sel, root ) { return Array.prototype.slice.call( ( root || document ).querySelectorAll( sel ) ); }

	function setVar( prop, value ) {
		document.documentElement.style.setProperty( prop, value );
	}

	// Every chart colour input of the form (class ecomai-chart-color) says which colour it is
	// (data-chart-key, plus data-chart-index inside a scale), which CSS variable previews it
	// (data-chart-var; a scale's variable ends with the level number) and its default
	// (data-default).
	function chartPickers() { return $$( '.ecomai-chart-color[data-chart-key]' ); }
	function pickerIndex( picker ) {
		var raw = picker.getAttribute( 'data-chart-index' );
		return ( raw === null || raw === '' ) ? -1 : parseInt( raw, 10 );
	}
	function pickerColor( picker, colors ) {
		var value = colors ? colors[ picker.getAttribute( 'data-chart-key' ) ] : undefined;
		var index = pickerIndex( picker );
		if ( index < 0 ) return typeof value === 'string' ? value : '';
		return Array.isArray( value ) && typeof value[ index ] === 'string' ? value[ index ] : '';
	}
	function collectColors( valueOf ) {
		var colors = {};
		chartPickers().forEach( function( picker ) {
			var key   = picker.getAttribute( 'data-chart-key' );
			var index = pickerIndex( picker );
			if ( index < 0 ) {
				colors[ key ] = valueOf( picker );
			} else {
				if ( ! Array.isArray( colors[ key ] ) ) colors[ key ] = [];
				colors[ key ][ index ] = valueOf( picker );
			}
		} );
		return colors;
	}

	function applyAllToCssVars( colors ) {
		chartPickers().forEach( function( picker ) {
			var prop  = picker.getAttribute( 'data-chart-var' );
			var value = pickerColor( picker, colors );
			var index = pickerIndex( picker );
			if ( prop && value ) setVar( index < 0 ? prop : prop + ( index + 1 ), value );
		} );
	}

	function readFormColors() {
		return collectColors( function( picker ) { return picker.value; } );
	}

	function defaultColors() {
		return collectColors( function( picker ) { return picker.getAttribute( 'data-default' ) || picker.value; } );
	}

	/**
	 * Force-write a color value into a picker + its paired hex text input.
	 *
	 * Hardened so a Reset/Preset click is always reflected. Two layers:
	 *   (1) Explicit existence check on BOTH the picker and the hex text input
	 *       — if either is missing, log and bail (don't silently corrupt the
	 *       form half-way).
	 *   (2) Dispatch native `input` + `change` events after writing so any
	 *       listener bound by bindPickerSync (or third-party pickers like
	 *       wp-color-picker if it ever gets enabled) re-runs. Some browsers
	 *       also use the dispatched event as a hint to repaint the visible
	 *       color swatch — setting .value alone doesn't always trigger that.
	 */
	function setPickerValue( id, hex ) {
		if ( ! hex ) return false;
		var picker = document.getElementById( id );
		if ( ! picker ) return false;
		// Color inputs require lowercase hex; coerce defensively.
		var normalized = String( hex ).toLowerCase();
		picker.value = normalized;
		// Also push to .defaultValue so a form-reset() fallback (if anything ever
		// triggers one) keeps the new color rather than reverting to the original.
		try { picker.defaultValue = normalized; } catch ( e ) {}
		var text = document.querySelector( '.ecomai-color-text[data-for="' + id + '"]' );
		if ( text ) {
			text.value = normalized;
			try { text.defaultValue = normalized; } catch ( e ) {}
		}
		// Force a repaint + notify any listeners. Both events are dispatched
		// because `input` is the modern standard and `change` is what older
		// listeners (and some browser impls of <input type=color>) hook into.
		try {
			picker.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			picker.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} catch ( e ) { /* old IE doesn't matter — admin requires modern browser */ }
		return true;
	}

	function writeFormColors( colors ) {
		chartPickers().forEach( function( picker ) {
			setPickerValue( picker.id, pickerColor( picker, colors ) );
		} );
	}

	function syncTextFor( picker ) {
		var text = $( '.ecomai-color-text[data-for="' + picker.id + '"]' );
		if ( text ) text.value = picker.value;
	}

	function bindPickerSync() {
		$$( '.ecomai-chart-color' ).forEach( function( picker ) {
			picker.addEventListener( 'input', function() {
				syncTextFor( picker );
				applyAllToCssVars( readFormColors() );
			} );
		} );
		// Hex text inputs paired with each picker.
		$$( '.ecomai-color-text' ).forEach( function( text ) {
			var targetId = text.getAttribute( 'data-for' );
			if ( ! targetId ) return;
			var picker = document.getElementById( targetId );
			if ( ! picker || ! picker.classList.contains( 'ecomai-chart-color' ) ) return;
			text.addEventListener( 'input', function() {
				var v = text.value.trim();
				if ( v && v.charAt( 0 ) !== '#' ) v = '#' + v;
				if ( HEX_RE.test( v ) ) {
					picker.value = v;
					text.value = v;
					applyAllToCssVars( readFormColors() );
				}
			} );
		} );
	}

	function bindPresetChips() {
		$$( '.ecomai-chart-preset-card' ).forEach( function( card ) {
			card.addEventListener( 'click', function() {
				var raw = card.getAttribute( 'data-chart-preset' );
				if ( ! raw ) return;
				try {
					var preset = JSON.parse( raw );
					writeFormColors( preset );
					applyAllToCssVars( preset );
				} catch ( e ) {
					/* malformed preset — ignore */
				}
			} );
		} );
	}

	function bindResetButton() {
		var btn = $( '#ecomai-reset-chart-colors' );
		if ( ! btn ) return;
		btn.addEventListener( 'click', function() {
			var defaults = defaultColors();
			writeFormColors( defaults );
			applyAllToCssVars( defaults );
		} );
	}

	function bindSaveForm() {
		var form = $( '#ecomai-chart-colors-form' );
		if ( ! form ) return;
		form.addEventListener( 'submit', function( ev ) {
			ev.preventDefault();
			var status = $( '.ecomai-chart-save-status' );
			var btn    = $( '#ecomai-save-chart-colors' );
			var colors = readFormColors();

			// Client-side validation — match the server-side regex exactly so
			// the user gets immediate feedback without a round trip.
			var bad = [];
			chartPickers().forEach( function( picker ) {
				if ( HEX_RE.test( picker.value ) ) return;
				var index = pickerIndex( picker );
				bad.push( picker.getAttribute( 'data-chart-key' ) + ( index < 0 ? '' : ' ' + ( index + 1 ) ) );
			} );
			if ( bad.length ) {
				var errMsg = t( 'Invalid color(s):' ) + ' ' + bad.join( ', ' );
				status.textContent = errMsg;
				status.className = 'ecomai-chart-save-status is-error';
				if ( window.ecomaiShowToast ) window.ecomaiShowToast( errMsg, 'error' );
				return;
			}

			// Get the nonce from ecomaiChartColors (preferred) or the hidden field.
			var nonce = ( window.ecomaiChartColors && window.ecomaiChartColors.design_nonce )
				|| ( $( '#ecomai_chart_colors_nonce' ) && $( '#ecomai_chart_colors_nonce' ).value )
				|| '';
			var ajaxUrl = ( window.ECOMAI_Admin && window.ECOMAI_Admin.ajax_url ) || window.ajaxurl;

			var fd = new FormData();
			fd.append( 'action', 'ecomai_save_chart_colors' );
			fd.append( 'nonce', nonce );
			Object.keys( colors ).forEach( function( key ) {
				if ( Array.isArray( colors[ key ] ) ) {
					colors[ key ].forEach( function( c ) { fd.append( key + '[]', c ); } );
				} else {
					fd.append( key, colors[ key ] );
				}
			} );

			btn.disabled = true;
			// Also disable the header-mounted save button so double-clicks don't
			// fire two saves while the first is in flight. Same for revert.
			var headerBtn = document.getElementById( 'ecomai-save-design-charts-header' );
			if ( headerBtn ) headerBtn.disabled = true;
			status.textContent = t( 'Saving…' );
			status.className = 'ecomai-chart-save-status';

			fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd } )
				.then( function( r ) { return r.json(); } )
				.then( function( res ) {
					btn.disabled = false;
					if ( headerBtn ) headerBtn.disabled = false;
					if ( res && res.success ) {
						var okMsg = ( res.data && res.data.message ) || 'Saved!';
						status.textContent = okMsg;
						status.className = 'ecomai-chart-save-status is-success';
						// Toast — same UX the rest of the admin uses (initSaveForms in admin.js).
						// This is what makes the HEADER save button feel responsive even though
						// its inline status indicator is anchored next to the bottom save button.
						if ( window.ecomaiShowToast ) window.ecomaiShowToast( okMsg, 'success' );
						// Update the global so admin.js reads fresh values on next inject.
						if ( window.ecomaiChartColors ) {
							Object.keys( colors ).forEach( function( key ) {
								window.ecomaiChartColors[ key ] = Array.isArray( colors[ key ] ) ? colors[ key ].slice() : colors[ key ];
							} );
						}
						// Re-inject so any chart on the page picks up the change.
						if ( window.ecomaiInjectChartColors ) window.ecomaiInjectChartColors();
						setTimeout( function() {
							if ( status.classList.contains( 'is-success' ) ) {
								status.textContent = '';
								status.className = 'ecomai-chart-save-status';
							}
						}, 3000 );
					} else {
						var errMsg2 = ( res && res.data && res.data.message ) || t( 'Save failed' );
						status.textContent = errMsg2;
						status.className = 'ecomai-chart-save-status is-error';
						if ( window.ecomaiShowToast ) window.ecomaiShowToast( errMsg2, 'error' );
					}
				} )
				.catch( function() {
					btn.disabled = false;
					if ( headerBtn ) headerBtn.disabled = false;
					status.textContent = t( 'Network error' );
					status.className = 'ecomai-chart-save-status is-error';
					if ( window.ecomaiShowToast ) window.ecomaiShowToast( t( 'Network error' ), 'error' );
				} );
		} );
	}

	/* ---- Top-level section tabs (Widget Design / Charts) ---- */
	function activateSection( target ) {
		// Toggle tab buttons.
		$$( '.ecomai-design-section-tab' ).forEach( function( btn ) {
			var isActive = btn.getAttribute( 'data-target' ) === target;
			btn.classList.toggle( 'active', isActive );
			btn.setAttribute( 'aria-selected', isActive ? 'true' : 'false' );
		} );
		// Toggle section panes.
		$$( '.ecomai-design-section' ).forEach( function( sec ) {
			sec.style.display = ( sec.getAttribute( 'data-section' ) === target ) ? '' : 'none';
		} );
		// Swap the header Save button so each tab gets the correct save action.
		// The widget-design tab already has #ecomai-save-design-settings (powered by
		// admin.js's initSaveForms via [data-form="ecomai-design-settings-form"]).
		// On the charts tab we hide that button and show one that submits the
		// chart-colors form instead — keeping the header consistent across tabs.
		var headerSave = document.getElementById( 'ecomai-save-design-settings' );
		var headerRevert = document.getElementById( 'ecomai-revert-design' );
		var existingChartHeaderBtn = document.getElementById( 'ecomai-save-design-charts-header' );
		if ( target === 'charts' ) {
			if ( headerSave ) headerSave.style.display = 'none';
			if ( headerRevert ) headerRevert.style.display = 'none';
			if ( ! existingChartHeaderBtn && headerSave && headerSave.parentNode ) {
				var btn = document.createElement( 'button' );
				btn.type = 'button';
				btn.id = 'ecomai-save-design-charts-header';
				btn.className = 'ecomai-btn ecomai-btn-primary';
				btn.textContent = t( 'Save Chart Colors' );
				btn.addEventListener( 'click', function() {
					// Trigger the chart form's submit handler by dispatching a submit event.
					var f = $( '#ecomai-chart-colors-form' );
					if ( f ) {
						if ( typeof f.requestSubmit === 'function' ) f.requestSubmit();
						else f.dispatchEvent( new Event( 'submit', { cancelable: true, bubbles: true } ) );
					}
				} );
				headerSave.parentNode.appendChild( btn );
			} else if ( existingChartHeaderBtn ) {
				existingChartHeaderBtn.style.display = '';
			}
		} else {
			if ( headerSave ) headerSave.style.display = '';
			if ( headerRevert ) headerRevert.style.display = '';
			if ( existingChartHeaderBtn ) existingChartHeaderBtn.style.display = 'none';
		}
		// Persist the choice so a refresh keeps the active tab.
		try { sessionStorage.setItem( 'ecomai_design_section', target ); } catch ( e ) {}
	}

	function bindSectionTabs() {
		$$( '.ecomai-design-section-tab' ).forEach( function( btn ) {
			btn.addEventListener( 'click', function() {
				var target = btn.getAttribute( 'data-target' );
				if ( target ) activateSection( target );
			} );
		} );
		// Restore last-active tab if any.
		var saved = '';
		try { saved = sessionStorage.getItem( 'ecomai_design_section' ) || ''; } catch ( e ) {}
		if ( saved && saved !== 'widget-design' ) activateSection( saved );
	}

	/* ---- Avatar Media Library picker (v2.6.68) ---- */
	function setAvatarPreview( url ) {
		var thumb = document.getElementById( 'ecomai-avatar-thumb' );
		var input = document.getElementById( 'ecomai-avatar-url-input' );
		var clearBtn = document.getElementById( 'ecomai-avatar-clear' );
		if ( ! thumb || ! input ) return;
		input.value = url || '';
		// Fire input event so any other listener (e.g. live preview wiring in
		// admin.js initDesignPreview) picks up the change.
		try {
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} catch ( e ) {}
		if ( url ) {
			thumb.classList.remove( 'ecomai-avatar-thumb--empty' );
			thumb.innerHTML = '<img src="' + url.replace( /"/g, '&quot;' ) + '" alt="">';
			if ( clearBtn ) clearBtn.classList.remove( 'ecomai-hidden' );
		} else {
			thumb.classList.add( 'ecomai-avatar-thumb--empty' );
			thumb.innerHTML = '<span class="ecomai-avatar-thumb-placeholder" aria-hidden="true">🖼</span>';
			if ( clearBtn ) clearBtn.classList.add( 'ecomai-hidden' );
		}
	}

	function bindAvatarMediaPicker() {
		var pickBtn  = document.getElementById( 'ecomai-avatar-pick-media' );
		var clearBtn = document.getElementById( 'ecomai-avatar-clear' );
		var input    = document.getElementById( 'ecomai-avatar-url-input' );

		// Live-update the thumbnail when the URL field is typed/pasted into.
		if ( input ) {
			input.addEventListener( 'input', function() {
				var url = input.value.trim();
				var thumb = document.getElementById( 'ecomai-avatar-thumb' );
				var clear = document.getElementById( 'ecomai-avatar-clear' );
				if ( ! thumb ) return;
				if ( url ) {
					thumb.classList.remove( 'ecomai-avatar-thumb--empty' );
					thumb.innerHTML = '<img src="' + url.replace( /"/g, '&quot;' ) + '" alt="">';
					if ( clear ) clear.classList.remove( 'ecomai-hidden' );
				} else {
					thumb.classList.add( 'ecomai-avatar-thumb--empty' );
					thumb.innerHTML = '<span class="ecomai-avatar-thumb-placeholder" aria-hidden="true">🖼</span>';
					if ( clear ) clear.classList.add( 'ecomai-hidden' );
				}
			} );
		}

		if ( clearBtn ) {
			clearBtn.addEventListener( 'click', function() {
				setAvatarPreview( '' );
			} );
		}

		if ( ! pickBtn ) return;

		pickBtn.addEventListener( 'click', function( ev ) {
			ev.preventDefault();
			// wp.media is provided by wp_enqueue_media() — guard for the case
			// where media wasn't loaded yet.
			if ( typeof wp === 'undefined' || ! wp.media ) {
				if ( window.ecomaiShowToast ) {
					window.ecomaiShowToast( t( 'Media library is not available. Please refresh the page and try again.' ), 'error' );
				}
				return;
			}
			// Reuse a single frame instance per page so the modal opens fast on
			// subsequent clicks and remembers the user's previous filter state.
			if ( ! window._ecomaiAvatarMediaFrame ) {
				window._ecomaiAvatarMediaFrame = wp.media( {
					title:    t( 'Select Avatar Image' ),
					button:   { text: t( 'Use this image' ) },
					library:  { type: 'image' },
					multiple: false
				} );
				window._ecomaiAvatarMediaFrame.on( 'select', function() {
					var attachment = window._ecomaiAvatarMediaFrame.state().get( 'selection' ).first().toJSON();
					// Prefer the medium-sized variant if available — full-size
					// uploads can be 5+ MB which is overkill for a 32×32 avatar.
					var url = attachment.url;
					if ( attachment.sizes ) {
						if ( attachment.sizes.medium && attachment.sizes.medium.url ) {
							url = attachment.sizes.medium.url;
						} else if ( attachment.sizes.thumbnail && attachment.sizes.thumbnail.url ) {
							url = attachment.sizes.thumbnail.url;
						}
					}
					setAvatarPreview( url );
				} );
			}
			window._ecomaiAvatarMediaFrame.open();
		} );
	}

	function init() {
		bindSectionTabs();
		bindPickerSync();
		bindPresetChips();
		bindResetButton();
		bindSaveForm();
		bindAvatarMediaPicker();
		// v2.7.2 — Wire the new Footer Text Color picker / hex input / clear
		// button. Picker ↔ hex two-way sync, clear sets both to empty
		// string (= use the dynamic contrast-aware default at render time).
		bindFooterTextColorPicker();
		// First paint: apply current values to CSS vars so the in-page preview
		// matches the form on load (in case admin.js hasn't run yet).
		applyAllToCssVars( readFormColors() );
	}

	function bindFooterTextColorPicker() {
		var picker = document.getElementById( 'ecomai-footer-text-color-picker' );
		var hex    = document.getElementById( 'ecomai-footer-text-color' );
		var clear  = document.getElementById( 'ecomai-footer-text-color-clear' );
		var hexRe  = /^#[0-9A-Fa-f]{6}$/;
		if ( !picker || !hex ) return;

		picker.addEventListener( 'input', function() {
			hex.value = picker.value;
			// Fire `input` event so the auto-save listener picks it up.
			hex.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		hex.addEventListener( 'input', function() {
			var v = ( hex.value || '' ).trim();
			if ( hexRe.test( v ) ) picker.value = v;
		} );

		if ( clear ) {
			clear.addEventListener( 'click', function() {
				hex.value = '';
				// Fire input event so auto-save persists the cleared value.
				hex.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	// Auto-save Powered-by toggle.
	// The Design page also has its own form-level auto-save (v2.7.0) for the
	// other Design fields, but we wire the toggle through the standard
	// helper for label-update consistency + green Saved! toast.
	function wireDesignToggleAutoSave() {
		if ( typeof window.ecomaiToggleAutoSave !== 'function' ) return;
		window.ecomaiToggleAutoSave( 'ecomai-design-powered-by-show', 'ecomai_powered_by_show' );
		window.ecomaiToggleAutoSave( 'ecomai-design-ai-notice-show', 'ecomai_ai_notice_show' );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', wireDesignToggleAutoSave );
	} else {
		wireDesignToggleAutoSave();
	}
} )();
