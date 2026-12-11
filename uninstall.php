<?php
/**
 * Removes the PayNimbo gateway settings when the plugin is deleted.
 *
 * @package PayNimboForWooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_paynimbo_settings' );
