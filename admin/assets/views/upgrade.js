/**
 * "Upgrade to Pro" screen: draws a line from each Pro item of the menu copy to its
 * explanation, and highlights both ends together on hover or keyboard focus.
 */
( function () {
	'use strict';

	var map = document.querySelector( '.ecomai-up-map' );
	if ( ! map ) {
		return;
	}
	var svg = map.querySelector( '.ecomai-up-lines' );
	var NS = 'http://www.w3.org/2000/svg';

	function pairs() {
		var out = [];
		map.querySelectorAll( '.ecomai-up-row[data-up]' ).forEach( function ( row ) {
			var item = map.querySelector( '.ecomai-up-menu-item[data-up="' + row.getAttribute( 'data-up' ) + '"]' );
			if ( item ) {
				out.push( { id: row.getAttribute( 'data-up' ), item: item, row: row } );
			}
		} );
		return out;
	}

	function draw() {
		while ( svg.firstChild ) {
			svg.removeChild( svg.firstChild );
		}
		var menu = map.querySelector( '.ecomai-up-menu' );
		if ( ! menu || 'none' === window.getComputedStyle( svg ).display ) {
			return;
		}
		var box = map.getBoundingClientRect();
		svg.setAttribute( 'viewBox', '0 0 ' + box.width + ' ' + box.height );

		var defs = document.createElementNS( NS, 'defs' );
		var marker = document.createElementNS( NS, 'marker' );
		marker.setAttribute( 'id', 'ecomai-up-arrowhead' );
		marker.setAttribute( 'viewBox', '0 0 8 8' );
		marker.setAttribute( 'refX', '7' );
		marker.setAttribute( 'refY', '4' );
		marker.setAttribute( 'markerWidth', '7' );
		marker.setAttribute( 'markerHeight', '7' );
		marker.setAttribute( 'orient', 'auto' );
		var tip = document.createElementNS( NS, 'path' );
		tip.setAttribute( 'd', 'M0,0 L8,4 L0,8 z' );
		tip.setAttribute( 'class', 'ecomai-up-arrow' );
		marker.appendChild( tip );
		defs.appendChild( marker );
		svg.appendChild( defs );

		pairs().forEach( function ( p ) {
			var a = p.item.getBoundingClientRect();
			var b = p.row.getBoundingClientRect();
			var x1 = a.right - box.left + 4;
			var y1 = a.top + a.height / 2 - box.top;
			var x2 = b.left - box.left - 3;
			var y2 = b.top + Math.min( 26, b.height / 2 ) - box.top;
			var mid = ( x1 + x2 ) / 2;
			var path = document.createElementNS( NS, 'path' );
			path.setAttribute( 'd', 'M' + x1 + ',' + y1 + ' C' + mid + ',' + y1 + ' ' + mid + ',' + y2 + ' ' + x2 + ',' + y2 );
			path.setAttribute( 'marker-end', 'url(#ecomai-up-arrowhead)' );
			path.setAttribute( 'class', p.row.classList.contains( 'is-more' ) ? 'is-more' : 'is-new' );
			path.setAttribute( 'data-up', p.id );
			svg.appendChild( path );
		} );
	}

	function setActive( id, on ) {
		map.querySelectorAll( '[data-up="' + id + '"]' ).forEach( function ( el ) {
			el.classList.toggle( 'is-active', on );
		} );
	}

	pairs().forEach( function ( p ) {
		[ p.item, p.row ].forEach( function ( el ) {
			el.addEventListener( 'mouseenter', function () { setActive( p.id, true ); } );
			el.addEventListener( 'mouseleave', function () { setActive( p.id, false ); } );
		} );
		p.row.addEventListener( 'focus', function () { setActive( p.id, true ); } );
		p.row.addEventListener( 'blur', function () { setActive( p.id, false ); } );
	} );

	var pending = 0;
	function redraw() {
		window.cancelAnimationFrame( pending );
		pending = window.requestAnimationFrame( draw );
	}
	window.addEventListener( 'resize', redraw );
	window.addEventListener( 'scroll', redraw, { passive: true } );
	if ( window.ResizeObserver ) {
		new window.ResizeObserver( redraw ).observe( map );
	}
	if ( document.fonts && document.fonts.ready ) {
		document.fonts.ready.then( redraw );
	}
	redraw();
}() );
