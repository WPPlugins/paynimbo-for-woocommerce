<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PayNimbo_For_WooCommerce {

	private static ?self $instance = null;

	public static function instance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'bootstrap' ), 11 );
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
		add_filter( 'plugin_action_links_' . PAYNIMBO_WOOCOMMERCE_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	public function bootstrap(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Payment_Gateway' ) ) {
			add_action( 'admin_notices', array( $this, 'missing_woocommerce_notice' ) );
			return;
		}

		require_once PAYNIMBO_WOOCOMMERCE_PATH . 'includes/class-paynimbo-currency.php';
		require_once PAYNIMBO_WOOCOMMERCE_PATH . 'includes/class-paynimbo-gateway.php';
		require_once PAYNIMBO_WOOCOMMERCE_PATH . 'includes/class-paynimbo-webhook.php';

		add_filter( 'woocommerce_payment_gateways', array( $this, 'register_gateway' ) );
		// 'woocommerce_blocks_loaded' já disparou em plugins_loaded:10 (antes deste bootstrap, prioridade 11).
		$this->register_blocks_integration();
		add_action( 'rest_api_init', array( 'PayNimbo_Webhook_Controller', 'register_routes' ) );
	}

	public function declare_hpos_compatibility(): void {
		if ( ! class_exists( 'Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}

		Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			PAYNIMBO_WOOCOMMERCE_FILE,
			true
		);
	}

	public function register_gateway( array $gateways ): array {
		$gateways[] = 'PayNimbo_Gateway';
		return $gateways;
	}

	public function register_blocks_integration(): void {
		// O ficheiro da integração estende uma classe dos Blocks: só é carregado se essa classe existir.
		if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}

		require_once PAYNIMBO_WOOCOMMERCE_PATH . 'includes/class-paynimbo-blocks-integration.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ): void {
				$registry->register( new PayNimbo_Blocks_Integration() );
			}
		);
	}

	public function plugin_action_links( array $links ): array {
		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=paynimbo' );
		$links[]      = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'paynimbo-for-woocommerce' ) . '</a>';
		return $links;
	}

	public function missing_woocommerce_notice(): void {
		echo '<div class="notice notice-warning"><p>' . esc_html__(
			'PayNimbo for WooCommerce requires WooCommerce to be active.',
			'paynimbo-for-woocommerce'
		) . '</p></div>';
	}
}
