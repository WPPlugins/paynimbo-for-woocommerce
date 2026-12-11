<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PayNimbo_Currency {

	private const TARGET_CURRENCY = 'USD';
	private const CACHE_TTL       = HOUR_IN_SECONDS;
	private const REQUEST_TIMEOUT = 10;

	public static function get_exchange_rate( string $store_currency ): ?float {
		$store_currency = self::sanitize_currency( $store_currency );
		if ( '' === $store_currency ) {
			return null;
		}

		if ( in_array( $store_currency, array( 'USD', 'USDC' ), true ) ) {
			return 1.0;
		}

		$preloaded_rate = apply_filters(
			'paynimbo_exchange_rate',
			null,
			$store_currency,
			self::TARGET_CURRENCY,
			self::build_rate_url( $store_currency )
		);
		if ( is_numeric( $preloaded_rate ) && (float) $preloaded_rate > 0 ) {
			return (float) $preloaded_rate;
		}

		$cache_key = self::get_cache_key( $store_currency );
		$cached    = get_transient( $cache_key );
		if ( is_numeric( $cached ) && (float) $cached > 0 ) {
			return (float) $cached;
		}

		$url      = self::build_rate_url( $store_currency );
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => self::REQUEST_TIMEOUT,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return null;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return null;
		}

		$base = isset( $body['base'] ) && is_string( $body['base'] ) ? self::sanitize_currency( $body['base'] ) : '';
		if ( '' === $base || $base !== $store_currency ) {
			return null;
		}

		$rates = $body['rates'] ?? null;
		if ( ! is_array( $rates ) ) {
			return null;
		}

		$rate = $rates[ self::TARGET_CURRENCY ] ?? null;
		if ( ! is_numeric( $rate ) ) {
			return null;
		}

		$rate = (float) $rate;
		if ( $rate <= 0 ) {
			return null;
		}

		$rate = apply_filters(
			'paynimbo_exchange_rate',
			$rate,
			$store_currency,
			self::TARGET_CURRENCY,
			$url
		);
		if ( ! is_numeric( $rate ) || (float) $rate <= 0 ) {
			return null;
		}

		$rate = (float) $rate;
		set_transient( $cache_key, $rate, self::CACHE_TTL );

		return $rate;
	}

	public static function convert_amount_to_usd( float $amount, string $store_currency, float $margin = 0.0 ): ?array {
		$store_currency = self::sanitize_currency( $store_currency );
		if ( '' === $store_currency ) {
			return null;
		}

		$margin = self::sanitize_margin( $margin );

		if ( in_array( $store_currency, array( 'USD', 'USDC' ), true ) ) {
			$usd_total = round( $amount, 2 );
			return array(
				'base_rate'         => 1.0,
				'effective_rate'    => 1.0,
				'margin'            => $margin,
				'original_total'    => round( $amount, 2 ),
				'original_currency' => $store_currency,
				'usd_total'         => $usd_total,
			);
		}

		$base_rate = self::get_exchange_rate( $store_currency );
		if ( null === $base_rate ) {
			return null;
		}

		$effective_rate = $base_rate * ( 1 + ( $margin / 100 ) );
		$usd_total      = round( $amount * $effective_rate, 2 );

		return array(
			'base_rate'         => $base_rate,
			'effective_rate'    => $effective_rate,
			'margin'            => $margin,
			'original_total'    => round( $amount, 2 ),
			'original_currency' => $store_currency,
			'usd_total'         => $usd_total,
		);
	}

	public static function get_usdc_estimate_message( float $amount, string $store_currency, float $margin = 0.0 ): ?string {
		$conversion = self::convert_amount_to_usd( $amount, $store_currency, $margin );
		if ( null === $conversion ) {
			return null;
		}

		if ( in_array( strtoupper( $store_currency ), array( 'USD', 'USDC' ), true ) ) {
			return null;
		}

		return sprintf(
			/* translators: %s is the approximate amount charged in USDC. */
			__( 'Amount charged: ≈ %s USDC.', 'paynimbo-for-woocommerce' ),
			number_format( $conversion['usd_total'], 2, '.', '' )
		);
	}

	private static function build_rate_url( string $store_currency ): string {
		$url = add_query_arg(
			array(
				'base'    => $store_currency,
				'symbols' => self::TARGET_CURRENCY,
			),
			'https://api.frankfurter.dev/v1/latest'
		);

		$filtered_url = apply_filters( 'paynimbo_exchange_rate_url', $url, $store_currency, self::TARGET_CURRENCY );
		if ( is_string( $filtered_url ) && '' !== trim( $filtered_url ) ) {
			return esc_url_raw( $filtered_url );
		}

		return $url;
	}

	private static function get_cache_key( string $store_currency ): string {
		return 'paynimbo_fx_' . strtolower( $store_currency ) . '_usd';
	}

	private static function sanitize_currency( string $currency ): string {
		$currency = strtoupper( trim( $currency ) );
		if ( ! preg_match( '/^[A-Z]{3,4}$/', $currency ) ) {
			return '';
		}

		return $currency;
	}

	private static function sanitize_margin( float $margin ): float {
		if ( $margin < 0 ) {
			return 0.0;
		}

		if ( $margin > 20 ) {
			return 20.0;
		}

		return round( $margin, 2 );
	}
}
