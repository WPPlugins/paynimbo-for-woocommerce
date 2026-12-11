<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PayNimbo_Webhook_Controller {

	private const DEFAULT_TOLERANCE_SECONDS = 300;
	private const PROCESSED_EVENTS_META     = '_paynimbo_processed_events';
	private const MAX_PROCESSED_EVENTS      = 20;

	public static function register_routes(): void {
		register_rest_route(
			'paynimbo/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'handle_webhook' ),
			)
		);
	}

	public static function handle_webhook( WP_REST_Request $request ): WP_REST_Response {
		$gateway = self::get_gateway_settings();
		$secret  = trim( (string) ( $gateway['webhook_secret'] ?? '' ) );
		if ( $secret === '' ) {
			return self::json_error( 'webhook_secret_missing', __( 'Webhook secret is not configured.', 'paynimbo-for-woocommerce' ), 503 );
		}

		$body               = (string) $request->get_body();
		$paynimbo_signature = (string) $request->get_header( 'paynimbo-signature' );
		$commerce_signature = (string) $request->get_header( 'x-cc-webhook-signature' );
		$signature          = $paynimbo_signature !== '' ? $paynimbo_signature : $commerce_signature;

		if ( $signature === '' || ! self::verify_signature( $secret, $body, $signature ) ) {
			return self::json_error( 'invalid_signature', __( 'Invalid webhook signature.', 'paynimbo-for-woocommerce' ), 401 );
		}

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) ) {
			return self::json_error( 'invalid_json', __( 'Webhook payload must be valid JSON.', 'paynimbo-for-woocommerce' ), 400 );
		}

		$details = self::extract_event_details( $payload );
		if ( ! $details ) {
			return new WP_REST_Response(
				array(
					'received' => true,
					'ignored'  => true,
				),
				200
			);
		}

		$found = self::find_order( $details['charge_id'], $details['order_id'] );
		if ( ! $found ) {
			return self::json_error( 'order_not_found', __( 'WooCommerce order not found for this PayNimbo webhook.', 'paynimbo-for-woocommerce' ), 404 );
		}

		$order    = $found['order'];
		$event_id = (string) ( $details['event_id'] ?? '' );

		// Idempotency: a repeated event is acknowledged without being processed again.
		if ( '' !== $event_id && self::is_event_processed( $order, $event_id ) ) {
			return new WP_REST_Response(
				array(
					'received'  => true,
					'duplicate' => true,
				),
				200
			);
		}

		self::apply_event_to_order( $order, $details, $found['by_charge_id'] );

		if ( '' !== $event_id ) {
			self::mark_event_processed( $order, $event_id );
		}

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	private static function get_gateway_settings(): array {
		return get_option( 'woocommerce_paynimbo_settings', array() );
	}

	private static function json_error( string $code, string $message, int $status ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'error' => array(
					'code'    => $code,
					'message' => $message,
				),
			),
			$status
		);
	}

	private static function verify_signature( string $secret, string $body, string $header ): bool {
		$header = trim( $header );
		if ( $header === '' ) {
			return false;
		}

		if ( str_contains( $header, 't=' ) && str_contains( $header, 'v1=' ) ) {
			$timestamp  = null;
			$signatures = array();

			foreach ( explode( ',', $header ) as $part ) {
				$kv = array_map( 'trim', explode( '=', trim( $part ), 2 ) );
				if ( count( $kv ) !== 2 ) {
					continue;
				}

				[ $key, $value ] = $kv;
				if ( $key === 't' && ctype_digit( $value ) ) {
					$timestamp = (int) $value;
				}

				if ( $key === 'v1' && preg_match( '/^[a-fA-F0-9]{64}$/', $value ) ) {
					$signatures[] = strtolower( $value );
				}
			}

			if ( null === $timestamp || ! $signatures ) {
				return false;
			}

			if ( abs( time() - $timestamp ) > self::DEFAULT_TOLERANCE_SECONDS ) {
				return false;
			}

			$expected = hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
			foreach ( $signatures as $signature ) {
				if ( hash_equals( $expected, $signature ) ) {
					return true;
				}
			}

			return false;
		}

		$expected = hash_hmac( 'sha256', $body, $secret );
		return hash_equals( $expected, strtolower( $header ) );
	}

	private static function extract_event_details( array $payload ): ?array {
		$charge       = null;
		$event_type   = null;
		$event_id     = null;
		$payload_kind = null;

		if ( isset( $payload['event'] ) && is_array( $payload['event'] ) ) {
			$event        = $payload['event'];
			$event_type   = isset( $event['type'] ) && is_string( $event['type'] ) ? $event['type'] : null;
			$event_id     = isset( $event['id'] ) && is_string( $event['id'] ) ? $event['id'] : null;
			$charge       = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : null;
			$payload_kind = 'commerce_event';
		} elseif ( isset( $payload['type'] ) && is_string( $payload['type'] ) ) {
			$event_type   = $payload['type'];
			$event_id     = isset( $payload['id'] ) && is_string( $payload['id'] ) ? $payload['id'] : null;
			$charge       = isset( $payload['data']['invoice'] ) && is_array( $payload['data']['invoice'] ) ? $payload['data']['invoice'] : null;
			$payload_kind = 'native_invoice';
		}

		if ( ! $charge || ! $event_type ) {
			return null;
		}

		$charge_id = isset( $charge['id'] ) && is_string( $charge['id'] ) ? $charge['id'] : null;
		$order_id  = null;
		// Native invoice format carries order_id at the top level.
		if ( isset( $charge['order_id'] ) && ( is_string( $charge['order_id'] ) || is_int( $charge['order_id'] ) ) ) {
			$order_id = (string) $charge['order_id'];
		}
		if ( null === $order_id && isset( $charge['metadata'] ) && is_array( $charge['metadata'] ) ) {
			$metadata = $charge['metadata'];
			foreach ( array( 'order_id', 'orderId' ) as $key ) {
				if ( isset( $metadata[ $key ] ) && ( is_string( $metadata[ $key ] ) || is_int( $metadata[ $key ] ) ) ) {
					$order_id = (string) $metadata[ $key ];
					break;
				}
			}
		}

		return array(
			'event_type'   => $event_type,
			'event_id'     => $event_id,
			'charge_id'    => $charge_id,
			'order_id'     => $order_id,
			'charge'       => $charge,
			'payload_kind' => $payload_kind,
		);
	}

	/**
	 * Finds the order for a webhook.
	 *
	 * @return array{order: WC_Order, by_charge_id: bool}|null
	 */
	private static function find_order( ?string $charge_id, ?string $order_id ): ?array {
		if ( $charge_id ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'return'     => 'objects',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Lookup by unique charge id; HPOS-compatible and limited to one result.
					'meta_key'   => '_paynimbo_charge_id',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
					'meta_value' => $charge_id,
				)
			);

			if ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) {
				return array(
					'order'        => $orders[0],
					'by_charge_id' => true,
				);
			}
		}

		if ( $order_id && ctype_digit( $order_id ) ) {
			$order = wc_get_order( (int) $order_id );
			if ( $order instanceof WC_Order ) {
				return array(
					'order'        => $order,
					'by_charge_id' => false,
				);
			}
		}

		return null;
	}

	private static function is_event_processed( WC_Order $order, string $event_id ): bool {
		$processed = $order->get_meta( self::PROCESSED_EVENTS_META, true );
		return is_array( $processed ) && in_array( $event_id, $processed, true );
	}

	private static function mark_event_processed( WC_Order $order, string $event_id ): void {
		$processed = $order->get_meta( self::PROCESSED_EVENTS_META, true );
		if ( ! is_array( $processed ) ) {
			$processed = array();
		}

		$processed[] = $event_id;
		$processed   = array_slice( array_values( array_unique( $processed ) ), -self::MAX_PROCESSED_EVENTS );

		$order->update_meta_data( self::PROCESSED_EVENTS_META, $processed );
		$order->save();
	}

	/**
	 * Reads the charge amount and currency (local price) from the payload.
	 *
	 * Commerce format: local_price / pricing.local. Native format: amount + currency.
	 *
	 * @return array{amount: float, currency: string}|null
	 */
	private static function extract_charge_price( array $charge ): ?array {
		$candidates = array(
			$charge['local_price'] ?? null,
			$charge['pricing']['local'] ?? null,
			$charge,
		);

		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				continue;
			}

			$amount   = $candidate['amount'] ?? null;
			$currency = $candidate['currency'] ?? null;
			if ( ( is_string( $amount ) || is_int( $amount ) || is_float( $amount ) ) && is_numeric( $amount ) && is_string( $currency ) && '' !== $currency ) {
				return array(
					'amount'   => (float) $amount,
					'currency' => strtoupper( $currency ),
				);
			}
		}

		return null;
	}

	private static function normalize_currency( string $currency ): string {
		$currency = strtoupper( trim( $currency ) );
		return 'USDC' === $currency ? 'USD' : $currency;
	}

	private static function get_expected_order_price( WC_Order $order ): array {
		$usd_total = $order->get_meta( '_paynimbo_usd_total', true );
		if ( is_numeric( $usd_total ) ) {
			return array(
				'amount'   => (float) $usd_total,
				'currency' => 'USD',
			);
		}

		return array(
			'amount'   => (float) $order->get_total(),
			'currency' => strtoupper( (string) $order->get_currency() ),
		);
	}

	private static function get_payment_amount_from_item( array $payment ): ?float {
		$local = $payment['value']['local'] ?? null;
		if ( is_array( $local ) ) {
			$amount   = $local['amount'] ?? null;
			$currency = isset( $local['currency'] ) && is_string( $local['currency'] ) ? strtoupper( trim( $local['currency'] ) ) : '';
			if ( is_numeric( $amount ) && in_array( $currency, array( 'USD', 'USDC' ), true ) ) {
				return (float) $amount;
			}
		}

		$crypto = $payment['value']['crypto'] ?? null;
		if ( is_array( $crypto ) ) {
			$amount   = $crypto['amount'] ?? null;
			$currency = isset( $crypto['currency'] ) && is_string( $crypto['currency'] ) ? strtoupper( trim( $crypto['currency'] ) ) : '';
			if ( is_numeric( $amount ) && 'USDC' === $currency ) {
				return (float) $amount;
			}
		}

		return null;
	}

	private static function get_payments_summary( array $charge ): array {
		if ( ! array_key_exists( 'payments', $charge ) ) {
			return array(
				'has_payments' => false,
				'usable_total' => 0.0,
				'usable_count' => 0,
			);
		}

		$payments = $charge['payments'];
		if ( ! is_array( $payments ) ) {
			return array(
				'has_payments' => true,
				'usable_total' => 0.0,
				'usable_count' => 0,
			);
		}

		$usable_total = 0.0;
		$usable_count = 0;
		foreach ( $payments as $payment ) {
			if ( ! is_array( $payment ) ) {
				continue;
			}

			$amount = self::get_payment_amount_from_item( $payment );
			if ( null === $amount ) {
				continue;
			}

			$usable_total += $amount;
			++$usable_count;
		}

		return array(
			'has_payments' => true,
			'usable_total' => $usable_total,
			'usable_count' => $usable_count,
		);
	}

	private static function get_price_mismatch( WC_Order $order, array $charge ): ?string {
		$price = self::extract_charge_price( $charge );
		if ( ! $price ) {
			return __( 'The webhook did not include the charge amount and currency.', 'paynimbo-for-woocommerce' );
		}

		$expected          = self::get_expected_order_price( $order );
		$expected_amount   = (float) $expected['amount'];
		$expected_currency = (string) $expected['currency'];
		$currency_differs  = self::normalize_currency( $price['currency'] ) !== self::normalize_currency( $expected_currency );
		$amount_differs    = abs( $price['amount'] - $expected_amount ) > ( 0.01 + 1e-9 );

		if ( $currency_differs || $amount_differs ) {
			return sprintf(
				/* translators: 1: charge amount, 2: charge currency, 3: expected amount, 4: expected currency. */
				__( 'Charge %1$s %2$s does not match the expected order amount %3$s %4$s.', 'paynimbo-for-woocommerce' ),
				number_format( $price['amount'], 2, '.', '' ),
				sanitize_text_field( $price['currency'] ),
				number_format( $expected_amount, 2, '.', '' ),
				sanitize_text_field( $expected_currency )
			);
		}

		return null;
	}

	private static function hold_order( WC_Order $order, string $reason ): void {
		$note = sprintf(
			/* translators: %s is the reason the payment was not accepted. */
			__( 'PayNimbo reported a payment, but it was NOT accepted: %s Check the payment in the PayNimbo dashboard before shipping.', 'paynimbo-for-woocommerce' ),
			$reason
		);

		if ( $order->has_status( array( 'pending', 'failed', 'on-hold' ) ) ) {
			$order->update_status( 'on-hold', $note );
		} else {
			$order->add_order_note( $note );
		}
		$order->save();
	}

	private static function apply_event_to_order( WC_Order $order, array $details, bool $by_charge_id ): void {
		$event_type   = (string) ( $details['event_type'] ?? '' );
		$charge       = is_array( $details['charge'] ) ? $details['charge'] : array();
		$payload_kind = (string) ( $details['payload_kind'] ?? '' );

		$transaction_id = null;
		if ( isset( $charge['payments'][0]['transaction_id'] ) && is_string( $charge['payments'][0]['transaction_id'] ) ) {
			$transaction_id = $charge['payments'][0]['transaction_id'];
		} elseif ( isset( $charge['tx_hash'] ) && is_string( $charge['tx_hash'] ) ) {
			$transaction_id = $charge['tx_hash'];
		}

		if ( in_array( $event_type, array( 'charge:confirmed', 'invoice.paid' ), true ) ) {
			if ( $order->is_paid() ) {
				return;
			}

			// Order found through metadata: the stored charge id must be the charge being confirmed.
			if ( ! $by_charge_id ) {
				$stored_charge_id = (string) $order->get_meta( '_paynimbo_charge_id', true );
				$charge_id        = (string) ( $details['charge_id'] ?? '' );
				if ( '' === $stored_charge_id || '' === $charge_id || ! hash_equals( $stored_charge_id, $charge_id ) ) {
					self::hold_order(
						$order,
						__( 'the charge id does not match the one saved on this order.', 'paynimbo-for-woocommerce' )
					);
					return;
				}
			}

			$expected         = self::get_expected_order_price( $order );
			$payments_summary = self::get_payments_summary( $charge );

			if ( 'commerce_event' === $payload_kind ) {
				if ( ! $payments_summary['has_payments'] || 0 === $payments_summary['usable_count'] ) {
					self::hold_order(
						$order,
						__( 'payment received is lower than the amount due.', 'paynimbo-for-woocommerce' )
					);
					return;
				}

				if ( ( $payments_summary['usable_total'] + 0.01 ) < $expected['amount'] ) {
					self::hold_order(
						$order,
						sprintf(
							/* translators: 1: amount paid, 2: expected amount currency, 3: expected amount, 4: expected currency. */
							__( 'the amount paid (%1$s %2$s) is lower than the amount due (%3$s %4$s).', 'paynimbo-for-woocommerce' ),
							number_format( (float) $payments_summary['usable_total'], 2, '.', '' ),
							'USD',
							number_format( (float) $expected['amount'], 2, '.', '' ),
							sanitize_text_field( (string) $expected['currency'] )
						)
					);
					return;
				}
			} elseif ( $payments_summary['has_payments'] && $payments_summary['usable_count'] > 0 && ( $payments_summary['usable_total'] + 0.01 ) < $expected['amount'] ) {
				self::hold_order(
					$order,
					sprintf(
						/* translators: 1: amount paid, 2: payment currency, 3: expected amount, 4: expected currency. */
						__( 'the amount paid (%1$s %2$s) is lower than the amount due (%3$s %4$s).', 'paynimbo-for-woocommerce' ),
						number_format( (float) $payments_summary['usable_total'], 2, '.', '' ),
						'USD',
						number_format( (float) $expected['amount'], 2, '.', '' ),
						sanitize_text_field( (string) $expected['currency'] )
					)
				);
				return;
			}

			$mismatch = self::get_price_mismatch( $order, $charge );
			if ( null !== $mismatch ) {
				self::hold_order( $order, $mismatch );
				return;
			}

			$order->payment_complete( $transaction_id ?: 'paynimbo' );
			$order->add_order_note(
				sprintf(
					/* translators: %s is the transaction hash or webhook id. */
					__( 'PayNimbo confirmed the payment. Transaction: %s', 'paynimbo-for-woocommerce' ),
					$transaction_id ?: (string) ( $details['event_id'] ?? '' )
				)
			);
			$order->save();
			return;
		}

		if ( in_array( $event_type, array( 'charge:failed', 'invoice.expired' ), true ) && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			$order->update_status(
				'cancelled',
				__( 'PayNimbo reported the payment as failed or expired.', 'paynimbo-for-woocommerce' )
			);
			$order->save();
		}
	}
}
