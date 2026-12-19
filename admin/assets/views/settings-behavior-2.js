/*
 * v2.8.42 — Sync Escalation card body visibility with master toggle.
 * Adds/removes `is-master-off` class on the parent card the moment admin
 * flips the master toggle. PHP renders the initial class state on page
 * load; this just keeps it in sync after toggles.
 */
(function() {
	function initEscalationCollapse() {
		var master = document.getElementById( 'ecomai-escalation-enabled' );
		var card   = document.querySelector( '.ecomai-card--escalation' );
		if ( ! master || ! card ) return;
		master.addEventListener( 'change', function() {
			card.classList.toggle( 'is-master-off', ! master.checked );
		} );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initEscalationCollapse );
	} else {
		initEscalationCollapse();
	}
})();
