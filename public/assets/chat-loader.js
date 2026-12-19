/**
 * Loader of the chat script.
 *
 * Fetches the chat script (its address is in window.ecomaiChatScript) on the visitor's first
 * interaction, or once the page has loaded and the browser is idle, so the page shows and responds
 * sooner. A click on the chat button, or on an "ask about this product" button, before the script
 * is there is remembered and acted on as soon as it is. A visitor with a conversation in progress
 * gets the script at once, so replies still reach them.
 */
( function ( w, d ) {
	'use strict';

	var src = w.ecomaiChatScript;
	var done = false;
	var events = [ 'pointerdown', 'keydown', 'touchstart', 'scroll', 'wheel', 'mousemove', 'focusin' ];

	if ( ! src || 'string' !== typeof src ) {
		return;
	}

	function go() {
		if ( done ) {
			return;
		}
		done = true;
		events.forEach( function ( name ) {
			w.removeEventListener( name, go, true );
		} );
		var script = d.createElement( 'script' );
		script.src = src;
		script.id = 'ecomai-chat-main-js';
		script.async = true;
		d.body.appendChild( script );
	}

	w.addEventListener( 'click', function ( e ) {
		var target = e.target && e.target.closest ? e.target : null;
		var ask;
		if ( w.ecomaiChatReady || ! target ) {
			return;
		}
		if ( target.closest( '#ecomai-fab' ) ) {
			w.ecomaiChatOpenOnLoad = true;
			go();
		} else {
			ask = target.closest( '[data-ecomai-ask-product]' );
			if ( ask ) {
				w.ecomaiChatAskProduct = ask.getAttribute( 'data-ecomai-ask-product' ) || '';
				go();
			}
		}
	}, true );

	try {
		var id = w.localStorage.getItem( 'ecomai_session_id' );
		if ( id && w.localStorage.getItem( 'ecomai_history_' + id ) ) {
			go();
			return;
		}
	} catch ( x ) {
		// Storage is not available: the script comes on the first interaction.
	}

	events.forEach( function ( name ) {
		w.addEventListener( name, go, { capture: true, passive: true } );
	} );

	function whenIdle() {
		setTimeout( function () {
			( w.requestIdleCallback || function ( fn ) {
				fn();
			} )( go, { timeout: 3000 } );
		}, 3000 );
	}

	if ( 'complete' === d.readyState ) {
		whenIdle();
	} else {
		w.addEventListener( 'load', whenIdle );
	}
} )( window, document );
