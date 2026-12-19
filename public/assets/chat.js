/**
 * NeoAdaptive AI Support — Chat Widget JS
 *
 * Vanilla JS, ES6+. No jQuery dependency.
 * @package ECOMAI
 */

( function () {
	'use strict';

	/* =========================================================
	   Config (injected by PHP via wp_localize_script)
	========================================================= */
	const cfg = window.ecomaiChat || {};

	/* A page served from a cache can carry a security token older than WordPress accepts (12 to 24
	   hours): the first message would then fail with "Your session has expired". The chat fetches a
	   fresh token when the page is more than six hours old, and again when a message is refused as
	   expired. Every request reads cfg.nonce when it is sent. */
	let ecomaiNonceAt = ( Number( cfg.nonceAt ) || 0 ) * 1000;
	function nonceIsOld() {
		return ! ecomaiNonceAt || Date.now() - ecomaiNonceAt > 6 * 3600 * 1000;
	}
	async function refreshNonce() {
		try {
			const body = new FormData();
			body.append( 'action', 'ecomai_fresh_nonce' );
			const r = await fetch( cfg.ajaxUrl, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' } );
			const j = await r.json();
			if ( j && j.success && j.data && j.data.nonce ) {
				cfg.nonce     = j.data.nonce;
				ecomaiNonceAt = Date.now();
				return true;
			}
		} catch ( e ) { /* offline: keep the token we have */ }
		return false;
	}

	// Logging is silent for visitors. It is switched on by `cfg.debug`, which
	// the server sets only for a signed-in administrator, when WP_DEBUG is on or
	// when the page is opened with ?ecomai_debug=1. Everything in this file logs through `console`,
	// which is shadowed here by a no-op object unless debugging.
	const ecomaiNoop = function () {};
	const console = cfg.debug
		? window.console
		: { log: ecomaiNoop, info: ecomaiNoop, debug: ecomaiNoop, warn: ecomaiNoop, error: ecomaiNoop, table: ecomaiNoop, group: ecomaiNoop, groupEnd: ecomaiNoop };

	if ( cfg.debug ) {
		// Debug helpers for the browser console.
		window.ecomaiDebug = {
			productLinks: () => {
				console.log( '%c[ECOMAI DEBUG] Current Product Links:', 'color: blue; font-weight: bold;' );
				const links = window.ecomaiProductLinks || cfg.productLinks || [];
				if ( ! links.length ) {
					console.log( '%c⚠️ No product links found!', 'color: red;' );
					return;
				}
				console.table( links.map( p => ({
					name: p.name,
					url: p.url ? '✓' : '✗',
					image: p.image_url ? '✓ ' + p.image_url.substring( 0, 50 ) + '...' : '✗',
					price: p.price || '—'
				}) ) );
			},
			bubbleText: () => {
				console.log( '%c[ECOMAI DEBUG] Last Bot Message Text:', 'color: blue; font-weight: bold;' );
				const bubble = document.querySelector( '.ecomai-msg--bot:last-child .ecomai-msg__bubble' );
				if ( ! bubble ) {
					console.log( '%c⚠️ No bot message found!', 'color: red;' );
					return;
				}
				console.log( bubble.textContent );
			},
			matchAnalysis: () => {
				console.log( '%c[ECOMAI DEBUG] Product Name Matching Analysis:', 'color: blue; font-weight: bold;' );
				const links = window.ecomaiProductLinks || cfg.productLinks || [];
				const bubble = document.querySelector( '.ecomai-msg--bot:last-child .ecomai-msg__bubble' );
				if ( ! bubble || ! links.length ) {
					console.log( '%c⚠️ Missing data for analysis', 'color: red;' );
					return;
				}
				const text = bubble.textContent.toLowerCase();
				links.forEach( p => {
					const nameLC = p.name.toLowerCase();
					const found = text.includes( nameLC );
					console.log( `%c${p.name}: ${found ? '✓ FOUND' : '✗ NOT FOUND'}`, found ? 'color: green;' : 'color: red;' );
				} );
			}
		};
		console.log( '[ECOMAI] Debug functions available. Type: ecomaiDebug.productLinks(), ecomaiDebug.bubbleText(), ecomaiDebug.matchAnalysis()' );
	}

	/* =========================================================
	   State
	========================================================= */
	const state = {
		open:                    false,
		sessionId:               null,
		messages:                [],
		unread:                  0,
		rateLimitHit:            false,
		rateLimitCount:          0,
		awaitingReply:           false,
		escalationFormShown:     false,
		awaitingUserInfo:        false,
		userEmail:               '',
		escalationFormSubmitted: false,
		hasExistingContact:      false,
		messagePollingInterval:  null,
		lastAgentMessageTime:    0,
		conversationStatus:      'active',
		lastConversationStatus:  null,
		blockedMessageShown:     false,
		userIsTyping:            false,
		userTypingTimeout:       null,
		agentTypingShown:        false,
		// Read-receipt watermark (Unix timestamp, GMT), taken from the server's answers. A user
		// message with a `data-ts` up to it shows ✓✓ (read), a later one ✓ (delivered).
		lastReadAt:              0,
	};

	/* =========================================================
	   DOM references (populated after DOMContentLoaded)
	========================================================= */
	let dom = {};

	/* =========================================================
	   Utilities
	========================================================= */

	function escHtml( str ) {
		const div = document.createElement( 'div' );
		div.textContent = str;
		return div.innerHTML;
	}

	/**
	 * Decides whether a link opens in a new tab.
	 *
	 * Same tab for pages of this site (the conversation is restored on the next
	 * page); new tab for other sites and for downloadable files or media of this
	 * site. "www." is ignored when host names are compared.
	 *
	 * @param {string} url Absolute or relative URL.
	 * @returns {boolean} true if link should open in a new tab.
	 */
	function shouldOpenInNewTab( url ) {
		try {
			const parsed = new URL( url, window.location.href );
			const currentHost = window.location.hostname.replace( /^www\./i, '' );
			const linkHost    = parsed.hostname.replace( /^www\./i, '' );

			// Different hostname = external destination = new tab.
			if ( linkHost !== currentHost ) return true;

			// Same hostname but the URL ends in a downloadable file extension
			// (knowledge-base PDF, video, spreadsheet, archive, audio).
			// The customer is opening a file, not navigating site pages —
			// keep their chat tab alive while they consume the file.
			const fileExtPattern = /\.(pdf|doc|docx|xls|xlsx|ppt|pptx|csv|txt|zip|tar|gz|mp4|mov|avi|webm|mkv|mp3|wav|ogg|flac|m4a|epub|odt|ods)(\?|#|$)/i;
			if ( fileExtPattern.test( parsed.pathname + parsed.search + parsed.hash ) ) return true;

			return false;
		} catch ( e ) {
			// Malformed URL — default to same-tab (safer; avoids producing
			// a popup for a URL we couldn't parse).
			return false;
		}
	}

	/**
	 * Builds the target= and rel= attribute pair for a link based on policy.
	 * @param {string} url
	 * @returns {string} HTML attribute fragment, e.g. ' target="_blank" rel="noopener noreferrer"' or '' for same-tab.
	 */
	function linkTargetAttrs( url ) {
		// rel="noopener noreferrer" on _blank prevents window.opener exploits
		// and Referer leakage. On same-tab links neither flag is meaningful,
		// so we return an empty string to keep the markup clean.
		return shouldOpenInNewTab( url ) ? ' target="_blank" rel="noopener noreferrer"' : '';
	}

	/**
	 * Converts plain text into rich HTML:
	 *  - Markdown-style links: [text](url)
	 *  - Bare URLs: https://example.com
	 *  - Bold: **text**
	 *  - Bullet lists: lines starting with - or *
	 *  - Numbered lists: lines starting with 1. 2. etc.
	 *  - Headings: ### text
	 *  - Newlines to <br>
	 *
	 * @param {string}  raw     Raw (unescaped) message content.
	 * @param {boolean} [plain] True for the visitor's own words: shown as typed, only a web address becomes a link.
	 * @returns {string} HTML string safe for innerHTML.
	 */
	function formatMessage( raw, plain ) {
		let html = escHtml( raw );
		console.log( '[ECOMAI] formatMessage input:', raw.substring(0, 150) );

		// Bold: **text**
		if ( ! plain ) {
			html = html.replace( /\*\*(.*?)\*\*/g, '<strong>$1</strong>' );
		}

		// Italic: *text* - DISABLED to prevent theme styling conflicts
		// html = html.replace( /(?<!\*)\*([^*]+)\*(?!\*)/g, '<em>$1</em>' );

		// Markdown links: [text](url). target= is chosen per URL (shouldOpenInNewTab()).
		console.log( '[ECOMAI] Before markdown links:', html.substring(0, 200) );
		if ( ! plain ) {
			html = html.replace( /\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, function( match, label, url ) {
				return '<a href="' + _escapeEscapedTextAttr( url ) + '"' + linkTargetAttrs( url ) + ' class="ecomai-link">' + label + '</a>';
			} );
		}
		console.log( '[ECOMAI] After markdown links:', html.substring(0, 200) );

		// Bare URLs: convert standalone URLs to clickable links (same target rule).
		html = html.replace( /(^|[\s\n])(https?:\/\/[^\s<]+?)(?=[\s\n<]|$)/gm, function( match, prefix, url ) {
			return prefix + '<a href="' + _escapeEscapedTextAttr( url ) + '"' + linkTargetAttrs( url ) + ' class="ecomai-link">' + url + '</a>';
		} );

		// A visitor's own words are shown as typed: "1029. Still waiting", "# 12", "- no thanks" or
		// "5**2" are sentences, not a list, a heading or bold. Only a web address became a link above.
		if ( plain ) {
			return html.replace( /\n/g, '<br>' );
		}

		// Process lines for lists and headings.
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
				const level = Math.min( headingMatch[1].length + 2, 6 ); // ### = h5, #### = h6
				out.push( `<h${level} class="ecomai-heading">${headingMatch[2]}</h${level}>` );
				continue;
			}

			// Bullet list: - item  or  * item  or  • item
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

			// A blank line stays as an empty entry, shown as a paragraph break; an open
			// list stays open across it.
			if ( ! line.trim() ) {
				out.push( '' );
				continue;
			}

			// Regular line — close any open list first.
			if ( inUl ) { out.push( '</ul>' ); inUl = false; }
			if ( inOl ) { out.push( '</ol>' ); inOl = false; }
			out.push( line );
		}

		if ( inUl ) out.push( '</ul>' );
		if ( inOl ) out.push( '</ol>' );

		html = out.join( '\n' );

		// Newlines to <br>, but not right after block elements.
		html = html.replace( /\n/g, '<br>' );
		html = html.replace( /(<\/(?:ul|ol|li|h[1-6])>)<br>/g, '$1' );
		html = html.replace( /<br>(<(?:ul|ol|li|h[1-6])[ >])/g, '$1' );

		return html;
	}

	/**
	 * Returns the product links array — prefers config (page-load data),
	 * falls back to AJAX response data.
	 *
	 * @param {Array} ajaxProducts  Products from AJAX response (may be empty).
	 * @returns {Array}
	 */
	function getProductLinks( ajaxProducts ) {
		// Source 1: inline script (most reliable — pure JSON, no type coercion).
		if ( Array.isArray( window.ecomaiProductLinks ) && window.ecomaiProductLinks.length ) {
			return window.ecomaiProductLinks;
		}
		// Source 2: wp_localize_script config (may be object instead of array).
		let links = cfg.productLinks;
		if ( links && typeof links === 'object' && ! Array.isArray( links ) ) {
			links = Object.values( links );
		}
		if ( Array.isArray( links ) && links.length ) {
			return links;
		}
		// Source 3: AJAX response products.
		if ( Array.isArray( ajaxProducts ) && ajaxProducts.length ) {
			return ajaxProducts;
		}
		return [];
	}

	/**
	 * Post-processes a rendered message bubble to make product names clickable
	 * and add product images. Operates directly on the DOM after rendering.
	 *
	 * @param {HTMLElement} bubbleEl  The .ecomai-msg__bubble element.
	 * @param {Array}       products  Array of { name, url, price, image_url }.
	 */
	function linkifyProducts( bubbleEl, products ) {
		try {
			if ( ! products || ! Array.isArray( products ) || products.length === 0 ) {
				return;
			}

			if ( ! bubbleEl || ! bubbleEl.appendChild ) {
				console.warn( '[ECOMAI] Invalid bubble element for linkifyProducts' );
				return;
			}

			const list = products.filter( p => p && p.name && p.url ).slice( 0, PRODUCT_CARDS_MAX );
			if ( list.length === 0 ) {
				return;
			}

			// Compact cards: small thumbnail, name on two lines at most, price.
			// All styling lives in chat.css (.ecomai-product-grid / .ecomai-product-card).
			const gallery = document.createElement( 'div' );
			gallery.className = 'ecomai-product-grid';
			gallery.setAttribute( 'data-count', String( list.length ) );

			list.forEach( p => {
				const card = document.createElement( 'a' );
				card.href = p.url;
				// Same-tab navigation: product URLs are internal permalinks and
				// the widget restores its history on the next page.
				card.className = 'ecomai-product-card';

				const thumb = document.createElement( 'span' );
				thumb.className = 'ecomai-product-card__thumb';
				if ( p.image_url ) {
					const img = document.createElement( 'img' );
					img.src     = p.image_url;
					img.alt     = '';
					img.loading = 'lazy';
					img.onerror = function () { thumb.classList.add( 'ecomai-product-card__thumb--empty' ); img.remove(); };
					thumb.appendChild( img );
				} else {
					thumb.classList.add( 'ecomai-product-card__thumb--empty' );
				}

				const nameEl = document.createElement( 'span' );
				nameEl.className   = 'ecomai-product-card__name';
				nameEl.textContent = p.name;

				card.appendChild( thumb );
				card.appendChild( nameEl );

				if ( p.price ) {
					// Visible price: crossed regular price (when on sale) + price
					// to pay. The sentence for screen readers is in the markup but
					// visually hidden, never printed as text.
					const priceEl = document.createElement( 'span' );
					priceEl.className = 'ecomai-product-card__price';
					const visible = document.createElement( 'span' );
					visible.setAttribute( 'aria-hidden', 'true' );
					if ( p.regular_price ) {
						const was = document.createElement( 'del' );
						was.textContent = p.regular_price;
						visible.appendChild( was );
						visible.appendChild( document.createTextNode( ' ' ) );
					}
					const now = document.createElement( 'span' );
					now.className   = 'ecomai-product-card__price-now';
					now.textContent = p.price;
					visible.appendChild( now );
					const sr = document.createElement( 'span' );
					sr.className   = 'ecomai-sr-only';
					sr.textContent = p.price_label || p.price;
					priceEl.appendChild( visible );
					priceEl.appendChild( sr );
					card.appendChild( priceEl );
				}

				gallery.appendChild( card );
			} );

			bubbleEl.appendChild( gallery );
		} catch ( err ) {
			console.error( '[ECOMAI] linkifyProducts error:', err );
		}
	}

	// At most this many product cards under one reply.
	const PRODUCT_CARDS_MAX = 6;

	/**
	 * Which known products does a reply mention?
	 *
	 * Fallback for replies that arrive without the server's own list
	 * (`products_in_reply`): a product counts when the reply contains its link
	 * or its exact name. Longer names are matched first and blanked, so a short
	 * name is not found inside a longer one. No word list, any language.
	 *
	 * @param {string} content  Reply text (markdown).
	 * @param {Array}  products Known products ({ name, url, ... }).
	 * @returns {Array} Mentioned products in order of appearance, capped.
	 */
	function findProductsInReply( content, products ) {
		if ( ! content || ! Array.isArray( products ) || ! products.length ) {
			return [];
		}
		let text = String( content ).toLowerCase();
		const found = [];
		[ ...products ]
			.filter( p => p && p.name && p.url )
			.sort( ( a, b ) => b.name.length - a.name.length )
			.forEach( p => {
				let at = -1;
				const url = String( p.url ).toLowerCase().replace( /\/$/, '' );
				if ( url ) {
					at = text.indexOf( url );
				}
				const name = String( p.name ).toLowerCase();
				let from = 0;
				while ( true ) {
					const i = text.indexOf( name, from );
					if ( i === -1 ) break;
					const before = i > 0 ? text.charAt( i - 1 ) : ' ';
					const after  = i + name.length < text.length ? text.charAt( i + name.length ) : ' ';
					const isWordChar = c => /[\p{L}\p{N}]/u.test( c );
					if ( ! isWordChar( before ) && ! isWordChar( after ) ) {
						at = at === -1 ? i : Math.min( at, i );
						text = text.slice( 0, i ) + ' '.repeat( name.length ) + text.slice( i + name.length );
						break;
					}
					from = i + 1;
				}
				if ( at !== -1 ) {
					found.push( { at: at, product: p } );
				}
			} );
		return found.sort( ( a, b ) => a.at - b.at ).slice( 0, PRODUCT_CARDS_MAX ).map( f => f.product );
	}

	// (The old client-side product-card helpers that decided from fixed
	// phrases in the visitor's message were removed: cards now follow the
	// reply. See renderMessage() and findProductsInReply().)

	function formatTime( date ) {
		return date.toLocaleTimeString( document.documentElement.lang || [], { hour: '2-digit', minute: '2-digit' } );
	}

	function formatDateSep( date ) {
		const now   = new Date();
		const today = new Date( now.getFullYear(), now.getMonth(), now.getDate() );
		const d     = new Date( date.getFullYear(), date.getMonth(), date.getDate() );
		const diff  = ( today - d ) / 86400000;
		if ( diff < 2 ) {
			// "Today" / "Yesterday" in the language of the page.
			try {
				const word = new Intl.RelativeTimeFormat( document.documentElement.lang || undefined, { numeric: 'auto' } ).format( diff < 1 ? 0 : -1, 'day' );
				return word.charAt( 0 ).toUpperCase() + word.slice( 1 );
			} catch ( e ) {
				return diff < 1 ? 'Today' : 'Yesterday';
			}
		}
		return date.toLocaleDateString( document.documentElement.lang || [], { month: 'short', day: 'numeric' } );
	}

	/* =========================================================
	   Session ID
	========================================================= */

	// What a session id issued by the site looks like (ecomai_new_session_id() on the server).
	const ISSUED_SESSION = /^ecomai_[0-9a-f]{32}_[0-9a-f]{24}$/;
	let sessionRequest = null;

	/**
	 * Asks the site for a new session id and keeps it (in state and in localStorage) unless one
	 * was adopted in the meantime. One request at a time.
	 *
	 * @return {Promise<string>} The session id in use afterwards ('' when the site was not reached).
	 */
	function requestSession() {
		if ( sessionRequest ) {
			return sessionRequest;
		}
		const body = new FormData();
		body.append( 'action', 'ecomai_new_session' );
		sessionRequest = fetch( cfg.ajaxUrl, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' } )
			.then( r => r.json() )
			.then( j => {
				const id = j && j.success && j.data ? String( j.data.session_id || '' ) : '';
				let stored = '';
				try { stored = localStorage.getItem( 'ecomai_session_id' ) || ''; } catch ( e ) { /* disabled */ }
				if ( ISSUED_SESSION.test( stored ) ) {
					// Another tab, or the first answer, already brought one: use that one.
					if ( ! state.sessionId ) {
						state.sessionId = stored;
					}
				} else if ( ISSUED_SESSION.test( id ) && ! state.sessionId ) {
					state.sessionId = id;
					try {
						localStorage.setItem( 'ecomai_session_id', id );
						localStorage.setItem( 'ecomai_session_created_at', String( Date.now() ) );
					} catch ( e ) { /* quota or disabled — session still works in memory */ }
				}
				return state.sessionId || '';
			} )
			.catch( () => '' )
			.then( id => {
				sessionRequest = null;
				return id;
			} );
		return sessionRequest;
	}

	/**
	 * Resolves once the browser holds a session id: at once when one is stored, otherwise when
	 * the site has answered (or after four seconds without an answer).
	 *
	 * @return {Promise<void>}
	 */
	function sessionReady() {
		let stored = '';
		try { stored = localStorage.getItem( 'ecomai_session_id' ) || ''; } catch ( e ) { /* disabled */ }
		if ( ISSUED_SESSION.test( stored ) ) {
			return Promise.resolve();
		}
		return Promise.race( [
			requestSession(),
			new Promise( resolve => setTimeout( resolve, 4000 ) ),
		] ).then( () => {} );
	}

	/**
	 * Returns the visitor's session ID, minting a fresh one if:
	 *   - No session ID is stored yet, OR
	 *   - The stored session is older than the stale ceiling (90 days).
	 *
	 * The stale ceiling matches the default `ecomai_data_retention_days` (90)
	 * so local session IDs don't outlive their server-side rows. When a
	 * stale session is detected, all associated localStorage keys
	 * (session, history, form-submitted flag, created-at stamp) are
	 * cleared atomically to avoid orphans.
	 */
	function getOrCreateSession() {
		const STALE_MS = 90 * 24 * 60 * 60 * 1000; // 90 days
		let id           = null;
		let createdAtRaw = null;
		try {
			id           = localStorage.getItem( 'ecomai_session_id' );
			createdAtRaw = localStorage.getItem( 'ecomai_session_created_at' );
		} catch ( e ) { /* storage disabled: the chat works without a kept session */ }
		const createdAt    = createdAtRaw ? parseInt( createdAtRaw, 10 ) : 0;

		if ( id && createdAt && ( Date.now() - createdAt ) > STALE_MS ) {
			// Stale session — older than retention window. Reap everything
			// tied to the old ID so no orphaned history/form flags linger.
			try {
				localStorage.removeItem( 'ecomai_session_id' );
				localStorage.removeItem( 'ecomai_session_created_at' );
				localStorage.removeItem( 'ecomai_history_' + id );
				localStorage.removeItem( 'ecomai_form_submitted_' + id );
				localStorage.removeItem( 'ecomai_last_agent_ts_' + id );
				localStorage.removeItem( 'ecomai_unread_' + id );
			} catch ( e ) { /* quota or disabled — best effort */ }
			id = null;
		}

		// Only an id issued and signed by the site is accepted by the server (the id is what gives
		// access to the conversation). One made by an earlier version of this script is dropped.
		if ( id && ! ISSUED_SESSION.test( id ) ) {
			try {
				localStorage.removeItem( 'ecomai_session_id' );
				localStorage.removeItem( 'ecomai_session_created_at' );
				localStorage.removeItem( 'ecomai_history_' + id );
				localStorage.removeItem( 'ecomai_form_submitted_' + id );
				localStorage.removeItem( 'ecomai_last_agent_ts_' + id );
				localStorage.removeItem( 'ecomai_unread_' + id );
			} catch ( e ) { /* quota or disabled — best effort */ }
			id = null;
		}

		if ( ! id ) {
			// None yet: ask the site for one. Until it arrives the id is empty; the first message
			// sent without one starts the conversation under an id the server returns.
			requestSession();
			return '';
		}
		return id;
	}

	/* =========================================================
	   Contact form state (survives same-site navigation)
	========================================================= */

	/**
	 * Remembers that the hand-over contact form is open and waiting for the
	 * visitor, so it comes back when they click an in-site link before
	 * filling it in. sessionStorage (not localStorage): the open form belongs
	 * to this tab; closing the tab forgets it, a menu click does not.
	 */
	function formStateKey() {
		return 'ecomai_form_state_' + ( state.sessionId || '_nil_' );
	}

	function persistFormState() {
		if ( ! state.sessionId ) return;
		try {
			// Only while the form is actually waiting for input (not yet
			// submitted), so a completed session never shows it again.
			const formPending = state.escalationFormShown &&
			                    state.awaitingUserInfo &&
			                    ! state.escalationFormSubmitted;
			if ( formPending ) {
				sessionStorage.setItem( formStateKey(), JSON.stringify( { formPending: true } ) );
			} else {
				sessionStorage.removeItem( formStateKey() );
			}
		} catch ( e ) { /* quota or disabled — best effort */ }
	}

	function restoreFormState() {
		if ( ! state.sessionId ) return;
		try {
			const raw = sessionStorage.getItem( formStateKey() );
			if ( ! raw ) return;
			const data = JSON.parse( raw );
			// Re-show the contact form if it was pending when the user navigated
			// away. showContactForm() never inserts a second form, even if this
			// runs more than once or handleNeedsForm() fires shortly after.
			if ( data && data.formPending && ! state.escalationFormSubmitted ) {
				// Let the DOM settle (restoreHistory already ran) before inserting.
				setTimeout( () => showContactForm(), 300 );
			}
		} catch ( e ) { /* malformed or disabled — ignore */ }
	}

	function clearFormState() {
		try {
			sessionStorage.removeItem( formStateKey() );
		} catch ( e ) { /* disabled */ }
	}

	/* =========================================================
	   Widget open / close
	========================================================= */

	/**
	 * "Ask about this product" (button on product pages): opens the chat and puts a question
	 * about the product in the message box, ready for the visitor to complete. Nothing is sent.
	 *
	 * @param {string} name Product name.
	 */
	function askAboutProduct( name ) {
		if ( ! dom.fab || ! dom.input ) {
			return;
		}
		if ( ! state.open ) {
			openWidget();
		}
		const text = String( ( cfg.i18n && cfg.i18n.askProductPrefill ) || '' ).replace( '{product}', String( name || '' ) );
		if ( ! dom.input.disabled && '' === dom.input.value.trim() && text ) {
			dom.input.value = text;
			dom.input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}
		dom.input.focus();
		try {
			const end = dom.input.value.length;
			dom.input.setSelectionRange( end, end );
		} catch ( e ) { /* not a text field */ }
	}

	document.addEventListener( 'click', ( e ) => {
		const btn = e.target && e.target.closest ? e.target.closest( '[data-ecomai-ask-product]' ) : null;
		if ( ! btn ) {
			return;
		}
		e.preventDefault();
		askAboutProduct( btn.getAttribute( 'data-ecomai-ask-product' ) || '' );
	} );

	function openWidget() {
		state.open = true;
		dom.wrapper.classList.add( 'ecomai-widget--open' );
		dom.panel.setAttribute( 'aria-hidden', 'false' );
		dom.fab.setAttribute( 'aria-expanded', 'true' );
		dom.input.focus();
		clearUnread();
		sendPresence( 'online' );

		// The status check skipped at page load (see init) runs on first open.
		if ( state.sessionId && ! state.statusFetched ) {
			state.statusFetched = true;
			fetchConversationStatus();
		}

		// Draw the conversation again when there is no session yet, or when there is one
		// but the message area is empty (closeWidget() empties it during a hand-over).
		const needsRehydrate = ! state.sessionId
			|| ( dom.messages && dom.messages.children.length === 0 );
		if ( needsRehydrate ) {
			if ( ! state.sessionId ) {
				state.sessionId = getOrCreateSession();
			}
			const savedHistory = (() => {
				try { return localStorage.getItem( 'ecomai_history_' + state.sessionId ); } catch(e) { return null; }
			})();
			if ( savedHistory ) {
				// Session exists with history — restore and continue.
				restoreFormState();
				restoreHistory();
			} else if ( ! state.messages.length ) {
				// Genuinely new session AND no in-memory history — show welcome.
				// (If state.messages is non-empty but localStorage was cleared,
				// we leave the DOM empty rather than show a misleading welcome
				// screen on top of a live conversation.)
				renderWelcome();
				maybeShowStarterChips();
			}
		}

		scrollToBottom( true );
		startPollingForMessages();
	}

	function closeWidget( endConversation ) {
		state.open = false;
		dom.wrapper.classList.remove( 'ecomai-widget--open' );
		dom.panel.setAttribute( 'aria-hidden', 'true' );
		dom.fab.setAttribute( 'aria-expanded', 'false' );
		dom.fab.focus();

		// Closed-widget alerts:
		// When the conversation is in agent handover (with_agent / escalated),
		// we MUST keep polling alive. Without this, an agent's reply lands on the
		// server but the customer never sees the unread badge / hears the chime
		// because pollForAgentMessages() is dead. The poll loop itself transparently
		// backs off to 5s when state.open is false (see startPollingForMessages).
		// For pure-AI conversations there's nothing to poll for, so we still stop.
		const isAgentHandled = ( state.conversationStatus === 'with_agent' ||
		                         state.conversationStatus === 'escalated' );
		if ( ! isAgentHandled ) {
			stopPollingForMessages();
		} else {
			// Re-arm the polling interval at the closed cadence (5s) so we don't
			// keep firing every 2s while the customer's tab sits idle. The next
			// openWidget() call re-arms back to 2s.
			restartPollingAtCadence( 5000 );
		}

		// Send presence: 'offline' if ending, 'away' if just minimizing.
		sendPresence( endConversation ? 'offline' : 'away' );

		// Close or minimize the conversation.
		if ( endConversation && state.sessionId && state.messages.length > 0 ) {
			// Agent-handled and escalated conversations must NOT be closed or have
			// their localStorage wiped by the user clicking X.  The server already
			// guards this (close_conversation() marks idle instead of closed for
			// with_agent/escalated), but if we clear localStorage the user's chat
			// history is gone and a new session is created on next open — the user
			// loses all their messages, product cards, and checkout links.
			// Correct behaviour: just go offline.  The agent closes the conversation
			// from the admin panel, at which point fetchConversationStatus() will
			// see the 'closed' status and mint a fresh session automatically.
			const isAgentHandled = ( state.conversationStatus === 'with_agent' ||
			                         state.conversationStatus === 'escalated' );

			if ( isAgentHandled ) {
				// Presence-offline already sent above.  Mark idle on server so the
				// admin badge flips to 💤 but the session stays intact client-side.
				markConversationIdle();
				// Reset in-memory UI but leave localStorage untouched.
				state.open = false;
				updateHeaderStatus();
				if ( dom.messages ) dom.messages.innerHTML = '';
			} else {
				// Pure AI / normal conversation — mark idle on server (same as minimize).
				// We do NOT close or wipe the session: the same session ID stays in
				// localStorage so the visitor continues the exact same conversation
				// in the admin panel when they reopen the widget.
				// The server closes the conversation by itself once the presence signal
				// has been silent for a while.
				markConversationIdle();
			}
		} else if ( ! endConversation && state.sessionId && state.messages.length > 0 ) {
			// Minimize: transition status from "active" → "idle" so the admin
			// conversations page reflects that the user is no longer present.
			// (sendPresence alone only updates the presence column, not status.)
			markConversationIdle();
		}
	}

	/**
	 * Handles page unload (browser close, navigation away, tab close).
	 *
	 * Status state-machine contract:
	 *   - `pagehide` / `beforeunload` fire on EVERY navigation — including
	 *     clicking an in-site menu link — so the conversation is never closed
	 *     here.
	 *   - This handler only sends `presence=offline` and marks the conversation
	 *     idle on the server. The same session ID stays in localStorage, so the
	 *     next page continues the same conversation. The server closes a
	 *     conversation that stays idle.
	 */
	function handlePageUnload() {
		if ( ! state.sessionId || state.messages.length === 0 ) return;
		if ( state.conversationStatus === 'closed' || state.conversationStatus === 'blocked' ) return;

		// Offline presence: the admin screen then shows the conversation as idle.
		sendPresence( 'offline' );

		// Mark idle — a soft signal, NOT a close. The session can resume
		// on any page load (see handle_reactivate_conversation in PHP).
		markConversationIdle();
	}

	function markConversationIdle() {
		if ( ! state.sessionId || state.messages.length === 0 ) return;
		// Skip if conversation is already closed/blocked.
		if ( state.conversationStatus === 'closed' || state.conversationStatus === 'blocked' ) return;

		sendPresence( 'idle' );

		const body = new URLSearchParams();
		body.append( 'action',     'ecomai_mark_idle' );
		body.append( 'nonce',      cfg.nonce );
		body.append( 'session_id', state.sessionId );

		if ( navigator.sendBeacon ) {
			const blob = new Blob(
				[ body.toString() ],
				{ type: 'application/x-www-form-urlencoded' }
			);
			navigator.sendBeacon( cfg.ajaxUrl, blob );
		} else {
			fetch( cfg.ajaxUrl, {
				method: 'POST',
				body,
				keepalive: true
			} ).catch( () => {} );
		}
	}

	/**
	 * Tells the server the user is back — reactivates an idle conversation.
	 * Fires when the tab becomes visible again.
	 */
	function reactivateConversation() {
		if ( state.conversationStatus === 'blocked' ) return;
		if ( ! state.sessionId ) return;

		sendPresence( state.open ? 'online' : 'away' );

		const body = new FormData();
		body.append( 'action',     'ecomai_reactivate_conversation' );
		body.append( 'nonce',      cfg.nonce );
		body.append( 'session_id', state.sessionId );

		fetch( cfg.ajaxUrl, { method: 'POST', body } )
			.then( r => r.json() )
			.then( data => {
				if ( data.success && data.data?.status ) {
					console.log( '[ECOMAI] Reactivation result: was=' + state.conversationStatus + ', now=' + data.data.status );
					// While a person is involved the message check owns the status: if the team closed
					// or handed back while the tab was hidden, one check now brings their closing note
					// and the rating (setting the status here first stopped that check for good).
					if ( ( state.conversationStatus === 'with_agent' || state.conversationStatus === 'escalated' ) &&
					     data.data.status !== state.conversationStatus ) {
						pollForAgentMessages();
						return;
					}
					state.conversationStatus = data.data.status;
				}
			} )
			.catch( () => {} );
	}

	/**
	 * Sends user presence state to the server.
	 * Uses sendBeacon for reliability on page close/tab switch.
	 * States: online, idle, away, offline
	 */
	function sendPresence( presence ) {
		if ( ! state.sessionId ) return;

		const params = new URLSearchParams();
		params.append( 'action',     'ecomai_update_presence' );
		params.append( 'nonce',      cfg.nonce );
		params.append( 'session_id', state.sessionId );
		params.append( 'presence',   presence );

		if ( ( presence === 'offline' || presence === 'idle' ) && navigator.sendBeacon ) {
			navigator.sendBeacon(
				cfg.ajaxUrl,
				new Blob( [ params.toString() ], { type: 'application/x-www-form-urlencoded' } )
			);
		} else {
			fetch( cfg.ajaxUrl, {
				method: 'POST',
				body: params,
				keepalive: true
			} ).catch( () => {} );
		}
	}

	/* =========================================================
	   Unread badge + closed-widget alerts
	   When the customer closes the widget mid-agent-handover, the
	   agent's reply still needs to reach them. Three layered signals:
	     1. Numeric badge on the FAB (pre-existing, animated bump)
	     2. FAB pulse animation (.ecomai-fab--unread)
	     3. Synthesized two-note chime via Web Audio API (no MP3 file).
	     4. Tab-title prefix `(N) Title` so the customer notices when on
	        another tab. Restored on widget open or visibilitychange.
	   Customer can mute sound via the 🔔/🔕 button in the widget header
	   (persisted to localStorage). Site owner can disable globally via
	   ecomai_notification_sound_enabled.
	========================================================= */

	let _unreadAudioCtx     = null;      // Lazily-constructed AudioContext
	let _lastChimeAt        = 0;         // Throttle: 1 chime per 3s
	let _origDocTitle       = null;      // Snapshot of document.title before prefixing
	let _chimeRepeatTimer   = null;      // setInterval handle for the 10s repeat loop
	let _chimeRepeatCount   = 0;         // # of repeat chimes fired in the current wave (capped)
	const CHIME_REPEAT_MS   = 10000;     // Repeat every 10s while unread persists
	const CHIME_REPEAT_MAX  = 30;        // Max nudges per wave (~5 min); avoids forever-loops

	function notificationsMuted() {
		try {
			return localStorage.getItem( 'ecomai_notify_muted_' + state.sessionId ) === '1';
		} catch ( e ) { return false; }
	}

	function setNotificationsMuted( muted ) {
		try {
			if ( muted ) {
				localStorage.setItem( 'ecomai_notify_muted_' + state.sessionId, '1' );
			} else {
				localStorage.removeItem( 'ecomai_notify_muted_' + state.sessionId );
			}
		} catch ( e ) { /* disabled or quota */ }
		updateMuteButton();
	}

	function updateMuteButton() {
		if ( ! dom.mute ) return;
		const muted = notificationsMuted();
		dom.mute.setAttribute( 'aria-pressed', muted ? 'true' : 'false' );
		dom.mute.title = muted
			? ( cfg.i18n?.unmuteNotifications || 'Unmute notifications' )
			: ( cfg.i18n?.muteNotifications   || 'Mute notifications' );
		// Toggle the bell/bell-off SVG visibility.
		const onIcon  = dom.mute.querySelector( '.ecomai-mute-icon--on' );
		const offIcon = dom.mute.querySelector( '.ecomai-mute-icon--off' );
		if ( onIcon )  onIcon.style.display  = muted ? 'none' : '';
		if ( offIcon ) offIcon.style.display = muted ? '' : 'none';
	}

	/**
	 * Play a synthesized two-note chime. We use Web Audio API rather than
	 * shipping an MP3 because (a) no asset to cache-bust, (b) no CSP
	 * concerns about external media, (c) no ~10kB of base64. Browser
	 * autoplay policies require prior user gesture; we wrap the whole
	 * thing in try/catch so a denied AudioContext fails silently and the
	 * other signals (badge, pulse, title flash) still work.
	 */
	function playUnreadChime() {
		// Site-level disable. Truthy check (not strict `=== false`) because
		// wp_localize_script coerces PHP booleans to JS strings ("" / "1"),
		// so the gate must accept "", false, 0, null, undefined uniformly.
		if ( ! cfg.notificationSoundEnabled ) return;
		// Customer-level mute.
		if ( notificationsMuted() ) return;
		// Throttle to one chime per 3 seconds.
		const now = Date.now();
		if ( now - _lastChimeAt < 3000 ) return;
		_lastChimeAt = now;

		try {
			if ( ! _unreadAudioCtx ) {
				const Ctx = window.AudioContext || window.webkitAudioContext;
				if ( ! Ctx ) return;
				_unreadAudioCtx = new Ctx();
			}
			const ctx = _unreadAudioCtx;
			// If the context was suspended by autoplay policy, try to resume.
			if ( ctx.state === 'suspended' && ctx.resume ) {
				ctx.resume().catch( () => {} );
			}

			// Two-note chime: 880Hz (A5) → 1175Hz (D6), each ~120ms,
			// gentle attack + release so it sounds like a soft "ding-dong"
			// rather than a beep.
			const playTone = ( freq, startOffset, durMs ) => {
				const osc  = ctx.createOscillator();
				const gain = ctx.createGain();
				osc.type            = 'sine';
				osc.frequency.value = freq;
				osc.connect( gain );
				gain.connect( ctx.destination );
				const t0 = ctx.currentTime + startOffset;
				const t1 = t0 + durMs / 1000;
				gain.gain.setValueAtTime( 0, t0 );
				gain.gain.linearRampToValueAtTime( 0.18, t0 + 0.015 );
				gain.gain.exponentialRampToValueAtTime( 0.001, t1 );
				osc.start( t0 );
				osc.stop( t1 + 0.05 );
			};
			playTone(  880, 0,    140 );
			playTone( 1175, 0.13, 180 );
		} catch ( err ) {
			// Audio denied or unavailable — silent fail, other signals carry the message.
			console.log( '[ECOMAI] Chime suppressed:', err.message );
		}
	}

	/**
	 * Prefix the document title with the unread count. Snapshots the
	 * original title on first call so we can restore it cleanly. Idempotent
	 * — safe to call on every unread increment.
	 */
	function flashTabTitle() {
		if ( typeof document === 'undefined' ) return;
		if ( _origDocTitle === null ) {
			_origDocTitle = document.title;
		}
		if ( state.unread > 0 ) {
			document.title = '(' + ( state.unread > 9 ? '9+' : state.unread ) + ') ' + _origDocTitle;
		}
	}

	function restoreTabTitle() {
		if ( _origDocTitle !== null ) {
			document.title  = _origDocTitle;
			_origDocTitle   = null;
		}
	}

	/**
	 * Start (or restart) the 10-second chime repeat loop.
	 *
	 * Triggered by addUnread() when the widget is closed and the conversation
	 * is in agent handover. The loop keeps nudging the customer every 10
	 * seconds with the same synthesized chime so a missed agent reply doesn't
	 * sit unread indefinitely on a backgrounded tab.
	 *
	 * Stop conditions:
	 *   - Customer opens the widget       → clearUnread() calls stopChimeRepeatLoop()
	 *   - state.unread reaches 0           → clearUnread() calls stopChimeRepeatLoop()
	 *   - Conversation closes/blocks       → pollForAgentMessages handles via clearUnread on transition
	 *   - CHIME_REPEAT_MAX nudges fired    → loop self-terminates (~5 minutes of nudging)
	 *   - Site-level sound disabled / customer muted → playUnreadChime() silently no-ops; loop still
	 *     runs so visual signals stay in sync, but cheap (no audio work happens).
	 *
	 * Each call resets the counter to 0 — that way every new agent message
	 * gives the customer a fresh 5-minute window of nudging instead of running
	 * out partway through.
	 */
	function startChimeRepeatLoop() {
		stopChimeRepeatLoop();
		_chimeRepeatCount = 0;
		_chimeRepeatTimer = setInterval( () => {
			// Self-terminate if no longer relevant. Belt-and-braces — clearUnread
			// should already have stopped us, but guard against drift.
			if ( state.open || state.unread === 0 ) {
				stopChimeRepeatLoop();
				return;
			}
			// Only repeat while we're in agent handover. If the agent closed
			// the conversation or the customer transitioned out, stop.
			const inHandover = ( state.conversationStatus === 'with_agent' ||
			                     state.conversationStatus === 'escalated' );
			if ( ! inHandover ) {
				stopChimeRepeatLoop();
				return;
			}
			_chimeRepeatCount++;
			if ( _chimeRepeatCount > CHIME_REPEAT_MAX ) {
				stopChimeRepeatLoop();
				return;
			}
			playUnreadChime();
		}, CHIME_REPEAT_MS );
	}

	function stopChimeRepeatLoop() {
		if ( _chimeRepeatTimer ) {
			clearInterval( _chimeRepeatTimer );
			_chimeRepeatTimer = null;
		}
		_chimeRepeatCount = 0;
	}

	function clearUnread() {
		state.unread = 0;
		dom.badge.style.display = 'none';
		// Strip alert classes added by addUnread().
		if ( dom.fab ) dom.fab.classList.remove( 'ecomai-fab--unread' );
		if ( dom.badge ) dom.badge.classList.remove( 'ecomai-badge-dot--bump' );
		restoreTabTitle();
		// Stop the 10s repeat loop — we're either being read or reset.
		stopChimeRepeatLoop();
		// Drop the stored unread count, so the next page does not bring back a badge
		// for messages already read.
		try {
			if ( state.sessionId ) {
				localStorage.removeItem( 'ecomai_unread_' + state.sessionId );
			}
		} catch ( e ) { /* quota or disabled */ }
	}

	function addUnread() {
		if ( state.open ) return;
		state.unread++;
		dom.badge.textContent    = state.unread > 9 ? '9+' : state.unread;
		dom.badge.style.display  = 'flex';

		// Store the unread count so the badge and the chime repeat loop survive
		// same-site navigation.
		try {
			if ( state.sessionId ) {
				localStorage.setItem( 'ecomai_unread_' + state.sessionId, String( state.unread ) );
			}
		} catch ( e ) { /* quota or disabled */ }

		// Bump animation on the badge — re-trigger by toggling the class.
		if ( dom.badge ) {
			dom.badge.classList.remove( 'ecomai-badge-dot--bump' );
			// Force reflow so re-adding the class restarts the animation.
			void dom.badge.offsetWidth;
			dom.badge.classList.add( 'ecomai-badge-dot--bump' );
		}

		// FAB pulse — visible only while unread > 0.
		if ( dom.fab ) dom.fab.classList.add( 'ecomai-fab--unread' );

		// Tab title flash — fires whether or not the tab is currently visible.
		// If the customer is on another tab, this is the strongest passive
		// signal we have ("(2) Site Name").
		flashTabTitle();

		// Audible chime (gated on site setting + customer mute + 3s throttle).
		playUnreadChime();

		// Start (or restart) the 10s repeat loop. Each new agent
		// message resets the counter so the customer gets a fresh ~5 min of
		// nudging from the latest message, not from whenever the wave began.
		// Only meaningful during agent handover; otherwise this is a normal
		// AI reply that doesn't warrant repeat alerts.
		const inHandover = ( state.conversationStatus === 'with_agent' ||
		                     state.conversationStatus === 'escalated' );
		if ( inHandover ) {
			startChimeRepeatLoop();
		}
	}

	/**
	 * Restores the unread badge + chime repeat loop after a
	 * cross-page navigation during agent handover. The persisted
	 * `ecomai_unread_<sessionId>` localStorage key carries the badge
	 * count; this re-paints the visuals (badge, FAB pulse, tab title)
	 * and re-arms the 10-second nudge loop without re-firing the
	 * chime itself (the chime already played on the page where the
	 * agent reply originally arrived).
	 *
	 * Caller is responsible for the in-handover gate — this function
	 * trusts that it's only called when handover is active and the
	 * widget is closed.
	 */
	function restoreUnreadState() {
		if ( state.open ) return;
		if ( ! state.sessionId ) return;
		let saved = 0;
		try {
			saved = parseInt( localStorage.getItem( 'ecomai_unread_' + state.sessionId ) || '0', 10 );
		} catch ( e ) { /* quota or disabled */ }
		if ( ! saved || saved < 1 ) return;

		state.unread = saved;
		if ( dom.badge ) {
			dom.badge.textContent   = state.unread > 9 ? '9+' : state.unread;
			dom.badge.style.display = 'flex';
			dom.badge.classList.remove( 'ecomai-badge-dot--bump' );
			void dom.badge.offsetWidth;
			dom.badge.classList.add( 'ecomai-badge-dot--bump' );
		}
		if ( dom.fab ) dom.fab.classList.add( 'ecomai-fab--unread' );
		flashTabTitle();

		// Re-arm the repeat loop. First nudge fires at +10s, which is
		// the right cadence — we don't want to chime immediately on
		// every page load (would be jarring), but we DO want the
		// customer's "they're still trying to reach me" signal to keep
		// going until they engage.
		startChimeRepeatLoop();
		console.log( '[ECOMAI] Restored unread state:', state.unread );
	}

	/* =========================================================
	   Scroll
	========================================================= */

	function scrollToBottom( instant ) {
		const el  = dom.messages;
		if ( instant ) {
			el.scrollTop = el.scrollHeight;
		} else {
			el.style.scrollBehavior = 'smooth';
			el.scrollTop            = el.scrollHeight;
		}
	}

	/* =========================================================
	   Read receipts
	========================================================= */

	/**
	 * Sets the visual state of a single tick element based on whether the
	 * message it belongs to has been read. ✓ (delivered, gray) for messages
	 * with timestamp > state.lastReadAt; ✓✓ (read, primary color) for
	 * messages with timestamp <= state.lastReadAt.
	 *
	 * Uses a class-toggle approach so the SVG glyphs are painted by CSS
	 * (no innerHTML churn on every refresh — better performance when
	 * refreshAllTicks() walks the whole transcript).
	 *
	 * @param {HTMLElement} el     The .ecomai-msg__ticks span.
	 * @param {number}      msgTs  Unix timestamp of the message (seconds, GMT).
	 */
	function updateTickElement( el, msgTs ) {
		if ( ! el ) {
			return;
		}
		const isRead = state.lastReadAt > 0 && msgTs > 0 && msgTs <= state.lastReadAt;
		el.classList.toggle( 'ecomai-msg__ticks--read', isRead );
		el.classList.toggle( 'ecomai-msg__ticks--delivered', ! isRead );
		// Translatable accessibility label so screen readers announce the
		// state change ("read" vs "delivered") instead of an empty tick.
		el.setAttribute( 'title', isRead ? ( cfg.i18n.tickRead || 'Read' ) : ( cfg.i18n.tickDelivered || 'Delivered' ) );
	}

	/**
	 * Walks every user-authored bubble in the transcript and re-evaluates its
	 * tick state against the current state.lastReadAt watermark. Called
	 * whenever a server response advances the watermark (polling, send, status
	 * fetch). Cheap because it touches at most ~40 elements (history cap) and
	 * does pure class toggles.
	 *
	 * No-op when read receipts are disabled at the config level — the tick
	 * elements were never rendered in the first place, so there's nothing
	 * to update.
	 */
	function refreshAllTicks() {
		if ( ! cfg.readReceiptsEnabled || ! dom.messages ) {
			return;
		}
		const userMsgs = dom.messages.querySelectorAll( '.ecomai-msg--user' );
		for ( let i = 0; i < userMsgs.length; i++ ) {
			const wrap = userMsgs[i];
			const ticks = wrap.querySelector( '.ecomai-msg__ticks' );
			if ( ! ticks ) {
				continue;
			}
			const ts = parseInt( wrap.getAttribute( 'data-ts' ), 10 ) || 0;
			updateTickElement( ticks, ts );
		}
	}

	/**
	 * Updates state.lastReadAt from a server response payload. Returns true
	 * if the watermark advanced (so callers know when to call refreshAllTicks).
	 * Idempotent — calling with the same or older value is a no-op.
	 *
	 * @param {Object} data  Server response (handler may pass `data.data` or
	 *                       the raw nested object — accepts either).
	 * @returns {boolean}    True if state.lastReadAt advanced.
	 */
	function applyReadWatermark( data ) {
		if ( ! cfg.readReceiptsEnabled || ! data ) {
			return false;
		}
		const incoming = parseInt( data.last_read_at, 10 ) || 0;
		if ( incoming > state.lastReadAt ) {
			state.lastReadAt = incoming;
			refreshAllTicks();
			return true;
		}
		return false;
	}

	/* =========================================================
	   Render message
	========================================================= */

	/**
	 * Appends a message bubble to the messages container.
	 *
	 * @param {string} role     'user' | 'bot' | 'error'
	 * @param {string} content  Message text.
	 * @param {Date}   [date]
	 * @returns {HTMLElement}   The created bubble element.
	 */
	function renderMessage( role, content, date, opts ) {
		date = date || new Date();
		opts = opts || {};

		// Time separator if needed.
		// One divider per day: compare with the LAST divider in the transcript
		// (it is followed by messages, so it is never the container's last child).
		const allSeps = dom.messages.querySelectorAll( '.ecomai-time-sep' );
		const lastSep = allSeps.length ? allSeps[ allSeps.length - 1 ] : null;
		const sepText = formatDateSep( date );
		if ( ! lastSep || lastSep.textContent !== sepText ) {
			const sep = document.createElement( 'div' );
			sep.className   = 'ecomai-time-sep';
			sep.textContent = sepText;
			dom.messages.appendChild( sep );
		}

		const wrap   = document.createElement( 'div' );
		const cls    = role === 'user' ? 'ecomai-msg--user' : role === 'error' ? 'ecomai-msg--bot ecomai-msg--error' : 'ecomai-msg--bot';
		wrap.className = `ecomai-msg ${cls}`;
		wrap.setAttribute( 'role', 'article' );
		// The message's own time (Unix seconds, GMT), which refreshAllTicks() compares
		// with state.lastReadAt.
		wrap.setAttribute( 'data-ts', String( Math.floor( date.getTime() / 1000 ) ) );

		const bubble   = document.createElement( 'div' );
		bubble.className = 'ecomai-msg__bubble';
		bubble.dir = 'auto'; // Each message in its own direction (Arabic, Hebrew…).

		// Render rich text: links, bold, newlines.
		bubble.innerHTML = formatMessage( content, role === 'user' );

		// Product cards under a bot reply follow the ANSWER: the products the
		// assistant actually named or linked, in any language. The server sends
		// that list with the reply (`opts.products`); when it does not, the same
		// rule is applied here against the known products. A reply that names no
		// product gets no card.
		//
		// Persistence: the cards shown are stashed on state._lastMatchedProducts
		// so the caller can store them with the message; on restore they come
		// back through `opts.savedProducts` unchanged.
		if ( role === 'bot' ) {
			try {
				let productsToShow = null;

				if ( Array.isArray( opts.savedProducts ) && opts.savedProducts.length ) {
					productsToShow = opts.savedProducts;
				} else if ( ! opts.restoring ) {
					productsToShow = Array.isArray( opts.products )
						? opts.products
						: findProductsInReply( content, getProductLinks( [] ) );
				}

				if ( productsToShow && productsToShow.length ) {
					linkifyProducts( bubble, productsToShow );
					if ( ! opts.restoring ) {
						state._lastMatchedProducts = productsToShow.slice( 0, PRODUCT_CARDS_MAX );
					}
				}
			} catch ( err ) {
				console.warn( '[ECOMAI] Error processing product links:', err );
			}
		}

		const time    = document.createElement( 'div' );
		time.className = 'ecomai-msg__time';
		time.setAttribute( 'aria-label', formatTime( date ) );
		time.textContent = formatTime( date );

		wrap.appendChild( bubble );
		wrap.appendChild( time );

		// Read-receipt ticks under the visitor's own messages: ✓ (delivered) at first,
		// ✓✓ (read) once refreshAllTicks() sees the watermark pass the message. Truthy
		// test on purpose: wp_localize_script() turns PHP booleans into "" / "1".
		if ( role === 'user' && cfg.readReceiptsEnabled ) {
			const ticks = document.createElement( 'span' );
			ticks.className = 'ecomai-msg__ticks';
			ticks.setAttribute( 'aria-hidden', 'true' );
			wrap.appendChild( ticks );
			updateTickElement( ticks, Math.floor( date.getTime() / 1000 ) );
		}

		dom.messages.appendChild( wrap );

		scrollToBottom( false );
		return wrap;
	}

	/**
	 * Renders a yellow system message.
	 * @param {string} content Message content
	 */
	function renderSystemMessage( content ) {
		const wrap = document.createElement( 'div' );
		wrap.className = 'ecomai-msg ecomai-msg--system';
		wrap.setAttribute( 'role', 'article' );

		const bubble = document.createElement( 'div' );
		bubble.className = 'ecomai-msg__bubble';
		bubble.dir = 'auto'; // Each message in its own direction (Arabic, Hebrew…).
		// Line breaks are kept in system messages that span several lines.
		bubble.style.whiteSpace = 'pre-line';
		bubble.textContent = content;

		wrap.appendChild( bubble );
		dom.messages.appendChild( wrap );

		scrollToBottom( false );
		return wrap;
	}

	/* =========================================================
	   Typing indicator
	========================================================= */

	function showTyping() {
		dom.typing.style.display = 'flex';
		dom.typing.setAttribute( 'aria-hidden', 'false' );
		scrollToBottom( false );
	}

	function hideTyping() {
		dom.typing.style.display = 'none';
		dom.typing.setAttribute( 'aria-hidden', 'true' );
	}

	/* =========================================================
	   Quick-reply chips
	========================================================= */

	function renderChips( chips ) {
		dom.chips.innerHTML = '';
		if ( ! chips || ! chips.length ) return;

		chips.forEach( text => {
			const btn     = document.createElement( 'button' );
			btn.type      = 'button';
			btn.className = 'ecomai-chip';
			btn.textContent = text;
			if ( isOrderLookupChip( text ) ) {
				btn.dataset.ecomaiOrderLookup = '1';
			}
			btn.addEventListener( 'click', () => {
				dom.chips.innerHTML = '';
				sendMessage( text );
			} );
			dom.chips.appendChild( btn );
		} );
	}

	/**
	 * Returns true when the conversation is "fresh" — i.e. no user messages
	 * have been sent yet. Starter chips are only meant as initial jump-off
	 * points, so once the user has engaged, they should not reappear.
	 */
	function conversationIsFresh() {
		if ( ! state.messages || ! state.messages.length ) return true;
		for ( let i = 0; i < state.messages.length; i++ ) {
			if ( state.messages[ i ] && state.messages[ i ].role === 'user' ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Render the configured starter chips only if the conversation is still
	 * at its initial state. Prevents starters from re-appearing mid-dialog.
	 */
	function maybeShowStarterChips() {
		if ( ! cfg.starters || ! cfg.starters.length ) return;
		if ( ! conversationIsFresh() ) return;
		renderChips( cfg.starters );
	}

	/* =========================================================
	   Satisfaction Rating Widget
	========================================================= */

	function renderSatisfactionWidget() {
		// Don't show if already shown in this session
		if ( state.satisfactionShown ) {
			return;
		}

		const wrap = document.createElement( 'div' );
		wrap.className = 'ecomai-satisfaction-wrapper';

		const prompt = document.createElement( 'div' );
		prompt.className = 'ecomai-satisfaction-prompt';
		prompt.textContent = cfg.i18n?.satisfactionPrompt || 'How was your experience?';

		const starsContainer = document.createElement( 'div' );
		starsContainer.className = 'ecomai-satisfaction-stars';

		// Create 5 star buttons
		for ( let i = 1; i <= 5; i++ ) {
			const star = document.createElement( 'button' );
			star.type = 'button';
			star.className = 'ecomai-satisfaction-star';
			star.setAttribute( 'data-rating', i );
			star.setAttribute( 'aria-label', ( cfg.i18n?.ratingStars && cfg.i18n.ratingStars[ i - 1 ] ) || `${i} of 5 stars` );
			star.innerHTML = '★';

			star.addEventListener( 'click', () => {
				state.satisfactionRating = i;
				updateStarsDisplay( i );
			} );
			star.addEventListener( 'mouseenter', () => highlightStars( i ) );

			starsContainer.appendChild( star );
		}

		starsContainer.addEventListener( 'mouseleave', () => {
			updateStarsDisplay( state.satisfactionRating || 0 );
		} );

		const actions = document.createElement( 'div' );
		actions.className = 'ecomai-satisfaction-actions';

		const submitBtn = document.createElement( 'button' );
		submitBtn.type = 'button';
		submitBtn.className = 'ecomai-btn ecomai-btn-primary ecomai-btn-sm';
		submitBtn.textContent = cfg.i18n?.submitRating || 'Submit';
		submitBtn.disabled = true;
		submitBtn.addEventListener( 'click', () => {
			if ( state.satisfactionRating ) {
				submitSatisfactionRating( state.satisfactionRating );
			}
		} );

		const skipBtn = document.createElement( 'button' );
		skipBtn.type = 'button';
		skipBtn.className = 'ecomai-btn ecomai-btn-ghost ecomai-btn-sm';
		skipBtn.textContent = cfg.i18n?.skip || 'Skip';
		skipBtn.addEventListener( 'click', () => {
			state.satisfactionShown = true;
			wrap.remove();
		} );

		// Enable submit button when a rating is selected
		state.satisfactionSubmitBtn = submitBtn;

		actions.appendChild( submitBtn );
		actions.appendChild( skipBtn );

		wrap.appendChild( prompt );
		wrap.appendChild( starsContainer );
		wrap.appendChild( actions );

		dom.messages.appendChild( wrap );
		scrollToBottom( false );

		// Store reference to the widget for updates
		state.satisfactionWidget = wrap;
	}

	function highlightStars( rating ) {
		const stars = document.querySelectorAll( '.ecomai-satisfaction-star' );
		stars.forEach( ( star, idx ) => {
			if ( idx < rating ) {
				star.classList.add( 'ecomai-satisfaction-star--hover' );
			} else {
				star.classList.remove( 'ecomai-satisfaction-star--hover' );
			}
		} );
	}

	function updateStarsDisplay( rating ) {
		const stars = document.querySelectorAll( '.ecomai-satisfaction-star' );
		stars.forEach( ( star, idx ) => {
			if ( idx < rating ) {
				star.classList.add( 'ecomai-satisfaction-star--selected' );
			} else {
				star.classList.remove( 'ecomai-satisfaction-star--selected' );
			}
		} );

		// Enable submit button if a rating is selected
		if ( state.satisfactionSubmitBtn ) {
			state.satisfactionSubmitBtn.disabled = rating === 0;
		}
	}

	function submitSatisfactionRating( rating ) {
		state.satisfactionRating = rating;
		updateStarsDisplay( rating );

		console.log( '[ECOMAI] Submitting satisfaction rating:', rating, 'Session:', state.sessionId );

		// Disable button during submission
		if ( state.satisfactionSubmitBtn ) {
			state.satisfactionSubmitBtn.disabled = true;
		}

		// Use AJAX for better compatibility
		const body = new FormData();
		body.append( 'action', 'ecomai_submit_satisfaction_rating' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'session_id', state.sessionId );
		body.append( 'rating', rating );

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			body: body,
		} )
			.then( res => res.json() )
			.then( data => {
				console.log( '[ECOMAI] Rating submission response:', data );
				if ( data.success ) {
					state.satisfactionShown = true;
					// Show success message
					const msg = cfg.i18n?.ratingSubmitted || 'Thank you for your feedback!';
					if ( state.satisfactionWidget ) {
						const prompt = state.satisfactionWidget.querySelector( '.ecomai-satisfaction-prompt' );
						if ( prompt ) {
							prompt.textContent = msg;
							prompt.classList.add( 'ecomai-satisfaction-success' );
							// Remove widget after 2 seconds
							setTimeout( () => {
								state.satisfactionWidget.remove();
								state.satisfactionWidget = null;
							}, 2000 );
						}
					}
				} else {
					console.error( '[ECOMAI] Rating submission failed:', data.message || 'Unknown error' );
					// Re-enable button on error
					if ( state.satisfactionSubmitBtn ) {
						state.satisfactionSubmitBtn.disabled = false;
					}
				}
			} )
			.catch( err => {
				console.error( '[ECOMAI] Failed to submit rating:', err );
				// Re-enable button on error
				if ( state.satisfactionSubmitBtn ) {
					state.satisfactionSubmitBtn.disabled = false;
				}
			} );
	}

	/* =========================================================
	   User typing indicator (send to server)
	========================================================= */

	async function sendUserTypingStatus( isTyping ) {
		if ( ! state.sessionId ) {
			console.log( '[ECOMAI] Cannot send typing status: no session ID' );
			return;
		}

		try {
			const body = new FormData();
			body.append( 'action', 'ecomai_update_user_typing' );
			body.append( 'nonce', cfg.nonce );
			body.append( 'session_id', state.sessionId );
			body.append( 'is_typing', isTyping ? '1' : '0' );

			console.log( '[ECOMAI] Sending typing status:', isTyping ? 'typing' : 'not typing', 'for session:', state.sessionId );
			const res = await fetch( cfg.ajaxUrl, { method: 'POST', body } ).then( r => r.json() );
			console.log( '[ECOMAI] Typing status response:', res );
		} catch ( err ) {
			console.log( '[ECOMAI] Error sending typing status:', err.message );
		}
	}

	function markUserAsTyping() {
		if ( ! state.userIsTyping ) {
			state.userIsTyping = true;
			console.log( '[ECOMAI] User started typing' );
			sendUserTypingStatus( true );
		}

		// Reset the timeout
		if ( state.userTypingTimeout ) {
			clearTimeout( state.userTypingTimeout );
		}

		// Set new timeout to mark as not typing after 1.5 seconds of inactivity
		state.userTypingTimeout = setTimeout( () => {
			state.userIsTyping = false;
			console.log( '[ECOMAI] User stopped typing' );
			sendUserTypingStatus( false );
		}, 1500 );
	}

	/* =========================================================
	   Send message
	========================================================= */

	function setInputState( disabled ) {
		dom.input.disabled = disabled;
		dom.send.disabled  = disabled;
		// The order form was closed while the assistant was answering:
		// focus waits for the message box to be usable again.
		if ( ! disabled && state.focusInputWhenReady ) {
			state.focusInputWhenReady = false;
			dom.input.focus();
		}
	}

	async function sendMessage( text ) {
		text = ( text || dom.input.value ).trim();
		if ( ! text || state.awaitingReply ) return;

		// A message (typed or a chip) closes the order form; the order-lookup
		// chip opens it again right after (chip click handler).
		hideOrderForm();

		// Check if user is blocked
		if ( state.conversationStatus === 'blocked' ) {
			renderMessage( 'error', '🚫 ' + ( cfg.i18n?.accessRevoked || 'Your access to this chat has been revoked. You cannot send messages.' ) );
			return;
		}

		// Rate-limit guard.
		state.rateLimitCount++;
		const limit = parseInt( cfg.rateLimit, 10 ) || 20;
		if ( state.rateLimitCount > limit ) {
			renderMessage( 'error', cfg.i18n?.rateLimited || 'Too many messages. Please wait a moment.' );
			return;
		}

		// Render user bubble.
		renderMessage( 'user', text );

		// Save to local history.
		state.messages.push( { role: 'user', content: text } );
		persistHistory();

		// Clear input.
		dom.input.value        = '';
		dom.input.style.height = '';
		dom.send.disabled        = true;
		state.awaitingReply      = true;
		dom.chips.innerHTML      = '';

		showTyping();
		setInputState( true );

		try {
			// The session id comes from the site: wait for it when it has not arrived yet.
			if ( ! state.sessionId ) {
				await requestSession();
			}
			const body = new FormData();
			body.append( 'action',     'ecomai_send_message' );
			body.append( 'nonce',      cfg.nonce );
			body.append( 'message',    text );
			body.append( 'session_id', state.sessionId );

			// Attach page context.
			const ctx = cfg.pageContext || {};
			Object.keys( ctx ).forEach( k => body.append( `context[${k}]`, ctx[ k ] ) );

			console.log( '[ECOMAI] Sending message to backend:', text );
			if ( nonceIsOld() ) {
				await refreshNonce();
				body.set( 'nonce', cfg.nonce );
			}
			// The answer is read apart from the request, so that an answer that is not JSON
			// (an HTML error page) is reported in the console with its first characters.
			const httpResp = await fetch( cfg.ajaxUrl, { method: 'POST', body } );
			let res;
			try {
				res = await httpResp.json();
			} catch ( parseErr ) {
				const bodyText = await httpResp.clone().text().catch( () => '' );
				console.error(
					'[ECOMAI] Server returned non-JSON (HTTP ' + httpResp.status + ' ' + httpResp.statusText + '). ' +
					'This is usually a PHP fatal, memory limit, or upstream timeout. First 500 chars of body:',
					bodyText.slice( 0, 500 )
				);
				throw parseErr;
			}
			// Refused as expired (a tab left open for a day): one more try with a fresh token.
			if ( res && ! res.success && res.data && res.data.nonce_expired && await refreshNonce() ) {
				body.set( 'nonce', cfg.nonce );
				try {
					res = await ( await fetch( cfg.ajaxUrl, { method: 'POST', body } ) ).json();
				} catch ( retryErr ) { /* keep the first answer */ }
			}

			console.log( '[ECOMAI] Message response:', res );
			hideTyping();
			setInputState( false );
			state.awaitingReply = false;

			if ( res.success ) {
				// Action markers are never shown as text.
				const reply = res.data?.reply || '';

				// Read receipts: the answer carries last_read_at; earlier user messages
				// go from ✓ (delivered) to ✓✓ (read).
				applyReadWatermark( res.data );

				// Update product links from AJAX response if available.
				console.log( '[ECOMAI] AJAX response has product_links?', !!res.data?.product_links, 'count:', res.data?.product_links?.length || 0 );
				if ( res.data?.product_links && res.data.product_links.length ) {
					cfg.productLinks = res.data.product_links;
					console.log( '[ECOMAI] Updated cfg.productLinks with', cfg.productLinks.length, 'items:', cfg.productLinks.map( p => p.name ) );
				}

				console.log( '[ECOMAI] Final cfg.productLinks:', ( cfg.productLinks || [] ).length );

				// Only show bot reply if there's actually a reply (not empty string for agent-handled conversations)
				if ( reply ) {
					console.log( '[ECOMAI] Showing bot reply:', reply );
					renderMessage( 'bot', reply, null, Array.isArray( res.data?.products_in_reply ) ? { products: res.data.products_in_reply } : {} );
					const entry = { role: 'assistant', content: reply };
					// If renderMessage's heuristic attached product cards, persist
					// the matched products onto this entry so same-site navigation
					// can restore them. Without this the product cards vanish
					// after the visitor clicks any in-site menu link.
					if ( state._lastMatchedProducts ) {
						entry.products = state._lastMatchedProducts;
						state._lastMatchedProducts = null;
					}
					state.messages.push( entry );
					// Use the SERVER timestamp (not client Date.now) to prevent
					// clock-skew from making the poller re-render this same message.
					window.ecomaiLastAgentMessageTime = res.data?.server_timestamp || Math.floor( Date.now() / 1000 );
					persistHistory();
				} else {
					console.log( '[ECOMAI] Empty reply - conversation likely handled by agent' );
				}

				// A reply that sends the customer to the checkout gets a
				// clickable checkout card (not just text).
				maybeRenderCheckoutCard( reply );

				addUnread();

				// This message opened a closed conversation again (closed by the team, or because the
				// customer had gone away): the assistant answered, so it is no longer shown as ended.
				if ( res.data?.reopened ) {
					state.conversationStatus = 'active';
					lastConversationStatus   = 'active';
					statusCheckCount         = 0;
					updateHeaderStatus();
				}

				if ( res.data?.chips ) renderChips( res.data.chips );
				// The customer has just said thanks or goodbye to the assistant: the one moment to ask how it went.
				if ( res.data?.ask_rating ) renderSatisfactionWidget();
				// If needs_form, show form without escalation sound yet
				// If escalated without needs_form, trigger escalation (backward compatibility)
				if ( res.data?.needs_form ) {
					handleNeedsForm( res.data?.escalation_message );
				} else if ( res.data?.escalated ) {
					handleEscalated();
				}

				// If a new session_id is returned, save it.
				if ( res.data?.session_id ) {
					state.sessionId = res.data.session_id;
					try {
						localStorage.setItem( 'ecomai_session_id', state.sessionId );
						localStorage.setItem( 'ecomai_session_created_at', String( Date.now() ) );
					} catch ( e ) { /* quota or disabled */ }
				}
			} else {
				// Show the server's error message if available, or a generic fallback.
				const serverMsg = res.data?.message || '';
				if ( res.data?.nonce_expired ) {
					renderMessage( 'error', cfg.i18n?.sessionExpired || serverMsg || 'Your session has expired. Please refresh the page.' );
				} else {
					renderMessage( 'error', serverMsg || cfg.i18n?.error || "I'm having trouble connecting. Please try again." );
				}
			}
		} catch ( err ) {
			hideTyping();
			setInputState( false );
			state.awaitingReply = false;
			console.error( '[ECOMAI] sendMessage fetch error:', err );
			renderMessage( 'error', cfg.i18n?.error || "I'm having trouble connecting. Please try again." );
		}

		dom.input.focus();
	}

	function handleNeedsForm( escalationMessage ) {
		// Reset satisfaction flag so user can rate again after this new escalation
		state.satisfactionShown = false;

		// If a contact form is already visible in the DOM (e.g. restored from
		// navigation), do nothing — a second
		// call would insert a duplicate separator + form.  Use the DOM as the
		// source of truth instead of state.escalationFormShown so a stale flag
		// from a previous page load doesn't permanently block the form.
		const formInDom = !! dom.messages.querySelector( '.ecomai-msg--form' );
		if ( formInDom ) {
			console.log( '[ECOMAI] handleNeedsForm skipped — form already in DOM' );
			return;
		}

		// If form was already submitted in this session, skip the form and go straight to connecting
		if ( state.escalationFormSubmitted || state.hasExistingContact ) {
			console.log( '[ECOMAI] Escalation form already submitted, skipping form display' );
			// Show yellow system message
			renderSystemMessage( cfg.i18n?.connectingAgent || 'Connecting to an agent…' );
			renderResponseTimeInfo();
			renderCancelEscalationButton();
			setTimeout( () => {
				markEscalatedOnBackend();
			}, 500 );
			return;
		}

		// Show escalation message from backend if provided
		// Note: We render it for display but DON'T save to state.messages to prevent duplication
		// The message is saved to the database for admin history, but we don't want it
		// to re-appear if the conversation is restored from localStorage
		if ( escalationMessage ) {
			renderMessage( 'bot', escalationMessage );
			// Don't add to state.messages - message is already saved to DB for admin
			// persistHistory() is NOT called here to avoid storing escalation message in localStorage
		}

		// Show message that we need customer info before connecting
		const notice = document.createElement( 'div' );
		notice.className  = 'ecomai-time-sep';
		notice.textContent = cfg.i18n?.contactFormNotice || '— Please share your contact information to connect with an agent —';
		dom.messages.appendChild( notice );
		scrollToBottom( false );

		// Show the contact form for escalations
		// The "Connecting to agent" message will be shown after form submission
		setTimeout( () => showContactForm(), 500 );
	}

	function handleEscalated() {
		// A form already on screen is never drawn a second time (as in handleNeedsForm()).
		const formInDom = !! dom.messages.querySelector( '.ecomai-msg--form' );
		if ( formInDom ) {
			console.log( '[ECOMAI] handleEscalated skipped — form already in DOM' );
			return;
		}

		state.conversationStatus = 'escalated';
		updateHeaderStatus();

		// Once the contact form has been submitted, the server answers {escalated:true}
		// to every message sent while waiting for a person: show the connecting note
		// and the cancel button, not the form again.
		if ( state.escalationFormSubmitted || state.hasExistingContact ) {
			console.log( '[ECOMAI] handleEscalated — form already submitted, skipping form display' );
			renderSystemMessage( cfg.i18n?.connectingAgent || 'Connecting to an agent…' );
			renderResponseTimeInfo();
			renderCancelEscalationButton();
			scrollToBottom( false );
			return;
		}

		// Backward compatibility: show escalation message immediately
		const notice = document.createElement( 'div' );
		notice.className  = 'ecomai-time-sep';
		notice.textContent = cfg.i18n?.connectingToSupportAgent || '— Connecting you to a support agent —';
		dom.messages.appendChild( notice );
		renderResponseTimeInfo();
		scrollToBottom( false );

		// Show the contact form for escalations
		setTimeout( () => showContactForm(), 500 );
	}

	/* =========================================================
	   Contact Form (for escalations)
	========================================================= */

	function renderContactForm() {
		const wrap = document.createElement( 'div' );
		wrap.className = 'ecomai-msg ecomai-msg--form';
		wrap.setAttribute( 'role', 'form' );

		const bubble = document.createElement( 'div' );
		bubble.className = 'ecomai-msg__bubble';
		bubble.dir = 'auto'; // Each message in its own direction (Arabic, Hebrew…).
		bubble.style.cssText = 'width: 95%; max-width: 95%; padding: 24px; background: var(--ecomai-bg, white); border: 1px solid var(--ecomai-border, #e5e7eb); border-radius: 12px; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);';

		const title = document.createElement( 'div' );
		title.className = 'ecomai-form-title';
		title.textContent = cfg.i18n?.contactFormTitle || 'Please share your contact information';
		bubble.appendChild( title );

		const form = document.createElement( 'div' );
		form.className = 'ecomai-contact-form';

		// Name field (required)
		const nameGroup = document.createElement( 'div' );
		nameGroup.className = 'ecomai-form-group';
		const nameLabel = document.createElement( 'label' );
		nameLabel.className = 'ecomai-form-label';
		nameLabel.htmlFor = 'ecomai-form-name';
		nameLabel.textContent = `${ cfg.i18n?.contactNameLabel || 'Name' } *`;
		const nameInput = document.createElement( 'input' );
		nameInput.type = 'text';
		nameInput.id = 'ecomai-form-name';
		nameInput.className = 'ecomai-form-input';
		nameInput.placeholder = cfg.i18n?.contactNamePlaceholder || 'Your name';
		nameInput.setAttribute( 'autocomplete', 'name' );
		nameInput.setAttribute( 'aria-label', cfg.i18n?.contactNameLabel || 'Name' );
		nameGroup.appendChild( nameLabel );
		nameGroup.appendChild( nameInput );
		form.appendChild( nameGroup );

		// Email field (required, pre-filled)
		const emailGroup = document.createElement( 'div' );
		emailGroup.className = 'ecomai-form-group';
		const emailLabel = document.createElement( 'label' );
		emailLabel.className = 'ecomai-form-label';
		emailLabel.htmlFor = 'ecomai-form-email';
		emailLabel.textContent = `${ cfg.i18n?.contactEmailLabel || 'Email' } *`;
		const emailInput = document.createElement( 'input' );
		emailInput.type = 'email';
		emailInput.id = 'ecomai-form-email';
		emailInput.className = 'ecomai-form-input';
		emailInput.placeholder = cfg.i18n?.contactEmailPlaceholder || 'your@email.com';
		emailInput.value = state.userEmail || '';
		emailInput.setAttribute( 'autocomplete', 'email' );
		emailInput.setAttribute( 'aria-label', cfg.i18n?.contactEmailLabel || 'Email' );
		emailGroup.appendChild( emailLabel );
		emailGroup.appendChild( emailInput );
		form.appendChild( emailGroup );

		// What they need and the order it is about: asked before the handoff, so the person who
		// picks the conversation up already knows the request.
		const needGroup = document.createElement( 'div' );
		needGroup.className = 'ecomai-form-group';
		const needLabel = document.createElement( 'label' );
		needLabel.className = 'ecomai-form-label';
		needLabel.htmlFor = 'ecomai-form-need';
		needLabel.textContent = `${ cfg.i18n?.contactNeedLabel || 'What do you need help with?' } *`;
		const needInput = document.createElement( 'textarea' );
		needInput.id = 'ecomai-form-need';
		needInput.className = 'ecomai-form-input ecomai-form-textarea';
		needInput.rows = 3;
		needInput.maxLength = 600;
		needInput.placeholder = cfg.i18n?.contactNeedPlaceholder || 'A few words are enough';
		needGroup.appendChild( needLabel );
		needGroup.appendChild( needInput );
		form.appendChild( needGroup );

		if ( cfg.orderAgentEnabled ) {
			const refGroup = document.createElement( 'div' );
			refGroup.className = 'ecomai-form-group';
			const refLabel = document.createElement( 'label' );
			refLabel.className = 'ecomai-form-label';
			refLabel.htmlFor = 'ecomai-form-order-ref';
			refLabel.textContent = cfg.i18n?.contactOrderLabel || 'Order number (if you have one)';
			const refInput = document.createElement( 'input' );
			refInput.type = 'text';
			refInput.id = 'ecomai-form-order-ref';
			refInput.className = 'ecomai-form-input';
			refInput.maxLength = 40;
			refInput.setAttribute( 'autocomplete', 'off' );
			refGroup.appendChild( refLabel );
			refGroup.appendChild( refInput );
			form.appendChild( refGroup );
		}

		// GDPR consent checkbox (required)
		const gdprGroup = document.createElement( 'div' );
		gdprGroup.className = 'ecomai-form-group ecomai-form-group--gdpr';
		gdprGroup.style.cssText = 'display: flex; align-items: flex-start; gap: 10px; margin-top: 4px;';
		const gdprCheck = document.createElement( 'input' );
		gdprCheck.type = 'checkbox';
		gdprCheck.id = 'ecomai-form-gdpr';
		gdprCheck.style.cssText = 'margin-top: 3px; flex-shrink: 0; accent-color: var(--ecomai-primary, #6366f1); width: 16px; height: 16px; cursor: pointer;';
		gdprCheck.setAttribute( 'aria-required', 'true' );
		const gdprLabel = document.createElement( 'label' );
		gdprLabel.htmlFor = 'ecomai-form-gdpr';
		gdprLabel.style.cssText = 'font-size: 12px; color: var(--ecomai-text-muted, #6b7280); line-height: 1.4; cursor: pointer;';
		gdprLabel.textContent = cfg.i18n?.contactConsent || 'I consent to sharing my information for the purpose of this support request.';
		gdprGroup.appendChild( gdprCheck );
		gdprGroup.appendChild( gdprLabel );
		form.appendChild( gdprGroup );

		// Error message (hidden by default)
		const errorMsg = document.createElement( 'div' );
		errorMsg.id = 'ecomai-form-error';
		errorMsg.className = 'ecomai-form-error';
		errorMsg.style.display = 'none';
		errorMsg.setAttribute( 'role', 'alert' );
		form.appendChild( errorMsg );

		// Buttons
		const buttonGroup = document.createElement( 'div' );
		buttonGroup.className = 'ecomai-form-buttons';
		buttonGroup.style.cssText = 'display: flex; gap: 12px; margin-top: 20px; justify-content: center; width: 100%;';

		const submitBtn = document.createElement( 'button' );
		submitBtn.id = 'ecomai-form-submit';
		submitBtn.className = 'ecomai-form-btn ecomai-form-btn-primary';
		submitBtn.textContent = cfg.i18n?.connectToAgent || 'Connect to agent';
		submitBtn.type = 'button';

		const cancelBtn = document.createElement( 'button' );
		cancelBtn.id = 'ecomai-form-cancel';
		cancelBtn.className = 'ecomai-form-btn ecomai-form-btn-secondary';
		cancelBtn.textContent = cfg.i18n?.cancel || 'Cancel';
		cancelBtn.type = 'button';

		buttonGroup.appendChild( submitBtn );
		buttonGroup.appendChild( cancelBtn );
		form.appendChild( buttonGroup );

		bubble.appendChild( form );
		wrap.appendChild( bubble );
		dom.messages.appendChild( wrap );

		// Event listeners
		submitBtn.addEventListener( 'click', () => submitContactForm( nameInput, emailInput, gdprCheck, errorMsg ) );
		cancelBtn.addEventListener( 'click', () => hideContactForm() );

		scrollToBottom( false );
		state.escalationFormShown = true;
		state.awaitingUserInfo = true;
		// Persist form state immediately so it survives same-site navigation.
		// This call must be AFTER setting escalationFormShown = true so that
		// persistFormState()'s formPending flag is correctly true.
		persistFormState();
	}

	function showContactForm() {
		if ( dom.messages.querySelector( '.ecomai-msg--form' ) ) return;
		hideOrderForm();
		renderContactForm();
	}

	function hideContactForm() {
		const formElement = dom.messages.querySelector( '.ecomai-msg--form' );
		if ( formElement ) {
			formElement.remove();
		}
		state.escalationFormShown = false;
		state.awaitingUserInfo = false;
		// The form is closed: it must not come back on the next page.
		persistFormState();
	}

	function validateContactForm( name, email, gdprChecked ) {
		const errors = [];

		if ( ! name || name.trim().length < 2 ) {
			errors.push( cfg.i18n?.contactNameTooShort || 'Name must be at least 2 characters' );
		}
		if ( ! name || name.trim().length > 100 ) {
			errors.push( cfg.i18n?.contactNameTooLong || 'Name must be less than 100 characters' );
		}

		const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
		if ( ! email || ! emailRegex.test( email ) ) {
			errors.push( cfg.i18n?.contactInvalidEmail || 'Please enter a valid email address.' );
		}

		// GDPR consent is required.
		if ( ! gdprChecked ) {
			errors.push( cfg.i18n?.contactConsentRequired || 'Please consent to sharing your information to continue' );
		}

		return errors;
	}

	async function submitContactForm( nameInput, emailInput, gdprCheck, errorMsg ) {
		const name  = nameInput.value.trim();
		const email = emailInput.value.trim();
		const gdprChecked = gdprCheck && gdprCheck.checked;

		const needInput = document.getElementById( 'ecomai-form-need' );
		const refInput  = document.getElementById( 'ecomai-form-order-ref' );
		const need      = needInput ? needInput.value.trim() : '';
		const orderRef  = refInput ? refInput.value.trim() : '';

		// Validate
		const errors = validateContactForm( name, email, gdprChecked );
		if ( needInput && need.length < 3 ) {
			errors.push( cfg.i18n?.contactNeedRequired || 'Please tell us in a few words what you need.' );
		}
		if ( errors.length > 0 ) {
			errorMsg.innerHTML = errors.map( e => escHtml( e ) ).join( '<br>' );
			errorMsg.style.display = 'block';
			return;
		}

		errorMsg.style.display = 'none';
		nameInput.disabled = true;
		emailInput.disabled = true;
		if ( gdprCheck ) gdprCheck.disabled = true;

		try {
			const body = new FormData();
			body.append( 'action', 'ecomai_submit_contact_form' );
			body.append( 'nonce', cfg.nonce );
			body.append( 'session_id', state.sessionId );
			body.append( 'name', name );
			body.append( 'email', email );
			if ( need ) body.append( 'need', need );
			if ( orderRef ) body.append( 'order_ref', orderRef );

			console.log( '[ECOMAI] Submitting contact form for session:', state.sessionId );

			const response = await fetch( cfg.ajaxUrl, { method: 'POST', body } );
			const text = await response.text();

			console.log( '[ECOMAI] Contact form response status:', response.status );
			console.log( '[ECOMAI] Contact form response text:', text );

			let res;
			try {
				res = JSON.parse( text );
			} catch ( parseErr ) {
				console.error( '[ECOMAI] Failed to parse JSON response:', parseErr );
				errorMsg.textContent = cfg.i18n?.contactFormError || 'Server error. Please try again or contact support.';
				errorMsg.style.display = 'block';
				nameInput.disabled = false;
				emailInput.disabled = false;
				if ( gdprCheck ) gdprCheck.disabled = false;
				return;
			}

			if ( res.success ) {
				// Mark form as submitted so we don't ask again on second escalation
				state.escalationFormSubmitted = true;
				state.hasExistingContact = true;

				// Cache the e-mail so the "Email me this conversation" strip is pre-filled.
				state.userEmail = email;

				// Persist to localStorage so it survives page reload
				try { localStorage.setItem( 'ecomai_form_submitted_' + state.sessionId, 'true' ); } catch ( e ) {}

				hideContactForm();

				const thankYouMsg = cfg.i18n?.contactThanks || 'Thank you for sharing your information. Our team will be in touch shortly!';
				renderMessage( 'bot', thankYouMsg );
				state.messages.push( { role: 'assistant', content: thankYouMsg } );
				persistHistory();
				state.awaitingUserInfo = false;
				// Now trigger the actual escalation AFTER form is submitted
				triggerEscalationAfterForm();
			} else {
				const errorText = res.data?.message || res.message || cfg.i18n?.contactFormError || 'An error occurred. Please try again.';
				errorMsg.textContent = errorText;
				errorMsg.style.display = 'block';
				console.error( '[ECOMAI] Contact form error:', errorText );
				nameInput.disabled = false;
				emailInput.disabled = false;
				if ( gdprCheck ) gdprCheck.disabled = false;
			}
		} catch ( err ) {
			console.error( '[ECOMAI] Contact form submission error:', err );
			errorMsg.textContent = cfg.i18n?.networkError || 'Network error. Please check your connection and try again.';
			errorMsg.style.display = 'block';
			nameInput.disabled = false;
			emailInput.disabled = false;
			if ( gdprCheck ) gdprCheck.disabled = false;
		}
	}

	function triggerEscalationAfterForm() {
		// Show the "Connecting to agent" yellow system message AFTER form submission
		setTimeout( () => {
			console.log( '[ECOMAI] triggerEscalationAfterForm called for session:', state.sessionId );

			// Render the "Connecting to agent" message as a yellow system message
			renderSystemMessage( cfg.i18n?.connectingAgent || 'Connecting to an agent…' );
			renderResponseTimeInfo();
			renderCancelEscalationButton();
			console.log( '[ECOMAI] Connecting message rendered, total children:', dom.messages.children.length );

			// Make AJAX call to mark conversation as escalated in the backend
			// Add a small delay (1 second) to ensure message is visible before status change
			setTimeout( () => {
				markEscalatedOnBackend();
			}, 1000 );
		}, 500 );
	}

	/**
	 * Renders a "Cancel escalation" button below the connecting-to-agent messages.
	 * The button is removed automatically once an agent connects (status → with_agent).
	 */
	function renderCancelEscalationButton() {
		// Remove any existing cancel button first (avoid duplicates on re-escalation).
		const existing = dom.messages.querySelector( '.ecomai-cancel-escalation-wrap' );
		if ( existing ) existing.remove();

		const wrap = document.createElement( 'div' );
		wrap.className = 'ecomai-cancel-escalation-wrap';
		wrap.style.cssText = 'display:flex;justify-content:center;margin:8px 0;';

		const btn = document.createElement( 'button' );
		btn.className = 'ecomai-cancel-escalation-btn';
		btn.textContent = cfg.i18n?.cancelReturnToAi || '✕ Cancel — return to AI';
		btn.style.cssText = [
			'background:var(--ecomai-primary,#6366f1)',
			'border:none',
			'border-radius:20px',
			'padding:7px 18px',
			'font-size:12px',
			'font-weight:600',
			'color:#ffffff',
			'cursor:pointer',
			'font-family:var(--ecomai-font,sans-serif)',
			'transition:opacity 0.2s',
			'box-shadow:0 2px 8px rgba(0,0,0,0.15)',
		].join(';');

		btn.addEventListener( 'mouseover', () => {
			btn.style.opacity = '0.85';
		} );
		btn.addEventListener( 'mouseout', () => {
			btn.style.opacity = '1';
		} );

		btn.addEventListener( 'click', () => cancelEscalation( wrap ) );

		wrap.appendChild( btn );
		dom.messages.appendChild( wrap );
		scrollToBottom( false );
	}

	/**
	 * Cancels the current escalation and returns the conversation to AI mode.
	 */
	function cancelEscalation( buttonWrap ) {
		const body = new FormData();
		body.append( 'action', 'ecomai_cancel_escalation' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'session_id', state.sessionId );

		fetch( cfg.ajaxUrl, { method: 'POST', body } )
			.then( r => r.json() )
			.then( data => {
				if ( data.success ) {
					// Remove the cancel button.
					if ( buttonWrap && buttonWrap.parentNode ) buttonWrap.remove();

					// Stop agent polling.
					stopPollingForMessages();

					// Reset client state back to AI mode.
					state.conversationStatus = 'active';
					state.escalationFormShown = false;
					state.escalationFormSubmitted = false;
					state.awaitingUserInfo = false;
					updateHeaderStatus();

					// Show confirmation.
					renderSystemMessage( cfg.i18n?.escalationCancelled || '↩️ Escalation cancelled — AI is back.' );
					scrollToBottom( true );
				} else {
					// Agent already connected — let user know (the server names the reason by a code).
					const why = String( data.data?.message || '' );
					renderSystemMessage( 'agent_connected' === data.data?.code || ! why
						? ( cfg.i18n?.cancelAgentConnected || '⚠️ Cannot cancel — agent is already connected.' )
						: ( cfg.i18n?.cancelFailed || why ) );
				}
			} )
			.catch( () => {
				renderSystemMessage( cfg.i18n?.cancelFailed || '⚠️ Could not cancel escalation. Please try again.' );
			} );
	}

	/**
	 * Mark conversation as escalated on backend and start polling for agent messages
	 */
	function markEscalatedOnBackend() {
		// Immediately set conversation status so polling kicks in.
		state.conversationStatus = 'escalated';
		updateHeaderStatus();

		const body = new FormData();
		body.append( 'action', 'ecomai_mark_escalated' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'session_id', state.sessionId );

		console.log( '[ECOMAI] Sending AJAX request to mark as escalated', {
			action: 'ecomai_mark_escalated',
			session_id: state.sessionId,
			ajaxUrl: cfg.ajaxUrl
		} );

		fetch( cfg.ajaxUrl, { method: 'POST', body } )
			.then( res => {
				console.log( '[ECOMAI] Escalation response status:', res.status );
				return res.json();
			} )
			.then( data => {
				console.log( '[ECOMAI] Escalation marked response:', data );
				if ( data.success ) {
					console.log( '[ECOMAI] Escalation successful!' );

					// Start polling for agent messages
					startPollingForAgentMessages();
				} else {
					console.error( '[ECOMAI] Escalation failed:', data.data );
				}
			} )
			.catch( err => {
				console.error( '[ECOMAI] Error marking escalation:', err );
			} );
	}

	/**
	 * Start polling for agent messages (wrapper - delegates to startPollingForMessages)
	 */
	function startPollingForAgentMessages() {
		startPollingForMessages();
	}

	/* =========================================================
	   Order Lookup
	========================================================= */

	function orderFormOpen() {
		return !! ( dom.orderForm && dom.orderForm.style.display !== 'none' );
	}

	function setOrderFormError( message ) {
		if ( ! dom.orderError ) return;
		dom.orderError.textContent = message || '';
		dom.orderError.hidden = ! message;
	}

	function showOrderForm() {
		if ( ! dom.orderForm ) return;
		setOrderFormError( '' );
		dom.orderForm.style.display = '';
		dom.orderEmail.focus();
	}

	// Hides the order form. With opts.focusInput, focus goes back to the
	// message box (closing it with × or Escape).
	function hideOrderForm( opts ) {
		if ( ! orderFormOpen() ) return;
		const hadFocus = dom.orderForm.contains( document.activeElement );
		dom.orderForm.style.display = 'none';
		setOrderFormError( '' );
		if ( ( opts && opts.focusInput ) || hadFocus ) {
			if ( dom.input && ! dom.input.disabled ) {
				dom.input.focus();
			} else if ( dom.input ) {
				// Message box disabled while the assistant answers: keep focus
				// in the chat panel, then move it to the box when it is ready.
				state.focusInputWhenReady = true;
				const panel = dom.messages || null;
				if ( panel ) {
					if ( ! panel.hasAttribute( 'tabindex' ) ) panel.setAttribute( 'tabindex', '-1' );
					panel.focus( { preventScroll: true } );
				}
			}
		}
	}

	// A chip that asks to track an order. The server lists the labels of
	// its own order-lookup chips (cfg.orderLookupChips); other chips only
	// match an explicit tracking intent, not any text with "order" in it.
	function isOrderLookupChip( text ) {
		const t = String( text || '' ).trim().toLowerCase();
		if ( ! t ) return false;
		const known = ( cfg.orderLookupChips || [] ).map( s => String( s ).trim().toLowerCase() );
		if ( known.indexOf( t ) !== -1 ) return true;
		// English, French, Spanish, German, Italian, Portuguese, Dutch (accents optional).
		return /\b(track|tracking)\b.*\border\b|\bwhere('s| is) my (order|parcel|package)\b|\border status\b/i.test( t )
			|| /\bsuiv(i|ie|re)\b.*\bcommande\b|\bo[uù] (est|en est) (ma commande|mon colis)\b|\bstatut de (ma )?commande\b/i.test( t )
			|| /\b(rastrear|seguir)\b.*\bpedido\b|\bd[oó]nde est[aá] mi (pedido|paquete)\b|\b(estado|seguimiento) de(l| mi) pedido\b/i.test( t )
			|| /\b(bestellung|sendung|paket) (verfolgen|nachverfolgen)\b|\bwo ist mein(e)? (bestellung|sendung|paket)\b|\bbestellstatus\b|\bstatus meiner bestellung\b/i.test( t )
			|| /\b(traccia|tracciare|seguire|segui)\b.*\bordine\b|\bdov'?[eè] il mio (ordine|pacco)\b|\bstato (del(l'| mio )?)?ordine\b/i.test( t )
			|| /\b(rastrear|acompanhar)\b.*\b(pedido|encomenda)\b|\bonde est[aá] (o |a )?(meu|minha) (pedido|encomenda|pacote)\b|\b(status|estado) d[oa] (meu |minha )?(pedido|encomenda)\b/i.test( t )
			|| /\b(bestelling|pakket|zending) (volgen|traceren)\b|\bwaar is mijn (bestelling|pakket)\b|\bstatus van mijn bestelling\b|\bbestelstatus\b/i.test( t );
	}

	function fmtI18n( str, value ) {
		return String( str || '' ).replace( '%s', value );
	}

	async function lookupOrder() {
		const email   = dom.orderEmail.value.trim();
		const orderId = dom.orderNumber.value.replace( /\D/g, '' );

		if ( ! email || ! orderId ) {
			setOrderFormError( cfg.i18n?.orderMissing || 'Please provide both your email address and order number.' );
			( email ? dom.orderNumber : dom.orderEmail ).focus();
			return;
		}

		setOrderFormError( '' );
		dom.orderBtn.disabled = true;
		showTyping();
		setInputState( true );

		const body = new FormData();
		body.append( 'action',   'ecomai_lookup_order' );
		body.append( 'nonce',    cfg.nonce );
		body.append( 'email',    email );
		body.append( 'order_id', orderId );

		try {
			const res = await fetch( cfg.ajaxUrl, { method: 'POST', body } ).then( r => r.json() );
			hideTyping();
			setInputState( false );
			dom.orderBtn.disabled = false;

			if ( res.success ) {
				hideOrderForm( { focusInput: true } );
				const d = res.data;
				// Text of a value that may carry markup (DOMParser runs no script or handler).
				const plain = v => ( new DOMParser().parseFromString( String( v == null ? '' : v ), 'text/html' ).body.textContent || '' ).trim();
				const i18n = cfg.i18n || {};
				let msg = '**' + fmtI18n( i18n.orderTitle || 'Order #%s', d.number || d.id || d.order_id || orderId ) + '**\n';
				msg    += fmtI18n( i18n.orderStatus || 'Status: %s', plain( d.status ) ) + '\n';
				msg    += fmtI18n( i18n.orderPlaced || 'Placed: %s', plain( d.date ) ) + '\n';
				msg    += fmtI18n( i18n.orderTotal || 'Total: %s', plain( d.total ) ) + '\n';
				if ( d.items && d.items.length ) {
					msg += '\n' + ( i18n.orderItems || 'Items:' ) + '\n' + d.items.map( i => `• ${plain( i.name )} × ${i.qty}` ).join( '\n' );
				}
				const tr = d.tracking;
				const trackingText = tr && typeof tr === 'object'
					? ( tr.has_tracking ? [ tr.tracking_number, tr.carrier ].filter( Boolean ).join( ' · ' ) : '' )
					: ( tr || '' );
				if ( trackingText ) {
					msg += '\n\n' + fmtI18n( i18n.orderTracking || 'Tracking: %s', plain( trackingText ) );
				}
				renderMessage( 'bot', msg );
				// Chips after the order is found: actions on the order the site offers (none by
				// default), then the hand-over to a person. Labels come localized from the server.
				renderChips( [
					...( Array.isArray( cfg.orderActionChips ) ? cfg.orderActionChips : [] ),
					cfg.i18n?.chipContactSupport || 'Contact support',
				] );
			} else {
				// Kept open so the details can be corrected.
				setOrderFormError( res.data?.message || cfg.i18n?.orderNotFound || "Couldn't find that order. Please check the details and try again." );
				dom.orderEmail.focus();
			}
		} catch {
			hideTyping();
			setInputState( false );
			dom.orderBtn.disabled = false;
			setOrderFormError( cfg.i18n?.error || "I'm having trouble connecting. Please try again." );
		}
	}

	/* =========================================================
	   Local history persistence
	========================================================= */

	function persistHistory() {
		try {
			const key = 'ecomai_history_' + state.sessionId;
			// Keep last 40 messages.
			const toStore = state.messages.slice( -40 );
			localStorage.setItem( key, JSON.stringify( toStore ) );
		} catch { /* ignore quota errors */ }
		// Every change to state.messages passes here: keep the e-mail transcript
		// button in step with the number of messages.
		try { syncEmailTranscriptVisibility(); } catch { /* helper may not be initialised on very early calls */ }
	}

	function restoreHistory() {
		try {
			const key     = 'ecomai_history_' + state.sessionId;
			const stored  = localStorage.getItem( key );
			if ( ! stored ) return;
			const history = JSON.parse( stored );
			if ( ! Array.isArray( history ) ) return;
			state.messages = history;

			// Re-render everything. Two kinds of entry:
			//
			//   • Regular 'user' / 'assistant' turns — render as bubbles. Pass
			//     `opts.savedProducts` from the entry so product cards survive
			//     navigation unchanged.
			//
			//   • Synthetic 'card' entries — the checkout card. Re-rendered in
			//     `silent` mode so it reappears below its bot bubble without
			//     being stored a second time. Without it the customer would land
			//     on the next page with no checkout link.
			history.forEach( msg => {
				if ( msg.role === 'card' ) {
					if ( msg.kind === 'checkout' ) {
						renderCheckoutCard( { silent: true } );
					}
					return;
				}
				// An entry without text of its own is not drawn as a message.
				if ( msg.kind ) return;

				renderMessage( msg.role === 'user' ? 'user' : 'bot', msg.content, new Date(), {
					restoring:     true,
					savedProducts: Array.isArray( msg.products ) ? msg.products : null,
				} );
			} );
		} catch ( e ) {
			// Logged: a failed restore leaves the message area empty.
			console.error( '[ECOMAI restoreHistory] failed:', e );
		}
	}

	/* =========================================================
	   Welcome message + starter chips
	========================================================= */

	function renderWelcome() {
		if ( cfg.welcomeMessage ) {
			renderMessage( 'bot', cfg.welcomeMessage );
		}

		maybeShowStarterChips();
	}

	/* =========================================================
	   Apply design CSS variables
	========================================================= */

	function applyDesign() {
		const d     = cfg.design || {};
		const style = dom.wrapper.style;

		if ( d.primaryColor   ) style.setProperty( '--ecomai-primary',   d.primaryColor );
		if ( d.secondaryColor ) style.setProperty( '--ecomai-secondary', d.secondaryColor );
		if ( d.bgColor        ) style.setProperty( '--ecomai-bg',        d.bgColor );
		if ( d.textColor      ) style.setProperty( '--ecomai-text',      d.textColor );
		if ( d.fontFamily     ) style.setProperty( '--ecomai-font',      `'${d.fontFamily}', system-ui, sans-serif` );

		// Panel size from Settings → Design (px). The CSS keeps the panel
		// inside the viewport whatever is asked for.
		const w = parseInt( d.widgetWidth, 10 );
		const h = parseInt( d.widgetHeight, 10 );
		if ( w > 0 ) style.setProperty( '--ecomai-widget-width',  w + 'px' );
		if ( h > 0 ) style.setProperty( '--ecomai-widget-height', h + 'px' );

		// Border radius.
		const rMap = { square: [ '2px', '4px', '6px', '4px' ], rounded: [ '8px', '14px', '20px', '16px' ], pill: [ '999px', '999px', '24px', '24px' ] };
		const r    = rMap[ d.borderRadius ] || rMap.rounded;
		style.setProperty( '--ecomai-radius-sm', r[0] );
		style.setProperty( '--ecomai-radius-md', r[1] );
		style.setProperty( '--ecomai-radius-lg', r[2] );
		style.setProperty( '--ecomai-radius-widget', r[3] );
	}

	/* =========================================================
	   Textarea auto-resize
	========================================================= */

	function autoResize( el ) {
		el.style.height = 'auto';
		el.style.height = Math.min( el.scrollHeight, 120 ) + 'px';
	}

	/* =========================================================
	   Conversation Status Check (on init)
	========================================================= */

	/**
	 * One-time check of the conversation status from the server.
	 * Sets state.conversationStatus so polling activates when needed.
	 * Only needed when this browser holds an earlier conversation.
	 */
	function needsStatusOnLoad() {
		try {
			return !! localStorage.getItem( 'ecomai_history_' + state.sessionId );
		} catch ( e ) {
			return true;
		}
	}

	function fetchConversationStatus() {
		const body = new FormData();
		body.append( 'action', 'ecomai_get_agent_messages' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'session_id', state.sessionId );
		// Use a very high timestamp so no messages are returned — we only want the status.
		body.append( 'last_timestamp', Math.floor( Date.now() / 1000 ) + 9999 );

		fetch( cfg.ajaxUrl, { method: 'POST', body } )
			.then( r => r.json() )
			.then( data => {
				if ( data.success && data.data?.conversation_status ) {
					const serverStatus = data.data.conversation_status;
					console.log( '[ECOMAI] Server conversation status:', serverStatus );
					state.conversationStatus = serverStatus;
					updateHeaderStatus( data.data.agent_name || '', data.data.agent_avatar_url || '' );

					// Read receipts: take the watermark now, so restored user messages
					// show the right ✓ / ✓✓ at once.
					applyReadWatermark( data.data );

					// The e-mail transcript button follows the status (hidden when
					// blocked) and the number of messages.
					syncEmailTranscriptVisibility();

					// A hand-over in progress while the widget is closed (the customer
					// moved to another page): check for messages at the closed pace
					// (5s), so replies still raise the unread badge, the chime and the
					// tab title. openWidget() goes back to 2s.
					if ( ( serverStatus === 'escalated' || serverStatus === 'with_agent' ) &&
					     ! state.open && ! messagePollingInterval ) {
						console.log( '[ECOMAI] init: starting closed-cadence polling for active handover' );
						startPollingForMessages( 5000 );
					}

					// Bring back the unread badge and the chime repeat loop after a page
					// change during a hand-over: the first check on the new page returns
					// nothing new, so the stored count is used. No chime now (it played
					// on the previous page); the loop gives the next one after 10s.
					if ( ( serverStatus === 'escalated' || serverStatus === 'with_agent' ) &&
					     ! state.open ) {
						restoreUnreadState();
					}

					// If conversation is already closed on server, start fresh.
					// `closed` is never set by same-site navigation, only by the team or
					// by the server after the customer has gone: start a fresh session.
					if ( serverStatus === 'closed' ) {
						const oldId = state.sessionId;
						try {
							localStorage.removeItem( 'ecomai_session_id' );
							localStorage.removeItem( 'ecomai_session_created_at' );
							localStorage.removeItem( 'ecomai_history_' + oldId );
							localStorage.removeItem( 'ecomai_form_submitted_' + oldId );
							localStorage.removeItem( 'ecomai_last_agent_ts_' + oldId );
							localStorage.removeItem( 'ecomai_last_agent_seen_' + oldId );
							localStorage.removeItem( 'ecomai_unread_' + oldId );
						} catch ( e ) { /* quota or disabled */ }
						clearFormState();
						window.ecomaiLastAgentMessageTime = 0;
						state.messages = [];
						state.sessionId = '';
						state.escalationFormSubmitted = false;
						state.hasExistingContact = false;
						state.conversationStatus = '';
						if ( dom.messages ) dom.messages.innerHTML = '';
						state.sessionId = getOrCreateSession();
						renderWelcome();
						// Fresh session (just cleared), so starters are appropriate here.
						maybeShowStarterChips();
					} else if ( serverStatus === 'blocked' ) {
						setInputState( true );
						if ( ! state.blockedMessageShown ) {
							renderSystemMessage( '🚫 ' + ( cfg.i18n?.accessRevoked || 'Your access to this chat has been revoked.' ) );
							state.blockedMessageShown = true;
						}
					}
				}
			} )
			.catch( () => {} );
	}

	/* =========================================================
	   Checkout card
	========================================================= */

	// Phrases with which the assistant sends the customer to the checkout.
	const CHECKOUT_PHRASES = [
		'passer à la caisse', 'passer a la caisse', 'finaliser votre commande',
		'finaliser la commande', 'procéder au paiement', 'proceder au paiement',
		'accéder à la caisse', 'acceder a la caisse', 'aller à la caisse',
		'proceed to checkout', 'go to checkout', 'complete your order',
		'complete the order', 'place your order',
		// Spanish, German, Italian, Portuguese, Dutch.
		'finalizar la compra', 'finalizar tu compra', 'finalizar su compra', 'finalizar el pedido',
		'ir a la caja', 'ir al pago', 'proceder al pago', 'realizar el pedido', 'tramitar el pedido',
		'zur kasse', 'bestellung abschließen', 'bestellung abschliessen', 'zahlung fortfahren',
		'procedi al pagamento', 'procedere al pagamento', 'vai alla cassa', 'andare alla cassa',
		"completa il tuo ordine", "completare l'ordine", "concludi l'ordine", "finalizzare l'ordine",
		'finalizar a compra', 'finalizar compra', 'finalizar o pedido', 'finalizar seu pedido', 'finalizar o seu pedido',
		'ir para o checkout', 'ir para o pagamento', 'prosseguir para o pagamento', 'concluir a compra', 'concluir o pedido',
		'naar de kassa', 'afrekenen', 'bestelling afronden', 'bestelling plaatsen',
	];

	/**
	 * When a reply sends the customer to the checkout in plain text, a
	 * checkout card follows it, so there is always a button to click.
	 */
	function maybeRenderCheckoutCard( reply ) {
		if ( ! cfg.checkoutUrl || ! reply ) return;
		const lowerReply = reply.toLowerCase().replace( /’/g, "'" );
		if ( CHECKOUT_PHRASES.some( p => lowerReply.includes( p ) ) ) {
			setTimeout( () => renderCheckoutCard(), 300 );
		}
	}

	/**
	 * Renders a standalone checkout button card.
	 *
	 * Persists to state.messages unless `opts.silent = true` (restore path),
	 * so the card comes back after same-site navigation.
	 */
	function renderCheckoutCard( opts ) {
		opts = opts || {};
		const url = cfg.checkoutUrl || '#';
		const wrap = document.createElement( 'div' );
		wrap.className = 'ecomai-msg ecomai-msg--commerce';
		wrap.setAttribute( 'role', 'article' );
		// Same-tab links: a second tab would run a second chat widget; the
		// conversation follows the customer to the next page anyway.
		wrap.innerHTML =
			'<div class="ecomai-commerce-card ecomai-commerce-card--checkout">' +
			'<a href="' + _escapeHtmlAttr( url ) + '" class="ecomai-commerce-btn ecomai-commerce-btn--checkout ecomai-commerce-btn--lg">' +
			'🛒 ' + escHtml( cfg.i18n?.proceedToCheckout || 'Proceed to Checkout' ) + ' →</a>' +
			'<a href="' + _escapeHtmlAttr( cfg.cartUrl || '#' ) + '" class="ecomai-commerce-btn ecomai-commerce-btn--cart">' +
			escHtml( cfg.i18n?.viewCart || 'View Cart' ) + '</a>' +
			'</div>';
		dom.messages.appendChild( wrap );
		scrollToBottom( false );

		if ( ! opts.silent ) {
			try {
				state.messages.push( { role: 'card', kind: 'checkout', data: {} } );
				persistHistory();
			} catch ( e ) { /* ignore */ }
		}
	}

	/* =========================================================
	   Header Status Text
	========================================================= */

	/**
	 * Updates the header status line based on conversation state.
	 *
	 * Normal:       ⚡ Instant AI response
	 * Escalated:    ⚡ Avg agent response: ~Xmin
	 * With agent:   ✅ Connected to [Name]
	 * Closed:       Chat ended
	 * Blocked:      🚫 Chat unavailable
	 */
	/**
	 * Renders a response-time info message below the "Connecting to agent" message.
	 * Shows average agent response time if available.
	 */
	function renderResponseTimeInfo() {
		const avg = cfg.avgResponseTime || 0;
		if ( avg <= 0 ) return;

		let label;
		if ( avg < 60 ) {
			label = '~' + avg + 's';
		} else {
			label = '~' + Math.round( avg / 60 ) + ' min';
		}

		renderSystemMessage( ( cfg.i18n?.avgResponseTime || 'Average agent response time: %s' ).replace( '%s', label ) );
	}

	/* =========================================================
	   Agent Identity Swap
	   When a conversation is in agent handover, the header
	   avatar + name are swapped to show the agent's Gravatar +
	   name. On hand-back / close / blocked, the original bot
	   identity is restored from a one-time snapshot taken on
	   first call.
	========================================================= */

	let _botIdentitySnapshot = null;

	function _escapeHtmlAttr( s ) {
		return String( s )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function _escapeEscapedTextAttr( s ) {
		return String( s )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function snapshotBotIdentity() {
		if ( _botIdentitySnapshot !== null ) return;

		_botIdentitySnapshot = {
			floatingName:       null,
			floatingAvatarHTML: null,
			inlineName:         null,
			inlineAvatarHTML:   null,
		};

		const fName = document.querySelector( '.ecomai-panel__bot-name' );
		if ( fName ) _botIdentitySnapshot.floatingName = fName.textContent;

		const fAvatar = document.querySelector( '.ecomai-panel__avatar' );
		if ( fAvatar ) {
			// Capture innerHTML excluding the status dot — the dot is
			// re-emitted on every restore so it always sits at the
			// right z-index regardless of which avatar variant
			// (img vs initials) was originally rendered.
			const clone     = fAvatar.cloneNode( true );
			const cloneDot  = clone.querySelector( '.ecomai-status-dot' );
			if ( cloneDot ) cloneDot.remove();
			_botIdentitySnapshot.floatingAvatarHTML = clone.innerHTML;
		}

		const iName = document.getElementById( 'ecomai-bot-name' );
		if ( iName ) _botIdentitySnapshot.inlineName = iName.textContent;

		const iAvatar = document.getElementById( 'ecomai-avatar-inline' );
		if ( iAvatar ) _botIdentitySnapshot.inlineAvatarHTML = iAvatar.innerHTML;
	}

	function applyAgentIdentity( agentName, agentAvatarUrl ) {
		snapshotBotIdentity();
		if ( ! agentName && ! agentAvatarUrl ) return;

		const safeName   = _escapeHtmlAttr( agentName || cfg.i18n?.agent || 'Agent' );
		const safeAvatar = agentAvatarUrl ? _escapeHtmlAttr( agentAvatarUrl ) : '';

		// Floating widget — name
		const fName = document.querySelector( '.ecomai-panel__bot-name' );
		if ( fName && agentName ) fName.textContent = agentName;

		// Floating widget — avatar (preserve the status dot)
		const fAvatar = document.querySelector( '.ecomai-panel__avatar' );
		if ( fAvatar && safeAvatar ) {
			const dot     = fAvatar.querySelector( '.ecomai-status-dot' );
			const dotHTML = dot ? dot.outerHTML : '';
			fAvatar.innerHTML = '<img src="' + safeAvatar + '" alt="' + safeName + '" class="ecomai-avatar-img" />' + dotHTML;
		}

		// Inline widget — name
		const iName = document.getElementById( 'ecomai-bot-name' );
		if ( iName && agentName ) iName.textContent = agentName;

		// Inline widget — avatar
		const iAvatar = document.getElementById( 'ecomai-avatar-inline' );
		if ( iAvatar && safeAvatar ) {
			iAvatar.innerHTML = '<img src="' + safeAvatar + '" alt="' + safeName + '">';
		}
	}

	function restoreBotIdentity() {
		if ( _botIdentitySnapshot === null ) return;

		const fName = document.querySelector( '.ecomai-panel__bot-name' );
		if ( fName && _botIdentitySnapshot.floatingName !== null ) {
			fName.textContent = _botIdentitySnapshot.floatingName;
		}

		const fAvatar = document.querySelector( '.ecomai-panel__avatar' );
		if ( fAvatar && _botIdentitySnapshot.floatingAvatarHTML !== null ) {
			const dot     = fAvatar.querySelector( '.ecomai-status-dot' );
			const dotHTML = dot ? dot.outerHTML : '';
			fAvatar.innerHTML = _botIdentitySnapshot.floatingAvatarHTML + dotHTML;
		}

		const iName = document.getElementById( 'ecomai-bot-name' );
		if ( iName && _botIdentitySnapshot.inlineName !== null ) {
			iName.textContent = _botIdentitySnapshot.inlineName;
		}

		const iAvatar = document.getElementById( 'ecomai-avatar-inline' );
		if ( iAvatar && _botIdentitySnapshot.inlineAvatarHTML !== null ) {
			iAvatar.innerHTML = _botIdentitySnapshot.inlineAvatarHTML;
		}
	}

	function updateHeaderStatus( agentName, agentAvatarUrl ) {
		const el     = document.querySelector( '.ecomai-panel__bot-status' );
		const status = state.conversationStatus;

		// Swap the avatar + name when in active handover; restore on
		// every other state. Idempotent: re-applying the same agent identity
		// is a no-op visually, and restoring when nothing was ever swapped
		// is also a no-op (snapshot is taken lazily on first apply).
		if ( status === 'with_agent' && ( agentName || agentAvatarUrl ) ) {
			applyAgentIdentity( agentName || '', agentAvatarUrl || '' );
		} else {
			restoreBotIdentity();
		}

		if ( ! el ) return;

		if ( status === 'blocked' ) {
			el.textContent = '🚫 ' + ( cfg.i18n?.statusBlocked || 'Chat unavailable' );
		} else if ( status === 'closed' ) {
			el.textContent = cfg.i18n?.statusEnded || 'Chat ended';
		} else if ( status === 'with_agent' && agentName ) {
			el.textContent = '✅ ' + ( cfg.i18n?.connectedToAgent || 'Connected to {agent_name}' ).replace( '{agent_name}', agentName );
		} else if ( status === 'escalated' ) {
			const avg = cfg.avgResponseTime || 0;
			if ( avg > 0 ) {
				let label;
				if ( avg < 60 ) {
					label = '~' + avg + 's';
				} else {
					label = '~' + Math.round( avg / 60 ) + 'min';
				}
				el.textContent = '⚡ ' + ( cfg.i18n?.statusAvgAgent || 'Avg agent response: {time}' ).replace( '{time}', label );
			} else {
				el.textContent = '⏳ ' + ( cfg.i18n?.statusConnecting || 'Connecting to an agent…' );
			}
		} else {
			el.textContent = '⚡ ' + ( cfg.i18n?.statusInstant || 'Instant AI response' );
		}
	}

	/* =========================================================
	   Polling for Agent Messages
	========================================================= */

	let messagePollingInterval = null;
	let lastConversationStatus = null;
	let statusCheckCount = 0; // Counter to track status checks after conversation appears resolved

	async function pollForAgentMessages() {
		if ( ! state.sessionId ) return;

		// Only poll when the conversation is in an agent-related state.
		// For normal AI-only conversations, polling is unnecessary and
		// causes duplicate message rendering due to clock skew.
		//
		// NOTE — we deliberately do NOT bail on `!state.open` here.
		// When the customer closes the widget mid-handover, the agent's
		// reply must still trigger the unread badge + chime + tab-title
		// flash. closeWidget() is responsible for either stopping the
		// interval entirely (pure-AI conversations) or re-arming it at the
		// 5s closed cadence (agent handover) — the poll itself just runs.
		const needsPolling = state.conversationStatus === 'escalated'
			|| state.conversationStatus === 'with_agent'
			|| state.conversationStatus === 'blocked';
		if ( ! needsPolling ) return;

		// A hidden tab catches up when it becomes visible again (the timer
		// keeps running); nothing is asked of the server meanwhile.
		if ( document.hidden ) return;

		try {
			const body = new FormData();
			body.append( 'action', 'ecomai_get_agent_messages' );
			body.append( 'nonce', cfg.nonce );
			body.append( 'session_id', state.sessionId );
			body.append( 'last_timestamp', window.ecomaiLastAgentMessageTime || 0 );
			// The server's `cursor` says how many messages of that second are already
			// shown, so a second message written in the same second is not skipped. Only valid
			// while the time is still the cursor's own (other code sets the time after a send or a reset).
			const lastBefore = window.ecomaiLastAgentMessageTime || 0;
			const sentSeen = ( window.ecomaiCursorTs > 0 && window.ecomaiCursorTs === lastBefore ) ? ( window.ecomaiCursorSeen || 0 ) : -1;
			if ( sentSeen >= 0 ) {
				body.append( 'seen_at_last', sentSeen );
			}

			const res = await fetch( cfg.ajaxUrl, { method: 'POST', body } ).then( r => r.json() );

			if ( res.success ) {
				// The e-mail transcript button follows a change to or from `blocked`.
				syncEmailTranscriptVisibility();

				// Read receipts: take the watermark at every check, so user messages go
				// from ✓ (delivered) to ✓✓ (read) without waiting for the next message.
				applyReadWatermark( res.data );

				// Handle agent typing indicator
				if ( res.data?.agent_typing ) {
					if ( ! state.agentTypingShown ) {
						showTyping();
						state.agentTypingShown = true;
						console.log( '[ECOMAI] Agent is typing' );
					}
				} else {
					if ( state.agentTypingShown ) {
						hideTyping();
						state.agentTypingShown = false;
						console.log( '[ECOMAI] Agent stopped typing' );
					}
				}

				// Handle agent messages first
				if ( res.data?.messages && Array.isArray( res.data.messages ) && res.data.messages.length > 0 ) {
					res.data.messages.forEach( msg => {
						// Compared with the time before this answer: several new messages can share one second.
						if ( msg.timestamp && ( msg.timestamp > lastBefore || ( sentSeen >= 0 && msg.timestamp === lastBefore ) ) ) {
							// Check if this message is already in state.messages to prevent duplicates
							// Use timestamp to identify unique messages (allows same content to be sent multiple times)
							const isDuplicate = state.messages.some( m =>
								m.timestamp === msg.timestamp && m.role === 'assistant'
							);

							if ( ! isDuplicate ) {
								// Hide agent typing indicator when message arrives
								if ( state.agentTypingShown ) {
									hideTyping();
									state.agentTypingShown = false;
									console.log( '[ECOMAI] Agent message received - hiding typing indicator' );
								}

								// The message area is empty although there is a history: draw
								// the conversation again before this new reply.
								if ( state.open && dom.messages && dom.messages.children.length === 0 ) {
									if ( state.messages.length > 0 ) {
										console.warn( '[ECOMAI] dom.messages was empty before agent reply — replaying state history' );
										// Use restoreHistory which knows how to handle card sentinels
										// and product cards. It reads from localStorage; if that's
										// also empty, fall back to a manual replay from state.messages.
										const localKey = 'ecomai_history_' + state.sessionId;
										let restored = false;
										try {
											if ( localStorage.getItem( localKey ) ) {
												restoreHistory();
												restored = true;
											}
										} catch ( e ) { /* ignore */ }
										if ( ! restored ) {
											// Manual replay from in-memory state.
											state.messages.forEach( m => {
												if ( m.role === 'card' ) return; // skip — needs renderer dispatch
												if ( m.role === 'user' || m.role === 'assistant' ) {
													renderMessage(
														m.role === 'user' ? 'user' : 'bot',
														m.content,
														new Date( m.timestamp || Date.now() ),
														{ restoring: true }
													);
												}
											} );
										}
									}
								}

								// Display agent message in chat
								console.log( '[ECOMAI] Polling: Rendering new message:', msg.content?.substring( 0, 50 ) );
								renderMessage( 'bot', msg.content );
								state.messages.push( { role: 'assistant', content: msg.content } );
								persistHistory();
								window.ecomaiLastAgentMessageTime = msg.timestamp;
								try {
									localStorage.setItem( 'ecomai_last_agent_ts_' + state.sessionId, String( msg.timestamp ) );
								} catch ( e ) { /* disabled or quota */ }
								addUnread();
							} else {
								console.log( '[ECOMAI] Polling: Skipped duplicate message:', msg.content?.substring( 0, 50 ) );
								window.ecomaiLastAgentMessageTime = msg.timestamp;
								try {
									localStorage.setItem( 'ecomai_last_agent_ts_' + state.sessionId, String( msg.timestamp ) );
								} catch ( e ) { /* disabled or quota */ }
							}
						}
					} );
					// Reset status check counter when new messages arrive
					statusCheckCount = 0;
				}
				// Where the chat now stands: the newest second and how many messages carry it.
				if ( res.data?.cursor && res.data.cursor.ts > 0 ) {
					window.ecomaiLastAgentMessageTime = res.data.cursor.ts;
					window.ecomaiCursorTs = res.data.cursor.ts;
					window.ecomaiCursorSeen = res.data.cursor.seen || 0;
					try {
						localStorage.setItem( 'ecomai_last_agent_ts_' + state.sessionId, String( res.data.cursor.ts ) );
						localStorage.setItem( 'ecomai_last_agent_seen_' + state.sessionId, String( window.ecomaiCursorSeen ) );
					} catch ( e ) { /* disabled or quota */ }
				}

				// Check conversation status ONLY (don't show widget on messages)
				if ( res.data?.conversation_status ) {
					const currentStatus = res.data.conversation_status;

					console.log( '[ECOMAI] Status:', lastConversationStatus, '->', currentStatus, '(checks after no messages:', statusCheckCount + ')' );

					// Update state conversation status
					state.conversationStatus = currentStatus;

					// Update header status text on every status change
					updateHeaderStatus( res.data.agent_name || '', res.data.agent_avatar_url || '' );

					// Handle blocked status - only show message once when transitioning to blocked
					if ( currentStatus === 'blocked' && lastConversationStatus !== 'blocked' && ! state.blockedMessageShown ) {
						console.log( '[ECOMAI] 🚫 Conversation is BLOCKED - disabling input' );
						renderSystemMessage( '🚫 ' + ( cfg.i18n?.accessRevoked || 'Your access to this chat has been revoked. You cannot send messages.' ) );
						setInputState( true ); // Disable input
						state.blockedMessageShown = true;
					}

					// Keep input disabled if conversation is blocked
					if ( currentStatus === 'blocked' ) {
						setInputState( true );
					}

					// Detect agent takeover — the server injects a personalized
					// "You have been connected with [Agent Name]…" message that the
					// polling loop will render automatically.  We only need to show
					// the typing indicator here.
					if ( lastConversationStatus !== 'with_agent' && currentStatus === 'with_agent' ) {
						console.log( '[ECOMAI] Agent has taken over' );
						// Agent connected — remove the cancel escalation button.
						const cancelBtn = dom.messages.querySelector( '.ecomai-cancel-escalation-wrap' );
						if ( cancelBtn ) cancelBtn.remove();
						if ( ! state.agentTypingShown ) {
							showTyping();
							state.agentTypingShown = true;
							console.log( '[ECOMAI] Agent typing indicator shown' );
						}
					}

					// When conversation transitions back to bot (active status from agent)
					if ( currentStatus === 'active' && lastConversationStatus === 'with_agent' ) {
						console.log( '[ECOMAI] Agent handed over to bot - re-enabling input' );
						// Hide agent typing indicator
						if ( state.agentTypingShown ) {
							hideTyping();
							state.agentTypingShown = false;
						}
						// Show handover messages to user (split into two messages)
						renderSystemMessage( '✅ ' + ( cfg.i18n?.handedBackToAi || 'You\'ve been handed back to our AI assistant.' ) );
						setTimeout( () => {
							renderSystemMessage( '🤖 ' + ( cfg.i18n?.howCanIHelp || 'How can I help?' ) );
						}, 500 );
						// Re-enable input for user to continue chatting with bot
						setInputState( false );
						state.awaitingReply = false;
					}

					// Increment counter if we're in a resolved state
					if ( currentStatus === 'closed' || currentStatus === 'active' ) {
						statusCheckCount++;
					} else {
						statusCheckCount = 0;
					}

					// Only trigger widget on FIRST status detection of closed/handover
					// AFTER we've confirmed no new messages are coming (statusCheckCount > 1)
					if ( ! state.satisfactionShown && state.messages.length > 0 && statusCheckCount === 1 ) {
						// Conversation just became inactive (closed or handed over)
						if ( currentStatus === 'closed' ) {
							console.log( '[ECOMAI] ✅ Agent CLOSED conversation - showing satisfaction widget' );
							renderSatisfactionWidget();
						} else if ( currentStatus === 'active' && lastConversationStatus === 'with_agent' ) {
							console.log( '[ECOMAI] ✅ Agent HANDED OVER to bot - showing satisfaction widget' );
							renderSatisfactionWidget();
						}
					}

					lastConversationStatus = currentStatus;
				}
			}
		} catch ( err ) {
			console.error( '[ECOMAI] Error polling for agent messages:', err );
		}
	}

	let presenceHeartbeatInterval = null;

	// Current polling cadence in ms. 2000 when the widget is open (active chat),
	// 5000 when the widget is closed but the conversation is in agent handover
	// (we still need to fetch agent replies to trigger the unread badge/chime,
	// but at a gentler cadence to save battery and server load).
	let messagePollingCadence = 2000;

	function startPollingForMessages( cadenceMs ) {
		// Prime the last-seen agent message timestamp BEFORE the first poll
		// fires. Without this guard, the first poll runs with
		// last_timestamp=0 and the server returns every message in the
		// conversation — which the client then renders as "new agent
		// messages", duplicating the entire transcript below
		// "Connecting to agent…" after every escalation.
		//
		// We persist the cutoff per-session so it survives same-site
		// navigation (if the visitor clicks a menu link mid-escalation,
		// the new page re-enters polling without re-rendering history).
		if ( ! window.ecomaiLastAgentMessageTime ) {
			let saved = 0;
			try {
				saved = parseInt( localStorage.getItem( 'ecomai_last_agent_ts_' + state.sessionId ) || '0', 10 );
			} catch ( e ) { /* disabled or quota */ }
			window.ecomaiLastAgentMessageTime = saved > 0 ? saved : Math.floor( Date.now() / 1000 );
			if ( saved > 0 ) {
				try {
					const seen = localStorage.getItem( 'ecomai_last_agent_seen_' + state.sessionId );
					if ( null !== seen ) {
						window.ecomaiCursorTs = saved;
						window.ecomaiCursorSeen = parseInt( seen, 10 ) || 0;
					}
				} catch ( e ) { /* disabled or quota */ }
			}
		}

		// On a fresh page lastConversationStatus is null: take the status found at
		// start-up (fetchConversationStatus()), so a hand-back that follows a page change
		// is still seen as a change from `with_agent` (its notes and the rating are shown).
		if ( lastConversationStatus === null && state.conversationStatus ) {
			lastConversationStatus = state.conversationStatus;
		}

		messagePollingCadence = cadenceMs || 2000;
		if ( messagePollingInterval ) clearInterval( messagePollingInterval );
		messagePollingInterval = setInterval( pollForAgentMessages, messagePollingCadence );

		// Send a presence heartbeat every 15 seconds so the agent knows user is still here.
		if ( presenceHeartbeatInterval ) clearInterval( presenceHeartbeatInterval );
		presenceHeartbeatInterval = setInterval( () => {
			if ( state.open && document.visibilityState === 'visible' ) {
				sendPresence( 'online' );
			}
		}, 15000 );
	}

	/**
	 * Restart the message-polling interval at a different cadence WITHOUT
	 * resetting ecomaiLastAgentMessageTime or any other state. Used when the
	 * customer closes the widget during agent handover — we drop from 2s
	 * to 5s because the customer isn't actively watching the chat.
	 */
	function restartPollingAtCadence( cadenceMs ) {
		if ( ! state.sessionId ) return;
		messagePollingCadence = cadenceMs;
		if ( messagePollingInterval ) clearInterval( messagePollingInterval );
		messagePollingInterval = setInterval( pollForAgentMessages, messagePollingCadence );
	}

	function stopPollingForMessages() {
		if ( messagePollingInterval ) {
			clearInterval( messagePollingInterval );
			messagePollingInterval = null;
		}
		if ( presenceHeartbeatInterval ) {
			clearInterval( presenceHeartbeatInterval );
			presenceHeartbeatInterval = null;
		}
	}

	/* =========================================================
	   Keyboard trap in open panel
	========================================================= */

	function trapFocus( e ) {
		if ( ! state.open ) return;
		const focusable = dom.panel.querySelectorAll(
			'button:not(:disabled), [href], input, textarea, [tabindex]:not([tabindex="-1"])'
		);
		const first = focusable[0];
		const last  = focusable[ focusable.length - 1 ];

		if ( e.key === 'Tab' ) {
			if ( e.shiftKey ) {
				if ( document.activeElement === first ) { e.preventDefault(); last.focus(); }
			} else {
				if ( document.activeElement === last )  { e.preventDefault(); first.focus(); }
			}
		}
		if ( e.key === 'Escape' ) closeWidget( false );
	}

	/* =========================================================
	   Email Transcript — "Email me this conversation"
	   ---------------------------------------------------------
	   Customer-facing button in the floating widget header.
	   Renders an inline strip with email + GDPR consent (if no
	   email on file) and POSTs to the ecomai_email_transcript AJAX
	   endpoint. Server is rate-limited (5 min/session) and
	   refuses empty or blocked conversations.
	========================================================= */

	/**
	 * Show or hide the ✉️ email-transcript button based on:
	 *   - cfg.emailTranscriptEnabled (admin toggle)
	 *   - state.messages.length > 0 (nothing to email if empty)
	 *   - state.conversationStatus !== 'blocked' (no re-engagement vector)
	 *
	 * Safe to call before DOM is ready — no-ops if dom.emailTranscript
	 * is not cached. Called from message render sites and after status
	 * changes.
	 */
	function syncEmailTranscriptVisibility() {
		if ( ! dom.emailTranscript ) return;
		// Truthy check — wp_localize_script coerces PHP booleans to JS strings.
		if ( ! cfg.emailTranscriptEnabled ) {
			dom.emailTranscript.style.display = 'none';
			return;
		}
		const hasMessages = Array.isArray( state.messages ) && state.messages.length > 0;
		const isBlocked   = state.conversationStatus === 'blocked';
		dom.emailTranscript.style.display = ( hasMessages && ! isBlocked ) ? '' : 'none';
	}

	/**
	 * Render an inline mini-form inside the chat thread asking the
	 * customer where to send the transcript. Pre-fills the email
	 * field from state.userEmail / cfg.userEmail when known. Adds
	 * a GDPR consent checkbox when no email is on file. Cancel
	 * removes the strip without side effects.
	 */
	function openEmailTranscriptStrip() {
		if ( ! dom.messages ) return;

		// If a strip is already open, just focus its email input — never
		// stack two strips.
		const existing = dom.messages.querySelector( '.ecomai-email-transcript-strip' );
		if ( existing ) {
			const focusInput = existing.querySelector( 'input[type="email"]' );
			if ( focusInput ) focusInput.focus();
			return;
		}

		// Empty / blocked guard — defensive (the button should already
		// be hidden, but if a race let it through, refuse politely).
		if ( ! state.messages || state.messages.length === 0 ) {
			renderSystemMessage( '⚠️ ' + ( cfg.i18n?.emailTranscriptEmpty || 'There are no messages to send yet.' ) );
			return;
		}
		if ( state.conversationStatus === 'blocked' ) return;

		const knownEmail = state.userEmail || cfg.userEmail || '';
		const needsConsent = ! knownEmail;

		const wrap = document.createElement( 'div' );
		wrap.className = 'ecomai-msg ecomai-msg--system ecomai-email-transcript-strip';

		const card = document.createElement( 'div' );
		card.className = 'ecomai-email-transcript-card';

		const prompt = document.createElement( 'div' );
		prompt.className = 'ecomai-email-transcript-prompt';
		prompt.textContent = cfg.i18n?.emailTranscriptPrompt || 'Send a copy of this conversation to:';
		card.appendChild( prompt );

		const emailInput = document.createElement( 'input' );
		emailInput.type        = 'email';
		emailInput.className   = 'ecomai-email-transcript-input';
		emailInput.placeholder = cfg.i18n?.emailTranscriptPlaceholder || 'your@email.com';
		emailInput.value       = knownEmail;
		emailInput.setAttribute( 'autocomplete', 'email' );
		emailInput.setAttribute( 'aria-label', cfg.i18n?.emailTranscriptPrompt || 'Email address' );
		card.appendChild( emailInput );

		// GDPR consent — only when no email is currently on file.
		let consentBox = null;
		if ( needsConsent ) {
			const consentRow = document.createElement( 'label' );
			consentRow.className = 'ecomai-email-transcript-consent';

			consentBox = document.createElement( 'input' );
			consentBox.type = 'checkbox';
			consentBox.setAttribute( 'aria-required', 'true' );

			const consentText = document.createElement( 'span' );
			consentText.textContent = cfg.i18n?.emailTranscriptConsent || 'I agree to receive this transcript by email.';

			consentRow.appendChild( consentBox );
			consentRow.appendChild( consentText );
			card.appendChild( consentRow );
		}

		const errBox = document.createElement( 'div' );
		errBox.className = 'ecomai-email-transcript-error';
		errBox.style.display = 'none';
		errBox.setAttribute( 'role', 'alert' );
		card.appendChild( errBox );

		const btnRow = document.createElement( 'div' );
		btnRow.className = 'ecomai-email-transcript-buttons';

		const sendBtn = document.createElement( 'button' );
		sendBtn.type        = 'button';
		sendBtn.className   = 'ecomai-email-transcript-btn-send';
		sendBtn.textContent = cfg.i18n?.emailTranscriptSend || 'Send';

		const cancelBtn = document.createElement( 'button' );
		cancelBtn.type        = 'button';
		cancelBtn.className   = 'ecomai-email-transcript-btn-cancel';
		cancelBtn.textContent = cfg.i18n?.emailTranscriptCancel || 'Cancel';

		btnRow.appendChild( sendBtn );
		btnRow.appendChild( cancelBtn );
		card.appendChild( btnRow );

		wrap.appendChild( card );
		dom.messages.appendChild( wrap );
		scrollToBottom();

		// Focus the email field if empty, otherwise focus the send button
		// so a user with email on file can submit with one keystroke.
		if ( ! emailInput.value ) {
			emailInput.focus();
		} else {
			sendBtn.focus();
		}

		const showErr = ( msg ) => {
			errBox.textContent = msg;
			errBox.style.display = 'block';
		};
		const clearErr = () => {
			errBox.textContent = '';
			errBox.style.display = 'none';
		};

		emailInput.addEventListener( 'keydown', ( e ) => {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				sendBtn.click();
			}
		} );

		cancelBtn.addEventListener( 'click', () => {
			wrap.remove();
		} );

		sendBtn.addEventListener( 'click', async () => {
			clearErr();
			const email = ( emailInput.value || '' ).trim();
			// Lightweight client-side email check — server validates again.
			if ( ! email || ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) {
				showErr( cfg.i18n?.emailTranscriptInvalid || 'Please enter a valid email address.' );
				emailInput.focus();
				return;
			}
			if ( consentBox && ! consentBox.checked ) {
				showErr( cfg.i18n?.emailTranscriptConsentRequired || 'Please confirm consent to receive the transcript by email.' );
				return;
			}

			sendBtn.disabled = true;
			cancelBtn.disabled = true;
			const origLabel = sendBtn.textContent;
			sendBtn.textContent = '…';

			try {
				const result = await submitEmailTranscript( email, consentBox ? consentBox.checked : true );
				if ( result.ok ) {
					// Cache email locally so future strips pre-fill.
					state.userEmail = email;
					wrap.remove();
					renderSystemMessage( '✅ ' + ( cfg.i18n?.emailTranscriptSuccess || 'Transcript sent! Check your inbox.' ) );
				} else {
					showErr( result.message || ( cfg.i18n?.emailTranscriptError || 'We could not send the email right now. Please try again later.' ) );
					sendBtn.disabled = false;
					cancelBtn.disabled = false;
					sendBtn.textContent = origLabel;
				}
			} catch ( e ) {
				console.warn( '[ECOMAI] Email transcript submit error:', e );
				showErr( cfg.i18n?.emailTranscriptError || 'We could not send the email right now. Please try again later.' );
				sendBtn.disabled = false;
				cancelBtn.disabled = false;
				sendBtn.textContent = origLabel;
			}
		} );
	}

	/**
	 * POST to ecomai_email_transcript. Returns { ok, message } so the
	 * caller can branch without inspecting raw responses.
	 *
	 * @param {string}  email
	 * @param {boolean} consent
	 * @returns {Promise<{ok: boolean, message?: string}>}
	 */
	async function submitEmailTranscript( email, consent ) {
		try {
			const body = new FormData();
			body.append( 'action', 'ecomai_email_transcript' );
			body.append( 'nonce', cfg.nonce );
			body.append( 'session_id', state.sessionId );
			body.append( 'email', email );
			body.append( 'consent', consent ? '1' : '0' );

			const res = await fetch( cfg.ajaxUrl, { method: 'POST', body } ).then( r => r.json() );
			if ( res && res.success ) {
				return { ok: true, message: ( res.data && res.data.message ) || '' };
			}
			let msg = ( res && res.data && res.data.message ) || '';
			// Friendlier rate-limit copy from the i18n bundle if the server
			// flagged it explicitly.
			if ( res && res.data && res.data.rate_limit ) {
				msg = cfg.i18n?.emailTranscriptRateLimited || msg;
			}
			return { ok: false, message: msg };
		} catch ( e ) {
			return { ok: false, message: cfg.i18n?.emailTranscriptError || '' };
		}
	}

	/* =========================================================
	   Bootstrap
	========================================================= */

	/**
	 * A picture that fails to load (deleted file, address of a former site, blocked host) must not leave
	 * a broken-image mark and its alt text in the header: it is replaced by the assistant's initial on the
	 * brand colour, exactly what a shop without a picture gets. Covers the header, the typing indicator and
	 * any avatar drawn later (agent takeover), since image errors are caught on the whole widget.
	 */
	function replaceBrokenAvatar( img ) {
		if ( ! img || ! img.parentNode || img.dataset.ecomaiFallback ) return;
		const holder = img.closest( '.ecomai-panel__avatar, .ecomai-typing__avatar' );
		if ( ! holder ) return;
		const name = ( img.getAttribute( 'alt' ) || cfg.botName || '' ).trim();
		const span = document.createElement( 'span' );
		if ( img.classList.contains( 'ecomai-avatar-img' ) ) span.className = 'ecomai-avatar-initials';
		span.style.background = 'var(--ecomai-primary)';
		span.textContent = ( name.charAt( 0 ) || cfg.initials || 'A' ).toUpperCase();
		img.dataset.ecomaiFallback = '1';
		img.replaceWith( span );
	}

	function watchAvatarImages() {
		// Image errors do not bubble: listen in the capture phase.
		dom.wrapper.addEventListener( 'error', function ( e ) {
			if ( e.target && e.target.tagName === 'IMG' ) replaceBrokenAvatar( e.target );
		}, true );
		// Pictures that already failed before this script ran (it is loaded with defer).
		dom.wrapper.querySelectorAll( '.ecomai-panel__avatar img, .ecomai-typing__avatar img' ).forEach( function ( img ) {
			if ( img.complete && img.naturalWidth === 0 ) replaceBrokenAvatar( img );
		} );
	}

	function init() {
		try {
			dom.wrapper   = document.getElementById( 'ecomai-chatbot-wrapper' );
			if ( ! dom.wrapper ) {
				console.log( '[ECOMAI] Wrapper element not found - chat widget not initializing' );
				return;
			}

			watchAvatarImages();

			dom.fab       = document.getElementById( 'ecomai-fab' );
			dom.panel     = document.getElementById( 'ecomai-panel' );
			dom.messages  = document.getElementById( 'ecomai-messages' );
			dom.typing    = document.getElementById( 'ecomai-typing' );
			dom.chips     = document.getElementById( 'ecomai-chips' );
			dom.input     = document.getElementById( 'ecomai-input' );
			dom.send      = document.getElementById( 'ecomai-send' );
			dom.badge     = document.getElementById( 'ecomai-unread-badge' );
			dom.mute      = document.getElementById( 'ecomai-mute-toggle' );
			// Email transcript ✉️ button. Hidden by default in
			// markup; revealed by syncEmailTranscriptVisibility() when
			// the feature is enabled AND the conversation has messages
			// AND the conversation isn't blocked.
			dom.emailTranscript = document.getElementById( 'ecomai-email-transcript' );
			dom.minimize  = document.getElementById( 'ecomai-minimize' );
			dom.close     = document.getElementById( 'ecomai-close' );
			dom.orderForm = document.getElementById( 'ecomai-order-form' );
			dom.orderEmail  = document.getElementById( 'ecomai-order-email' );
			dom.orderNumber = document.getElementById( 'ecomai-order-number' );
			dom.orderBtn  = document.getElementById( 'ecomai-order-lookup-btn' );
			dom.orderClose = document.getElementById( 'ecomai-order-form-close' );
			dom.orderError = document.getElementById( 'ecomai-order-error' );

			// Session.
			state.sessionId = getOrCreateSession();

			// The form-submitted flag is read BEFORE restoreFormState(), which uses it to
			// decide whether a pending contact form comes back after a page change.
			let formSubmittedBefore = false;
			try { formSubmittedBefore = localStorage.getItem( 'ecomai_form_submitted_' + state.sessionId ) === 'true'; } catch ( e ) {}
			if ( formSubmittedBefore ) {
				state.escalationFormSubmitted = true;
				state.hasExistingContact = true;
				console.log( '[ECOMAI] Form previously submitted, will skip on next escalation' );
			}

			// Bring back a contact form that was waiting for the visitor when
			// they navigated from another page on the same site.
			restoreFormState();

			// Pre-fill email if available from config or WooCommerce customer.
			if ( cfg.userEmail ) {
				state.userEmail = cfg.userEmail;
			}

			// Apply design tokens.
			applyDesign();

			// Events - wrap in defensive checks.
			if ( dom.fab ) {
				dom.fab.addEventListener( 'click', () => state.open ? closeWidget( false ) : openWidget() );
			}
			if ( dom.minimize ) {
				// Minimize just hides the panel — conversation stays alive.
				dom.minimize.addEventListener( 'click', () => closeWidget( false ) );
			}
			if ( dom.close ) {
				// Close button (X): hides the panel, sends presence "offline" and marks the
				// conversation idle (see closeWidget()).
				dom.close.addEventListener( 'click', () => closeWidget( true ) );
			}

			// Mute / unmute notification chime. Only render the button
			// if the site has notification sound enabled — if it's globally
			// disabled there's nothing to mute.
			if ( dom.mute ) {
				// Truthy check — wp_localize_script coerces PHP booleans to JS strings.
				if ( ! cfg.notificationSoundEnabled ) {
					dom.mute.style.display = 'none';
				} else {
					updateMuteButton();
					dom.mute.addEventListener( 'click', () => {
						setNotificationsMuted( ! notificationsMuted() );
					} );
				}
			}

			// Email transcript ✉️ button. Hidden by default in
			// the markup; either the feature gate hides it permanently
			// or syncEmailTranscriptVisibility() reveals it once the
			// conversation has at least one message.
			if ( dom.emailTranscript ) {
				// Truthy check — wp_localize_script coerces PHP booleans to JS strings.
				if ( ! cfg.emailTranscriptEnabled ) {
					dom.emailTranscript.style.display = 'none';
				} else {
					dom.emailTranscript.addEventListener( 'click', () => openEmailTranscriptStrip() );
					syncEmailTranscriptVisibility();
				}
			}

			// Restore the tab title if the user comes back to the tab and
			// the chat is open (otherwise wait for openWidget→clearUnread).
			document.addEventListener( 'visibilitychange', () => {
				if ( document.visibilityState === 'visible' && state.open && state.unread === 0 ) {
					restoreTabTitle();
				}
			} );

			// --- Browser / tab close: notify the server the user left ---
			// `pagehide` is more reliable than `beforeunload` on mobile.
			window.addEventListener( 'pagehide', () => handlePageUnload() );
			// Fallback for older browsers.
			window.addEventListener( 'beforeunload', () => handlePageUnload() );

			// --- Visibility change: track when user hides/shows the tab ---
			document.addEventListener( 'visibilitychange', () => {
				if ( document.visibilityState === 'hidden' ) {
					// User switched tabs or minimized browser — notify server.
					markConversationIdle();
				} else if ( document.visibilityState === 'visible' && state.sessionId && state.messages.length > 0 ) {
					// User came back — reactivate on server.
					reactivateConversation();
				}
			} );

			if ( dom.send ) {
				dom.send.addEventListener( 'click', () => sendMessage() );
			}

			if ( dom.input ) {
				dom.input.addEventListener( 'keydown', e => {
					if ( e.key === 'Enter' && ! e.shiftKey ) {
						e.preventDefault();
						sendMessage();
					}
				} );

				dom.input.addEventListener( 'input', () => {
					autoResize( dom.input );
					dom.send.disabled = dom.input.value.trim() === '' || state.awaitingReply;
					// Track user typing
					if ( dom.input.value.trim() !== '' ) {
						markUserAsTyping();
					}
				} );
			}

			if ( dom.orderBtn ) {
				dom.orderBtn.addEventListener( 'click', lookupOrder );
			}
			if ( dom.orderClose ) {
				dom.orderClose.addEventListener( 'click', () => hideOrderForm( { focusInput: true } ) );
			}
			if ( dom.orderForm ) {
				dom.orderForm.addEventListener( 'keydown', e => {
					if ( e.key === 'Escape' ) {
						e.preventDefault();
						e.stopPropagation();
						hideOrderForm( { focusInput: true } );
					} else if ( e.key === 'Enter' && e.target.tagName === 'INPUT' ) {
						e.preventDefault();
						lookupOrder();
					}
				} );
			}

			// Chips: the order-lookup chip opens the order form; any other chip closes it.
			if ( dom.chips ) {
				dom.chips.addEventListener( 'click', e => {
					const chip = e.target.closest ? e.target.closest( '.ecomai-chip' ) : null;
					if ( ! chip ) return;
					if ( cfg.orderAgentEnabled && ( chip.dataset.ecomaiOrderLookup === '1' || isOrderLookupChip( chip.textContent ) ) ) {
						showOrderForm();
					} else {
						hideOrderForm();
					}
				} );
			}

			// Focus trap.
			document.addEventListener( 'keydown', trapFocus );

			// Restore previous history or show welcome.
			let hasHistory = null;
			try { hasHistory = localStorage.getItem( 'ecomai_history_' + state.sessionId ); } catch ( e ) {}
			if ( hasHistory ) {
				restoreHistory();
			} else {
				renderWelcome();
			}

			// Show conversation starters, but only for fresh sessions. If the
			// user is returning to an ongoing conversation (hasHistory with
			// user turns), the starter chips should not reappear.
			maybeShowStarterChips();

			// Rate-limit reset every minute.
			setInterval( () => { state.rateLimitCount = 0; }, 60000 );

			// Check the actual conversation status from the server on init.
			// This ensures polling activates if the conversation was escalated
			// in a previous page load.
			//
			// A visitor who has never used the chat has nothing to check: the
			// request is then left until the widget is opened, so an ordinary
			// page view costs the site no extra request. It runs at once when
			// this browser holds an earlier conversation.
			if ( state.sessionId && needsStatusOnLoad() ) {
				state.statusFetched = true;
				fetchConversationStatus();
			}

			console.log( '[ECOMAI] Widget initialized successfully' );
		} catch ( err ) {
			console.error( '[ECOMAI] Init error:', err );
		}
	}

	// Start now when the page is already parsed (script loaded late, by defer or by another loader).
	// The loader that brings this script on the visitor's first interaction sets ecomaiChatOpenOnLoad
	// when that interaction was a click on the chat button: the chat then opens as soon as it is ready.
	function start() {
		init();
		window.ecomaiChatReady = true;
		if ( nonceIsOld() ) {
			refreshNonce();
		}
		if ( window.ecomaiChatOpenOnLoad && dom.fab && ! state.open ) {
			window.ecomaiChatOpenOnLoad = false;
			openWidget();
		}
		// A click on "Ask about this product" before the script arrived (see the loader).
		if ( 'string' === typeof window.ecomaiChatAskProduct ) {
			const name = window.ecomaiChatAskProduct;
			window.ecomaiChatAskProduct = null;
			askAboutProduct( name );
		}
	}
	// The chat starts once the browser holds a session id (see sessionReady()).
	function startWhenReady() {
		sessionReady().then( start, start );
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', startWhenReady );
	} else {
		startWhenReady();
	}

} )();
