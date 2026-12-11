<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

class PayNimbo_Blocks_Integration extends AbstractPaymentMethodType {

	protected $name = 'paynimbo';

	protected $settings = array();

	public function initialize(): void {
		$this->settings = get_option( 'woocommerce_paynimbo_settings', array() );
	}

	public function is_active(): bool {
		if ( ( $this->settings['enabled'] ?? 'no' ) !== 'yes' || empty( $this->settings['api_key'] ) || empty( $this->settings['webhook_secret'] ) ) {
			return false;
		}

		$currency = strtoupper( (string) ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD' ) );
		if ( in_array( $currency, array( 'USD', 'USDC' ), true ) ) {
			return true;
		}

		return null !== PayNimbo_Currency::get_exchange_rate( $currency );
	}

	public function get_payment_method_script_handles(): array {
		$handle      = 'paynimbo-for-woocommerce-blocks';
		$script_path = 'assets/js/blocks-checkout.js';
		$script_url  = PAYNIMBO_WOOCOMMERCE_URL . $script_path;
		$script_file = PAYNIMBO_WOOCOMMERCE_PATH . $script_path;

		wp_register_script(
			$handle,
			$script_url,
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-i18n' ),
			file_exists( $script_file ) ? (string) filemtime( $script_file ) : PAYNIMBO_WOOCOMMERCE_VERSION,
			true
		);

		wp_add_inline_script(
			$handle,
			'window.PaynimboBlocksData = ' . wp_json_encode( $this->get_payment_method_data() ) . ';',
			'before'
		);

		return array( $handle );
	}

	public function get_payment_method_data(): array {
		$title       = (string) ( $this->settings['title'] ?? __( 'Pay with PayNimbo', 'paynimbo-for-woocommerce' ) );
		$description = (string) ( $this->settings['description'] ?? __( 'You will be redirected to PayNimbo to complete the payment with USDC on Base.', 'paynimbo-for-woocommerce' ) );
		$message     = $this->get_checkout_amount_message();

		if ( null !== $message ) {
			$description = trim( $description . ' ' . $message );
		}

		return array(
			'title'           => $title,
			'description'     => $description,
			'supports'        => array( 'products' ),
			'paymentMethodId' => 'paynimbo',
		);
	}

	private function get_checkout_amount_message(): ?string {
		$currency = strtoupper( (string) ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD' ) );
		if ( in_array( $currency, array( 'USD', 'USDC' ), true ) ) {
			return null;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}

		$cart_total = WC()->cart->get_total( 'edit' );
		if ( ! is_numeric( $cart_total ) ) {
			return null;
		}

		$margin = $this->get_fx_margin();
		return PayNimbo_Currency::get_usdc_estimate_message( (float) $cart_total, $currency, $margin );
	}

	private function get_fx_margin(): float {
		$margin = $this->settings['fx_margin'] ?? '0';
		if ( ! is_numeric( $margin ) ) {
			return 0.0;
		}

		$margin = (float) $margin;
		if ( $margin < 0 ) {
			return 0.0;
		}

		if ( $margin > 20 ) {
			return 20.0;
		}

		return round( $margin, 2 );
	}
}
