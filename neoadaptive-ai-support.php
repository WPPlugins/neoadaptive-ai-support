<?php
/**
 * Plugin Name: NeoAdaptive AI Support for WooCommerce
 * Plugin URI:  https://ecommerce-ai-assistant.com/
 * Description: A fully integrated AI-powered chatbot for WordPress + WooCommerce. Knowledge base agent, sales agent, and after-sale support agent in one plugin.
 * Version:     2.10.22
 * Author:      Ram Bouda
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: neoadaptive-ai-support
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Another copy of this plugin is already running (for example the old
// "E-commerce AI Assistant" folder, still active during the switch to this one).
// Two copies cannot run together: this one stays off and says so.
if ( defined( 'ECOMAI_VERSION' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'NeoAdaptive AI Support is waiting: another copy of the plugin (an older version under another name) is still active. Deactivate the older copy on the Plugins screen; your settings and conversations are kept.', 'neoadaptive-ai-support' ) . '</p></div>';
			}
		}
	);
	return;
}

define( 'ECOMAI_VERSION', '2.10.22' );
define( 'ECOMAI_PLUGIN_FILE', __FILE__ );
define( 'ECOMAI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ECOMAI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'ECOMAI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * WooCommerce features this plugin works with: the order tables (HPOS, the default storage of new
 * stores; orders are read through WooCommerce's order API, and the one direct query handles both
 * storages) and the block-based cart and checkout (orders placed there are handled through the Store
 * API hook as well). Without this, WooCommerce lists the plugin as incompatible.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ECOMAI_PLUGIN_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ECOMAI_PLUGIN_FILE, true );
		}
	}
);

require_once ECOMAI_PLUGIN_DIR . 'includes/plugin-bootstrap.php';
