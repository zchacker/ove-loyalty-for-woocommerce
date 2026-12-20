<?php
/**
 * Plugin Name: OVE Loyalty
 * Description: Connect your WooCommerce store to OVE.
 * Version: 0.5.6
 * Author: OVE
 * Author URI: https://ovemenu.com/
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: ove-loyalty-for-woocommerce
 * Domain Path: /languages
 */

namespace OveLoyalty\WooCommerce;

defined( 'ABSPATH' ) || exit;

define( 'OVE_WC_PLUGIN_FILE', __FILE__ );

add_action( 'before_woocommerce_init', static function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', static function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	require_once __DIR__ . '/includes/connection.php';
	require_once __DIR__ . '/includes/purchases.php';
	require_once __DIR__ . '/includes/refunds.php';
	require_once __DIR__ . '/includes/thank-you.php';
	require_once __DIR__ . '/includes/account-wallet.php';
	require_once __DIR__ . '/includes/wallet-email.php';
	if ( is_admin() ) {
		require_once __DIR__ . '/includes/settings.php';
	}
} );

add_action( 'init', static function () {
	// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Load bundled translations for self-hosted installations.
	load_plugin_textdomain( 'ove-loyalty-for-woocommerce', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );
