<?php
/**
 * Plugin Name: PayNimbo for WooCommerce
 * Description: PayNimbo payment gateway for WooCommerce, with Blocks checkout support, automatic USD conversion for non-USD store currencies, and webhook confirmation.
 * Version: 1.1.2
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: Inovstudios / Rodrigo
 * Text Domain: paynimbo-for-woocommerce
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package PayNimboForWooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'PayNimbo for WooCommerce requires PHP 8.1 or newer. The plugin is inactive until PHP is updated.', 'paynimbo-for-woocommerce' ) . '</p></div>';
		}
	);
	return;
}

define( 'PAYNIMBO_WOOCOMMERCE_VERSION', '1.1.2' );
define( 'PAYNIMBO_WOOCOMMERCE_FILE', __FILE__ );
define( 'PAYNIMBO_WOOCOMMERCE_PATH', plugin_dir_path( __FILE__ ) );
define( 'PAYNIMBO_WOOCOMMERCE_URL', plugin_dir_url( __FILE__ ) );
define( 'PAYNIMBO_WOOCOMMERCE_BASENAME', plugin_basename( __FILE__ ) );

require_once PAYNIMBO_WOOCOMMERCE_PATH . 'includes/class-paynimbo-for-woocommerce.php';

PayNimbo_For_WooCommerce::instance();
