<?php
/**
 * Chat Widget — frontend enqueue and shortcode.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Chat_Widget
 *
 * Handles all frontend widget output, asset enqueueing, and shortcode.
 */
class ECOMAI_Chat_Widget {

	/**
	 * Constructor — registers hooks.
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_footer', array( $this, 'maybe_inject_global_widget' ) );
		// After the widget had its chance to be drawn, before the footer scripts are printed.
		add_action( 'wp_footer', array( $this, 'drop_unused_script' ), 15 );
		add_shortcode( 'ecomai_chatbot', array( $this, 'render_shortcode' ) );
		// "Ask about this product": under the add-to-cart button, or where a page builder places the shortcode.
		add_action( 'woocommerce_single_product_summary', array( $this, 'print_ask_product_button' ), 35 );
		add_shortcode( 'ecomai_ask_product', array( $this, 'ask_product_shortcode' ) );
	}

	/**
	 * Prints the "Ask about this product" button on a product page (WooCommerce hook).
	 *
	 * @return void
	 */
	public function print_ask_product_button() {
		echo $this->ask_product_button(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ask_product_button().
	}

	/**
	 * Shortcode [ecomai_ask_product], for product pages drawn by a page builder.
	 *
	 * @return string
	 */
	public function ask_product_shortcode() {
		return $this->ask_product_button();
	}

	/**
	 * The "Ask about this product" button: opens the floating chat with a question about the product.
	 * Shown once per page, on product pages where the floating chat is drawn.
	 *
	 * @return string HTML, or '' when it does not apply.
	 */
	public function ask_product_button() {
		static $printed = false;
		if ( $printed || ! (bool) get_option( 'ecomai_ask_product_button', 1 ) || ! function_exists( 'is_product' ) || ! is_product() ) {
			return '';
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( get_queried_object_id() ) : null;
		if ( ! $product || '0' === get_option( 'ecomai_inject_globally' ) || ! $this->should_load()
			|| ! apply_filters( 'ecomai_should_inject_global_widget', true ) ) {
			return '';
		}
		/**
		 * Whether the "Ask about this product" button is shown for this product.
		 *
		 * @param bool       $show    Default true.
		 * @param WC_Product $product Product.
		 */
		if ( ! apply_filters( 'ecomai_ask_product_button', true, $product ) ) {
			return '';
		}
		$printed = true;
		$color   = sanitize_hex_color( (string) get_option( 'ecomai_primary_color', '#6366f1' ) );
		list( $shape, $radius ) = self::ask_button_shape();
		$style   = ' style="' . ( $color ? '--ecomai-ask-color:' . esc_attr( $color ) . ';' : '' ) . '--ecomai-ask-radius:' . esc_attr( $radius ) . '"';
		$icon    = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/></svg>';
		return '<div class="ecomai-ask-product-wrap ecomai-ask-product-wrap--' . esc_attr( $shape ) . '" data-nosnippet' . $style . '><button type="button" class="ecomai-ask-product" data-ecomai-ask-product="' . esc_attr( wp_strip_all_tags( $product->get_name() ) ) . '">'
			. $icon . '<span>' . esc_html__( 'Ask a question about this product', 'neoadaptive-ai-support' ) . '</span></button></div>';
	}

	/**
	 * The shape of the "Ask about this product" button: the chat's Border style (Settings > Design)
	 * and the radius the widget gives its messages for that style (see applyCustomColors() in
	 * chat.js). Rounded when the setting is not saved or unknown.
	 *
	 * @return array array( 'square'|'rounded'|'pill', CSS radius ).
	 */
	public static function ask_button_shape() {
		$radii = array(
			'square'  => '4px',
			'rounded' => '14px',
			'pill'    => '999px',
		);
		$shape = (string) get_option( 'ecomai_border_radius', 'rounded' );
		$shape = isset( $radii[ $shape ] ) ? $shape : 'rounded';
		return array( $shape, $radii[ $shape ] );
	}

	/**
	 * Enqueues frontend CSS and JS.
	 */
	public function enqueue_assets() {
		if ( ! $this->should_load() ) {
			return;
		}

		wp_enqueue_style(
			'ecomai-chat',
			(string) apply_filters( 'ecomai_chat_style_url', ECOMAI_PLUGIN_URL . 'public/assets/chat.css' ),
			array(),
			ecomai_get_asset_version()
		);

		/**
		 * Address of the chat script.
		 *
		 * @param string $url Script URL.
		 */
		$chat_url = (string) apply_filters( 'ecomai_chat_script_url', ecomai_min_asset( ECOMAI_PLUGIN_DIR . 'public/assets/chat.js', ECOMAI_PLUGIN_URL . 'public/assets/chat.js' )['url'] );

		/*
		 * The chat script is fetched on the visitor's first interaction (a click, a key, a touch, a
		 * scroll, a mouse move) or once the page has loaded and the browser is idle, instead of with
		 * the page: the page shows and responds sooner (Core Web Vitals). A small loader script
		 * (public/assets/chat-loader.js) is enqueued in its place and fetches it. The chat button is
		 * plain HTML, visible at once; a click on it before the script is there opens the chat as soon
		 * as it is. A visitor with a conversation in progress gets the script at once, so the team's
		 * replies still reach them. The data printed before the script (settings, product links)
		 * stays in the page.
		 */
		/**
		 * Whether the chat script waits for the visitor's first interaction. False loads it with the page.
		 *
		 * @param bool $later Default true.
		 */
		$load_later = (bool) apply_filters( 'ecomai_chat_load_on_interaction', true );
		if ( $load_later ) {
			$loader = ecomai_min_asset( ECOMAI_PLUGIN_DIR . 'public/assets/chat-loader.js', ECOMAI_PLUGIN_URL . 'public/assets/chat-loader.js' );
		}

		wp_enqueue_script(
			'ecomai-chat',
			$load_later ? $loader['url'] : $chat_url,
			array(),
			ecomai_get_asset_version(),
			// Footer + defer (WordPress 6.3+; older versions read the array as "in the footer"): the page is
			// parsed and shown before the chat script runs. Its data is printed before it, which keeps defer.
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		if ( $load_later ) {
			wp_add_inline_script(
				'ecomai-chat',
				'window.ecomaiChatScript=' . wp_json_encode( esc_url_raw( add_query_arg( 'ver', rawurlencode( ecomai_get_asset_version() ), $chat_url ) ) ) . ';',
				'before'
			);
		}

		wp_localize_script( 'ecomai-chat', 'ecomaiChat', $this->get_js_config() );

		// Pass product links via inline script to avoid wp_localize_script type coercion.
		$product_links = array();
		$wc_exists  = class_exists( 'WooCommerce' );
		$ecomai_wc_set = isset( ECOMAI()->woocommerce );
		$wc_sync    = get_option( 'ecomai_wc_sync_enabled' );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI widget] WC exists: ' . ( $wc_exists ? 'yes' : 'no' )
				. ', ECOMAI()->woocommerce set: ' . ( $ecomai_wc_set ? 'yes' : 'no' )
				. ', wc_sync_enabled: ' . wp_json_encode( $wc_sync ) );
		}

		if ( $wc_exists && $ecomai_wc_set ) {
			$link_map = ECOMAI()->woocommerce->get_product_link_map();
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				ecomai_log( '[ECOMAI widget] link_map count: ' . count( $link_map ) );
			}
			foreach ( $link_map as $p ) {
				$product_links[] = array(
					'name'      => $p['name'],
					'url'       => $p['url'],
					'price'     => isset( $p['price'] ) ? $p['price'] : '',
					'regular_price' => isset( $p['regular_price'] ) ? $p['regular_price'] : '',
					'price_label' => isset( $p['price_label'] ) ? $p['price_label'] : '',
					'image_url' => isset( $p['image_url'] ) ? $p['image_url'] : '',
				);
			}
		}

		// Always output the inline script (even if empty) for debugging.
		wp_add_inline_script(
			'ecomai-chat',
			'window.ecomaiProductLinks=' . wp_json_encode( $product_links ) . ';',
			'before'
		);
	}

	/**
	 * Builds the JS localisation config object.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return array
	 */
	public function get_js_config( $atts = array() ) {
		// Asked for twice on a page (script data, then the template): built once.
		static $built = array();
		$key = md5( (string) wp_json_encode( $atts ) );
		if ( ! isset( $built[ $key ] ) ) {
			/**
			 * Settings handed to the chat widget's script.
			 *
			 * @param array $config Settings.
			 * @param array $atts   Shortcode attributes.
			 */
			$built[ $key ] = (array) apply_filters( 'ecomai_widget_config', $this->build_js_config( $atts ), is_array( $atts ) ? $atts : array() );
		}
		return $built[ $key ];
	}

	/**
	 * Builds the configuration; see get_js_config().
	 *
	 * @param array $atts Shortcode attributes.
	 * @return array
	 */
	private function build_js_config( $atts = array() ) {
		// Colours given in a shortcode end up in a style rule: hex values only.
		$atts = is_array( $atts ) ? $atts : array();
		foreach ( array( 'color', 'secondary_color', 'bg_color' ) as $ecomai_colour_att ) {
			if ( isset( $atts[ $ecomai_colour_att ] ) ) {
				$atts[ $ecomai_colour_att ] = (string) sanitize_hex_color( trim( (string) $atts[ $ecomai_colour_att ] ) );
			}
		}

		// The default starters are shown in the visitor's language while the shop keeps them.
		$starters = ECOMAI_Core::customer_starters();
		// Starters saved by old versions may carry escaped quotes.
		$starters = array_map(
			function ( $starter ) {
				if ( is_array( $starter ) ) {
					if ( isset( $starter['text'] ) ) {
						$clean           = preg_replace( '/\\\\+([\'"])/', '$1', $starter['text'] );
						$starter['text'] = null === $clean ? $starter['text'] : $clean;
					}
					return $starter;
				}
				$clean = preg_replace( '/\\\\+([\'"])/', '$1', $starter );
				return null === $clean ? $starter : $clean;
			},
			$starters
		);

		// An empty shortcode attribute falls back to the Design settings.
		$resolved_bg = ! empty( $atts['bg_color'] ) ? $atts['bg_color'] : get_option( 'ecomai_bg_color', '#ffffff' );

		$design_vars = array(
			'primaryColor'   => ! empty( $atts['color'] ) ? $atts['color'] : get_option( 'ecomai_primary_color', '#6366f1' ),
			'secondaryColor' => ! empty( $atts['secondary_color'] ) ? $atts['secondary_color'] : get_option( 'ecomai_secondary_color', '#8b5cf6' ),
			'bgColor'        => $resolved_bg,
			'textColor'      => get_option( 'ecomai_text_color', '#1f2937' ),
			'borderRadius'   => get_option( 'ecomai_border_radius', 'rounded' ),
			'fontFamily'     => get_option( 'ecomai_font_family', 'system-ui' ) ?: 'system-ui',
			'animation'      => get_option( 'ecomai_animation', 'slide' ),
			'position'       => ! empty( $atts['position'] ) ? $atts['position'] : get_option( 'ecomai_widget_position', 'bottom-right' ),
			'theme'          => ! empty( $atts['theme'] ) ? $atts['theme'] : get_option( 'ecomai_theme', 'light' ),
			'scale'          => ! empty( $atts['size'] ) ? floatval( $atts['size'] ) : 1.0,
			// Panel size in px (Settings → Design). Applied by chat.js as
			// --ecomai-widget-width / --ecomai-widget-height.
			'widgetWidth'    => max( 280, min( 800, absint( get_option( 'ecomai_widget_width', 380 ) ) ) ),
			'widgetHeight'   => max( 360, min( 1000, absint( get_option( 'ecomai_widget_height', 520 ) ) ) ),
			// Footer text colour: the saved one, or one readable on the background.
			'footerTextColor' => $this->resolve_footer_text_color( $resolved_bg ),
		);

		// The Design screen's choice "Initials" wins over a saved image address.
		$avatar_url = 'initials' === get_option( 'ecomai_avatar_type', '' ) ? '' : get_option( 'ecomai_avatar_url', '' );
		$bot_name   = get_option( 'ecomai_bot_name', 'Aria' );

		// Avatar initials. v2.8.89 — read the admin's configured
		// ecomai_avatar_initials option preferentially (1–2 chars set on the
		// Design page → Avatar card). Falls back to the first char of
		// bot_name if the admin never set explicit initials. Pre-v2.8.89
		// only the first char of bot_name was used regardless of what
		// admin typed in the initials input — silent latent bug.
		$saved_initials = trim( (string) get_option( 'ecomai_avatar_initials', '' ) );
		if ( '' !== $saved_initials ) {
			$initials = strtoupper( $saved_initials );
		} else {
			$initials = strtoupper( substr( $bot_name, 0, 1 ) );
		}

		// The default welcome is shown in the visitor's language while the shop keeps it.
		$welcome_message = ECOMAI_Core::customer_text( 'ecomai_welcome_message' );

		// Pre-load product data for frontend cards (cached, minimal overhead).
		$product_links = array();
		if ( class_exists( 'WooCommerce' ) && isset( ECOMAI()->woocommerce ) ) {
			$link_map = ECOMAI()->woocommerce->get_product_link_map();
			foreach ( $link_map as $p ) {
				$product_links[] = array(
					'name'      => $p['name'],
					'url'       => $p['url'],
					'price'     => isset( $p['price'] ) ? $p['price'] : '',
					'regular_price' => isset( $p['regular_price'] ) ? $p['regular_price'] : '',
					'price_label' => isset( $p['price_label'] ) ? $p['price_label'] : '',
					'image_url' => isset( $p['image_url'] ) ? $p['image_url'] : '',
				);
			}
		}

		// Pre-fill user email if logged in.
		$user_email = '';
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			$user_email = $user ? $user->user_email : '';
		}


		return array(
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			// Console logging in the widget: off for visitors. On when WP_DEBUG
			// is on, or for an administrator adding ?ecomai_debug=1 to the URL.
			'debug'          => ( defined( 'WP_DEBUG' ) && WP_DEBUG && current_user_can( 'manage_options' ) ) || ( isset( $_GET['ecomai_debug'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['ecomai_debug'] ) ) && current_user_can( 'manage_options' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'nonce'          => wp_create_nonce( 'ecomai_nonce' ),
			'nonceAt'        => time(), // When the token was made: a cached page can carry an old one.
			'botName'        => $bot_name,
			'botRole'        => ECOMAI_Core::customer_text( 'ecomai_bot_role' ),
			'welcomeMessage' => $welcome_message,
			'starters'       => (array) $starters,
			'design'         => $design_vars,
			'avatarUrl'      => esc_url( $avatar_url ),
			'initials'       => $initials,
			'rateLimit'      => absint( get_option( 'ecomai_rate_limit', 20 ) ),
			'poweredByText'  => $this->resolve_powered_by(),
			'userEmail'      => $user_email,
			'orderAgentEnabled' => (bool) get_option( 'ecomai_order_agent_enabled', 1 ),
			// Chips that open the order lookup form (the starter "Track my order"
			// and the "Track another order" chip after an order answer), English
			// and French plus the site's translation.
			'orderLookupChips' => array_values( array_unique( array(
				'Track my order',
				'Track another order',
				'Where is my order?',
				'Suivre ma commande',
				'Suivre une autre commande',
				'Où est ma commande ?',
				__( 'Track my order', 'neoadaptive-ai-support' ),
				__( 'Track another order', 'neoadaptive-ai-support' ),
				__( 'Where is my order?', 'neoadaptive-ai-support' ),
			) ) ),
			/**
			 * Chips offered after an order is found with the order form, before "Contact support":
			 * labels added through the filter. None by default.
			 *
			 * @param string[] $chips Chip labels, in the customer's language.
			 */
			'orderActionChips' => array_values( array_filter( array_map( 'strval', (array) apply_filters( 'ecomai_order_found_chips', array() ) ) ) ),
			'checkoutUrl'    => class_exists( 'WooCommerce' ) ? wc_get_checkout_url() : '',
			'cartUrl'        => class_exists( 'WooCommerce' ) ? wc_get_cart_url() : '',
			'pageContext'    => $this->get_page_context(),
			'productLinks'   => $product_links,
		'avgResponseTime'    => $this->get_avg_response_time(),
			'notificationSoundEnabled' => (bool) get_option( 'ecomai_notification_sound_enabled', 1 ),
			'emailTranscriptEnabled' => (bool) get_option( 'ecomai_email_transcript_enabled', 1 ),
			'readReceiptsEnabled' => (bool) get_option( 'ecomai_read_receipts_enabled', 1 ),
			'i18n'           => array(
				'placeholder'    => __( 'Type a message…', 'neoadaptive-ai-support' ),
				/* translators: {product} is the product name; keep the placeholder. Put in the message box when the visitor clicks "Ask a question about this product". */
				'askProductPrefill' => __( 'I have a question about "{product}": ', 'neoadaptive-ai-support' ),
				'send'           => __( 'Send', 'neoadaptive-ai-support' ),
				'online'         => __( 'Online', 'neoadaptive-ai-support' ),
				// Header status line (also rewritten by the script when a saved conversation is restored).
				'statusInstant'    => __( 'Instant AI response', 'neoadaptive-ai-support' ),
				/* translators: {time} is a short duration such as "~45s" or "~3min"; keep the placeholder. */
				'statusAvgAgent'   => __( 'Avg agent response: {time}', 'neoadaptive-ai-support' ),
				'statusConnecting' => __( 'Connecting to an agent…', 'neoadaptive-ai-support' ),
				'statusBlocked'    => __( 'Chat unavailable', 'neoadaptive-ai-support' ),
				'statusEnded'      => __( 'Chat ended', 'neoadaptive-ai-support' ),
				'minimize'       => __( 'Minimize', 'neoadaptive-ai-support' ),
				'close'          => __( 'Close chat', 'neoadaptive-ai-support' ),
				'open'           => __( 'Open chat', 'neoadaptive-ai-support' ),
				'muteNotifications'   => __( 'Mute notifications', 'neoadaptive-ai-support' ),
				'unmuteNotifications' => __( 'Unmute notifications', 'neoadaptive-ai-support' ),
				// v2.6.11 — Read-receipt tick titles (used as `title` attribute
				// so screen readers and hover tooltips announce the state).
				'tickDelivered'  => __( 'Delivered', 'neoadaptive-ai-support' ),
				'tickRead'       => __( 'Read', 'neoadaptive-ai-support' ),
				'error'          => __( "I'm having trouble connecting right now. Please try again or contact support.", 'neoadaptive-ai-support' ),
				'rateLimited'    => __( 'Too many messages. Please wait a moment.', 'neoadaptive-ai-support' ),
				'orderEmail'     => __( 'Enter your order email', 'neoadaptive-ai-support' ),
				'orderNumber'    => __( 'Enter your order number', 'neoadaptive-ai-support' ),
				'lookupOrder'    => __( 'Look Up Order', 'neoadaptive-ai-support' ),
				'contactFormNotice'       => __( '— Please share your contact information to connect with an agent —', 'neoadaptive-ai-support' ),
				'contactFormTitle'        => __( 'Please share your contact information', 'neoadaptive-ai-support' ),
				'contactNameLabel'        => __( 'Name', 'neoadaptive-ai-support' ),
				'contactNamePlaceholder'  => __( 'Your name', 'neoadaptive-ai-support' ),
				'contactEmailLabel'       => __( 'Email', 'neoadaptive-ai-support' ),
				'contactEmailPlaceholder' => __( 'your@email.com', 'neoadaptive-ai-support' ),
				'contactNeedLabel'        => __( 'What do you need help with?', 'neoadaptive-ai-support' ),
				'contactNeedPlaceholder'  => __( 'A few words are enough', 'neoadaptive-ai-support' ),
				'contactNeedRequired'     => __( 'Please tell us in a few words what you need.', 'neoadaptive-ai-support' ),
				'contactOrderLabel'       => __( 'Order number (if you have one)', 'neoadaptive-ai-support' ),
				'contactConsent'          => __( 'I consent to sharing my information for the purpose of this support request.', 'neoadaptive-ai-support' ),
				'connectToAgent'          => __( 'Connect to agent', 'neoadaptive-ai-support' ),
				'cancel'                  => __( 'Cancel', 'neoadaptive-ai-support' ),
				'contactNameTooShort'     => __( 'Name must be at least 2 characters', 'neoadaptive-ai-support' ),
				'contactNameTooLong'      => __( 'Name must be less than 100 characters', 'neoadaptive-ai-support' ),
				'contactInvalidEmail'     => __( 'Please enter a valid email address.', 'neoadaptive-ai-support' ),
				'contactConsentRequired'  => __( 'Please consent to sharing your information to continue', 'neoadaptive-ai-support' ),
				'supportAgent'            => __( 'a support agent', 'neoadaptive-ai-support' ),
				'connectedToAgent'        => __( 'Connected to {agent_name}', 'neoadaptive-ai-support' ),
				'agentConnected'          => __( 'Agent connected', 'neoadaptive-ai-support' ),
				'connectedToAgentMessage' => __( 'You are connected to {agent_name}. They will reply here shortly.', 'neoadaptive-ai-support' ),
				'connectingAgent'         => __( 'Connecting to an agent…', 'neoadaptive-ai-support' ),
				'contactThanks'           => __( 'Thank you for sharing your information. Our team will be in touch shortly!', 'neoadaptive-ai-support' ),
				/* translators: %s: a duration such as "~5 min". */
				'avgResponseTime'         => __( 'Average agent response time: %s', 'neoadaptive-ai-support' ),
				'connectingToSupportAgent' => __( '— Connecting you to a support agent —', 'neoadaptive-ai-support' ),
				// Chip shown after a successful order lookup.
				'chipContactSupport'      => $this->chip_label( static function () {
					return __( 'Contact support', 'neoadaptive-ai-support' );
				} ),
				// Order lookup form of the floating widget.
				'orderMissing'            => __( 'Please provide both your email address and order number.', 'neoadaptive-ai-support' ),
				'orderNotFound'           => __( 'Couldn\'t find that order. Please check the details and try again.', 'neoadaptive-ai-support' ),
				/* translators: %s: order number. */
				'orderTitle'              => __( 'Order #%s', 'neoadaptive-ai-support' ),
				/* translators: %s: order status. */
				'orderStatus'             => __( 'Status: %s', 'neoadaptive-ai-support' ),
				/* translators: %s: order date. */
				'orderPlaced'             => __( 'Placed: %s', 'neoadaptive-ai-support' ),
				/* translators: %s: order total. */
				'orderTotal'              => __( 'Total: %s', 'neoadaptive-ai-support' ),
				'orderItems'              => __( 'Items:', 'neoadaptive-ai-support' ),
				/* translators: %s: tracking number (and carrier). */
				'orderTracking'           => __( 'Tracking: %s', 'neoadaptive-ai-support' ),
				'emailTranscript'         => __( 'Email me this conversation', 'neoadaptive-ai-support' ),
				'emailTranscriptPrompt'   => __( 'Send a copy of this conversation to:', 'neoadaptive-ai-support' ),
				'emailTranscriptPlaceholder' => __( 'your@email.com', 'neoadaptive-ai-support' ),
				'emailTranscriptSend'     => __( 'Send', 'neoadaptive-ai-support' ),
				'emailTranscriptCancel'   => __( 'Cancel', 'neoadaptive-ai-support' ),
				'emailTranscriptConsent'  => __( 'I agree to receive this transcript by email.', 'neoadaptive-ai-support' ),
				'emailTranscriptSuccess'  => __( 'Transcript sent! Check your inbox.', 'neoadaptive-ai-support' ),
				'emailTranscriptInvalid'  => __( 'Please enter a valid email address.', 'neoadaptive-ai-support' ),
				'emailTranscriptConsentRequired' => __( 'Please confirm consent to receive the transcript by email.', 'neoadaptive-ai-support' ),
				'emailTranscriptRateLimited' => __( 'You just requested a transcript. Please wait a few minutes before requesting another one.', 'neoadaptive-ai-support' ),
				'emailTranscriptEmpty'    => __( 'There are no messages to send yet.', 'neoadaptive-ai-support' ),
				'emailTranscriptError'    => __( 'We could not send the email right now. Please try again later.', 'neoadaptive-ai-support' ),
				'satisfactionPrompt'      => __( 'How was your experience?', 'neoadaptive-ai-support' ),
				'submitRating'            => __( 'Submit', 'neoadaptive-ai-support' ),
				'ratingSubmitted'         => __( 'Thank you for your feedback!', 'neoadaptive-ai-support' ),
				'skip'                    => __( 'Skip', 'neoadaptive-ai-support' ),
				// Spoken label of each rating star (1 to 5).
				'ratingStars'             => array_map(
					static function ( $n ) {
						/* translators: %d: number of stars, 1 to 5 (rating buttons, read by screen readers). */
						return sprintf( _n( '%d star', '%d stars', $n, 'neoadaptive-ai-support' ), $n );
					},
					range( 1, 5 )
				),
				// Name shown in the header while an agent without a display name answers.
				'agent'                   => __( 'Agent', 'neoadaptive-ai-support' ),
				'accessRevoked'           => __( 'Your access to this chat has been revoked. You cannot send messages.', 'neoadaptive-ai-support' ),
				'sessionExpired'          => __( 'Your session has expired. Please refresh the page to continue chatting.', 'neoadaptive-ai-support' ),
				/* translators: %s: error message. */
				'errorPrefixed'           => __( 'Error: %s', 'neoadaptive-ai-support' ),
				'contactFormError'        => __( 'Error submitting form. Please try again.', 'neoadaptive-ai-support' ),
				'networkError'            => __( 'Network error. Please try again.', 'neoadaptive-ai-support' ),
				// "Cancel" button shown while the customer waits for an agent.
				'cancelReturnToAi'        => __( '✕ Cancel — return to AI', 'neoadaptive-ai-support' ),
				'escalationCancelled'     => __( '↩️ Escalation cancelled — AI is back.', 'neoadaptive-ai-support' ),
				'cancelFailed'            => __( '⚠️ Could not cancel right now. Please try again.', 'neoadaptive-ai-support' ),
				'cancelAgentConnected'    => __( '⚠️ Cannot cancel — an agent is already connected.', 'neoadaptive-ai-support' ),
				// When an agent hands the conversation back to the assistant.
				'handedBackToAi'          => __( "You've been handed back to our AI assistant.", 'neoadaptive-ai-support' ),
				'howCanIHelp'             => __( 'Hi! How can I help?', 'neoadaptive-ai-support' ),
				'proceedToCheckout'       => __( 'Proceed to Checkout', 'neoadaptive-ai-support' ),
				'viewCart'                => __( 'View Cart', 'neoadaptive-ai-support' ),
			),
		);
	}

	/**
	 * v2.7.2 — Compute a contrast-aware footer text color from a background hex.
	 *
	 * Uses the WCAG relative-luminance formula (sRGB linearization +
	 * 0.2126R + 0.7152G + 0.0722B). When the bg is light (luminance > 0.5),
	 * returns a subtle dark gray suitable for footer text. When the bg is
	 * dark, returns a subtle light gray. The `rgba()` low opacity preserves
	 * the "subtle, unobtrusive footer" aesthetic.
	 *
	 * Used as the fallback when the admin hasn't picked a manual override
	 * via the Footer Text Color picker (empty ecomai_footer_text_color).
	 *
	 * @param string $bg_hex Background color in #RRGGBB format (or any hex).
	 * @return string CSS color value (rgba() string).
	 */
	public static function compute_footer_text_color( $bg_hex ) {
		$hex = ltrim( (string) $bg_hex, '#' );
		// Default fallback if input is malformed: a neutral muted gray that
		// reads OK on most light backgrounds (matches pre-v2.7.2 behavior).
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return 'rgba(0, 0, 0, 0.55)';
		}
		$r = hexdec( substr( $hex, 0, 2 ) ) / 255;
		$g = hexdec( substr( $hex, 2, 2 ) ) / 255;
		$b = hexdec( substr( $hex, 4, 2 ) ) / 255;
		// sRGB linearization.
		$r = $r <= 0.03928 ? $r / 12.92 : pow( ( $r + 0.055 ) / 1.055, 2.4 );
		$g = $g <= 0.03928 ? $g / 12.92 : pow( ( $g + 0.055 ) / 1.055, 2.4 );
		$b = $b <= 0.03928 ? $b / 12.92 : pow( ( $b + 0.055 ) / 1.055, 2.4 );
		$luminance = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
		// Threshold 0.5 is a simple cutoff that works well in practice for
		// "this bg looks light" vs "this bg looks dark". WCAG technically
		// suggests 0.179 for the light/dark split, but 0.5 produces the more
		// intuitive result for typical brand colors (e.g. mint #f0fdf4 at
		// luminance ~0.96 is correctly classified as light).
		return $luminance > 0.5
			? 'rgba(0, 0, 0, 0.55)'   // light bg → subtle dark text
			: 'rgba(255, 255, 255, 0.65)'; // dark bg → subtle light text
	}

	/**
	 * Relative luminance of a #RRGGBB colour (WCAG formula), or null when the value is not a 6-digit hex.
	 *
	 * @param string $hex Colour.
	 * @return float|null
	 */
	public static function color_luminance( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return null;
		}
		$lum = 0.0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$c    = hexdec( substr( $hex, $i * 2, 2 ) ) / 255;
			$lum += $weight * ( $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
		}
		return $lum;
	}

	/**
	 * WCAG contrast ratio between two #RRGGBB colours (1 to 21); 0 when either is not a hex colour.
	 *
	 * @param string $a Colour.
	 * @param string $b Colour.
	 * @return float
	 */
	public static function contrast_ratio( $a, $b ) {
		$la = self::color_luminance( $a );
		$lb = self::color_luminance( $b );
		if ( null === $la || null === $lb ) {
			return 0.0;
		}
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * Text colour to put ON a brand colour (header, visitor bubble, buttons).
	 *
	 * White stays as long as it is readable (3:1, the WCAG floor for large text and icons);
	 * on a light brand colour (a pale cyan, a yellow, a gold) the text turns dark instead.
	 *
	 * @param string $bg_hex Brand colour.
	 * @return string #ffffff or a near-black.
	 */
	public static function text_on_color( $bg_hex ) {
		$white = self::contrast_ratio( '#ffffff', $bg_hex );
		if ( 0.0 === $white || $white >= 3 ) {
			return '#ffffff';
		}
		return '#0f172a';
	}

	/**
	 * A brand colour made readable as TEXT on a given background (outlined chips, links):
	 * the colour itself when it already reaches 4.5:1, otherwise the same hue darkened
	 * (light background) or lightened (dark background) just enough.
	 *
	 * @param string $color_hex Brand colour.
	 * @param string $bg_hex    Background it is written on.
	 * @return string #RRGGBB, or the input unchanged when it is not a hex colour.
	 */
	public static function readable_ink( $color_hex, $bg_hex ) {
		$bg_lum = self::color_luminance( $bg_hex );
		if ( null === $bg_lum || null === self::color_luminance( $color_hex ) ) {
			return (string) $color_hex;
		}
		$hex    = ltrim( (string) $color_hex, '#' );
		$rgb    = array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
		$target = $bg_lum > 0.5 ? 0 : 255;
		$out    = '#' . strtolower( $hex );
		for ( $step = 0; $step <= 20 && self::contrast_ratio( $out, $bg_hex ) < 4.5; $step++ ) {
			$t   = $step / 20;
			$out = sprintf(
				'#%02x%02x%02x',
				(int) round( $rgb[0] + ( $target - $rgb[0] ) * $t ),
				(int) round( $rgb[1] + ( $target - $rgb[1] ) * $t ),
				(int) round( $rgb[2] + ( $target - $rgb[2] ) * $t )
			);
		}
		return $out;
	}

	/**
	 * Footer text colour: the one saved on the Design page, or one readable on the background.
	 *
	 * @param string $bg_color Background colour.
	 * @return string CSS colour.
	 */
	private function resolve_footer_text_color( $bg_color ) {
		// Global manual override.
		$global_override = trim( (string) get_option( 'ecomai_footer_text_color', '' ) );
		if ( '' !== $global_override && preg_match( '/^#[0-9a-fA-F]{6}$/', $global_override ) ) {
			return $global_override;
		}
		// Dynamic luminance fallback.
		return self::compute_footer_text_color( $bg_color );
	}

	/**
	 * v2.7.2 — Allowlist for HTML in the "Powered by" footer text.
	 *
	 * Accepts simple inline tags so admins can add a clickable link to their
	 * own site, e.g. `Powered by <a href="https://example.com">Example</a>`.
	 * Allowlist is intentionally narrow: anchors (with `href`/`target`/`rel`/
	 * `title`/`class`), `<strong>`, `<em>`, `<br>`, `<span>` (for inline
	 * styling). NO `<script>`, `<iframe>`, `<style>`, no event handlers, no
	 * arbitrary attributes. The same allowlist is shared between save-time
	 * sanitization (`wp_kses` on POST input) and render-time output
	 * (`wp_kses` on the value before echoing to the page) so what the admin
	 * sees in the input is what the customer sees in the widget.
	 *
	 * @return array Allowlist suitable for wp_kses().
	 */
	public static function footer_html_allowlist() {
		return array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
				'title'  => true,
				'class'  => true,
			),
			'strong' => array(),
			'em'     => array(),
			'b'      => array(),
			'i'      => array(),
			'br'     => array(),
			'span'   => array(
				'class' => true,
			),
		);
	}

	/**
	 * Sanitise a "Powered by" footer text before it is saved.
	 *
	 * Shared by every save path so
	 * they cannot drift apart. Besides the HTML allowlist and the length
	 * cap, it protects emoji and other 4-byte UTF-8 characters: when the
	 * options table or the database connection is not utf8mb4 (for example
	 * `DB_CHARSET` set to `utf8mb3`, or an older `utf8` table), MySQL
	 * silently replaces each byte of such a character with `?`, so one
	 * emoji comes back as `????`. In that case the character is stored as
	 * a numeric HTML entity instead — plain ASCII, which every charset can
	 * hold and which renders identically because the footer is HTML.
	 *
	 * @param string $raw Unslashed admin input.
	 * @return string
	 */
	public static function sanitize_footer_text( $raw ) {
		$text = wp_kses( (string) $raw, self::footer_html_allowlist() );

		// Cut on characters, not bytes: a byte cut can split a multibyte
		// character and leave invalid UTF-8 that the database rejects.
		if ( function_exists( 'mb_substr' ) ) {
			$text = mb_substr( $text, 0, 500, 'UTF-8' );
		} elseif ( strlen( $text ) > 500 ) {
			$text = substr( $text, 0, 500 );
		}

		if ( ! self::options_table_stores_4byte() ) {
			$text = self::encode_4byte_chars( $text );
		}

		return $text;
	}

	/**
	 * Whether wp_options can round-trip 4-byte UTF-8 characters (emoji).
	 *
	 * Both the connection charset and the column charset must be utf8mb4.
	 *
	 * @return bool
	 */
	private static function options_table_stores_4byte() {
		global $wpdb;

		if ( 'utf8mb4' !== $wpdb->charset ) {
			return false;
		}

		$column_charset = $wpdb->get_col_charset( $wpdb->options, 'option_value' );

		return is_string( $column_charset ) && 'utf8mb4' === strtolower( $column_charset );
	}

	/**
	 * Replace every 4-byte UTF-8 character with its numeric HTML entity.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	public static function encode_4byte_chars( $text ) {
		$encoded = preg_replace_callback(
			'/[\x{10000}-\x{10FFFF}]/u',
			static function ( $m ) {
				$bytes = array_values( unpack( 'C*', $m[0] ) );
				$code  = ( ( $bytes[0] & 0x07 ) << 18 ) | ( ( $bytes[1] & 0x3F ) << 12 ) | ( ( $bytes[2] & 0x3F ) << 6 ) | ( $bytes[3] & 0x3F );
				return '&#x' . dechex( $code ) . ';';
			},
			(string) $text
		);

		// preg returns null on invalid UTF-8: keep the input untouched.
		return null === $encoded ? (string) $text : $encoded;
	}

	/**
	 * Hide charset damage in an already-saved footer text.
	 *
	 * A 4-byte character that went through a 3-byte (`utf8`/`utf8mb3`)
	 * database connection is stored as exactly four literal question
	 * marks — the original character is gone and cannot be restored. This
	 * removes that residue at render time without touching the saved
	 * option.
	 *
	 * It is deliberately narrow so real text is never altered: it only
	 * drops a run of question marks whose length is a multiple of four
	 * AND that stands alone as its own "word" (bounded by the start/end of
	 * the text, whitespace, or a tag). "Need help?", "Really??" and
	 * "What????" are left as they are.
	 *
	 * @param string $text Saved footer text (may contain allowlisted HTML).
	 * @return string
	 */
	public static function repair_footer_text( $text ) {
		$text = (string) $text;
		if ( false === strpos( $text, '????' ) ) {
			return $text;
		}

		$repaired = preg_replace( '/(?<![^\s>])(?:\?{4})+(?![^\s<])/', '', $text );
		if ( null === $repaired ) {
			return $text;
		}

		// Tidy the whitespace the removed token leaves behind.
		$repaired = preg_replace( '/[ \t]{2,}/', ' ', $repaired );
		$repaired = preg_replace( '/\s+(<\/[a-z]+>)/i', '$1', $repaired );

		return trim( $repaired );
	}

	/**
	 * The line telling visitors that they are talking to an AI, or '' when the site owner switched it off.
	 *
	 * On by default: since 2 August 2026 the EU AI Act (Article 50) requires that people are told they
	 * are interacting with an AI system, unless that is obvious. An empty saved text means the default
	 * sentence, in the visitor's language.
	 *
	 * @return string Plain text.
	 */
	public static function resolve_ai_notice() {
		if ( ! (int) get_option( 'ecomai_ai_notice_show', 1 ) ) {
			return '';
		}
		$text = trim( (string) get_option( 'ecomai_ai_notice_text', '' ) );
		return '' !== $text ? $text : self::default_ai_notice();
	}

	/**
	 * The line shown only to shop staff (manage_woocommerce) in the chat: the assistant shows staff
	 * any order from its number alone, which looks like a leak to an owner testing their own shop.
	 * Customers never see it. Empty for everyone else, or when order lookups are off.
	 *
	 * @return string Plain text.
	 */
	public static function staff_note() {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_woocommerce' ) || ! (int) get_option( 'ecomai_order_agent_enabled', 1 ) ) {
			return '';
		}
		/**
		 * The staff-only line in the chat ('' hides it).
		 *
		 * @param string $text The default sentence, translated.
		 */
		return (string) apply_filters( 'ecomai_staff_note', __( 'Only you see this: you are signed in as shop staff, so the assistant shows you any order from its number. Customers must also give the e-mail address used for the order.', 'neoadaptive-ai-support' ) );
	}

	/**
	 * The default AI notice, translated.
	 *
	 * @return string
	 */
	public static function default_ai_notice() {
		return __( 'You are chatting with an AI assistant. Answers can contain mistakes.', 'neoadaptive-ai-support' );
	}

	/**
	 * The "Powered by" line shown under the chat, or '' when switched off.
	 *
	 * The credit line is opt-in: nothing is shown unless the
	 * site owner switched it on (WordPress.org guideline 10).
	 *
	 * @return string
	 */
	private function resolve_powered_by() {
		$show = (int) get_option( 'ecomai_powered_by_show', 0 );
		$text = (string) get_option( 'ecomai_powered_by_text', 'Powered by NeoAdaptive AI Support' );
		$line = $show ? self::localize_default_footer( self::repair_footer_text( $text ) ) : '';
		/**
		 * The "Powered by" line shown under the floating and inline chats ('' hides it).
		 *
		 * @param string $line Line from the Design settings, '' when switched off.
		 */
		return (string) apply_filters( 'ecomai_powered_by_line', $line );
	}

	/**
	 * The credit line as the plugin wrote it (today's wording or the one from before the rename) is shown
	 * under the current name and in the site's language. A line the owner wrote themselves is left alone.
	 *
	 * @param string $text Stored footer text.
	 * @return string
	 */
	public static function localize_default_footer( $text ) {
		$plain = strtolower( trim( wp_strip_all_tags( (string) $text ) ) );
		if ( in_array( $plain, array( 'powered by neoadaptive ai support', 'powered by neoadaptive ai support for woocommerce' ), true ) || self::names_old_plugin( $text ) ) {
			return __( 'Powered by NeoAdaptive AI Support', 'neoadaptive-ai-support' );
		}
		return (string) $text;
	}

	/**
	 * Whether a footer line names this plugin under one of its old names.
	 *
	 * @param string $text Footer text (may hold a link).
	 * @return bool
	 */
	public static function names_old_plugin( $text ) {
		$plain = strtolower( wp_strip_all_tags( (string) $text ) . ' ' . (string) $text );
		return (bool) preg_match( '/\b(e-?commerce|woo-?commerce)[\s-]*ai[\s-]*assistant\b/', $plain );
	}

	private function chip_label( callable $text ) {
		$setting = (string) get_option( 'ecomai_response_language', 'auto' );
		$lang    = '';
		if ( 'auto' !== $setting && '' !== $setting ) {
			$lang = strtolower( substr( $setting, 0, 2 ) );
		} elseif ( ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
			$raw = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) );
			if ( preg_match( '/^([a-zA-Z]{2})/', $raw, $m ) ) {
				$lang = strtolower( $m[1] );
			}
		}
		if ( '' === $lang ) {
			$locale = function_exists( 'get_locale' ) ? get_locale() : 'en_US';
			$lang   = strtolower( substr( $locale, 0, 2 ) );
		}
		// Written in the customer's language when the plugin has a translation for it.
		$switched = ECOMAI_Core::switch_to_customer_locale( $lang );
		$out      = (string) $text();
		if ( $switched ) {
			restore_previous_locale();
		}
		return $out;
	}

	/**
	 * Detects current page context for AI enrichment.
	 *
	 * @return array
	 */
	private function get_page_context() {
		$context = array(
			'type'       => 'general',
			'product_id' => 0,
			'category'   => '',
			'page_title' => get_the_title(),
			'page_url'   => home_url( add_query_arg( null, null ) ),
		);

		if ( function_exists( 'is_product' ) && is_product() ) {
			global $post;
			$context['type']       = 'product';
			$context['product_id'] = $post ? $post->ID : 0;
		} elseif ( function_exists( 'is_product_category' ) && is_product_category() ) {
			$context['type']     = 'category';
			$context['category'] = get_queried_object() ? get_queried_object()->name : '';
		} elseif ( function_exists( 'is_cart' ) && is_cart() ) {
			$context['type'] = 'cart';
		} elseif ( function_exists( 'is_account_page' ) && is_account_page() ) {
			$context['type'] = 'account';
		}

		// Language version of the shop the visitor is on (WPML, Polylang): the reply is prepared in it.
		$lang = ECOMAI_Multilingual::current_language();
		if ( '' !== $lang ) {
			$context['lang'] = $lang;
		}

		return $context;
	}

	/**
	 * Determines whether the widget assets should be loaded on this request.
	 *
	 * @return bool
	 */
	private function should_load() {
		if ( is_admin() ) {
			return false;
		}

		// No AI connected yet: no chat, rather than one that cannot answer.
		$provider = (string) get_option( 'ecomai_provider', 'openai' );
		if ( isset( ECOMAI()->api ) && ! ECOMAI()->api->has_credentials( $provider ) && ! ECOMAI_API_Handler::demo_mode() ) {
			return false;
		}

		// v2.5.22 — Suppress the widget for users with manage_options (site
		// admins). When an admin browses the frontend while logged in, the
		// widget initialises, heartbeats run, and idle/close signals fire —
		// producing ghost session rows in the conversations list that have no
		// real customer behind them.  Admins don't need the live chatbot;
		// they can test via the preview shortcode on a dedicated page instead.
		//
		if ( current_user_can( 'manage_options' ) ) {
			// The setup guide's "Open my shop and try it" (ecomai_try) and the Dashboard preview
			// (ecomai_preview) ask for the chat on purpose. Only what is shown changes, so no nonce.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['ecomai_try'] ) || isset( $_GET['ecomai_preview'] ) ) {
				return true;
			}
			/**
			 * Whether to show the widget to an administrator on this page.
			 *
			 * @param bool $show False.
			 */
			return (bool) apply_filters( 'ecomai_show_widget_to_admin', ECOMAI_API_Handler::demo_mode() ); // The Live Preview is visited signed in as an administrator.
		}

		// v2.8.44 — Skip checkout if admin opted out via the "Show on
		// Checkout" toggle (Settings → Behavior → Features). New option
		// `ecomai_show_on_checkout` follows the standard ON=show / OFF=hide
		// semantic; the inverted-semantic legacy `ecomai_disable_on_checkout`
		// option was retired and migrated by `ECOMAI_Core::set_default_options()`.
		// Default 1 = show widget on checkout (most stores want the chat
		// available there).
		if ( ! get_option( 'ecomai_show_on_checkout', 1 ) ) {
			if ( function_exists( 'is_checkout' ) && is_checkout() ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the floating chat was drawn on this page.
	 *
	 * @var bool
	 */
	private $floating_drawn = false;

	/**
	 * The floating chat's script and settings are queued when the page starts, before it is known
	 * whether the chat will be drawn (on every page, or only where its shortcode is). A page where
	 * it was not drawn (the setting "on all pages" off, or a page that hides it) does not load the
	 * script, which would find nothing to run. Inline chats have their own.
	 *
	 * @return void
	 */
	public function drop_unused_script() {
		/**
		 * Whether to keep the floating chat script on a page where the chat was not drawn
		 * (a theme that draws it later than the footer, for example).
		 *
		 * @param bool $keep Default false.
		 */
		if ( $this->floating_drawn || ! wp_script_is( 'ecomai-chat', 'enqueued' ) || apply_filters( 'ecomai_keep_chat_script', false ) ) {
			return;
		}
		wp_dequeue_script( 'ecomai-chat' );
	}

	/**
	 * Auto-injects the widget in the footer when the global injection setting is on.
	 */
	public function maybe_inject_global_widget() {
		// Default to injecting globally — only skip if explicitly set to '0'.
		$inject = get_option( 'ecomai_inject_globally' );
		if ( $inject === '0' ) {
			return;
		}

		// Allow pages with inline shortcode to hide the floating widget.
		if ( ! apply_filters( 'ecomai_should_inject_global_widget', true ) ) {
			return;
		}

		if ( ! $this->should_load() ) {
			return;
		}
		$this->render_widget();
	}

	/**
	 * Shortcode handler.
	 *
	 * Supports two modes:
	 * 1. Floating widget (default): [ecomai_chatbot]
	 * 2. Inline chat (for dedicated pages): [ecomai_chatbot mode="inline"]
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		// Normalize attributes to lowercase.
		$atts = shortcode_atts( array(
			'mode'             => 'floating', // 'floating' or 'inline'
			'hide_widget'      => 'no',       // 'yes' to hide global floating widget on this page
			'color'            => '',
			'secondary_color'  => '',
			'bg_color'         => '',
			'position'         => '',
			'theme'            => '',
			'size'             => '1.0',
			'width'            => '',
			'height'           => '',
		), $atts, 'ecomai_chatbot' );

		// If mode is inline, render inline chat interface.
		if ( 'inline' === $atts['mode'] ) {
			// Hide global widget if requested.
			if ( 'yes' === $atts['hide_widget'] ) {
				add_filter( 'ecomai_should_inject_global_widget', '__return_false' );
			}

			ob_start();
			$this->render_inline_chat( $atts );
			return ob_get_clean();
		}

		// Default: floating widget mode.
		ob_start();
		$this->render_widget( $atts );
		return ob_get_clean();
	}

	/**
	 * Renders the chat widget HTML (floating widget mode).
	 *
	 * @param array $atts Optional shortcode attributes for customization.
	 */
	public function render_widget( $atts = array() ) {
		$template = ECOMAI_PLUGIN_DIR . 'templates/chat-widget.php';
		if ( file_exists( $template ) ) {
			$this->floating_drawn = true;
			// Expose config to template (pass attributes for shortcode customization).
			$config = $this->get_js_config( $atts );
			include $template;
		}
	}

	/**
	 * Renders inline chat interface for pages/posts (not floating).
	 *
	 * @param array $atts Shortcode attributes.
	 */
	public function render_inline_chat( $atts = array() ) {
		/**
		 * Template of the inline chat.
		 *
		 * @param string $template Template file.
		 * @param array  $atts     Shortcode attributes.
		 */
		$template = (string) apply_filters( 'ecomai_inline_chat_template', ECOMAI_PLUGIN_DIR . 'templates/chat-widget-inline.php', is_array( $atts ) ? $atts : array() );
		if ( file_exists( $template ) ) {
			$config = $this->get_js_config( $atts );

			// The inline widget takes its product tiles and day divider from
			// chat.css. That stylesheet is not enqueued for site admins (the
			// floating widget is hidden from them), so make sure it is there.
			if ( ! wp_style_is( 'ecomai-chat', 'enqueued' ) ) {
				wp_enqueue_style( 'ecomai-chat', (string) apply_filters( 'ecomai_chat_style_url', ECOMAI_PLUGIN_URL . 'public/assets/chat.css' ), array(), ecomai_get_asset_version() );
			}

			$width  = ! empty( $atts['width'] ) ? esc_attr( $atts['width'] ) : '100%';
			$height = ! empty( $atts['height'] ) ? esc_attr( $atts['height'] ) : '600px';

			include $template;
		}
	}

	/**
	 * Returns the average agent response time in seconds (cached for 5 min).
	 *
	 * @return int Seconds, or 0 if no data.
	 */
	private function get_avg_response_time() {
		$cached = get_transient( 'ecomai_avg_response_time' );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		// Bail if table doesn't exist yet.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return 0;
		}

		$avg = $wpdb->get_var( "SELECT AVG(response_time_seconds) FROM $table WHERE response_time_seconds IS NOT NULL" );
		$result = $avg ? round( (float) $avg ) : 0;

		set_transient( 'ecomai_avg_response_time', $result, 5 * MINUTE_IN_SECONDS );

		return $result;
	}
}
