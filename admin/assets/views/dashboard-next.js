/**
 * Dashboard: report tabs, the live strip of open conversations and the "Needs you" count.
 *
 * No library. The live strip asks the server every 15 seconds, only while the page is in front,
 * and changes the chips in place (a new conversation pops in, a finished one shrinks away).
 */
( function () {
	'use strict';

	var root = document.getElementById( 'ecomai-dn' );
	if ( ! root ) {
		return;
	}
	var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	// Bars grow once after the page opens, a tab is chosen or the period changes; the minute-by-minute
	// refresh, which redraws them, then leaves them still.
	var freshTimer = null;
	function fresh( ms ) {
		if ( reduce ) {
			return;
		}
		root.classList.add( 'is-fresh' );
		window.clearTimeout( freshTimer );
		freshTimer = window.setTimeout( function () {
			root.classList.remove( 'is-fresh' );
		}, ms );
	}
	fresh( 2500 );
	[].forEach.call( root.querySelectorAll( '.ecomai-period-btn' ), function ( b ) {
		b.addEventListener( 'click', function () {
			fresh( 3500 );
		} );
	} );

	/* ------------------------------------------------------------------ tabs */
	var nav  = document.getElementById( 'ecomai-dn-tabs' );
	var ink  = document.getElementById( 'ecomai-dn-ink' );
	var tabs = nav ? [].slice.call( nav.querySelectorAll( '[role="tab"]' ) ) : [];

	function moveInk( tab ) {
		if ( ! tab || ! ink ) {
			return;
		}
		ink.style.width     = Math.max( 0, tab.offsetWidth - 28 ) + 'px';
		ink.style.transform = 'translateX(' + ( tab.offsetLeft + 14 ) + 'px)';
	}

	function showTab( key, remember ) {
		var chosen = null;
		tabs.forEach( function ( t ) {
			var on = t.getAttribute( 'data-tab' ) === key;
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			t.tabIndex = on ? 0 : -1;
			if ( on ) {
				chosen = t;
			}
		} );
		if ( ! chosen ) {
			return;
		}
		root.setAttribute( 'data-tab', key );
		fresh( 1600 );
		moveInk( chosen );
		if ( remember ) {
			try {
				window.sessionStorage.setItem( 'ecomai_dash_tab', key );
			} catch ( e ) { /* private window: the tab is simply not remembered */ }
		}
	}

	// A tab with no report behind it is not shown.
	tabs = tabs.filter( function ( t ) {
		var has = root.querySelector( '.ecomai-dash-section[data-dash-tab="' + t.getAttribute( 'data-tab' ) + '"]' );
		if ( ! has ) {
			t.remove();
		}
		return !! has;
	} );
	if ( nav && ! tabs.length ) {
		nav.remove();
	}

	tabs.forEach( function ( t, i ) {
		t.addEventListener( 'click', function () {
			showTab( t.getAttribute( 'data-tab' ), true );
		} );
		t.addEventListener( 'keydown', function ( e ) {
			var step = 'ArrowRight' === e.key ? 1 : ( 'ArrowLeft' === e.key ? -1 : 0 );
			if ( ! step ) {
				return;
			}
			var next = tabs[ ( i + step + tabs.length ) % tabs.length ];
			next.focus();
			showTab( next.getAttribute( 'data-tab' ), true );
		} );
	} );

	if ( tabs.length ) {
		var saved = null;
		try {
			saved = window.sessionStorage.getItem( 'ecomai_dash_tab' );
		} catch ( e ) { /* ignore */ }
		var first = tabs.some( function ( t ) { return t.getAttribute( 'data-tab' ) === saved; } ) ? saved : tabs[ 0 ].getAttribute( 'data-tab' );
		showTab( first, false );
		window.addEventListener( 'resize', function () {
			moveInk( nav.querySelector( '[aria-selected="true"]' ) );
		} );
		if ( document.fonts && document.fonts.ready ) {
			document.fonts.ready.then( function () {
				moveInk( nav.querySelector( '[aria-selected="true"]' ) );
			} );
		}
	}

	/* --------------------------------------------------------------- tooltip */
	var tip = document.createElement( 'div' );
	tip.className = 'ecomai-dn-tip';
	tip.setAttribute( 'role', 'tooltip' );
	document.body.appendChild( tip );

	function showTip( el, title, lines ) {
		tip.textContent = '';
		var b = document.createElement( 'b' );
		b.textContent = title;
		tip.appendChild( b );
		lines.forEach( function ( line, i ) {
			if ( i ) {
				tip.appendChild( document.createElement( 'br' ) );
			}
			tip.appendChild( document.createTextNode( line ) );
		} );
		tip.classList.add( 'is-on' );
		var r = el.getBoundingClientRect();
		var w = tip.offsetWidth;
		tip.style.left = Math.max( 8, Math.min( window.innerWidth - w - 8, r.left + r.width / 2 - w / 2 ) ) + 'px';
		tip.style.top  = Math.max( 8, r.top - tip.offsetHeight - 10 ) + 'px';
	}
	function hideTip() {
		tip.classList.remove( 'is-on' );
	}

	/* ------------------------------------------------------------ live field */
	var field = document.getElementById( 'ecomai-dn-dots' );
	var say   = document.getElementById( 'ecomai-dn-say' );
	var liveT = document.getElementById( 'ecomai-dn-live-text' );
	var L     = {};
	var byId  = {};
	var hero  = document.getElementById( 'ecomai-dn-hero' );
	var more  = null;
	var MAX   = 4; // chips shown; the rest are one "+N more" link

	function parse( attr ) {
		try {
			return JSON.parse( field.getAttribute( attr ) || 'null' );
		} catch ( e ) {
			return null;
		}
	}

	function describe( c ) {
		var lines = [];
		if ( c.what ) {
			lines.push( c.what );
		}
		lines.push( L[ c.kind ] || '' );
		if ( c.min >= 2880 ) {
			lines.push( ( L.days || '' ).replace( '%d', Math.floor( c.min / 1440 ) ) );
		} else if ( c.min >= 120 ) {
			lines.push( ( L.hours || '' ).replace( '%d', Math.floor( c.min / 60 ) ) );
		} else {
			lines.push( c.min > 0 ? ( L.min || '' ).replace( '%d', c.min ) : ( L.now || '' ) );
		}
		return lines.filter( Boolean );
	}

	function shortTime( min ) {
		if ( min >= 1440 ) {
			return ( L.tday || '%d d' ).replace( '%d', Math.floor( min / 1440 ) );
		}
		if ( min >= 60 ) {
			return ( L.thour || '%d h' ).replace( '%d', Math.floor( min / 60 ) );
		}
		return min > 0 ? ( L.tmin || '%d min' ).replace( '%d', min ) : ( L.tnow || '' );
	}

	// A chip reads "Name  topic or state, time": a waiting customer always shows the state.
	function fill( dot, c ) {
		dot._c = c;
		dot.classList.toggle( 'is-wait', 'wait' === c.kind );
		dot.classList.toggle( 'is-agent', 'agent' === c.kind );
		var about = 'ai' === c.kind ? ( c.what || L.ai || '' ) : ( L[ c.kind ] || '' );
		var text  = [ about, shortTime( c.min ) ].filter( Boolean ).join( ', ' );
		var b = dot.firstChild, s = dot.lastChild;
		if ( b.textContent !== c.name ) {
			b.textContent = c.name;
		}
		if ( s.textContent !== text ) {
			s.textContent = text;
		}
		dot.setAttribute( 'aria-label', c.name + ', ' + describe( c ).join( ', ' ) );
	}

	function makeDot( c, index ) {
		var dot = document.createElement( 'button' );
		dot.type      = 'button';
		dot.className = 'ecomai-dn-dot';
		dot.style.animationDelay = ( reduce ? 0 : Math.min( index, 40 ) * 16 ) + 'ms';
		dot.appendChild( document.createElement( 'b' ) );
		dot.appendChild( document.createElement( 'span' ) );
		fill( dot, c );
		var open = function () {
			showTip( dot, dot._c.name, describe( dot._c ) );
		};
		dot.addEventListener( 'pointerenter', open );
		dot.addEventListener( 'focus', open );
		dot.addEventListener( 'pointerleave', hideTip );
		dot.addEventListener( 'blur', hideTip );
		dot.addEventListener( 'click', function () {
			var url = field.getAttribute( 'data-url' );
			if ( url ) {
				window.location.href = url + ( 'wait' === dot._c.kind ? '&status=escalated' : '' );
			}
		} );
		return dot;
	}

	function paint( list, total, firstTime ) {
		var seen  = {};
		var shown = ( list || [] ).slice( 0, MAX );
		shown.forEach( function ( c, i ) {
			seen[ c.id ] = true;
			if ( byId[ c.id ] ) {
				fill( byId[ c.id ], c );
				return;
			}
			byId[ c.id ] = makeDot( c, firstTime ? i : 0 );
		} );
		Object.keys( byId ).forEach( function ( id ) {
			if ( seen[ id ] ) {
				return;
			}
			var gone = byId[ id ];
			delete byId[ id ];
			gone.classList.add( 'is-gone' );
			window.setTimeout( function () {
				gone.remove();
			}, reduce ? 0 : 300 );
		} );
		// Put the chips in the server's order (people waiting first), touching the page only when it differs.
		var want = shown.map( function ( c ) { return byId[ c.id ]; } );
		var have = [].filter.call( field.children, function ( el ) { return el.classList.contains( 'ecomai-dn-dot' ) && ! el.classList.contains( 'is-gone' ); } );
		var same = want.length === have.length && want.every( function ( el, i ) { return el === have[ i ]; } );
		if ( ! same ) {
			want.forEach( function ( el ) {
				field.insertBefore( el, more && more.parentNode === field ? more : null );
			} );
		}
		// Whatever does not fit is one link to the full list.
		var rest = Math.max( 0, ( parseInt( total, 10 ) || 0 ) - shown.length );
		if ( rest && ! more ) {
			more = document.createElement( 'a' );
			more.className = 'ecomai-dn-more';
			more.href = field.getAttribute( 'data-url' ) || '#';
		}
		if ( more ) {
			if ( rest ) {
				more.textContent = ( L.more || '+%d' ).replace( '%d', rest );
				field.appendChild( more );
			} else if ( more.parentNode ) {
				more.remove();
			}
		}
	}

	function bump( el ) {
		if ( reduce || ! el || ! el.animate ) {
			return;
		}
		el.animate( [ { transform: 'scale(1.22)' }, { transform: 'scale(1)' } ], { duration: 420, easing: 'cubic-bezier(.2,.8,.2,1)' } );
	}

	// The server's sentence is text with the numbers wrapped in <b class="…">: it is rebuilt here as text
	// nodes and <b> elements, never handed to the HTML parser.
	function setSentence( html ) {
		var re = /<b class="([a-z0-9 _-]*)">([^<]*)<\/b>/g, last = 0, m;
		var decode = function ( t ) {
			return t.replace( /&#0?39;/g, "'" ).replace( /&quot;/g, '"' ).replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&amp;/g, '&' );
		};
		say.textContent = '';
		while ( ( m = re.exec( html ) ) ) {
			say.appendChild( document.createTextNode( decode( html.slice( last, m.index ) ) ) );
			var b = document.createElement( 'b' );
			b.className   = m[ 1 ];
			b.textContent = decode( m[ 2 ] );
			say.appendChild( b );
			last = re.lastIndex;
		}
		say.appendChild( document.createTextNode( decode( html.slice( last ) ) ) );
	}

	var lastOk    = Date.now();
	var lastCount = '';

	function refresh() {
		if ( document.hidden || ! window.ECOMAI_Admin || ! window.fetch ) {
			return;
		}
		var body = new URLSearchParams();
		body.append( 'action', 'ecomai_dash_live' );
		body.append( 'nonce', window.ECOMAI_Admin.nonce );
		window.fetch( window.ECOMAI_Admin.ajax_url, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( ! res || ! res.success || ! res.data ) {
					return;
				}
				lastOk = Date.now();
				paint( res.data.list, res.data.open, false );
				if ( hero ) {
					hero.classList.toggle( 'is-wait', res.data.waiting > 0 );
				}
				var count = res.data.open + '/' + res.data.waiting;
				if ( say && count !== lastCount && lastCount !== '' ) {
					setSentence( res.data.sentence );
					[].forEach.call( say.querySelectorAll( '.ecomai-dn-num' ), bump );
				}
				lastCount = count;
			} )
			.catch( function () { /* next round will try again */ } );
	}

	if ( field ) {
		L = parse( 'data-l10n' ) || {};
		paint( parse( 'data-live' ) || [], field.getAttribute( 'data-open' ), true );
		lastCount = ( function () {
			var n = [].map.call( say ? say.querySelectorAll( '.ecomai-dn-num' ) : [], function ( b ) { return b.textContent; } );
			return n.length ? n.join( '/' ) : '';
		} )();
		window.setInterval( refresh, 15000 );
		document.addEventListener( 'visibilitychange', function () {
			if ( ! document.hidden ) {
				refresh();
			}
		} );
		window.setInterval( function () {
			if ( ! liveT || document.hidden ) {
				return;
			}
			var s = Math.round( ( Date.now() - lastOk ) / 1000 );
			liveT.textContent = s < 5 ? ( L.live || 'Live' ) : ( L.ago || 'Live' ).replace( '%d', s );
		}, 5000 );
	}

	/* ------------------------------------------------------------ needs you */
	var needs = root.querySelector( '.ecomai-dn-needs' );
	if ( needs ) {
		var countEl = document.getElementById( 'ecomai-dn-needs-count' );
		var clearEl = document.getElementById( 'ecomai-dn-clear' );
		var tally   = function () {
			var n = needs.querySelectorAll( '.ecomai-action-tile' ).length;
			// One line when there is nothing to do and no setup guide or warning is showing.
			var extra = [].some.call( needs.children, function ( el ) {
				return ! el.classList.contains( 'ecomai-dn-needs-head' ) && el !== clearEl && 'ecomai-actionables-bar' !== el.id &&
					! el.classList.contains( 'ecomai-action-tile' ) && el.offsetParent !== null;
			} );
			needs.classList.toggle( 'is-clear', 0 === n && ! extra );
			var text = n ? ( L.things || '%d' ).replace( '%d', n ) : ( L.clear || '' );
			if ( countEl && countEl.textContent !== text ) {
				countEl.textContent = text;
			}
			if ( clearEl ) {
				clearEl.hidden = n > 0;
			}
		};
		tally();
		// Watch only the list the stats answer fills: watching the whole card would see this
		// function's own changes and call it again without end.
		var bar = document.getElementById( 'ecomai-actionables-bar' );
		if ( bar && window.MutationObserver ) {
			new MutationObserver( tally ).observe( bar, { childList: true } );
		}
	}
}() );
