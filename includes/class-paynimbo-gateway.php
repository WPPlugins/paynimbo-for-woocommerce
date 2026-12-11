<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PayNimbo_Gateway extends WC_Payment_Gateway {

	private const DEFAULT_API_BASE_URL = 'https://paynimbo.com/api/commerce';

	public function __construct() {
		$this->id                 = 'paynimbo';
		$this->method_title       = __( 'PayNimbo', 'paynimbo-for-woocommerce' );
		$this->method_description = __( 'Accept USDC on Base through PayNimbo.', 'paynimbo-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = (string) $this->get_option( 'title', __( 'Pay with PayNimbo', 'paynimbo-for-woocommerce' ) );
		$this->description = (string) $this->get_option(
			'description',
			__( 'You will be redirected to PayNimbo to complete the payment with USDC on Base.', 'paynimbo-for-woocommerce' )
		);
		$this->enabled     = (string) $this->get_option( 'enabled', 'no' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'maybe_show_notice' ) );
		add_filter( 'woocommerce_gateway_description', array( $this, 'filter_gateway_description' ), 10, 2 );
		add_action( 'woocommerce_thankyou_paynimbo', array( $this, 'thankyou_message' ) );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'email_after_order_table' ), 20, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details_after_table' ) );
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'paynimbo-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable PayNimbo payments', 'paynimbo-for-woocommerce' ),
				'default' => 'no',
			),
			'title'          => array(
				'title'       => __( 'Title', 'paynimbo-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Title shown to customers at checkout.', 'paynimbo-for-woocommerce' ),
				'default'     => __( 'Pay with PayNimbo', 'paynimbo-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'    => array(
				'title'       => __( 'Description', 'paynimbo-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Short checkout description for the payment method.', 'paynimbo-for-woocommerce' ),
				'default'     => __( 'You will be redirected to PayNimbo to complete the payment with USDC on Base.', 'paynimbo-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'mode'           => array(
				'title'       => __( 'Mode', 'paynimbo-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Use a test key for sandbox payments or a live key for production.', 'paynimbo-for-woocommerce' ),
				'default'     => 'test',
				'desc_tip'    => true,
				'options'     => array(
					'test' => __( 'Test', 'paynimbo-for-woocommerce' ),
					'live' => __( 'Live', 'paynimbo-for-woocommerce' ),
				),
			),
			'api_key'        => array(
				'title'       => __( 'API key', 'paynimbo-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'PayNimbo API key. Test keys start with ipk_test_ and live keys start with ipk_live_.', 'paynimbo-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook secret', 'paynimbo-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Secret used to verify PayNimbo webhook signatures.', 'paynimbo-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'fx_margin'      => array(
				'title'             => __( 'FX margin', 'paynimbo-for-woocommerce' ),
				'type'              => 'number',
				'description'       => __( 'Optional percentage added to the USD conversion rate for non-USD store currencies.', 'paynimbo-for-woocommerce' ),
				'default'           => '0',
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '20',
					'step' => '0.01',
				),
			),
		);
	}

	public function validate_fx_margin_field( $key, $value ): string {
		$margin = is_numeric( $value ) ? (float) $value : 0.0;
		if ( $margin < 0 ) {
			$margin = 0.0;
		}

		if ( $margin > 20 ) {
			$margin = 20.0;
		}

		return number_format( $margin, 2, '.', '' );
	}

	public function maybe_show_notice(): void {
		if ( $this->enabled !== 'yes' || ! is_checkout() ) {
			return;
		}

		if ( ! $this->get_option( 'api_key' ) || ! $this->get_option( 'webhook_secret' ) ) {
			wc_print_notice(
				__( 'PayNimbo is enabled, but the API key or webhook secret is still missing.', 'paynimbo-for-woocommerce' ),
				'notice'
			);
		}
	}

	public function is_available(): bool {
		if ( $this->enabled !== 'yes' || ! $this->get_option( 'api_key' ) || ! $this->get_option( 'webhook_secret' ) ) {
			return false;
		}

		$currency = $this->get_store_currency();
		if ( in_array( $currency, array( 'USD', 'USDC' ), true ) ) {
			return true;
		}

		return null !== PayNimbo_Currency::get_exchange_rate( $currency );
	}

	public function filter_gateway_description( string $description, string $payment_method_id ): string {
		if ( $payment_method_id !== $this->id || ! $this->should_show_checkout_estimate() ) {
			return $description;
		}

		$message = $this->get_checkout_amount_message();
		if ( null === $message ) {
			return $description;
		}

		if ( str_contains( $description, $message ) ) {
			return $description;
		}

		return trim( $description . ' ' . $message );
	}

	public function thankyou_message( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$message = $this->get_order_amount_message( $order );
		if ( null === $message ) {
			return;
		}

		echo '<p class="paynimbo-order-message">' . esc_html( $message ) . '</p>';
	}

	public function email_after_order_table( $order, $sent_to_admin, $plain_text, $email ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$message = $this->get_order_amount_message( $order );
		if ( null === $message ) {
			return;
		}

		if ( $plain_text ) {
			echo PHP_EOL . esc_html( $message ) . PHP_EOL;
			return;
		}

		echo '<p>' . esc_html( $message ) . '</p>';
	}

	public function order_details_after_table( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$message = $this->get_order_amount_message( $order );
		if ( null === $message ) {
			return;
		}

		echo '<p class="paynimbo-order-message">' . esc_html( $message ) . '</p>';
	}

	private function should_show_checkout_estimate(): bool {
		return function_exists( 'is_checkout' ) && is_checkout() && ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() );
	}

	private function get_checkout_amount_message(): ?string {
		$currency = $this->get_store_currency();
		if ( in_array( $currency, array( 'USD', 'USDC' ), true ) ) {
			return null;
		}

		$cart_total = $this->get_current_cart_total();
		if ( null === $cart_total ) {
			return null;
		}

		return PayNimbo_Currency::get_usdc_estimate_message( $cart_total, $currency, $this->get_fx_margin() );
	}

	private function get_order_amount_message( WC_Order $order ): ?string {
		$currency  = strtoupper( (string) $order->get_currency() );
		$usd_total = $order->get_meta( '_paynimbo_usd_total', true );

		if ( is_numeric( $usd_total ) ) {
			return sprintf(
				/* translators: %s is the approximate amount charged in USDC. */
				__( 'Amount charged: ≈ %s USDC.', 'paynimbo-for-woocommerce' ),
				number_format( (float) $usd_total, 2, '.', '' )
			);
		}

		if ( in_array( $currency, array( 'USD', 'USDC' ), true ) ) {
			return sprintf(
				/* translators: %s is the approximate amount charged in USDC. */
				__( 'Amount charged: ≈ %s USDC.', 'paynimbo-for-woocommerce' ),
				number_format( (float) $order->get_total(), 2, '.', '' )
			);
		}

		return null;
	}

	private function get_current_cart_total(): ?float {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}

		$cart_total = WC()->cart->get_total( 'edit' );
		if ( ! is_numeric( $cart_total ) ) {
			return null;
		}

		return (float) $cart_total;
	}

	private function get_store_currency(): string {
		if ( function_exists( 'get_woocommerce_currency' ) ) {
			return strtoupper( (string) get_woocommerce_currency() );
		}

		return 'USD';
	}

	private function get_api_base_url(): string {
		$base_url = apply_filters( 'paynimbo_api_base_url', self::DEFAULT_API_BASE_URL, $this );
		return untrailingslashit( (string) $base_url );
	}

	private function get_api_key(): string {
		return trim( (string) $this->get_option( 'api_key', '' ) );
	}

	private function get_webhook_secret(): string {
		return trim( (string) $this->get_option( 'webhook_secret', '' ) );
	}

	private function get_mode(): string {
		$mode = (string) $this->get_option( 'mode', 'test' );
		return $mode === 'live' ? 'live' : 'test';
	}

	private function get_fx_margin(): float {
		$margin = $this->get_option( 'fx_margin', '0' );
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

	private function api_request( string $path, array $body ): array|WP_Error {
		$response = wp_remote_post(
			$this->get_api_base_url() . $path,
			array(
				'timeout' => 45,
				'headers' => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json; charset=utf-8',
					'X-CC-Api-Key' => $this->get_api_key(),
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );
		$decoded  = json_decode( $raw_body, true );

		if ( $status < 200 || $status >= 300 ) {
			$message = __( 'PayNimbo rejected the payment request.', 'paynimbo-for-woocommerce' );
			if ( is_array( $decoded ) && isset( $decoded['error']['message'] ) && is_string( $decoded['error']['message'] ) ) {
				$message = $decoded['error']['message'];
			} elseif ( is_array( $decoded ) && isset( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
				$message = $decoded['message'];
			}

			return new WP_Error(
				'paynimbo_api_error',
				$message,
				array(
					'status' => $status,
					'body'   => $decoded,
				)
			);
		}

		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'paynimbo_invalid_response', __( 'PayNimbo returned an invalid response.', 'paynimbo-for-woocommerce' ) );
		}

		return $decoded;
	}

	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'We could not find the order to create the PayNimbo charge.', 'paynimbo-for-woocommerce' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$store_currency = strtoupper( (string) $order->get_currency() );
		$order_total    = (float) $order->get_total();
		$margin         = $this->get_fx_margin();

		$api_key        = $this->get_api_key();
		$webhook_secret = $this->get_webhook_secret();
		if ( $api_key === '' || $webhook_secret === '' ) {
			wc_add_notice(
				__( 'Configure the PayNimbo API key and webhook secret before taking payments.', 'paynimbo-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		if ( $this->get_mode() === 'test' && ! str_starts_with( $api_key, 'ipk_test_' ) ) {
			wc_add_notice(
				__( 'The selected mode is Test, but the API key does not start with ipk_test_.', 'paynimbo-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		if ( $this->get_mode() === 'live' && ! str_starts_with( $api_key, 'ipk_live_' ) ) {
			wc_add_notice(
				__( 'The selected mode is Live, but the API key does not start with ipk_live_.', 'paynimbo-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		$conversion = PayNimbo_Currency::convert_amount_to_usd( $order_total, $store_currency, $margin );
		if ( null === $conversion ) {
			wc_add_notice(
				__( 'PayNimbo could not calculate a USD amount for this order right now. Please try again later.', 'paynimbo-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		$usd_total      = (float) $conversion['usd_total'];
		$local_currency = in_array( $store_currency, array( 'USD', 'USDC' ), true ) ? $store_currency : 'USD';
		$payload        = array(
			// translators: %s: WooCommerce order number.
			'name'         => sprintf( __( 'WooCommerce order #%s', 'paynimbo-for-woocommerce' ), (string) $order->get_order_number() ),
			// translators: %s: store name.
			'description'  => sprintf( __( 'Payment for %s', 'paynimbo-for-woocommerce' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'pricing_type' => 'fixed_price',
			'local_price'  => array(
				'amount'   => number_format( $usd_total, 2, '.', '' ),
				'currency' => $local_currency,
			),
			'metadata'     => array(
				'order_id'     => (string) $order->get_id(),
				'order_number' => (string) $order->get_order_number(),
				'order_key'    => (string) $order->get_order_key(),
				'email'        => (string) $order->get_billing_email(),
				'source'       => 'woocommerce',
			),
			'redirect_url' => $this->get_return_url( $order ),
			'cancel_url'   => $order->get_cancel_order_url_raw(),
		);

		$response = $this->api_request( '/charges', $payload );
		if ( is_wp_error( $response ) ) {
			wc_get_logger()->error(
				sprintf( 'PayNimbo charge creation failed for order %d: %s', $order->get_id(), $response->get_error_message() ),
				array( 'source' => 'paynimbo-for-woocommerce' )
			);
			wc_add_notice(
				sprintf(
					/* translators: %s is the gateway error message. */
					__( 'PayNimbo could not create the payment: %s', 'paynimbo-for-woocommerce' ),
					$response->get_error_message()
				),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		$charge = $response['data'] ?? $response;
		if ( ! is_array( $charge ) || empty( $charge['id'] ) || empty( $charge['hosted_url'] ) ) {
			wc_add_notice(
				__( 'PayNimbo returned an unexpected charge payload.', 'paynimbo-for-woocommerce' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		$order->update_meta_data( '_paynimbo_charge_id', sanitize_text_field( (string) $charge['id'] ) );
		$order->update_meta_data( '_paynimbo_checkout_url', esc_url_raw( (string) $charge['hosted_url'] ) );
		if ( ! empty( $charge['code'] ) && is_string( $charge['code'] ) ) {
			$order->update_meta_data( '_paynimbo_charge_code', sanitize_text_field( $charge['code'] ) );
		}
		$order->update_meta_data( '_paynimbo_mode', $this->get_mode() );
		$order->update_meta_data( '_paynimbo_original_currency', $store_currency );
		$order->update_meta_data( '_paynimbo_original_total', number_format( $order_total, 2, '.', '' ) );
		$order->update_meta_data( '_paynimbo_fx_rate', number_format( (float) $conversion['effective_rate'], 8, '.', '' ) );
		$order->update_meta_data( '_paynimbo_fx_base_rate', number_format( (float) $conversion['base_rate'], 8, '.', '' ) );
		$order->update_meta_data( '_paynimbo_fx_margin', number_format( $margin, 2, '.', '' ) );
		$order->update_meta_data( '_paynimbo_usd_total', number_format( $usd_total, 2, '.', '' ) );

		if ( ! in_array( $store_currency, array( 'USD', 'USDC' ), true ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: original total, 2: original currency, 3: USD total, 4: base FX rate, 5: margin. */
					__( 'PayNimbo converted %1$s %2$s to %3$s USD using a base rate of %4$s and a %5$s%% margin. Amount charged: ≈ %3$s USDC.', 'paynimbo-for-woocommerce' ),
					number_format( $order_total, 2, '.', '' ),
					$store_currency,
					number_format( $usd_total, 2, '.', '' ),
					number_format( (float) $conversion['base_rate'], 8, '.', '' ),
					number_format( $margin, 2, '.', '' )
				)
			);
		}

		$order->save();
		$order->update_status( 'pending', __( 'Awaiting PayNimbo payment confirmation.', 'paynimbo-for-woocommerce' ) );

		return array(
			'result'   => 'success',
			'redirect' => esc_url_raw( (string) $charge['hosted_url'] ),
		);
	}
}
