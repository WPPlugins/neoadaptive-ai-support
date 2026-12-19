/* Admin script of one screen: Conversations (and the Dashboard's export button).
   Loaded on that screen only, after admin/assets/admin.js, which calls the start functions returned
   below at their usual place in its start-up sequence (see the screenKit there). */
window.ecomaiAdminScreens = window.ecomaiAdminScreens || [];
window.ecomaiAdminScreens.push( function ( kit ) {
	'use strict';
	const { escapeHtml, ecomaiAdminText, ajax, ecomaiConfirm, toast, ecomaiT } = kit;


	/* =========================================================
	   Conversations — Expand Row, Filter, Export
	========================================================= */

	/**
	 * Removes internal markers ([ECOMAI_…:...]) from message content: they are never shown.
	 *
	 * @param  {string} content Raw message content.
	 * @return {string}
	 */
	function stripInternalMarkers( content ) {
		return content.replace( /\[ECOMAI_[A-Z_]+:[^\]]+\]/g, '' ).trim();
	}

	/**
	 * Format message text for display (handles lists, bold, links, etc.)
	 * Matches the formatMessage() function from chat.js
	 *
	 * @param {string}  raw     Message content.
	 * @param {boolean} [plain] True for the customer's own words: shown as typed, only a web address becomes a link.
	 */
	function formatAdminMessage( raw, plain ) {
		let html = escapeHtml( raw );

		if ( ! plain ) {
			// Bold: **text**
			html = html.replace( /\*\*(.*?)\*\*/g, '<strong>$1</strong>' );

			// Markdown links: [text](url)
			html = html.replace( /\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, function( match, label, url ) {
				return '<a href="' + escapeEscapedTextAttr( url ) + '" target="_blank" rel="noopener noreferrer" class="ecomai-link">' + label + '</a>';
			} );
		}

		// Bare URLs: convert standalone URLs to clickable links
		html = html.replace( /(^|[\s\n])(https?:\/\/[^\s<]+?)(?=[\s\n<]|$)/gm, function( match, prefix, url ) {
			return prefix + '<a href="' + escapeEscapedTextAttr( url ) + '" target="_blank" rel="noopener noreferrer" class="ecomai-link">' + url + '</a>';
		} );

		// A visitor's own words are shown as typed: "1029. Still waiting", "# 12", "- no thanks" or
		// "5**2" are sentences, not a list, a heading or bold. Only a web address became a link above.
		if ( plain ) {
			return html.replace( /\n/g, '<br>' );
		}

		// Process lines for lists and headings
		const lines = html.split( '\n' );
		let out = [];
		let inUl = false;
		let inOl = false;

		for ( let i = 0; i < lines.length; i++ ) {
			const line = lines[ i ];

			// Headings: ### text
			const headingMatch = line.match( /^(#{1,4})\s+(.+)$/ );
			if ( headingMatch ) {
				if ( inUl ) { out.push( '</ul>' ); inUl = false; }
				if ( inOl ) { out.push( '</ol>' ); inOl = false; }
				const level = Math.min( headingMatch[1].length + 2, 6 );
				out.push( `<h${level} class="ecomai-heading">${headingMatch[2]}</h${level}>` );
				continue;
			}

			// Bullet list: - item  or  * item
			const bulletMatch = line.match( /^[\-\u2022\*]\s+(.+)$/ );
			if ( bulletMatch ) {
				if ( inOl ) { out.push( '</ol>' ); inOl = false; }
				if ( ! inUl ) { out.push( '<ul class="ecomai-list">' ); inUl = true; }
				out.push( `<li>${bulletMatch[1]}</li>` );
				continue;
			}

			// Numbered list: 1. item. Up to three digits: "2024. A good year" is a sentence, not item 2024.
			const numMatch = line.match( /^(\d{1,3})[\.\)]\s+(.+)$/ );
			if ( numMatch ) {
				if ( inUl ) { out.push( '</ul>' ); inUl = false; }
				if ( ! inOl ) {
					// The list starts at the number it was written with, so one that goes on at 4
					// after a paragraph does not start again at 1.
					const first = parseInt( numMatch[1], 10 );
					out.push( '<ol class="ecomai-list"' + ( 1 !== first ? ' start="' + first + '"' : '' ) + '>' );
					inOl = true;
				}
				out.push( `<li>${numMatch[2]}</li>` );
				continue;
			}

			// Skip blank lines without closing the list
			if ( ! line.trim() ) {
				continue;
			}

			// Regular line — close any open list first
			if ( inUl ) { out.push( '</ul>' ); inUl = false; }
			if ( inOl ) { out.push( '</ol>' ); inOl = false; }
			out.push( line );
		}

		if ( inUl ) out.push( '</ul>' );
		if ( inOl ) out.push( '</ol>' );

		html = out.join( '\n' );

		// Newlines to <br>, but not right after block elements
		html = html.replace( /\n/g, '<br>' );
		html = html.replace( /(<\/(?:ul|ol|li|h[1-6])>)<br>/g, '$1' );
		html = html.replace( /<br>(<(?:ul|ol|li|h[1-6])[ >])/g, '$1' );

		return html;
	}

	function escapeEscapedTextAttr( text ) {
		return String( text == null ? '' : text )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function initConversations() {

		function shouldIgnoreConversationRowToggle( target ) {
			return !! target.closest( [
				'a',
				'button',
				'input',
				'select',
				'textarea',
				'label',
				'summary',
				'[role="button"]',
				'[role="link"]',
				'[contenteditable="true"]',
				'.ecomai-col-handler',
				'.ecomai-conv-detail-row'
			].join( ',' ) );
		}

		function setConversationRowExpanded( row, isExpanded ) {
			if ( ! row ) return;
			row.classList.toggle( 'ecomai-conv-row--open', !! isExpanded );
			row.setAttribute( 'aria-expanded', isExpanded ? 'true' : 'false' );

			const expandBtn = row.querySelector( '.ecomai-expand-conv' );
			if ( expandBtn ) {
				expandBtn.setAttribute( 'aria-expanded', isExpanded ? 'true' : 'false' );
			}
		}

		function triggerConversationRowToggle( row ) {
			const expandBtn = row?.querySelector( '.ecomai-expand-conv' );
			if ( expandBtn ) {
				expandBtn.click();
			}
		}

		// --- Expand / Collapse conversation detail rows ---
		document.addEventListener( 'click', async e => {
			const expandBtn = e.target.closest( '.ecomai-expand-conv' );
			if ( expandBtn ) {
				e.stopPropagation();
				const row       = expandBtn.closest( '.ecomai-conv-row' );
				const id        = row?.dataset.id;
				const sessionId = expandBtn.dataset.session || row?.dataset.session;
				const detail    = document.getElementById( `ecomai-detail-${id}` );
				if ( ! detail ) return;

				// Toggle visibility.
				const isOpen = ! detail.classList.contains( 'ecomai-hidden' );
				if ( isOpen ) {
					detail.classList.add( 'ecomai-hidden' );
					setConversationRowExpanded( row, false );
					return;
				}

				detail.classList.remove( 'ecomai-hidden' );
				setConversationRowExpanded( row, true );

				// Sound plays from polling detection now, not from opening conversations

				// Load conversation if not already loaded.
				const thread = document.getElementById( `ecomai-thread-${id}` );
				if ( thread && thread.dataset.loaded !== '1' ) {
					thread.innerHTML = '<div class="ecomai-loading-thread"><span>' + escapeHtml( ecomaiAdminText( 'conv_loading_conversation', 'Loading conversation…' ) ) + '</span></div>';
					try {
						const res = await ajax( { action: 'ecomai_get_conversation', nonce: ECOMAI_Admin.nonce, session_id: sessionId } );
						if ( res.success && res.data ) {
							// Blocked-user banner is rendered server-side in conversations.php.
							if ( res.data?.messages ) {
							const messages = typeof res.data.messages === 'string' ? JSON.parse( res.data.messages ) : res.data.messages;
							if ( ! Array.isArray( messages ) ) {
								throw new Error( 'Messages is not an array' );
							}
							thread.innerHTML = messages.map( (m, idx) => {
								// v2.6.35 — Per-handover rating sentinel. The server
								// (ajax_get_conversation) merges rows from
								// ecomai_agent_sessions with non-null `rating` into the
								// message timeline as `{role:'rating', agent_name,
								// rating, timestamp}` entries. We render them as a
								// distinct mid-thread badge so the admin sees:
								//   "Customer rated (agent name) — ★★★★★    14:22"
								// inline between the agent's last message and the
								// "handed back to AI" system message. Branch first
								// so the standard text rendering below is skipped
								// (the text rendering would no-op on a
								// blank content field anyway, but explicit is safer).
								if ( m && m.role === 'rating' ) {
									const r = Math.max( 0, Math.min( 5, parseInt( m.rating, 10 ) || 0 ) );
									const stars = '★'.repeat( r ) + '☆'.repeat( 5 - r );
									const safeAgent = escapeHtml( m.agent_name || '—' );
									let ratingTs = '';
									if ( m.timestamp ) {
										try {
											let dt;
											if ( typeof m.timestamp === 'number' ) {
												dt = new Date( m.timestamp * 1000 );
											} else if ( typeof m.timestamp === 'string' ) {
												// Stored in the site's time ("Y-m-d H:i:s"): shown as written, not moved to another time zone.
												const at = m.timestamp.match( /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/ );
												if ( at ) {
													ratingTs = at[3] + '/' + at[2] + '/' + at[1] + ' ' + at[4] + ':' + at[5];
												}
											}
											if ( dt ) {
												const day = String( dt.getDate() ).padStart( 2, '0' );
												const month = String( dt.getMonth() + 1 ).padStart( 2, '0' );
												const year = dt.getFullYear();
												const hrs = String( dt.getHours() ).padStart( 2, '0' );
												const mins = String( dt.getMinutes() ).padStart( 2, '0' );
												ratingTs = day + '/' + month + '/' + year + ' ' + hrs + ':' + mins;
											}
										} catch ( e ) {}
									}
									const tsHtml = ratingTs ? '<span class="ecomai-thread-rating-ts">' + ratingTs + '</span>' : '';
									// Tone class for color: 1-2★ = bad, 3★ = neutral, 4-5★ = good.
									const tone = r >= 4 ? 'ecomai-thread-rating--good' : ( r <= 2 ? 'ecomai-thread-rating--bad' : 'ecomai-thread-rating--neutral' );
									return '<div class="ecomai-thread-rating ' + tone + '">' +
										'<span class="ecomai-thread-rating-icon">⭐</span> ' +
										'<span class="ecomai-thread-rating-text">' + escapeHtml( ecomaiT( 'Customer rated {agent}' ) ).replace( '{agent}', () => '<strong>' + safeAgent + '</strong>' ) + '</span>' +
										'<span class="ecomai-thread-rating-stars" aria-label="' + r + ' / 5">' + stars + '</span>' +
										tsHtml +
									'</div>';
								}
								const cleanText = stripInternalMarkers( m.content || '' );
								// Use advanced formatting for lists, bold, links, etc.
								const text = formatAdminMessage( cleanText, m.role === 'user' );
								// Determine sender label and CSS class based on message role
								let senderLabel = escapeHtml( ecomaiT( 'AI' ) );
								let cssRole = 'assistant';
								if ( m.role === 'user' ) {
									senderLabel = escapeHtml( ecomaiT( 'Customer' ) );
									cssRole = 'user';
								} else if ( m.role === 'human' ) {
									// v2.8.104 — surface the agent's actual name
									// instead of the generic "Agent". The name is stamped into
									// the messages JSON at send time by
									// ECOMAI_Admin_Conversation_Actions::ajax_send_agent_message() since v2.8.104.
									// Legacy rows (pre-v2.8.104) have no agent_name and fall back
									// cleanly. escapeHtml is in scope at this rendering site.
									const agentName = ( m.agent_name && typeof m.agent_name === 'string' ) ? m.agent_name.trim() : '';
									senderLabel = agentName ? escapeHtml( agentName ) : escapeHtml( ecomaiT( 'Agent' ) );
									cssRole = 'agent';
								}
								// Format timestamp from either MySQL format (YYYY-MM-DD HH:MM:SS) or Unix timestamp to DD/MM/YYYY HH:MM
								let timestamp = '';
								if ( m.timestamp ) {
									try {
										let dateObj;
										// Check if timestamp is a Unix timestamp (number) or MySQL format (string)
										if ( typeof m.timestamp === 'number' ) {
											// Unix timestamp - convert to milliseconds and create Date object
											dateObj = new Date( m.timestamp * 1000 );
										} else if ( typeof m.timestamp === 'string' && m.timestamp.includes( '-' ) ) {
											// MySQL format (YYYY-MM-DD HH:MM:SS) - stored in UTC
											const parts = m.timestamp.split( ' ' );
											const date = parts[0];
											const time = parts[1];
											if ( date && time ) {
												// Parse as UTC by appending 'Z' and use ISO 8601 format
												const isoString = `${date}T${time}Z`;
												dateObj = new Date( isoString );
											}
										}

										if ( dateObj ) {
											const day = String( dateObj.getDate() ).padStart( 2, '0' );
											const month = String( dateObj.getMonth() + 1 ).padStart( 2, '0' );
											const year = dateObj.getFullYear();
											const hrs = String( dateObj.getHours() ).padStart( 2, '0' );
											const mins = String( dateObj.getMinutes() ).padStart( 2, '0' );
											timestamp = `${day}/${month}/${year} ${hrs}:${mins}`;
										}
									} catch ( e ) {
										console.warn( 'Error parsing timestamp:', m.timestamp, e );
									}
								}
								const timestampHtml = timestamp ? `<div class="ecomai-thread-timestamp">${timestamp}</div>` : '';
								// A message made of internal markers only has nothing to show.
								if ( ! text ) {
									return '';
								}
								return `<div class="ecomai-thread-msg ${cssRole}"><div class="ecomai-thread-content"><div class="ecomai-thread-bubble"><strong>${senderLabel}:</strong> ${text}</div>${timestampHtml}</div></div>`;
							} ).join( '' );
							thread.dataset.loaded = '1';
						} else {
							thread.innerHTML = '<p class="ecomai-text-muted">' + escapeHtml( ecomaiT( 'No messages in this conversation.' ) ) + '</p>';
						}
					} else {
						thread.innerHTML = '<p class="ecomai-text-muted">' + escapeHtml( ecomaiT( 'Could not load conversation.' ) ) + '</p>';
					}
				} catch ( err ) {
					console.error( 'Error loading conversation:', err );
					thread.innerHTML = '<p class="ecomai-text-muted">' + escapeHtml( ecomaiT( 'Error loading conversation: {error}', { error: err.message } ) ) + '</p>';
				}
				}
					return;
				}

			const rowClick = e.target.closest( '.ecomai-conv-row' );
			if ( rowClick && ! shouldIgnoreConversationRowToggle( e.target ) ) {
				triggerConversationRowToggle( rowClick );
				return;
			}

			// --- Delete single conversation ---
			const deleteBtn = e.target.closest( '.ecomai-delete-conv' );
			if ( deleteBtn ) {
				e.stopPropagation();
				if ( ! await ecomaiConfirm( ecomaiT( 'Delete Conversation' ), ecomaiT( 'Delete this conversation permanently? This cannot be undone.' ), ecomaiT( 'Delete' ), 'danger' ) ) return;
				const id  = deleteBtn.dataset.id;
				const res = await ajax( { action: 'ecomai_delete_conversation', nonce: ECOMAI_Admin.nonce, id } );
				if ( res.success ) {
					const row    = deleteBtn.closest( '.ecomai-conv-row' );
					const detail = document.getElementById( `ecomai-detail-${id}` );
					row?.remove();
					detail?.remove();
					toast( res.data?.message || ecomaiT( 'Conversation deleted.' ), 'success' );
				} else {
					toast( res.data?.message || ecomaiT( 'Delete failed.' ), 'error' );
				}
				return;
			}
		} );

		document.addEventListener( 'keydown', e => {
			const row = e.target.closest( '.ecomai-conv-row' );
			if ( ! row || e.target !== row || ( e.key !== 'Enter' && e.key !== ' ' ) ) {
				return;
			}
			e.preventDefault();
			triggerConversationRowToggle( row );
		} );

		// --- Export CSV (form-post download, not AJAX JSON) ---
		document.getElementById( 'ecomai-export-csv-btn' )?.addEventListener( 'click', () => {
			// Build a hidden form to POST to admin-ajax.php — the server responds with
			// Content-Disposition: attachment, which triggers a file download.
			const form   = document.createElement( 'form' );
			form.method  = 'POST';
			form.action  = ECOMAI_Admin.ajax_url;
			form.style.display = 'none';

			const fields = {
				action: 'ecomai_export_conversations',
				nonce:  ECOMAI_Admin.nonce,
			};

			// Every filter of the page address, so the export matches the list on screen.
			new URLSearchParams( window.location.search ).forEach( ( value, key ) => {
				if ( key !== 'page' && key !== 'paged' && key !== 'action' && key !== 'nonce' && value !== '' ) {
					fields[ key ] = value;
				}
			} );

			Object.keys( fields ).forEach( k => {
				const input  = document.createElement( 'input' );
				input.type   = 'hidden';
				input.name   = k;
				input.value  = fields[ k ];
				form.appendChild( input );
			} );

			document.body.appendChild( form );
			form.submit();
			form.remove();
		} );

		// --- Select All checkbox ---
		const selectAll = document.getElementById( 'ecomai-select-all' );
		if ( selectAll ) {
			selectAll.addEventListener( 'change', () => {
				document.querySelectorAll( '.ecomai-row-checkbox' ).forEach( cb => {
					cb.checked = selectAll.checked;
				} );
				updateSelectedCount();
			} );
		}

		// --- Individual checkboxes → update count ---
		document.addEventListener( 'change', e => {
			if ( e.target.classList.contains( 'ecomai-row-checkbox' ) ) {
				updateSelectedCount();
			}
		} );

		// --- Bulk Apply ---
		document.getElementById( 'ecomai-bulk-apply-btn' )?.addEventListener( 'click', async () => {
			const action = document.getElementById( 'ecomai-bulk-action-select' )?.value;
			if ( ! action ) {
				toast( ecomaiT( 'Please select a bulk action.' ), 'error' );
				return;
			}

			const checked = document.querySelectorAll( '.ecomai-row-checkbox:checked' );
			if ( checked.length === 0 ) {
				toast( ecomaiT( 'No conversations selected.' ), 'error' );
				return;
			}

			if ( action === 'delete' ) {
				if ( ! await ecomaiConfirm( ecomaiT( 'Bulk Delete' ), ecomaiT( 'Delete {count} conversation(s) permanently? This cannot be undone.', { count: checked.length } ), ecomaiT( 'Delete All' ), 'danger' ) ) return;
			}
			if ( action === 'archive' ) {
				if ( ! await ecomaiConfirm( ecomaiT( 'Bulk Archive' ), ecomaiT( 'Archive {count} conversation(s)?', { count: checked.length } ), ecomaiT( 'Archive' ), 'warning' ) ) return;
			}

			const ids = Array.from( checked ).map( cb => cb.value );
			const body = new FormData();
			body.append( 'action', 'ecomai_bulk_conversations' );
			body.append( 'nonce',  ECOMAI_Admin.nonce );
			body.append( 'bulk_action', action );
			ids.forEach( id => body.append( 'ids[]', id ) );

			const res = await fetch( ECOMAI_Admin.ajax_url, { method: 'POST', body } ).then( r => r.json() );

			if ( res.success ) {
				const isClassifyAction = [ 'reclassify_tags', 'reclassify_sentiment', 'reclassify_all' ].includes( action );
				if ( isClassifyAction ) {
					// Reclassify actions: refresh affected rows via AJAX instead of reloading
					// the entire page (reload can trigger "not allowed" errors on this host).
					toast( res.data?.message || ecomaiT( 'Done. Refreshing rows…' ), 'success' );
					ids.forEach( id => refreshConversationRow( id ) );
				} else {
					// Remove affected rows from DOM.
					checked.forEach( cb => {
						const row    = cb.closest( 'tr' );
						const id     = cb.value;
						const detail = document.getElementById( `ecomai-detail-${id}` );
						row?.remove();
						detail?.remove();
					} );
				}
				if ( selectAll ) selectAll.checked = false;
				updateSelectedCount();
				if ( ! isClassifyAction ) toast( res.data?.message || ecomaiT( 'Done.' ), 'success' );
			} else {
				toast( res.data?.message || ecomaiT( 'Bulk action failed.' ), 'error' );
			}
		} );

		// v2.8.52 — Filter auto-submit on change is REMOVED. The legacy
		// "auto-submit on every select / date input change" was sensible
		// when the filter form was a single row of 4 inputs, but v2.8.38
		// expanded it to ~11 selects + date inputs inside a collapsible
		// filters card AND added an explicit "Apply filters" button as
		// the canonical commit gate. With auto-submit ON, admins editing
		// Status → Sentiment → Date From triggered THREE page reloads +
		// three full conversation queries when they meant to commit once.
		// Net effect on connection-limited shared hosts:
		// burst pressure on the DB pool that contributes to "Error
		// establishing a database connection" errors. Quick Filter chips
		// above the form have their own URL builders (immediate apply —
		// they don't depend on form submission); the search input is type="text" and was
		// never caught by this selector. So removing auto-submit affects
		// ONLY the filters card's intermediate-state behavior, and the
		// Apply button (already present, already wired) does the commit.

	}

	/**
	 * Refresh a single conversation row's Tags + Sentiment badges via AJAX.
	 * Used after bulk reclassify actions so we don't have to reload the page.
	 */
	async function refreshConversationRow( convId ) {
		try {
			const row = document.querySelector( `.ecomai-conv-row[data-id="${convId}"]` );
			if ( ! row ) return;
			const sessionId = row.getAttribute( 'data-session' );
			if ( ! sessionId ) return;

			const body = new FormData();
			body.append( 'action', 'ecomai_get_conversation' );
			body.append( 'nonce', ECOMAI_Admin.nonce );
			body.append( 'session_id', sessionId );
			const res = await fetch( ECOMAI_Admin.ajax_url, { method: 'POST', body } ).then( r => r.json() );
			if ( ! res.success ) return;

			const conv = res.data;
			const tagsCell = row.querySelector( 'td.ecomai-col-tags' );
			const sentCell = row.querySelector( 'td.ecomai-col-sentiment' );

			// Tag palette — must match the PHP $tag_badges array in conversations.php.
			// Tag badges and older tag names, from ECOMAI_Conversation::tag_badges().
			const tagBadges = ( window.ECOMAI_Admin && window.ECOMAI_Admin.tagBadges ) || {};
			const tagAliases = {};
			Object.keys( tagBadges ).forEach( key => ( tagBadges[ key ].aliases || [] ).forEach( alias => { tagAliases[ alias ] = key; } ) );
			const sentLabels = {
				positive:   { label: ecomaiT( 'Positive' ),   color: '#10b981', icon: '😊' },
				neutral:    { label: ecomaiT( 'Neutral' ),    color: '#6b7280', icon: '😐' },
				negative:   { label: ecomaiT( 'Negative' ),   color: '#ef4444', icon: '😞' },
				frustrated: { label: ecomaiT( 'Frustrated' ), color: '#dc2626', icon: '😠' },
			};

			if ( tagsCell ) {
				const tags = ( conv.tags || '' ).split( ',' ).map( t => t.trim() ).filter( Boolean );
				if ( tags.length ) {
					tagsCell.innerHTML = tags.map( t => {
						const tb = tagBadges[ tagAliases[ t ] || t ];
						if ( ! tb ) return '<span class="ecomai-tag-badge ecomai-tag-badge--custom">' + escapeHtml( t ) + '</span>';
						const extraClass = tb.class ? ` ${tb.class}` : '';
						const style = tb.class ? '' : ` style="background:${tb.color};"`;
						return `<span class="ecomai-tag-badge${extraClass}"${style}>${tb.icon} ${tb.label}</span>`;
					} ).join( '' );
				} else {
					tagsCell.innerHTML = '<span class="ecomai-tag-badge ecomai-tag-none">—</span>';
				}
			}
			if ( sentCell ) {
				const sent = conv.sentiment || 'neutral';
				const sb   = sentLabels[ sent ] || sentLabels.neutral;
				sentCell.innerHTML = `<span class="ecomai-sentiment-badge" style="color:${sb.color};" title="${sb.label}">${sb.icon} ${sb.label}</span>`;
			}
		} catch ( e ) {
			console.warn( '[ECOMAI] refreshConversationRow error', e );
		}
	}

	function updateSelectedCount() {
		const countEl = document.getElementById( 'ecomai-selected-count' );
		if ( ! countEl ) return;
		const n = document.querySelectorAll( '.ecomai-row-checkbox:checked' ).length;
		countEl.textContent = n > 0 ? `${n} selected` : '';
	}


	return { initConversations };
} );
