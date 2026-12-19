<?php
/**
 * Admin panel class.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Determine whether a conversation row should be considered "freshly active"
 * (a real person sitting at an open tab) versus a stale `status='active'` row
 * where the customer already closed the tab.
 *
 * Strict presence rule:
 * - If the row has a `user_presence_at` heartbeat value (modern widget), the
 *   conversation is fresh only if the heartbeat is within $threshold_seconds
 *   AND `user_presence` is 'online'. `updated_at` is NOT a presence signal.
 * - Legacy rows (no presence column) fall back to a 5-minute `updated_at`
 *   window until they age out via `close_inactive_conversations()`.
 *
 * Defined at module scope (outside the class) so it can be shared between
 * the PHP-rendered conversations view and the AJAX polling refresh endpoint
 * (`ajax_refresh_conversations_table`). Without a shared helper the polling
 * endpoint silently overwrites the initial correct "Idle" badges every 5s.
 *
 * @param array|object $c Conversation row (array from view, object from $wpdb).
 * @param int          $threshold_seconds Presence freshness threshold in seconds. Default 90.
 * @return bool
 */
if ( ! function_exists( 'ecomai_is_conversation_fresh' ) ) {
	function ecomai_is_conversation_fresh( $c, $threshold_seconds = 90 ) {
		// Normalize to array access regardless of input shape.
		if ( is_object( $c ) ) {
			$c = (array) $c;
		}
		if ( empty( $c['status'] ) || 'active' !== $c['status'] ) {
			return false;
		}

		// user_presence_at and updated_at are written on the site's clock (current_time( 'mysql' )).
		$site_ts = static function ( $raw ) {
			if ( ! $raw ) {
				return 0;
			}
			try {
				return ( new DateTime( (string) $raw, wp_timezone() ) )->getTimestamp();
			} catch ( Exception $e ) {
				return 0;
			}
		};
		$presence_raw = $c['user_presence_at'] ?? '';
		$presence_ts  = $site_ts( $presence_raw );

		// Modern widget with presence tracking — strict.
		if ( $presence_ts > 0 ) {
			$threshold_ts   = time() - (int) $threshold_seconds;
			$presence_state = $c['user_presence'] ?? '';
			return $presence_ts >= $threshold_ts && 'online' === $presence_state;
		}

		// Legacy fallback for rows that predate presence tracking.
		$updated_raw = $c['updated_at'] ?? '';
		$updated_ts  = $site_ts( $updated_raw );
		return $updated_ts && $updated_ts >= ( time() - 300 );
	}
}

/**
 * Class ECOMAI_Admin
 *
 * Registers admin menus, handles AJAX, and renders admin views.
 */
class ECOMAI_Admin {

	/** Admin page slug. */
	const PAGE_SLUG = 'ecomai-dashboard';

	/**
	 * AJAX handlers by subject (admin/class-ecomai-admin-*-actions.php and -conversation-list.php).
	 *
	 * @var array<string,object>
	 */
	private $actions = array();

	/**
	 * Constructor — registers hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// v2.8.9 — Plugin row links on the WP Plugins page
		// (wp-admin/plugins.php). Two filters, two layers:
		//
		// (a) plugin_action_links_{basename} → adds "Settings" only,
		//     prepended BEFORE the WordPress-default Deactivate link.
		//     Per WP convention (matches WooCommerce, Yoast, Contact Form 7,
		//     Elementor) the action-links area holds the primary call-to-
		//     action only; supporting links go in the meta row below.
		//
		// (b) plugin_row_meta → adds "Docs | Support" to the
		//     meta row alongside the WordPress-rendered "Version X.Y.Z |
		//     By Author | Visit plugin site". Matches WooCommerce's own
		//     row layout: action links under the name (Settings | Deactivate),
		//     meta links in the description (Version | By | View details |
		//     Docs | Community support).
		//
		// Pre-v2.8.9 all 4 links lived in the action area, which crowded
		// the action row and broke the WP convention.
		add_filter(
			'plugin_action_links_' . plugin_basename( ECOMAI_PLUGIN_FILE ),
			array( $this, 'add_plugin_action_links' )
		);
		add_filter( 'plugin_row_meta', array( $this, 'add_plugin_row_meta' ), 10, 2 );

		// Full-screen takeover: add body class on plugin pages
		// and suppress WordPress admin notices inside the plugin shell.
		add_filter( 'admin_body_class', array( $this, 'filter_admin_body_class' ) );
		add_action( 'admin_init', array( $this, 'handle_focus_mode_toggle' ) );
		add_action( 'admin_init', array( $this, 'redirect_staff_to_conversations' ) );
		add_action( 'in_admin_header', array( $this, 'suppress_admin_notices' ), 999 );

		// Inline CSS on every admin page that hides the WP sidebar flyout
		// for the AI Assistant menu entry (admin.css itself only loads on
		// plugin pages, so we need a tiny always-on stylesheet for the
		// flyout hide to apply on non-plugin pages too).
		add_action( 'admin_head', array( $this, 'print_sidebar_flyout_css' ) );

		// AJAX handlers, one object per subject (each registers its own actions).
		$this->actions = array(
			'settings'      => new ECOMAI_Admin_Settings_Actions(),
			'provider'      => new ECOMAI_Admin_Provider_Actions(),
			'dashboard'     => new ECOMAI_Admin_Dashboard_Actions(),
			'knowledge'     => new ECOMAI_Admin_Knowledge_Actions(),
			'conversations' => new ECOMAI_Admin_Conversation_List(),
			'agent'         => new ECOMAI_Admin_Conversation_Actions(),
			'canned'        => new ECOMAI_Admin_Canned_Actions(),
		);
	}

	/**
	 * Check if the current user can handle conversations.
	 *
	 * Returns true for administrators (manage_options) and for users
	 * with the ecomai_handle_conversations capability.
	 *
	 * @return bool
	 */
	public static function can_handle_conversations() {
		// Admins always pass through.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		// Capability gate first.
		if ( ! current_user_can( 'ecomai_handle_conversations' ) ) {
			return false;
		}
		/**
		 * Whether a user with the capability may handle conversations now.
		 *
		 * @param bool $allowed Allowed.
		 */
		return (bool) apply_filters( 'ecomai_user_can_handle_conversations', true );
	}

	/**
	 * Shared provider catalog used by the setup guide, the AI Provider
	 * settings page, and anywhere else that needs brand icons, console URLs,
	 * or provider metadata. Single source of truth.
	 *
	 * @return array
	 */
	public static function get_providers_catalog() {
		$catalog = array(
			'openai'    => array(
				'label'       => 'OpenAI',
				'description' => __( 'GPT-6 Luna, Terra and Sol models', 'neoadaptive-ai-support' ),
				'color'       => '#10A37F',
				'console_url' => 'https://platform.openai.com/api-keys',
				'icon'        => '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/><path d="M19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z"/></svg>',
			),
			'gemini'    => array(
				'label'       => 'Google Gemini',
				'description' => __( 'Gemini Flash, Pro, and Flash-Lite models', 'neoadaptive-ai-support' ),
				'color'       => '#4285F4',
				'console_url' => 'https://aistudio.google.com/apikey',
				'icon'        => '<svg width="32" height="32" viewBox="0 0 24 24" aria-hidden="true"><defs><linearGradient id="ecomai-gemini-g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#4285F4"/><stop offset="0.5" stop-color="#9b72cb"/><stop offset="1" stop-color="#d96570"/></linearGradient></defs><path fill="url(#ecomai-gemini-g)" d="M12 1.5c0 3.59 1.05 6.49 3.15 8.7 2.1 2.2 4.98 3.3 8.35 3.3-3.5 0-6.42 1.07-8.52 3.2-2.1 2.14-3.08 5.05-2.98 8.8 0-3.64-.98-6.55-2.95-8.7C7.08 14.65 4.14 13.5 0 13.5c3.86 0 6.75-1.1 8.88-3.3 2.13-2.22 3.12-5.12 3.12-8.7Z"/></svg>',
			),
			'deepseek'  => array(
				'label'       => 'DeepSeek',
				'description' => __( 'DeepSeek Flash and Pro models', 'neoadaptive-ai-support' ),
				'color'       => '#4D6BFE',
				'console_url' => 'https://platform.deepseek.com/api_keys',
				// DeepSeek whale silhouette: rounded body on the left, split tail flukes on the right, white eye dot.
				'icon'        => '<svg width="32" height="32" viewBox="0 0 48 32" fill="currentColor" aria-hidden="true"><path d="M2 16C2 9 10 5 18 5C29 5 36 10 38 15L46 8L43 16L46 24L38 17C36 22 29 27 18 27C10 27 2 23 2 16Z"/><circle cx="10.5" cy="13" r="1.7" fill="#ffffff"/></svg>',
			),
		);
		if ( ECOMAI_API_Handler::wp_ai_available() ) {
			$catalog[ ECOMAI_API_Handler::WP_AI ] = array(
				'label'       => __( 'WordPress AI', 'neoadaptive-ai-support' ),
				'description' => __( 'Any AI provider connected in Settings > Connectors', 'neoadaptive-ai-support' ),
				'color'       => '#3858E9',
				'console_url' => admin_url( 'options-connectors.php' ),
				'icon'        => '<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9.5"/><path d="M4.2 8.5l4.3 11.3M8.1 7.2l4.6 12.6 3.4-9.6M13.4 7.2l4.3 11.6M19 9.5l-2.9 8.7" stroke-linecap="round" stroke-linejoin="round"/></svg>',
			);
		}

		// Providers added through the filter are described here (label, description, color, console_url, icon).
		$catalog = apply_filters( 'ecomai_providers_catalog', $catalog );
		return is_array( $catalog ) && isset( $catalog['openai'] ) ? array_intersect_key( $catalog, array_flip( ECOMAI_API_Handler::providers() ) ) : array();
	}

	/**
	 * Registers admin menus.
	 */
	public function register_menus() {
		// Users who may not handle conversations get no menu. Administrators always pass
		// (manage_options short-circuit inside can_handle_conversations()).
		if ( ! self::can_handle_conversations() ) {
			return;
		}

		// The menu needs the ecomai_handle_conversations capability, which administrators hold.
		add_menu_page(
			__( 'AI Assistant', 'neoadaptive-ai-support' ),
			__( 'AI Assistant', 'neoadaptive-ai-support' ),
			'ecomai_handle_conversations',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			$this->get_menu_icon(),
			58
		);

		// Dashboard (duplicates main menu as required by WordPress)
		add_submenu_page( self::PAGE_SLUG, __( 'Dashboard', 'neoadaptive-ai-support' ), __( 'Dashboard', 'neoadaptive-ai-support' ), 'manage_options', self::PAGE_SLUG, array( $this, 'render_page' ) );
		add_submenu_page( self::PAGE_SLUG, __( 'Conversations', 'neoadaptive-ai-support' ), __( 'Conversations', 'neoadaptive-ai-support' ), 'ecomai_handle_conversations', 'ecomai-conversations', array( $this, 'render_page' ) );
		add_submenu_page( self::PAGE_SLUG, __( 'Canned Responses', 'neoadaptive-ai-support' ), __( 'Canned Responses', 'neoadaptive-ai-support' ), 'manage_options', 'ecomai-canned-responses', array( $this, 'render_canned_responses_page' ) );
		add_submenu_page( self::PAGE_SLUG, __( 'Settings', 'neoadaptive-ai-support' ), __( 'Settings', 'neoadaptive-ai-support' ), 'manage_options', 'ecomai-settings', array( $this, 'render_page' ) );
		add_submenu_page( 'ecomai-settings', __( 'AI Provider', 'neoadaptive-ai-support' ), __( 'AI Provider', 'neoadaptive-ai-support' ), 'manage_options', 'ecomai-settings-api', array( $this, 'render_page' ) );
		// Upgrade screen.
		if ( ECOMAI_Edition::show_upgrade_page() ) {
			add_submenu_page( 'ecomai-settings', __( 'Upgrade to Pro', 'neoadaptive-ai-support' ), __( 'Upgrade to Pro', 'neoadaptive-ai-support' ), 'manage_options', ECOMAI_Edition::UPGRADE_PAGE, array( $this, 'render_page' ) );
		}
		add_submenu_page( 'ecomai-settings', __( 'Behavior', 'neoadaptive-ai-support' ), __( 'Behavior', 'neoadaptive-ai-support' ), 'manage_options', 'ecomai-settings-behavior', array( $this, 'render_page' ) );
		add_submenu_page( 'ecomai-settings', __( 'Design', 'neoadaptive-ai-support' ), __( 'Design', 'neoadaptive-ai-support' ), 'manage_options', 'ecomai-settings-design', array( $this, 'render_page' ) );
		add_submenu_page( 'ecomai-settings', __( 'Knowledge Base', 'neoadaptive-ai-support' ), __( 'Knowledge Base', 'neoadaptive-ai-support' ), 'manage_options', 'ecomai-knowledge-base', array( $this, 'render_page' ) );

		/**
		 * Screens added through a filter. Each entry: parent (a menu slug of this plugin), title,
		 * menu_title (optional), capability (default manage_options), slug. The screen's view
		 * file is looked up in the folder named by the filter (ECOMAI_Edition::view_path()).
		 *
		 * @param array $pages Extra screens.
		 */
		foreach ( (array) apply_filters( 'ecomai_admin_menu_pages', array() ) as $page ) {
			if ( empty( $page['slug'] ) || empty( $page['title'] ) ) {
				continue;
			}
			add_submenu_page(
				isset( $page['parent'] ) ? (string) $page['parent'] : 'ecomai-settings',
				(string) $page['title'],
				isset( $page['menu_title'] ) ? (string) $page['menu_title'] : (string) $page['title'],
				isset( $page['capability'] ) ? (string) $page['capability'] : 'manage_options',
				(string) $page['slug'],
				array( $this, 'render_page' ),
				isset( $page['position'] ) ? (int) $page['position'] : null
			);
		}
	}

	/**
	 * Hands translated texts to the inline scripts of an admin screen.
	 *
	 * The screens build much of their interface in JavaScript. A screen lists
	 * its texts once, as `'English' => __( 'English'... )`, and its scripts
	 * read them with:
	 *   ecomaiT( 'English' )            the translation (the English text if none);
	 *   ecomaiTA( 'English' )           the same, escaped for an HTML attribute;
	 *   ecomaiF( text, a, b, ... )      fills %s / %d / %1$s placeholders.
	 * Same idea as ECOMAI_Admin.i18n for admin.js: a localized object with the
	 * English text as fallback. May be called several times on a page.
	 *
	 * @param array $texts English text => translated text.
	 */
	public static function print_js_texts( array $texts ) {
		static $helpers_printed = false;
		$js = '';
		if ( ! $helpers_printed ) {
			$helpers_printed = true;
			$js .= 'window.ecomaiJsTexts=window.ecomaiJsTexts||{};'
				. 'window.ecomaiT=function(s){var m=window.ecomaiJsTexts;return Object.prototype.hasOwnProperty.call(m,s)&&m[s]?m[s]:s;};'
				. 'window.ecomaiTA=function(s){return String(window.ecomaiT(s)).replace(/&/g,"&amp;").replace(/"/g,"&quot;").replace(/\'/g,"&#39;").replace(/</g,"&lt;").replace(/>/g,"&gt;").replace(/\n/g,"&#10;");};'
				. 'window.ecomaiF=function(s){var a=arguments,n=0;return String(s).replace(/%(?:(\d+)\$)?[sd]/g,function(m,i){var k=i?parseInt(i,10):++n;return a[k]===undefined?m:a[k];});};';
		}
		$js .= 'Object.assign(window.ecomaiJsTexts,' . wp_json_encode( $texts ) . ');';
		ECOMAI_Assets::print_inline_script( 'ecomai-js-texts', $js );
	}

	/**
	 * Returns true when the current request is rendering one of the
	 * plugin's admin pages (any page with a ?page= query param starting
	 * with "ecomai-").
	 *
	 * @return bool
	 */
	public static function is_plugin_page() {
		if ( ! is_admin() ) {
			return false;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which admin screen is shown.
		if ( '' === $page ) {
			return false;
		}
		return 0 === strpos( $page, 'ecomai-' );
	}

	/**
	 * v2.8.9 — Plugin action links handler.
	 *
	 * Registered via the `plugin_action_links_{basename}` filter in the
	 * constructor. Adds ONE action link (Settings) to this plugin's row
	 * on the wp-admin/plugins.php page, prepended before the WordPress-
	 * default "Deactivate" link. Settings goes here because it's the
	 * primary call-to-action — the link admins click most often after
	 * activating, the destination they need to find first.
	 *
	 * Docs / Support live in the meta row instead (added by
	 * `add_plugin_row_meta` below) per the WP convention used by
	 * WooCommerce, Yoast, Contact Form 7 et al. Pre-v2.8.9 all 4 links
	 * lived here, which crowded the action area.
	 *
	 * @param array $links Existing action links (HTML strings).
	 * @return array Modified action links with Settings prepended.
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=ecomai-settings-api' ) ),
			esc_html__( 'Settings', 'neoadaptive-ai-support' )
		);

		// Prepend so Settings appears FIRST (leftmost), then WordPress's
		// default Deactivate/Edit follows.
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * v2.8.9 — Plugin row meta handler.
	 *
	 * Registered via the `plugin_row_meta` filter in the constructor.
	 * Appends "Docs | Support" to the meta row of THIS plugin's
	 * entry on wp-admin/plugins.php — i.e. the row that WordPress itself
	 * populates with "Version 2.8.9 | By the author | Visit plugin site".
	 *
	 * Order (left to right after WP's defaults):
	 *   ... Visit plugin site | Docs | Support
	 *
	 * Why the meta row and not the action links: Docs / Support
	 * are reference destinations, not actionable controls. The WP convention
	 * (visible in WooCommerce's own row) is to keep action links lean
	 * (Settings | Deactivate) and put reference links in the meta row
	 * alongside Version / By / Visit plugin site / View details.
	 *
	 * The links point to the `/docs` and `/support` pages of the
	 * plugin's website.
	 *
	 * `plugin_row_meta` fires for EVERY plugin's row, so we must filter on
	 * `$plugin_file === plugin_basename( ECOMAI_PLUGIN_FILE )` to only target
	 * our own row.
	 *
	 * @param array  $plugin_meta Existing meta links (HTML strings).
	 * @param string $plugin_file Plugin file path (e.g. 'foo/foo.php').
	 * @return array Modified meta links with our 2 appended.
	 */
	public function add_plugin_row_meta( $plugin_meta, $plugin_file ) {
		if ( $plugin_file !== plugin_basename( ECOMAI_PLUGIN_FILE ) ) {
			return $plugin_meta;
		}

		$plugin_meta[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( 'https://ecommerce-ai-assistant.com/docs' ),
			esc_html__( 'Docs', 'neoadaptive-ai-support' )
		);
		$plugin_meta[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( 'https://ecommerce-ai-assistant.com/support' ),
			esc_html__( 'Support', 'neoadaptive-ai-support' )
		);
		$rate_link = ECOMAI_Admin_Review::rate_link();
		if ( '' !== $rate_link ) {
			$plugin_meta[] = $rate_link;
		}

		return $plugin_meta;
	}

	/**
	 * Returns whether the current user chose Focus mode (the full-screen layout).
	 *
	 * The plugin stays inside the normal WordPress admin by default: taking over the admin screen confused people and is not allowed
	 * on WordPress.org. Focus mode is an explicit, per-user choice, switched
	 * with the links printed by render_shell_controls().
	 *
	 * @return bool
	 */
	private static function use_app_shell() {
		return '1' === get_user_meta( get_current_user_id(), 'ecomai_focus_mode', true );
	}

	/**
	 * Switches Focus mode on or off for the current user (?ecomai_focus=1|0).
	 *
	 * @return void
	 */
	public function handle_focus_mode_toggle() {
		if ( ! isset( $_GET['ecomai_focus'] ) || ! self::is_plugin_page() ) {
			return;
		}
		check_admin_referer( 'ecomai_focus_mode' );
		$on = '1' === sanitize_key( wp_unslash( $_GET['ecomai_focus'] ) );
		if ( $on ) {
			update_user_meta( get_current_user_id(), 'ecomai_focus_mode', '1' );
		} else {
			delete_user_meta( get_current_user_id(), 'ecomai_focus_mode' );
		}
		wp_safe_redirect( remove_query_arg( array( 'ecomai_focus', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Prints the light / dark theme switch of the plugin sidebar.
	 *
	 * A real button with role="switch": its visible label says what it
	 * controls and aria-checked says whether dark mode is on. admin.js
	 * (initDarkMode) sets aria-checked and the title from the stored choice
	 * (localStorage `ecomai_dark_mode`) and flips them on click.
	 *
	 * @return void
	 */
	private function render_theme_switch() {
		?>
		<button type="button" id="ecomai-dark-mode-toggle" class="ecomai-theme-switch" role="switch" aria-checked="false" title="<?php esc_attr_e( 'Switch to dark mode', 'neoadaptive-ai-support' ); ?>">
			<span class="ecomai-theme-switch__label"><?php esc_html_e( 'Dark mode', 'neoadaptive-ai-support' ); ?></span>
			<span class="ecomai-theme-switch__track" aria-hidden="true">
				<svg class="ecomai-theme-switch__icon ecomai-theme-switch__icon--sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"></path></svg>
				<svg class="ecomai-theme-switch__icon ecomai-theme-switch__icon--moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
				<span class="ecomai-theme-switch__thumb"></span>
			</span>
		</button>
		<?php
	}

	/**
	 * Prints the layout links at the top of the plugin sidebar: "Back to
	 * WordPress" and "Exit focus mode" in Focus mode, "Focus mode" otherwise.
	 *
	 * @return void
	 */
	private function render_shell_controls() {
		$focus  = self::use_app_shell();
		$toggle = wp_nonce_url( add_query_arg( 'ecomai_focus', $focus ? '0' : '1' ), 'ecomai_focus_mode' );
		echo '<div class="ecomai-shell-controls">';
		if ( $focus ) {
			echo '<a class="ecomai-shell-link ecomai-shell-link--back" href="' . esc_url( admin_url( 'index.php' ) ) . '">&larr; ' . esc_html__( 'Back to WordPress', 'neoadaptive-ai-support' ) . '</a>';
			echo '<a class="ecomai-shell-link" href="' . esc_url( $toggle ) . '">' . esc_html__( 'Exit focus mode', 'neoadaptive-ai-support' ) . '</a>';
		} else {
			echo '<a class="ecomai-shell-link" href="' . esc_url( $toggle ) . '" title="' . esc_attr__( 'Hide the WordPress menu and use the full screen', 'neoadaptive-ai-support' ) . '">' . esc_html__( 'Focus mode', 'neoadaptive-ai-support' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Adds the layout body class on plugin admin pages (Focus mode or the WordPress menu).
	 *
	 * @param string $classes Space-separated class list.
	 * @return string
	 */
	public function filter_admin_body_class( $classes ) {
		if ( self::is_plugin_page() ) {
			$classes .= self::use_app_shell() ? ' ecomai-fullscreen' : ' ecomai-native-admin';
		}
		return $classes;
	}

	/**
	 * Hides WordPress admin notices in Focus mode only; they stay visible otherwise.
	 */
	public function suppress_admin_notices() {
		if ( ! self::is_plugin_page() || ! self::use_app_shell() ) {
			return;
		}
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		remove_all_actions( 'user_admin_notices' );
		remove_all_actions( 'network_admin_notices' );
	}

	/**
	 * Warns, on every screen of the plugin, when a chosen AI model was retired, has an end
	 * date, or is no longer listed by its provider. Nothing is shown while all is well.
	 *
	 * @return void
	 */
	public function render_model_health_banner() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( ECOMAI()->api ) || ! method_exists( ECOMAI()->api, 'model_health' ) ) {
			return;
		}
		$stored = ECOMAI_API_Handler::stored_model_health();
		$items  = $stored ? $stored['items'] : ECOMAI()->api->model_health();
		if ( ! $items ) {
			return;
		}
		$catalog = self::get_providers_catalog();
		$slots   = array();
		$pages   = array();
		foreach ( ECOMAI()->api->saved_model_slots() as $def ) {
			$slots[ $def['slot'] ] = isset( $def['label'] ) ? (string) $def['label'] : (string) $def['slot'];
			$pages[ $def['slot'] ] = isset( $def['page'] ) ? (string) $def['page'] : 'ecomai-settings-api';
		}
		$urgent = false;
		$lines  = array();
		foreach ( $items as $item ) {
			$provider = isset( $catalog[ $item['provider'] ]['label'] ) ? $catalog[ $item['provider'] ]['label'] : ucfirst( $item['provider'] );
			$where    = isset( $slots[ $item['slot'] ] ) ? $slots[ $item['slot'] ] : $item['slot'];
			$date     = '' !== $item['ends'] ? date_i18n( get_option( 'date_format' ), strtotime( $item['ends'] ) ) : '';
			switch ( $item['level'] ) {
				case 'replaced':
					$urgent = true;
					/* translators: 1: provider, 2: retired model, 3: model used instead */
					$text = sprintf( __( '%1$s no longer accepts the model "%2$s". The assistant answered with "%3$s" instead; choose a current model to make this permanent.', 'neoadaptive-ai-support' ), $provider, $item['model'], $item['by'] );
					break;
				case 'ended':
					$urgent = true;
					/* translators: 1: provider, 2: model, 3: date */
					$text = sprintf( __( '%1$s ended the model "%2$s" on %3$s. Choose a current model.', 'neoadaptive-ai-support' ), $provider, $item['model'], $date );
					break;
				case 'ending':
					$urgent = $urgent || strtotime( $item['ends'] ) < time() + 30 * DAY_IN_SECONDS;
					/* translators: 1: provider, 2: model, 3: date */
					$text = sprintf( __( '%1$s will end the model "%2$s" on %3$s. Choose a current model before that date.', 'neoadaptive-ai-support' ), $provider, $item['model'], $date );
					break;
				default:
					/* translators: 1: provider, 2: model */
					$text = sprintf( __( '%1$s no longer lists the model "%2$s". It may still answer for a while, but it can stop without notice.', 'neoadaptive-ai-support' ), $provider, $item['model'] );
			}
			$page    = isset( $pages[ $item['slot'] ] ) ? $pages[ $item['slot'] ] : 'ecomai-settings-api';
			$lines[] = '<li><strong>' . esc_html( $where ) . ':</strong> ' . esc_html( $text ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . $page ) ) . '">' . esc_html__( 'Change model', 'neoadaptive-ai-support' ) . '</a></li>';
		}
		$color = $urgent ? '#b91c1c' : '#b45309';
		$bg    = $urgent ? '#fef2f2' : '#fffbeb';
		echo '<div class="ecomai-model-health" role="status" style="margin:0 0 16px;padding:12px 16px;border:1px solid ' . esc_attr( $color ) . ';border-left-width:4px;border-radius:8px;background:' . esc_attr( $bg ) . ';color:#1f2937;">';
		echo '<strong style="color:' . esc_attr( $color ) . ';">' . esc_html( _n( 'An AI model you chose needs your attention', 'AI models you chose need your attention', count( $lines ), 'neoadaptive-ai-support' ) ) . '</strong>';
		echo wp_kses( '<ul style="margin:6px 0 0 18px;list-style:disc;">' . implode( '', $lines ) . '</ul></div>', ECOMAI_Assets::allowed_html() );
	}

	/**
	 * Prints a tiny inline stylesheet on every admin page that hides the
	 * WP sidebar flyout for the AI Assistant menu entry. We can't rely on
	 * admin.css here because enqueue_assets() only loads it on plugin
	 * pages — but the flyout exists everywhere the WP sidebar renders.
	 */
	public function print_sidebar_flyout_css() {
		// Only render for users who can actually see the menu.
		if ( ! self::can_handle_conversations() ) {
			return;
		}
		ECOMAI_Assets::print_inline_style(
			'ecomai-sidebar-flyout-hide',
			'#adminmenu #toplevel_page_' . esc_attr( self::PAGE_SLUG ) . ' .wp-submenu{display:none!important;}'
			. '#adminmenu #toplevel_page_' . esc_attr( self::PAGE_SLUG ) . '.wp-has-submenu>a::after,'
			. '#adminmenu #toplevel_page_' . esc_attr( self::PAGE_SLUG ) . ' .wp-menu-arrow{display:none!important;}'
		);
	}

	/**
	 * Enqueues admin assets only on plugin pages.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		// Check if this is one of our plugin pages - any page with 'ecomai-' in the hook
		if ( strpos( $hook, 'ecomai-' ) === false ) {
			return;
		}

		wp_enqueue_style(
			'ecomai-admin',
			(string) apply_filters( 'ecomai_admin_style_url', ECOMAI_PLUGIN_URL . 'admin/assets/admin.css' ),
			array(),
			ecomai_get_asset_version()
		);

		wp_enqueue_script(
			'ecomai-admin',
			/**
			 * Address of the admin script. 
			 *
			 * @param string $url Script URL.
			 */
			(string) apply_filters( 'ecomai_admin_script_url', ECOMAI_PLUGIN_URL . 'admin/assets/admin.js' ),
			array(),
			ecomai_get_asset_version(),
			true
		);

		// The parts of the admin script that serve one screen only, loaded on that screen after it.
		foreach ( self::screen_scripts( $this->get_current_view() ) as $ecomai_screen ) {
			/**
			 * Path of a screen script, relative to the plugin folder. 
			 *
			 * @param string $path   Path.
			 * @param string $screen Screen script name (api, knowledge, design, ...).
			 */
			$ecomai_path  = (string) apply_filters( 'ecomai_admin_screen_script', 'admin/assets/screens/' . $ecomai_screen . '.js', $ecomai_screen );
			$ecomai_where = ECOMAI_Assets::locate( $ecomai_path );
			if ( file_exists( $ecomai_where['file'] ) ) {
				wp_enqueue_script( 'ecomai-admin-screen-' . $ecomai_screen, $ecomai_where['url'], array( 'ecomai-admin' ), ECOMAI_VERSION . '.' . filemtime( $ecomai_where['file'] ), true );
			}
		}

		/**
		 * Data handed to the admin script (ECOMAI_Admin). A filter adds its own keys.
		 *
		 * @param array $data Data.
		 */
		wp_localize_script( 'ecomai-admin', 'ECOMAI_Admin', (array) apply_filters( 'ecomai_admin_script_data', array(
			'ajax_url'   => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'ecomai_admin_nonce' ),
			'debug'      => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'plugin_url' => ECOMAI_PLUGIN_URL,
			'current_page' => $this->get_current_view(),
			// Display names of the AI providers ("DeepSeek", not "deepseek").
			'providerLabels' => wp_list_pluck( self::get_providers_catalog(), 'label' ),
			// Conversation tag badges, for rows redrawn by the script.
			'tagBadges'  => ECOMAI_Conversation::tag_badges(),
			// Current user's id: the takeover window shows "You" on the replies this user sent
			// and the sender's name on the others (`sent_by` of each message).
			'current_user_id' => (int) get_current_user_id(),
			// 1 when the saved provider cannot run on this site: the model list is then OpenAI's.
			'provider_unavailable' => in_array( (string) get_option( 'ecomai_provider', 'openai' ), ECOMAI_API_Handler::providers(), true ) ? 0 : 1,
			// Texts of admin.js, looked up by their English wording (ecomaiT() in the script).
			't'          => array(
				'Customer' => __( 'Customer', 'neoadaptive-ai-support' ),
				'You' => __( 'You', 'neoadaptive-ai-support' ),
				'Agent' => __( 'Agent', 'neoadaptive-ai-support' ),
				'AI' => __( 'AI', 'neoadaptive-ai-support' ),
				'Edit' => __( 'Edit', 'neoadaptive-ai-support' ),
				'Delete' => __( 'Delete', 'neoadaptive-ai-support' ),
				'Needs customization' => __( 'Needs customization', 'neoadaptive-ai-support' ),
				'This snippet contains __REPLACE_ME_*__ placeholders. Edit it to fill in your store-specific values — placeholder-bearing snippets are skipped at runtime so customers never see literal placeholder text.' => __( 'This snippet contains __REPLACE_ME_*__ placeholders. Edit it to fill in your store-specific values — placeholder-bearing snippets are skipped at runtime so customers never see literal placeholder text.', 'neoadaptive-ai-support' ),
				'Customer rated {agent}' => __( 'Customer rated {agent}', 'neoadaptive-ai-support' ),
				'No messages in this conversation.' => __( 'No messages in this conversation.', 'neoadaptive-ai-support' ),
				'Could not load conversation.' => __( 'Could not load conversation.', 'neoadaptive-ai-support' ),
				'Error loading conversation: {error}' => __( 'Error loading conversation: {error}', 'neoadaptive-ai-support' ),
				'Delete Conversation' => __( 'Delete Conversation', 'neoadaptive-ai-support' ),
				'Delete this conversation permanently? This cannot be undone.' => __( 'Delete this conversation permanently? This cannot be undone.', 'neoadaptive-ai-support' ),
				'Bulk Delete' => __( 'Bulk Delete', 'neoadaptive-ai-support' ),
				'Delete {count} conversation(s) permanently? This cannot be undone.' => __( 'Delete {count} conversation(s) permanently? This cannot be undone.', 'neoadaptive-ai-support' ),
				'Delete All' => __( 'Delete All', 'neoadaptive-ai-support' ),
				'Bulk Archive' => __( 'Bulk Archive', 'neoadaptive-ai-support' ),
				'Archive {count} conversation(s)?' => __( 'Archive {count} conversation(s)?', 'neoadaptive-ai-support' ),
				'Archive' => __( 'Archive', 'neoadaptive-ai-support' ),
				'Positive' => __( 'Positive', 'neoadaptive-ai-support' ),
				'Neutral' => __( 'Neutral', 'neoadaptive-ai-support' ),
				'Negative' => __( 'Negative', 'neoadaptive-ai-support' ),
				'Frustrated' => __( 'Frustrated', 'neoadaptive-ai-support' ),
				'Delete Document' => __( 'Delete Document', 'neoadaptive-ai-support' ),
				'Delete this document? The file will be permanently removed.' => __( 'Delete this document? The file will be permanently removed.', 'neoadaptive-ai-support' ),
				'No documents uploaded yet. Upload a PDF above to store it.' => __( 'No documents uploaded yet. Upload a PDF above to store it.', 'neoadaptive-ai-support' ),
				'View' => __( 'View', 'neoadaptive-ai-support' ),
				'Copy URL' => __( 'Copy URL', 'neoadaptive-ai-support' ),
				'Delete Snippet' => __( 'Delete Snippet', 'neoadaptive-ai-support' ),
				'Are you sure you want to delete this snippet?' => __( 'Are you sure you want to delete this snippet?', 'neoadaptive-ai-support' ),
				'Drag to reorder' => __( 'Drag to reorder', 'neoadaptive-ai-support' ),
				'Starter {n}…' => __( 'Starter {n}…', 'neoadaptive-ai-support' ),
				'Delete Conversation Starter' => __( 'Delete Conversation Starter', 'neoadaptive-ai-support' ),
				'Delete the starter "{name}"? This cannot be undone.' => __( 'Delete the starter "{name}"? This cannot be undone.', 'neoadaptive-ai-support' ),
				'Delete this conversation starter? This cannot be undone.' => __( 'Delete this conversation starter? This cannot be undone.', 'neoadaptive-ai-support' ),
				'No provider selected' => __( 'No provider selected', 'neoadaptive-ai-support' ),
				'Loading…' => __( 'Loading…', 'neoadaptive-ai-support' ),
				'Could not load models' => __( 'Could not load models', 'neoadaptive-ai-support' ),
				'— select after entering API key —' => __( '— select after entering API key —', 'neoadaptive-ai-support' ),
				'Cache cleared!' => __( 'Cache cleared!', 'neoadaptive-ai-support' ),
				'Failed to clear cache.' => __( 'Failed to clear cache.', 'neoadaptive-ai-support' ),
				'Invalid color(s):' => __( 'Invalid color(s):', 'neoadaptive-ai-support' ),
				'Save failed' => __( 'Save failed', 'neoadaptive-ai-support' ),
				'Network error' => __( 'Network error', 'neoadaptive-ai-support' ),
				'Save Chart Colors' => __( 'Save Chart Colors', 'neoadaptive-ai-support' ),
				'Media library is not available. Please refresh the page and try again.' => __( 'Media library is not available. Please refresh the page and try again.', 'neoadaptive-ai-support' ),
				'Select Avatar Image' => __( 'Select Avatar Image', 'neoadaptive-ai-support' ),
				'Use this image' => __( 'Use this image', 'neoadaptive-ai-support' ),
				'Save failed — retry' => __( 'Save failed — retry', 'neoadaptive-ai-support' ),
				'✓ Saved' => __( '✓ Saved', 'neoadaptive-ai-support' ),
				'(No text could be extracted from this PDF. It may be image-based or scanned.)' => __( '(No text could be extracted from this PDF. It may be image-based or scanned.)', 'neoadaptive-ai-support' ),
				'0 characters' => __( '0 characters', 'neoadaptive-ai-support' ),
				'On' => __( 'On', 'neoadaptive-ai-support' ),
				/* translators: grade of a color contrast badge, followed by the ratio (for example "AA large 4.4:1"): enough for large text and icons under WCAG AA. */
				'AA large' => __( 'AA large', 'neoadaptive-ai-support' ),
				'Off' => __( 'Off', 'neoadaptive-ai-support' ),
				'API key saved!' => __( 'API key saved!', 'neoadaptive-ai-support' ),
				'Add Snippet' => __( 'Add Snippet', 'neoadaptive-ai-support' ),
				'Bulk action failed.' => __( 'Bulk action failed.', 'neoadaptive-ai-support' ),
				'Changes reverted.' => __( 'Changes reverted.', 'neoadaptive-ai-support' ),
				'Clearing…' => __( 'Clearing…', 'neoadaptive-ai-support' ),
				/* translators: words in braces are filled in by the screen; keep them as they are. */
				'Connected ({ms} ms)' => __( 'Connected ({ms} ms)', 'neoadaptive-ai-support' ),
				/* translators: words in braces are filled in by the screen; keep them as they are. */
				'Connected to {provider} ({ms} ms)' => __( 'Connected to {provider} ({ms} ms)', 'neoadaptive-ai-support' ),
				/* translators: words in braces are filled in by the screen; keep them as they are. */
				'Connected: {ms} ms' => __( 'Connected: {ms} ms', 'neoadaptive-ai-support' ),
				'Connected' => __( 'Connected', 'neoadaptive-ai-support' ),
				'Error' => __( 'Error', 'neoadaptive-ai-support' ),
				'Checking…' => __( 'Checking…', 'neoadaptive-ai-support' ),
				'No key yet' => __( 'No key yet', 'neoadaptive-ai-support' ),
				'Connection failed.' => __( 'Connection failed.', 'neoadaptive-ai-support' ),
				'Connection test error: ' => __( 'Connection test error: ', 'neoadaptive-ai-support' ),
				'Content imported. Click "Save Snippet" to add it.' => __( 'Content imported. Click "Save Snippet" to add it.', 'neoadaptive-ai-support' ),
				'Conversation deleted.' => __( 'Conversation deleted.', 'neoadaptive-ai-support' ),
				'Could not be read: title and link only' => __( 'Could not be read: title and link only', 'neoadaptive-ai-support' ),
				'Delete failed.' => __( 'Delete failed.', 'neoadaptive-ai-support' ),
				'Document deleted.' => __( 'Document deleted.', 'neoadaptive-ai-support' ),
				'Done.' => __( 'Done.', 'neoadaptive-ai-support' ),
				'Done. Refreshing rows…' => __( 'Done. Refreshing rows…', 'neoadaptive-ai-support' ),
				'Edit Snippet' => __( 'Edit Snippet', 'neoadaptive-ai-support' ),
				'Error sending test escalation.' => __( 'Error sending test escalation.', 'neoadaptive-ai-support' ),
				'Failed to create agent session' => __( 'Failed to create agent session', 'neoadaptive-ai-support' ),
				'Failed to save API key.' => __( 'Failed to save API key.', 'neoadaptive-ai-support' ),
				'Failed to send test escalation.' => __( 'Failed to send test escalation.', 'neoadaptive-ai-support' ),
				'Maximum 6 starters allowed.' => __( 'Maximum 6 starters allowed.', 'neoadaptive-ai-support' ),
				'Network error.' => __( 'Network error.', 'neoadaptive-ai-support' ),
				'New escalated conversation(s) detected!' => __( 'New escalated conversation(s) detected!', 'neoadaptive-ai-support' ),
				'No conversations selected.' => __( 'No conversations selected.', 'neoadaptive-ai-support' ),
				'Please enter an API key first.' => __( 'Please enter an API key first.', 'neoadaptive-ai-support' ),
				'Please select a bulk action.' => __( 'Please select a bulk action.', 'neoadaptive-ai-support' ),
				'Please select a provider first.' => __( 'Please select a provider first.', 'neoadaptive-ai-support' ),
				'Read again' => __( 'Read again', 'neoadaptive-ai-support' ),
				/* translators: %s: number of characters read from the document. */
				'Read by your assistant: %s characters' => __( 'Read by your assistant: %s characters', 'neoadaptive-ai-support' ),
				'Save Key' => __( 'Save Key', 'neoadaptive-ai-support' ),
				'Save Settings' => __( 'Save Settings', 'neoadaptive-ai-support' ),
				'Save Snippet' => __( 'Save Snippet', 'neoadaptive-ai-support' ),
				'Save failed.' => __( 'Save failed.', 'neoadaptive-ai-support' ),
				'Saved!' => __( 'Saved!', 'neoadaptive-ai-support' ),
				'Saving…' => __( 'Saving…', 'neoadaptive-ai-support' ),
				'Sending test…' => __( 'Sending test…', 'neoadaptive-ai-support' ),
				'Settings saved.' => __( 'Settings saved.', 'neoadaptive-ai-support' ),
				'Snippet deleted.' => __( 'Snippet deleted.', 'neoadaptive-ai-support' ),
				'Snippet saved.' => __( 'Snippet saved.', 'neoadaptive-ai-support' ),
				'Sound muted — click to unmute' => __( 'Sound muted — click to unmute', 'neoadaptive-ai-support' ),
				'Sound on — click to mute' => __( 'Sound on — click to mute', 'neoadaptive-ai-support' ),
				'Switch to dark mode' => __( 'Switch to dark mode', 'neoadaptive-ai-support' ),
				'Switch to light mode' => __( 'Switch to light mode', 'neoadaptive-ai-support' ),
				'Test Connection' => __( 'Test Connection', 'neoadaptive-ai-support' ),
				'Test escalation sent!' => __( 'Test escalation sent!', 'neoadaptive-ai-support' ),
				'Testing…' => __( 'Testing…', 'neoadaptive-ai-support' ),
				'The document could not be read.' => __( 'The document could not be read.', 'neoadaptive-ai-support' ),
				'Title and content are required.' => __( 'Title and content are required.', 'neoadaptive-ai-support' ),
				'URL copied to clipboard.' => __( 'URL copied to clipboard.', 'neoadaptive-ai-support' ),
				'URL copied.' => __( 'URL copied.', 'neoadaptive-ai-support' ),
				'Upload failed.' => __( 'Upload failed.', 'neoadaptive-ai-support' ),
				/* translators: words in braces are filled in by the screen; keep them as they are. */
				'{file} stored as a document, text extracted.' => __( '{file} stored as a document, text extracted.', 'neoadaptive-ai-support' ),
				/* translators: words in braces are filled in by the screen; keep them as they are. */
				'{file} stored as a document. Text could not be extracted (image-based PDF).' => __( '{file} stored as a document. Text could not be extracted (image-based PDF).', 'neoadaptive-ai-support' ),
				/* translators: words in braces are filled in by the screen; keep them as they are. */
				'{file} uploaded: review the parsed text below.' => __( '{file} uploaded: review the parsed text below.', 'neoadaptive-ai-support' ),
				/* translators: words in braces are filled in by the screen; keep them as they are. */
				'{file}: unsupported format.' => __( '{file}: unsupported format.', 'neoadaptive-ai-support' ),
			),
			'i18n'       => array(
				'docReadAgain' => __( 'Read again', 'neoadaptive-ai-support' ),
				/* translators: %s: number of characters read from the document. */
				'docRead'      => __( 'Read by your assistant: %s characters', 'neoadaptive-ai-support' ),
				'docUnread'    => __( 'Could not be read: title and link only', 'neoadaptive-ai-support' ),
				'saving'         => __( 'Saving...', 'neoadaptive-ai-support' ),
				'saved'          => __( 'Settings saved!', 'neoadaptive-ai-support' ),
				'error'          => __( 'An error occurred.', 'neoadaptive-ai-support' ),
				'connected'      => __( 'Connected', 'neoadaptive-ai-support' ),
				'failed'         => __( 'Connection failed', 'neoadaptive-ai-support' ),
				// Dark mode switch: its tooltip says what a click does now.
				'darkModeSwitchToDark'  => __( 'Switch to dark mode', 'neoadaptive-ai-support' ),
				'darkModeSwitchToLight' => __( 'Switch to light mode', 'neoadaptive-ai-support' ),
				'modal_close'                => __( 'Close', 'neoadaptive-ai-support' ),
				// v2.8.130 — Agent takeover modal dynamic strings.
				// The takeover window is built client-side in admin.js, so
				// every visible label lives here and is mirrored in the PO/MO.
				'take_session_opened'     => __( 'Agent session created - Chat opened', 'neoadaptive-ai-support' ),
				'take_failed_session'     => __( 'Failed to create session', 'neoadaptive-ai-support' ),
				'take_error_prefix'       => __( 'Error:', 'neoadaptive-ai-support' ),
				'take_offline'            => __( 'Offline', 'neoadaptive-ai-support' ),
				'take_presence_online'    => __( 'Online', 'neoadaptive-ai-support' ),
				'take_presence_idle_switched_tab' => __( 'Idle — switched tab', 'neoadaptive-ai-support' ),
				'take_presence_away_minimized_chat' => __( 'Away — minimized chat', 'neoadaptive-ai-support' ),
				'take_presence_offline_left_page' => __( 'Offline — left page', 'neoadaptive-ai-support' ),
				'take_block_user'         => __( 'Block User', 'neoadaptive-ai-support' ),
				'take_sound_on_title'     => __( 'Notification sound on — click to mute', 'neoadaptive-ai-support' ),
				'take_toggle_sound'       => __( 'Toggle notification sound', 'neoadaptive-ai-support' ),
				'take_loading_conversation' => __( 'Loading conversation...', 'neoadaptive-ai-support' ),
				'take_quick_responses'    => __( 'Quick Responses', 'neoadaptive-ai-support' ),
				'take_search'             => __( 'Search...', 'neoadaptive-ai-support' ),
				'take_loading_responses'  => __( 'Loading responses...', 'neoadaptive-ai-support' ),
				'take_type_message'       => __( 'Type your message...', 'neoadaptive-ai-support' ),
				'take_hand_back'          => __( 'Hand Back to Bot', 'neoadaptive-ai-support' ),
				'take_send'               => __( 'Send', 'neoadaptive-ai-support' ),
				'take_no_responses_found' => __( 'No responses found', 'neoadaptive-ai-support' ),
				'take_insert'             => __( 'Insert', 'neoadaptive-ai-support' ),
				'take_send_failed'        => __( 'Failed to send message', 'neoadaptive-ai-support' ),
				'take_hand_back_confirm'  => __( 'Hand back to bot?', 'neoadaptive-ai-support' ),
				'take_handed_back'        => __( 'Handed back to bot', 'neoadaptive-ai-support' ),
				'take_error'              => __( 'Error', 'neoadaptive-ai-support' ),
				'take_close'              => __( 'Close conversation', 'neoadaptive-ai-support' ),
				'take_close_confirm'      => __( 'Close conversation?', 'neoadaptive-ai-support' ),
				'take_closed'             => __( 'Conversation closed', 'neoadaptive-ai-support' ),
				'take_block_body'         => __( 'Are you sure you want to BLOCK this user? They will no longer be able to use the chat.', 'neoadaptive-ai-support' ),
				'take_block_reason_label' => __( 'Reason (optional):', 'neoadaptive-ai-support' ),
				'take_block_select_reason' => __( 'Select a reason...', 'neoadaptive-ai-support' ),
				'take_block_abusive'      => __( 'Abusive Behavior', 'neoadaptive-ai-support' ),
				'take_block_spam'         => __( 'Spam', 'neoadaptive-ai-support' ),
				'take_block_fraud'        => __( 'Fraud Attempt', 'neoadaptive-ai-support' ),
				'take_block_harassment'   => __( 'Harassment', 'neoadaptive-ai-support' ),
				'take_block_other'        => __( 'Other', 'neoadaptive-ai-support' ),
				'take_block_specify'      => __( 'Please specify:', 'neoadaptive-ai-support' ),
				'take_block_placeholder'  => __( 'Enter the reason for blocking this user...', 'neoadaptive-ai-support' ),
				'take_block_reason_required' => __( 'Please enter a reason for blocking this user.', 'neoadaptive-ai-support' ),
				'take_block_success'      => __( 'User blocked successfully', 'neoadaptive-ai-support' ),
				'take_block_error'        => __( 'Error blocking user', 'neoadaptive-ai-support' ),
				'conv_loading_conversation' => __( 'Loading conversation…', 'neoadaptive-ai-support' ),
				'confirm_cancel'          => __( 'Cancel', 'neoadaptive-ai-support' ),
				'confirm_confirm'         => __( 'Confirm', 'neoadaptive-ai-support' ),
			),
		) ) );

		// Chart colours: every one goes from wp_options into a JS global so
		// admin.js → injectChartColors() can write them as CSS variables on
		// :root before the first chart paints. The scale is decoded here
		// (json_decode) so JS gets a real array, not a JSON string.
		$default_hourly = array( '#c7d2fe', '#a5b4fc', '#818cf8', '#6366f1', '#4f46e5' );
		$hourly_raw     = get_option( 'ecomai_chart_heatmap_hourly_colors', wp_json_encode( $default_hourly ) );
		$hourly_decoded = is_array( $hourly_raw ) ? $hourly_raw : json_decode( $hourly_raw, true );
		if ( ! is_array( $hourly_decoded ) || count( $hourly_decoded ) !== 5 ) {
			$hourly_decoded = $default_hourly;
		}
		/**
		 * The chart colours handed to the admin script (`ecomaiChartColors`).
		 *
		 * @param array $colors Key => hex colour, or list of them for a scale.
		 */
		$chart_colors = (array) apply_filters(
			'ecomai_admin_chart_colors',
			array(
				'trend_positive'   => get_option( 'ecomai_chart_trend_positive_color', '#6366f1' ),
				'trend_escalation' => get_option( 'ecomai_chart_trend_escalation_color', '#f43f5e' ),
				'heatmap_hourly'   => array_values( $hourly_decoded ),
			)
		);
		$chart_colors['design_nonce'] = wp_create_nonce( 'ecomai_design_nonce' );
		wp_localize_script( 'ecomai-admin', 'ecomaiChartColors', $chart_colors );

		// Enqueue color picker.
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );

		// Media library for the Avatar → Custom Image picker of the Design page.
		if ( 'settings-design' === $this->get_current_view() ) {
			wp_enqueue_media();
		}
	}

	/**
	 * Returns the base64-encoded SVG icon for the menu.
	 *
	 * @return string
	 */
	private function get_menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Renders the admin page shell, loading the appropriate view.
	 */
	public function render_page() {
		$view_file = $this->page_view_file();
		$this->render_page_open();
		$this->render_view( $view_file );
		$this->render_page_close();
	}

	/**
	 * Sends a user who holds ecomai_handle_conversations without manage_options to the
	 * Conversations screen when they open another screen of the plugin.
	 */
	public function redirect_staff_to_conversations() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which admin screen is shown.
		if ( 0 !== strpos( $page, 'ecomai-' ) || wp_doing_ajax() || current_user_can( 'manage_options' ) || ! current_user_can( 'ecomai_handle_conversations' ) ) {
			return;
		}
		$view = $this->get_current_view();
		if ( 'conversations' !== $view && ! in_array( $view, $this->staff_views(), true ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=ecomai-conversations' ) );
			exit;
		}
	}

	/**
	 * Screens a user with ecomai_handle_conversations (and not manage_options) may open.
	 *
	 * @return string[] View slugs.
	 */
	private function staff_views() {
		/**
		 * Screens a user with the ecomai_handle_conversations capability (and not manage_options)
		 * may open. Any other screen sends them to Conversations.
		 *
		 * @param string[] $views View slugs.
		 */
		return (array) apply_filters( 'ecomai_staff_allowed_views', array( 'conversations' ) );
	}

	/**
	 * Checks that the current user may open the requested screen and returns its file.
	 *
	 * @return string Full path of the view.
	 */
	public function page_view_file() {
		$view = $this->get_current_view();

		// Users with the ecomai_handle_conversations capability but not manage_options can only
		// open the Conversations screen. Administrators (manage_options) can open everything.
		if ( ! current_user_can( 'manage_options' ) ) {
			if ( ! current_user_can( 'ecomai_handle_conversations' ) || ! in_array( $view, $this->staff_views(), true ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'neoadaptive-ai-support' ) );
			}
		}
		$view_file = ECOMAI_Edition::view_path( $view );

		if ( '' === $view_file || ! file_exists( $view_file ) ) {
			$view_file = ECOMAI_PLUGIN_DIR . 'admin/views/dashboard.php';
		}
		return $view_file;
	}

	/**
	 * Prints one screen file inside the page frame.
	 *
	 * @param string $view_file Full path of the view.
	 */
	public function render_view( $view_file ) {
		include $view_file;
	}

	/**
	 * Opens the frame of a plugin screen: side menu, notices, content column.
	 */
	public function render_page_open() {
		?>
		<button class="ecomai-mobile-menu-toggle" id="ecomai-mobile-menu-toggle" title="<?php esc_attr_e( 'Toggle Menu', 'neoadaptive-ai-support' ); ?>">
			<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
		</button>
		<div class="ecomai-admin-wrapper" id="ecomai-admin-wrapper">
			<?php ECOMAI_Assets::print_inline_script( 'ecomai-dark-mode', "if(localStorage.getItem('ecomai_dark_mode')==='1')document.getElementById('ecomai-admin-wrapper').classList.add('ecomai-dark');" ); ?>
			<?php
			// The side menu folds to a strip of icons and opens when the pointer or the keyboard reaches it,
			// unless this browser was told to keep it open (the pin beside the title). Set before the menu
			// is drawn so the page does not jump.
			ECOMAI_Assets::print_inline_script( 'ecomai-menu-rail', "try{if(localStorage.getItem('ecomai_menu_pinned')!=='1')document.getElementById('ecomai-admin-wrapper').classList.add('ecomai-rail');}catch(e){document.getElementById('ecomai-admin-wrapper').classList.add('ecomai-rail');}" );
			?>
			<div class="ecomai-admin-sidebar">
				<div class="ecomai-admin-logo">
					<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
					<span><?php esc_html_e( 'AI Assistant', 'neoadaptive-ai-support' ); ?></span>
					<button type="button" class="ecomai-rail-pin" id="ecomai-rail-pin" aria-pressed="false"
						data-label-pin="<?php esc_attr_e( 'Keep the menu open', 'neoadaptive-ai-support' ); ?>"
						data-label-unpin="<?php esc_attr_e( 'Let the menu fold away', 'neoadaptive-ai-support' ); ?>"
						title="<?php esc_attr_e( 'Keep the menu open', 'neoadaptive-ai-support' ); ?>"
						aria-label="<?php esc_attr_e( 'Keep the menu open', 'neoadaptive-ai-support' ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 17v5"></path><path d="M9 3h6l-1 6 3 4H7l3-4z"></path></svg>
					</button>
				</div>
				<?php $this->render_shell_controls(); ?>
				<div class="ecomai-admin-dm-row">
					<?php $this->render_theme_switch(); ?>
				</div>
				<nav class="ecomai-admin-nav">
					<?php $this->render_nav_items(); ?>
				</nav>
				<div class="ecomai-admin-sidebar-footer">
					<span><?php echo esc_html( 'v' . ECOMAI_VERSION ); ?></span>
					<?php
					/**
					 * Sidebar footer, after the version number.
					 */
					do_action( 'ecomai_admin_sidebar_footer' );
					?>
				</div>
			</div>
			<div class="ecomai-admin-content">
				<?php
				/**
				 * Notices shown at the top of the plugin's screens, above everything else.
				 */
				do_action( 'ecomai_admin_top_notices' );
				?>
				<?php $this->render_model_health_banner(); ?>
		<?php
	}

	/**
	 * Closes the frame opened by render_page_open().
	 */
	public function render_page_close() {
		// Quiet footer of every screen, for administrators: a link to rate the plugin.
		$rate_link = current_user_can( 'manage_options' ) ? ECOMAI_Admin_Review::rate_link() : '';
		?>
				<?php if ( '' !== $rate_link ) : ?>
					<p class="ecomai-admin-footer"><?php echo $rate_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in ECOMAI_Admin_Review::rate_link(). ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the navigation items as sectioned groups in the plugin sidebar.
	 * Items are split into sections ordered by expected daily usage:
	 * Overview → Inbox → Knowledge → Settings.
	 */
	private function render_nav_items() {
		$current  = $this->get_current_view();
		$is_admin = current_user_can( 'manage_options' );

		// Icon shortcuts.
		$icon_dashboard   = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>';
		$icon_conv        = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>';
		$icon_canned      = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>';
		$icon_kb          = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path></svg>';
		$icon_api         = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"></circle><path d="M19.07 4.93l-1.41 1.41M4.93 4.93l1.41 1.41M4.93 19.07l1.41-1.41M19.07 19.07l-1.41-1.41M12 2v2M12 20v2M2 12h2M20 12h2"></path></svg>';
		$icon_behavior    = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>';
		$icon_design      = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="13.5" cy="6.5" r=".5"></circle><circle cx="17.5" cy="10.5" r=".5"></circle><circle cx="8.5" cy="7.5" r=".5"></circle><circle cx="6.5" cy="12.5" r=".5"></circle><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"></path></svg>';
		$icon_key         = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="5.5"></circle><path d="M21 2l-9.6 9.6"></path><path d="M15.5 7.5l3 3L22 7l-3-3"></path></svg>';

		// Section structure — 5 logical groups ordered by daily use frequency.
		$sections = array(
			array(
				'key'         => 'overview',
				'label'       => __( 'Overview', 'neoadaptive-ai-support' ),
				'section_icon'=> '🏠',
				'items'       => array(
					array( 'slug' => 'dashboard',        'page' => 'ecomai-dashboard',        'label' => __( 'Dashboard', 'neoadaptive-ai-support' ), 'icon' => $icon_dashboard, 'admin_only' => true ),
				),
			),
			array(
				'key'         => 'inbox',
				'label'       => __( 'Inbox', 'neoadaptive-ai-support' ),
				'section_icon'=> '💬',
				'items'       => array(
					array( 'slug' => 'conversations',    'page' => 'ecomai-conversations',    'label' => __( 'Conversations', 'neoadaptive-ai-support' ), 'icon' => $icon_conv ),
					array( 'slug' => 'canned-responses', 'page' => 'ecomai-canned-responses', 'label' => __( 'Canned Responses', 'neoadaptive-ai-support' ), 'icon' => $icon_canned, 'admin_only' => true ),
				),
			),
			array(
				'key'         => 'knowledge',
				'label'       => __( 'Knowledge', 'neoadaptive-ai-support' ),
				'section_icon'=> '📚',
				'items'       => array(
					array( 'slug' => 'knowledge-base',          'page' => 'ecomai-knowledge-base', 'label' => __( 'Knowledge Base', 'neoadaptive-ai-support' ), 'icon' => $icon_kb, 'admin_only' => true ),
				),
			),
			array(
				'key'         => 'settings',
				'label'       => __( 'Settings', 'neoadaptive-ai-support' ),
				'section_icon'=> '⚙️',
				'items'       => array(
					array( 'slug' => 'settings-api',       'page' => 'ecomai-settings-api',       'label' => __( 'AI Provider', 'neoadaptive-ai-support' ), 'icon' => $icon_api, 'admin_only' => true ),
					array( 'slug' => 'settings-behavior',  'page' => 'ecomai-settings-behavior',  'label' => __( 'Behavior', 'neoadaptive-ai-support' ), 'icon' => $icon_behavior, 'admin_only' => true ),
					array( 'slug' => 'settings-design',    'page' => 'ecomai-settings-design',    'label' => __( 'Design', 'neoadaptive-ai-support' ), 'icon' => $icon_design, 'admin_only' => true ),
				),
			),
		);

		// Upgrade screen.
		if ( ECOMAI_Edition::show_upgrade_page() ) {
			foreach ( $sections as $i => $section ) {
				if ( 'settings' === $section['key'] ) {
					array_splice( $sections[ $i ]['items'], 1, 0, array( array( 'slug' => 'upgrade', 'page' => 'ecomai-upgrade', 'label' => __( 'Upgrade to Pro', 'neoadaptive-ai-support' ), 'icon' => $icon_key, 'admin_only' => true ) ) );
				}
			}
		}

		/**
		 * Sections and entries of the plugin's side navigation. A filter adds its screens to a
		 * section (keys: overview, inbox, knowledge, settings) or adds a section. Entry keys: slug
		 * (view), page (menu slug), label, icon (SVG), admin_only, class (extra CSS class, optional).
		 *
		 * @param array $sections Sections.
		 */
		$sections = (array) apply_filters( 'ecomai_admin_nav_sections', $sections );

		foreach ( $sections as $section ) {
			// Filter items by role.
			$visible = array();
			foreach ( $section['items'] as $item ) {
				if ( ! empty( $item['admin_only'] ) && ! $is_admin ) {
					continue;
				}
				// An entry whose screen file is missing is left out.
				if ( ! ECOMAI_Edition::has_view( $item['slug'] ) ) {
					continue;
				}
				$visible[] = $item;
			}
			if ( empty( $visible ) ) {
				continue;
			}

			echo '<div class="ecomai-nav-section-header" data-section="' . esc_attr( $section['key'] ) . '">';
			echo '<span class="ecomai-nav-section-icon" aria-hidden="true">' . esc_html( $section['section_icon'] ) . '</span>';
			echo '<span class="ecomai-nav-section-label">' . esc_html( $section['label'] ) . '</span>';
			echo '</div>';

			echo '<div class="ecomai-nav-section-items">';
			foreach ( $visible as $item ) {
				$is_active = $current === $item['slug'] ? ' active' : '';
				$url       = admin_url( 'admin.php?page=' . $item['page'] );
				$nav_classes = 'ecomai-nav-item' . $is_active;
				if ( ! empty( $item['class'] ) ) {
					$nav_classes .= ' ' . sanitize_html_class( (string) $item['class'] );
				}
				echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $nav_classes ) . '">';
				echo wp_kses( $item['icon'], ECOMAI_Assets::allowed_html() );
				echo '<span>' . esc_html( $item['label'] ) . '</span>';
				echo '</a>';
			}
			echo '</div>';
		}
	}

	/**
	 * Screen scripts (admin/assets/screens/NAME.js) a view needs besides the admin script.
	 * The Dashboard also takes the Conversations one, for its export button.
	 *
	 * @param string $view View name (get_current_view()).
	 * @return string[]
	 */
	public static function screen_scripts( $view ) {
		$map = array(
			'settings-api'      => array( 'api' ),
			'knowledge-base'    => array( 'knowledge' ),
			'settings-design'   => array( 'design' ),
			'settings-behavior' => array( 'behavior' ),
			'conversations'     => array( 'conversations' ),
			'dashboard'         => array( 'conversations', 'dashboard' ),
		);
		/**
		 * Names of the screen scripts (admin/assets/screens/NAME.js) loaded on an admin screen.
		 *
		 * @param string[] $scripts Script names.
		 * @param string   $view    View of the screen.
		 */
		return array_values( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'ecomai_admin_screen_scripts', isset( $map[ $view ] ) ? $map[ $view ] : array(), $view ) ) ) );
	}

	/**
	 * Determines the current view based on the page query param.
	 *
	 * @return string View slug.
	 */
	public function get_current_view() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'ecomai-dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: which admin screen is shown.

		$map = array(
			'ecomai-dashboard'          => 'dashboard',
			'ecomai-settings'           => 'settings-api',
			'ecomai-settings-api'       => 'settings-api',
			'ecomai-upgrade'            => 'upgrade',
			'ecomai-settings-behavior'  => 'settings-behavior',
			'ecomai-settings-design'    => 'settings-design',
			'ecomai-knowledge-base'     => 'knowledge-base',
			'ecomai-conversations'      => 'conversations',
			'ecomai-canned-responses'   => 'canned-responses',
		);
		// Screens added through a filter name their view ('view', else the slug without "ecomai-").
		foreach ( (array) apply_filters( 'ecomai_admin_menu_pages', array() ) as $extra ) {
			if ( ! empty( $extra['slug'] ) ) {
				$map[ $extra['slug'] ] = ! empty( $extra['view'] ) ? (string) $extra['view'] : preg_replace( '/^ecomai-/', '', (string) $extra['slug'] );
			}
		}

		return $map[ $page ] ?? 'dashboard';
	}

	// -------------------------------------------------------------------------
	// Helpers shared with the views and the AJAX handler classes. The handlers
	// themselves live in one file per subject, created in the constructor.
	// -------------------------------------------------------------------------

	/**
	 * Open conversations for the Dashboard's live view: the counts, and one small record per conversation
	 * (who, what about, with whom, for how long).
	 *
	 * @return array { open:int, waiting:int, with_agent:int, list: array<int,array> }
	 */
	public static function dashboard_live_data() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		// The same rule as the "active right now" figure (ECOMAI_Conversation::get_extended_stats()), so the
		// sentence, the dots and that figure always agree: an "active" conversation counts only while its
		// visitor is still there (seen in the last five minutes).
		$internal_like = $wpdb->esc_like( 'internal_' ) . '%';
		$recent        = ECOMAI_Conversation::site_time_ago( 5 * MINUTE_IN_SECONDS );
		$data          = array( 'open' => 0, 'waiting' => 0, 'with_agent' => 0, 'list' => array() );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the table name is interpolated; every value is a placeholder.
		$counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT status, COUNT(*) AS n FROM {$table}
				 WHERE status IN ('active','with_agent','escalated')
				   AND session_id NOT LIKE %s
				   AND ( archived = 0 OR archived IS NULL )
				   AND ( status IN ('with_agent','escalated')
				       OR user_presence_at >= %s
				       OR updated_at >= %s )
				 GROUP BY status",
				$internal_like,
				$recent,
				$recent
			),
			ARRAY_A
		);
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_name, status, tags, updated_at FROM {$table}
				 WHERE status IN ('active','with_agent','escalated')
				   AND session_id NOT LIKE %s
				   AND ( archived = 0 OR archived IS NULL )
				   AND ( status IN ('with_agent','escalated')
				       OR user_presence_at >= %s
				       OR updated_at >= %s )
				 ORDER BY FIELD( status, 'escalated', 'with_agent', 'active' ), updated_at DESC LIMIT 90",
				$internal_like,
				$recent,
				$recent
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $counts as $c ) {
			$n             = (int) $c['n'];
			$data['open'] += $n;
			if ( 'escalated' === $c['status'] ) {
				$data['waiting'] = $n;
			} elseif ( 'with_agent' === $c['status'] ) {
				$data['with_agent'] = $n;
			}
		}

		$now = time();
		foreach ( (array) $rows as $r ) {
			$tag            = trim( (string) strtok( (string) $r['tags'], ',' ) );
			$stamp          = $r['updated_at'] ? ECOMAI_Conversation::site_time_to_unix( $r['updated_at'] ) : 0;
			$data['list'][] = array(
				'id'   => (int) $r['id'],
				'name' => '' !== trim( (string) $r['user_name'] ) ? (string) $r['user_name'] : __( 'Visitor', 'neoadaptive-ai-support' ),
				'kind' => 'escalated' === $r['status'] ? 'wait' : ( 'with_agent' === $r['status'] ? 'agent' : 'ai' ),
				'what' => '' !== $tag ? ucfirst( str_replace( '_', ' ', $tag ) ) : '',
				'min'  => $stamp ? max( 0, (int) floor( ( $now - $stamp ) / 60 ) ) : 0,
			);
		}
		return $data;
	}

	/**
	 * The sentence at the top of the Dashboard, built from the live counts. Returns escaped HTML.
	 *
	 * @param array $live    Result of dashboard_live_data().
	 * @param bool  $has_key Whether an AI provider key is configured.
	 * @return string
	 */
	public static function dashboard_hero_sentence( $live, $has_key ) {
		if ( ! $has_key ) {
			return esc_html__( 'Your assistant is not connected yet. Add an AI provider key and it starts answering.', 'neoadaptive-ai-support' );
		}
		$open    = (int) $live['open'];
		$waiting = (int) $live['waiting'];
		$b_open  = '<b class="ecomai-dn-num">' . esc_html( number_format_i18n( $open ) ) . '</b>';
		$b_wait  = '<b class="ecomai-dn-num ecomai-dn-num--wait">' . esc_html( number_format_i18n( $waiting ) ) . '</b>';
		if ( 0 === $open ) {
			return esc_html__( 'Your assistant is ready. No conversation is open right now.', 'neoadaptive-ai-support' );
		}
		/* translators: %s: number of open conversations. */
		$first = sprintf( esc_html( _n( 'Your assistant is answering. %s conversation is open', 'Your assistant is answering. %s conversations are open', $open, 'neoadaptive-ai-support' ) ), $b_open );
		if ( 0 === $waiting ) {
			return $first . esc_html__( ', and no one is waiting for a person.', 'neoadaptive-ai-support' );
		}
		/* translators: %s: number of customers waiting for a person. Continues the sentence about open conversations. */
		return $first . sprintf( esc_html( _n( ', and %s customer is waiting for a person.', ', and %s customers are waiting for a person.', $waiting, 'neoadaptive-ai-support' ) ), $b_wait );
	}

	/**
	 * "Handled by" chip of a conversations-table row. Shared by the view and
	 * the polling refresh so both render the same column.
	 *
	 * @param array|null $handler   Latest engaged agent session: array( 'agent_id', 'agent_name' ), or null.
	 * @param bool       $escalated Whether the conversation was escalated.
	 * @return string Escaped HTML.
	 */
	public static function conversation_handler_chip( $handler, $escalated ) {
		if ( is_array( $handler ) && ! empty( $handler['agent_name'] ) ) {
			$url = add_query_arg( array( 'page' => 'ecomai-conversations', 'handler' => (int) $handler['agent_id'] ), admin_url( 'admin.php' ) );
			return '<a class="ecomai-handler-chip ecomai-handler-chip--agent" href="' . esc_url( $url ) . '" title="' . esc_attr__( 'Filter by this agent', 'neoadaptive-ai-support' ) . '">' . esc_html( $handler['agent_name'] ) . '</a>';
		}
		if ( $escalated ) {
			$title = __( 'Escalated but not yet taken over', 'neoadaptive-ai-support' );
			$url   = add_query_arg( array( 'page' => 'ecomai-conversations', 'handler' => 'unhandled' ), admin_url( 'admin.php' ) );
			return '<a class="ecomai-handler-chip ecomai-handler-chip--unhandled" href="' . esc_url( $url ) . '" title="' . esc_attr( $title ) . '">' . esc_html__( 'Unhandled', 'neoadaptive-ai-support' ) . '</a>';
		}
		$url = add_query_arg( array( 'page' => 'ecomai-conversations', 'handler' => 'ai' ), admin_url( 'admin.php' ) );
		return '<a class="ecomai-handler-chip ecomai-handler-chip--ai" href="' . esc_url( $url ) . '" title="' . esc_attr__( 'AI-only conversations', 'neoadaptive-ai-support' ) . '">' . esc_html__( 'AI', 'neoadaptive-ai-support' ) . '</a>';
	}

	/**
	 * Render canned responses management page
	 */
	public function render_canned_responses_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'neoadaptive-ai-support' ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		$responses = ECOMAI_Canned_Responses::get_all( false );
		$categories = ECOMAI_Canned_Responses::get_categories();
		$view_file = plugin_dir_path( __FILE__ ) . '/views/canned-responses.php';

		?>
		<button class="ecomai-mobile-menu-toggle" id="ecomai-mobile-menu-toggle" title="<?php esc_attr_e( 'Toggle Menu', 'neoadaptive-ai-support' ); ?>">
			<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
		</button>
		<div class="ecomai-admin-wrapper" id="ecomai-admin-wrapper">
			<?php ECOMAI_Assets::print_inline_script( 'ecomai-dark-mode', "if(localStorage.getItem('ecomai_dark_mode')==='1')document.getElementById('ecomai-admin-wrapper').classList.add('ecomai-dark');" ); ?>
			<?php
			// The side menu folds to a strip of icons and opens when the pointer or the keyboard reaches it,
			// unless this browser was told to keep it open (the pin beside the title). Set before the menu
			// is drawn so the page does not jump.
			ECOMAI_Assets::print_inline_script( 'ecomai-menu-rail', "try{if(localStorage.getItem('ecomai_menu_pinned')!=='1')document.getElementById('ecomai-admin-wrapper').classList.add('ecomai-rail');}catch(e){document.getElementById('ecomai-admin-wrapper').classList.add('ecomai-rail');}" );
			?>
			<div class="ecomai-admin-sidebar">
				<div class="ecomai-admin-logo">
					<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
					<span><?php esc_html_e( 'AI Assistant', 'neoadaptive-ai-support' ); ?></span>
					<button type="button" class="ecomai-rail-pin" id="ecomai-rail-pin" aria-pressed="false"
						data-label-pin="<?php esc_attr_e( 'Keep the menu open', 'neoadaptive-ai-support' ); ?>"
						data-label-unpin="<?php esc_attr_e( 'Let the menu fold away', 'neoadaptive-ai-support' ); ?>"
						title="<?php esc_attr_e( 'Keep the menu open', 'neoadaptive-ai-support' ); ?>"
						aria-label="<?php esc_attr_e( 'Keep the menu open', 'neoadaptive-ai-support' ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 17v5"></path><path d="M9 3h6l-1 6 3 4H7l3-4z"></path></svg>
					</button>
				</div>
				<?php $this->render_shell_controls(); ?>
				<div class="ecomai-admin-dm-row">
					<?php $this->render_theme_switch(); ?>
				</div>
				<nav class="ecomai-admin-nav">
					<?php $this->render_nav_items(); ?>
				</nav>
				<div class="ecomai-admin-sidebar-footer">
					<span><?php echo esc_html( 'v' . ECOMAI_VERSION ); ?></span>
				</div>
			</div>
			<div class="ecomai-admin-content">
				<?php include $view_file; ?>
		<?php
		// Closes the content area and the frame, with the same footer as the other screens.
		$this->render_page_close();
	}
}
