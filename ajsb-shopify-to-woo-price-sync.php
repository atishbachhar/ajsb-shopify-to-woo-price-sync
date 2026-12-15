<?php
/**
 * Plugin Name:          AJSB – Shopify to Woo Price Sync
 * Description:          Manually synchronize prices, stock and descriptions from Shopify to existing WooCommerce products with one click. No automatic or scheduled syncing.
 * Version:              1.1.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          ajsb-shopify-to-woo-price-sync
 *
 * @package AJSB
 */

defined( 'ABSPATH' ) || exit;

define( 'AJSB_VERSION', '1.1.0' );
define( 'AJSB_FILE', __FILE__ );
define( 'AJSB_DIR', plugin_dir_path( __FILE__ ) );
define( 'AJSB_URL', plugin_dir_url( __FILE__ ) );

// Shopify Admin API version. Override in wp-config.php if needed.
if ( ! defined( 'AJSB_API_VERSION' ) ) {
	define( 'AJSB_API_VERSION', '2026-07' );
}

require_once AJSB_DIR . 'includes/class-ajsb-settings.php';
require_once AJSB_DIR . 'includes/class-ajsb-api.php';
require_once AJSB_DIR . 'includes/class-ajsb-sync.php';
require_once AJSB_DIR . 'includes/class-ajsb-product-fields.php';
require_once AJSB_DIR . 'includes/class-ajsb-admin.php';

// The plugin touches products only, but declare HPOS compatibility so WooCommerce does not warn.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', AJSB_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'AJSB – Shopify to Woo Price Sync requires WooCommerce to be installed and active.', 'ajsb-shopify-to-woo-price-sync' ) .
						'</p></div>';
				}
			);
			return;
		}

		if ( is_admin() ) {
			AJSB_Admin::init();
			AJSB_Product_Fields::init();
		}
	}
);
