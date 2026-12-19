=== NeoAdaptive AI Support for WooCommerce ===
Contributors: ecommerceaiassistant
Tags: chatbot, ai, woocommerce, live chat, customer support
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.10.22
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI chat assistant for WordPress and WooCommerce: answers from your own knowledge base, knows your products, looks up orders, hands over to a human.

== Description ==

**NeoAdaptive AI Support for WooCommerce** adds a chat widget to your site. Visitors ask questions in their own words; the assistant answers from the knowledge you give it and, on a WooCommerce shop, from your catalogue and the customer's own orders. When it cannot help, it passes the conversation to a person on your team.

You bring your own API key from OpenAI, Google Gemini or DeepSeek and choose the model. Nothing is billed by this plugin, and there is no limit on the number of conversations or knowledge entries. You can set a monthly AI budget: you are e-mailed at 80%, and when it is spent the assistant offers your team instead of calling the AI.

= What the free plugin does =

* **Knowledge base.** Write a base text, add as many snippets and documents (PDF, Word, text) as you need, and let the plugin read your pages and posts and keep them up to date. A "Test my knowledge" simulator shows what the assistant would answer. Answers link to the pages or documents they came from, and the assistant says plainly when your content does not cover a question instead of guessing.
* **Product answers.** With WooCommerce active, the assistant knows names, prices, stock and categories, and shows product cards in the chat.
* **Order lookup.** A customer gives an e-mail address and an order number and gets the status and tracking of that order. Read-only.
* **Hand-over to a human.** Keyword and frustration detection, a contact form, an e-mail to your team, and a screen where you, as administrator, take over the conversation, answer, and hand back to the assistant, with as many saved replies as you like.
* **Conversations screen.** Every conversation with search, quick filters, tags, sentiment, satisfaction ratings, what its AI requests cost, CSV export, and a dashboard of the main numbers that you can export or print.
* **Design.** Colours, font, position, size, animation, avatar initials or your own image, chart colours, light and dark themes, with a live preview. Floating widget on every page or the `[ecomai_chatbot]` shortcode.
* **AI notice.** A short line under the chat tells visitors they are talking to an AI (EU AI Act, Article 50). On by default; you can change the wording.
* **Privacy tools.** IP hashing, automatic deletion after a number of days you choose, and support for WordPress's personal data export and erasure.
* **Seven languages.** The plugin is translated into English, French, German, Spanish, Italian, Portuguese (Brazil) and Dutch: its admin screens, the chat's messages, the e-mails it sends and the starter content it creates follow your WordPress site language. The chat's default welcome message and suggestions appear in that language until you change them, and on WPML or Polylang shops they follow the page's language. Requests for a person, order numbers and the customer's mood are recognised in all seven languages. The assistant itself replies in the language each customer writes in, or in one you choose. Other languages can be added with the usual WordPress translation tools.

WooCommerce is optional: without it the plugin is a general chat assistant with a knowledge base.

= Pro add-on =

A separate, paid add-on, sold on ecommerce-ai-assistant.com, adds more AI providers, more knowledge sources, automation and tools for support teams. Its code is in the add-on, not in this plugin. The free plugin is complete on its own and does not expire.

== Installation ==

1. In WordPress, go to Plugins → Add New, search for "NeoAdaptive AI Support", install and activate.
2. Open **AI Assistant** in the admin menu. A short set-up guide asks for your AI provider's API key and the assistant's name.
3. Add your knowledge under **Knowledge Base**.
4. The chat appears on every page (you can turn that off and use the `[ecomai_chatbot]` shortcode instead).

== Frequently Asked Questions ==

= Do I need an account with an AI provider? =
Yes. The free plugin works with OpenAI, Google Gemini or DeepSeek: create an API key with one of them (platform.openai.com, aistudio.google.com or platform.deepseek.com) and paste it on the AI Provider screen. The provider bills you directly for what you use.

= Do I need WooCommerce? =
No. Product answers and order lookup switch on only when WooCommerce is active.

= Is my API key safe? =
It is stored encrypted in your database and never sent to the visitor's browser.

= Can customers look up their own orders? =
Yes. They confirm their e-mail address and order number first; only then does the assistant see that order.

= Where are conversations stored? =
In your own WordPress database. You choose how long they are kept. The visitor's browser also keeps the conversation ID and the last messages of the chat in its local storage, so the chat is still there on the next page; no cookie is set.

= Is there a limit on conversations? =
No.

= Which languages does it come in? =
English, French, German, Spanish, Italian, Portuguese (Brazil) and Dutch. The plugin follows the language set in Settings → General → Site Language: admin screens, chat messages, e-mails and starter content appear in it. The assistant answers each customer in the language they write in, which works for any language your AI model handles, not only these seven.

= What happens to my data if I delete the plugin? =
By default nothing is removed: your settings, knowledge base and conversations stay in the database, so reinstalling finds them again. To remove everything, switch on "Delete All Data on Uninstall" under Settings → Behavior → Privacy & Data before deleting the plugin.

== External services ==

This plugin connects to services outside your site. None is contacted before you configure the matching feature. One case to know: on WordPress 7.0 or later, when no API key is saved in the plugin, the assistant uses the key you saved in WordPress itself (Settings > Connectors) for the chosen provider, OpenAI by default.

The assistant uses one AI provider, the one you choose on the AI Provider screen. Each time a visitor sends a chat message, your server sends that provider: your API key, the visitor's message and the earlier messages of that conversation, the assistant's instructions, your knowledge base text, product information from your catalogue when WooCommerce is active, and the details of an order when a customer has looked it up. The provider is also contacted when you press "Test connection", when the AI Provider screen lists the provider's models, when it shows your account's remaining credit, and once a day in the background to check that the model you chose is still offered, so the plugin can warn you before it stops working (only your API key is sent for these).

**OpenAI API** (api.openai.com) — the default provider. [Terms of use](https://openai.com/policies/terms-of-use), [privacy policy](https://openai.com/policies/privacy-policy).

**Google Gemini API** (generativelanguage.googleapis.com) — only if you choose Google Gemini. [Terms](https://ai.google.dev/gemini-api/terms), [privacy](https://policies.google.com/privacy).

**DeepSeek API** (api.deepseek.com) — only if you choose DeepSeek. [Terms](https://cdn.deepseek.com/policies/en-US/deepseek-open-platform-terms-of-service.html), [privacy](https://cdn.deepseek.com/policies/en-US/deepseek-privacy-policy.html).

**WordPress AI** — only if you choose the "WordPress AI" provider (WordPress 7.0 or later). The same data is then sent through WordPress's own AI client to the AI provider you connected in Settings > Connectors, and that provider's terms and privacy policy apply.

**Google Fonts** (fonts.googleapis.com, fonts.gstatic.com) — only if you type the name of a Google Font on the Design screen. By default the widget uses each visitor's own system font and nothing is fetched. When you choose a Google Font, each visitor's browser downloads it from Google, which receives the visitor's IP address and browser details. Choose a system font (Arial, Helvetica, Georgia, Times New Roman, Courier New, system-ui) to avoid this. [Terms](https://developers.google.com/fonts/terms), [privacy](https://developers.google.com/fonts/faq/privacy).

**Gravatar** (gravatar.com) — only when a staff member takes over a chat. The visitor's browser then loads that staff member's avatar image from Gravatar (the address comes from WordPress's get_avatar_url function). The image address contains a hash of the staff member's e-mail address, and Gravatar receives the visitor's IP address, as with any image request. [Terms of service](https://gravatar.com/site/terms-of-service), [privacy policy](https://automattic.com/privacy/).

**DNS** — when a visitor types an e-mail address in the contact form, your server asks the domain name system whether that address's domain can receive mail. Only the domain name is looked up, through your server's usual DNS resolver; nothing is sent to a third-party service.

The free plugin sends nothing to its author. Links to ecommerce-ai-assistant.com in the admin screens are ordinary links.

== Screenshots ==

1. Dashboard: conversations, satisfaction and the main numbers
2. AI Provider: API key and model
3. Knowledge Base: text, snippets, documents
4. Design: live preview of the widget
5. Conversations: full thread, filters, agent take-over
6. The chat widget on a shop page

== Changelog ==

= 2.10.22 =
* Chat and Conversations: a customer's message is shown as typed. A message that starts with a number, a dash or a # is no longer turned into a list or a heading.
* Numbered lists in a reply keep their numbers when a paragraph comes between two items.
* Design: the contrast mark beside the primary color measures the text the chat really writes on it (white, or dark on a light color), and has a grade of its own between 3:1 and 4.5:1.
* Chat on a light primary color: the inline chat (shortcode) writes its header and its send button in dark text, as the floating chat already did, and a web address in the customer's bubble stays readable.
* A "Rate this plugin on WordPress.org" link at the bottom of the plugin's screens and in its row on the Plugins screen.

= 2.10.21 =
* Conversations: filter card with search, status, tag, mood, rating, orders, handler and date range.
* Security: the chat only accepts conversation IDs issued by the site, so a visitor cannot open or rate someone else's conversation. A chat started before this update starts again once.
* Security: database queries with variable values use prepared statements, and chat colours, sizes and fonts are checked before they are printed.
* Requests to the AI provider go through the WordPress HTTP API.
* Scripts are added through WordPress's script functions; no script tag is written directly in a page.
* Clean-up at activation: leftover hand-over records are matched to their conversation by its ID.
* Removed unused code.

= 2.10.20 =
* Notes the team adds to a conversation (connected, closing, hand-back, block message) are written in the customer's language, whatever the language of the agent's admin.
* Inline chat: after a page reload during a hand-over, replies sent by the team while the page was closed appear at once and the hand-over continues; before, they only appeared after the customer wrote again.
* Team e-mails (request for a person, waiting conversations, AI limit and others) are sent in the shop's language; the customer's own words are quoted as written.
* The "Ask a question about this product" button follows the chat's Border style setting (square, rounded or pill).

= 2.10.19 =
* Now in seven languages: English, French, German, Spanish, Italian, Brazilian Portuguese and Dutch. The admin screens, the chat, the e-mails and the starter content follow the site language.
* The chat's default welcome message, assistant role and suggested questions are shown in the site language (on WPML or Polylang sites, in the visitor's language) for as long as you have not changed them; anything you typed is kept as written.
* Starter content (knowledge entries and canned replies) is created in the site language.
* Requests for a person, order numbers, the conversation language and the customer's mood are recognised in all seven languages; quantities, dates, prices and postcodes are not mistaken for order numbers.
* Every message of the chat (errors, cancel, checkout cards) can now be translated, and chat transcripts are sent in the customer's language.
* Chat: when two messages were written in the same second (for example an agent taking over and replying at once), the second one is no longer skipped.

= 2.10.18 =
* After a team member closes a conversation, a customer who writes again is answered by the assistant, and the conversation is marked "Reopened" in the list. If they ask for a person again, the team now gets the e-mail and the conversation joins the queue (before, the chat said the team was notified but nobody was). Coming back to the browser tab no longer reopens a conversation the team closed, the chat header no longer stays on "Chat ended", and the closing message no longer mentions a "new chat" button that does not exist. No double "Connecting to an agent", and the rating is offered again after a second close.
* Customer mood is read from the customer's own messages in English, French, Spanish, German and Italian, and follows the conversation (a conversation that turns angry becomes "frustrated"). Messages written while waiting for or talking to a person now count too. Star ratings win until the customer writes again. "Escalate when frustrated" reacts to the message just sent. Words can be added with the filter `ecomai_sentiment_signals`.
* Existing conversations have their mood read again once, in the background, after the update (their "last updated" time does not change).

= 2.10.17 =
* Maintenance release.

= 2.10.16 =
* For shop staff only: a short note in the chat explains that, because you are signed in as shop staff, the assistant shows you any order from its number, while customers must also give the e-mail address used for the order. Customers never see it. Filter `ecomai_staff_note` to change or hide it.

= 2.10.15 =
* Lighter pages: the floating chat's script is no longer loaded on pages where the floating chat is not shown (the setting "show on all pages" off, or a page that hides it). Inline chats are not affected. A theme that draws the chat after the page footer can keep the script with the filter `ecomai_keep_chat_script`.

= 2.10.14 =
* WP Consent API: the plugin declares it follows the API and lists what it keeps in the visitor's browser. The chat itself is "functional" and always works.
* Custom fields (Advanced Custom Fields): synced pages include their field values, and products get a short "Details" line, so answers can use sizes, materials, opening hours and the like. Switch in Behavior → Features.
* Product reviews: the AI knows each product's rating and, when a visitor asks what customers think, gets a few real reviews (a critical one included, no reviewer names). Switch in Behavior → Features.

= 2.10.13 =
* Multilingual shops (WPML or Polylang): the chat tells the server which language version of the shop the visitor is on, and the answer is prepared in that version: products are swapped for their translation (each product once) and links lead to that language version. The AI is told the language version.
* Multi-currency shops: product lists and prices given to the AI are kept apart per language and per currency, so a currency switcher's prices are never mixed between visitors.

= 2.10.12 =
* Live Preview: the plugin page on WordPress.org can open a ready-made demo shop (WordPress Playground) with sample products and the chat.
* Preview mode for that demo: without an AI key, the chat gives sample answers from the shop's products, clearly labelled as such. It only turns on in the demo (constant `ECOMAI_DEMO_MODE`) and never once an AI key is set.
* After two weeks and ten conversations, the plugin's Dashboard asks once whether you would leave a review on WordPress.org ("Maybe later" hides it for a month, "Don't ask again" for good).

= 2.10.11 =
* WordPress 7.0 Connectors: when no API key is saved in the plugin, the assistant uses the key saved in WordPress (Settings > Connectors, or the matching environment variable or PHP constant). A key saved in the plugin still comes first. The AI Provider page says where the key comes from.
* New "WordPress AI" provider (WordPress 7.0 or later): the assistant answers through WordPress's own AI client, with any AI provider connected in Settings > Connectors (Anthropic, Google, OpenAI or one added by another plugin). Choose a connected provider or "Automatic" as the model. The conversation history, the shop's knowledge and the monthly AI budget work as with the other providers.

= 2.10.10 =
* New "Ask a question about this product" button on product pages, under the add-to-cart button: it opens the chat with a question about that product ready in the message box, for the visitor to complete. Switch it off in Behavior → Features; with a page builder, place it with the shortcode `[ecomai_ask_product]`.
* On a product page, the assistant now knows which product the visitor is looking at, so questions such as "does it come in another colour?" are answered about that product.

= 2.10.9 =
* Maintenance release.

= 2.10.8 =
* Faster pages: the chat's script now loads on the visitor's first interaction (or a few seconds after the page has loaded) instead of with the page. The chat button shows at once, and a click on it opens the chat as soon as it is ready. Visitors with a conversation in progress get the chat at once. Developers can load it with the page again with the filter `ecomai_chat_load_on_interaction`.
* Works with page caches: on a page kept by a cache plugin or a CDN, the chat fetches a fresh security token itself, so the first message no longer fails with "Your session has expired".
* Search engines no longer use the chat's text in page descriptions.

= 2.10.7 =
* Code hygiene for the WordPress.org review: the variables added in 2.10.6 carry the plugin's prefix, and the database update that adds the AI cost columns uses the same safe queries as the rest of the plugin. Nothing changes in how the plugin looks or works.

= 2.10.6 =
* A short line under the chat tells visitors they are talking to an AI (EU AI Act, Article 50). On by default; you can change the wording or switch it off in Design → Footer.
* Answers taken from your pages or documents end with links to them (at most two), and the assistant says plainly when your content does not cover a question instead of guessing. Switch: Behavior → Features → Show Sources Under Answers.
* Monthly AI budget (Behavior → Limits & Language): each answer is priced from your provider's list prices, you get an e-mail at 80%, and when the budget is spent the assistant offers your team instead of calling the AI. Each conversation shows what its AI requests cost.
* Accessibility: messages in Arabic, Hebrew and other right-to-left languages read in the right direction; screen readers announce new messages in the inline chat; animations stop for visitors who ask for less motion.

= 2.10.5 =
* Tidier code behind the admin screens: the request handlers of the admin are grouped by subject in their own files. Nothing changes in how the screens look or work.

= 2.10.4 =
* Faster inline chat pages: the inline chat's styles and script now come from their own files, which browsers keep in cache, instead of being written into every page. The script is served minified unless SCRIPT_DEBUG is on. Nothing changes in how the chat looks or works.
* Lighter admin screens: the parts of the admin script that serve a single screen (AI Provider, Knowledge Base, Design, Behavior, Conversations, Dashboard) are loaded on that screen only.

= 2.10.3 =
* The chat appears to visitors only once an AI provider is connected, so nobody meets a chat that cannot answer.
* Setup guide: "Open my shop and try it" and the Dashboard preview now show the chat to the administrator (it stays hidden from administrators otherwise). "Go live" is marked done when the chat is already on the site.
* Setup guide: "Teach it your shop" counts only pages that give the assistant some text, and "Look for my pages" says what it found, including a matching page that is still a draft.
* WordPress's untouched "Sample Page" is no longer read by the assistant.
* AI Provider screen: "No key yet" instead of "Error" before a key is saved; the OpenAI card names the current models; the Cost Estimator no longer calls an older model "Cheapest" when the one in use costs less, and marks the models OpenAI is switching off.
* Faster pages: the chat script is served minified (57 KB instead of 152 KB) unless SCRIPT_DEBUG is on. The readable file is still included.

= 2.10.2 =
* OpenAI: the default model is now `gpt-6-luna`. OpenAI switches off `gpt-4o`, `gpt-4o-mini`, `gpt-4.1` and `gpt-4.1-mini` on 14 January 2027; a site that still uses one of them is warned on the AI Provider screen and, once the model is refused, answered by the default model instead.
* OpenAI's current models are written the way they ask (answer size under its new name, no temperature, no thinking time for a shop answer), from the first request.
* Cost Estimator: prices of the current OpenAI, Google Gemini and DeepSeek models.

= 2.10.1 =
* Dashboard: chart dates no longer overlap at any period or screen width (labels are thinned to the space, today always shown); heatmap dates stay on one line; figure titles wrap on phones instead of being cut.
* Conversations: a visitor who left no name shows the start of their first message under "Guest", so the rows are easy to tell apart.
* Switches say On/Off on every screen, translated.
* Knowledge Base: the Add Snippet form appears once, when you open it.
* "Connected to DeepSeek" (provider names as written by the providers); the OpenAI card lists current models; no emoji in the Behavior tone list.

= 2.10.0 =
* Lighter chat: removed unused code from the inline chat (`[ecomai_chatbot mode="inline"]`) and the floating chat.
* Dashboard: the "Needs you" links open the Conversations screen with the right filter (waiting for a person, frustrated customers, live conversations). Hand-overs waiting in the queue link to Conversations.
* WordPress dashboard widget: "waiting over 15 minutes" is measured on the site's own clock.

= 2.9.25 =
* Suggested privacy-policy text (Settings > Privacy) explaining what the chat sends to the AI provider and how long conversations are kept.
* The admin screens' messages are translatable; French added.

= 2.9.24 =
* Knowledge entries and documents have no cap (site pages stop at 200 so the page sync stays fast).
* Dashboard: "open conversations" and "active right now" count only conversations a visitor or a person is really on, so old conversations no longer show as open; "AI resolution" is now the share of the period's conversations handled without a person; an empty previous period reads "Nothing to compare with yet" instead of ">100%"; "waiting for an agent" counts only conversations waiting now.
* Conversation times are compared on the site's own clock, so presence and the automatic closing work on sites whose time zone differs from the database server's.
* Hand-overs nobody picked up for 14 days leave the queue (filter `ecomai_escalation_expiry_days`, 0 = never); the conversation keeps its escalated mark.
* Quick-reply buttons follow the customer's language through the translation files.
* Every HTML output of the admin screens goes through wp_kses; the setup card's style and script are loaded as files.
* Fixed: the colour contrast check could show 4.5:1 on a colour that fails.

= Earlier versions =
Released on ecommerce-ai-assistant.com before the plugin was listed on WordPress.org.

== Upgrade Notice ==

= 2.10.22 =
Customer messages are shown as typed, numbered lists keep their numbers, and the contrast mark on the Design page is corrected.

= 2.10.21 =
Security and code-quality release: conversation IDs issued by the site, prepared database queries, conversation filters. A chat in progress starts again once.

= 2.10.20 =
Team notes and alert e-mails in the right language, and hand-overs that continue after a page reload.

= 2.10.19 =
Now in German, Spanish, Italian, Brazilian Portuguese and Dutch, with the chat's default texts and starter content in the site language.

= 2.10.18 =
Customers who write again after a conversation is closed are answered, and a new request for a person reaches the team. Mood detection fixed.

= 2.10.17 =
Maintenance release.

= 2.10.16 =
Shop staff see a note in the chat explaining why they can see every order.

= 2.10.15 =
Pages without the floating chat no longer load its script.

= 2.10.14 =
WP Consent API support, custom fields (ACF) and product reviews in answers.

= 2.10.13 =
Multilingual (WPML, Polylang) and multi-currency shops: answers use the visitor's language version and currency.

= 2.10.12 =
Live Preview support for WordPress.org and a one-time, dismissible review request on the Dashboard.

= 2.10.11 =
Uses the API keys saved in WordPress 7.0 Connectors, and adds a "WordPress AI" provider for any provider connected there.

= 2.10.10 =
New "Ask a question about this product" button on product pages, and answers about the product being viewed.

= 2.10.9 =
Maintenance release.

= 2.10.8 =
Faster pages (the chat loads on first interaction) and no more "session expired" on cached pages.

= 2.10.7 =
Code hygiene only; nothing changes in how the plugin works.

= 2.10.6 =
AI notice under the chat, source links, monthly AI budget, right-to-left languages.

= 2.10.5 =
Tidier admin code.

= 2.10.4 =
Faster inline chat pages, lighter admin screens.

= 2.10.3 =
Smoother first setup, no chat shown before the AI is connected, and a lighter chat script.

= 2.10.2 =
Recommended before 14 January 2027, when OpenAI switches off the GPT-4o and GPT-4.1 models: the plugin now defaults to a current OpenAI model.

= 2.10.1 =
Clearer Dashboard charts and Conversations list, consistent On/Off switches.

= 2.10.0 =
Lighter chat and admin code.

= 2.9.25 =
Maintenance release. Recommended for every site.

= 2.9.24 =
More accurate Dashboard figures, and hand-overs nobody picked up for 14 days leave the queue.
