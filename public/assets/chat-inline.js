/* Script of the inline chat (shortcode mode="inline").
   Printed by templates/chat-widget-inline.php, which then calls
   window.ecomaiInlineChatStart( config, i18n ) once per chat. */
/**
 * Starts one inline chat. Called by the template, once per chat on the page.
 *
 * @param {Object} config Settings of this chat (ECOMAI_Chat_Widget::get_js_config()).
 * @param {Object} i18n   Translated texts, by group.
 */
window.ecomaiInlineChatStart = function ( config, i18n ) {
(function() {
	// Silent for visitors; see the `debug` flag in ECOMAI_Chat_Widget::get_js_config().
	const ecomaiNoop = function () {};
	const console = config.debug ? window.console : { log: ecomaiNoop, info: ecomaiNoop, debug: ecomaiNoop, warn: ecomaiNoop, error: ecomaiNoop, table: ecomaiNoop, group: ecomaiNoop, groupEnd: ecomaiNoop };
	let nonce = config.nonce;
	const ajaxUrl = config.ajaxUrl;
	// A page served from a cache can carry a security token older than WordPress accepts: fetch a
	// fresh one when the page is more than six hours old, and when a message is refused as expired.
	let nonceAt = ( Number( config.nonceAt ) || 0 ) * 1000;
	const nonceIsOld = () => ! nonceAt || Date.now() - nonceAt > 6 * 3600 * 1000;
	async function refreshNonce() {
		try {
			const fd = new FormData();
			fd.append('action', 'ecomai_fresh_nonce');
			const j = await (await fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' })).json();
			if (j && j.success && j.data && j.data.nonce) {
				nonce = j.data.nonce;
				config.nonce = nonce;
				nonceAt = Date.now();
				return true;
			}
		} catch (e) { /* offline: keep the token we have */ }
		return false;
	}
	if (nonceIsOld()) {
		refreshNonce();
	}

	const DOM = {
		chatbot: document.getElementById('ecomai-chatbot-inline'),
		messages: document.getElementById('ecomai-messages-inline'),
		scrollToLatest: document.getElementById('ecomai-scroll-to-latest'),
		input: document.getElementById('ecomai-message-input-inline'),
		send: document.getElementById('ecomai-send-btn-inline'),
		typing: document.getElementById('ecomai-typing-inline'),
	};

	let sessionId = '';
	let awaitingReply = false;
	let messages = [];
	const inlineStoragePrefix = 'ecomai_inline';
	let inlineCapturedEmail = config.userEmail || '';

	// Session management. The server only accepts a session id the site issued and signed
	// (ecomai_new_session_id() on the server): the id is what gives access to the conversation.
	const ISSUED_SESSION = /^ecomai_[0-9a-f]{32}_[0-9a-f]{24}$/;
	let sessionRequest = null;

	function sessionIsUsable(session) {
		return ISSUED_SESSION.test(session);
	}

	function storeSession(session) {
		try {
			sessionStorage.setItem('ecomai_session_id', session);
		} catch (e) {}
		try {
			localStorage.setItem(inlineStoragePrefix + '_session_id', session);
			localStorage.setItem(inlineStoragePrefix + '_session_created_at', String(Date.now()));
		} catch (e) {}
	}

	// Asks the site for a new session id and keeps it, unless one was adopted in the meantime.
	function requestSession() {
		if (sessionRequest) {
			return sessionRequest;
		}
		const fd = new FormData();
		fd.append('action', 'ecomai_new_session');
		sessionRequest = fetch(config.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' })
			.then(r => r.json())
			.then(j => {
				const id = j && j.success && j.data ? String(j.data.session_id || '') : '';
				if (!sessionId && ISSUED_SESSION.test(id)) {
					sessionId = id;
					storeSession(id);
				}
				return sessionId;
			})
			.catch(() => sessionId)
			.then(id => {
				sessionRequest = null;
				return id;
			});
		return sessionRequest;
	}

	function getOrCreateSession() {
		let session = '';
		try {
			session = sessionStorage.getItem('ecomai_session_id') || '';
		} catch (e) {}
		if (!session) {
			try {
				session = localStorage.getItem(inlineStoragePrefix + '_session_id') || '';
			} catch (e) {
				session = '';
			}
		}
		// An id made by an earlier version of this script is not accepted by the server any more.
		if (session && !sessionIsUsable(session)) {
			session = '';
		}
		if (!session) {
			// None yet: ask the site for one. Until it arrives the id is empty; a message sent
			// without one starts the conversation under an id the server returns.
			requestSession();
			return '';
		}
		storeSession(session);
		return session;
	}

	function inlineHistoryKey() {
		return inlineStoragePrefix + '_history_' + sessionId;
	}

	function persistInlineHistory() {
		if (!sessionId || !Array.isArray(messages)) return;
		try {
			const toStore = messages
				.filter(msg => msg && msg.text && !msg.isForm)
				.slice(-80);
			localStorage.setItem(inlineHistoryKey(), JSON.stringify(toStore));
		} catch (e) {
			console.warn('[ECOMAI Inline] Could not persist history:', e);
		}
		// The check's position goes with the history it matches (see resumeInlineConversation()).
		saveInlineCursor();
	}

	function restoreInlineHistory() {
		if (!sessionId) return false;
		try {
			const raw = localStorage.getItem(inlineHistoryKey());
			if (!raw) return false;
			const history = JSON.parse(raw);
			if (!Array.isArray(history) || history.length === 0) return false;

			DOM.messages.innerHTML = '';
			messages = [];
			history.forEach(msg => {
				if (!msg || !msg.text || !msg.sender) return;
				addMessage(
					String(msg.text),
					msg.sender === 'user' ? 'user' : 'bot',
					false,
					msg.messageType || null,
					{
						skipPersist: true,
						skipEchoCheck: true,
						products: Array.isArray(msg.products) ? msg.products : null,
						ts: Number(msg.ts) || 0
					}
				);
			});
			setTimeout(scrollToLatestMessage, 0);
			return messages.length > 0;
		} catch (e) {
			console.warn('[ECOMAI Inline] Could not restore history:', e);
			return false;
		}
	}

	// Whether a link opens in a new tab (same rule as shouldOpenInNewTab() in chat.js):
	// same tab for pages of this site; new tab for other sites and for downloadable
	// files of this site.
	function shouldOpenInNewTabInline(url) {
		try {
			const parsed = new URL(url, window.location.href);
			const currentHost = window.location.hostname.replace(/^www\./i, '');
			const linkHost    = parsed.hostname.replace(/^www\./i, '');
			if (linkHost !== currentHost) return true;
			const fileExtPattern = /\.(pdf|doc|docx|xls|xlsx|ppt|pptx|csv|txt|zip|tar|gz|mp4|mov|avi|webm|mkv|mp3|wav|ogg|flac|m4a|epub|odt|ods)(\?|#|$)/i;
			if (fileExtPattern.test(parsed.pathname + parsed.search + parsed.hash)) return true;
			return false;
		} catch (e) {
			return false;
		}
	}
	function linkTargetAttrsInline(url) {
		return shouldOpenInNewTabInline(url) ? ' target="_blank" rel="noopener noreferrer"' : '';
	}

	function escEscapedTextAttrInline(value) {
		return String(value == null ? '' : value)
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	// Add message to chat
	// Helper function to format links in text
	function formatLinksInText(text) {
		// Format the text: handle markdown, lists, links, and line breaks
		let result = escHtml(text);

		// Fix malformed URL structures from API
		result = result.replace(
			/(https?:\/\/[^\s<>"'()]+)"\s*(?:target|rel|style|class|href)\s*=\s*["'][^"']*["'](?:\s*(?:target|rel|style|class|href)\s*=\s*["'][^"']*["'])*\s*>\s*([A-Za-zÀ-ÿ][A-Za-zÀ-ÿ0-9\s'-]*)/g,
			function(match, url, textLabel) {
				return '<a href="' + escEscapedTextAttrInline(url) + '"' + linkTargetAttrsInline(url) + ' style="color: #6366f1; text-decoration: underline;">' + textLabel.trim() + '</a>';
			}
		);

		// Remove orphaned HTML attributes
		result = result.replace(/"\s+(?:target|rel|style|class|href)\s*=/g, ' ');
		result = result.replace(/\s+>/g, ' ');

		// Convert markdown bold **text** to <strong>text</strong>
		result = result.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');

		// Convert markdown italic *text* to <em>text</em> (but avoid matching **)
		result = result.replace(/\*([^*]+)\*/g, '<em>$1</em>');

		// Format numbered lists: "1. text" at start or after line break becomes on new line
		result = result.replace(/(\s|^)(\d+)\.\s+/g, '<br />\n$2. ');

		// Format bullet points: "* text" becomes on new line with bullet
		result = result.replace(/(\s)\*\s+/g, '<br />\n• ');

		// Handle bracket-style links [http://...]
		const bracketLinkPattern = /\[((https?:\/\/)[^\]]+)\]/g;
		result = result.replace(bracketLinkPattern, function(match, url, protocol) {
			let linkText = url;
			const parts = url.split('/');
			const lastPart = parts[parts.length - 1];
			if (lastPart) {
				// A stray "%" makes decodeURIComponent throw, which used to stop the whole message from showing.
				try { linkText = decodeURIComponent(lastPart); } catch (e) { linkText = lastPart; }
			}
			return '<a href="' + escEscapedTextAttrInline(url) + '"' + linkTargetAttrsInline(url) + ' style="color: #6366f1; text-decoration: underline;">' + escHtml(linkText) + '</a>';
		});

		// Handle markdown-style links [text](url)
		// Web addresses only: a link written as [text](javascript:...) stays plain text.
		const markdownLinkPattern = /\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g;
		result = result.replace(markdownLinkPattern, function(match, label, url) {
			return '<a href="' + escEscapedTextAttrInline(url) + '"' + linkTargetAttrsInline(url) + ' style="color: #6366f1; text-decoration: underline;">' + label + '</a>';
		});

		// Handle bare URLs
		const urlPattern = /(https?:\/\/[^\s<>"'()]+)/gi;
		result = result.replace(urlPattern, function(match, url, offset, whole) {
			// Judge THIS occurrence by its own position (not the first place the same address appears):
			// an address already inside a tag (an href value) or inside the text of a link is left alone.
			// Wrapping it again there would put a quote inside the existing attribute and break out of it.
			const before = whole.substring(0, offset);
			const insideTag = before.lastIndexOf('<') > before.lastIndexOf('>');
			const insideLinkText = before.lastIndexOf('<a ') > before.lastIndexOf('</a>');
			if (insideTag || insideLinkText) {
				return match;
			}

			return '<a href="' + escEscapedTextAttrInline(match) + '"' + linkTargetAttrsInline(match) + ' style="color: #6366f1; text-decoration: underline;">' + match + '</a>';
		});

		// Convert line breaks and spacing into proper HTML line breaks
		result = result.replace(/\n\n+/g, '</p><p>').replace(/\n/g, '<br />');

		// Wrap in paragraph if not already
		if (!result.includes('<p>')) {
			result = '<p>' + result + '</p>';
		}

		return result;
	}

	const inlineSuggestedReplyI18n = i18n.suggestedReply;

	function inlineSuggestedReplyText(key, replacements = {}) {
		let value = inlineSuggestedReplyI18n[key] || '';
		Object.keys(replacements).forEach(token => {
			value = value.split('{' + token + '}').join(replacements[token]);
		});
		return value;
	}

	function normaliseSuggestedReply(value) {
		return String(value || '')
			.replace(/\*\*([^*]+)\*\*/g, '$1')
			.replace(/\*([^*]+)\*/g, '$1')
			.replace(/`([^`]+)`/g, '$1')
			.replace(/\s+/g, ' ')
			.trim();
	}

	// Suggested replies come from the server with the answer: short things the CUSTOMER might say
	// next, chosen by the assistant. They used to be guessed here from any bullet ending in a
	// question mark, which turned the assistant's own questions ("What is the model?") into
	// buttons that sent the question back as if the customer had asked it.
	function cleanSuggestedReplies(list) {
		const out = [];
		const seen = new Set();
		(Array.isArray(list) ? list : []).forEach(item => {
			const suggestion = normaliseSuggestedReply(item);
			if (suggestion.length === 0 || suggestion.length > 60 || /https?:\/\//i.test(suggestion)) return;
			const key = suggestion.toLowerCase();
			if (seen.has(key) || out.length >= 4) return;
			seen.add(key);
			out.push(suggestion);
		});
		return out;
	}

	function showSuggestedReplies(list) {
		const bots = DOM.messages ? DOM.messages.querySelectorAll('.ecomai-msg--bot:not(.ecomai-msg--form)') : [];
		if (!bots.length) return;
		// Only the latest answer offers replies.
		DOM.messages.querySelectorAll('.ecomai-msg__suggestions').forEach(old => old.remove());
		appendSuggestedReplies(bots[bots.length - 1], list);
	}

	function appendSuggestedReplies(msgDiv, list) {
		const suggestions = cleanSuggestedReplies(list);
		if (!suggestions.length || !msgDiv) return;

		msgDiv.classList.add('ecomai-msg--has-suggestions');

		const wrapper = document.createElement('div');
		wrapper.className = 'ecomai-msg__suggestions';

		suggestions.forEach(suggestion => {
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'ecomai-msg__suggestion';
			button.textContent = suggestion;
			button.dataset.suggestion = suggestion;
			button.setAttribute(
				'aria-label',
				inlineSuggestedReplyText('sendSuggestedReply', { reply: suggestion })
			);
			button.addEventListener('click', () => {
				if (awaitingReply) return;

				const reply = button.dataset.suggestion || button.textContent.trim();
				if (!reply) return;

				wrapper.querySelectorAll('.ecomai-msg__suggestion').forEach(otherButton => {
					otherButton.disabled = true;
				});

				addMessage(reply, 'user');
				DOM.input.value = '';
				DOM.input.style.height = '';
				sendMessage(reply);
			});
			wrapper.appendChild(button);
		});

		msgDiv.appendChild(wrapper);
	}

	// NOTE for this whole script: it is printed inside page content, and on
	// block themes WordPress runs its text filters over the page afterwards.
	// Those filters read a "less than" sign as the start of an HTML tag and
	// rewrite every ampersand up to the next "greater than" sign, which
	// breaks the script. Write comparisons with ">" (b > a), never with the
	// "less than" sign.

	// At most this many product cards under one reply (same as chat.js).
	const INLINE_PRODUCT_CARDS_MAX = 6;

	function inlineDayLabel(ts) {
		const now = new Date();
		const date = new Date(ts);
		const dayStart = d => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
		const days = Math.round((dayStart(now) - dayStart(date)) / 86400000);
		const locale = document.documentElement.lang || undefined;
		if (1 >= days) {
			try {
				const word = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' }).format(-Math.max(0, days), 'day');
				return word.charAt(0).toUpperCase() + word.slice(1);
			} catch (e) {
				return days === 1 ? 'Yesterday' : 'Today';
			}
		}
		return date.toLocaleDateString(locale, { month: 'short', day: 'numeric' });
	}

	// One divider per day: compared with the last divider in the transcript.
	function appendInlineDaySeparator(ts) {
		const label = inlineDayLabel(ts);
		const all = DOM.messages.querySelectorAll('.ecomai-time-sep');
		const last = all.length ? all[all.length - 1] : null;
		if (last && last.textContent === label) return;
		const sep = document.createElement('div');
		sep.className = 'ecomai-time-sep';
		sep.textContent = label;
		DOM.messages.appendChild(sep);
	}

	// Products to show under a reply: the server's list when there is one,
	// otherwise the known products whose exact name or link is in the text.
	function inlineProductsForReply(text, fromServer) {
		const usable = p => p && p.name && p.url;
		if (Array.isArray(fromServer)) {
			return fromServer.filter(usable).slice(0, INLINE_PRODUCT_CARDS_MAX);
		}
		const known = Array.isArray(config.productLinks) ? config.productLinks.filter(usable) : [];
		if (!known.length || !text) return [];
		let haystack = String(text).toLowerCase();
		const isWordChar = c => /[\p{L}\p{N}]/u.test(c);
		const found = [];
		known.slice().sort((a, b) => b.name.length - a.name.length).forEach(p => {
			const url = String(p.url).toLowerCase().replace(/\/$/, '');
			let at = url ? haystack.indexOf(url) : -1;
			const name = String(p.name).toLowerCase();
			let from = 0;
			while (true) {
				const i = haystack.indexOf(name, from);
				if (i === -1) break;
				const before = i > 0 ? haystack.charAt(i - 1) : ' ';
				const after = haystack.length > i + name.length ? haystack.charAt(i + name.length) : ' ';
				if (!isWordChar(before) && !isWordChar(after)) {
					at = at === -1 ? i : Math.min(at, i);
					haystack = haystack.slice(0, i) + ' '.repeat(name.length) + haystack.slice(i + name.length);
					break;
				}
				from = i + 1;
			}
			if (at !== -1) found.push({ at, product: p });
		});
		return found.sort((a, b) => a.at - b.at).slice(0, INLINE_PRODUCT_CARDS_MAX).map(f => f.product);
	}

	// Same markup as the floating widget (styles: chat.css, .ecomai-product-grid).
	function appendInlineProductCards(bubble, products) {
		const grid = document.createElement('div');
		grid.className = 'ecomai-product-grid';
		grid.setAttribute('data-count', String(products.length));
		products.forEach(p => {
			const card = document.createElement('a');
			card.href = p.url;
			card.className = 'ecomai-product-card';

			const thumb = document.createElement('span');
			thumb.className = 'ecomai-product-card__thumb';
			if (p.image_url) {
				const img = document.createElement('img');
				img.src = p.image_url;
				img.alt = '';
				img.loading = 'lazy';
				img.onerror = function () { thumb.classList.add('ecomai-product-card__thumb--empty'); img.remove(); };
				thumb.appendChild(img);
			} else {
				thumb.classList.add('ecomai-product-card__thumb--empty');
			}
			card.appendChild(thumb);

			const name = document.createElement('span');
			name.className = 'ecomai-product-card__name';
			name.textContent = p.name;
			card.appendChild(name);

			if (p.price) {
				const price = document.createElement('span');
				price.className = 'ecomai-product-card__price';
				const visible = document.createElement('span');
				visible.setAttribute('aria-hidden', 'true');
				if (p.regular_price) {
					const was = document.createElement('del');
					was.textContent = p.regular_price;
					visible.appendChild(was);
					visible.appendChild(document.createTextNode(' '));
				}
				const now = document.createElement('span');
				now.className = 'ecomai-product-card__price-now';
				now.textContent = p.price;
				visible.appendChild(now);
				const sr = document.createElement('span');
				sr.className = 'ecomai-sr-only';
				sr.textContent = p.price_label || p.price;
				price.appendChild(visible);
				price.appendChild(sr);
				card.appendChild(price);
			}
			grid.appendChild(card);
		});
		bubble.appendChild(grid);
	}

	function addMessage(text, sender, isForm = false, messageType = null, opts = {}) {

		// Prevent duplicate messages - check if bot is echoing user's "I need help with..." message
		if (sender === 'bot' && messages.length > 0 && !messageType && !opts.skipEchoCheck) {
			// Check the last 2 user messages
			for (let i = messages.length - 1; i >= Math.max(0, messages.length - 3); i--) {
				if (messages[i].sender === 'user' && messages[i].text === text) {
					// Bot is echoing a user message, skip it
					return;
				}
				// Also check if bot message starts with "I need help with" which indicates it's echoing
				if (text.startsWith('I need help with') && messages[i].sender === 'user' && messages[i].text === text) {
					return;
				}
			}
		}

		const msgDiv = document.createElement('div');
		let cls = sender === 'user' ? 'ecomai-msg--user' : 'ecomai-msg--bot';

		// Apply message type class if specified
		if (messageType === 'system') {
			cls = 'ecomai-msg--system';
		} else if (messageType === 'error') {
			cls = 'ecomai-msg--error';
		}

		const formCls = isForm ? ' ecomai-msg--form' : '';
		msgDiv.className = `ecomai-msg ${cls}${formCls}`;
		msgDiv.setAttribute('role', 'article');

		const bubble = document.createElement('div');
		bubble.className = 'ecomai-msg__bubble';
		bubble.dir = 'auto'; // Each message in its own direction (Arabic, Hebrew…).

		if (isForm) {
			bubble.innerHTML = text;
		} else {
			// For bot/system messages, format links as clickable (but not for error/system status)
			if ((sender === 'bot' || messageType === 'system') && !isForm) {
				bubble.innerHTML = formatLinksInText(text);
			} else {
				bubble.textContent = text;
			}
		}

		// Product cards: only the products this reply names (list sent by the
		// server), kept with the message so they come back with the history.
		const products = (sender === 'bot' && !isForm && !messageType) ? inlineProductsForReply(text, opts.products) : [];
		if (products.length) {
			appendInlineProductCards(bubble, products);
		}

		msgDiv.appendChild(bubble);
		if (sender === 'user' && DOM.messages) {
			// The customer has answered: the replies offered before no longer apply.
			DOM.messages.querySelectorAll('.ecomai-msg__suggestions').forEach(old => old.remove());
		}
		const ts = opts.ts || Date.now();
		if (!isForm) {
			appendInlineDaySeparator(ts);
		}
		DOM.messages.appendChild(msgDiv);

		// Auto-scroll to bottom and update scroll button
		setTimeout(() => {
			scrollToLatestMessage();
			updateScrollToLatestButton();
		}, 0);

		const entry = { text, sender, messageType, isForm: !!isForm, ts };
		if (products.length) {
			entry.products = products;
		}
		messages.push(entry);
		if (!opts.skipPersist) {
			persistInlineHistory();
		}
	}

	// Scroll to latest message
	function scrollToLatestMessage() {
		if (DOM.messages) {
			DOM.messages.scrollTop = DOM.messages.scrollHeight;
		}
	}

	// Check if user is at the bottom and update button visibility
	function updateScrollToLatestButton() {
		if (!DOM.messages || !DOM.scrollToLatest) return;

		// Written with ">" on purpose: see the note above inlineDayLabel().
		const isAtBottom = 50 > DOM.messages.scrollHeight - DOM.messages.clientHeight - DOM.messages.scrollTop;

		if (isAtBottom) {
			DOM.scrollToLatest.classList.remove('show');
		} else {
			DOM.scrollToLatest.classList.add('show');
		}
	}

	// Show typing indicator
	function showTyping() {
		DOM.typing.style.display = 'flex';
	}

	// Hide typing indicator
	function hideTyping() {
		DOM.typing.style.display = 'none';
	}

	function inlineI18n(key, fallback) {
		return (config.i18n && config.i18n[key]) ? config.i18n[key] : fallback;
	}

	// Send user typing status to server
	async function sendUserTypingStatus(isTyping) {
		if (!sessionId) return;

		try {
			const formData = new FormData();
			formData.append('action', 'ecomai_update_user_typing');
			formData.append('nonce', nonce);
			formData.append('session_id', sessionId);
			formData.append('is_typing', isTyping ? '1' : '0');

			await fetch(ajaxUrl, { method: 'POST', body: formData });
		} catch (err) {
			console.log('[ECOMAI Inline] Error sending typing status:', err.message);
		}
	}

	// Track user typing
	function markUserAsTyping() {
		if (!userIsTyping) {
			userIsTyping = true;
			console.log('[ECOMAI Inline] User started typing');
			sendUserTypingStatus(true);
		}

		// Reset the timeout
		if (userTypingTimeout) {
			clearTimeout(userTypingTimeout);
		}

		// Set new timeout to mark as not typing after 1.5 seconds of inactivity
		userTypingTimeout = setTimeout(() => {
			userIsTyping = false;
			console.log('[ECOMAI Inline] User stopped typing');
			sendUserTypingStatus(false);
		}, 1500);
	}

	// Send message to API
	async function sendMessage(text) {

		awaitingReply = true;
		DOM.send.disabled = true;
		DOM.input.disabled = true;
		showTyping();

		try {
			if (nonceIsOld()) {
				await refreshNonce();
			}
			// The session id comes from the site: wait for it when it has not arrived yet.
			if (!sessionId) {
				await requestSession();
			}
			const formData = new FormData();
			formData.append('action', 'ecomai_send_message');
			formData.append('nonce', nonce);
			formData.append('message', text);
			formData.append('session_id', sessionId);

			if (config.pageContext) {
				Object.keys(config.pageContext).forEach(key => {
					formData.append('context[' + key + ']', config.pageContext[key]);
				});
			}

			const response = await fetch(ajaxUrl, {
				method: 'POST',
				body: formData
			});

			let data = await response.json();
			// Refused as expired (a tab left open for a day): one more try with a fresh token.
			if (data && !data.success && data.data && data.data.nonce_expired && await refreshNonce()) {
				formData.set('nonce', nonce);
				try {
					data = await (await fetch(ajaxUrl, { method: 'POST', body: formData })).json();
				} catch (retryErr) { /* keep the first answer */ }
			}

			hideTyping();
			DOM.send.disabled = false;
			DOM.input.disabled = false;
			awaitingReply = false;

			// The conversation started under an id the server issued: keep it.
			if (data && data.success && data.data && data.data.session_id && !sessionId && ISSUED_SESSION.test(String(data.data.session_id))) {
				sessionId = String(data.data.session_id);
				storeSession(sessionId);
			}

			if (data.success) {
				// This message opened a closed conversation again (closed by the team, or because
				// the customer had gone away): the assistant answers from here.
				if (data.data?.reopened) {
					lastConversationStatus = 'active';
					statusCheckCount = 0;
				}
				if (data.data?.conversation_status) {
					const currentStatus = data.data.conversation_status;
					if (currentStatus === 'with_agent') {
						const agentName = data.data.agent_name || inlineAgentI18n.supportAgent;
						if (lastConversationStatus !== 'with_agent') {
							addMessage(inlineAgentText('connectedToAgentMessage', { agent_name: agentName }), 'bot', false, 'system');
						}
						lastConversationStatus = currentStatus;
						startPollingForMessages();
					}
				}

				// The message check returns the assistant's replies too: move its position to
				// this reply's time first, so the next check does not show the reply again.
				if (data.data?.server_timestamp) {
					lastAgentMessageTime = Math.max(
						lastAgentMessageTime || 0,
						parseInt(data.data.server_timestamp, 10) || 0
					);
				}

				// Only display bot message if reply is not empty
				if (data.data?.reply) {
					addMessage(data.data.reply, 'bot', false, null, { products: Array.isArray(data.data.products_in_reply) ? data.data.products_in_reply : null });
					console.log('[ECOMAI] Bot message from API:', data.data.reply.substring(0, 200));
					if (Array.isArray(data.data.suggested_replies) && data.data.suggested_replies.length && !data.data.needs_form) {
						showSuggestedReplies(data.data.suggested_replies);
					}
					// The customer has just said thanks or goodbye to the assistant: the one moment to ask how it went.
					if (data.data.ask_rating && !satisfactionShown) {
						showSatisfactionWidget();
					}
				}

				// Check if escalation was triggered (via needs_form flag with escalation message)
				if (data.data?.needs_form) {
					// Display escalation message if provided
					if (data.data?.escalation_message) {
						addMessage(data.data.escalation_message, 'bot');
						// Set last agent message time to prevent re-displaying this message during polling
						lastAgentMessageTime = Math.floor(Date.now() / 1000);
					}
					// Show escalation form
					setTimeout(() => {
						showEscalationFormAsMessage();
					}, 500);
				} else if (data.data?.escalated) {
					// Backward compatibility: handle old escalated flag
					setTimeout(() => {
						showEscalationFormAsMessage();
					}, 500);
				}
			} else {
				const errorMsg = data.data?.message || inlineI18n('error', 'Unable to process your request. Please try again.');
				addMessage(inlineI18n('errorPrefixed', 'Error: %s').replace('%s', errorMsg), 'bot');
				console.error('[ECOMAI] Message error:', data);
			}
		} catch (error) {
			console.error('[ECOMAI] Send message error:', error);
			hideTyping();
			DOM.send.disabled = false;
			DOM.input.disabled = false;
			awaitingReply = false;
			addMessage(inlineI18n('error', 'Sorry, there was a connection issue. Please try sending your message again.'), 'bot');
		}
	}

	const inlineEscalationI18n = i18n.escalation;

	const inlineAgentI18n = i18n.agent;

	const inlineRatingI18n = i18n.rating;

	function inlineEscalationText(key, replacements = {}) {
		let value = inlineEscalationI18n[key] || '';
		Object.keys(replacements).forEach(token => {
			value = value.split('{' + token + '}').join(replacements[token]);
		});
		return value;
	}

	function inlineAgentText(key, replacements = {}) {
		let value = inlineAgentI18n[key] || '';
		Object.keys(replacements).forEach(token => {
			value = value.split('{' + token + '}').join(replacements[token]);
		});
		return value;
	}

	// Check if message contains escalation trigger keywords.
	// Show the escalation handoff as a focused modal over the inline widget.
	function showEscalationFormAsMessage() {
		// If form was already submitted in this session, skip the form and go straight to connecting
		if (escalationFormSubmitted || hasExistingContact) {
			console.log('[ECOMAI] Escalation form already submitted, skipping form display');
			// markEscalatedOnBackend() shows "Connecting to an agent…" once the request is recorded
			// (it was shown twice).
			setTimeout(() => {
				markEscalatedOnBackend();
			}, 500);
			return;
		}

		const existingModal = document.getElementById('ecomai-escalation-inline-modal');
		if (existingModal) {
			const firstField = existingModal.querySelector('#ecomai-escalation-inline-name');
			if (firstField) firstField.focus();
			return;
		}

		const botName = config.botName || inlineEscalationI18n.assistantFallback;
		const modalTitle = inlineEscalationI18n.title;
		const modalCopy = inlineEscalationText('copy', { bot_name: botName });
		const modalCopyHtml = escHtml(modalCopy);
		const eyebrowHtml = escHtml(inlineEscalationI18n.humanSupport);
		const cancelHtml = escHtml(inlineEscalationI18n.cancel);
		const submitHtml = escHtml(inlineEscalationI18n.connectToAgent);
		// What they need and the order concerned, asked before the handoff, so the agent does not
		// have to open with "what is your request?".
		const needFieldsHtml = `
						<div class="ecomai-form-group">
							<label class="ecomai-form-label" for="ecomai-escalation-inline-need">${escHtml(inlineEscalationI18n.needLabel)} <span style="color: #ef4444;">*</span></label>
							<textarea id="ecomai-escalation-inline-need" class="ecomai-form-input ecomai-form-textarea" rows="3" maxlength="600" placeholder="${escHtml(inlineEscalationI18n.needPlaceholder)}"></textarea>
						</div>` + (config.orderAgentEnabled ? `
						<div class="ecomai-form-group">
							<label class="ecomai-form-label" for="ecomai-escalation-inline-order">${escHtml(inlineEscalationI18n.orderLabel)}</label>
							<input type="text" id="ecomai-escalation-inline-order" class="ecomai-form-input" maxlength="40" autocomplete="off" />
						</div>` : '');
		const formHTML = `
			<div id="ecomai-escalation-inline-modal" class="ecomai-escalation-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="ecomai-escalation-inline-title">
				<div class="ecomai-escalation-modal">
					<button type="button" class="ecomai-escalation-modal__close" id="ecomai-escalation-inline-close" aria-label="${escHtml(inlineEscalationI18n.close)}">×</button>
					<p class="ecomai-escalation-modal__eyebrow">${eyebrowHtml}</p>
					<h3 class="ecomai-escalation-modal__title" id="ecomai-escalation-inline-title">${escHtml(modalTitle)}</h3>
					<p class="ecomai-escalation-modal__copy">${modalCopyHtml}</p>
					<div id="ecomai-escalation-inline-error" class="ecomai-form-error" style="display: none;"></div>
					<form id="ecomai-escalation-inline-form" class="ecomai-contact-form">
						<div class="ecomai-form-group">
							<label class="ecomai-form-label" for="ecomai-escalation-inline-name">${escHtml(inlineEscalationI18n.name)} <span style="color: #ef4444;">*</span></label>
							<input type="text" id="ecomai-escalation-inline-name" class="ecomai-form-input" required placeholder="${escHtml(inlineEscalationI18n.namePlaceholder)}" autocomplete="name" />
						</div>
						<div class="ecomai-form-group">
							<label class="ecomai-form-label" for="ecomai-escalation-inline-email">${escHtml(inlineEscalationI18n.email)} <span style="color: #ef4444;">*</span></label>
							<input type="email" id="ecomai-escalation-inline-email" class="ecomai-form-input" required placeholder="${escHtml(inlineEscalationI18n.emailPlaceholder)}" autocomplete="email" />
						</div>
						${needFieldsHtml}
						<div class="ecomai-form-group ecomai-form-group--gdpr" style="display: flex; align-items: flex-start; gap: 10px; margin-top: 4px;">
							<input type="checkbox" id="ecomai-escalation-inline-gdpr" required aria-required="true" style="margin-top: 3px; flex-shrink: 0; accent-color: var(--ecomai-primary, #6366f1); width: 16px; height: 16px; cursor: pointer;" />
							<label for="ecomai-escalation-inline-gdpr" style="font-size: 12px; color: #6b7280; line-height: 1.4; cursor: pointer;">${escHtml(inlineEscalationI18n.consent)} <span style="color: #ef4444;">*</span></label>
						</div>
						<div class="ecomai-form-buttons">
							<button type="button" class="ecomai-form-btn ecomai-form-btn-secondary" id="ecomai-escalation-inline-cancel">${cancelHtml}</button>
							<button type="submit" class="ecomai-form-btn ecomai-form-btn-primary" id="ecomai-escalation-inline-submit">${submitHtml}</button>
						</div>
					</form>
				</div>
			</div>
		`;

		DOM.chatbot.insertAdjacentHTML('beforeend', formHTML);

		// Add event listeners
		setTimeout(() => {
			const form = document.getElementById('ecomai-escalation-inline-form');
			const submitBtn = document.getElementById('ecomai-escalation-inline-submit');
			const cancelBtn = document.getElementById('ecomai-escalation-inline-cancel');
			const closeBtn = document.getElementById('ecomai-escalation-inline-close');
			const modal = document.getElementById('ecomai-escalation-inline-modal');
			const nameInput = document.getElementById('ecomai-escalation-inline-name');
			const emailInput = document.getElementById('ecomai-escalation-inline-email');
			const gdprCheck = document.getElementById('ecomai-escalation-inline-gdpr');
			const errorDiv = document.getElementById('ecomai-escalation-inline-error');

			if (!form) return;

			// Pre-fill email if logged in
			if (inlineCapturedEmail || config.userEmail) {
				emailInput.value = inlineCapturedEmail || config.userEmail;
			}

			form.addEventListener('submit', (e) => {
				e.preventDefault();
				submitEscalationFormInline(nameInput, emailInput, gdprCheck, errorDiv, submitBtn);
			});

			const closeEscalationModal = () => {
				const activeModal = document.getElementById('ecomai-escalation-inline-modal');
				if (activeModal) activeModal.remove();
				addMessage(inlineEscalationText('cancelled', { bot_name: botName }), 'bot', false, 'system');
			};

			cancelBtn.addEventListener('click', closeEscalationModal);
			closeBtn.addEventListener('click', closeEscalationModal);
			modal.addEventListener('click', (e) => {
				if (e.target === modal) closeEscalationModal();
			});
			nameInput.focus();
		}, 100);
	}

	// Polling variables for agent messages
	let messagePollingInterval = null;
	let lastConversationStatus = null;
	let statusCheckCount = 0;
	let lastAgentMessageTime = 0;
	// The server's `cursor` after the last check: the newest second and how many
	// messages carry it, so a second message in the same second is not skipped. Only used while
	// lastAgentMessageTime is still the cursor's own (other code sets it after a send).
	let cursorTs = 0;
	let cursorSeen = 0;
	let satisfactionShown = false;
	let escalationFormSubmitted = false;
	let hasExistingContact = false;
	let userIsTyping = false;
	let userTypingTimeout = null;
	let agentTypingShown = false;

	// Where the message check stands, kept with the conversation so a reload (or a return
	// to the page) carries on from there: what the team wrote while the page was closed is shown
	// once, and nothing already shown comes back.
	function inlineCursorKey() {
		return inlineStoragePrefix + '_cursor_' + sessionId;
	}

	function saveInlineCursor() {
		if (!sessionId) return;
		try {
			localStorage.setItem(inlineCursorKey(), JSON.stringify({
				last: lastAgentMessageTime || 0,
				ts: cursorTs || 0,
				seen: cursorSeen || 0
			}));
		} catch (e) { /* storage disabled, or called before the check's state exists */ }
	}

	function loadInlineCursor() {
		try {
			const saved = JSON.parse(localStorage.getItem(inlineCursorKey()) || 'null');
			if (saved && Number(saved.last) > 0) {
				return { last: Number(saved.last) || 0, ts: Number(saved.ts) || 0, seen: Number(saved.seen) || 0 };
			}
		} catch (e) {}
		return null;
	}

	// On load, like the floating chat's fetchConversationStatus(): ask the server where a
	// conversation restored from the history stands. During a hand-over (waiting for a person, or a
	// person answering), the messages written while the page was closed are shown, the hand-over
	// state comes back and the message check starts again.
	async function resumeInlineConversation() {
		if (!sessionId || messages.length === 0) return;
		const saved = loadInlineCursor();
		if (saved) {
			lastAgentMessageTime = saved.last;
			cursorTs = saved.ts;
			cursorSeen = saved.seen;
		} else {
			// No saved position (history kept by an older version): the newest message shown.
			const newest = messages.reduce((max, m) => Math.max(max, Number(m && m.ts) || 0), 0);
			lastAgentMessageTime = newest ? Math.floor(newest / 1000) : Math.floor(Date.now() / 1000);
		}
		const lastBefore = lastAgentMessageTime || 0;
		const sentSeen = (cursorTs > 0 && cursorTs === lastBefore) ? cursorSeen : -1;
		let data = null;
		try {
			const formData = new FormData();
			formData.append('action', 'ecomai_get_agent_messages');
			formData.append('nonce', nonce);
			formData.append('session_id', sessionId);
			formData.append('last_timestamp', lastBefore);
			if (sentSeen >= 0) {
				formData.append('seen_at_last', sentSeen);
			}
			data = await (await fetch(ajaxUrl, { method: 'POST', body: formData })).json();
		} catch (e) {
			return;
		}
		if (!data || !data.success || !data.data) return;
		const d = data.data;
		if (Array.isArray(d.messages)) {
			d.messages.forEach(msg => {
				if (msg.timestamp && (msg.timestamp > lastBefore || (sentSeen >= 0 && msg.timestamp === lastBefore))) {
					addMessage(msg.content, 'bot');
				}
			});
		}
		if (d.cursor && d.cursor.ts > 0) {
			lastAgentMessageTime = d.cursor.ts;
			cursorTs = d.cursor.ts;
			cursorSeen = d.cursor.seen || 0;
		}
		saveInlineCursor();
		const status = d.conversation_status || '';
		if (!status) return;
		// Known from here: the status changes the message check reports next are real changes.
		lastConversationStatus = status;
		console.log('[ECOMAI Inline] Resumed conversation, status=' + status);
		if (status === 'escalated' || status === 'with_agent') {
			// The customer's request already reached the team: no form again.
			escalationFormSubmitted = true;
			if (status === 'escalated') {
				renderInlineCancelEscalationButton();
			}
			startPollingForMessages();
		} else if (status === 'blocked') {
			DOM.input.disabled = true;
			DOM.send.disabled = true;
		}
	}

	// Poll for agent messages
	async function pollForAgentMessages() {
		try {
			const formData = new FormData();
			formData.append('action', 'ecomai_get_agent_messages');
			formData.append('nonce', nonce);
			formData.append('session_id', sessionId);
			formData.append('last_timestamp', lastAgentMessageTime || 0);
			const lastBefore = lastAgentMessageTime || 0;
			const sentSeen = (cursorTs > 0 && cursorTs === lastBefore) ? cursorSeen : -1;
			if (sentSeen >= 0) {
				formData.append('seen_at_last', sentSeen);
			}

			const response = await fetch(ajaxUrl, {
				method: 'POST',
				body: formData
			});

			const data = await response.json();

			if (data.success) {
				// Handle agent typing indicator
				if (data.data?.agent_typing) {
					if (!agentTypingShown) {
						showTyping();
						agentTypingShown = true;
						console.log('[ECOMAI Inline] Agent is typing');
					}
				} else {
					if (agentTypingShown) {
						hideTyping();
						agentTypingShown = false;
						console.log('[ECOMAI Inline] Agent stopped typing');
					}
				}

				// Handle agent messages
				if (data.data?.messages && Array.isArray(data.data.messages) && data.data.messages.length > 0) {
					data.data.messages.forEach(msg => {
						// Compared with the time before this answer: several new messages can share one second.
						if (msg.timestamp && (msg.timestamp > lastBefore || (sentSeen >= 0 && msg.timestamp === lastBefore))) {
							// Hide agent typing when message arrives
							if (agentTypingShown) {
								hideTyping();
								agentTypingShown = false;
							}
							addMessage(msg.content, 'bot');
							lastAgentMessageTime = msg.timestamp;
						}
					});
					statusCheckCount = 0;
				}
				if (data.data?.cursor && data.data.cursor.ts > 0) {
					lastAgentMessageTime = data.data.cursor.ts;
					cursorTs = data.data.cursor.ts;
					cursorSeen = data.data.cursor.seen || 0;
				}
				saveInlineCursor();

				// Check conversation status
				if (data.data?.conversation_status) {
					const currentStatus = data.data.conversation_status;
					console.log('[ECOMAI] Status:', lastConversationStatus, '->', currentStatus);

					// Show agent connected status when transitioning to with_agent
					if (lastConversationStatus !== 'with_agent' && currentStatus === 'with_agent') {
						console.log('[ECOMAI] Agent has taken over');
						// Name the agent in the connection message; the generic text when the
						// answer carries no name.
						var connectedAgentName = data.data && data.data.agent_name ? data.data.agent_name : '';
						var connectedMsg = connectedAgentName
							? '✅ ' + inlineAgentText('connectedToAgent', { agent_name: connectedAgentName })
							: '✅ ' + inlineAgentI18n.agentConnected;
						addMessage(connectedMsg, 'bot', false, 'system');
						// Once a person has picked up, the customer can no longer cancel the request.
						removeInlineCancelEscalationButton();
					}

					// Increment counter if we're in a resolved state
					if (currentStatus === 'closed' || currentStatus === 'active') {
						statusCheckCount++;
					} else {
						statusCheckCount = 0;
					}

					// When conversation transitions back to bot (active status from agent)
					if (currentStatus === 'active' && lastConversationStatus === 'with_agent') {
						console.log('[ECOMAI] Agent handed over to bot - conversation is active again');
						// Re-enable input for user to continue chatting with bot
						DOM.input.disabled = false;
						DOM.send.disabled = false;
						awaitingReply = false;
						// Show satisfaction widget
						if (!satisfactionShown) {
							showSatisfactionWidget();
						}
					}

					// Show satisfaction widget when conversation is closed
					if (!satisfactionShown && statusCheckCount === 1 && currentStatus === 'closed') {
						console.log('[ECOMAI] Agent closed conversation - showing satisfaction widget');
						showSatisfactionWidget();
					}
					// Closed: the closing note came with this check, nothing more will. A message
					// from the customer opens the conversation again and the assistant answers it;
					// a check still running could show that answer a second time.
					if (currentStatus === 'closed') {
						stopPollingForMessages();
					}

					lastConversationStatus = currentStatus;
				}
			}
		} catch (error) {
			console.error('[ECOMAI] Error polling for agent messages:', error);
		}
	}

	function startPollingForMessages() {
		// Clear any existing interval first
		if (messagePollingInterval) {
			clearInterval(messagePollingInterval);
			messagePollingInterval = null;
		}
		// Start from now when no position is known: otherwise the first check would return
		// the whole conversation and show the replies already on screen a second time.
		if (!lastAgentMessageTime) {
			lastAgentMessageTime = Math.floor(Date.now() / 1000);
		}
		// Start fresh polling
		messagePollingInterval = setInterval(pollForAgentMessages, 2000);
		// Trigger immediate poll
		pollForAgentMessages();
		console.log('[ECOMAI] Started polling for agent messages, baseline=' + lastAgentMessageTime);
	}

	function stopPollingForMessages() {
		if (messagePollingInterval) {
			clearInterval(messagePollingInterval);
			messagePollingInterval = null;
			console.log('[ECOMAI] Stopped polling for agent messages');
		}
	}

	// Show satisfaction/rating widget
	function showSatisfactionWidget() {
		if (satisfactionShown) return;
		satisfactionShown = true;

		const ratingMsg = document.createElement('div');
		ratingMsg.className = 'ecomai-msg ecomai-msg--bot';
		ratingMsg.innerHTML = `
			<div style="padding: 16px; background: #f9fafb; border-radius: 8px; margin: 16px;">
				<p style="margin: 0 0 12px 0; font-weight: 600; color: #1f2937;">${escHtml(inlineRatingI18n.prompt)}</p>
				<div style="display: flex; gap: 6px; flex-wrap: wrap;">
					<button class="ecomai-rating-btn" data-rating="1" style="flex: 1; min-width: 60px; padding: 8px 6px; background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 6px; cursor: pointer; font-size: 11px; line-height: 1.2;">${escHtml(inlineRatingI18n.poor)}</button>
					<button class="ecomai-rating-btn" data-rating="2" style="flex: 1; min-width: 60px; padding: 8px 6px; background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 6px; cursor: pointer; font-size: 11px; line-height: 1.2;">${escHtml(inlineRatingI18n.fair)}</button>
					<button class="ecomai-rating-btn" data-rating="3" style="flex: 1; min-width: 60px; padding: 8px 6px; background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 6px; cursor: pointer; font-size: 11px; line-height: 1.2;">${escHtml(inlineRatingI18n.good)}</button>
					<button class="ecomai-rating-btn" data-rating="4" style="flex: 1; min-width: 60px; padding: 8px 6px; background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 6px; cursor: pointer; font-size: 11px; line-height: 1.2;">${escHtml(inlineRatingI18n.great)}</button>
					<button class="ecomai-rating-btn" data-rating="5" style="flex: 1; min-width: 60px; padding: 8px 6px; background: #f3f4f6; border: 1px solid #d1d5db; border-radius: 6px; cursor: pointer; font-size: 11px; line-height: 1.2;">${escHtml(inlineRatingI18n.excellent)}</button>
				</div>
			</div>
		`;
		DOM.messages.appendChild(ratingMsg);

		document.querySelectorAll('.ecomai-rating-btn').forEach(btn => {
			btn.addEventListener('click', (e) => {
				const rating = e.target.getAttribute('data-rating');
				submitRating(rating);
				e.target.disabled = true;
				document.querySelectorAll('.ecomai-rating-btn').forEach(b => b.disabled = true);
			});
		});

		DOM.messages.scrollTop = DOM.messages.scrollHeight;
	}

	function submitRating(rating) {
		const formData = new FormData();
		formData.append('action', 'ecomai_submit_satisfaction_rating');
		formData.append('nonce', nonce);
		formData.append('session_id', sessionId);
		formData.append('rating', rating);

		fetch(ajaxUrl, { method: 'POST', body: formData })
			.then(r => r.json())
			.then(data => {
				console.log('[ECOMAI] Rating submitted:', data);
				if (data.success) {
					// Show success message
					const successMsg = document.createElement('div');
					successMsg.style.cssText = 'padding: 12px; background: #d1fae5; color: #065f46; border-radius: 6px; text-align: center; font-size: 13px; margin-top: 8px;';
					successMsg.textContent = inlineRatingI18n.thankYou;
					const ratingContainer = document.querySelector('[data-rating]')?.closest('.ecomai-msg');
					if (ratingContainer) {
						ratingContainer.appendChild(successMsg);
						// Remove rating buttons after success
						document.querySelectorAll('.ecomai-rating-btn').forEach(btn => btn.remove());
					}
				}
			})
			.catch(err => console.error('[ECOMAI] Error submitting rating:', err));
	}

	// Mark conversation as escalated on backend
	async function markEscalatedOnBackend() {
		try {
			const formData = new FormData();
			formData.append('action', 'ecomai_mark_escalated');
			formData.append('nonce', nonce);
			formData.append('session_id', sessionId);

			const response = await fetch(ajaxUrl, {
				method: 'POST',
				body: formData
			});

			const data = await response.json();
			if (data.success) {
				console.log('[ECOMAI] Conversation marked as escalated');
				// A new hand-over: the customer may rate it when it ends, as in the floating chat.
				satisfactionShown = false;
				// Show the connecting note and the cancel button, so a customer who asked for a
				// person by mistake can go back to the assistant.
				addMessage(inlineEscalationI18n.connectingAgent, 'bot', false, 'system');
				renderInlineCancelEscalationButton();
				// Start polling for agent messages
				startPollingForMessages();
			} else {
				console.error('[ECOMAI] Failed to mark as escalated:', data);
			}
		} catch (error) {
			console.error('[ECOMAI] Error marking escalation:', error);
		}
	}

	// Button to cancel a request for a person. Posts to ecomai_cancel_escalation, which
	// returns the conversation to the assistant. On success: removes the button and the
	// "Connecting to agent..." note, stops the message check and shows a confirmation.
	// The button also goes away as soon as a person picks up (see the message check).
	function renderInlineCancelEscalationButton() {
		// Idempotency: don't render twice if for any reason this fires again.
		if ( document.getElementById('ecomai-cancel-escalation-inline') ) return;

		const wrap = document.createElement('div');
		wrap.id = 'ecomai-cancel-escalation-inline-wrap';
		wrap.style.cssText = 'display: flex; justify-content: center; margin: 8px 0 16px 0;';

		const btn = document.createElement('button');
		btn.id = 'ecomai-cancel-escalation-inline';
		btn.type = 'button';
		btn.textContent = inlineEscalationI18n.cancelReturnToAi;
		btn.style.cssText = 'background: var(--ecomai-primary, #6366f1); color: #fff; border: none; padding: 8px 18px; border-radius: 999px; font-size: 13px; font-weight: 600; cursor: pointer; box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15); transition: opacity 0.2s;';
		btn.addEventListener('mouseenter', function() { btn.style.opacity = '0.9'; });
		btn.addEventListener('mouseleave', function() { btn.style.opacity = '1'; });

		btn.addEventListener('click', async function() {
			btn.disabled = true;
			btn.textContent = inlineEscalationI18n.cancelling;

			try {
				const body = new FormData();
				body.append('action', 'ecomai_cancel_escalation');
				body.append('nonce', nonce);
				body.append('session_id', sessionId);

				const res = await fetch(ajaxUrl, { method: 'POST', body: body }).then(function(r){ return r.json(); });

				if (res.success) {
					// Stop polling — we're back on the AI; the polling loop
					// would otherwise pick up the AI's next reply (saved as
					// role='assistant') and re-render it as an "agent message".
					stopPollingForMessages();

					// Remove the cancel button + the "Connecting to agent..."
					// bubble so the transcript is clean.
					removeInlineCancelEscalationButton();
					try {
						const msgs = DOM.messages.querySelectorAll('.ecomai-msg--system');
						const last = msgs[ msgs.length - 1 ];
						if ( last && last.textContent && ( last.textContent.indexOf(inlineEscalationI18n.connectingAgent) !== -1 || last.textContent.indexOf('Connecting to agent') !== -1 ) ) {
							last.remove();
						}
					} catch (e) { /* best-effort cleanup */ }

					// Reset escalation state so the customer can re-trigger if needed.
					escalationFormSubmitted = false;

					addMessage(inlineEscalationI18n.escalationCancelled, 'bot', false, 'system');
				} else {
					btn.disabled = false;
					btn.textContent = inlineEscalationI18n.cancelReturnToAi;
					addMessage(inlineEscalationI18n.cancelFailed, 'bot', false, 'system');
				}
			} catch (e) {
				console.warn('[ECOMAI Inline] Cancel escalation error:', e);
				btn.disabled = false;
				btn.textContent = inlineEscalationI18n.cancelReturnToAi;
			}
		});

		wrap.appendChild(btn);
		DOM.messages.appendChild(wrap);

		try { DOM.messages.scrollTop = DOM.messages.scrollHeight; } catch (e) {}
	}

	function removeInlineCancelEscalationButton() {
		const wrap = document.getElementById('ecomai-cancel-escalation-inline-wrap');
		if ( wrap ) wrap.remove();
	}

	// Submit the contact form (name, e-mail, need, consent).
	async function submitEscalationFormInline(nameInput, emailInput, gdprCheck, errorDiv, submitBtn) {
		const name = nameInput.value.trim();
		const email = emailInput.value.trim();
		const consented = gdprCheck && gdprCheck.checked;

		// Clear previous errors
		errorDiv.style.display = 'none';
		errorDiv.textContent = '';

		// Validate
		if (!name || name.length < 2) {
			errorDiv.textContent = inlineEscalationI18n.validName;
			errorDiv.style.display = 'block';
			return;
		}

		if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
			errorDiv.textContent = inlineEscalationI18n.validEmail;
			errorDiv.style.display = 'block';
			return;
		}

		const needInput = document.getElementById('ecomai-escalation-inline-need');
		const orderInput = document.getElementById('ecomai-escalation-inline-order');
		const need = needInput ? needInput.value.trim() : '';
		const orderRef = orderInput ? orderInput.value.trim() : '';
		// No double ampersand here: block themes run wptexturize over the page and mangle it in this spot.
		const needTooShort = needInput ? 3 > need.length : false;
		if (needTooShort) {
			errorDiv.textContent = inlineEscalationI18n.needRequired;
			errorDiv.style.display = 'block';
			needInput.focus();
			return;
		}

		if (!consented) {
			errorDiv.textContent = inlineEscalationI18n.confirmConsent;
			errorDiv.style.display = 'block';
			return;
		}

		const cancelBtn = document.getElementById('ecomai-escalation-inline-cancel');
		submitBtn.disabled = true;
		submitBtn.textContent = inlineEscalationI18n.connecting;
		if (cancelBtn) {
			cancelBtn.disabled = true;
		}

		try {
			const formData = new FormData();
			formData.append('action', 'ecomai_submit_contact_form');
			formData.append('nonce', nonce);
			formData.append('session_id', sessionId);
			formData.append('name', name);
			formData.append('email', email);
			if (need) formData.append('need', need);
			if (orderRef) formData.append('order_ref', orderRef);

			const response = await fetch(ajaxUrl, {
				method: 'POST',
				body: formData
			});

			const data = await response.json();

			if (data.success) {
				inlineCapturedEmail = email;

				const modal = document.getElementById('ecomai-escalation-inline-modal');
				if (modal) {
					modal.remove();
				}

				// Mark form as submitted so we don't ask again
				escalationFormSubmitted = true;
				hasExistingContact = true;

				addMessage(inlineEscalationText('connectingThanks', { name }), 'bot');

				// Mark conversation as escalated on backend after short delay
				setTimeout(() => {
					markEscalatedOnBackend();
				}, 1000);
			} else {
				errorDiv.textContent = data.data?.message || inlineEscalationI18n.errorSubmitting;
				errorDiv.style.display = 'block';
			}
		} catch (error) {
			console.error('[ECOMAI] Escalation form error:', error);
			errorDiv.textContent = inlineEscalationI18n.errorSubmitting;
			errorDiv.style.display = 'block';
		} finally {
			if (document.body.contains(submitBtn)) {
				submitBtn.disabled = false;
				submitBtn.textContent = inlineEscalationI18n.connectToAgent;
			}
			if (cancelBtn && document.body.contains(cancelBtn)) {
				cancelBtn.disabled = false;
			}
		}
	}

	// Event listeners
	DOM.send.addEventListener('click', () => {
		const text = DOM.input.value.trim();
		if (text && !awaitingReply) {
			addMessage(text, 'user');
			DOM.input.value = '';
			DOM.input.style.height = '';
			sendMessage(text);
		}
	});

	DOM.input.addEventListener('keypress', (e) => {
		if (e.key === 'Enter' && !e.shiftKey && !awaitingReply) {
			e.preventDefault();
			DOM.send.click();
		}
	});

	// Auto-resize textarea and track user typing
	DOM.input.addEventListener('input', () => {
		DOM.input.style.height = 'auto';
		DOM.input.style.height = Math.min(DOM.input.scrollHeight, 100) + 'px';
		// Track user typing
		if (DOM.input.value.trim() !== '') {
			markUserAsTyping();
		}
	});

	// Scroll to Latest button event listeners
	DOM.messages.addEventListener('scroll', () => {
		updateScrollToLatestButton();
	});

	if (DOM.scrollToLatest) {
		DOM.scrollToLatest.addEventListener('click', () => {
			scrollToLatestMessage();
			updateScrollToLatestButton();
		});
	}

	// ============================================================
	// Lifecycle (pagehide, visibility, presence, idle).
	//
	// Leaving the page or hiding the tab marks the conversation idle (never closed);
	// the server closes an idle conversation whose presence signal stays silent. The
	// session id stays in localStorage, so a later visit resumes the conversation.
	// ============================================================

	let presenceHeartbeatInterval = null;

	function inlineSendPresence( presence ) {
		if ( ! sessionId ) return;
		const params = new URLSearchParams();
		params.append( 'action',     'ecomai_update_presence' );
		params.append( 'nonce',      nonce );
		params.append( 'session_id', sessionId );
		params.append( 'presence',   presence );

		// Use sendBeacon for reliable delivery on page-close / tab-switch.
		// sendBeacon is fire-and-forget but survives page unload.
		if ( ( presence === 'offline' || presence === 'idle' ) && navigator.sendBeacon ) {
			navigator.sendBeacon(
				ajaxUrl,
				new Blob( [ params.toString() ], { type: 'application/x-www-form-urlencoded' } )
			);
		} else {
			fetch( ajaxUrl, {
				method: 'POST',
				body: params,
				keepalive: true
			} ).catch( function() {} );
		}
	}

	function inlineMarkConversationIdle() {
		if ( ! sessionId || messages.length === 0 ) return;
		// Closed and blocked are final: marking them idle would reopen them.
		if ( lastConversationStatus === 'closed' || lastConversationStatus === 'blocked' ) return;

		inlineSendPresence( 'idle' );

		const body = new URLSearchParams();
		body.append( 'action',     'ecomai_mark_idle' );
		body.append( 'nonce',      nonce );
		body.append( 'session_id', sessionId );

		if ( navigator.sendBeacon ) {
			navigator.sendBeacon(
				ajaxUrl,
				new Blob( [ body.toString() ], { type: 'application/x-www-form-urlencoded' } )
			);
		} else {
			fetch( ajaxUrl, {
				method: 'POST',
				body: body,
				keepalive: true
			} ).catch( function() {} );
		}
	}

	function inlineReactivateConversation() {
		if ( ! sessionId ) return;
		if ( lastConversationStatus === 'blocked' ) return;

		inlineSendPresence( 'online' );

		const body = new FormData();
		body.append( 'action',     'ecomai_reactivate_conversation' );
		body.append( 'nonce',      nonce );
		body.append( 'session_id', sessionId );

		fetch( ajaxUrl, { method: 'POST', body: body } )
			.then( function( r ) { return r.json(); } )
			.then( function( data ) {
				if ( data.success && data.data && data.data.status ) {
					console.log( '[ECOMAI Inline] Reactivation: was=' + lastConversationStatus + ', now=' + data.data.status );
					// While a person is involved the message check owns the status (it shows the
					// closing note or the hand-back when the status changes).
					if ( lastConversationStatus === 'with_agent' || lastConversationStatus === 'escalated' ) {
						return;
					}
					lastConversationStatus = data.data.status;
				}
			} )
			.catch( function() {} );
	}

	function inlineHandlePageUnload() {
		// pagehide / beforeunload fire on every navigation (same-site links included):
		// never close the conversation here, only mark it idle.
		if ( ! sessionId || messages.length === 0 ) return;
		if ( lastConversationStatus === 'closed' || lastConversationStatus === 'blocked' ) return;
		inlineSendPresence( 'offline' );
		inlineMarkConversationIdle();
	}

	function initInlineLifecycle() {
		// First "online" presence signal: the admin screen tells active from idle by it.
		inlineSendPresence( 'online' );

		// Presence signal every 15 seconds while the page is visible (same as the floating chat).
		if ( presenceHeartbeatInterval ) clearInterval( presenceHeartbeatInterval );
		presenceHeartbeatInterval = setInterval( function() {
			if ( document.visibilityState === 'visible' && sessionId && messages.length > 0 ) {
				inlineSendPresence( 'online' );
			}
		}, 15000 );

		// Tab-close / browser-close / same-site navigation — fire idle.
		window.addEventListener( 'pagehide',     function() { inlineHandlePageUnload(); } );
		window.addEventListener( 'beforeunload', function() { inlineHandlePageUnload(); } );

		// Tab background / foreground transitions.
		document.addEventListener( 'visibilitychange', function() {
			if ( document.visibilityState === 'hidden' ) {
				inlineMarkConversationIdle();
			} else if ( document.visibilityState === 'visible' && sessionId && messages.length > 0 ) {
				inlineReactivateConversation();
			}
		} );
	}

	// Helper to escape HTML
	function escHtml(str) {
		const div = document.createElement('div');
		div.textContent = str;
		return div.innerHTML;
	}

	// Initialize - check if already initialized to prevent duplicate initialization
	if (DOM.chatbot.getAttribute('data-initialized') === 'true') {
		console.log('[ECOMAI] Chat already initialized, skipping duplicate initialization');
		return;
	}

	// Mark as initialized
	DOM.chatbot.setAttribute('data-initialized', 'true');

	sessionId = getOrCreateSession();

	// Presence and idle signals, as in the floating chat.
	initInlineLifecycle();
	const restoredHistory = restoreInlineHistory();
	// A conversation restored from the history may be in a hand-over: carry on from where it was
	// (the saved position is read now, before anything else can write over it).
	resumeInlineConversation();

	// Welcome message as a header above the messages.
	if (config.welcomeMessage && !restoredHistory && !document.getElementById('ecomai-welcome-header')) {
		const welcomeHeader = document.createElement('div');
		welcomeHeader.id = 'ecomai-welcome-header';
		welcomeHeader.innerHTML = `<h3>${escHtml(config.welcomeMessage)}</h3>`;
		DOM.messages.insertBefore(welcomeHeader, DOM.messages.firstChild);
	}

})();

// Fallback initialization - ensure widget displays even if main IIFE fails
setTimeout(function() {
	var chatbot = document.getElementById('ecomai-chatbot-inline');
	if (!chatbot || chatbot.getAttribute('data-initialized') === 'true') {
		return; // Already initialized
	}

	var messagesContainer = document.getElementById('ecomai-messages-inline');

	// Mark as initialized
	chatbot.setAttribute('data-initialized', 'true');

	// config: the one this chat was started with.

	if (config) {
		// Add welcome message
		if (config.welcomeMessage && !document.getElementById('ecomai-welcome-header')) {
			var welcomeHeader = document.createElement('div');
			welcomeHeader.id = 'ecomai-welcome-header';
			var h3 = document.createElement('h3');
			h3.textContent = config.welcomeMessage;
			welcomeHeader.appendChild(h3);
			messagesContainer.insertBefore(welcomeHeader, messagesContainer.firstChild);
		}
	}
}, 50);
};
