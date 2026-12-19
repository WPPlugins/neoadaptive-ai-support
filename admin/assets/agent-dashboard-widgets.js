/* WordPress dashboard: Live Inbox and Today at a Glance widgets. */
(function(){
	var INBOX_ID   = 'ecomai_live_inbox';
	var GLANCE_ID  = 'ecomai_today_glance';
	var REFRESH_INBOX_MS  = 20000;
	var REFRESH_GLANCE_MS = 120000;

	function ready(fn){ if(document.readyState!=='loading'){fn();}else{document.addEventListener('DOMContentLoaded',fn);} }

	ready(function(){
		var inbox  = document.getElementById( INBOX_ID );
		var glance = document.getElementById( GLANCE_ID );
		if ( !inbox || !glance ) return;

		// Wire up auto-refresh.
		// WordPress defines ajaxurl on every admin screen, where these widgets are shown.
		var ajaxUrl = ( window.ECOMAI_Admin && window.ECOMAI_Admin.ajax_url ) || window.ajaxurl;
		var nonce   = ( window.ecomaiAgentDash && window.ecomaiAgentDash.nonce ) || '';

		function fragmentUrl(part){
			var fd = new FormData();
			fd.append('action','ecomai_agent_dash_refresh');
			fd.append('nonce',nonce);
			fd.append('part',part);
			return fetch(ajaxUrl,{method:'POST',body:fd,credentials:'same-origin'})
				.then(function(r){return r.text();});
		}

		function swap(part, targetId){
			fragmentUrl(part).then(function(html){
				var target = document.getElementById(targetId);
				if ( target ) target.innerHTML = html;
				// Tells other scripts the widget's content was replaced.
				document.dispatchEvent( new CustomEvent( 'ecomai:dashboard-widgets-refreshed', { detail: { part: part } } ) );
			}).catch(function(){});
		}

		// Another script can ask for a refresh: document event "ecomai:dashboard-widgets-refresh",
		// detail.part = "inbox" or "glance".
		document.addEventListener('ecomai:dashboard-widgets-refresh', function(e){
			var part = e && e.detail && e.detail.part;
			if ( part === 'inbox' ) swap('inbox','ecomai-agent-inbox-body');
			if ( part === 'glance' ) swap('glance','ecomai-agent-glance-body');
		});

		// Initial refresh immediately so we don't show a stale server snapshot.
		swap('inbox','ecomai-agent-inbox-body');
		swap('glance','ecomai-agent-glance-body');

		// Nothing is refreshed while the tab is in the background.
		setInterval(function(){ if ( ! document.hidden ) swap('inbox','ecomai-agent-inbox-body'); }, REFRESH_INBOX_MS);
		setInterval(function(){ if ( ! document.hidden ) swap('glance','ecomai-agent-glance-body'); }, REFRESH_GLANCE_MS);
	});
})();
