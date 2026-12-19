( function() {
	'use strict';

	var form    = document.getElementById( 'ecomai-design-settings-form' );
	var saveBtn = document.getElementById( 'ecomai-save-design-settings' );
	var status  = document.getElementById( 'ecomai-autosave-status' );
	if ( ! form || ! saveBtn ) return;

	var DEBOUNCE_MS = 700;

	// Text in the admin's language, looked up by its English wording (ECOMAI_Admin.t).
	function t( text ) {
		var map = ( window.ECOMAI_Admin && window.ECOMAI_Admin.t ) || {};
		return map[ text ] || text;
	}
	// admin.js initSaveForms() dispatches `ecomai:settings-saved` only on success.
	// On failure it shows a toast but no event, so we use a fallback timeout
	// to assume failure after this many ms with no success event.
	var FAIL_TIMEOUT_MS = 8000;

	var debounceTimer = null;
	var failureTimer  = null;
	var inFlight      = false;
	var saveQueued    = false;

	function setStatus( state, message ) {
		if ( ! status ) return;
		status.style.display = state === 'idle' ? 'none' : '';
		status.className = 'ecomai-autosave-status ecomai-autosave-status--' + state;
		status.textContent = message || '';
	}

	function fadeStatusIdle() {
		setTimeout( function() {
			// Only fade to idle if we're still in the saved state — don't
			// stomp a new "Saving…" that may have started in the meantime.
			if ( status && status.classList.contains( 'ecomai-autosave-status--saved' ) ) {
				setStatus( 'idle', '' );
			}
		}, 1500 );
	}

	function triggerSave() {
		if ( inFlight ) {
			// Another save is already running — queue one more after it finishes.
			saveQueued = true;
			return;
		}
		inFlight = true;
		setStatus( 'saving', t( 'Saving…' ) );
		// Programmatic click — wires through admin.js initSaveForms()'s
		// existing handler, which does form serialization + AJAX + toast +
		// refreshPreview() + dispatches ecomai:settings-saved. We don't need
		// to duplicate any of that.
		saveBtn.click();
		// Fallback: if no success event arrives within FAIL_TIMEOUT_MS,
		// assume failure and let the user retry by clicking the indicator.
		if ( failureTimer ) clearTimeout( failureTimer );
		failureTimer = setTimeout( function() {
			if ( inFlight ) {
				inFlight = false;
				setStatus( 'failed', '⚠ ' + t( 'Save failed — retry' ) );
			}
		}, FAIL_TIMEOUT_MS );
	}

	function scheduleSave() {
		if ( debounceTimer ) clearTimeout( debounceTimer );
		debounceTimer = setTimeout( triggerSave, DEBOUNCE_MS );
	}

	// Listen for the same input/change events the live preview already uses.
	// We attach SEPARATELY (not by hijacking the existing listener) so that a
	// future refactor of admin.js initDesignPreview() doesn't accidentally
	// remove our auto-save plumbing. The picker emits 'change' on commit
	// (mouseup) AND 'input' on every drag — our debounce handles both
	// correctly: the drag fires many input events that all reset the timer,
	// then 700ms after the user stops dragging we save once.
	form.addEventListener( 'input',  scheduleSave );
	form.addEventListener( 'change', scheduleSave );

	// Listen for save success via the existing ecomai:settings-saved custom event
	// dispatched by initSaveForms() in admin.js.
	document.addEventListener( 'ecomai:settings-saved', function() {
		if ( failureTimer ) { clearTimeout( failureTimer ); failureTimer = null; }
		inFlight = false;
		setStatus( 'saved', t( '✓ Saved' ) );
		fadeStatusIdle();
		if ( saveQueued ) {
			saveQueued = false;
			scheduleSave();
		}
	} );

	// Allow the user to click the failed indicator to retry.
	if ( status ) {
		status.addEventListener( 'click', function() {
			if ( status.classList.contains( 'ecomai-autosave-status--failed' ) ) {
				triggerSave();
			}
		} );
	}
} )();
