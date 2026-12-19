<?php
/**
 * Small helper: whether the Upgrade screen is shown, the label it prints, and where admin
 * views are found. Nothing is stored.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static edition helper.
 */
class ECOMAI_Edition {

	/**
	 * Public pricing page (linked from the Upgrade screen).
	 */
	const PRICING_URL = 'https://ecommerce-ai-assistant.com/pricing';

	/**
	 * Admin page slug of the "Upgrade to Pro" screen.
	 */
	const UPGRADE_PAGE = 'ecomai-upgrade';

	/**
	 * Whether the Upgrade screen and its menu entry are shown.
	 *
	 * @return bool
	 */
	public static function show_upgrade_page() {
		/**
		 * Filters whether the Upgrade screen and its menu entry are shown.
		 *
		 * @param bool $show Default true.
		 */
		return (bool) apply_filters( 'ecomai_show_upgrade_page', true );
	}

	/**
	 * Translated label shown on the Upgrade screen.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Free edition', 'neoadaptive-ai-support' );
	}

	/**
	 * True when an admin view file exists.
	 *
	 * @param string $view View slug, e.g. 'dashboard'.
	 * @return bool
	 */
	public static function has_view( $view ) {
		return '' !== self::view_path( $view );
	}

	/**
	 * Full path of an admin view. Empty string when there is no such view.
	 *
	 * @param string $view View slug, e.g. 'dashboard'.
	 * @return string
	 */
	public static function view_path( $view ) {
		$own = ECOMAI_PLUGIN_DIR . 'admin/views/' . $view . '.php';
		if ( file_exists( $own ) ) {
			return $own;
		}
		/**
		 * Filters the file of an admin screen registered through `ecomai_admin_menu_pages`.
		 *
		 * @param string $path Full path, '' when none.
		 * @param string $view View slug.
		 */
		$path = apply_filters( 'ecomai_view_path', '', (string) $view );
		return is_string( $path ) && '' !== $path && file_exists( $path ) ? $path : '';
	}

}
