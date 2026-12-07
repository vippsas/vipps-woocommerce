<?php

use Automattic\WooCommerce\Enums\OrderStatus;

defined( 'ABSPATH' ) || exit;

require_once( __DIR__ . '/wc-vipps-models.php' );
require_once( __DIR__ . '/wc-vipps-recurring-api.php' );

/**
 * WC_Gateway_Vipps class.
 *
 * @extends WC_Payment_Gateway
 */
class WC_Gateway_Vipps_Recurring extends WC_Payment_Gateway {
	private const COUNTRY_BY_CURRENCY = [ 'NOK' => 'NO', 'SEK' => 'SE', 'EUR' => 'FI', 'DKK' => 'DK' ];

	/**
	 * Which brand to use, will be one of: vipps, mobilepay
	 */
	public string $brand;

	/**
	 * Vipps MobilePay merchant serial number
	 */
	public string $merchant_serial_number;

	/**
	 * Whether Vipps MobilePay Checkout is enabled
	 */
	public bool $checkout_enabled;

	public string $order_prefix;

	/**
	 * Is test mode active?
	 */
	public bool $test_mode;

	/**
	 * The default status to give pending renewals
	 */
	public string $default_renewal_status;

	/**
	 * The default status pending orders that have yet to be captured (reserved charges in Vipps/MobilePay) should be given
	 */
	public string $default_reserved_charge_status;

	/**
	 * Status where when transitioned to we will attempt to capture the payment
	 */
	public array $statuses_to_attempt_capture;

	/**
	 * Transition the order status to 'completed' when a renewal order has been charged successfully
	 * regardless of previous status
	 */
	public bool $transition_renewals_to_completed;

	/**
	 * The amount of charges to check in wp-cron at a time
	 */
	public int $check_charges_amount;

	/**
	 * The reference the *Singleton* instance of this class
	 */
	private static ?WC_Gateway_Vipps_Recurring $instance = null;

	public WC_Vipps_Recurring_Api $api;

	public ?bool $use_high_performance_order_storage = null;

	public bool $auto_capture_mobilepay = false;

	public ?string $continue_shopping_link_page = null;

	/**
	 * Returns the *Singleton* instance of this class.
	 *
	 * @return WC_Gateway_Vipps_Recurring The *Singleton* instance.
	 */
	public static function get_instance(): WC_Gateway_Vipps_Recurring {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id                 = 'vipps_recurring';
		$this->method_title       = sprintf( /* translators: %s: Vipps MobilePay */ __( '%s Recurring Payments', 'woo-vipps' ), Vipps::CompanyName() );
		$this->method_description = sprintf( /* translators: %1$s: Vipps MobilePay */ __( '%1$s Recurring Payments works by redirecting your customers to %1$s for confirmation. It creates a payment plan and charges your users on the intervals you specify.', 'woo-vipps' ), Vipps::CompanyName() );
		$this->has_fields         = true;

		/*
		 * Do not add 'multiple_subscriptions' to $supports.
		 * Vipps/MobilePay Recurring API does not have any concept of multiple line items at the time of writing this.
		 * It could technically be possible to support this, but it's very confusing for a customer in the Vipps/MobilePay app.
		 * There are a lot of edge cases to think about in order to support this functionality too,
		 * 'process_payment' would have to be rewritten entirely.
		 */
		$this->supports = [
			'products',
			'subscriptions',
			'refunds',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'subscription_payment_method_change',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change_admin',
		];

		// Load the form fields.
		$this->migrate_country_setting();
		$this->init_form_fields();

		// Load the settings.
		$this->init_settings();

		$this->init_branding();
		$this->enabled                          = $this->get_option( 'enabled' );
		$this->test_mode                        = $this->get_option( 'test_mode' ) === "yes";
		$this->merchant_serial_number           = $this->get_option( 'merchant_serial_number' );
		$this->checkout_enabled                 = $this->get_option( 'checkout_enabled' ) === "yes";
		$this->order_prefix                     = $this->get_option( 'order_prefix' );
		$this->default_renewal_status           = $this->get_option( 'default_renewal_status' );
		$this->default_reserved_charge_status   = $this->get_option( 'default_reserved_charge_status' );
		$this->transition_renewals_to_completed = $this->get_option( 'transition_renewals_to_completed' ) === "yes";
		$this->check_charges_amount             = $this->get_option( 'check_charges_amount' );
		$this->auto_capture_mobilepay           = $this->get_option( 'auto_capture_mobilepay' ) === "yes";
		$this->continue_shopping_link_page      = $this->get_option( 'continue_shopping_link_page' );

		if ( WC_VIPPS_RECURRING_TEST_MODE ) {
			$this->test_mode = true;
		}

		if ( $this->test_mode ) {
			$this->merchant_serial_number = $this->get_option( 'test_merchant_serial_number' );
		}

		$this->api = new WC_Vipps_Recurring_Api( $this );

		/*
		 * When transitioning an order to these statuses we should
		 * automatically try to capture the charge if it's not already captured
		 */
		$capture_statuses = [
			'completed',
			'processing'
		];

		/*
		 * We have to remove the status corresponding to `$this->default_reserved_charge_status` otherwise we end up
		 * prematurely capturing this reserved Vipps/MobilePay charge
		 */
		$capture_status_transition_id = array_search( str_replace( 'wc-', '', $this->default_reserved_charge_status ), $capture_statuses, true );
		if ( $capture_status_transition_id ) {
			unset( $capture_statuses[ $capture_status_transition_id ] );
		}

		$this->statuses_to_attempt_capture = apply_filters( 'wc_vipps_recurring_captured_statuses', $capture_statuses );

		// If we change a status that is currently on-hold to any of the $capture_statuses we should attempt to capture it
		foreach ( $this->statuses_to_attempt_capture as $status ) {
			add_action( 'woocommerce_order_status_' . $status, [ $this, 'maybe_capture_payment' ] );
		}

		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', [
			$this,
			'append_valid_statuses_for_payment_complete'
		] );

		// Auto cancellation flow
		add_action( 'woocommerce_subscription_status_pending-cancel_to_cancelled', [
			$this,
			'maybe_delete_subscription'
		], 99999 );
		add_action( 'woocommerce_subscription_status_pending_to_cancelled', [
			$this,
			'maybe_delete_subscription'
		], 99999 );
		add_action( 'woocommerce_new_subscription', [ $this, 'maybe_delete_subscription_later' ] );

		// Hijack cancellation email
		remove_action( 'woocommerce_subscription_status_updated', [
			WC_Subscriptions_Email::class,
			'send_cancelled_email'
		], 10 );
		add_action( 'woocommerce_subscription_status_updated', [ $this, 'overwrite_send_cancelled_email' ], 10, 2 );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [
			$this,
			'process_admin_options'
		] );

		add_action( 'woocommerce_account_view-order_endpoint', [ $this, 'check_charge_status' ], 1 );

		add_action( 'set_logged_in_cookie', [ $this, 'set_cookie_on_current_request' ] );

		add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, [
			$this,
			'scheduled_subscription_payment'
		], 1, 2 );

		add_action( 'woocommerce_subscription_cancelled_' . $this->id, [
			$this,
			'maybe_cancel_subscription',
		] );

		add_action( 'woocommerce_before_thankyou', [ $this, 'maybe_process_redirect_order' ], 1 );

		add_action( 'woocommerce_subscription_failing_payment_method_updated_' . $this->id, [
			$this,
			'update_failing_payment_method'
		], 10, 2 );

		/*
		 * When changing the payment method for a WooCommerce Subscription to Vipps MobilePay, let WooCommerce Subscription
		 * know that the payment method for that subscription should not be changed immediately. Instead, it should
		 * wait for the go ahead in cron, after the user confirmed the payment method change with Vipps MobilePay.
		 */
		add_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', [
			$this,
			'indicate_async_payment_method_update'
		], 10, 2 );

		// Tell WooCommerce about our custom payment meta fields
		add_action( 'woocommerce_subscription_payment_meta', [ $this, 'add_subscription_payment_meta' ], 10, 2 );

		// Validate custom payment meta fields
		add_action( 'woocommerce_subscription_validate_payment_meta', [
			$this,
			'validate_subscription_payment_meta'
		], 10, 2 );

		// Handle subscription switches (free upgrades & downgrades)
		add_action( 'woocommerce_subscriptions_switched_item', [ $this, 'handle_subscription_switch_completed' ] );

		// If we are performing a subscription switch to Vipps Recurring we need to take a payment
		// todo: Figure out how to force a redirect to Vipps here. We do need to sign a new agreement in a lot of cases...
		// todo: Vipps has a 10x multiplier limit for the agreement pricing.
		add_filter( 'woocommerce_cart_needs_payment', [ $this, 'cart_needs_payment' ], 100, 2 );

		/*
		 * Handle in app updates when a subscription status changes, typically when status transitions to
		 * 'pending-cancel', 'cancelled' or 'pending-cancel' to any other status
		 */
		add_action( 'woocommerce_subscription_status_updated', [
			$this,
			'maybe_handle_subscription_status_transitions'
		], 10, 3 );

		// Delete idempotency key when renewal/resubscribe happens
		add_action( 'wcs_resubscribe_order_created', [ $this, 'delete_resubscribe_meta' ] );
		add_action( 'wcs_renewal_order_created', [ $this, 'delete_renewal_meta' ], 5, 1 );

		// Cancel DUE charge if order transitions to 'cancelled' or 'failed'
		$cancel_due_charge_statuses = apply_filters( 'wc_vipps_recurring_cancel_due_charge_statuses', [
			'cancelled',
			'failed'
		] );

		foreach ( $cancel_due_charge_statuses as $status ) {
			add_action( 'woocommerce_order_status_' . $status, [ $this, 'maybe_cancel_due_charge' ] );
		}

		add_action( 'woocommerce_payment_complete', [ $this, 'after_renew_early_from_another_gateway' ] );
		add_action( 'woocommerce_order_status_changed', [ $this, 'maybe_cancel_due_charge_after_other_payment' ] );

		add_filter( 'woocommerce_payment_complete_order_status', [
			$this,
			'prevent_backwards_transition_on_completed_order'
		], 100, 3 );

		add_action( 'woocommerce_order_after_calculate_totals', [ $this, 'update_agreement_price_in_app' ], 10, 2 );

		// Woo Subscriptions uses `wp_safe_redirect()` during a gateway change, which will not allow us to redirect to the Vipps MobilePay API
		// Unless we whitelist the domains specifically
		// https://developer.vippsmobilepay.com/docs/knowledge-base/servers/
		add_filter( 'allowed_redirect_hosts', function ( $hosts ) {
			return array_merge( $hosts, [
				// Production servers
				'api.vipps.no',
				'pay.vipps.no',
				'pay.mobilepay.dk',
				'pay.vipps.dk',
				'pay.mobilepay.fi',
				'pay.vipps.fi',
				// MT servers
				'apitest.vipps.no',
				'pay-mt.vipps.no',
				'pay-mt.mobilepay.dk',
				'pay-mt.vipps.dk',
				'pay-mt.mobilepay.fi',
				'pay-mt.vipps.fi',
			] );
		} );
	}

	/**
	 * Indicate to WooCommerce Subscriptions that the payment method change for Vipps/MobilePay Recurring Payments
	 * should be asynchronous.
	 *
	 * WC_Subscriptions_Change_Payment_Gateway::change_payment_method_via_pay_shortcode uses the
	 * result to decide whether to change the payment method information on the subscription
	 * right away or not.
	 *
	 * In our case, the payment method will not be updated until after the user confirms the
	 * payment method change with Vipps MobilePay. Once that's done, we'll take care of finishing
	 * the payment method update with the subscription.
	 *
	 * @param bool $should_update Current value of whether the payment method should be updated immediately.
	 * @param string $new_payment_method The new payment method name.
	 *
	 * @return bool Whether the subscription's payment method should be updated on checkout or async when a response is returned.
	 */
	public function indicate_async_payment_method_update( bool $should_update, string $new_payment_method ): bool {
		if ( $this->id === $new_payment_method ) {
			$should_update = false;
		}

		return $should_update;
	}

	/**
	 * @param $subscription
	 * @param $renewal_order
	 */
	public function update_failing_payment_method( $subscription, $renewal_order ): void {
		WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID, WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $renewal_order ) );
	}

	/**
	 * @param $order_id
	 *
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function process_redirect_payment( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) ) {
			return;
		}

		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $order );
		if ( $payment_method !== $this->id ) {
			// If this is not the payment method, an agreement would not be available.
			return;
		}

		// check latest charge status
		$status = $this->check_charge_status( $order_id );

		WC_Vipps_Recurring_Logger::log( sprintf( "[%s] process_redirect_payment: charge status is: %s", $order_id, $status ) );
	}

	/**
	 * @param $order_id
	 *
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function maybe_process_redirect_order( $order_id ): void {
		if ( ! is_order_received_page() ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}

		$this->process_redirect_payment( $order_id );
	}

	/**
	 * Check if we are using the new HPOS feature from WooCommerce
	 * This function is used for backwards compatibility in certain places
	 */
	public function use_high_performance_order_storage(): bool {
		if ( $this->use_high_performance_order_storage === null ) {
			$this->use_high_performance_order_storage = function_exists( 'wc_get_container' ) &&  // 4.4.0
			                                            function_exists( 'wc_get_page_screen_id' ) && // Exists in the HPOS update
			                                            class_exists( "Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController" ) &&
			                                            wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled();
		}

		return $this->use_high_performance_order_storage;
	}

	/**
	 * Retrieves the latest charge for an order if any. False if none or invalid agreement id
	 *
	 * @param $order
	 *
	 * @return bool|WC_Vipps_Charge
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function get_latest_charge_from_order( $order ) {
		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $order );

		if ( ! $agreement_id ) {
			return false;
		}

		$charge_id = WC_Vipps_Recurring_Helper::get_charge_id_from_order( $order );
		$charge    = false;

		if ( $charge_id ) {
			try {
				$charge = $this->api->get_charge( $agreement_id, $charge_id );
			} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
				// Let the caller decide how to handle transient failures so we don't conflate them with "no charge exists"
				throw $e;
			} catch ( Exception $e ) {
				$charge = $this->get_latest_charge_for_agreement( $order, $agreement_id, $charge_id );
			}
		} else {
			$charge = $this->get_latest_charge_for_agreement( $order, $agreement_id, $charge_id );
		}

		return $charge;
	}

	/**
	 * @param object|WC_Order $order
	 * @param string $agreement_id
	 * @param string $charge_id
	 *
	 * @return false|null|WC_Vipps_Charge
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	public function get_latest_charge_for_agreement( $order, string $agreement_id, string $charge_id ) {
		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Failed checking charge directly for charge: %s and agreement: %s. This might mean we have not set the right charge id somewhere. Finding latest charge instead.', WC_Vipps_Recurring_Helper::get_id( $order ), $charge_id, $agreement_id ) );

		$charges = $this->api->get_charges_for( $agreement_id );

		// return false if there is no charge
		// this will tell us if this was directly captured or not
		if ( count( $charges ) === 0 ) {
			return false;
		}

		$charge     = null;
		$latestDate = null;

		// find the latest charge by due date
		foreach ( $charges as $row ) {
			$currentDate = $row->due;

			if ( $latestDate === null || $currentDate > $latestDate ) {
				$latestDate = $currentDate;
				$charge     = $row;
			}
		}

		return $charge;
	}

	/**
	 * Receives the agreement associated with an order
	 *
	 * @param object|WC_Order $order
	 *
	 * @return bool|WC_Vipps_Agreement
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function get_agreement_from_order( $order ) {
		$order_agreement_id = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID );

		$subscriptions             = wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] );
		$subscription              = array_shift( $subscriptions );
		$subscription_agreement_id = $subscription ? WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID ) : '';

		$primary_id  = $order_agreement_id ?: $subscription_agreement_id;
		$fallback_id = ( $order_agreement_id && $subscription_agreement_id && $subscription_agreement_id !== $order_agreement_id ) ? $subscription_agreement_id : '';

		if ( ! $primary_id ) {
			return false;
		}

		try {
			return $this->api->get_agreement( $primary_id );
		} catch ( WC_Vipps_Recurring_Exception $e ) {
			if ( $e->response_code !== 404 || ! $fallback_id ) {
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Could not get agreement %s: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $primary_id, $e->getMessage() ) );

				return false;
			}

			try {
				$agreement = $this->api->get_agreement( $fallback_id );
			} catch ( Exception $retry_e ) {
				return false;
			}

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Order agreement id %s returned 404, falling back to subscription agreement id %s and updating order meta', WC_Vipps_Recurring_Helper::get_id( $order ), $primary_id, $fallback_id ) );

			WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID, $fallback_id );
			$order->save();

			return $agreement;
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * @param object|WC_Order $order
	 */
	public function unlock_order( $order ): void {
		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_ORDER_LOCKED_FOR_UPDATE_TIME, 0 );

		$this->save_charge_check_order( $order );
	}

	/**
	 * Persist polling metadata without notifying integrations of an order update.
	 * Other metadata changes and order property changes still require a full save.
	 */
	private function save_charge_check_order( $order ): void {
		$business_meta_changed = false;
		$unchanged_meta_ids = [];

		foreach ( $order->get_meta_data() as $meta ) {
			$stored = $meta->get_data();
			// Metadata read from storage uses strings for scalar values, including booleans.
			if ( $meta->id && $stored['key'] === $meta->key
			     && (string) maybe_serialize( $stored['value'] ) === (string) maybe_serialize( $meta->value ) ) {
				$unchanged_meta_ids[] = (int) $meta->id;
			}
		}

		$track_meta_change = static function ( $meta_id, $order_id, $meta_key ) use ( $order, $unchanged_meta_ids, &$business_meta_changed ) {
			if ( (int) $order_id === (int) $order->get_id() && ! in_array( $meta_key, [
				WC_Vipps_Recurring_Helper::META_ORDER_LOCKED_FOR_UPDATE_TIME,
				WC_Vipps_Recurring_Helper::META_CHARGE_LAST_CHECKED,
			], true ) && ! in_array( (int) $meta_id, $unchanged_meta_ids, true ) ) {
				$business_meta_changed = true;
			}
		};

		$skip_hpos_save = static function () { return false; };
		$meta_hooks = [ 'added_order_meta', 'updated_order_meta', 'deleted_order_meta' ];

		foreach ( $meta_hooks as $hook ) {
			add_action( $hook, $track_meta_change, 10, 3 );
		}

		// HPOS can call save() from save_meta_data() to update the modified date.
		add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $skip_hpos_save, PHP_INT_MAX );
		try {
			$order->save_meta_data();
		} finally {
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $skip_hpos_save, PHP_INT_MAX );
			foreach ( $meta_hooks as $hook ) {
				remove_action( $hook, $track_meta_change, 10 );
			}
		}

		if ( $business_meta_changed || $order->get_changes() ) {
			$order->save();
		}
	}

	/**
	 * @param $order_id
	 * @param bool $skip_lock
	 *
	 * @return string
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	public function check_charge_status( $order_id, bool $skip_lock = false ): string {
		if ( empty( $order_id ) || absint( $order_id ) <= 0 ) {
			return 'INVALID';
		}

		$order = wc_get_order( absint( $order_id ) );

		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $order );
		if ( $payment_method !== $this->id ) {
			// if this is not the payment method, an agreement would not be available.
			return 'INVALID';
		}

		$is_renewal = wcs_order_contains_renewal( $order );

		// we need to tell WooCommerce that this is in fact a scheduled payment that should be retried in the case of failure.
		if ( $is_renewal ) {
			add_filter( 'wcs_is_scheduled_payment_attempt', '__return_true' );
		}

		if ( ! $this->use_high_performance_order_storage() ) {
			clean_post_cache( WC_Vipps_Recurring_Helper::get_id( $order ) );
		}

		// hold on to the lock for 30 seconds
		$lock = (int) WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_ORDER_LOCKED_FOR_UPDATE_TIME );
		if ( ( $lock && $lock > time() - 30 ) && ! $skip_lock ) {
			return 'SUCCESS';
		}

		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_ORDER_LOCKED_FOR_UPDATE_TIME, time() );
		// The cron check picks the least recently checked orders first, so stamp before anything can bail out.
		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_LAST_CHECKED, time() );
		$this->save_charge_check_order( $order );

		$order_status = $order->get_status();

		// A manual retry runs on a failed order, so an unconfirmed charge takes precedence over the failed status.
		if ( $order_status === 'failed' && ! WC_Vipps_Recurring_Profile::needs_completion( $order ) && ! WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED ) ) {
			try {
				$result = $this->settle_failed_order( $order );
			} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
				// Try again on the next check
				$this->unlock_order( $order );

				return 'SUCCESS';
			}

			if ( $result === 'SETTLED' ) {
				WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );
			}

			$this->unlock_order( $order );

			return $result === 'SETTLED' ? 'CANCELLED' : 'SUCCESS';
		}

		$agreement = $this->get_agreement_from_order( $order );

		if ( ! $agreement ) {
			if ( WC_Vipps_Recurring_Profile::needs_completion( $order ) ) {
				$this->unlock_order( $order );
				return 'SUCCESS';
			}

			// Without this an order can stop being checked with no trace, for instance when the API keys are wrong
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Could not get the agreement (%s) for this order, so its charge status was not checked', WC_Vipps_Recurring_Helper::get_id( $order ), WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $order ) ?: 'no agreement id' ) );

			// If there is no agreement we can't complete Checkout orders. Let Checkout deal with this through an action.
			$order_initial = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_ORDER_INITIAL );

			if ( $order_initial && $order->get_payment_method() === $this->id ) {
				do_action( 'wc_vipps_recurring_check_charge_status_no_agreement', $order );
			}

			$this->unlock_order( $order );

			return 'INVALID';
		}

		if ( WC_Vipps_Recurring_Profile::needs_completion( $order ) ) {
			if ( ! ( new WC_Vipps_Recurring_Profile( $this ) )->recover( $order, $agreement ) ) {
				$this->unlock_order( $order );
				return 'SUCCESS';
			}

			$order = wc_get_order( $order_id );
			$order_status = $order->get_status();
		}

		// The charge was never confirmed, so we can't trust the charge id on the order yet.
		if ( WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED ) ) {
			$unconfirmed_result = $this->confirm_unconfirmed_charge( $order, $agreement );
			if ( $unconfirmed_result !== null ) {
				$this->unlock_order( $order );

				return $unconfirmed_result;
			}
		}

		$zero_amount_result = $this->handle_zero_amount_order( $order, $agreement, $is_renewal );
		if ( $zero_amount_result !== null ) {
			$this->unlock_order( $order );

			return $zero_amount_result;
		}

		try {
			/** @var WC_Vipps_Charge $charge */
			$charge = $this->get_latest_charge_from_order( $order );
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			// Transient failure (rate limit, no response). Keep the order in the pending queue and retry on the next tick.
			$this->unlock_order( $order );

			return 'SUCCESS';
		}

		if ( ! $charge ) {
			WC_Vipps_Recurring_Logger::log( sprintf( "[%s] Unable to determine latest charge, stopped checking order", $order_id ) );

			WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );
			$this->unlock_order( $order );

			return 'CANCELLED';
		}

		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_ID, $charge->id );
		WC_Vipps_Recurring_Helper::set_latest_api_status_for_order( $order, $charge->status );

		$initial        = empty( WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_ORDER_INITIAL ) )
		                  && ! $is_renewal;
		$pending_charge = $initial ? 1 : (int) WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING );
		$did_fail       = WC_Vipps_Recurring_Helper::is_charge_failed_for_order( $order );

		if ( ( $charge->status === WC_Vipps_Charge::STATUS_CANCELLED && ! $is_renewal ) || $charge->status === WC_Vipps_Charge::STATUS_REFUNDED ) {
			WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );
			$this->unlock_order( $order );

			return 'CANCELLED';
		}

		// If payment has already been captured, this function is redundant, unless the charge failed
		if ( ! $pending_charge && ! $did_fail ) {
			$this->unlock_order( $order );

			return 'SUCCESS';
		}

		$is_captured = ! in_array( $charge->status, [
				WC_Vipps_Charge::STATUS_PENDING,
				WC_Vipps_Charge::STATUS_RESERVED
			], true ) && $agreement->status === WC_Vipps_Agreement::STATUS_ACTIVE;

		$capture_result = $this->attempt_charge_capture( $order, $order_id, $is_captured, $order_status );
		if ( $capture_result !== null ) {
			$this->unlock_order( $order );

			return $capture_result;
		}

		return $this->finalize_charge_check( $order, $charge, $agreement, $initial, $is_captured );
	}

	/**
	 * Handle the special case where the order's subtotal is zero. There is no charge to look up; the
	 * agreement status alone tells us whether to complete, fail, or wait for the order.
	 *
	 * @return string|null One of 'SUCCESS' / 'CANCELLED' when this branch applies, null otherwise.
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	private function handle_zero_amount_order( $order, WC_Vipps_Agreement $agreement, bool $is_renewal ): ?string {
		if ( ! WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_ORDER_ZERO_AMOUNT ) || $is_renewal ) {
			return null;
		}

		// if there's a campaign with a price of 0 we can complete the order immediately
		if ( $agreement->status === WC_Vipps_Agreement::STATUS_ACTIVE ) {
			$this->complete_order( $order, $agreement->id );

			$order->add_order_note( __( 'The subtotal is zero, the order is free for this subscription period.', 'woo-vipps' ) );
			$order->save();
		}

		// if EXPIRED or STOPPED we can fail this order
		if ( in_array( $agreement->status, [
			WC_Vipps_Agreement::STATUS_EXPIRED,
			WC_Vipps_Agreement::STATUS_STOPPED
		], true ) ) {
			$this->check_charge_agreement_cancelled( $order, $agreement );

			return 'CANCELLED';
		}

		return 'SUCCESS';
	}

	/**
	 * Decide whether an uncaptured charge should be captured now, skipped (cancelled order), or
	 * left for the normal finalize path. Returns the status string when this branch terminates the
	 * check, or null to continue with finalize_charge_check().
	 *
	 * @return string|null
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	private function attempt_charge_capture( $order, $order_id, bool $is_captured, string $order_status ): ?string {
		if ( $is_captured ) {
			return null;
		}

		// Stop processing if the order has a cancelled status — there's nothing left to capture.
		if ( $order_status === 'cancelled' ) {
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] This order has not been captured, but has a cancelled status. Skipping capture attempt.', WC_Vipps_Recurring_Helper::get_id( $order ) ) );
			WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );
			$this->unlock_order( $order );

			return 'SUCCESS';
		}

		if ( $this->should_auto_capture_reserved_charge() ) {
			// maybe_capture_payment re-fetches the order, so persist META_CHARGE_ID and META_LATEST_API_STATUS first.
			$this->save_charge_check_order( $order );

			if ( $this->maybe_capture_payment( $order_id ) ) {
				$order->add_order_note( __( 'Payment was automatically captured before the reservation expired.', 'woo-vipps' ) );

				return 'SUCCESS';
			}

			// Capture failed; fall through to finalize so we still record the current charge state.
			return null;
		}

		$is_direct_capture   = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_ORDER_DIRECT_CAPTURE );
		$has_completed_state = $order_status === 'completed';

		// Capture if direct capture is enabled or the order has already been marked Completed.
		if ( $is_direct_capture || $has_completed_state ) {
			$this->save_charge_check_order( $order );
			$this->maybe_capture_payment( $order_id );

			return 'SUCCESS';
		}

		return null;
	}

	/**
	 * Write the final state for the charge, unlock the order, and hand off to process_order_charge.
	 * Returns 'CANCELLED' if the agreement is expired/stopped, otherwise 'SUCCESS'.
	 */
	private function finalize_charge_check( $order, WC_Vipps_Charge $charge, WC_Vipps_Agreement $agreement, bool $initial, bool $is_captured ): string {
		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_CAPTURED, $is_captured );

		if ( $initial ) {
			WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_ORDER_INITIAL, true );
			WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, true );
		}

		$this->unlock_order( $order );

		if ( ! $this->use_high_performance_order_storage() ) {
			clean_post_cache( WC_Vipps_Recurring_Helper::get_id( $order ) );
		}

		$this->process_order_charge( $order, $charge );

		if ( in_array( $agreement->status, [
			WC_Vipps_Agreement::STATUS_STOPPED,
			WC_Vipps_Agreement::STATUS_EXPIRED
		], true ) ) {
			$this->check_charge_agreement_cancelled( $order, $agreement, $charge );

			return 'CANCELLED';
		}

		return 'SUCCESS';
	}

	/**
	 * @param $order
	 * @param WC_Vipps_Agreement $agreement
	 * @param bool|WC_Vipps_Charge $charge
	 *
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	public function check_charge_agreement_cancelled( $order, WC_Vipps_Agreement $agreement, $charge = false ): void {
		$order->update_status( 'cancelled', sprintf( /* translators: %s: Vipps or MobilePay */ __( 'The agreement was cancelled or expired in %s', 'woo-vipps' ), $this->title ) );

		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, false );
		$order->save();

		// cancel charge
		if ( $charge && in_array( $charge->status, [
				WC_Vipps_Charge::STATUS_DUE,
				WC_Vipps_Charge::STATUS_PENDING
			], true ) ) {
			// The order's own key belongs to the charge request, and reusing a key on another request gives a 409
			$this->api->cancel_charge( $agreement->id, $charge->id, $this->api->generate_idempotency_key() );
		}
	}

	/**
	 * @param $order
	 * @param $transaction_id
	 */
	public function complete_order( $order, $transaction_id ): void {
		if ( WC_Vipps_Recurring_Profile::needs_completion( $order ) ) {
			$order->update_meta_data( WC_Vipps_Recurring_Profile::META_PAYMENT_STATUS, WC_Vipps_Charge::STATUS_CHARGED );
			$order->update_meta_data( WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, true );
			$order->save();
			return;
		}

		$order->payment_complete( $transaction_id );

		// Controlled by the `transition_renewals_to_completed` setting
		// Only applicable to renewal orders
		if ( wcs_order_contains_renewal( $order ) && $order->get_status() !== 'completed' ) {
			$order->update_status( $this->transition_renewals_to_completed ? 'completed' : 'processing' );
		}

		// Unlock the order and make sure we tell our cronjob to stop periodically checking the status of this order
		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, false );
		$this->unlock_order( $order );

		if ( is_callable( [ $order, 'save' ] ) ) {
			$order->save();
		}

		do_action( 'wc_vipps_recurring_after_payment_complete', $order );
	}

	/**
	 * @param $order
	 * @param WC_Vipps_Charge|null $charge
	 */
	public function process_order_charge( $order, ?WC_Vipps_Charge $charge = null ): void {
		if ( ! $charge ) {
			// No charge
			return;
		}

		if ( WC_Vipps_Recurring_Profile::needs_completion( $order ) ) {
			$order->update_meta_data( WC_Vipps_Recurring_Profile::META_PAYMENT_STATUS, $charge->status );
			$order->update_meta_data( WC_Vipps_Recurring_Helper::META_CHARGE_ID, $charge->id );
			$order->update_meta_data( WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, true );
			$this->save_charge_check_order( $order );
			return;
		}

		// If payment has already been completed, this function is redundant.
		if ( ! WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING ) ) {
			return;
		}

		do_action( 'wc_vipps_recurring_before_process_order_charge', $order );

		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_ID, $charge->id );
		$transaction_id = WC_Vipps_Recurring_Helper::get_transaction_id_for_order( $order );

		// Reduce stock
		$reduce_stock = $charge->status === WC_Vipps_Charge::STATUS_CHARGED || in_array( $charge->status, [
				WC_Vipps_Charge::STATUS_DUE,
				WC_Vipps_Charge::STATUS_PENDING
			], true );

		if ( $reduce_stock ) {
			$order_stock_reduced = WC_Vipps_Recurring_Helper::is_stock_reduced_for_order( $order );

			if ( ! $order_stock_reduced ) {
				WC_Vipps_Recurring_Helper::reduce_stock_for_order( $order );
			}
		}

		// status: CHARGED
		if ( $charge->status === WC_Vipps_Charge::STATUS_CHARGED ) {
			$this->complete_order( $order, $charge->id );

			/* translators: Vipps/MobilePay Charge ID */
			$message = sprintf( __( 'Charge completed (Charge ID: %s)', 'woo-vipps' ), $charge->id );
			$order->add_order_note( $message );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Completed order for charge: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id ) );
		}

		// status: RESERVED
		// not auto captured, so we need to put the order status to `$this->default_reserved_charge_status`
		if ( empty( $transaction_id ) && $charge->status === WC_Vipps_Charge::STATUS_RESERVED
		     && ! wcs_order_contains_renewal( $order ) ) {
			WC_Vipps_Recurring_Helper::set_transaction_id_for_order( $order, $charge->id );

			$message = __( 'Waiting for you to capture the payment', 'woo-vipps' );
			$order->update_status( $this->default_reserved_charge_status, $message );
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Charge reserved: %s (%s)', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id, $charge->status ) );
		}

		// status: RESERVED
		// Part of a renewal, so we need to put the order status to `$this->default_renewal_status` or completed and charge the payment.
		if ( empty( $transaction_id ) && $charge->status === WC_Vipps_Charge::STATUS_RESERVED
		     && wcs_order_contains_renewal( $order ) ) {
			// NOTE: should we respect $order->needs_processing() here?
			// If the answer is yes, we also need to make sure we create a RESERVE_CAPTURE charge when creating new charges as well.
			if ( $this->maybe_capture_payment( WC_Vipps_Recurring_Helper::get_id( $order ) ) ) {
				WC_Vipps_Recurring_Helper::set_transaction_id_for_order( $order, $charge->id );
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Charge captured for renewal order: %s (%s)', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id, $charge->status ) );

				$status = $this->transition_renewals_to_completed ? 'completed' : $this->default_renewal_status;
				$order->update_status( $status );
			}
		}

		// status: DUE or PENDING
		// when DUE, we need to check that it becomes another status in a cron
		$initial = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_ORDER_INITIAL )
		           && ! wcs_order_contains_renewal( $order );

		if ( ! $initial && ! $transaction_id && ( $charge->status === WC_Vipps_Charge::STATUS_DUE
		                                          || ( $charge->status === WC_Vipps_Charge::STATUS_PENDING
		                                               && wcs_order_contains_renewal( $order ) ) ) ) {
			WC_Vipps_Recurring_Helper::set_transaction_id_for_order( $order, $charge->id );

			WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_CAPTURED, true );

			$order->update_status( $this->default_renewal_status, $this->get_due_charge_note( $charge ) );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Charge due or pending: %s (%s)', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id, $charge->status ) );
		}

		// status: CANCELLED
		if ( $charge->status === WC_Vipps_Charge::STATUS_CANCELLED && ! wcs_order_contains_renewal( $order ) ) {
			$order->update_status( 'cancelled', sprintf( /* translators: %s: Vipps or MobilePay */ __( '%s payment cancelled.', 'woo-vipps' ), $this->title ) );
			WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Charge cancelled: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id ) );
		}

		// status: FAILED, or CANCELLED (renewal)
		if ( in_array( $charge->status, [
			WC_Vipps_Charge::STATUS_FAILED,
			WC_Vipps_Charge::STATUS_CANCELLED
		], true ) ) {
			$order->update_status( 'failed', sprintf( /* translators: %s: Vipps or MobilePay */ __( '%s payment failed.', 'woo-vipps' ), $this->title ) );
			WC_Vipps_Recurring_Helper::set_order_charge_failed( $order, $charge );

			// if subscription status is already pending-cancel, we should cancel it completely
			// this is not WooCommerce Subscription's job as this issue is caused by Vipps' internal retry logic
			$subscriptions = $this->get_subscriptions_for_order( $order );
			foreach ( $subscriptions as $subscription ) {
				if ( $subscription->get_status() !== 'pending-cancel' ) {
					continue;
				}

				$subscription->update_status( 'cancelled' );
			}

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Charge failed: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id ) );
		}

		// if status was FAILED, but no longer is
		if ( $charge->status !== WC_Vipps_Charge::STATUS_FAILED
		     && WC_Vipps_Recurring_Helper::is_charge_failed_for_order( $order )
		     && in_array( $charge->status, [ WC_Vipps_Charge::STATUS_PROCESSING, 'DUE', 'PENDING' ], true ) ) {
			WC_Vipps_Recurring_Helper::set_order_charge_not_failed( $order, $charge->id );
		}

		$this->save_charge_check_order( $order );
	}

	/**
	 * Proceed with current request using new login session (to ensure consistent nonce).
	 *
	 * @param $cookie
	 */
	public function set_cookie_on_current_request( $cookie ): void {
		$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
	}

	/**
	 * Returns all supported currencies for this payment method.
	 *
	 * @return array
	 * @version 4.0.0
	 * @since 4.0.0
	 */
	public function get_supported_currency(): array {
		return apply_filters(
			'wc_vipps_recurring_supported_currencies',
			[
				'NOK',
				'DKK',
				'EUR',
				'SEK'
			]
		);
	}

	/**
	 * Checks to see if all criteria is met before showing payment method.
	 *
	 * @return bool
	 * @version 4.0.0
	 * @since 4.0.0
	 */
	public function is_available(): bool {
		if ( ! in_array( get_woocommerce_currency(), $this->get_supported_currency(), true ) ) {
			return false;
		}

		return parent::is_available();
	}

	/**
	 * Triggered when it's time to charge a subscription
	 *
	 * @param $amount_to_charge
	 * @param $order
	 *
	 * @return bool
	 *
	 * @throws Exception
	 */
	public function scheduled_subscription_payment( $amount_to_charge, $order ): bool {
		try {
			return $this->process_subscription_payment( $amount_to_charge, $order );
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			// We can't tell whether Vipps/MobilePay created the charge. The order is still marked as pending, so the
			// status check will confirm the charge, or create it again with the same request and idempotency key.
			/* translators: %1$s: Vipps or MobilePay, %2$s: error message */
			$order->add_order_note( sprintf( __( 'Could not confirm the charge with %1$s: %2$s. We will keep checking the status of this order.', 'woo-vipps' ), $this->title, $e->getMessage() ) );
			$order->save();

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Temporary error in process_subscription_payment: %s', $order->get_id(), $e->getMessage() ) );

			return false;
		} catch ( Exception $e ) {
			// if we reach this point we consider the error to be completely unrecoverable.
			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );
			$order->update_status( 'failed' );

			/* translators: Error message */
			$message = sprintf( __( 'Failed creating a charge: %s', 'woo-vipps' ), $e->getMessage() );
			$order->add_order_note( $message );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Error in process_subscription_payment: %s', $order->get_id(), $e->getMessage() ) );

			return false;
		}
	}

	/**
	 * Triggered when a subscription is cancelled
	 *
	 * @param WC_Subscription $subscription
	 *
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function maybe_cancel_subscription( $subscription ): void {
		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $subscription );
		if ( $payment_method !== $this->id ) {
			// If this is not the payment method, an agreement would not be available.
			return;
		}

		// Prevent temporary cancellations from reaching this code
		$new_status = $subscription->get_status();
		if ( $new_status !== 'cancelled' ) {
			return;
		}

		$subscription_id = WC_Vipps_Recurring_Helper::get_id( $subscription );

		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $subscription );
		if ( $agreement_id === null ) {
			return;
		}

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] maybe_cancel_subscription for agreement: %s', $subscription_id, $agreement_id ) );

		$agreement = $this->api->get_agreement( $agreement_id );

		if ( $agreement->status === WC_Vipps_Agreement::STATUS_ACTIVE ) {
			$this->maybe_handle_subscription_status_transitions( $subscription, $new_status, 'active' );
			$this->maybe_update_subscription_details_in_app( WC_Vipps_Recurring_Helper::get_id( $subscription ) );

			// Woo Subscriptions sets the next payment date to 0 when a subscription is cancelled, thus we have to calculate it ourselves.
			$last_payment_time = max( $subscription->get_time( 'last_order_date_created' ), $subscription->get_time( 'last_order_date_paid' ) );
			$next_payment      = wcs_add_time( $subscription->get_billing_interval( 'edit' ), $subscription->get_billing_period( 'edit' ), $last_payment_time, 'offset_site_time' );

			if ( ! wp_next_scheduled( 'woocommerce_vipps_recurring_cancel_subscription', [
				$subscription_id,
				$agreement_id
			] ) ) {
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Scheduled a cancellation event for agreement %s at timestamp: %s', $subscription_id, $agreement_id, $next_payment ) );

				wp_schedule_single_event( $next_payment, 'woocommerce_vipps_recurring_cancel_subscription', [
					$subscription_id,
					$agreement_id
				] );
			}
		}
	}

	/**
	 * @param int $order_id
	 * @param null $amount
	 * @param string $reason
	 *
	 * @throws Exception
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): ?bool {
		$order        = wc_get_order( $order_id );
		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $order );
		$charge_id    = WC_Vipps_Recurring_Helper::get_charge_id_from_order( $order );

		$created = $order->get_date_created( null );
		if ( $created ) {
			$diff = ( new DateTime() )->diff( $created );

			if ( $diff->days > 365 ) {
				/* translators: %s is the days as an integer since the order was created */
				$err = sprintf( __( 'You cannot refund a charge that was made more than 365 days ago. This order was created %s days ago.', 'woo-vipps' ), $diff->days );
				throw new \RuntimeException( $err );
			}
		}

		try {
			if ( $amount !== null ) {
				$amount = WC_Vipps_Recurring_Helper::get_vipps_amount( $amount );
			}

			$this->api->refund_charge( $agreement_id, $charge_id, $amount, $reason );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] process_refund for charge: %s and agreement: %s', $order_id, $charge_id, $agreement_id ) );

			return true;
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			$msg = sprintf( /* translators: %s: Vipps or MobilePay */ __( 'A temporary error occurred when refunding a payment through %s. Please ensure the order is refunded manually or reset the order to "Processing" and try again.', 'woo-vipps' ), $this->title );
			throw new \RuntimeException( $msg );
		} catch ( WC_Vipps_Recurring_Exception $e ) {
			// attempt to cancel charge instead
			if ( (float) $order->get_remaining_refund_amount() === 0.00 ) {
				// The order's own key belongs to the charge request, and reusing a key on another request gives a 409
				$this->api->cancel_charge( $agreement_id, $charge_id, $this->api->generate_idempotency_key() );

				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, false );
				$order->save();

				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] process_refund cancelled charge instead of refunding: %s and agreement: %s', $order_id, $charge_id, $agreement_id ) );

				return true;
			}

			// if the remaining refund amount is not equal to the amount we're trying to refund
			// that probably means we are trying to partially refund a charge that hasn't yet cleared
			if ( (float) $order->get_remaining_refund_amount() !== 0.00 ) {
				$err = __( 'You can not partially refund a pending or due charge. Please wait till the payment clears first or refund the full amount instead.', 'woo-vipps' );
				throw new \RuntimeException( $err );
			}

			$err = sprintf( /* translators: %s: Vipps or MobilePay */ __( 'An unexpected error occurred while refunding a payment in %s.', 'woo-vipps' ), $this->title );
			throw new \RuntimeException( $err );
		}
	}

	/**
	 * @param $order
	 *
	 * @return mixed|string
	 */
	public function get_idempotency_key( $order ) {
		$idempotency_key = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_ORDER_IDEMPOTENCY_KEY );

		if ( ! $idempotency_key ) {
			$idempotency_key = $this->generate_idempotency_key( $order );
		}

		return $idempotency_key;
	}

	/**
	 * @param $order
	 *
	 * @return string
	 */
	protected function generate_idempotency_key( $order ): string {
		$idempotency_key = $this->api->generate_idempotency_key();

		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_ORDER_IDEMPOTENCY_KEY, $idempotency_key );
		$order->save();

		return $idempotency_key;
	}

	/**
	 * @param $amount
	 * @param WC_Order $renewal_order
	 *
	 * @return bool
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 * @throws WC_Data_Exception
	 */
	public function process_subscription_payment( $amount, $renewal_order ): bool {
		$renewal_order_id = WC_Vipps_Recurring_Helper::get_id( $renewal_order );

		if ( WC_Vipps_Recurring_Helper::order_locked( $renewal_order ) ) {
			return true;
		}

		WC_Vipps_Recurring_Helper::lock_order( $renewal_order );

		// Until Vipps/MobilePay has confirmed the charge, a lost response must not leave us without a way back to it.
		// Marking the order as pending as well lets the status check pick it up, even if this request dies halfway.
		// We store when this started, so we know when to stop trying.
		WC_Vipps_Recurring_Helper::update_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED, time() );
		WC_Vipps_Recurring_Helper::update_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, true );
		$renewal_order->save();

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] process_subscription_payment attempting to create charge', $renewal_order->get_id() ) );

		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $renewal_order );

		if ( ! $agreement_id ) {
			throw new WC_Vipps_Recurring_Exception( 'Fatal error: Vipps MobilePay agreement id does not exist.' );
		}

		$agreement = $this->api->get_agreement( $agreement_id );
		$amount    = WC_Vipps_Recurring_Helper::get_vipps_amount( $amount );

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] process_subscription_payment on agreement: %s', $renewal_order->get_id(), json_encode( $agreement->to_array() ) ) );

		/*
		 * if this is triggered by the Woo Subscriptions retry system we need to delete the data related to the old payment
		 * and create an entirely new charge.
		 */
		$charge_has_failed = WC_Vipps_Recurring_Helper::is_charge_failed_for_order( $renewal_order );

		// if the previous charge is 'FAILED' we can assume this is an automatic retry instead of a normal renewal process.
		if ( $charge_has_failed ) {
			// check that the currently attached charge is in fact failed
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] it looks like the charge on agreement: %s failed. Deleting renewal meta and creating a new charge.', $renewal_order->get_id(), $agreement->id ) );

			// note: delete transaction id as we use this to determine whether to update the order status in check_charge_status.
			$renewal_order->set_transaction_id( 0 );
			$renewal_order = $this->delete_renewal_meta( $renewal_order );

			$this->reset_charge_request( $renewal_order );

			// clean the post cache for the renewal order to force Woo to fetch meta again.
			if ( ! $this->use_high_performance_order_storage() ) {
				clean_post_cache( $renewal_order_id );
			}
		}

		$charge_id = $this->create_renewal_charge( $renewal_order, $agreement, $amount );

		WC_Vipps_Recurring_Helper::update_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_ID, $charge_id );
		WC_Vipps_Recurring_Helper::set_order_as_pending( $renewal_order, $charge_id );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] process_subscription_payment created charge: %s', $renewal_order->get_id(), $charge_id ) );

		$charge = $this->api->get_charge( $agreement->id, $charge_id );

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] process_subscription_payment fetched charge: %s', $renewal_order->get_id(), json_encode( $charge->to_array() ) ) );

		$this->process_order_charge( $renewal_order, $charge );
		$renewal_order->save();

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] process_subscription_payment for charge: %s and agreement: %s', $renewal_order->get_id(), $charge->id, $agreement->id ) );

		return true;
	}

	/**
	 * Create the charge for a renewal order, or find the one an earlier attempt created without us getting the response.
	 * The request is stored with the idempotency key, so a repeat sends the exact same request.
	 *
	 * @param WC_Order $renewal_order
	 * @param WC_Vipps_Agreement $agreement
	 * @param int $amount
	 * @param bool $allow_create Whether to create the charge when no earlier attempt created it
	 *
	 * @return string|null The charge id, or null when there is no charge and we were not allowed to create one
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	private function create_renewal_charge( $renewal_order, WC_Vipps_Agreement $agreement, int $amount, bool $allow_create = true ): ?string {
		$request            = WC_Vipps_Recurring_Helper::get_meta( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_REQUEST );
		$requested_order_id = $this->get_requested_charge_id( $renewal_order );
		$is_repeat          = $requested_order_id !== null;

		if ( $is_repeat ) {
			// Vipps/MobilePay uses our order id as the charge id, so we can look up a charge from an earlier attempt directly.
			$charge = $this->find_charge( $agreement->id, $requested_order_id );
			if ( $charge ) {
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Found existing charge %s from an earlier attempt', WC_Vipps_Recurring_Helper::get_id( $renewal_order ), $charge->id ) );

				return $charge->id;
			}
		}

		if ( ! $allow_create ) {
			return null;
		}

		// The due date must be at least one day ahead, so a request from an earlier day can't be repeated.
		if ( $is_repeat && $request['due'] <= date( 'Y-m-d' ) ) {
			$this->reset_charge_request( $renewal_order );
			$request = null;
		}

		if ( ! is_array( $request ) || empty( $request['order_id'] ) ) {
			// Make sure the key exists before we store the request that belongs to it.
			$this->get_idempotency_key( $renewal_order );

			$request = [
				'order_id' => WC_Vipps_Recurring_Helper::generate_vipps_order_id( $renewal_order, $this->order_prefix ),
				'due'      => date( 'Y-m-d', time() + 3600 * 24 ),
				'amount'   => $amount,
			];

			WC_Vipps_Recurring_Helper::update_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_REQUEST, $request );
			$renewal_order->save();
		}

		try {
			$charge = $this->api->create_charge( $agreement, $this->get_idempotency_key( $renewal_order ), WC_Vipps_Recurring_Helper::get_id( $renewal_order ), $request['order_id'], $request['amount'], $request['due'] );
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			throw $e;
		} catch ( WC_Vipps_Recurring_Exception $e ) {
			// The order id is unique, so a conflict on a repeat can mean the charge exists after all.
			$charge = $is_repeat && $e->response_code === 409 ? $this->find_charge( $agreement->id, $request['order_id'] ) : null;
			if ( ! $charge ) {
				throw $e;
			}

			return $charge->id;
		}

		return $charge['chargeId'];
	}

	/**
	 * The charge id we asked Vipps/MobilePay to use, if we have sent a charge request for this order
	 *
	 * @param WC_Order $order
	 *
	 * @return string|null
	 */
	private function get_requested_charge_id( $order ): ?string {
		$request = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_REQUEST );

		return is_array( $request ) && ! empty( $request['order_id'] ) ? $request['order_id'] : null;
	}

	/**
	 * @param string $agreement_id
	 * @param string $charge_id
	 *
	 * @return WC_Vipps_Charge|null null when Vipps/MobilePay has no such charge
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	private function find_charge( string $agreement_id, string $charge_id ): ?WC_Vipps_Charge {
		try {
			return $this->api->get_charge( $agreement_id, $charge_id );
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			throw $e;
		} catch ( WC_Vipps_Recurring_Exception $e ) {
			if ( $e->response_code === 404 ) {
				return null;
			}

			throw $e;
		}
	}

	/**
	 * Start over with a new idempotency key and charge request
	 *
	 * @param WC_Order $order
	 */
	private function reset_charge_request( $order ): void {
		WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_REQUEST );
		$this->generate_idempotency_key( $order );
	}

	/**
	 * Find or create the charge for a renewal order whose charge creation was never confirmed by Vipps/MobilePay.
	 *
	 * @param WC_Order $order
	 * @param WC_Vipps_Agreement $agreement
	 *
	 * @return string|null null when the charge is confirmed and the order can be checked as usual, otherwise the status to return
	 */
	private function confirm_unconfirmed_charge( $order, WC_Vipps_Agreement $agreement ): ?string {
		$order_id = WC_Vipps_Recurring_Helper::get_id( $order );

		// The scheduled payment is still waiting for Vipps/MobilePay
		if ( WC_Vipps_Recurring_Helper::order_locked( $order ) ) {
			return 'SUCCESS';
		}

		// Once the order no longer needs payment, for instance because it was marked as paid by hand,
		// we keep a charge an earlier attempt created, but we never create a new one.
		$allow_create = $order->needs_payment();

		try {
			$charge_id = $this->create_renewal_charge( $order, $agreement, WC_Vipps_Recurring_Helper::get_vipps_amount( $order->get_total() ), $allow_create );
		} catch ( WC_Vipps_Recurring_Temporary_Exception | WC_Vipps_Recurring_Config_Exception $e ) {
			$unconfirmed_since = (int) WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );
			$max_age           = (int) apply_filters( 'wc_vipps_recurring_unconfirmed_charge_max_age', 3 * DAY_IN_SECONDS, $order );

			if ( time() - $unconfirmed_since < $max_age ) {
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Could not confirm charge yet: %s', $order_id, $e->getMessage() ) );

				return 'SUCCESS';
			}

			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );

			if ( $allow_create ) {
				// The order is still pending, so failing it cancels a charge an earlier attempt may have created.
				/* translators: %1$s: Vipps or MobilePay, %2$s: error message */
				$order->update_status( 'failed', sprintf( __( 'Gave up creating a charge, because %1$s has not confirmed it for too long. The last error was: %2$s', 'woo-vipps' ), $this->title, $e->getMessage() ) );
			} else {
				WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );

				/* translators: %1$s: Vipps or MobilePay, %2$s: error message */
				$order->add_order_note( sprintf( __( 'Gave up looking up the charge in %1$s. Please check this order in the %1$s portal. The last error was: %2$s', 'woo-vipps' ), $this->title, $e->getMessage() ) );
				$order->save();
			}

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Gave up confirming charge after %d seconds: %s', $order_id, time() - $unconfirmed_since, $e->getMessage() ) );

			return 'CANCELLED';
		} catch ( WC_Vipps_Recurring_Exception $e ) {
			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );

			if ( $allow_create ) {
				// Leave the order pending, so failing it cancels a charge an earlier attempt may have created.
				/* translators: Error message */
				$order->update_status( 'failed', sprintf( __( 'Failed creating a charge: %s', 'woo-vipps' ), $e->getMessage() ) );
			} else {
				WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );

				/* translators: %1$s: Vipps or MobilePay, %2$s: error message */
				$order->add_order_note( sprintf( __( 'Could not look up the charge in %1$s: %2$s', 'woo-vipps' ), $this->title, $e->getMessage() ) );
				$order->save();
			}

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Error confirming unconfirmed charge: %s', $order_id, $e->getMessage() ) );

			return 'CANCELLED';
		}

		if ( $charge_id === null ) {
			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );
			WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );

			$order->add_order_note( sprintf( /* translators: %s: Vipps or MobilePay */ __( 'The order no longer needs payment, so no charge was created in %s.', 'woo-vipps' ), $this->title ) );
			$order->save();

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Order no longer needs payment, did not create a charge', $order_id ) );

			return 'CANCELLED';
		}

		WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_ID, $charge_id );
		WC_Vipps_Recurring_Helper::set_order_as_pending( $order, $charge_id );
		WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );

		/* translators: %1$s: Vipps or MobilePay, %2$s: charge ID */
		$order->add_order_note( sprintf( __( '%1$s confirmed the charge (Charge ID: %2$s)', 'woo-vipps' ), $this->title, $charge_id ) );
		$order->save();

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Confirmed charge: %s', $order_id, $charge_id ) );

		return null;
	}

	/**
	 * A failed order must end up either paid, or with nothing left in Vipps/MobilePay that can charge it. Its charge can
	 * still go through, for instance when Vipps/MobilePay answered too late for us to keep the order. Complete the order
	 * when its own charge was charged, and cancel the charge while it is still waiting.
	 *
	 * @param WC_Order $order
	 *
	 * @return string COMPLETED when the order was paid, PROCESSING when the charge is being processed and we should check
	 *                again, or SETTLED when nothing more can happen to it
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	private function settle_failed_order( $order ): string {
		$order_id     = WC_Vipps_Recurring_Helper::get_id( $order );
		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $order );
		$charge_id    = $this->get_requested_charge_id( $order ) ?: WC_Vipps_Recurring_Helper::get_charge_id_from_order( $order );

		if ( ! $agreement_id || ! $charge_id ) {
			return 'SETTLED';
		}

		try {
			$charge = $this->find_charge( $agreement_id, $charge_id );
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			throw $e;
		} catch ( Exception $e ) {
			return 'SETTLED';
		}

		if ( ! $charge || ! $this->charge_belongs_to_order( $order, $charge ) ) {
			return 'SETTLED';
		}

		if ( $charge->status === WC_Vipps_Charge::STATUS_CHARGED ) {
			WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, true );
			$order->add_order_note( sprintf( /* translators: %s: Vipps or MobilePay */ __( '%s charged this order after it was marked as failed.', 'woo-vipps' ), $this->title ) );

			$this->process_order_charge( $order, $charge );

			return 'COMPLETED';
		}

		if ( $charge->status === WC_Vipps_Charge::STATUS_PROCESSING ) {
			return 'PROCESSING';
		}

		if ( in_array( $charge->status, [ WC_Vipps_Charge::STATUS_DUE, WC_Vipps_Charge::STATUS_PENDING ], true ) ) {
			try {
				$this->api->cancel_charge( $agreement_id, $charge->id, $this->api->generate_idempotency_key() );
				$order->add_order_note( sprintf( /* translators: %s: Vipps or MobilePay */ __( 'Cancelled due charge in %s.', 'woo-vipps' ), $this->title ) );
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Cancelled DUE charge with ID: %s for agreement with ID: %s', $order_id, $charge->id, $agreement_id ) );
			} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
				throw $e;
			} catch ( Exception $e ) {
				$order->add_order_note( sprintf( /* translators: %s: Vipps or MobilePay */ __( 'Could not cancel charge in %s. Please manually check the status of this order if you plan to process a new renewal order!', 'woo-vipps' ), $this->title ) );
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Failed cancelling DUE charge with ID: %s for agreement with ID: %s. Error: %s', $order_id, $charge->id, $agreement_id, $e->getMessage() ) );
			}
		}

		return 'SETTLED';
	}

	/**
	 * Renewal orders can carry a charge id copied from elsewhere, so only trust a charge that was created for this order.
	 *
	 * @param WC_Order $order
	 * @param WC_Vipps_Charge $charge
	 *
	 * @return bool
	 */
	private function charge_belongs_to_order( $order, WC_Vipps_Charge $charge ): bool {
		$request = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_REQUEST );

		if ( ! empty( $request['order_id'] ) && $request['order_id'] === $charge->id ) {
			return true;
		}

		if ( $charge->id === WC_Vipps_Recurring_Helper::generate_vipps_order_id( $order, $this->order_prefix ) ) {
			return true;
		}

		return $charge->external_id !== null && $charge->external_id === (string) WC_Vipps_Recurring_Helper::get_id( $order );
	}

	private function get_due_charge_note( WC_Vipps_Charge $charge ): string {
		// The due date is the day Vipps/MobilePay processes the charge, at a time of its choosing, so we show the date.
		$due_date = $charge->due instanceof DateTime ? $charge->due->format( 'Y-m-d' ) : (string) $charge->due;
		$due_date = date_i18n( wc_date_format(), strtotime( $due_date ) );

		// translators: %1$s: Vipps or MobilePay, %2$s: charge ID, %3$s: the date the charge is due
		$note = sprintf( __( '%1$s charge created: %2$s. The customer will be charged on %3$s.', 'woo-vipps' ), $this->title, $charge->id, $due_date );

		if ( $charge->retry_days > 0 ) {
			// translators: %1$s: Vipps or MobilePay, %2$d: the number of days it keeps retrying a failed charge
			$note .= ' ' . sprintf( _n( 'If the charge fails, %1$s retries it for up to %2$d day.', 'If the charge fails, %1$s retries it for up to %2$d days.', $charge->retry_days, 'woo-vipps' ), $this->title, $charge->retry_days );
		}

		return $note;
	}

	/**
	 * Maybe capture a payment if it has not already been captured
	 *
	 * @param $order_id
	 *
	 * @return bool
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function maybe_capture_payment( $order_id ): bool {
		$order = wc_get_order( $order_id );

		if ( ! WC_Vipps_Recurring_Helper::can_capture_charge_for_order( $order ) ) {
			return false;
		}

		return $this->capture_payment( $order );
	}

	/**
	 * Capture an initial payment manually
	 *
	 * @param $order
	 *
	 * @return bool
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function capture_payment( $order ): bool {
		if ( WC_Vipps_Recurring_Profile::needs_completion( $order ) ) {
			$this->admin_error( __( 'Complete the recurring customer profile before capturing this payment.', 'woo-vipps' ) );
			return false;
		}

		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $order );
		$charge_id    = WC_Vipps_Recurring_Helper::get_charge_id_from_order( $order );

		try {
			$agreement = new WC_Vipps_Agreement( [
				'id' => $agreement_id
			] );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Fetching charge to prepare for capture', WC_Vipps_Recurring_Helper::get_id( $order ) ) );
			$charge = $this->api->get_charge( $agreement->id, $charge_id );

			$idempotency_key = $this->get_idempotency_key( $order );

			if ( $charge->status ) {
				if ( ! in_array( $charge->status, [
					WC_Vipps_Charge::STATUS_RESERVED,
					WC_Vipps_Charge::STATUS_PARTIALLY_CAPTURED
				], true ) ) {
					if ( $this->complete_duplicate_capture_if_charged( $order, $charge ) ) {
						return true;
					}

					WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Charge does not have the status RESERVED or PARTIALLY_CAPTURED for agreement: %s in capture_payment. Found status: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $agreement_id, $charge->status ) );
					WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );

					/* translators: %s: The charge's status */
					$order->add_order_note( sprintf( __( 'Could not capture charge because the status is not RESERVED or PARTIALLY_CAPTURED. Found status: %s', 'woo-vipps' ), $charge->status ) );
					$order->save();

					return false;
				}
			}

			$captured_charge = $this->capture_reserved_charge( $charge, $agreement, $order, $idempotency_key );

			WC_Vipps_Recurring_Helper::set_order_as_pending( $order, $captured_charge->id );
			$order->save();

			$this->process_order_charge( $order, $captured_charge );

			if ( ! $this->use_high_performance_order_storage() ) {
				clean_post_cache( WC_Vipps_Recurring_Helper::get_id( $order ) );
			}

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Finished running capture_payment successfully', WC_Vipps_Recurring_Helper::get_id( $order ) ) );

			return true;
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Temporary error in capture_payment: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $e->getMessage() ) );
			$this->admin_error( sprintf( /* translators: %s: Vipps or MobilePay */ __( '%s is temporarily unavailable.', 'woo-vipps' ), $this->title ) );

			return false;
		} catch ( WC_Vipps_Recurring_Config_Exception $e ) {
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Configuration error in capture_payment: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $e->getMessage() ) );
			$this->admin_error( $e->getMessage() );

			return false;
		} catch ( WC_Vipps_Recurring_Exception $e ) {
			// Only treat HTTP 400 as terminal here (e.g. trying to capture a charge older than 180 days).
			// Other 4xx/unknown errors are re-thrown so they aren't silently swallowed.
			if ( $e->response_code !== 400 ) {
				throw $e;
			}

			if ( $this->is_duplicate_capture_amount_error( $e )
			     && $this->complete_duplicate_capture_after_status_check( $order, $agreement_id, $charge_id ) ) {
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Treating capture_payment HTTP 400 as duplicate capture after charge status re-check: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $e->getMessage() ) );

				return true;
			}

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Unrecoverable error in capture_payment (HTTP 400): %s', WC_Vipps_Recurring_Helper::get_id( $order ), $e->getMessage() ) );

			// Stop the periodic charge-status check from retrying this capture forever.
			WC_Vipps_Recurring_Helper::set_order_as_not_pending( $order );

			/* translators: %1$s: Vipps or MobilePay, %2$s: error message */
			$note = sprintf( __( 'Could not capture %1$s charge (HTTP 400): %2$s', 'woo-vipps' ), $this->title, $e->getMessage() );

			if ( $order->get_status() !== 'completed' ) {
				$order->update_status( 'failed', $note );
			} else {
				$order->add_order_note( $note );
			}

			$order->save();

			return false;
		}
	}

	private function is_duplicate_capture_amount_error( WC_Vipps_Recurring_Exception $e ): bool {
		return stripos( $e->getMessage(), 'higher than the remaining capturable amount' ) !== false;
	}

	private function complete_duplicate_capture_after_status_check( $order, string $agreement_id, string $charge_id ): bool {
		try {
			return $this->complete_duplicate_capture_if_charged( $order, $this->api->get_charge( $agreement_id, $charge_id ) );
		} catch ( Exception $retry_e ) {
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Could not re-check charge status after duplicate capture error: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $retry_e->getMessage() ) );

			return false;
		}
	}

	private function complete_duplicate_capture_if_charged( $order, WC_Vipps_Charge $charge ): bool {
		if ( $charge->status !== WC_Vipps_Charge::STATUS_CHARGED ) {
			return false;
		}

		WC_Vipps_Recurring_Helper::set_latest_api_status_for_order( $order, $charge->status );
		WC_Vipps_Recurring_Helper::set_order_as_pending( $order, $charge->id );
		$order->save();

		$this->process_order_charge( $order, $charge );

		if ( ! $this->use_high_performance_order_storage() ) {
			clean_post_cache( WC_Vipps_Recurring_Helper::get_id( $order ) );
		}

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Finished capture_payment from already charged charge: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id ) );

		return true;
	}

	/**
	 * @param WC_Vipps_Charge $charge
	 * @param WC_Vipps_Agreement $agreement
	 * @param $order
	 * @param string $idempotency_key
	 */
	public function capture_reserved_charge( WC_Vipps_Charge $charge, WC_Vipps_Agreement $agreement, $order, string $idempotency_key ): WC_Vipps_Charge {
		if ( WC_Vipps_Recurring_Profile::needs_completion( $order ) ) {
			throw new WC_Vipps_Recurring_Temporary_Exception( 'Recurring customer profile completion is pending' );
		}

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Attempting to capture reserve charge: %s for agreement: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id, $agreement->id ) );

		$this->api->capture_reserved_charge( $agreement, $charge, $idempotency_key );

		// Set the charge status manually as we can safely assume it was charged here. This avoids making another API request.
		$charge->set_status( WC_Vipps_Charge::STATUS_CHARGED );

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Captured reserve charge: %s for agreement: %s', WC_Vipps_Recurring_Helper::get_id( $order ), $charge->id, $agreement->id ) );

		return $charge;
	}

	/**
	 * @param $order
	 *
	 * @return array
	 */
	public function get_subscriptions_for_order( $order ): array {
		return WC_Vipps_Recurring_Helper::get_subscriptions_for_order( $order );
	}

	private function end_gateway_change_checking( $subscription ) {
		$subscription->delete_meta_data( WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_WAITING_FOR_GATEWAY_CHANGE );
		$subscription->delete_meta_data( '_new_agreement_id' );
		$subscription->delete_meta_data( '_old_agreement_id' );
	}

	/**
	 * @param $subscription_id
	 *
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function maybe_process_gateway_change( $subscription_id ): void {
		$subscription = wcs_get_subscription( $subscription_id );

		if ( $subscription->meta_exists( '_new_agreement_id' ) ) {
			$new_agreement_id = WC_Vipps_Recurring_Helper::get_meta( $subscription, '_new_agreement_id' );

			try {
				$agreement = $this->api->get_agreement( $new_agreement_id );
			} catch ( WC_Vipps_Recurring_Exception $e ) {
				if ( $e->response_code === 404 ) {
					WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Agreement %s not found (404) during gateway change check, ending gateway change checking', WC_Vipps_Recurring_Helper::get_id( $subscription ), $new_agreement_id ) );

					$this->end_gateway_change_checking( $subscription );
					$subscription->save();

					return;
				}

				throw $e;
			}

			if ( $agreement->status === WC_Vipps_Agreement::STATUS_ACTIVE ) {
				$old_agreement_id = WC_Vipps_Recurring_Helper::get_meta( $subscription, '_old_agreement_id' );

				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Processing subscription gateway change with new agreement id: %s and old agreement id: %s', WC_Vipps_Recurring_Helper::get_id( $subscription ), $new_agreement_id, $old_agreement_id ) );

				if ( ! empty( $old_agreement_id ) && $new_agreement_id !== $old_agreement_id ) {
					try {
						$charges         = $this->api->get_charges_for( $old_agreement_id );
						$pending_charges = array_filter( $charges, function ( WC_Vipps_Charge $charge ) {
							return in_array( $charge->status, [
								WC_Vipps_Charge::STATUS_PENDING,
								WC_Vipps_Charge::STATUS_RESERVED,
								WC_Vipps_Charge::STATUS_DUE
							] );
						} );

						// We should not under any circumstances cancel agreements that still have pending charges when changing gateways.
						if ( empty( $pending_charges ) ) {
							WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Cancelling old agreement id: %s in Vipps/MobilePay due to gateway change', WC_Vipps_Recurring_Helper::get_id( $subscription ), $old_agreement_id ) );

							$idempotency_key = $this->get_idempotency_key( $subscription );
							$this->api->cancel_agreement( $old_agreement_id, $idempotency_key );
						}
					} catch ( WC_Vipps_Recurring_Exception $cleanup_e ) {
						// If the old agreement is already gone there's nothing to clean up — proceed with the gateway change.
						if ( $cleanup_e->response_code !== 404 ) {
							throw $cleanup_e;
						}

						WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Old agreement %s no longer exists in Vipps/MobilePay (404), skipping cleanup', WC_Vipps_Recurring_Helper::get_id( $subscription ), $old_agreement_id ) );
					}
				}

				WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID, $new_agreement_id );

				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Subscription gateway change completed', WC_Vipps_Recurring_Helper::get_id( $subscription ) ) );
				WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $subscription, $this->id );
				$this->end_gateway_change_checking( $subscription );
			}

			if ( in_array( $agreement->status, [ WC_Vipps_Agreement::STATUS_STOPPED, 'EXPIRED' ], true ) ) {
				$subscription->add_order_note( sprintf( /* translators: %s: Vipps or MobilePay */ __( 'Payment gateway change request cancelled in %s', 'woo-vipps' ), $this->title ) );
			}

			if ( in_array( $agreement->status, [
				WC_Vipps_Agreement::STATUS_STOPPED,
				WC_Vipps_Agreement::STATUS_EXPIRED
			], true ) ) {
				$this->end_gateway_change_checking( $subscription );
			}

			$subscription->save();
		}
	}

	/**
	 * @param $subscription_id
	 *
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	public function maybe_update_subscription_details_in_app( $subscription_id ): void {
		$subscription = wcs_get_subscription( $subscription_id );

		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $subscription );
		if ( $payment_method !== $this->id ) {
			return;
		}

		$agreement = $this->get_agreement_from_order( $subscription );
		if ( $agreement !== false && $agreement->status !== WC_Vipps_Agreement::STATUS_ACTIVE ) {
			WC_Vipps_Recurring_Helper::set_update_in_app_completed( $subscription );

			return;
		}

		$parent_order = $subscription->get_parent();
		$items        = array_reverse( $subscription->get_items() );

		// we can only ever have one subscription as long as 'multiple_subscriptions' is disabled
		$item = array_pop( $items );

		if ( ! $item ) {
			return;
		}

		$item_name           = $item->get_name();
		$parent_product      = wc_get_product( $item->get_product_id() );
		$product_description = WC_Vipps_Recurring_Helper::get_product_description( $parent_product );

		$agreement_description = null;
		if ( $prefix = WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP_DESCRIPTION_PREFIX ) ) {
			$agreement_description = "[$prefix]";
		}

		if ( $product_description ) {
			$agreement_description .= " $product_description";
		}

		$updated_agreement = ( new WC_Vipps_Agreement() )
			->set_pricing( ( new WC_Vipps_Agreement_Pricing() )
				->set_amount( WC_Vipps_Recurring_Helper::get_vipps_amount( $subscription->get_total() ) ) )
			->set_product_name( $item_name );

		if ( $agreement_description ) {
			$updated_agreement = $updated_agreement->set_product_description( $agreement_description );
		}

		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $subscription );
		if ( empty( $agreement_id ) ) {
			$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $parent_order );
		}

		if ( $agreement_id ) {
			try {
				WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Agreement updated in app for agreement id: %s', $subscription_id, $agreement_id ) );

				$idempotency_key = $this->get_idempotency_key( $subscription );
				$this->api->update_agreement( $agreement_id, $updated_agreement, $idempotency_key );
			} catch ( Exception $e ) {
				// do nothing
			}
		}

		WC_Vipps_Recurring_Helper::set_update_in_app_completed( $subscription );
	}

	/**
	 * @param $order
	 * @param $subscription
	 * @param bool $is_gateway_change
	 *
	 * @return WC_Vipps_Agreement
	 * @throws WC_Vipps_Recurring_Invalid_Value_Exception
	 */
	public function create_vipps_agreement_from_order( $order, $subscription = null, bool $is_gateway_change = false, bool $is_failed_renewal_order = false ): WC_Vipps_Agreement {
		if ( $order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_ATTEMPT ) && ! $is_gateway_change && ! $is_failed_renewal_order ) {
			$body = $order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_BODY );
			if ( is_array( $body ) && $body ) {
				return new WC_Vipps_Agreement( $body );
			}
		}

		$order_id = WC_Vipps_Recurring_Helper::get_id( $order );

		if ( ! $subscription ) {
			$subscription = $order;
		}

		$subscription_id = WC_Vipps_Recurring_Helper::get_id( $subscription );

		// This supports not yet having a subscription, purely because of Express and Checkout orders
		if ( is_a( $subscription, 'WC_Subscription' ) ) {
			$subscription_period   = $subscription->get_billing_period();
			$subscription_interval = $subscription->get_billing_interval();
		} else {
			$subscription_groups = $this->create_partial_subscription_groups_from_order( $order );
			$items               = array_pop( $subscription_groups );
			$product             = $items[0]->get_product();

			$subscription_period   = WC_Subscriptions_Product::get_period( $product );
			$subscription_interval = WC_Subscriptions_Product::get_interval( $product );
		}

		$items = array_reverse( $order->get_items() );

		$has_more_products = count( $items ) > 1;

		// we can only ever have one subscription as long as 'multiple_subscriptions' is disabled, so we can fetch the first subscription
		$subscription_items = array_filter( $items, static function ( $item ) {
			return apply_filters( 'wc_vipps_recurring_item_is_subscription', WC_Subscriptions_Product::is_subscription( $item['product_id'] ), $item );
		} );

		$subscription_item = array_pop( $subscription_items );
		$product           = $subscription_item->get_product();
		$parent_product    = wc_get_product( $subscription_item->get_product_id() );

		$extra_initial_charge_description = '';

		if ( $has_more_products ) {
			$other_items = array_filter( $items, static function ( $other_item ) use ( $subscription_item ) {
				return $subscription_item['product_id'] !== $other_item['product_id'];
			} );

			foreach ( $other_items as $product_item ) {
				$extra_initial_charge_description .= WC_Vipps_Recurring_Helper::get_product_description( $product_item->get_product() ) . ', ';
			}

			$extra_initial_charge_description = rtrim( $extra_initial_charge_description, ', ' );
		}

		$is_virtual     = $product->is_virtual();
		$direct_capture = $parent_product->get_meta( WC_Vipps_Recurring_Helper::META_PRODUCT_DIRECT_CAPTURE ) === 'yes';

		$account_page_id = wc_get_page_id( 'myaccount' );
		$agreement_url = $account_page_id > 0 ? get_permalink( $account_page_id ) : false;

		if ( ! filter_var( $agreement_url, FILTER_VALIDATE_URL ) ) {
			$agreement_url = home_url( '/my-account/' );
		}

		$redirect_url = WC_Vipps_Recurring_Helper::get_payment_redirect_url( $order, $is_gateway_change );

		// total no longer returns the order amount when gateway is being changed
		$agreement_total = $subscription->get_total( 'code' );

		// when we're performing a variation switch we need some special logic in Vipps
		$is_subscription_switch = wcs_order_contains_switch( $order );

		if ( $is_subscription_switch ) {
			$subscription_switch_data = WC_Vipps_Recurring_Helper::get_meta( $order, '_subscription_switch_data' );

			if ( isset( $subscription_switch_data[ array_key_first( $subscription_switch_data ) ]['switches'] ) ) {
				$switches    = $subscription_switch_data[ array_key_first( $subscription_switch_data ) ]['switches'];
				$switch_data = $switches[ array_key_first( $switches ) ];
				$direction   = $switch_data['switch_direction'];

				if ( $direction === 'upgrade' ) {
					$agreement_total += $order->get_total();
				}
			}
		}

		$has_trial           = WC_Subscriptions_Product::get_trial_length( $product ) !== 0;
		$is_zero_amount      = (float) $order->get_total() === 0.0 || $is_gateway_change;
		$capture_immediately = $is_virtual || $direct_capture || $is_gateway_change || $is_failed_renewal_order;
		$has_synced_product  = WC_Subscriptions_Synchroniser::subscription_contains_synced_product( $subscription );

		// WC_Subscriptions_Order::get_sign_up_fee() may divide by the original
		// order line total, which causes a DivisionByZeroError for subscriptions
		// where nothing is charged at sign-up.
		$sign_up_fee = 0;
		if ( (float) $subscription_item->get_total() !== 0.0 ) {
			$sign_up_fee = WC_Subscriptions_Order::get_sign_up_fee( $order );
		}

		// A synchronized first payment does not need a campaign when nothing is due
		// now. Actual promotions and subscription switches still need a campaign,
		// even when they reduce the initial total to zero.
		$has_campaign      = $has_trial || ( $has_synced_product && ! $is_zero_amount ) || $order->get_total_discount() !== 0.00 || $is_subscription_switch || $sign_up_fee;
		$has_free_campaign = $is_subscription_switch || $sign_up_fee || $has_synced_product || $has_trial;

		// when Prorate First Renewal is set to "Never (charge the full recurring amount at sign-up)" we don't want to have a campaign
		// also not when the order total is the same as the agreement total
		if ( $has_free_campaign && $has_synced_product && $order->get_total() === $agreement_total ) {
			$has_campaign = false;
		}

		$agreement = ( new WC_Vipps_Agreement() )
			->set_external_id( $subscription_id )
			->set_pricing(
				( new WC_Vipps_Agreement_Pricing() )
					->set_type( WC_Vipps_Agreement_Pricing::TYPE_LEGACY )
					->set_currency( $order->get_currency() )
					->set_amount( apply_filters( 'wc_vipps_recurring_agreement_pricing_amount', WC_Vipps_Recurring_Helper::get_vipps_amount( $agreement_total ), $order ) )
			)
			->set_interval(
				( new WC_Vipps_Agreement_Interval() )
					->set_unit( strtoupper( $subscription_period ) )
					->set_count( (int) $subscription_interval )
			)
			->set_product_name( $subscription_item->get_name() )
			->set_merchant_agreement_url( apply_filters( 'wc_vipps_recurring_merchant_agreement_url', $agreement_url ) )
			->set_merchant_redirect_url( apply_filters( 'wc_vipps_recurring_merchant_redirect_url', $redirect_url ) );

		$product_description = WC_Vipps_Recurring_Helper::get_product_description( $product );
		if ( $product_description ) {
			$agreement = $agreement->set_product_description( $product_description );
		}

		// validate phone number and only add it if it's up to Vipps' standard to avoid errors
		if ( WC_Vipps_Recurring_Helper::is_valid_phone_number( $order->get_billing_phone() ) ) {
			$agreement = $agreement->set_phone_number( $order->get_billing_phone() );
		}

		if ( ! $is_zero_amount ) {
			$initial_charge_description = WC_Vipps_Recurring_Helper::get_product_description( $parent_product );
			if ( ! empty( $extra_initial_charge_description ) ) {
				$initial_charge_description .= ' + ' . $extra_initial_charge_description;

				if ( $has_campaign ) {
					$initial_charge_description = $extra_initial_charge_description;
				}
			}

			$vipps_order_id = WC_Vipps_Recurring_Helper::generate_vipps_order_id( $order, $this->order_prefix );

			$agreement = $agreement->set_initial_charge(
				( new WC_Vipps_Agreement_Initial_Charge() )
					->set_amount( apply_filters( 'wc_vipps_recurring_agreement_initial_charge_amount', WC_Vipps_Recurring_Helper::get_vipps_amount( $order->get_total() ), $order ) )
					->set_description( empty( $initial_charge_description ) ? $subscription_item->get_name() : $initial_charge_description )
					->set_transaction_type( $capture_immediately ? WC_Vipps_Agreement_Initial_Charge::TRANSACTION_TYPE_DIRECT_CAPTURE : WC_Vipps_Agreement_Initial_Charge::TRANSACTION_TYPE_RESERVE_CAPTURE )
					->set_order_id( $vipps_order_id )
					->set_external_id( $order_id )
			);

			WC_Vipps_Recurring_Helper::update_meta_data( $order, $capture_immediately ? WC_Vipps_Recurring_Helper::META_ORDER_DIRECT_CAPTURE : WC_Vipps_Recurring_Helper::META_ORDER_RESERVED_CAPTURE, true );
		}

		if ( $has_campaign ) {
			$campaign_price = $has_free_campaign ? 0 : $order->get_total();

			$campaign_type   = WC_Vipps_Agreement_Campaign::TYPE_PRICE_CAMPAIGN;
			$campaign_period = null;

			if ( $has_trial ) {
				if ( ! $is_zero_amount && ! $is_subscription_switch && ! wcs_order_contains_renewal( $order )
				     && ( $sign_up_fee || (float) WC_Subscriptions_Product::get_sign_up_fee( $product ) > 0 ) ) {
					$campaign_price = $order->get_line_total( $subscription_item, true );
				}

				$campaign_type     = WC_Vipps_Agreement_Campaign::TYPE_PERIOD_CAMPAIGN;
				$campaign_end_date = null;
				$campaign_period   = ( new WC_Vipps_Agreement_Campaign_Period() )
					->set_count( WC_Subscriptions_Product::get_trial_length( $product ) )
					->set_unit( strtoupper( WC_Subscriptions_Product::get_trial_period( $product ) ) );
			} else {
				$next_payment = WC_Subscriptions_Product::get_first_renewal_payment_date( $product );
				$end_date     = WC_Subscriptions_Product::get_expiration_date( $product );

				$campaign_end_date = $end_date === 0 ? $next_payment : $end_date;
			}

			$agreement = $agreement->set_campaign(
				( new WC_Vipps_Agreement_Campaign() )
					->set_type( $campaign_type )
					->set_price( WC_Vipps_Recurring_Helper::get_vipps_amount( $campaign_price ) )
					->set_end( $campaign_end_date )
					->set_period( $campaign_period )
			);
		}

		$order->save();

		$agreement = apply_filters( 'wc_vipps_recurring_process_payment_agreement', $agreement, $subscription, $order );
		if ( $order->get_meta( WC_Vipps_Recurring_Helper::META_ORDER_IS_EXPRESS )
		     && ! $order->get_meta( WC_Vipps_Recurring_Helper::META_ORDER_IS_CHECKOUT )
		     && ! $is_gateway_change && ! $is_failed_renewal_order && ! $is_subscription_switch
		     && ! wcs_order_contains_renewal( $order ) ) {
			( new WC_Vipps_Recurring_Profile( $this ) )->prepare_agreement( $order, $agreement );
		}

		if ( $order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_ATTEMPT ) ) {
			// Persist before the request, so a timeout retry has the same body and key.
			$order->update_meta_data( WC_Vipps_Recurring_Express_Checkout::META_BODY, $agreement->to_array( true ) );
			$order->save();
		}

		return $agreement;
	}

	/**
	 * Process a payment when checking out in WooCommerce
	 *
	 * https://docs.woocommerce.com/document/subscriptions/develop/payment-gateway-integration/
	 * "Putting it all Together"
	 *
	 * @param int $order_id
	 *
	 * @throws Exception
	 */
	public function process_payment( $order_id, bool $retry = true, bool $previous_error = false ): array {
		$is_gateway_change = wcs_is_subscription( $order_id );

		$subscription = null;

		$order     = wc_get_order( $order_id );
		$debug_msg = sprintf( '[%s] process_payment (gateway change: %s)', $order_id, $is_gateway_change ? 'Yes' : 'No' ) . "\n";

		$is_failed_renewal_order      = ! $order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_ATTEMPT ) && wcs_cart_contains_failed_renewal_order_payment() !== false;
		$contains_manual_subscription = wcs_order_contains_manual_subscription( $order );

		if ( ! $is_gateway_change
		     && ! $is_failed_renewal_order
		     && ! $contains_manual_subscription
		     && ! wcs_order_contains_subscription( $order )
		     && ! wcs_order_contains_early_renewal( $order ) ) {
			return [
				'result'   => 'fail',
				'redirect' => ''
			];
		}

		// If we have an early renewal order on our hands we should deal with it accordingly
		if ( wcs_order_contains_early_renewal( $order ) ) {
			$renewal_order = $order;

			$subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order );
			$subscription  = $subscriptions[ array_key_first( $subscriptions ) ];

			$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $subscription );
			if ( $agreement_id ) {
				$existing_agreement = $this->api->get_agreement( $agreement_id );

				if ( $existing_agreement->status === WC_Vipps_Agreement::STATUS_ACTIVE ) {
					WC_Subscriptions_Payment_Gateways::trigger_gateway_renewal_payment_hook( $renewal_order );

					// Trigger the subscription payment complete hooks and reset suspension counts and user roles.
					$subscription->payment_complete();

					wcs_update_dates_after_early_renewal( $subscription, $renewal_order );
					wc_add_notice( __( 'Your early renewal order was successful.', 'woocommerce-subscriptions' ) );

					$renewal_order = wc_get_order( $renewal_order->get_id() );

					return [
						'result'   => 'success',
						'redirect' => $renewal_order->get_view_order_url()
					];
				}
			}

			// We need to update the gateway to Vipps/MobilePay after the payment is completed if an agreement is active
			WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_RENEWING_WITH_VIPPS, true );
			$subscription->save();
		}

		try {
			if ( ! $subscription ) {
				$subscription = $order;
			}

			if ( ! $is_gateway_change ) {
				$subscriptions = $this->get_subscriptions_for_order( $order );

				// we can only ever have one subscription as long as 'multiple_subscriptions' is disabled
				$subscription = $subscriptions[ array_key_first( $subscriptions ) ];
			}

			/*
			 * if this order has a PENDING or ACTIVE agreement in Vipps/MobilePay we should not allow checkout anymore
			 * this will prevent duplicate transactions
			 */
			$agreement_id              = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $order );
			$already_swapping_to_vipps = WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_WAITING_FOR_GATEWAY_CHANGE );

			if ( $agreement_id && ( ! $is_gateway_change || $already_swapping_to_vipps ) && ! $is_failed_renewal_order ) {
				if ( ! $already_swapping_to_vipps ) {
					$existing_agreement = $this->get_agreement_from_order( $order );
				} else {
					$new_agreement_id   = WC_Vipps_Recurring_Helper::get_meta( $subscription, '_new_agreement_id' );
					$existing_agreement = $this->api->get_agreement( $new_agreement_id );
				}

				if ( $existing_agreement->status === WC_Vipps_Agreement::STATUS_PENDING ) {
					return [
						'result'   => 'success',
						'redirect' => $existing_agreement->vipps_confirmation_url,
					];
				}

				if ( $existing_agreement->status === WC_Vipps_Agreement::STATUS_ACTIVE ) {
					throw new WC_Vipps_Recurring_Temporary_Exception( sprintf( /* translators: %s: Vipps or MobilePay */ __( 'This subscription is already active in %s. You can leave this page.', 'woo-vipps' ), $this->title ) );
				}
			}

			$items = array_reverse( $order->get_items() );

			/*
			 * WooCommerce Subscriptions should really deal with this themselves, but when other gateways with support for `multiple_subscriptions`
			 * are enabled WooCommerce Subscriptions allows this scenario for our plugin too. This is not ideal so let's deny it here.
			 * There's no good way to make this obvious to a customer in the app, especially if the products have different durations
			 * i.e. one yearly and one monthly
			 */
			$has_more_products = count( $items ) > 1;
			if ( $has_more_products ) {
				$counter = 1;

				foreach ( $items as $item ) {
					if ( ! WC_Subscriptions_Product::is_subscription( $item['product_id'] ) ) {
						continue;
					}

					if ( $counter > 1 ) {
						// translators: %s: brand (Vipps or MobilePay)
						wc_add_notice( sprintf( __( 'Different subscription products can not be purchased at the same time using %s.', 'woo-vipps' ), $this->title ), 'error' );

						return [
							'result'   => 'fail',
							'redirect' => ''
						];
					}

					$counter ++;
				}
			}

			$agreement = $this->create_vipps_agreement_from_order( $order, $subscription, $is_gateway_change, $is_failed_renewal_order );

			$idempotency_key = $this->get_idempotency_key( $order );
			if ( $is_gateway_change ) {
				$idempotency_key = $this->api->generate_idempotency_key();
			}

			$response = $this->api->create_agreement( $agreement, $idempotency_key,
				$order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_ATTEMPT ) ? $order : null );

			$is_subscription_switch = wcs_order_contains_switch( $order );
			$is_zero_amount         = (float) $order->get_total() === 0.0 || $is_gateway_change;

			// mark the old agreement for cancellation to leave no dangling agreements in Vipps
			$should_cancel_old = $is_gateway_change || $is_subscription_switch || $is_failed_renewal_order;
			if ( $should_cancel_old ) {
				if ( $is_gateway_change ) {
					/* translators: %1$s: Vipps or MobilePay, %2$s: agreement ID */
					$message = sprintf( __( 'Request to change gateway to %1$s with agreement ID: %2$s.', 'woo-vipps' ), $this->title, $response['agreementId'] );
					$subscription->add_order_note( $message );
					$debug_msg .= 'Request to change gateway to Vipps' . "\n";
				} elseif ( $is_subscription_switch ) {
					$debug_msg .= 'Request to switch subscription variation' . "\n";
				} else {
					$debug_msg .= 'Request to pay for a failed renewal order' . "\n";
				}

				WC_Vipps_Recurring_Helper::update_meta_data( $subscription, '_old_agreement_id', WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $subscription ) );
				WC_Vipps_Recurring_Helper::update_meta_data( $subscription, '_new_agreement_id', $response['agreementId'] );
				WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_WAITING_FOR_GATEWAY_CHANGE, true );
			}

			if ( ! $is_gateway_change ) {
				if ( ! $should_cancel_old ) {
					WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID, $response['agreementId'] );
				}

				if ( $is_zero_amount ) {
					WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_ORDER_ZERO_AMOUNT, true );
				}

				if ( $contains_manual_subscription ) {
					WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID, $response['agreementId'] );
					$subscription->set_payment_method( $this->id );
					$subscription->save();
				}

				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID, $response['agreementId'] );
				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING, true );

				/* translators: %1$s: agreement ID, %2$s: Vipps or MobilePay */
				$message = sprintf( __( 'Agreement created: %1$s. Customer sent to %2$s for confirmation.', 'woo-vipps' ), $response['agreementId'], $this->title );
				$order->add_order_note( $message );
			}

			$debug_msg .= sprintf( 'Created agreement with agreement ID: %s', $response['agreementId'] ) . "\n";

			if ( isset( $response['chargeId'] ) ) {
				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_ID, $response['chargeId'] );
			}

			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_ORDER_IS_CHECKOUT );

			if ( $order->get_meta( WC_Vipps_Recurring_Profile::META_REQUIRED )
			     && ! $is_gateway_change && ! $is_failed_renewal_order && ! $is_subscription_switch
			     && ! wcs_order_contains_renewal( $order ) ) {
				( new WC_Vipps_Recurring_Profile( $this ) )->bind_agreement( $order, $response['agreementId'] );
			} else {
				WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_ORDER_IS_EXPRESS );
			}

			WC_Vipps_Recurring_Helper::delete_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_ORDER_IS_CHECKOUT );
			WC_Vipps_Recurring_Helper::delete_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_ORDER_IS_EXPRESS );

			// save meta
			$order->save();
			$subscription->save();

			$debug_msg .= sprintf( 'Debug body: %s', json_encode( $agreement->to_array() ) ) . "\n";
			$debug_msg .= sprintf( 'Debug response: %s', json_encode( array_merge( $response, [ 'vippsConfirmationUrl' => 'redacted' ] ) ) );
			WC_Vipps_Recurring_Logger::log( $debug_msg );

			return [
				'result'   => 'success',
				'redirect' => $response['vippsConfirmationUrl'],
			];
		} catch ( WC_Vipps_Recurring_Temporary_Exception $e ) {
			if ( $order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_ATTEMPT ) ) {
				throw $e;
			}

			$error_message = $e->getLocalizedMessage() ?: $e->getMessage();
			wc_add_notice( $error_message, 'error' );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Temporary error in process_payment: %s', $order_id, $e->getMessage() ) );

			return [
				'result'   => 'fail',
				'redirect' => '',
			];
		} catch ( WC_Vipps_Recurring_Exception $e ) {
			if ( $order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_ATTEMPT ) ) {
				throw $e;
			}

			wc_add_notice( $e->getLocalizedMessage(), 'error' );

			$order->update_status( 'failed' );

			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Error in process_payment: %s', $order_id, $e->getMessage() ) );

			return [
				'result'   => 'fail',
				'redirect' => '',
			];
		}
	}

	/**
	 * All payment icons that work with Vipps. Some icons references
	 * WC core icons.
	 *
	 * @return array
	 * @since 4.1.0 Changed to using img with svg (colored) instead of fonts.
	 * @since 4.0.0
	 */
	public function payment_icons(): array {
		return apply_filters(
			'wc_vipps_recurring_payment_icons',
			[
				'vippsmobilepay' => '<img src="' . esc_url( $this->get_brand_image_url( 'mark' ) ) . '" class="vipps-recurring-icon" alt="' . esc_attr( $this->title ) . '" />',
			]
		);
	}

	/**
	 * Get_icon function.
	 *
	 * @return string
	 * @version 4.0.0
	 * @since 1.0.0
	 */
	public function get_icon(): string {
		$icons = $this->payment_icons();

		return apply_filters( 'woocommerce_gateway_icon', $icons['vippsmobilepay'], $this->id );
	}

	/**
	 * @param $key
	 * @param $data
	 *
	 * @return false|string
	 */
	public function generate_page_dropdown_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$defaults  = [
			'title'            => '',
			'class'            => '',
			'type'             => 'page_dropdown',
			'desc_tip'         => false,
			'description'      => '',
			'show_option_none' => ''
		];

		$data = wp_parse_args( $data, $defaults );

		$dropdown_pages = wp_dropdown_pages( [
			'echo'             => 0,
			'show_option_none' => $data['show_option_none'],
			'selected'         => $this->get_option( $key ),
			'id'               => $field_key,
			'name'             => $field_key,
			'class'            => $data['class']
		] );

		ob_start();
		?>
		<tr valign="top">
			<th
				scope="row"
				class="titledesc"
			>
				<label
					for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?><?php echo $this->get_tooltip_html( $data ); // WPCS: XSS ok. ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span>
					</legend>
					<?php echo $dropdown_pages; ?>
					<?php echo $this->get_description_html( $data ); // WPCS: XSS ok. ?>
				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}

	/**
	 * Load settings and normalize the former product placement choice.
	 */
	public function init_settings() {
		parent::init_settings();
		if ( isset( $this->settings['country'] ) && ! $this->is_supported_country( $this->settings['country'] ) ) {
			$this->settings['country'] = '';
		}

		// Split the former no/all/some setting without enabling new placements.
		// WooCommerce persists these normalized values on the next settings save.
		if ( ! isset( $this->settings['express_product_page_button'] ) && isset( $this->settings['express_product_button'] ) ) {
			$products_enabled = in_array( $this->settings['express_product_button'], [ 'all', 'some' ], true );
			$this->settings['express_product_page_button'] = $products_enabled ? 'yes' : 'no';
			if ( ! $products_enabled ) {
				$this->settings['express_product_button'] = 'all';
				$this->settings['express_archive_button'] = 'no';
			} elseif ( ! isset( $this->settings['express_archive_button'] ) ) {
				// Keep the former default instead of the current one.
				$this->settings['express_archive_button'] = 'no';
			}
		}
	}

	public static function country_options(): array {
		return [
			'NO' => __( 'Norway', 'woo-vipps' ),
			'SE' => __( 'Sweden', 'woo-vipps' ),
			'FI' => __( 'Finland', 'woo-vipps' ),
			'DK' => __( 'Denmark', 'woo-vipps' ),
		];
	}

	private function is_supported_country( $country ): bool {
		return in_array( $country, self::COUNTRY_BY_CURRENCY, true );
	}

	private function migrate_country_setting(): void {
		$settings = get_option( $this->get_option_key(), [] );
		if ( ! is_array( $settings ) || $this->is_supported_country( $settings['country'] ?? null ) ) {
			return;
		}
		if ( empty( $settings['brand'] ) && empty( $settings['merchant_serial_number'] ) && empty( $settings['test_merchant_serial_number'] ) ) {
			return;
		}
		$country = self::COUNTRY_BY_CURRENCY[ get_woocommerce_currency() ] ?? null;
		if ( $country !== null ) {
			$settings['country'] = $country;
			update_option( $this->get_option_key(), $settings );
		}
	}

	public function get_country(): string {
		$country = $this->get_option( 'country' );
		return $this->is_supported_country( $country ) ? $country : '';
	}

	public function uses_blue_branding(): bool {
		return $this->is_danish_or_finnish_market( $this->get_country(), $this->brand );
	}

	private function is_danish_or_finnish_market( $country, $brand ): bool {
		return Vipps::$brand_merged
			? in_array( $country, [ 'DK', 'FI' ], true )
			: $brand === WC_Vipps_Recurring_Helper::BRAND_MOBILEPAY;
	}

	public function get_brand_image_url( string $variant ): string {
		if ( Vipps::$brand_merged ) {
			$blue = $this->uses_blue_branding();

			$asset = match ( $variant ) {
				'mark' => $blue ? 'Vipps_Pay_Mark_Small_blue.svg' : 'vipps-mark.svg',
				'mark-icon' => $blue ? 'Vipps_symbol_DK-FI_blue_RGB.svg' : 'vipps-smile-orange.png',
				'logo', 'logo-black' => $blue ? 'Vipps_logo_DK-FI_blue_RGB.svg' : 'vipps-rgb-orange-pos.svg',
				default => null,
			};

			if ( $asset !== null ) {
				return plugins_url( 'img/' . $asset, WC_VIPPS_PAYMENT_MAIN_FILE );
			}
		}

		return plugins_url( 'assets/images/' . $this->brand . '-' . $variant . '.svg', WC_VIPPS_RECURRING_MAIN_FILE );
	}

	private function init_branding(): void {
		$brands = $this->get_form_fields()['brand']['options'] ?? [];
		$brand = Vipps::$brand_merged ? WC_Vipps_Recurring_Helper::BRAND_VIPPS : $this->get_option( 'brand' );

		if ( ! Vipps::$brand_merged && ( ! is_string( $brand ) || ! isset( $brands[ $brand ] ) ) ) {
			$brand = $this->detect_default_brand();
		}

		$this->brand = $brand;
		$this->title = $brands[ $this->brand ] ?? 'Vipps';
		$this->description = str_replace( '{brand}', $this->title, $this->get_option( 'description' ) );

		// translators: %s: brand name, Vipps or MobilePay.
		$this->order_button_text = sprintf( __( 'Pay with %s', 'woo-vipps' ), $this->title );
	}

	private function should_auto_capture_reserved_charge(): bool {
		return $this->auto_capture_mobilepay && $this->is_danish_or_finnish_market( $this->get_country(), $this->brand );
	}

	/**
	 * Initialise Gateway Settings Form Fields
	 */
	public function init_form_fields(): void {
		$this->form_fields = require( __DIR__ . '/admin/vipps-recurring-settings.php' );

		// Set some options and default values
		$base_country = ( new WC_Countries() )->get_base_country();
		$this->form_fields['country']['default'] = $this->is_supported_country( $base_country ) ? $base_country : '';

		if ( Vipps::$brand_merged ) {
			unset( $this->form_fields['brand'] );
		} else {
			$this->form_fields['brand']['default'] = $this->detect_default_brand();
		}

		$this->form_fields['order_prefix']['default'] = WC_Vipps_Recurring::get_instance()->generate_order_prefix();

		// Hide checkout unless it is already enabled.
		// todo: remove the checkout settings in a future release.
		if ( $this->get_option( 'checkout_enabled' ) !== "yes" && ! WC_VIPPS_RECURRING_ALLOW_CHECKOUT_OPTION ) {
			foreach ( array_keys( $this->form_fields ) as $key ) {
				if ( $key === 'title_checkout' || strpos( $key, 'checkout_' ) === 0 ) {
					unset( $this->form_fields[ $key ] );
				}
			}
		}

                // IOK 2026-10-09 since the new settings screen is active, we'll always show the test environment section -
                // it now occurs in the "API keys" section so there's plenty room.
		if (true ||  $this->get_option( 'test_mode' ) === "yes" || WC_VIPPS_RECURRING_TEST_MODE ) {
			$this->form_fields['title_test_api'] = [
				'type'  => 'title',
				'title' => __( 'Test API settings', 'woo-vipps' ),
			];

			$this->form_fields['test_merchant_serial_number'] = $this->form_fields['merchant_serial_number'];
			$this->form_fields['test_client_id']              = $this->form_fields['client_id'];
			$this->form_fields['test_secret_key']             = $this->form_fields['secret_key'];
			$this->form_fields['test_subscription_key']       = $this->form_fields['subscription_key'];
		}
	}

	function validate_text_field( $key, $value ) {
		if ( $key !== 'order_prefix' ) {
			return parent::validate_text_field( $key, $value );
		}

		return preg_replace( '![^a-zA-Z0-9\-]!', '', $value );
	}

	public function validate_country_field( $key, $value ): string {
		if ( $value === null || $value === '' ) {
			return $this->get_country();
		}

		if ( $this->is_supported_country( $value ) ) {
			return $value;
		}

		throw new Exception( __( 'Select a supported country for recurring payments.', 'woo-vipps' ) );
	}

	public function validate_auto_capture_mobilepay_field( $key, $value ): string {
		$post_data = $this->get_post_data();
		$country = $post_data[ $this->get_field_key( 'country' ) ] ?? null;
		$brand = $post_data[ $this->get_field_key( 'brand' ) ] ?? $this->brand;
		if ( ! $this->is_supported_country( $country ) ) {
			$country = $this->get_country();
		}
		return $this->is_danish_or_finnish_market( $country, $brand )
			? $this->validate_checkbox_field( $key, $value )
			: $this->get_option( $key );
	}

	public function detect_default_brand(): string {
		if ( Vipps::$brand_merged ) {
			return WC_Vipps_Recurring_Helper::BRAND_VIPPS;
		}
		$country = $this->get_country();
		if ( $country !== '' ) {
			return strtolower( Vipps::instance()->gateway()->detect_default_payment_method_from_country( $country ) );
		}
		$locale         = get_locale();
		$store_location = wc_get_base_location();
		$store_country  = $store_location['country'] ?? '';
		$currency       = get_woocommerce_currency();

		$default_brand = "mobilepay";

		// If store location, locale, or currency is Norwegian, use Vipps
		if ( $store_country == "NO" || preg_match( "/_NO/", $locale ) || $currency == "NOK" ) {
			$default_brand = "vipps";
		}

		return $default_brand;
	}

	/**
	 * @param $what
	 */
	private function admin_error( $what ): void {
		add_action( 'admin_notices', static function () use ( $what ) {
			echo "<div class='notice notice-error is-dismissible'><p>$what</p></div>";
		} );
	}

	/**
	 * @param $what
	 */
	private function admin_notify( $what, $type = "info" ): void {
		add_action( 'admin_notices', static function () use ( $what, $type ) {
			echo "<div class='notice notice-$type is-dismissible'><p>$what</p></div>";
		} );
	}

	public function process_admin_options(): bool {
		$saved = parent::process_admin_options();
		delete_transient( '_vipps_keyset' ); // Same transient as for the payment api IOK 2024-12-03

		$this->init_form_fields();
		$this->init_branding();
		$this->auto_capture_mobilepay = $this->get_option( 'auto_capture_mobilepay' ) === 'yes';

		if ( $this->get_option( 'enabled' ) === "yes" ) {
			// The settings were just saved, so the MSN may have changed. A fresh token is fetched before we register
			// webhooks, so we never register them with a token for the old keys.
			$this->test_mode              = $this->get_option( 'test_mode' ) === "yes" || WC_VIPPS_RECURRING_TEST_MODE;
			$this->merchant_serial_number = $this->get_option( $this->test_mode ? 'test_merchant_serial_number' : 'merchant_serial_number' );

			try {
				$this->api->get_access_token( true );
				update_option( WC_Vipps_Recurring_Helper::OPTION_CONFIGURED, 1, true );

				$this->admin_notify( sprintf( /* translators: %s: Vipps MobilePay */ __( 'Successfully authenticated with the %s API', 'woo-vipps' ), Vipps::CompanyName() ) );
				if ( ! $this->webhook_initialize() ) {
					$this->admin_error( sprintf( /* translators: %s: Vipps MobilePay */ __( 'Could not register the webhook with the %s API. Payments are still checked periodically, but updates will be slower. Check the log for details, and save the settings again to retry.', 'woo-vipps' ), Vipps::CompanyName() ) );
				}
			} catch ( Exception $e ) {
				update_option( WC_Vipps_Recurring_Helper::OPTION_CONFIGURED, 0, true );

				/* translators: %1$s: Vipps MobilePay, %2$s: the error message */
				$this->admin_error( sprintf( __( 'Could not authenticate with the %1$s API: %2$s', 'woo-vipps' ), Vipps::CompanyName(), $e->getMessage() ) );
			}
		}

		$checkout_enabled = $this->get_option( 'checkout_enabled' ) === "yes";
		$test_mode        = $this->get_option( 'test_mode' ) === "yes" || WC_VIPPS_RECURRING_TEST_MODE;

		// Validate that we have an MSN set, as it is required in Checkout.
		$merchant_serial_number = $test_mode ? $this->get_option( 'test_merchant_serial_number' ) : $this->get_option( 'merchant_serial_number' );
		if ( empty( $merchant_serial_number ) ) {
			$this->admin_notify( __( 'You need to provide a Merchant Serial Number before you can enable Checkout.', 'woo-vipps' ), "error" );

			// Disable checkout if we do not have an MSN value.
			$this->update_option( 'checkout_enabled', 'no' );
			update_option( WC_Vipps_Recurring_Helper::OPTION_CHECKOUT_ENABLED, false, true );

			return $saved;
		}

		update_option( WC_Vipps_Recurring_Helper::OPTION_CHECKOUT_ENABLED, $checkout_enabled, true );

		if ( $checkout_enabled ) {
			WC_Vipps_Recurring::get_instance()->maybe_create_checkout_page();
		}

		return $saved;
	}

	/**
	 * @param $statuses
	 *
	 * @return array
	 */
	public function append_valid_statuses_for_payment_complete( $statuses ): array {
		$statuses = array_merge( $statuses, $this->statuses_to_attempt_capture );

		if ( $this->transition_renewals_to_completed && ! in_array( 'completed', $statuses, true ) ) {
			$statuses[] = 'completed';
		}

		return $statuses;
	}

	/**
	 * @param $payment_meta
	 * @param $subscription
	 *
	 * @return mixed
	 */
	public function add_subscription_payment_meta( $payment_meta, $subscription ) {
		$payment_meta[ $this->id ] = [
			'post_meta' => [
				'_agreement_id' => [
					'value' => WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID ),
					'label' => sprintf( /* translators: %s: Vipps MobilePay */ __( '%s agreement ID', 'woo-vipps' ), Vipps::CompanyName() ),
				]
			],
		];

		return $payment_meta;
	}

	/**
	 * @param $payment_method_id
	 * @param $payment_meta
	 *
	 * @throws Exception
	 */
	public function validate_subscription_payment_meta( $payment_method_id, $payment_meta ): void {
		if ( $this->id !== $payment_method_id ) {
			return;
		}

		$agreement_id = $payment_meta['post_meta']['_agreement_id']['value'];

		try {
			$this->api->get_agreement( $agreement_id );
		} catch ( Exception $e ) {
			throw new \RuntimeException( sprintf( /* translators: %s: Vipps MobilePay */ __( 'This %s agreement ID is invalid.', 'woo-vipps' ), Vipps::CompanyName() ) );
		}
	}

	public function cart_needs_payment( $needs_payment, $cart ) {
		$cart_switch_items = wcs_cart_contains_switches();

		if ( false === $needs_payment && 0 == $cart->total && false !== $cart_switch_items && ! wcs_is_manual_renewal_required() ) {
			foreach ( $cart_switch_items as $cart_switch_details ) {
				$subscription = wcs_get_subscription( $cart_switch_details['subscription_id'] );

				if ( $this->id === $subscription->get_payment_method() ) {
					$needs_payment = true;
					break;
				}
			}
		}

		return $needs_payment;
	}

	/**
	 * @param $subscription
	 */
	public function handle_subscription_switch_completed( $subscription ): void {
		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $subscription );
		if ( $this->id !== $payment_method ) {
			return;
		}

		WC_Vipps_Recurring_Logger::log( sprintf( "[%s] Subscription switch completed", WC_Vipps_Recurring_Helper::get_id( $subscription ) ) );

		WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP, 1 );
		WC_Vipps_Recurring_Helper::delete_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP_DESCRIPTION_PREFIX );
		$subscription->save();

		try {
			$this->maybe_update_subscription_details_in_app( WC_Vipps_Recurring_Helper::get_id( $subscription ) );
		} catch ( Exception $exception ) {
			// do nothing, we don't want to throw an error in the user's face
		}
	}

	/**
	 * @param WC_Subscription $subscription
	 * @param $new_status
	 * @param $old_status
	 */
	public function maybe_handle_subscription_status_transitions( WC_Subscription $subscription, $new_status, $old_status ): void {
		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $subscription );

		/*
		 * note: if we reverse the if statement to reduce nesting I fear we may run into an early stop of code execution issue
		 */
		if ( $this->id === $payment_method ) {
			$order = wc_get_order( WC_Vipps_Recurring_Helper::get_id( $subscription ) );

			if ( $new_status === 'pending-cancel' ) {
				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP, 1 );
				WC_Vipps_Recurring_Helper::update_meta_data(
					$order,
					WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP_DESCRIPTION_PREFIX,
					__( 'Pending cancellation', 'woo-vipps' )
				);

				$order->save();
			}

			if ( $new_status === 'cancelled' ) {
				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP, 1 );
				WC_Vipps_Recurring_Helper::update_meta_data(
					$order,
					WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP_DESCRIPTION_PREFIX,
					__( 'Cancelled', 'woo-vipps' )
				);

				$order->save();
			}

			if ( $new_status === 'on-hold' ) {
				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP, 1 );
				WC_Vipps_Recurring_Helper::update_meta_data(
					$order,
					WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP_DESCRIPTION_PREFIX,
					__( 'On hold', 'woo-vipps' )
				);

				$order->save();
			}

			if ( ( $old_status === 'pending-cancel' || $old_status === 'on-hold' ) && $new_status !== 'cancelled' ) {
				WC_Vipps_Recurring_Helper::update_meta_data( $order, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP, 1 );
				$order->delete_meta_data( WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP_DESCRIPTION_PREFIX );

				$order->save();
			}
		}
	}

	/**
	 * Don't transfer Vipps/MobilePay idempotency key or any other keys unique to a charge or order to resubscribe orders.
	 *
	 * @param mixed $resubscribe_order The order created for the customer to resubscribe to the old expired/cancelled subscription
	 */
	public function delete_resubscribe_meta( $resubscribe_order ): void {
		WC_Vipps_Recurring_Helper::delete_meta_data( $resubscribe_order, WC_Vipps_Recurring_Helper::META_CHARGE_ID );
		WC_Vipps_Recurring_Helper::delete_meta_data( $resubscribe_order, WC_Vipps_Recurring_Helper::META_CHARGE_CAPTURED );

		WC_Vipps_Recurring_Helper::delete_meta_data( $resubscribe_order, WC_Vipps_Recurring_Helper::META_ORDER_INITIAL );
		WC_Vipps_Recurring_Helper::delete_meta_data( $resubscribe_order, WC_Vipps_Recurring_Helper::META_ORDER_IS_EXPRESS );
		WC_Vipps_Recurring_Helper::delete_meta_data( $resubscribe_order, WC_Vipps_Recurring_Helper::META_ORDER_EXPRESS_AUTH_TOKEN );

		$this->delete_renewal_meta( $resubscribe_order );
	}

	/**
	 * Don't transfer Vipps/MobilePay idempotency key or any other keys unique to a charge or order to renewal orders.
	 *
	 * @param mixed $renewal_order The renewal order
	 */
	public function delete_renewal_meta( $renewal_order ) {
		if ( ! $renewal_order instanceof WC_Order ) {
			return $renewal_order;
		}

		// Do not delete the idempotency key if the order has failed previously
		$has_failed_previously = WC_Vipps_Recurring_Helper::get_meta( $renewal_order, '_failed_renewal_order' );
		if ( $has_failed_previously !== "yes" ) {
			WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_ORDER_IDEMPOTENCY_KEY );
			WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_REQUEST );
		}

		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_FAILED );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_FAILED_DESCRIPTION );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_FAILED_REASON );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_LATEST_STATUS );
		// A copied timestamp would keep a new renewal out of the status check's "never checked" queue
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_LAST_CHECKED );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP_DESCRIPTION_PREFIX );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_CHARGE_CAPTURED );

		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_ORDER_INITIAL );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_ORDER_IS_EXPRESS );
		WC_Vipps_Recurring_Helper::delete_meta_data( $renewal_order, WC_Vipps_Recurring_Helper::META_ORDER_EXPRESS_AUTH_TOKEN );

		$renewal_order->save();

		return $renewal_order;
	}

	/**
	 * @param $order_id
	 */
	public function maybe_cancel_due_charge( $order_id ): void {
		$order = wc_get_order( $order_id );

		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $order );
		if ( $this->id !== $payment_method ) {
			return;
		}

		$this->cancel_due_charge( $order );
	}

	/**
	 * A renewal order can be paid with another payment method while its charge is still waiting in Vipps/MobilePay,
	 * for instance while we wait for Vipps/MobilePay to confirm it. Cancel the charge so the customer doesn't pay twice.
	 * Runs on every status change, as not every payment method completes the payment, bank transfers for instance.
	 *
	 * @param $order_id
	 */
	public function maybe_cancel_due_charge_after_other_payment( $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order || WC_Vipps_Recurring_Helper::get_payment_method( $order ) === $this->id ) {
			return;
		}

		if ( ! WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING ) ) {
			return;
		}

		$charge = $this->cancel_due_charge( $order, true );

		if ( $charge && $charge->status === WC_Vipps_Charge::STATUS_CHARGED ) {
			/* translators: %1$s: Vipps or MobilePay, %2$s: charge ID */
			$order->add_order_note( sprintf( __( 'This order was paid with another payment method, but %1$s has already charged it (Charge ID: %2$s). You may need to refund one of the payments.', 'woo-vipps' ), $this->title, $charge->id ) );

			// The merchant knows now, so don't tell them again on the next status change
			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING );
			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );
			$order->save();
		}
	}

	/**
	 * Cancel the order's charge in Vipps/MobilePay while it is still due
	 *
	 * @param WC_Order $order
	 * @param bool $only_own Only touch a charge that was created for this order
	 *
	 * @return WC_Vipps_Charge|null The charge as we found it before cancelling, if there is one
	 */
	private function cancel_due_charge( $order, bool $only_own = false ): ?WC_Vipps_Charge {
		$order_id     = WC_Vipps_Recurring_Helper::get_id( $order );
		$agreement_id = WC_Vipps_Recurring_Helper::get_agreement_id_from_order( $order );
		// The id we asked for is this order's own. The charge id meta can be copied from the subscription, and an
		// unconfirmed charge doesn't have it yet.
		$charge_id = $this->get_requested_charge_id( $order ) ?: WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_ID );

		// The transaction id only refers to our charge while the order is paid with us
		if ( empty( $charge_id ) && WC_Vipps_Recurring_Helper::get_payment_method( $order ) === $this->id ) {
			$charge_id = $order->get_transaction_id();
		}

		if ( empty( $agreement_id ) || empty( $charge_id ) ) {
			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING );
			WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );
			$order->save();

			return null;
		}

		$pending_charge = WC_Vipps_Recurring_Helper::get_meta( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING );

		if ( ! $pending_charge || get_transient( 'maybe_cancel_due_charge_lock' . $order_id ) ) {
			return null;
		}

		set_transient( 'maybe_cancel_due_charge_lock' . $order_id, uniqid( '', true ), 30 );

		try {
			$charge = $this->find_charge( $agreement_id, $charge_id );

			if ( $charge && $only_own && ! $this->charge_belongs_to_order( $order, $charge ) ) {
				// The charge belongs to another order, so this order has nothing waiting in Vipps/MobilePay
				WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING );
				WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );
				$order->save();

				return null;
			}

			if ( ! $charge || in_array( $charge->status, [
					WC_Vipps_Charge::STATUS_DUE,
					WC_Vipps_Charge::STATUS_PENDING
				], true ) ) {
				if ( $charge ) {
					// The order's own key belongs to the charge request, and reusing a key on another request gives a 409
					$this->api->cancel_charge( $agreement_id, $charge_id, $this->api->generate_idempotency_key() );
					$order->add_order_note( sprintf( /* translators: %s: Vipps or MobilePay */ __( 'Cancelled due charge in %s.', 'woo-vipps' ), $this->title ) );
					WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Cancelled DUE charge with ID: %s for agreement with ID: %s', $order_id, $charge_id, $agreement_id ) );
				}

				// There is nothing left in Vipps/MobilePay that can charge this order
				WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_PENDING );
				WC_Vipps_Recurring_Helper::delete_meta_data( $order, WC_Vipps_Recurring_Helper::META_CHARGE_UNCONFIRMED );
				$order->save();
			}

			return $charge;
		} catch ( Exception $e ) {
			$order->add_order_note( sprintf( /* translators: %s: Vipps or MobilePay */ __( 'Could not cancel charge in %s. Please manually check the status of this order if you plan to process a new renewal order!', 'woo-vipps' ), $this->title ) );
			WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Failed cancelling DUE charge with ID: %s for agreement with ID: %s. Error: %s', $order_id, $charge_id, $agreement_id, $e->getMessage() ) );

			return null;
		}
	}

	/**
	 * When renewing early from a different gateway WooCommerce does not update the gateway for you.
	 * If we detect that you've renewed early with Vipps/MobilePay and the gateway is not set to Vipps/MobilePay we will
	 * update the gateway for you.
	 *
	 * @param $order_id
	 *
	 * @return void
	 * @throws WC_Vipps_Recurring_Exception
	 */
	public function after_renew_early_from_another_gateway( $order_id ): void {
		if ( ! wcs_order_contains_early_renewal( $order_id ) ) {
			return;
		}

		$subscriptions = $this->get_subscriptions_for_order( $order_id );

		foreach ( $subscriptions as $subscription ) {
			if ( $subscription->get_payment_method() === $this->id ) {
				continue;
			}

			if ( ! WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_RENEWING_WITH_VIPPS ) ) {
				continue;
			}

			$agreement = $this->get_agreement_from_order( $subscription );
			if ( ! $agreement || $agreement->status !== WC_Vipps_Agreement::STATUS_ACTIVE ) {
				continue;
			}

			$subscription->set_payment_method( $this->id );
			WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_RENEWING_WITH_VIPPS, false );
			$subscription->save();
		}
	}

	/**
	 * Prevent an order from being transitioned to "processing" when the status is already "completed"
	 *
	 * @param $status
	 * @param $order_id
	 * @param $order
	 *
	 * @return string|null
	 */
	public function prevent_backwards_transition_on_completed_order( $status, $order_id, $order ): ?string {
		if ( $status === 'processing'
		     && $order->has_status( 'completed' )
		     && $order->get_payment_method() === $this->id ) {
			return 'completed';
		}

		return $status;
	}

	public function update_agreement_price_in_app( $and_taxes, $subscription ) {
		if ( ! wcs_is_subscription( $subscription ) ) {
			return;
		}

		$payment_method = WC_Vipps_Recurring_Helper::get_payment_method( $subscription );
		if ( $this->id !== $payment_method ) {
			return;
		}

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] Totals were recalculated. Marking subscription for update in the Vipps/MobilePay app.', WC_Vipps_Recurring_Helper::get_id( $subscription ) ) );
		WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_UPDATE_IN_APP, 1 );
		$subscription->save();
	}

	/**
	 * Initialize webhooks if we don't already have one
	 *
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 * @throws WC_Vipps_Recurring_Config_Exception
	 */
	private function webhook_initialize_initial() {
		$msn = $this->merchant_serial_number;

		// We cannot use webhooks without the MSN being set.
		if ( empty( $msn ) ) {
			return;
		}

		$webhooks       = $this->api->get_webhooks( $msn );
		$local_webhooks = $this->webhook_get_local();
		$callback_url   = $this->webhook_callback_url();

		// Delete webhooks that are not for our MSN + hostname combination. This prevents us from conflicting with Pay with WooCommerce for Vipps and MobilePay
		$deletion_tracker = [];

		$webhook_initialized = false;

		foreach ( $webhooks['webhooks'] as $webhook ) {
			if ( ! isset( $local_webhooks[ $msn ][ $webhook['id'] ] ) ) {
				// this webhook is not created by us, so we can continue
				continue;
			}

			// If we have multiple webhooks for our MSN we can delete the other ones. We do not want duplicates.
			if ( $webhook_initialized ) {
				$deletion_tracker[] = $webhook['id'];
			}

			$webhook_initialized = true;
		}

		// Create webhook and save it to WC_Vipps_Recurring_Helper::OPTION_WEBHOOKS
		if ( ! $webhook_initialized ) {
			$response = $this->api->register_webhook( $msn );

			$local_webhooks[ $msn ][ $response['id'] ] = [
				'secret' => $response['secret'],
				'url'    => $callback_url
			];
		}

		// Delete superfluous webhooks
		if ( ! empty( $deletion_tracker ) ) {
			foreach ( $deletion_tracker as $id ) {
				try {
					$this->api->delete_webhook( $msn, $id );
					unset( $local_webhooks[ $msn ][ $id ] );
				} catch ( Exception $e ) {
					WC_Vipps_Recurring_Logger::log( sprintf( 'Failed to delete webhook %s. Error: %s', $id, $e->getMessage() ) );
				}
			}
		}

		update_option( WC_Vipps_Recurring_Helper::OPTION_WEBHOOKS, $local_webhooks );
	}

	/**
	 * Check that our local webhooks point to this site, and that they still exist in Vipps/MobilePay.
	 * If they don't point here we should delete them, otherwise we end up with hitting the limit.
	 * Vipps/MobilePay deletes a webhook whose endpoint has been unresponsive for two weeks, and a webhook can also be
	 * deleted by others, so one that only exists locally must be registered again.
	 *
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 * @throws WC_Vipps_Recurring_Config_Exception
	 */
	public function webhook_ensure_this_site(): bool {
		$msn = $this->merchant_serial_number;

		// We cannot use webhooks without the MSN being set.
		if ( empty( $msn ) ) {
			return false;
		}

		$local_webhooks    = $this->webhook_get_local();
		$callback_url      = $this->webhook_callback_url();
		$callback_url_base = strtok( $callback_url, "?" );

		// Make sure we don't do this more than once every 30 minutes, unless the MSN or the callback url base changes.
		$webhook_transient = "vipps-recurring-webhooks-site";
		$webhook_site      = "$msn|$callback_url_base";
		if ( get_transient( $webhook_transient ) === $webhook_site ) {
			return true;
		}

		set_transient( $webhook_transient, $webhook_site, 1800 );

		if ( empty( $local_webhooks[ $msn ] ) ) {
			return false;
		}

		$remote_webhooks    = $this->api->get_webhooks( $msn );
		$remote_webhook_ids = array_column( $remote_webhooks['webhooks'] ?? [], 'id' );

		$ok = true;
		foreach ( $local_webhooks[ $msn ] as $webhook_id => $webhook ) {
			$webhook_exists   = in_array( $webhook_id, $remote_webhook_ids, true );
			$webhook_base_url = strtok( $webhook['url'], "?" );

			if ( $webhook_exists && $webhook_base_url === $callback_url_base ) {
				continue;
			}

			// It either points somewhere else, or it no longer exists in Vipps/MobilePay
			if ( $webhook_exists ) {
				$this->api->delete_webhook( $msn, $webhook_id );
			}

			unset( $local_webhooks[ $msn ][ $webhook_id ] );

			$ok = false;
		}

		update_option( WC_Vipps_Recurring_Helper::OPTION_WEBHOOKS, $local_webhooks );

		return $ok;
	}

	/**
	 * Delete all webhooks during uninstall for this MSN
	 *
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 * @throws WC_Vipps_Recurring_Config_Exception
	 */
	public function webhook_teardown() {
		$msn = $this->merchant_serial_number;

		if ( empty( $msn ) ) {
			return;
		}

		$local_webhooks = $this->webhook_get_local();

		if ( empty( $local_webhooks[ $msn ] ) ) {
			return;
		}

		$remote_webhooks = $this->api->get_webhooks( $msn );

		// We can have multiple MSNs, hence the nested loop
		foreach ( $local_webhooks as $webhooks ) {
			foreach ( $webhooks as $webhook_id => $webhook ) {
				// Check that this webhookId indeed exists in $remote_webhooks before we attempt to delete it
				$webhook_exists = ! empty( array_filter( $remote_webhooks['webhooks'], function ( $remote_webhook ) use ( $webhook_id ) {
					return $remote_webhook['id'] === $webhook_id;
				} ) );

				if ( ! $webhook_exists ) {
					continue;
				}

				$this->api->delete_webhook( $msn, $webhook_id );
			}
		}

		delete_option( WC_Vipps_Recurring_Helper::OPTION_WEBHOOKS );
	}

	public function webhook_get_local(): array {
		return get_option( WC_Vipps_Recurring_Helper::OPTION_WEBHOOKS, [ $this->merchant_serial_number => [] ] );
	}

	/**
	 * @return bool Whether the webhooks were initialized
	 */
	public function webhook_initialize(): bool {
		try {
			$this->webhook_ensure_this_site();
			$this->webhook_initialize_initial();

			return true;
		} catch ( Exception $e ) {
			WC_Vipps_Recurring_Logger::log( sprintf( 'Failed to initialize webhooks. Error: %s', $e->getMessage() ) );

			return false;
		}
	}

	public function webhook_callback_url(): string {
		$base_url = home_url( '/', 'https' );

		$args   = [ 'callback' => 'webhook' ];
		$action = 'wc_gateway_vipps_recurring';

		if ( ! get_option( 'permalink_structure' ) ) {
			// Without pretty permalinks every wc-api callback shares the bare home URL. The Vipps MobilePay payment gateway
			// compares webhook URLs without their query and deletes the ones it does not know, so ours gets its own path.
			$base_url       = home_url( '/index.php', 'https' );
			$args['wc-api'] = $action;
		} else {
			$base_url = trailingslashit( home_url( "wc-api/$action", 'https' ) );
		}

		return add_query_arg( $args, $base_url );
	}

	private function maybe_get_subscription_from_agreement_webhook( array $webhook_data ): ?WC_Subscription {
		if ( isset( $webhook_data['agreementId'] ) ) {
			$agreement_id = $webhook_data['agreementId'];

			$args = [
				'subscriptions_per_page' => 1,
				'subscription_status'    => [ 'active', 'pending', 'on-hold' ],
			];

			$args = WC_Vipps_Recurring_Helper::add_meta_query_to_args( $args, WC_Vipps_Recurring_Helper::META_AGREEMENT_ID, '=', $agreement_id, $this->use_high_performance_order_storage() );

			$subscriptions = wcs_get_subscriptions( $args );

			if ( ! empty( $subscriptions ) ) {
				return array_pop( $subscriptions );
			}
		}

		// Otherwise we were unable to find the subscription
		return null;
	}

	/**
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 * @throws WC_Vipps_Recurring_Config_Exception
	 */
	public function handle_webhook_callback( array $webhook_data ): void {
		WC_Vipps_Recurring_Logger::log( sprintf( "Handling webhook with data: %s", json_encode( $webhook_data ) ) );

		$event_type = $webhook_data['eventType'];
		if ( in_array( $event_type, [ 'recurring.agreement-activated.v1', 'recurring.agreement-rejected.v1', 'recurring.agreement-expired.v1', 'recurring.agreement-stopped.v1' ], true )
		     && ! empty( $webhook_data['agreementId'] ) ) {
			$args = WC_Vipps_Recurring_Helper::add_meta_query_to_args(
				[ 'limit' => -1, 'payment_method' => $this->id ], WC_Vipps_Recurring_Helper::META_AGREEMENT_ID,
				'=', $webhook_data['agreementId'], $this->use_high_performance_order_storage()
			);
			foreach ( wc_get_orders( $args ) as $profile_order ) {
				if ( WC_Vipps_Recurring_Profile::needs_completion( $profile_order ) ) {
					$this->check_charge_status( $profile_order->get_id() );
				}
			}
		}

		if ( in_array( $event_type, [
			'recurring.charge-reserved.v1',
			'recurring.charge-captured.v1',
			'recurring.charge-canceled.v1',
			'recurring.charge-failed.v1',
		] ) ) {
			$order_id = null;

			$args = [
				'limit'          => 1,
				'payment_method' => $this->id,
				'order_by'       => 'post_date'
			];

			$args = WC_Vipps_Recurring_Helper::add_meta_query_to_args( $args, WC_Vipps_Recurring_Helper::META_CHARGE_ID, '=', $webhook_data['chargeId'], $this->use_high_performance_order_storage() );

			$orders = wc_get_orders( $args );

			$order = array_pop( $orders );

			if ( $order ) {
				$order_id = WC_Vipps_Recurring_Helper::get_id( $order );
			}

			if ( empty( $order_id ) ) {
				return;
			}

			$this->check_charge_status( $order_id );
		}

		// Customers can now cancel their agreements directly from the app.
		if ( $event_type === 'recurring.agreement-stopped.v1' ) {
			// If the initiator of this webhook is ourselves, we must discard it.
			// Otherwise, we risk cancelling payment gateway changes etc.
			if ( $webhook_data['actor'] === 'MERCHANT' ) {
				return;
			}

			$subscription = $this->maybe_get_subscription_from_agreement_webhook( $webhook_data );

			if ( empty( $subscription ) ) {
				return;
			}

			// Webhooks can be delivered more than once, so act on each stopped agreement only once.
			$agreement_id = $webhook_data['agreementId'];
			if ( WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_STOPPED_AGREEMENT_ID ) === $agreement_id ) {
				return;
			}

			WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_STOPPED_AGREEMENT_ID, $agreement_id );

			$action = $this->get_option( 'agreement_stopped_action', WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_MANUAL );
			if ( $action !== WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_CANCEL ) {
				$action = WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_MANUAL;
			}

			/**
			 * Filters what happens to a subscription when the customer stops its agreement in the Vipps or MobilePay app.
			 *
			 * Return 'cancel' to cancel the subscription, 'manual' to require manual renewal payments, or 'none' to leave the
			 * subscription unchanged. With 'none' you are responsible for the subscription: it keeps this payment method,
			 * and automatic renewals will fail because the agreement is stopped. Any other value is treated as 'manual'.
			 *
			 * @param string $action The action chosen in the gateway settings: 'cancel' or 'manual'.
			 * @param WC_Subscription $subscription The subscription the stopped agreement belongs to.
			 * @param array $webhook_data The verified webhook payload.
			 */
			$action = apply_filters( 'wc_vipps_recurring_agreement_stopped_action', $action, $subscription, $webhook_data );

			if ( ! in_array( $action, [
				WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_CANCEL,
				WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_MANUAL,
				WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_NONE,
			], true ) ) {
				$action = WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_MANUAL;
			}

			if ( $action === WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_CANCEL ) {
				/* translators: %s: Vipps or MobilePay */
				$subscription->set_status( 'cancelled', sprintf( __( 'The customer cancelled the subscription in the %s app. The subscription was cancelled.', 'woo-vipps' ), $this->title ) );
				$subscription->save();
			}

			if ( $action === WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_MANUAL ) {
				$subscription->set_requires_manual_renewal( true );
				/* translators: %s: Vipps or MobilePay */
				$subscription->add_order_note( sprintf( __( 'The customer cancelled the subscription in the %s app. The subscription now requires manual renewal payments.', 'woo-vipps' ), $this->title ) );
				$subscription->save();
			}

			if ( $action === WC_Vipps_Recurring_Helper::AGREEMENT_STOPPED_ACTION_NONE ) {
				/* translators: %s: Vipps or MobilePay */
				$subscription->add_order_note( sprintf( __( 'The customer cancelled the subscription in the %s app. The subscription was not changed.', 'woo-vipps' ), $this->title ) );
				$subscription->save();
			}

			/**
			 * Fires after a customer has stopped a subscription's agreement in the Vipps or MobilePay app,
			 * and the chosen action has been applied.
			 *
			 * @param WC_Subscription $subscription The subscription the stopped agreement belongs to.
			 * @param string $action The action that was applied: 'cancel', 'manual' or 'none'.
			 * @param array $webhook_data The verified webhook payload.
			 */
			do_action( 'wc_vipps_recurring_agreement_stopped', $subscription, $action, $webhook_data );
		}
	}

	public function cart_supports_checkout( $cart = null ) {
		if ( ! $cart ) {
			$cart = WC()->cart;
		}

		if ( ! $cart ) {
			return false;
		}

		# Not supported by Vipps MobilePay Checkout
		if ( $cart->cart_contents_total <= 0 ) {
			return false;
		}

		$supports = WC_Vipps_Recurring::get_instance()->gateway_should_be_active()
		            && WC_Subscriptions_Cart::cart_contains_subscription();

		return apply_filters( 'wc_vipps_recurring_cart_supports_checkout', $supports, $cart );
	}

	public function checkout_is_available() {
		if ( ! $this->checkout_enabled
		     || ! $this->is_available()
		     || ! $this->cart_supports_checkout() ) {
			return false;
		}

		$checkout_id = wc_get_page_id( 'vipps_recurring_checkout' );
		if ( ! $checkout_id ) {
			return false;
		}

		if ( ! get_post_status( $checkout_id ) ) {
			delete_option( 'woocommerce_vipps_recurring_checkout_page_id' );

			return false;
		}

		return apply_filters( 'wc_vipps_recurring_checkout_available', $checkout_id, $this );
	}

	// Creating a partial order & subscription
	// Heavily based on the single payments plugins logic. The comments are also copied for readability.
	/**
	 * @throws WC_Data_Exception
	 * @throws Exception
	 */
	public function create_partial_order( $checkout = false ): int {
		$order_id = apply_filters( 'woocommerce_create_order', null );
		if ( $order_id ) {
			return $order_id;
		}

		// This is necessary for some plugins, like YITH Dynamic Pricing, that adds filters to get_price depending on whether is_checkout is true.
		// so basically, since we are impersonating WC_Checkout here, we should define this constant too
		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		// In *some* cases you may need to actually load classes and reload the cart, because some plugins do not load when DOING_AJAX.
		do_action( 'wc_vipps_recurring_express_checkout_before_calculate_totals' );

		WC()->cart->calculate_fees();
		WC()->cart->calculate_shipping();
		WC()->cart->calculate_totals();
		do_action( 'wc_vipps_recurring_before_create_express_checkout_order', WC()->cart );

		$order_id    = absint( WC()->session->get( 'order_awaiting_payment' ) );
		$cart_hash   = WC()->cart->get_cart_hash();
		$order       = $order_id ? wc_get_order( $order_id ) : null;
		$customer_id = absint( apply_filters( 'woocommerce_checkout_customer_id', get_current_user_id() ) );

		if ( $order ) {
			$order_customer_id   = $order->get_customer_id( 'edit' );
			$belongs_to_customer = ( $customer_id && ( ! $order_customer_id || $order_customer_id === $customer_id ) )
			                       || ( ! $customer_id && ! $order_customer_id );

			if ( ! $belongs_to_customer ) {
				$order    = null;
				$order_id = 0;
			}
		}

		/**
		 * If there is an order pending payment, we can resume it here so
		 * long as it has not changed. If the order has changed, i.e.
		 * different items or cost, create a new order. We use a hash to
		 * detect changes which is based on cart items + order total.
		 */
		if ( $order && $order->has_cart_hash( $cart_hash ) && $order->has_status( array( 'pending', 'failed' ) ) ) {
			/**
			 * Indicates that we are resuming checkout for an existing order (which is pending payment, and which
			 * has not changed since it was added to the current shopping session).
			 *
			 * @param int $order_id The ID of the order being resumed.
			 *
			 * @since 3.0.0 or earlier
			 *
			 */
			do_action( 'woocommerce_resume_order', $order_id );

			// Remove all items - we will re-add them later.
			$order->remove_order_items();
		} else {
			$order = new WC_Order();
		}

		// We store this in the order, so we don't have to access the cart when initiating payment. This allows us to restart orders etc.
		$needs_shipping = WC()->cart->needs_shipping();

		$order->set_payment_method( $this );

		try {
			if ( $checkout ) {
				$order->update_meta_data( WC_Vipps_Recurring_Helper::META_ORDER_IS_CHECKOUT, 1 );
				$order->set_payment_method_title( Vipps::$brand_merged ? __( 'Vipps Recurring Checkout', 'woo-vipps' ) : 'Vipps/MobilePay Recurring Checkout' );
			}
			// Express keeps the gateway title from set_payment_method(): it is a shop-side
			// Recurring agreement, not the Vipps MobilePay Express Checkout product.

			// We use 'checkout' as the created_via key as per requests, but allow merchants to use their own.
			$created_via = apply_filters( 'wc_vipps_recurring_express_checkout_created_via', 'checkout', $order, $checkout );

			$order->set_cart_hash( $cart_hash );
			$order->set_created_via( $created_via );

			$order->update_meta_data( WC_Vipps_Recurring_Helper::META_ORDER_IS_EXPRESS, 1 );

			# To help with address fields, scope etc in initiate payment
			$order->update_meta_data( WC_Vipps_Recurring_Helper::META_ORDER_NEEDS_SHIPPING, $needs_shipping );

			$order->set_customer_id( $customer_id );

			if ( ! $checkout ) {
				// Express has no later address step, so taxes must use the customer's location rather than the store base.
				$order->set_address( WC()->customer->get_billing(), 'billing' );
				$order->set_address( WC()->customer->get_shipping(), 'shipping' );
			}

			$order->set_currency( get_woocommerce_currency() );
			$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
			$order->set_customer_ip_address( WC_Geolocation::get_ip_address() );
			$order->set_customer_user_agent( wc_get_user_agent() );
			$order->set_discount_total( WC()->cart->get_discount_total() );
			$order->set_discount_tax( WC()->cart->get_discount_tax() );
			$order->set_cart_tax( WC()->cart->get_cart_contents_tax() + WC()->cart->get_fee_tax() );

			// Use these methods directly - they should be safe.
			WC()->checkout->create_order_line_items( $order, WC()->cart );
			WC()->checkout->create_order_fee_lines( $order, WC()->cart );
			WC()->checkout->create_order_tax_lines( $order, WC()->cart );
			WC()->checkout->create_order_coupon_lines( $order, WC()->cart );

			if ( $needs_shipping ) {
				WC()->checkout->create_order_shipping_lines( $order, WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping->get_packages() );
			}

			do_action( 'wc_vipps_recurring_before_calculate_totals_partial_order', $order );
			$order->calculate_totals();

			// Added to support third-party plugins that wants to do stuff with the order before it is saved.
			do_action( 'woocommerce_checkout_create_order', $order, array() );

			$order_id = $order->save();

			do_action( 'wc_vipps_recurring_express_checkout_order_created', $order_id );

			// Normally done by the WC_Checkout::create_order method, so call it here too.
			do_action( 'woocommerce_checkout_update_order_meta', $order_id, array() );

//			// It isn't possible to remove the javascript or 'after order notice' actions, because these are added as closures
//			// before anything else is run. But we can disable the hook that saves data.
//			if (WC_Gateway_Vipps::instance()->get_option('vippsorderattribution') != 'yes') {
			remove_all_filters( 'woocommerce_order_save_attribution_data' );
//			}

			do_action( 'woocommerce_checkout_order_created', $order );
		} catch ( Exception $exception ) {
			if ( $order instanceof WC_Order ) {
				$order->get_data_store()->release_held_coupons( $order );
				do_action( 'woocommerce_checkout_order_exception', $order );
			}

			// Any errors gets passed upstream
			throw $exception;
		}

		return $order_id;
	}

	/**
	 * @throws Exception
	 */
	public function create_or_get_anonymous_system_customer(): WC_Customer {
		$customer_id = get_option( WC_Vipps_Recurring_Helper::OPTION_ANONYMOUS_SYSTEM_CUSTOMER_ID );

		// Create a user if it does not exist
		if ( ! get_user_by( 'ID', $customer_id ) ) {
			$email = WC_Vipps_Recurring_Helper::FAKE_USER_EMAIL;

			$customer = get_user_by( 'email', $email );
			if ( ! $customer ) {
				$username    = wc_create_new_customer_username( $email );
				$customer_id = wc_create_new_customer( $email, $username, null, [
					'first_name'    => 'Anonymous Vipps MobilePay Customer',
					'user_nicename' => __( 'Anonymous Vipps MobilePay Customer', 'woo-vipps' ),
				] );
			} else {
				$customer_id = $customer->ID;
			}

			update_option( WC_Vipps_Recurring_Helper::OPTION_ANONYMOUS_SYSTEM_CUSTOMER_ID, $customer_id );
		}

		return new WC_Customer( $customer_id );
	}

	public function create_partial_subscription_groups_from_order( WC_Order $order ): array {
		$subscription_groups = [];

		// Group the order items into subscription groups.
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();

			if ( ! WC_Subscriptions_Product::is_subscription( $product ) ) {
				continue;
			}

			$subscription_groups[ wcs_get_subscription_item_grouping_key( $item ) ][] = $item;
		}

		return $subscription_groups;
	}

	/**
	 * Based on WC_REST_Subscriptions_Controller::create_subscriptions_from_order
	 *
	 * @throws Exception
	 */
	public function create_partial_subscriptions_from_order( WC_Order $order ) {
		$order_id = WC_Vipps_Recurring_Helper::get_id( $order );

		if ( ! $order->get_customer_id() ) {
			return false;
		}

		if ( wcs_order_contains_subscription( $order, 'any' ) ) {
			return false;
		}

		$subscriptions       = [];
		$subscription_groups = $this->create_partial_subscription_groups_from_order( $order );

		if ( empty( $subscription_groups ) ) {
			return false;
		}

		foreach ( $subscription_groups as $items ) {
			// Get the first item in the group to use as the base for the subscription.
			$product = $items[0]->get_product();

			$start_date   = wcs_get_datetime_utc_string( $order->get_date_created( 'edit' ) );
			$subscription = wcs_create_subscription( [
				'order_id'         => $order_id,
				'created_via'      => $order->get_created_via( 'edit' ),
				'start_date'       => $start_date,
				'status'           => $order->is_paid() ? 'active' : 'pending',
				'billing_period'   => apply_filters( 'wc_vipps_recurring_checkout_product_billing_period', WC_Subscriptions_Product::get_period( $product ), $product ),
				'billing_interval' => apply_filters( 'wc_vipps_recurring_checkout_product_billing_interval', WC_Subscriptions_Product::get_interval( $product ), $product ),
				'customer_note'    => $order->get_customer_note(),
			] );

			if ( is_wp_error( $subscription ) ) {
				throw new Exception( $subscription->get_error_message() );
			}

			wcs_copy_order_address( $order, $subscription );

			$subscription->update_dates( [
				'trial_end'    => WC_Subscriptions_Product::get_trial_expiration_date( $product, $start_date ),
				'next_payment' => WC_Subscriptions_Product::get_first_renewal_payment_date( $product, $start_date ),
				'end'          => WC_Subscriptions_Product::get_expiration_date( $product, $start_date ),
			] );

			$subscription->set_payment_method( $order->get_payment_method() );

			wcs_copy_order_meta( $order, $subscription, 'subscription' );

			// Add items.
			$subscription_needs_shipping = false;
			foreach ( $items as $item ) {
				// Create order line item.
				$item_id = wc_add_order_item(
					$subscription->get_id(),
					[
						'order_item_name' => $item->get_name(),
						'order_item_type' => $item->get_type(),
					]
				);

				$subscription_item = $subscription->get_item( $item_id );

				wcs_copy_order_item( $item, $subscription_item );

				// Don't include sign-up fees or $0 trial periods when setting the subscriptions item totals.
				wcs_set_recurring_item_total( $subscription_item );

				$subscription_item->save();
				// Raw item insertion does not update the subscription's cached item collection.
				$subscription->add_item( $subscription_item );

				// Check if this subscription will need shipping.
				if ( ! $subscription_needs_shipping ) {
					$product = $item->get_product();

					if ( $product ) {
						$subscription_needs_shipping = $product->needs_shipping() && ! WC_Subscriptions_Product::needs_one_time_shipping( $product );
					}
				}
			}

			// Add coupons.
			foreach ( $order->get_coupons() as $coupon_item ) {
				$coupon = new WC_Coupon( $coupon_item->get_code() );

				try {
					// validate_subscription_coupon_for_order will throw an exception if the coupon cannot be applied to the subscription.
					WC_Subscriptions_Coupon::validate_subscription_coupon_for_order( true, $coupon, $subscription );

					$subscription->apply_coupon( $coupon->get_code() );
				} catch ( Exception $e ) {
					// Do nothing. The coupon will not be applied to the subscription.
				}
			}

			// Add shipping.
			if ( $subscription_needs_shipping ) {
				foreach ( $order->get_shipping_methods() as $shipping_item ) {
					$rate = new WC_Shipping_Rate( $shipping_item->get_method_id(), $shipping_item->get_method_title(), $shipping_item->get_total(), $shipping_item->get_taxes(), $shipping_item->get_instance_id() );

					$item = new WC_Order_Item_Shipping();
					$item->set_order_id( $subscription->get_id() );
					$item->set_shipping_rate( $rate );

					$subscription->add_item( $item );
				}
			}

			// Add fees.
			foreach ( $order->get_fees() as $fee_item ) {
				if ( ! apply_filters( 'wcs_should_copy_fee_item_to_subscription', true, $fee_item, $subscription, $order ) ) {
					continue;
				}

				$item = new WC_Order_Item_Fee();
				$item->set_props(
					array(
						'name'      => $fee_item->get_name(),
						'tax_class' => $fee_item->get_tax_class(),
						'amount'    => $fee_item->get_amount(),
						'total'     => $fee_item->get_total(),
						'total_tax' => $fee_item->get_total_tax(),
						'taxes'     => $fee_item->get_taxes(),
					)
				);

				$subscription->add_item( $item );
			}

			// Remove this action to avoid making an unnecessary API request
			remove_action( 'woocommerce_order_after_calculate_totals', [
				$this,
				'update_agreement_price_in_app'
			] );

			$subscription->calculate_totals();
			$subscription->save();

			$subscriptions[] = wcs_get_subscription( $subscription->get_id() );
		}

		return $subscriptions;
	}

	public function maybe_delete_subscription_later( $subscription_id ) {
		if ( $this->get_option( 'checkout_cleanup_abandoned_orders' ) !== 'yes' ) {
			return;
		}

		if ( ! wp_next_scheduled( 'woocommerce_vipps_recurring_delete_pending_subscription', [ $subscription_id ] ) ) {
			wp_schedule_single_event( time() + 7200, 'woocommerce_vipps_recurring_delete_pending_subscription', [ $subscription_id ] );
		}
	}

	public function maybe_delete_subscription( $subscription_id ): bool {
		if ( is_a( $subscription_id, 'WC_Subscription' ) ) {
			$subscription    = $subscription_id;
			$subscription_id = $subscription->get_id();
		} else {
			$subscription = wcs_get_subscription( $subscription_id );
		}

		if ( ! $subscription ) {
			return false;
		}

		if ( $this->id !== $subscription->get_payment_method() ) {
			return false;
		}

		$parent_order = $subscription->get_parent();
		// Express purchases have a separate opt-in policy with terminal-payment checks.
		if ( $parent_order && $parent_order->get_meta( WC_Vipps_Recurring_Express_Checkout::META_ATTEMPT ) ) {
			return false;
		}
		if ( $parent_order && WC_Vipps_Recurring_Profile::protect_from_cleanup( $parent_order ) ) {
			return false;
		}

		$express     = WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_ORDER_IS_EXPRESS );
		$empty_email = trim( $subscription->get_billing_email() ) === trim( WC_Vipps_Recurring_Helper::FAKE_USER_EMAIL ) || ! $subscription->get_billing_email();

		WC_Vipps_Recurring_Logger::log( sprintf( "[%s] Running maybe_delete_subscription, (is express: %s, empty email: %s)", $subscription_id, $express ? 'Yes' : 'No', $empty_email ? 'Yes' : 'No' ) );

		if ( ! $express ) {
			return false;
		}

		if ( ! $empty_email ) {
			return false;
		}

		if ( $this->get_option( 'checkout_cleanup_abandoned_orders' ) !== 'yes' ) {
			return false;
		}

		WC_Vipps_Recurring_Logger::log( sprintf( "[%s] Subscription marked for deletion because it has no billing details after two hours. Billing email was: %s", WC_Vipps_Recurring_Helper::get_id( $subscription ), $subscription->get_billing_email() ) );
		$subscription->add_order_note( __( 'This subscription has been automatically marked for deletion as it has no billing details after two hours.', 'woo-vipps' ) );

		WC_Vipps_Recurring_Helper::update_meta_data( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_MARKED_FOR_DELETION, 1 );
		$subscription->save();

		return true;
	}

	/**
	 * @throws WC_Vipps_Recurring_Config_Exception
	 * @throws WC_Vipps_Recurring_Exception
	 * @throws WC_Vipps_Recurring_Temporary_Exception
	 */
	public function cancel_subscription( $subscription_id, $agreement_id ): void {
		$subscription = wcs_get_subscription( $subscription_id );

		WC_Vipps_Recurring_Logger::log( sprintf( '[%s] cancel_subscription for agreement: %s', $subscription_id, $agreement_id ) );

		// Prevent temporary cancellations from reaching this code
		if ( ! $subscription ) {
			return;
		}

		$new_status = $subscription->get_status();
		if ( $new_status !== 'cancelled' ) {
			return;
		}

		if ( get_transient( 'cancel_subscription_lock' . $subscription_id ) ) {
			return;
		}

		set_transient( 'cancel_subscription_lock' . $subscription_id, uniqid( '', true ), 30 );

		$agreement = $this->api->get_agreement( $agreement_id );

		if ( $agreement->status === WC_Vipps_Agreement::STATUS_ACTIVE ) {
			$idempotency_key = $this->get_idempotency_key( $subscription );
			$this->api->cancel_agreement( $agreement_id, $idempotency_key );
		}
	}

	// If the subscription is about to be deleted, we do not want to send the cancellation email anymore.
	public function overwrite_send_cancelled_email( $subscription ) {
		// Proxy through to the normal flow if the gateway is not ours.
		if ( $this->id !== $subscription->get_payment_method() ) {
			WC_Subscriptions_Email::send_cancelled_email( $subscription );

			return;
		}

		// Check if we should delete this subscription
		$this->maybe_delete_subscription( $subscription->get_id() );
		$subscription = wcs_get_subscription( $subscription->get_id() );

		$marked_for_deletion = WC_Vipps_Recurring_Helper::get_meta( $subscription, WC_Vipps_Recurring_Helper::META_SUBSCRIPTION_MARKED_FOR_DELETION );
		if ( $marked_for_deletion ) {
			return;
		}

		WC_Subscriptions_Email::send_cancelled_email( $subscription );
	}
}
