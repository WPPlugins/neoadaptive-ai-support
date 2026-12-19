/* Admin script of one screen: Behavior.
   Loaded on that screen only, after admin/assets/admin.js, which calls the start functions returned
   below at their usual place in its start-up sequence (see the screenKit there). */
window.ecomaiAdminScreens = window.ecomaiAdminScreens || [];
window.ecomaiAdminScreens.push( function ( kit ) {
	'use strict';
	const { toast, ecomaiT, ecomaiConfirm, ajax } = kit;


	/* =========================================================
	   Conversation Starters — Drag to Reorder
	========================================================= */

	function initSortableStarters() {
		const list = document.getElementById( 'ecomai-starters-list' );
		if ( ! list ) return;

		let dragged = null;

		// Drag to reorder: listeners on the list, so a starter added later needs no binding of its own.
		list.addEventListener( 'dragstart', e => {
			const item = e.target.closest ? e.target.closest( '.ecomai-sortable-item' ) : null;
			if ( ! item ) return;
			dragged = item;
			item.classList.add( 'ecomai-dragging' );
		} );

		list.addEventListener( 'dragend', () => {
			if ( dragged ) dragged.classList.remove( 'ecomai-dragging' );
			dragged = null;
		} );

		list.addEventListener( 'dragover', e => {
			const item = e.target.closest ? e.target.closest( '.ecomai-sortable-item' ) : null;
			if ( ! item ) return;
			e.preventDefault();
			if ( dragged && dragged !== item ) {
				const rect   = item.getBoundingClientRect();
				const mid    = rect.top + rect.height / 2;
				const before = e.clientY < mid;
				list.insertBefore( dragged, before ? item : item.nextSibling );
			}
		} );

		// Add new starter — must match the PHP-rendered structure exactly.
		document.getElementById( 'ecomai-add-starter' )?.addEventListener( 'click', () => {
			const count = list.querySelectorAll( '.ecomai-sortable-item' ).length;
			if ( count >= 6 ) { toast( ecomaiT( 'Maximum 6 starters allowed.' ), 'info' ); return; }
			const item = document.createElement( 'div' );
			item.className = 'ecomai-sortable-item';
			item.setAttribute( 'draggable', true );
			item.innerHTML = `
				<span class="ecomai-drag-handle">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
				</span>
				<input type="text" name="conversation_starters[]" class="ecomai-input ecomai-input-starter">
				<button type="button" class="ecomai-btn ecomai-btn-danger ecomai-btn-xs ecomai-remove-starter"></button>`;
			item.querySelector( '.ecomai-drag-handle' ).title = ecomaiT( 'Drag to reorder' );
			item.querySelector( 'input' ).placeholder = ecomaiT( 'Starter {n}…', { n: count + 1 } );
			const remove = item.querySelector( '.ecomai-remove-starter' );
			remove.title = ecomaiT( 'Delete' );
			remove.textContent = ecomaiT( 'Delete' );
			list.appendChild( item );
		} );

		list.addEventListener( 'click', async e => {
			const btn = e.target.closest( '.ecomai-remove-starter' );
			if ( ! btn ) return;
			const row = btn.closest( '.ecomai-sortable-item' );
			if ( ! row ) return;
			const input = row.querySelector( 'input.ecomai-input-starter' );
			const value = input && input.value ? input.value.trim() : '';
			const message = value
				? ecomaiT( 'Delete the starter "{name}"? This cannot be undone.', { name: value } )
				: ecomaiT( 'Delete this conversation starter? This cannot be undone.' );
			const ok = await window.ecomaiConfirm( ecomaiT( 'Delete Conversation Starter' ), message, ecomaiT( 'Delete' ), 'danger' );
			if ( ! ok ) return;
			row.remove();
		} );
	}

	/* =========================================================
	   Test Escalation Notifications
	========================================================= */

	function initTestEscalation() {
		const btn = document.getElementById( 'ecomai-send-test-escalation' );
		if ( ! btn ) return;

		btn.addEventListener( 'click', async () => {
			btn.disabled = true;
			const origText = btn.innerHTML;
			btn.textContent = ecomaiT( 'Sending test…' );

			try {
				const res = await ajax( { action: 'ecomai_send_test_escalation', nonce: ECOMAI_Admin.nonce } );
				if ( res.success ) {
					toast( res.data?.message || ecomaiT( 'Test escalation sent!' ), 'success' );
				} else {
					toast( res.data?.message || ecomaiT( 'Failed to send test escalation.' ), 'error' );
				}
			} catch ( err ) {
				toast( ecomaiT( 'Error sending test escalation.' ), 'error' );
			}

			btn.disabled = false;
			btn.innerHTML = origText;
		} );
	}

	return { initSortableStarters, initTestEscalation };
} );
