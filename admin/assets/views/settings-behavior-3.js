/* Auto-save every Behavior page toggle. Walks every input rendered by ecomai_render_behavior_toggle()
   (identified by the `data-ecomai-bh-key` attribute carrying the option key)
   and wires it through window.ecomaiToggleAutoSave. New toggles added via
   the helper get auto-save automatically — no per-toggle JS needed. */
(function() {
	function initBehaviorAutoSave() {
		if ( typeof window.ecomaiToggleAutoSave !== 'function' ) return;
		document.querySelectorAll( 'input[data-ecomai-bh-key]' ).forEach( function( el ) {
			var optKey = el.getAttribute( 'data-ecomai-bh-key' );
			if ( ! optKey || ! el.id ) return;
			window.ecomaiToggleAutoSave( el.id, optKey );
		} );
	}
	// admin.js is enqueued in the footer, so
	// this inline script runs before window.ecomaiToggleAutoSave is defined. Defer
	// to DOMContentLoaded — at which point admin.js has executed and exposed
	// the helper. readyState fallback handles the case where the listener is
	// added after DOMContentLoaded has already fired.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initBehaviorAutoSave );
	} else {
		initBehaviorAutoSave();
	}
})();
