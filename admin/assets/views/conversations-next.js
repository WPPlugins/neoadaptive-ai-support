/**
 * Conversations list: keeps an opened conversation as wide as the table, and plays the opening motion once.
 *
 * The table hides columns on narrower screens, but each detail row spans a fixed number of columns. With a
 * fixed table layout the spare columns became real, empty ones and squeezed the "User" column to a sliver
 * whenever a row was opened. The span is set here to the number of columns actually on screen, again after
 * a resize and after the list is redrawn by its refresh.
 */
( function () {
	'use strict';

	var root = document.getElementById( 'ecomai-cn' );
	if ( ! root ) {
		return;
	}
	var table = root.querySelector( '.ecomai-table-conversations' );
	if ( ! table ) {
		return;
	}

	function fitDetailRows() {
		var shown = [].filter.call( table.querySelectorAll( 'thead th' ), function ( th ) {
			return th.offsetParent !== null;
		} ).length;
		if ( ! shown ) {
			return;
		}
		[].forEach.call( table.querySelectorAll( 'tr.ecomai-conv-detail-row > td, td.ecomai-empty-row' ), function ( td ) {
			if ( td.colSpan !== shown ) {
				td.colSpan = shown;
			}
		} );
	}

	fitDetailRows();

	var resizeTimer = null;
	window.addEventListener( 'resize', function () {
		window.clearTimeout( resizeTimer );
		resizeTimer = window.setTimeout( fitDetailRows, 120 );
	} );

	// The refresh replaces rows inside the table body: watch for new rows only (not attributes), so the
	// change made here cannot call this again.
	var body = table.tBodies[ 0 ];
	if ( body && window.MutationObserver ) {
		new MutationObserver( fitDetailRows ).observe( body, { childList: true } );
	}

	// Rows rise in once when the page opens; later redraws leave them still.
	if ( ! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) ) {
		root.classList.add( 'is-fresh' );
		window.setTimeout( function () {
			root.classList.remove( 'is-fresh' );
		}, 1200 );
	}
}() );
