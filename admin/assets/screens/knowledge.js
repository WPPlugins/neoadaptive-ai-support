/* Admin script of one screen: Knowledge Base.
   Loaded on that screen only, after admin/assets/admin.js, which calls the start functions returned
   below at their usual place in its start-up sequence (see the screenKit there). */
window.ecomaiAdminScreens = window.ecomaiAdminScreens || [];
window.ecomaiAdminScreens.push( function ( kit ) {
	'use strict';
	const { toast, ecomaiT, cleanFileNameForTitle, saveCollapseState, ajax, ecomaiConfirm, reloadSnippets } = kit;


	/**
	 * Notify the KB Health card that a KB source was added/updated/removed.
	 * The knowledge-base view listens for `ecomai:kb-changed` and re-queries counts.
	 * Safe to call on any page — it's a no-op when nothing is listening.
	 */
	function notifyKbChanged() {
		document.dispatchEvent( new CustomEvent( 'ecomai:kb-changed' ) );
	}

	function initDocumentUpload() {
		const zone              = document.getElementById( 'ecomai-upload-zone' );
		const input             = document.getElementById( 'ecomai-doc-file-input' );
		const progressWrap      = document.getElementById( 'ecomai-upload-progress-wrap' );
		const progressBar       = document.getElementById( 'ecomai-upload-progress' );
		const preview           = document.getElementById( 'ecomai-doc-preview' );
		const previewText       = document.getElementById( 'ecomai-doc-preview-text' );
		const charCount         = document.getElementById( 'ecomai-doc-char-count' );
		const snippetTitleInput = document.getElementById( 'ecomai-doc-snippet-title' );
		const importBtn         = document.getElementById( 'ecomai-import-doc-btn' );

		if ( ! zone || ! input ) return;

		zone.addEventListener( 'click', () => input.click() );

		zone.addEventListener( 'dragover', e => {
			e.preventDefault();
			zone.classList.add( 'ecomai-upload-zone--over' );
		} );

		zone.addEventListener( 'dragleave', () => zone.classList.remove( 'ecomai-upload-zone--over' ) );

		zone.addEventListener( 'drop', e => {
			e.preventDefault();
			zone.classList.remove( 'ecomai-upload-zone--over' );
			handleFiles( e.dataTransfer.files );
		} );

		input.addEventListener( 'change', () => handleFiles( input.files ) );

		async function handleFiles( files ) {
			if ( files.length === 0 ) return;

			const file = files[ 0 ]; // Only accept one file at a time.

			const allowed = [ 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'text/plain' ];
			if ( ! allowed.includes( file.type ) ) {
				toast( ecomaiT( '{file}: unsupported format.', { file: file.name } ), 'error' );
				return;
			}

			// Show progress bar.
			progressWrap?.classList.remove( 'ecomai-hidden' );
			progressBar.style.width = '0%';
			preview?.classList.add( 'ecomai-hidden' );

			const formData = new FormData();
			formData.append( 'action', 'ecomai_upload_document' );
			formData.append( 'nonce',  ECOMAI_Admin.nonce );
			formData.append( 'document', file );

			// Simulate progress.
			let pct = 0;
			const tick = setInterval( () => { pct = Math.min( pct + 10, 90 ); progressBar.style.width = pct + '%'; }, 200 );

			const res = await fetch( ECOMAI_Admin.ajax_url, { method: 'POST', body: formData } ).then( r => r.json() );
			clearInterval( tick );
			progressBar.style.width = '100%';

			// Reset file input so the user can upload another file immediately.
			input.value = '';

			if ( res.success ) {
				const content = res.data.text || '';

				// Only a PDF upload is stored as a document and returns a doc_id.
				if ( res.data.doc_id ) {
					reloadDocuments();
					if ( content ) {
						toast( ecomaiT( '{file} stored as a document, text extracted.', { file: file.name } ), 'success' );
					} else {
						toast( ecomaiT( '{file} stored as a document. Text could not be extracted (image-based PDF).', { file: file.name } ), 'success' );
					}
				} else {
					// Non-PDF: text was extracted (or attempted) and the file
					// was uploaded to wp-content/uploads, but no Stored
					// Documents row was created. Admin's next step is to
					// review the parsed text in the preview below and click
					// "Import Content" to add it as a Snippet.
					toast( ecomaiT( '{file} uploaded: review the parsed text below.', { file: file.name } ), 'success' );
				}

				// Tell KB Health card to refresh its counts.
				notifyKbChanged();

				// Show the preview only if text was extracted.
				if ( content ) {
					previewText.textContent = content;
					charCount.textContent = content.length + ' characters';
					// v2.8.21 (Issue 3) — Title default = the file's display
					// name with the extension stripped + leading sort prefixes
					// (e.g. "0-", "01-", "1_") removed. Pre-v2.8.21 we
					// pre-filled "Imported: 0- Clients Sites.pdf" — admin
					// who didn't edit it ended up with a title like
					// "Imported: 0- Clients Sites.pdf" stored verbatim,
					// which read as a sysadmin label rather than a knowledge
					// title and surfaced confusingly in the Sources list.
					// Now: "Clients Sites" — admin can still type a richer
					// title if they want, but the default reads naturally.
					snippetTitleInput.value = cleanFileNameForTitle( file.name );
				} else {
					previewText.textContent = ecomaiT( '(No text could be extracted from this PDF. It may be image-based or scanned.)' );
					charCount.textContent = ecomaiT( '0 characters' );
					snippetTitleInput.value = '';
				}

				// Hide progress, show preview.
				setTimeout( () => {
					progressWrap?.classList.add( 'ecomai-hidden' );
					if ( content ) {
						preview?.classList.remove( 'ecomai-hidden' );
					} else {
						preview?.classList.add( 'ecomai-hidden' );
					}
				}, 500 );
			} else {
				progressWrap?.classList.add( 'ecomai-hidden' );
				toast( res.data?.message || ecomaiT( 'Upload failed.' ), 'error' );
			}
		}

		// Handle "Add as Snippet" button.
		importBtn?.addEventListener( 'click', async () => {
			const title   = snippetTitleInput.value.trim();
			const content = previewText.textContent.trim();

			if ( ! title || ! content ) {
				toast( ecomaiT( 'Title and content are required.' ), 'error' );
				return;
			}

			// Default: populate the snippet form.
			document.getElementById( 'ecomai-snippet-id' ).value = 0;
			document.getElementById( 'ecomai-snippet-title' ).value = title;
			document.getElementById( 'ecomai-snippet-content' ).value = content;
			document.getElementById( 'ecomai-snippet-weight' ).value = 5;
			document.getElementById( 'snippet-weight-value' ).textContent = 5;

			// Update form title.
			document.getElementById( 'ecomai-snippet-form-title' ).textContent = ecomaiT( 'Add Snippet' );

			// Hide preview and reset file input.
			preview?.classList.add( 'ecomai-hidden' );
			input.value = '';

			// Expand and scroll to the snippet form.
			const snippetFormCard = document.getElementById( 'ecomai-kb-section-addsnippet' );
			if ( snippetFormCard ) {
				snippetFormCard.classList.remove( 'ecomai-collapsed' );
				saveCollapseState( 'ecomai-kb-section-addsnippet', false );
				snippetFormCard.scrollIntoView( { behavior: 'smooth' } );
			}

			toast( ecomaiT( 'Content imported. Click "Save Snippet" to add it.' ), 'info' );
		} );
	}

	function initDocuments() {
		document.addEventListener( 'click', async e => {
			// Copy URL button.
			if ( e.target.classList.contains( 'ecomai-copy-doc-url' ) ) {
				const url = e.target.dataset.url;
				try {
					await navigator.clipboard.writeText( url );
					toast( ecomaiT( 'URL copied to clipboard.' ), 'success' );
				} catch {
					// Fallback for older browsers.
					const tmp = document.createElement( 'textarea' );
					tmp.value = url;
					document.body.appendChild( tmp );
					tmp.select();
					document.execCommand( 'copy' );
					tmp.remove();
					toast( ecomaiT( 'URL copied.' ), 'success' );
				}
			}

			// Read a document again.
			if ( e.target.classList.contains( 'ecomai-reread-document' ) ) {
				const btn = e.target;
				const row = btn.closest( 'tr' );
				if ( ! row || btn.disabled ) return;
				const label = btn.textContent;
				btn.disabled = true;
				btn.textContent = '…';
				const res = await ajax( { action: 'ecomai_reread_document', nonce: ECOMAI_Admin.nonce, id: row.dataset.id } );
				btn.disabled = false;
				btn.textContent = label;
				if ( res.success ) {
					toast( res.data?.message || ecomaiT( 'Done.' ), res.data?.chars > 0 ? 'success' : 'error' );
					reloadDocuments();
					notifyKbChanged();
				} else {
					toast( res.data?.message || ecomaiT( 'The document could not be read.' ), 'error' );
				}
				return;
			}

			// Delete document button.
			if ( e.target.classList.contains( 'ecomai-delete-document' ) ) {
				if ( ! await ecomaiConfirm( ecomaiT( 'Delete Document' ), ecomaiT( 'Delete this document? The file will be permanently removed.' ), ecomaiT( 'Delete' ), 'danger' ) ) return;
				const row = e.target.closest( 'tr' );
				if ( ! row ) return;

				const res = await ajax( {
					action: 'ecomai_delete_document',
					nonce:  ECOMAI_Admin.nonce,
					id:     row.dataset.id,
				} );

				if ( res.success ) {
					row.remove();
					toast( ecomaiT( 'Document deleted.' ), 'success' );
					reloadDocuments();
					notifyKbChanged();
				} else {
					toast( res.data?.message || ecomaiT( 'Delete failed.' ), 'error' );
				}
			}
		} );
	}

	async function reloadDocuments() {
		const res = await ajax( { action: 'ecomai_get_documents', nonce: ECOMAI_Admin.nonce } );
		const tbody = document.getElementById( 'ecomai-documents-tbody' );
		if ( ! tbody || ! res.success ) return;

		const docs = res.data.documents;

		// Update the badge counter in the card header.
		const badge = tbody.closest( '.ecomai-card' )?.querySelector( '.ecomai-card-header .ecomai-badge' );
		if ( badge ) {
			const max = badge.textContent.split( '/' )[ 1 ] || '20';
			badge.textContent = ( docs ? docs.length : 0 ) + '/' + max;
		}

		if ( ! docs || docs.length === 0 ) {
			tbody.innerHTML = '<tr id="ecomai-documents-empty"><td colspan="5" class="ecomai-empty-row">' + escDocText( ecomaiT( 'No documents uploaded yet. Upload a PDF above to store it.' ) ) + '</td></tr>';
			return;
		}

		tbody.innerHTML = docs.map( d => {
			const ext      = ( d.title || '' ).split( '.' ).pop().toUpperCase() || 'PDF';
			const sizeKb   = d.size ? ( d.size / 1024 ).toFixed( 1 ) : 0;
			const sizeText = sizeKb > 0 ? sizeKb + ' KB' : '—';
			// v2.8.21 — data-source-size-kb carries the file size for the
			// Sources list rebuild. Mirrors the PHP-rendered row.
			return `
			<tr data-id="${d.id}" data-source-size-kb="${sizeKb}">
				<td><strong>${ escDocText( d.title ) }</strong>${ docReadLine( d ) }</td>
				<td><span class="ecomai-badge">${ext}</span></td>
				<td class="ecomai-text-muted">${sizeText}</td>
				<td><a href="${d.file_url}" target="_blank" class="ecomai-text-sm">${ escDocText( ecomaiT( 'View' ) ) } &rarr;</a></td>
				<td style="white-space:nowrap;">
					<button class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-copy-doc-url" data-url="${d.file_url}">${ escDocText( ecomaiT( 'Copy URL' ) ) }</button>
					<button class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-reread-document" data-id="${d.id}">${ escDocText( ( ECOMAI_Admin.i18n && ECOMAI_Admin.i18n.docReadAgain ) || ecomaiT( 'Read again' ) ) }</button>
					<button class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-delete-document" data-id="${d.id}">${ escDocText( ecomaiT( 'Delete' ) ) }</button>
				</td>
			</tr>`;
		}).join('');
	}

	/** Under a document's name: whether the assistant could read inside it. */
	function docReadLine( d ) {
		const t     = ( ECOMAI_Admin.i18n || {} );
		const chars = parseInt( d.chars, 10 ) || 0;
		if ( chars > 0 ) {
			return '<br><small class="ecomai-text-muted">' + escDocText( ( t.docRead || ecomaiT( 'Read by your assistant: %s characters' ) ).replace( '%s', chars.toLocaleString() ) ) + '</small>';
		}
		return '<br><small style="color:#b45309;">' + escDocText( t.docUnread || ecomaiT( 'Could not be read: title and link only' ) ) + '</small>';
	}

	/** Simple HTML-escape for document text in table cells. */
	function escDocText( str ) {
		const d = document.createElement( 'div' );
		d.textContent = str || '';
		return d.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}

	/* =========================================================
	   Knowledge Snippets
	========================================================= */

	function initSnippets() {
		const saveBtn    = document.getElementById( 'ecomai-save-snippet-btn' );
		const cancelBtn  = document.getElementById( 'ecomai-cancel-snippet-btn' );
		const table      = document.getElementById( 'ecomai-snippets-tbody' );

		if ( ! saveBtn ) return;

		// Save Snippet button (not a form, just a card with inputs).
		saveBtn.addEventListener( 'click', async e => {
			e.preventDefault();

			const id      = document.getElementById( 'ecomai-snippet-id' )?.value || 0;
			const title   = document.getElementById( 'ecomai-snippet-title' )?.value;
			const content = document.getElementById( 'ecomai-snippet-content' )?.value;
			const weight  = document.getElementById( 'ecomai-snippet-weight' )?.value || 5;

			if ( ! title || ! content ) {
				toast( ecomaiT( 'Title and content are required.' ), 'error' );
				return;
			}

			saveBtn.disabled = true;
			saveBtn.textContent = ecomaiT( 'Saving…' );

			const res = await ajax( {
				action  : 'ecomai_save_snippet',
				nonce   : ECOMAI_Admin.nonce,
				id      : id,
				title   : title,
				content : content,
				weight  : weight,
			} );

			saveBtn.disabled = false;
			saveBtn.textContent = ecomaiT( 'Save Snippet' );

			if ( res.success ) {
				toast( ecomaiT( 'Snippet saved.' ), 'success' );
				// Clear form.
				document.getElementById( 'ecomai-snippet-id' ).value = 0;
				document.getElementById( 'ecomai-snippet-title' ).value = '';
				document.getElementById( 'ecomai-snippet-content' ).value = '';
				document.getElementById( 'ecomai-snippet-weight' ).value = 5;
				document.getElementById( 'snippet-weight-value' ).textContent = 5;
				document.getElementById( 'ecomai-snippet-form-title' ).textContent = ecomaiT( 'Add Snippet' );
				cancelBtn?.classList.add( 'ecomai-hidden' );
				// v2.8.28 — Await the reload BEFORE notifying KB Health.
				// Pre-v2.8.28 this was fire-and-forget: reloadSnippets()
				// returned a Promise we didn't await, so notifyKbChanged()
				// fired before the new row landed in the DOM. The
				// refreshKbHealth() listener then read the stale tbody +
				// applied a stale count to the section badge. Same race
				// the v2.8.26 H3 install handler had — fix is the same.
				// Latent bug pre-v2.8.28 because admins typically add 1
				// snippet at a time so being off by 1 for a moment was
				// invisible; H3 install made the symptom obvious by
				// adding 10 at once.
				await reloadSnippets();
				notifyKbChanged();
			} else {
				toast( res.data?.message || ecomaiT( 'Save failed.' ), 'error' );
			}
		} );

		// Cancel button.
		cancelBtn?.addEventListener( 'click', () => {
			document.getElementById( 'ecomai-snippet-id' ).value = 0;
			document.getElementById( 'ecomai-snippet-title' ).value = '';
			document.getElementById( 'ecomai-snippet-content' ).value = '';
			document.getElementById( 'ecomai-snippet-weight' ).value = 5;
			document.getElementById( 'snippet-weight-value' ).textContent = 5;
			document.getElementById( 'ecomai-snippet-form-title' ).textContent = ecomaiT( 'Add Snippet' );
			cancelBtn.classList.add( 'ecomai-hidden' );
		} );

		// Edit and delete buttons on table rows.
		document.addEventListener( 'click', async e => {
			if ( e.target.classList.contains( 'ecomai-edit-snippet' ) ) {
				const row = e.target.closest( 'tr' );
				if ( ! row ) return;

				const id = row.dataset.id;
				// Fetch the snippet data via AJAX to get full content.
				const res = await ajax( { action: 'ecomai_get_snippet', nonce: ECOMAI_Admin.nonce, id } );
				if ( res.success && res.data.snippet ) {
					const snippet = res.data.snippet;
					document.getElementById( 'ecomai-snippet-id' ).value = snippet.id;
					document.getElementById( 'ecomai-snippet-title' ).value = snippet.title;
					document.getElementById( 'ecomai-snippet-content' ).value = snippet.content;
					document.getElementById( 'ecomai-snippet-weight' ).value = snippet.weight;
					document.getElementById( 'snippet-weight-value' ).textContent = snippet.weight;
					document.getElementById( 'ecomai-snippet-form-title' ).textContent = ecomaiT( 'Edit Snippet' );
					cancelBtn?.classList.remove( 'ecomai-hidden' );
					const addSnippetCard = document.getElementById( 'ecomai-kb-section-addsnippet' );
					if ( addSnippetCard ) {
						addSnippetCard.classList.remove( 'ecomai-collapsed' );
						saveCollapseState( 'ecomai-kb-section-addsnippet', false );
						addSnippetCard.scrollIntoView( { behavior: 'smooth' } );
					}
				}
			}

			if ( e.target.classList.contains( 'ecomai-delete-snippet' ) ) {
				if ( ! await ecomaiConfirm( ecomaiT( 'Delete Snippet' ), ecomaiT( 'Are you sure you want to delete this snippet?' ), ecomaiT( 'Delete' ), 'danger' ) ) return;
				const row = e.target.closest( 'tr' );
				if ( ! row ) return;

				const res = await ajax( { action: 'ecomai_delete_snippet', nonce: ECOMAI_Admin.nonce, id: row.dataset.id } );
				if ( res.success ) {
					row.remove();
					toast( ecomaiT( 'Snippet deleted.' ), 'success' );
					// If no snippets left, show the "empty" message.
					if ( table && table.querySelectorAll( 'tr[data-id]' ).length === 0 ) {
						const empty = document.getElementById( 'ecomai-snippets-empty' );
						if ( empty ) empty.classList.remove( 'ecomai-hidden' );
					}
					notifyKbChanged();
				} else {
					toast( ecomaiT( 'Delete failed.' ), 'error' );
				}
			}
		} );
	}

	return { initDocumentUpload, initDocuments, initSnippets };
} );

// Range sliders: show the chosen value next to the slider named in data-display.
document.addEventListener( 'input', function ( e ) {
	var el = e.target;
	if ( ! el || ! el.classList || ! el.classList.contains( 'ecomai-range' ) ) {
		return;
	}
	var id = el.getAttribute( 'data-display' );
	var out = id ? document.getElementById( id ) : null;
	if ( out ) {
		out.textContent = el.value;
	}
} );
