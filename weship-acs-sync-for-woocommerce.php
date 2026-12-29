<?php
/**
 * Plugin Name:       WSE ACS Sync for WooCommerce
 * Description:       Connects WooCommerce with ACS (Weship). Syncs orders to ACS for fulfillment and receives shipment status, tracking, inventory and weather-hold updates back into WooCommerce.
 * Version:           2.0.10
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Advatix
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       weship-acs-sync-for-woocommerce
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 *
 * WC requires at least: 6.0
 * WC tested up to:      9.9
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

define( 'WESHIP_ACS_SYNC_VERSION', '2.0.10' );
define( 'WESHIP_ACS_SYNC_DB_VERSION', '3' );
define( 'WESHIP_ACS_SYNC_FILE', __FILE__ );
define( 'WESHIP_ACS_SYNC_PATH', plugin_dir_path( __FILE__ ) );
define( 'WESHIP_ACS_SYNC_URL', plugin_dir_url( __FILE__ ) );

// Declare HPOS (High-Performance Order Storage) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

require_once WESHIP_ACS_SYNC_PATH . 'includes/class-weship-acs-sync-plugin.php';

/**
 * Returns the main plugin instance.
 *
 * @return Weship_ACS_Sync_Plugin
 */
function weship_acs_sync() {
	return Weship_ACS_Sync_Plugin::instance();
}

register_activation_hook( __FILE__, array( 'Weship_ACS_Sync_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Weship_ACS_Sync_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', 'weship_acs_sync' );
