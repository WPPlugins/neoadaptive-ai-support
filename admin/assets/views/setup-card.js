/* Setup guide card on the Dashboard (ECOMAI_Admin_Setup). */
( function () {
	var card = document.getElementById( 'ecomai-setup' );
	if ( ! card ) { return; }
	card.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-setup-do]' );
		// ECOMAI_Admin (address and nonce) is printed in the footer, after this script: read it at click time.
		if ( ! btn || ! card.contains( btn ) || ! window.ECOMAI_Admin ) { return; }
		var action = btn.getAttribute( 'data-setup-do' );
		if ( ! btn.getAttribute( 'data-setup-follow' ) ) { e.preventDefault(); }
		var data = new FormData();
		data.append( 'action', 'ecomai_setup_action' );
		data.append( 'nonce', ECOMAI_Admin.nonce );
		data.append( 'do', action );
		if ( 'connect' === action ) { data.append( 'api_key', ( document.getElementById( 'ecomai-setup-key' ) || {} ).value || '' ); }
		if ( 'brand' === action ) {
			data.append( 'color', ( document.getElementById( 'ecomai-setup-color' ) || {} ).value || '' );
			var logo = document.getElementById( 'ecomai-setup-logo' );
			if ( logo && logo.checked ) { data.append( 'use_logo', '1' ); }
		}
		if ( 'pages' === action ) {
			card.querySelectorAll( 'input[name="ecomai-setup-page"]:checked' ).forEach( function ( box ) { data.append( 'pages[]', box.value ); } );
		}
		// Every field printed in the card goes with every action (a checkbox as 1 / 0).
		card.querySelectorAll( '[data-setup-field][name]' ).forEach( function ( field ) {
			data.append( field.name, 'checkbox' === field.type ? ( field.checked ? '1' : '0' ) : field.value );
		} );
		card.classList.add( 'is-busy' );
		fetch( ECOMAI_Admin.ajax_url, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				card.classList.remove( 'is-busy' );
				if ( res && res.success ) {
					if ( 'hide' === action ) { card.remove(); return; }
					card.innerHTML = res.data.html;
				} else {
					var msg = card.querySelector( '.ecomai-setup-msg' );
					msg.textContent = ( res && res.data && res.data.message ) || card.getAttribute( 'data-error-text' );
					msg.classList.toggle( 'is-info', !! ( res && res.data && res.data.info ) ); // Advice, not an error.
					msg.hidden = false;
				}
			} )
			.catch( function () { card.classList.remove( 'is-busy' ); } );
	} );
} )();
