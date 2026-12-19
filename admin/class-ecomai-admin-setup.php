<?php
/**
 * Setup guide: a card at the top of the Dashboard that walks a new shop
 * through five steps and reads the real state of each one, so it never says
 * "done" for something that is not.
 *
 *   1. Connect the AI            a key is saved for the provider in use
 *   2. Match your brand          the widget colour (and avatar) were chosen
 *   3. Teach it your shop        the knowledge base has something in it
 *   4. Try the chat              the admin opened the shop to test, or a conversation exists
 *   5. Go live                   the chat is shown on the site and can answer
 *
 * Each step has its action in the card (key field, "use my site's colour",
 * key pages to add, link to the shop, switch). The card goes away when the
 * five steps are done or when the admin hides it (Dashboard → it can be shown
 * again from the same place with ?ecomai_setup=show).
 *
 * Other code can add actions to a step through the filter `ecomai_setup_step_extra`,
 * print a block at the
 * bottom of the card (action `ecomai_setup_card_footer`) and act after each successful
 * click of the card (action `ecomai_setup_action_done`). Fields printed with a
 * `data-setup-field` attribute and a name are sent with every click (a checkbox as 1 / 0).
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Setup guide.
 */
class ECOMAI_Admin_Setup {

	/**
	 * Words of the pages worth teaching first (delivery, returns, FAQ, contact…), in titles and addresses.
	 */
	const PAGE_NEEDLES = '/(livraison|shipping|delivery|exp[eé]di|retour|return|refund|rembours|faq|questions|contact|about|propos|qui-sommes|cgv|terms|conditions|garantie|warranty|paiement|payment|taille|size)/i';

	const DEFAULT_COLOR = '#6366f1';

	/**
	 * Hooks.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_setup_action', array( $this, 'ajax_action' ) );
	}

	/* ------------------------------------------------------------------
	 * State
	 * ---------------------------------------------------------------- */

	/**
	 * Provider that really runs.
	 *
	 * @return string
	 */
	private static function provider() {
		$provider = (string) get_option( 'ecomai_provider', 'openai' );
		return in_array( $provider, ECOMAI_API_Handler::providers(), true ) ? $provider : 'openai';
	}

	/**
	 * Colour and logo found on the site, to propose for the widget.
	 *
	 * @return array array( 'color' => '#rrggbb' or '', 'logo' => url or '', 'source' => text ).
	 */
	public static function detect_brand() {
		$color  = '';
		$source = '';

		// Block themes and themes with a palette: the colour named primary / accent / brand.
		if ( function_exists( 'wp_get_global_settings' ) ) {
			$palettes = wp_get_global_settings( array( 'color', 'palette' ) );
			foreach ( array( 'theme', 'custom' ) as $origin ) {
				if ( $color || empty( $palettes[ $origin ] ) || ! is_array( $palettes[ $origin ] ) ) {
					continue;
				}
				foreach ( array( 'primary', 'accent', 'brand', 'accent-1', 'vivid-cyan-blue' ) as $slug ) {
					foreach ( $palettes[ $origin ] as $entry ) {
						if ( isset( $entry['slug'], $entry['color'] ) && $slug === $entry['slug'] && sanitize_hex_color( $entry['color'] ) && 'vivid-cyan-blue' !== $slug ) {
							$color  = sanitize_hex_color( $entry['color'] );
							$source = __( 'your theme', 'neoadaptive-ai-support' );
							break 3;
						}
					}
				}
			}
		}
		// Classic themes: the usual customizer settings.
		if ( ! $color ) {
			foreach ( array( 'accent_color', 'primary_color', 'link_color', 'storefront_accent_color', 'storefront_button_background_color', 'header_textcolor' ) as $mod ) {
				$value = get_theme_mod( $mod );
				$value = is_string( $value ) && '' !== $value ? sanitize_hex_color( '#' . ltrim( $value, '#' ) ) : '';
				if ( $value && 'header_textcolor' !== $mod ) {
					$color  = $value;
					$source = __( 'your theme', 'neoadaptive-ai-support' );
					break;
				}
			}
		}
		// WooCommerce: the colour of the shop's e-mails, when it was changed.
		if ( ! $color ) {
			$value = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color', '' ) );
			if ( $value && ! in_array( strtolower( $value ), array( '#7f54b3', '#720eec', '#96588a', '#8526ff' ), true ) ) {
				$color  = $value;
				$source = __( 'your shop e-mails', 'neoadaptive-ai-support' );
			}
		}
		// Too light to carry white text on a button: not usable as the widget colour.
		if ( $color && self::luminance( $color ) > 0.7 ) {
			$color = '';
		}

		$logo    = '';
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		if ( $logo_id ) {
			$logo = (string) wp_get_attachment_image_url( $logo_id, 'thumbnail' );
		}
		if ( ! $logo && has_site_icon() ) {
			$logo = (string) get_site_icon_url( 192 );
		}

		return array(
			'color'  => (string) $color,
			'logo'   => $logo,
			'source' => $source,
		);
	}

	/**
	 * Relative luminance of a colour.
	 *
	 * @param string $hex Colour.
	 * @return float
	 */
	private static function luminance( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$c = array();
		foreach ( array( 0, 2, 4 ) as $i ) {
			$v   = hexdec( substr( $hex, $i, 2 ) ) / 255;
			$c[] = $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
	}

	/**
	 * Pages worth teaching first (delivery, returns, FAQ, contact…), not yet in the knowledge base.
	 *
	 * @param int $limit How many.
	 * @return array List of array( 'post_id', 'title' ).
	 */
	public static function suggested_pages( $limit = 5 ) {
		$kb = ECOMAI()->knowledge;
		if ( ! $kb || ! method_exists( $kb, 'get_site_pages' ) ) {
			return array();
		}
		$needles = self::PAGE_NEEDLES;
		$out     = array();
		foreach ( $kb->get_site_pages() as $page ) {
			if ( empty( $page['post_id'] ) || empty( $page['excluded'] ) ) {
				continue; // only pages that are known but not active.
			}
			$title = isset( $page['title'] ) ? (string) $page['title'] : '';
			$link  = isset( $page['permalink'] ) ? (string) $page['permalink'] : '';
			if ( preg_match( $needles, remove_accents( $title ) . ' ' . $link ) ) {
				$out[] = array(
					'post_id' => (int) $page['post_id'],
					'title'   => $title,
				);
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * True when the knowledge base holds something.
	 *
	 * @return bool
	 */
	private static function has_knowledge() {
		if ( '' !== trim( (string) get_option( 'ecomai_base_knowledge', '' ) ) ) {
			return true;
		}
		foreach ( array( 'ecomai_knowledge_snippets', 'ecomai_knowledge_documents' ) as $option ) {
			$value = get_option( $option, array() );
			$value = is_string( $value ) ? json_decode( $value, true ) : $value;
			if ( is_array( $value ) && $value ) {
				return true;
			}
		}
		$kb = ECOMAI()->knowledge;
		if ( $kb && method_exists( $kb, 'get_site_pages' ) ) {
			foreach ( $kb->get_site_pages() as $page ) {
				// A page counts once it gives the assistant some text: the shop page alone is
				// only a link to the product list, which the assistant has anyway.
				if ( empty( $page['excluded'] ) && ! empty( $page['chars'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The five steps and whether each is done.
	 *
	 * @return array key => bool.
	 */
	public static function state() {
		$has_key = ECOMAI()->api->has_credentials( self::provider() );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table; one cheap existence check on the Dashboard.
		$total = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}ecomai_conversations WHERE message_count > 0 LIMIT 1" );
		return array(
			'ai'        => $has_key,
			'brand'     => (bool) get_option( 'ecomai_setup_brand_done' ) || strtolower( (string) get_option( 'ecomai_primary_color', self::DEFAULT_COLOR ) ) !== self::DEFAULT_COLOR,
			'knowledge' => self::has_knowledge(),
			'test'      => (bool) get_option( 'ecomai_setup_tested' ) || $total > 0,
			// The chat shows on every page as soon as the AI is connected, unless it was switched off.
			'live'      => $has_key && (bool) get_option( 'ecomai_inject_globally', 1 ),
		);
	}

	/* ------------------------------------------------------------------
	 * Actions
	 * ---------------------------------------------------------------- */

	/**
	 * One endpoint for the card's buttons.
	 */
	public function ajax_action() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';

		switch ( $do ) {
			case 'connect':
				$key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
				if ( '' === $key ) {
					wp_send_json_error( array( 'message' => __( 'Paste your API key first.', 'neoadaptive-ai-support' ) ) );
				}
				$provider = self::provider();
				$previous = ECOMAI()->api->get_own_api_key( $provider );
				ECOMAI()->api->save_api_key( $provider, $key );
				$result = ECOMAI()->api->test_connection( $provider );
				if ( is_wp_error( $result ) ) {
					// A key that does not work is not kept: the step stays to do.
					ECOMAI()->api->save_api_key( $provider, (string) $previous );
					/* translators: %s: error returned by the AI provider */
					wp_send_json_error( array( 'message' => sprintf( __( 'The key was refused: %s', 'neoadaptive-ai-support' ), $result->get_error_message() ) ) );
				}
				update_option( 'ecomai_provider', $provider );
				break;

			case 'brand':
				$brand = self::detect_brand();
				$color = isset( $_POST['color'] ) ? sanitize_hex_color( wp_unslash( $_POST['color'] ) ) : '';
				$color = $color ? $color : $brand['color'];
				if ( $color ) {
					update_option( 'ecomai_primary_color', $color );
				}
				if ( ! empty( $_POST['use_logo'] ) && $brand['logo'] ) {
					update_option( 'ecomai_avatar_type', 'image' );
					update_option( 'ecomai_avatar_url', esc_url_raw( $brand['logo'] ) );
				}
				update_option( 'ecomai_setup_brand_done', 1, false );
				break;

			case 'brand_keep':
				update_option( 'ecomai_setup_brand_done', 1, false );
				break;

			case 'pages':
				$ids   = isset( $_POST['pages'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['pages'] ) ) ) : array();
				$kb    = ECOMAI()->knowledge;
				$added = 0;
				$error = '';
				foreach ( $ids as $id ) {
					$r = $kb->toggle_site_page_exclude( $id, false );
					if ( is_wp_error( $r ) ) {
						$error = $r->get_error_message();
						break;
					}
					$added += $r ? 1 : 0;
				}
				if ( ! $added ) {
					wp_send_json_error( array( 'message' => $error ? $error : __( 'Choose at least one page.', 'neoadaptive-ai-support' ) ) );
				}
				break;

			case 'scan':
				$scan = ECOMAI()->knowledge->sync_site_pages();
				if ( ! self::suggested_pages() && ! empty( $scan['partial'] ) ) {
					// The scan stops after a while on a slow site; the next one carries on.
					wp_send_json_error( array( 'message' => __( 'Not every page of your site was read yet. Look again to continue.', 'neoadaptive-ai-support' ), 'info' => 1 ) );
				}
				if ( ! self::suggested_pages() ) {
					// Say what was found, or the button seems to do nothing. A matching page that is
					// still a draft (WooCommerce creates its returns policy as one) is worth naming.
					$drafts = get_posts(
						array(
							'post_type'      => 'page',
							'post_status'    => 'draft',
							'posts_per_page' => 20,
							'no_found_rows'  => true,
						)
					);
					foreach ( $drafts as $draft ) {
						if ( preg_match( self::PAGE_NEEDLES, remove_accents( $draft->post_title ) . ' ' . $draft->post_name ) ) {
							wp_send_json_error(
								array(
									'message' => sprintf(
										/* translators: %s: page title */
										__( 'Your page "%s" is still a draft. Check that its text fits your shop, publish it, then look again. Or write the answers yourself in the Knowledge Base.', 'neoadaptive-ai-support' ),
										$draft->post_title
									),
									'info'    => 1,
								)
							);
						}
					}
					wp_send_json_error( array( 'message' => __( 'No page about delivery, returns or contact was found on your site. Write those answers in the Knowledge Base, or publish such a page and look again.', 'neoadaptive-ai-support' ), 'info' => 1 ) );
				}
				break;

			case 'tested':
				update_option( 'ecomai_setup_tested', 1, false );
				break;

			case 'live':
				update_option( 'ecomai_inject_globally', 1 );
				break;

			case 'hide':
				update_option( 'ecomai_setup_hidden', 1, false );
				break;

			default:
				/**
				 * Runs the action of a step added through the filter ecomai_setup_step_extra.
				 *
				 * @param bool   $handled True once a listener has run the action (it answers with wp_send_json_error() to refuse).
				 * @param string $do      The action.
				 */
				if ( '' !== $do && true === apply_filters( 'ecomai_setup_custom_action', false, $do ) ) {
					break;
				}
				wp_send_json_error( array( 'message' => __( 'Unknown action.', 'neoadaptive-ai-support' ) ) );
		}

		/**
		 * After a successful click of the setup guide (nonce and manage_options already checked).
		 *
		 * @param string $do The action: connect, brand, brand_keep, pages, scan, tested, live, hide or one added through the filter.
		 */
		do_action( 'ecomai_setup_action_done', $do );

		ob_start();
		self::render_card( true );
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	/* ------------------------------------------------------------------
	 * Card
	 * ---------------------------------------------------------------- */

	/**
	 * Prints the card (Dashboard view). Nothing when the setup is finished or hidden.
	 *
	 * @param bool $inner_only Only the inside (after an action).
	 */
	public static function render_card( $inner_only = false ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( isset( $_GET['ecomai_setup'] ) && 'show' === $_GET['ecomai_setup'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows the card again.
			delete_option( 'ecomai_setup_hidden' );
		}
		$state = self::state();
		// A shop that already runs (key saved and real conversations) when the guide first appears,
		// after an update, does not need it: it is hidden, and ?ecomai_setup=show brings it back.
		if ( false === get_option( 'ecomai_setup_started', false ) ) {
			update_option( 'ecomai_setup_started', 1, false );
			if ( $state['ai'] && $state['test'] && ! get_option( 'ecomai_setup_tested' ) ) {
				update_option( 'ecomai_setup_hidden', 1, false );
			}
		}
		$done  = count( array_filter( $state ) );
		$all   = count( $state ) === $done;
		if ( get_option( 'ecomai_setup_hidden' ) || ( $all && ! $inner_only ) ) {
			return;
		}

		$brand   = self::detect_brand();
		$current = (string) get_option( 'ecomai_primary_color', self::DEFAULT_COLOR );
		$pages   = $state['knowledge'] ? array() : self::suggested_pages();
		$next    = '';
		foreach ( $state as $key => $ok ) {
			if ( ! $ok ) {
				$next = $key;
				break;
			}
		}
		$steps = array(
			'ai'        => array( __( 'Connect the AI', 'neoadaptive-ai-support' ), __( 'The assistant answers with an AI model. It needs the API key of your AI provider (OpenAI unless you chose another).', 'neoadaptive-ai-support' ) ),
			'brand'     => array( __( 'Match your brand', 'neoadaptive-ai-support' ), __( 'Give the chat your colour and your logo.', 'neoadaptive-ai-support' ) ),
			'knowledge' => array( __( 'Teach it your shop', 'neoadaptive-ai-support' ), __( 'Add the pages customers ask about: delivery, returns, contact.', 'neoadaptive-ai-support' ) ),
			'test'      => array( __( 'Try the chat', 'neoadaptive-ai-support' ), __( 'Ask it a question the way a customer would.', 'neoadaptive-ai-support' ) ),
			'live'      => array( __( 'Go live', 'neoadaptive-ai-support' ), __( 'Show the chat to your visitors.', 'neoadaptive-ai-support' ) ),
		);

		if ( ! $inner_only ) {
			echo '<section class="ecomai-setup" id="ecomai-setup" aria-labelledby="ecomai-setup-title" data-error-text="' . esc_attr__( 'Something went wrong. Please try again.', 'neoadaptive-ai-support' ) . '">';
		}
		?>
		<header class="ecomai-setup-head">
			<div>
				<h2 id="ecomai-setup-title"><?php echo $all ? esc_html__( 'Setup complete', 'neoadaptive-ai-support' ) : esc_html__( 'Set up your assistant', 'neoadaptive-ai-support' ); ?></h2>
				<p>
					<?php
					/* translators: 1: steps done, 2: total steps */
					echo esc_html( sprintf( __( '%1$d of %2$d steps done', 'neoadaptive-ai-support' ), $done, count( $state ) ) );
					?>
				</p>
			</div>
			<div class="ecomai-setup-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo (int) count( $state ); ?>" aria-valuenow="<?php echo (int) $done; ?>"><span style="width:<?php echo (int) round( 100 * $done / count( $state ) ); ?>%"></span></div>
			<button type="button" class="ecomai-btn ecomai-btn-ghost ecomai-btn-xs" data-setup-do="hide"><?php echo $all ? esc_html__( 'Close', 'neoadaptive-ai-support' ) : esc_html__( 'Hide for now', 'neoadaptive-ai-support' ); ?></button>
		</header>
		<p class="ecomai-setup-msg" role="status" aria-live="polite" hidden></p>
		<ol class="ecomai-setup-steps">
			<?php foreach ( $steps as $key => $step ) : ?>
				<li class="ecomai-setup-step<?php echo $state[ $key ] ? ' is-done' : ''; ?><?php echo $next === $key ? ' is-next' : ''; ?>">
					<span class="ecomai-setup-mark" aria-hidden="true"><?php echo $state[ $key ] ? '✓' : ''; ?></span>
					<div class="ecomai-setup-body">
						<h3><?php echo esc_html( $step[0] ); ?> <?php if ( $state[ $key ] ) : ?><span class="ecomai-setup-done"><?php esc_html_e( 'Done', 'neoadaptive-ai-support' ); ?></span><?php endif; ?></h3>
						<?php if ( ! $state[ $key ] ) : ?>
							<p><?php echo esc_html( $step[1] ); ?></p>
							<div class="ecomai-setup-act">
								<?php
								switch ( $key ) {
									case 'ai':
										?>
										<label class="screen-reader-text" for="ecomai-setup-key"><?php esc_html_e( 'API key', 'neoadaptive-ai-support' ); ?></label>
										<input type="password" id="ecomai-setup-key" class="ecomai-input" placeholder="sk-…" autocomplete="off" spellcheck="false">
										<button type="button" class="ecomai-btn ecomai-btn-primary" data-setup-do="connect"><?php esc_html_e( 'Save and test', 'neoadaptive-ai-support' ); ?></button>
										<a href="<?php echo esc_url( 'openai' === self::provider() ? 'https://platform.openai.com/api-keys' : admin_url( 'admin.php?page=ecomai-settings-api' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Where do I find my key?', 'neoadaptive-ai-support' ); ?></a>
										<?php
										break;
									case 'brand':
										if ( $brand['color'] || $brand['logo'] ) {
											if ( $brand['color'] ) {
												echo '<span class="ecomai-setup-swatch" style="background:' . esc_attr( $brand['color'] ) . '"></span><span>';
												/* translators: 1: colour code, 2: where it was found (your theme, your shop e-mails) */
												echo esc_html( sprintf( __( '%1$s, found in %2$s', 'neoadaptive-ai-support' ), $brand['color'], $brand['source'] ) );
												echo '</span><input type="hidden" id="ecomai-setup-color" value="' . esc_attr( $brand['color'] ) . '">';
											}
											if ( $brand['logo'] ) {
												echo '<label class="ecomai-setup-logo"><input type="checkbox" id="ecomai-setup-logo" checked> <img src="' . esc_url( $brand['logo'] ) . '" alt=""> ' . esc_html__( 'Use my logo as the chat picture', 'neoadaptive-ai-support' ) . '</label>';
											}
											echo '<button type="button" class="ecomai-btn ecomai-btn-primary" data-setup-do="brand">' . esc_html__( 'Use these', 'neoadaptive-ai-support' ) . '</button>';
										} else {
											echo '<span class="ecomai-setup-swatch" style="background:' . esc_attr( $current ) . '"></span><span>' . esc_html__( 'No brand colour was found on your site. The chat uses this one.', 'neoadaptive-ai-support' ) . '</span>';
											echo '<button type="button" class="ecomai-btn ecomai-btn-primary" data-setup-do="brand_keep">' . esc_html__( 'Keep it', 'neoadaptive-ai-support' ) . '</button>';
										}
										echo '<a href="' . esc_url( admin_url( 'admin.php?page=ecomai-settings-design' ) ) . '">' . esc_html__( 'Choose in Design', 'neoadaptive-ai-support' ) . '</a>';
										break;
									case 'knowledge':
										if ( $pages ) {
											echo '<fieldset class="ecomai-setup-pages"><legend class="screen-reader-text">' . esc_html__( 'Pages to add', 'neoadaptive-ai-support' ) . '</legend>';
											foreach ( $pages as $page ) {
												echo '<label><input type="checkbox" name="ecomai-setup-page" value="' . (int) $page['post_id'] . '" checked> ' . esc_html( $page['title'] ) . '</label>';
											}
											echo '</fieldset><button type="button" class="ecomai-btn ecomai-btn-primary" data-setup-do="pages">' . esc_html__( 'Add these pages', 'neoadaptive-ai-support' ) . '</button>';
										} else {
											echo '<button type="button" class="ecomai-btn ecomai-btn-secondary" data-setup-do="scan">' . esc_html__( 'Look for my pages', 'neoadaptive-ai-support' ) . '</button>';
										}
										echo '<a href="' . esc_url( admin_url( 'admin.php?page=ecomai-knowledge-base' ) ) . '">' . esc_html__( 'Open the Knowledge Base', 'neoadaptive-ai-support' ) . '</a>';
										break;
									case 'test':
										echo '<a class="ecomai-btn ecomai-btn-primary" href="' . esc_url( add_query_arg( 'ecomai_try', '1', home_url( '/' ) ) ) . '" target="_blank" rel="noopener" data-setup-do="tested" data-setup-follow="1">' . esc_html__( 'Open my shop and try it', 'neoadaptive-ai-support' ) . '</a>';
										if ( ! $state['ai'] ) {
											echo '<span>' . esc_html__( 'Connect the AI first: without a key the chat cannot answer.', 'neoadaptive-ai-support' ) . '</span>';
										} else {
											echo '<span>' . esc_html__( 'Signed in as an administrator, you see the chat only through this button. Visitors see it on every page.', 'neoadaptive-ai-support' ) . '</span>';
										}
										break;
									case 'live':
										if ( ! $state['ai'] ) {
											echo '<span>' . esc_html__( 'Connect the AI first.', 'neoadaptive-ai-support' ) . '</span>';
										} else {
											echo '<button type="button" class="ecomai-btn ecomai-btn-primary" data-setup-do="live">' . esc_html__( 'Show the chat on my site', 'neoadaptive-ai-support' ) . '</button>';
										}
										break;
								}
								/**
								 * Extra actions of a setup step (HTML, already escaped).
								 *
								 * @param string $html  HTML.
								 * @param string $key   Step: ai, brand, knowledge, test, live.
								 * @param array  $state Steps done.
								 */
								echo wp_kses( apply_filters( 'ecomai_setup_step_extra', '', $key, $state ), ECOMAI_Assets::allowed_html() );
								?>
							</div>
						<?php endif; ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
		/**
		 * Block at the bottom of the card. The callback prints escaped HTML.
		 *
		 * @param array $state Steps done.
		 */
		do_action( 'ecomai_setup_card_footer', $state );
		if ( ! $inner_only ) {
			echo '</section>';
			self::print_assets();
		}
	}

	/**
	 * Styles and script of the card (Dashboard only, so inline).
	 */
	private static function print_assets() {
		ECOMAI_Assets::print_style_file( 'ecomai-setup-card', 'admin/assets/views/setup-card.css' );
		ECOMAI_Assets::print_script_file( 'ecomai-setup-card', 'admin/assets/views/setup-card.js' );
	}
}
