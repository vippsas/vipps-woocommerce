<?php

defined( 'ABSPATH' ) || exit;

/**
 * Translate a wallet gateway result into the Store API response used by Blocks
 * and pay-for-order. Send a new payment URL to the widget or send the shopper
 * back to the store when the existing payment has already succeeded.
 * See payment/checkout/README.md. CDX 2026-12-18
 */
final class VippsStoreApiPaymentBridge {
	private $payment_method_name;

	public function __construct( $payment_method_name ) {
		$this->payment_method_name = $payment_method_name;
	}

	/**
	 * Process an existing Store API order through the gateway and expose its URL as
	 * widget payment details. The pre-process filter may supply a result instead of
	 * calling the gateway; subsequent filters may adapt the result, URL and reference.
	 * Exceptions are surfaced by WooCommerce as checkout errors. A successful result
	 * means payment initiation succeeded, not that payment has been captured.
	 * The browser suppresses the normal redirect only after accepting the widget handoff.
	 */
	public function process( $context, $result ) {

		if ( empty( $context->payment_method ) || 'vipps' !== $context->payment_method ) {
			return;
		}

		$order = isset( $context->order ) ? $context->order : null;

		if ( ! $order || ! is_callable( array( $order, 'get_id' ) ) ) {
			throw new \Exception( $this->get_payment_method_error_message( __( '%s could not process the order.', 'woo-vipps' ) ) );
		}

		$gateway = $this->get_gateway();

		if ( ! $gateway ) {
			throw new \Exception( $this->get_payment_method_error_message( __( '%s is not available.', 'woo-vipps' ) ) );
		}

		$payment_result = apply_filters(
			'woo_vipps_gutenberg_checkout_process_payment_result',
			null,
			$context,
			$result,
			$gateway
		);

		if ( null === $payment_result ) {
			if ( ! is_callable( array( $gateway, 'process_payment' ) ) ) {
				throw new \Exception( $this->get_payment_method_error_message( __( '%s could not start the payment.', 'woo-vipps' ) ) );
			}

			$payment_result = $gateway->process_payment( $order->get_id() );
		}

		$payment_result = apply_filters(
			'woo_vipps_gutenberg_checkout_processed_payment_result',
			$payment_result,
			$context,
			$result,
			$gateway
		);

		if ( ! is_array( $payment_result ) ) {
			throw new \Exception( $this->get_payment_method_error_message( __( '%s returned an invalid payment response.', 'woo-vipps' ) ) );
		}

		if ( isset( $payment_result['result'] ) && 'success' !== $payment_result['result'] ) {
			$message = ! empty( $payment_result['message'] )
				? $payment_result['message']
				: $this->get_payment_method_error_message( __( '%s could not start the payment.', 'woo-vipps' ) );
			throw new \Exception( wp_strip_all_tags( $message ) );
		}

		if ( ! empty( $payment_result['vippsMerchantReturnUrl'] ) ) {
			$return_url = esc_url_raw( $payment_result['vippsMerchantReturnUrl'] );
			$result->set_status( 'success' );
			$result->set_redirect_url( $return_url );
			$result->set_payment_details( array_merge(
				(array) $result->payment_details,
				array( 'vippsMerchantReturnUrl' => $return_url )
			) );
			return;
		}

		$payment_url = apply_filters(
			'woo_vipps_gutenberg_checkout_payment_url',
			isset( $payment_result['redirect'] ) ? $payment_result['redirect'] : '',
			$payment_result,
			$context,
			$result,
			$gateway
		);

		if ( ! $payment_url ) {
			throw new \Exception( $this->get_payment_method_error_message( __( '%s did not return a payment URL.', 'woo-vipps' ) ) );
		}

		$payment_reference = apply_filters(
			'woo_vipps_gutenberg_checkout_payment_reference',
			$this->get_payment_reference( $payment_result, $order ),
			$payment_result,
			$context,
			$result,
			$gateway
		);

		$payment_details = array(
			'vippsPaymentUrl'       => esc_url_raw( $payment_url ),
			'vippsPaymentReference' => $payment_reference ? sanitize_text_field( $payment_reference ) : '',
		);

		if ( isset( $result->payment_details ) && is_array( $result->payment_details ) ) {
			$payment_details = array_merge( $result->payment_details, $payment_details );
		}

		$payment_details = apply_filters(
			'woo_vipps_gutenberg_checkout_payment_details',
			$payment_details,
			$payment_result,
			$context,
			$result,
			$gateway
		);

		$result->set_status( 'success' );
		$result->set_payment_details( $payment_details );
	}

	/**
	 * Resolve the gateway singleton, allowing the main plugin accessor as a compatibility fallback.
	 */
	private function get_gateway() {
		if ( class_exists( '\WC_Gateway_Vipps' ) && is_callable( array( '\WC_Gateway_Vipps', 'instance' ) ) ) {
			return \WC_Gateway_Vipps::instance();
		}

		if ( class_exists( '\Vipps' ) && is_callable( array( '\Vipps', 'instance' ) ) ) {
			$vipps = \Vipps::instance();

			if ( is_callable( array( $vipps, 'gateway' ) ) ) {
				return $vipps->gateway();
			}
		}

		return null;
	}

	/**
	 * Prefer the returned payment reference, then known order metadata; a missing reference is optional.
	 */
	private function get_payment_reference( $payment_result, $order ) {
		foreach ( array( 'paymentReference', 'reference', 'vippsPaymentReference' ) as $key ) {
			if ( ! empty( $payment_result[ $key ] ) ) {
				return $payment_result[ $key ];
			}
		}

		foreach ( array( '_vipps_payment_reference', '_vipps_reference', 'vipps_payment_reference' ) as $key ) {
			$reference = $order->get_meta( $key, true );

			if ( $reference ) {
				return $reference;
			}
		}

		return '';
	}

	/**
	 * Format customer-facing errors using the configured payment method name.
	 */
	private function get_payment_method_error_message( $message ) {
		return sprintf( $message, $this->payment_method_name );
	}
}
