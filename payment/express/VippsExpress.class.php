<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/VippsExpressShipping.class.php';

/**
 * Start Express purchases and turn partial orders into Woo orders with customer and delivery details.
 *
 * Vipps needs a reference before the shopper chooses an address. We create a pending
 * order first. Hosted Vipps Checkout shares that builder and the population step.
 * VippsExpressShipping quotes and applies rates. VippsPaymentLifecycle decides
 * when the payment result allows Woo to finish handling the payment.
 *
 * See [Creating a partial order](README.md#creating-a-partial-order) and
 * [Populating a partial order](README.md#populating-a-partial-order).
 * CDX 2026-12-18
 */
final class VippsExpress {

    /**
     * Save the Woo session cookie on the order so a shipping callback can find
     * the cart without the shopper's browser. The cart itself stays in Woo's
     * session storage. Buy Now saves the previous cart separately in save_cart().
     * CDX 2026-12-18
     */
    public static function save_session_in_order($order) {
        // Express and hosted Checkout only. Shipping callbacks arrive without cookies and need the original
        // Woo customer and cart for rates and VAT. The callback worker and periodic failsafe also restore
        // that customer inside the shipping REST request, even for address-only orders. CDX 2026-12-14
        $sessioncookie = array();
        $sessionhandler = WC()->session;
        if ($sessionhandler && is_a($sessionhandler, 'WC_Session_Handler')) {
            // If customer is actually logged in, take note IOK 2019-10-25
            WC()->session->set('express_customer_id',get_current_user_id());
            WC()->session->save_data();
            $sessioncookie=$sessionhandler->get_session_cookie();
        }  else {
            // This actually can't happen. IOK 2020-04-08. Branch added for debugging only.
        }

        if (!empty($sessioncookie)) {
            // Customer id, session expiration, session-expiring and cookie-hash is the contents. IOK 2019-10-21
            $order->update_meta_data('_vipps_sessiondata', json_encode($sessioncookie));
            $order->save();
        }
    }

    // To be added to the 'woocommerce_session_handler' filter IOK 2021-06-21
    public static function getCallbackSessionClass($handler) {
        return VippsCallbackSessionHandler::class;
    }

    // Go back to the basic woocommerce session handler if we have temporarily restored session from an Vipps order 2021-06-21
    // Only to be called by wp-cron, callbacks etc. Will not actually destroy the stored session, just the current session.
    public static function callback_destroy_session($vipps) {
        $vipps->callbackorder = null;
        remove_filter('woocommerce_session_handler', array('Vipps', 'getCallbackSessionClass'));
        if (version_compare(WC_VERSION, '3.6.4', '>=')) {
            // This will replace the old session with this one. IOK 2019-10-22
            WC()->initialize_session();
        } else {
            // Do this manually for 3.6.3 and below
            WC()->session = new WC_Session_Handler();
            WC()->session->init();
        }
    }

    // When we get callbacks from Vipps, we want to restore the Woo session in place for the order.
    // For many plugins this is strictly neccessary because they don't check to see if there is a session
    // or not - and for many others, wrong results are produced without the (correct) session. IOK 2019-10-22
    /**
     * Rebuild the Woo customer and cart for one order in this request.
     * Shipping extensions need them to calculate rates and VAT. Restoring the
     * session does not log in the shopper. Only one restoration per request is
     * reliable, so the callback worker uses a separate REST request for each order.
     * CDX 2026-12-18
     */
    public static function callback_restore_session($vipps, $orderid) {
        $vipps->callbackorder = $orderid;
        require_once __DIR__ . '/VippsCallbackSessionHandler.class.php';
        add_filter('woocommerce_session_handler', array('Vipps', 'getCallbackSessionClass'));
        // Support older versions of Woo by inlining initialize session IOK 2019-12-12
        if (version_compare(WC_VERSION, '3.6.4', '>=')) {
            // This will replace the old session with this one. IOK 2019-10-22
            WC()->initialize_session();
        } else {
            // Do this manually for 3.6.3 and below
            $session_class = "VippsCallbackSessionHandler";
            WC()->session = new $session_class();
            WC()->session->init();
        }

        $customerid= 0;
        if (WC()->session && is_a(WC()->session, 'WC_Session_Handler')) {
            $customerid = WC()->session->get('express_customer_id');
        }
        if ($customerid) {
            WC()->customer = new WC_Customer($customerid); // Reset from session, logged in user
        } else {
            WC()->customer = new WC_Customer(); // Reset from session
        }
        // This is to provide defaults; real address will come from Vipps in this sitation. IOK 2019-10-25
        WC()->customer->set_billing_address_to_base();
        WC()->customer->set_shipping_address_to_base();

        // The normal "restore cart from session" thing runs on wp_loaded, and only there, and cannot
        // be called from outside the WC_Cart object. We cannot easily run this on wp_loaded, and it does
        // do much more than it should for this particular use:
        // We have already created the order, so we only want this cart for the shipping calculations.
        // Therefore, we will just recreate the 'data' bit of the contents and set the cart contents directly
        // from the now restored session. IOK 2020-04-08
        // IOK 2022-06-28 Updated to also call the woocommerce_get_cart_item_from_session filters and to correctly handle
        // coupons.
        $newcart = array();
        if (WC()->session->get('cart', false)) {
            foreach(WC()->session->get('cart',[]) as $key => $values) {
                $product = wc_get_product( $values['variation_id'] ? $values['variation_id'] : $values['product_id'] );
                $session_data = array_merge($values, array( 'data' => $product));
                $newcart[$key] = apply_filters( 'woocommerce_get_cart_item_from_session', $session_data, $values, $key );
            }
        } else {
            $vipps->log(sprintf(__("Could not restore cart from session of order %1\$d", 'woo-vipps'), $orderid));
        }
        if (WC()->cart) {

            // When doing "calculate_totals" on a cart, Woo will now compare "previous shipping methods" with
            // "current shipping methods" and reset the chosen shipping methods even if it is still available.
            // This becomes a problem because Woo only loads the pickup location methods in a few places - mostly checkout -
            // so if we chose a shipping method while these were available, we'd get ourselves reset just by calculating
            // cart totals. Fix this by saving and restoring this value. IOK 2025-11-05
            $all_chosen =  WC()->session->get( 'chosen_shipping_methods' );

            WC()->cart->set_totals( WC()->session->get( 'cart_totals', null ) );
            WC()->cart->set_applied_coupons( WC()->session->get( 'applied_coupons', array() ) );
            WC()->cart->set_coupon_discount_totals( WC()->session->get( 'coupon_discount_totals', array() ) );
            WC()->cart->set_coupon_discount_tax_totals( WC()->session->get( 'coupon_discount_tax_totals', array() ) );
            WC()->cart->set_removed_cart_contents( WC()->session->get( 'removed_cart_contents', array() ) );
            WC()->cart->set_cart_contents($newcart);
            // IOK 2020-07-01 plugins expect this to be called: hopefully they'll not get confused by it happening twice
            do_action( 'woocommerce_cart_loaded_from_session', WC()->cart);
            WC()->cart->calculate_totals(); // And if any of them changed anything, recalculate the totals again!
            // See above: Reset chosen shipping methods to avoid having it be reset by Woo for no good reason.
            if ($all_chosen) {
                WC()->session->set('chosen_shipping_methods', $all_chosen);
            }
        } else {
            // Apparently this happens quite a lot, so don't log it or anything. IOK 2021-06-21
        }
        return WC()->session;
    }

    // For the express checkout mechanism, create a partial order without shipping details by simulating checkout->create_order();
    // IOK 2018-05-25
    /**
     * Create a pending order from the current cart and return its ID.
     * Leave out shipping until the shopper chooses a rate. The caller starts
     * payment or a hosted session only after this method succeeds.
     *
     * Hosted Checkout passes 'ischeckout' through to the created-via filter.
     * A checkout exception can leave a saved order because Woo saves during
     * tax calculation. Propagate the exception so the caller stops before payment.
     * CDX 2026-12-18
     */
    public static function create_partial_order(WC_Gateway_Vipps $gateway, $ischeckout=false) {
        // This is neccessary for some plugins, like Yith Dynamic Pricing, that adds filters to get_price depending on whether or not ischeckout is true.
        // so basically, since we are impersonating WC_Checkout here, we should define this constant too. IOK 2020-07-03
        wc_maybe_define_constant('WOOCOMMERCE_CHECKOUT', true );

         // In *some* cases you may need to actually load classes and reload the cart, because some plugins do not load when DOING_AJAX.
        do_action('woo_vipps_express_checkout_before_calculate_totals');
        WC()->cart->calculate_fees();
        WC()->cart->calculate_totals();
        do_action('woo_vipps_before_create_express_checkout_order', WC()->cart);

        // We store this in the order so we don't have to access the cart when initiating payment. This allows us to restart orders etc.
        $needs_shipping = WC()->cart->needs_shipping();

        // Use the same Woo cart for the hash, totals and order lines. Buy Now has
        // already replaced its contents with the selected product. CDX 2026-12-18
        try {
            $cart_hash = WC()->cart->get_cart_hash();
            $order = new WC_Order();
            $order->set_status('pending');
            $order->set_payment_method($gateway);
            if ($ischeckout) {
                $order->update_meta_data('_vipps_api', 'epayment');
                $order->set_payment_method_title(Vipps::CheckoutName());
            } else {
                $order->set_payment_method_title(Vipps::CompanyName() . ' ' . Vipps::ExpressCheckoutName());
            }
            // We use 'checkout' as the created_via key as per requests, but allow merchants to use their own. IOK 2022-09-15
            $created_via = apply_filters('woo_vipps_express_checkout_created_via', 'checkout', $order, $ischeckout);
            $order->set_created_via($created_via);
            $order->set_cart_hash($cart_hash);

            $order->update_meta_data('_vipps_express_checkout',1);

            # To help with address fields, scope etc in inititate payment
            $order->update_meta_data('_vipps_needs_shipping', $needs_shipping);

            $order->set_customer_id( apply_filters('woocommerce_checkout_customer_id', get_current_user_id() ) );
            $order->set_currency( get_woocommerce_currency() );
            $order->set_prices_include_tax('yes' === get_option('woocommerce_prices_include_tax') );
            $order->set_customer_ip_address( WC_Geolocation::get_ip_address() );
            $order->set_customer_user_agent( wc_get_user_agent() );
            $order->set_discount_total( WC()->cart->get_discount_total());
            $order->set_discount_tax( WC()->cart->get_discount_tax() );
            $order->set_cart_tax( WC()->cart->get_cart_contents_tax() + WC()->cart->get_fee_tax() );

            // Use these methods directly - they should be safe.
            WC()->checkout->create_order_line_items( $order, WC()->cart);
            WC()->checkout->create_order_fee_lines( $order, WC()->cart);
            WC()->checkout->create_order_tax_lines( $order, WC()->cart);
            WC()->checkout->create_order_coupon_lines( $order, WC()->cart);
            do_action('woo_vipps_before_calculate_totals_partial_order', $order);
            // Calculate from the order lines to exclude any shipping and shipping VAT already in the cart. CDX 2026-12-18
            $order->calculate_totals(true);
            // Added to support third-party plugins that wants to do stuff with the order before it is saved. IOK 2020-07-03
            // Woo already saved the order during calculation. The explicit save below persists changes made by this hook. CDX 2026-12-18
            do_action('woocommerce_checkout_create_order', $order, array());
            $orderid = $order->save();

            // Like WC_Checkout::create_order(), stop before payment if a non-empty cart
            // produced no saved product lines. A failed insert can leave the products
            // on the in-memory order, so read the order back. CDX 2026-12-18
            if (WC()->cart->get_cart_contents_count() > 0) {
                $saved_order = $orderid ? wc_get_order($orderid) : false;
                if (!$saved_order || !$saved_order->get_items()) {
                    throw new Exception(__('Order items could not be saved. Please try again.', 'woocommerce'));
                }
            }

            do_action('woo_vipps_express_checkout_order_created', $orderid);

            // Normally done by the WC_Checkout::create_order method, so call it here too. IOK 2018-11-19
            do_action('woocommerce_checkout_update_order_meta', $orderid, array());

            // It isn't possible to remove the javascript or 'after order notice' actions, because these are added as closures
            // before anything else is run. But we can disable the hook that saves data. IOK 2024-01-18
            if (WC_Gateway_Vipps::instance()->get_option('vippsorderattribution') != 'yes') {
                remove_all_filters( 'woocommerce_order_save_attribution_data');
            }

            // And another one. IOK 2021-11-24
            do_action('woocommerce_checkout_order_created', $order );
        } catch ( Exception $e ) {
            if ( $order && $order instanceof WC_Order ) {
                $order->get_data_store()->release_held_coupons( $order );
                do_action('woocommerce_checkout_order_exception', $order );
            }
            // Any errors gets passed upstream IOK 2021-11-24
            throw $e;
        }
        return $orderid;
    }

    /**
     * Apply customer details and any chosen shipping to a partial order.
     * The caller holds the order lock. The local guard also stops a shipping
     * hook from starting the same work again within this request.
     *
     * Check is_order_populated() for the outcome, including address-only orders.
     * The legacy return value is true for an already populated order, false on
     * re-entry and null after a normal first pass.
     * CDX 2026-12-18
     */
    public static function populate_partial_order($gateway, $order, $shipping, $user, $billing=false, $alldata=null, $assigncustomer=true) {
        if (self::is_order_populated($order)) return true;

        // The old early marker also prevented shipping hooks from re-entering this method. CDX 2026-12-14
        static $in_progress = [];
        $id = $order->get_id();
        if (isset($in_progress[$id])) return false;
        $in_progress[$id] = true;
        try {
            return self::apply_order_details($gateway, $order, $shipping, $user, $billing, $alldata, $assigncustomer);
        } finally {
            unset($in_progress[$id]);
        }
    }

    /**
     * Save addresses and shipping before optional customer assignment.
     * An extension can interrupt this sequence after the shipping line is saved.
     * Publish the population marker only after the final hook and save succeed.
     * If assignment reloads the order, refresh the caller's metadata so it can
     * see the marker even though it still holds the original order object.
     * CDX 2026-12-18
     */
    private static function apply_order_details($gateway, $order, $shipping, $user, $billing, $alldata, $assigncustomer) {
        // Callers hold the order lock. Keep the original object for callers if customer assignment reloads it. CDX 2026-12-14
        $original_order = $order;

        // This is for handling a custom consent checkbox for mailing lists etc. IOK 2023-02-09
        if ($alldata && isset($alldata['customConsentProvided'])) {
           $order->update_meta_data('_vipps_custom_consent_provided', intval($alldata['customConsentProvided']));
        }

        $billing = self::apply_addresses($gateway, $order, $shipping, $user, $billing);
        VippsExpressShipping::apply_shipping_line($gateway, $order, $shipping, $alldata);

        // If we have the 'expresscreateuser' thing set to true, we will create or assign the order here, as it is the first-ish place where we can.
        // If possible and safe, user will be logged in before being sent to the thankyou screen.  IOK 2020-10-09
        // Same thing for Checkout, mutatis mutandis. The function below returns false if no customer exists or gets created.
        $customer = false;
        if ($assigncustomer) {
            $customer = Vipps::instance()->express_checkout_get_vipps_customer($order);
        }
        if ($customer) {
            // This would have been used to ensure that we 'enroll' the users the same way as in the Login plugin. Unfortunately, the userId from express checkout isn't
            // the same as the 'sub' we get in Login so that must be a future feature. IOK 2020-10-09
            // IOK 2025-08-13 we do get the 'sub' now, at least for express checkout. For Checkout, we would have to compare the email of the user with the verified email
            // after calling get_userinfo, so we'll leave that be.
            // We *maybe* get the sub - it depends on consent, and *maybe* that a scope has been added in epayment_initate_payment. IOK 2026-08-18
            if (class_exists('VippsWooLogin') && $customer && !is_wp_error($customer) && !get_user_meta($customer->get_id(), '_vipps_phone',true)) {
                update_user_meta($customer->get_id(), '_vipps_phone', $billing['phoneNumber']);
                if (!empty($user['sub'])) {
                    $userid = $customer->get_id();
                    update_user_meta($userid, '_vipps_id', $user['sub']);
                    update_user_meta($userid, '_vipps_just_connected', 1);
                }
            }

            // Ensure we get any changes made to the order, as it will be re-saved later
            $order = wc_get_order($order->get_id());
        }

        do_action('woo_vipps_set_order_shipping_details', $order, $shipping, $user);
        $order->save(); // I'm not sure why this is neccessary - but be sure.

        // Publish completion only after customer assignment, shipping hooks and the final order save. CDX 2026-12-14
        $order->delete_meta_data('_vipps_shipping_line_saved');
        $order->update_meta_data('_vipps_shipping_set', true);
        $order->save_meta_data();
        if ($original_order !== $order) {
            $original_order->read_meta_data(true);
        }

    }

    private static function apply_addresses($gateway, $order, $shipping, $user, $billing) {
        // We get different values from the normal callback and the Checkout callback, so be prepared for several results. IOK 2021-09-02
        // IOK VERIFY this should be normalized now or soon at any rate
        $address = isset($shipping['address']) ? $shipping['address'] : $shipping;

        // Sometimes we get an empty shipping address! In this case, fill the details with the billing address.
        // This only happens with ecommerce though, so we need to check before canonicalizing. IOK 2022-03-21
        // billing is only present in Checkout, which uses phoneNumber, streetAddress, postalCode etc.
        $shipping_empty = true;
        if ($billing && array_key_exists('streetAddress', $address)) {
            $keys = ['firstName', 'lastName', 'email', 'phoneNumber', 'streetAddress', 'postalCode', 'city', 'country'];
            foreach ($keys as $key) {
                if (isset($address[$key]) && $address[$key]) {
                    $shipping_empty = false; break;
                }
            }
            if ($shipping_empty) {
                foreach ($keys as $key) $address[$key] = $billing[$key];
            }
        }

        if (!$billing) $billing = $address;
        $address = $gateway->canonicalize_vipps_address($address, $user);
        $billing = $gateway->canonicalize_vipps_address($billing, $user);

        # Billing.
        $order->set_billing_email($billing['email']);
        $order->set_billing_phone($billing['mobileNumber']);
        $order->set_billing_first_name($billing['firstName']);
        $order->set_billing_last_name($billing['lastName']);
        $order->set_billing_address_1($billing['addressLine1']);
        if ($billing['addressLine2'] ?? false) $order->set_billing_address_2($billing['addressLine2']);
        $order->set_billing_city($billing['city'] ?? "");
        $order->set_billing_postcode($billing['postCode'] ?? "");
        $order->set_billing_country($billing['country'] ?? "");

        # Shipping.
        $order->set_shipping_first_name($address['firstName']);
        $order->set_shipping_last_name($address['lastName']);
        if (version_compare(WC_VERSION, '5.6.0', '>=')) {
            $order->set_shipping_phone($address['mobileNumber']);
        }
        $order->set_shipping_address_1($address['addressLine1']);
        if ($address['addressLine2'] ?? "") $order->set_shipping_address_2($address['addressLine2']);
        $order->set_shipping_city($address['city']);
        $order->set_shipping_postcode($address['postCode']);
        $order->set_shipping_country($address['country']);

        $order->save();

        // Keep the current Woo customer in sync for extensions. Applying a quoted rate uses its stored tax and needs no original session. CDX 2026-12-15
        if (WC()->customer) {
            WC()->customer->set_billing_email($billing['email']);
            WC()->customer->set_email($billing['email']);

            $country = $billing['country'] ?? ($address['country'] ?? "");
            WC()->customer->set_billing_location($country,'',$billing['postalCode'],$billing['region']);
            WC()->customer->set_shipping_location($address['country'],'',$address['postalCode'],$address['region']);
        }

        return $billing;
    }

    // Checkout v3 does *not* provide userDetails. Checkout v2 and epayment *does*. But Checkout additionally allows
    // for anonymous purchases, in which case there is *no* user details. In this case we provide an anonymous user so we can actually create an order.
    // To handle this, we provide this utility that ensures we have userDetails no matter the input. For this we use the anonymous filters and "billingDetails" if present
    // if not, we use shippingDetails. IOK 2023-01-10
    // Also, epayment uses mobileNumber and checkout uses phoneNumber, so normalize.
    /**
     * Return payment data with a userDetails array for normalizeShippingDetails().
     * A cancellation lookup may supply just an email. Empty fields in the result
     * are placeholders and do not establish that we have a full customer address.
     * CDX 2026-12-18
     */
    public static function ensure_userDetails($vippsdata, $order) {
        $userDetails = [];

        // If we have userDetails, use it (ecom API with user data requested - Express Checkout
        if (isset($vippsdata['userDetails'])) {
            $userDetails = $vippsdata['userDetails'];
            // This is the verified user information from the app - this is always the customer for Express Checkout, but not for Checkout IOK 2025-08-12
            // Also, it may not always be available - it depends on consent and whether scope was added (probably) in epayment_initate_payment. IOK 2026-08-18
            // Polls use profile.sub. Express webhooks put the same subject at the top level. CDX 2026-12-18
            $userDetails['sub'] = $vippsdata['profile']['sub'] ?? '';
            if (!isset($vippsdata['profile']['sub']) && isset($vippsdata['sub']) && !$order->get_meta('_vipps_checkout')) {
                $userDetails['sub'] = $vippsdata['sub'];
            }

        } else if (isset($vippsdata['billingDetails'])) {
            // Otherwise this is now Checkout, and we want to get it from billingDetails preferrably
            $addr = $vippsdata['billingDetails'];
            $phone = $addr['phoneNumber'];
            $userDetails = array(
                    'firstName' => $addr['firstName'],
                    'lastName' => $addr['lastName'],
                    'email' => $addr['email'],
                    'phoneNumber' => $phone,
                    // This is the verified user information from the app - this is always the customer for Express Checkout, but not for Checkout IOK 2025-08-12
                    'sub' => ""
                    );

        // Or use shippingDetails - this is still Checkout
        } else if (isset($vippsdata['shippingDetails'])) {
            $addr = $vippsdata['shippingDetails'];
            $phone = $addr['phoneNumber'];
            $userDetails = array(
                    'firstName' => $addr['firstName'],
                    'lastName' => $addr['lastName'],
                    'email' => $addr['email'],
                    'phoneNumber' => $phone,
                    // This is the verified user information from the app - this is always the customer for Express Checkout, but not for Checkout IOK 2025-08-12
                    'sub' => ""
                    );

        // And it is possible to not require user details in Checkout at all (or if not using express)
        } else {
            $userDetails = array(
                    'firstName' => apply_filters('woo_vipps_anon_customer_first_name', __('Anonymous customer', 'woo-vipps'), $order),
                    'lastName' => apply_filters('woo_vipps_anon_customer_last_name', "", $order),
                    'email' => apply_filters('woo_vipps_anon_customer_email', '', $order),
                    'phoneNumber' => apply_filters('woo_vipps_anon_customer_phone_number', '', $order),
                    'sub' => ""
                    );
        }

        // An ePayment lookup during Checkout cancellation can return only an email address. CDX 2026-12-15
        $userDetails['firstName'] = $userDetails['firstName'] ?? '';
        $userDetails['lastName'] = $userDetails['lastName'] ?? '';
        $userDetails['email'] = $userDetails['email'] ?? '';
        $phone = $userDetails['phoneNumber'] ?? ($userDetails['mobileNumber'] ?? "");
        $userDetails['phoneNumber'] = $phone;
        $userDetails['mobileNumber'] = $phone;

        // No longer used, but try to provide it for backwards compatibility
        $userDetails['userId'] = $userDetails['phoneNumber'];
        // This is possible to get iff we have the 'sub', unfortunately it is not passed directly in several of the apis. IOK 2025-08-12
        $userDetails['email_verified'] = ($userDetails['email_verified'] ?? false);

        $vippsdata['userDetails'] = $userDetails;

        return $vippsdata;
    }

    // IOK 2025-08-12 Normalize the shippingDetails field for backwards compatibility, since this is different from old express, new express and checkout.
    /**
     * Return payment data with a consistent shippingDetails structure for
     * Express and hosted Checkout. Run ensure_userDetails() first. An address
     * can be present even when the shopper selected no shipping method.
     * CDX 2026-12-18
     */
    public static function normalizeShippingDetails($result, $order) {

        // We may actually get no shipping details eg. for Checkout when not asking for addresses etc.
        if (!isset($result['shippingDetails'])) {
            $result['shippingDetails']  = ['address' => [] ];
        }
        $details = $result['shippingDetails'];

        $user = $result['userDetails']; // Normalized earlier
        $address = $details['address'] ?? [];

        // With the address scope, ePayment can return saved addresses even for a virtual product.
        // Use the first only when no delivery address was supplied. CDX 2026-12-18
        if (empty($address) && isset($result['userDetails']) && isset($result['userDetails']['addresses']) && !empty($result['userDetails']['addresses'])) {
           $address = $result['userDetails']['addresses'][0];
        }

        // Checkout has address info inside shippingDetails, whereas Express Checkout now has it in an address field IOK 2025-08-12
        if (empty($address)) {
            $address['firstName']  = $details['firstName'] ?? "";
            $address['lastName']  = $details['lastName'] ?? "";
            $address['email']  = $details['email'] ??  "";
            $address['mobileNumber'] = $details['phoneNumber'] ?? "";
            $address['addressLine1'] = $details['streetAddress'] ?? "";
            $address['addressLine2'] =  "";
            $address['city'] = $details['city'] ?? "";
            $address['postCode'] =  $details['postalCode'] ?? "";
            $address['country'] = $details['country'] ?? "";
        }

        // Need at least a country for VAT so add our own.
        if (!$address['country']) {
            $countries=new WC_Countries();
            $address['country'] = $countries->get_base_country();
        }

        // Normalize from user details when neccessary (mostly for new express)
        $address['firstName'] =  ($address['firstName'] ?? "") ?: $user['firstName'];
        $address['lastName'] =  ($address['lastName'] ?? "")  ?: $user['lastName'];
        $address['email'] =  ($address['email'] ?? "") ?: $user['email'];
        $address['mobileNumber'] =  ($address['mobileNumber'] ?? "") ?: $user['mobileNumber'];

        // phoneNumber is checkout, mobileNumber is epayment
        $address['phoneNumber'] = $address['mobileNumber'];
        // addressline1 and 2 are epayment, streetAddress is checkout
        $address['streetAddress'] =  $address['addressLine1'];
        // postCode is epayment, postalCode is checkout
        $address['postalCode'] =  $address['postCode'];


        // Ensure we have 'address' as in Express/epayment
        $details['address'] = $address;

        // Name change from Checkout/Express to new Express from MethodId to OptionId IOK 2025-08-12
        $details['shippingMethodId'] = $details['shippingMethodId'] ?? ($details['shippingOptionId'] ?? "");
        $details['shippingOptionId'] = $details['shippingMethodId'];

        $result['shippingDetails'] = $details;
        return $result;
    }

    // The various Vipps APIs return address info with various keys and formats, so we need to translate all of them
    // to a canonical format.
    public static function canonicalize_vipps_address($gateway, $address, $user) {
        // eCom has user info only in the user struct
        $firstname = $user['firstName'];
        $lastname = $user['lastName'];
        $email = $user['email'];

        // Get the passed phone number from checkout or express, which could be in any number of slots IOK 2025-
        $phone = isset($user['mobileNumber']) ? $user['mobileNumber'] : "";
        if (isset($user['phoneNumber'])) $phone = $user['phoneNumber'];
        if (!$phone && ($address['phoneNumber'] ?? "")) $phone = $address['phoneNumber'];
        if (!$phone && ($address['mobileNumber'] ?? "")) $phone = $address['mobileNumber'];

        // Phone number transformations - the format Vipps Mobilepay uses is often not what merchants expect or need
        // NOTE: as of writing this, the checkout+expresscheckout expected format is '{countrycode}{phonenr}', so we assume this. LP 2025-12-29
        $phone_transformation = $gateway->get_option('checkout_phone_transformation');
        switch($phone_transformation) {
            case 'ensure_plus':
                $phone = "+$phone";
                break;
            case 'strip_country_code':
                // We only support norway,denmark,swedish,finnish country codes as of now. LP 2025-12-29
                // We can't do these replaces in sequence, because e.g. +47 46 12 34 56 would become 0 12 34 56 instead of the correct 46 12 34 56. LP 2026-02-19
                if (preg_match('!^(45|47)!', $phone)) { // NO, DK
                    $phone = preg_replace('!^(45|47)!', '', $phone);
                } else if (preg_match('!^(46|358)!', $phone)) { // SE, FI: leading zero for area codes is not used with country code, so add it back here. LP 2026-02-09
                    $phone = preg_replace('!^(46|358)!', '0', $phone);
                }
                break;
        }
        $phone = apply_filters('woo_vipps_canonicalize_checkout_phone', $phone, $address, $user);
        $address['phoneNumber'] = $phone; // checkout
        $address['mobileNumber'] = $phone; // epayment

        if (!isset($address['firstName']) or !$address['firstName']) {
            $address['firstName'] = $firstname;
        }
        if (!isset($address['lastName']) or !$address['lastName']) {
            $address['lastName'] = $lastname;
        }
        if (!isset($address['email']) or !$address['email']) {
            $address['email'] = $email;
        }

        // epayment
        $addressline1 = isset($address['addressLine1']) ? $address['addressLine1'] : "";
        $addressline2 = isset($address['addressLine2']) ? $address['addressLine2'] : "";
        // checkout
        if (isset($address['streetAddress'])) {
            $addressline1 = $address['streetAddress'];
        }
        if (isset($address['street_address'])) { // From the userinfo api
            $addressline1 = $address['street_address'];
        }
        if ($addressline1 == $addressline2) $addressline2 = '';
        $address['addressLine1'] = $addressline1; // epayment
        $address['addressLine2'] = $addressline2;
        $address['streetAddress'] = $addressline1; // Checkout

        $city = "";
        if (isset($address['city'])) { // checkout and epayment
            $city = $address['city'];
        } elseif (isset($address['region'])) { // ecom
            $city = $address['region'];
        }
        $address['city'] = $city;
        $address['region'] = $city;

        $postcode= "";
         if (isset($address['postCode'])) {
            $postcode= $address['postCode']; // epayment
        } elseif (isset($address['postalCode'])){
            $postcode= $address['postalCode']; // checkout
        } elseif (isset($address['postal_code'])) {
            $postcode= $address['postal_code']; // userinfo
        }
        $address['postCode'] = $postcode; // epayment
        $address['zipCode'] = $postcode; // ecom
        $address['postalCode'] = $postcode; // checkout

        // Allow users to modify the address to e.g. handle phone numbers differently IOK 2025-01-20
        // note: added separate filter for phone number 'woo_vipps_canonicalize_checkout_phone' because of the different uses, keys etc. LP 2025-12-29
        return apply_filters('woo_vipps_canonicalize_checkout_address', $address, $user);
    }

    // The return poll can create a customer and reload the order before login.
    // Remember the pair only for this request. A later visit must not grant login. CDX 2026-12-18
    private static $new_hosted_customers = [];

    /**
     * Find or create a Woo customer when the relevant checkout setting permits it.
     * Prefer the signed-in shopper, then the order customer, then the billing email.
     * An email match can assign a hosted order but cannot authorize login.
     * CDX 2026-12-18
     */
    public static function express_checkout_get_vipps_customer($vipps, $order) {
        if (!$order || ! Vipps::is_vipps_order($order))  return null;
        // specific code for this by netthandelsgruppen if the below function exists
        if (function_exists('create_assign_user_on_vipps_callback')) return null;

        // Both Checkout and Express Checkout have the below value set to true
        if (!$order->get_meta('_vipps_express_checkout')) return;

        // Creating/logging in users are handled separately for Checkout and Express Checkout, so check the correct setting
        // IOK 2023-07-27
        $ischeckout = $order->get_meta('_vipps_checkout');
        if ($ischeckout) {
            if ($vipps->gateway()->get_option('checkoutcreateuser') != 'yes') return null;
        } else {
            if ($vipps->gateway()->get_option('expresscreateuser') != 'yes') return null;
        }

        if (is_user_logged_in()) return new WC_Customer(get_current_user_id());
        if ($order->get_user_id()) return new WC_Customer($order->get_user_id());

        $email = $order->get_billing_email();

        // Existing customer, so update the order (and possibly the site if multisite) and return the customer. IOK 2020-10-09
        if (email_exists($email)) {
            $user = get_user_by( 'email', $email);
            if (!$user) return null;
            $customerid = $user->ID;
            $order->set_customer_id( $user->ID );
            $order->save();

            if (is_multisite() && ! is_user_member_of_blog($customerid, get_current_blog_id())) {
                add_user_to_blog( get_current_blog_id(), $customerid, 'customer' );
            }
            $customer = new WC_Customer($customerid);
            return $customer;
        }

        // Previously this got the user data from Vipps here as a third argument; this is no longer available after refactoring.
        $user = [];
        $maybecreateuser = apply_filters('woo_vipps_create_user_on_express_checkout', true, $order, $user);
        if (! $maybecreateuser) return;

        // No customer yet. As we want to create users like this (set in the settings) let's do so.
        // Username will be created from email, but the settings may stop generating passwords, so we force that to be generated. IOK 2020-10-09
        $firstname = $order->get_billing_first_name();
        $lastname =  $order->get_billing_last_name();
        $name = $firstname;
        $userdata = array('user_nicename'=>$name, 'display_name'=>"$firstname $lastname", 'nickname'=>$firstname, 'first_name'=>$firstname, 'last_name'=>$lastname);

        // Add filter to allow other ways of creating usernames.
        $newusername = apply_filters('woo_vipps_express_checkout_new_username', '', $email, $userdata, $order);

        $customerid = wc_create_new_customer($email, $newusername,  wp_generate_password(), $userdata);
        if ($customerid && !is_wp_error($customerid)) {
            $order->set_customer_id( $customerid );
            $order->save();

            // Ensure the standard WP user fields are set too IOK 2020-11-03
            wp_update_user(array('ID' => $customerid, 'first_name' => $firstname, 'last_name' => $lastname, 'display_name' => "$firstname $lastname", 'nickname' => $firstname));

            update_user_meta( $customerid, 'billing_address_1', $order->get_billing_address_1() );
            update_user_meta( $customerid, 'billing_address_2', $order->get_billing_address_2() );
            update_user_meta( $customerid, 'billing_city', $order->get_billing_city() );
            update_user_meta( $customerid, 'billing_company', $order->get_billing_company() );
            update_user_meta( $customerid, 'billing_country', $order->get_billing_country() );
            update_user_meta( $customerid, 'billing_email', $order->get_billing_email() );
            update_user_meta( $customerid, 'billing_first_name', $order->get_billing_first_name() );
            update_user_meta( $customerid, 'billing_last_name', $order->get_billing_last_name() );
            update_user_meta( $customerid, 'billing_phone', $order->get_billing_phone() );
            update_user_meta( $customerid, 'billing_postcode', $order->get_billing_postcode() );
            update_user_meta( $customerid, 'billing_state', $order->get_billing_state() );
            update_user_meta( $customerid, 'shipping_address_1', $order->get_shipping_address_1() );
            update_user_meta( $customerid, 'shipping_address_2', $order->get_shipping_address_2() );
            update_user_meta( $customerid, 'shipping_city', $order->get_shipping_city() );
            update_user_meta( $customerid, 'shipping_company', $order->get_shipping_company() );
            update_user_meta( $customerid, 'shipping_country', $order->get_shipping_country() );
            update_user_meta( $customerid, 'shipping_first_name', $order->get_shipping_first_name() );
            update_user_meta( $customerid, 'shipping_last_name', $order->get_shipping_last_name() );
            update_user_meta( $customerid, 'shipping_method', $order->get_shipping_method() );
            update_user_meta( $customerid, 'shipping_postcode', $order->get_shipping_postcode() );
            update_user_meta( $customerid, 'shipping_state', $order->get_shipping_state() );

            // Integration with All-in-one WP security - these accounts are created by validated accounts in the app.
            update_user_meta( $customerid,'aiowps_account_status', 'approved');

            $customer = new WC_Customer($customerid);
            if ($ischeckout) {
                self::$new_hosted_customers[$order->get_id()] = (int) $customerid;
            }
            do_action('woo_vipps_express_checkout_new_customer', $customer, $order->get_id());

            return $customer;
        }
        if (is_wp_error($customerid)) {
            $vipps->log(sprintf(__("Error creating customer in %s: ", 'woo-vipps'), Vipps::ExpressCheckoutName()) . $customerid->get_error_message());
        } else {
            $vipps->log(sprintf(__("Unknown error customer in %s.", 'woo-vipps'), Vipps::ExpressCheckoutName()));
        }
        return null;
    }

    // A populated partial order keeps this marker across payment attempts, even after a retry
    // clears the Express flag. Ordinary checkout orders never need this step. CDX 2026-12-15
    public static function is_order_populated($order) {
        return (bool) $order->get_meta('_vipps_shipping_set');
    }

    /**
     * Start Express for the shopper's current cart. Check availability and
     * stock before asking for confirmation. A confirmation response lets the
     * browser resubmit the request without having created an order yet.
     * CDX 2026-12-18
     */
    public static function start_cart_checkout($vipps, $request) {
        $args = $request->get_json_params();
        if (!$args) {
            return new WP_Error('no_data', sprintf(__('No data passed to %s', 'woo-vipps'), Vipps::ExpressCheckoutName()), ['status' => 400]);
        }

        // Pricing extensions may need their frontend filters before Woo restores cart items. CDX 2026-12-15
        do_action('woo_vipps_before_start_cart_express_checkout', $request);

        // Since this is the REST api, we need to load the cart manually here. IOK 2026-08-27
        if ( is_null( WC()->cart ) ) {
            WC()->frontend_includes();
            if ( ! WC()->session instanceof WC_Session ) {
                WC()->session = new WC_Session_Handler();
                WC()->session->init();
            }
            if (is_null( WC()->customer)) {
                WC()->customer = new WC_Customer( get_current_user_id(), true );
            }
            WC()->cart = new WC_Cart();
            WC()->cart->get_cart_from_session();
        }

        $gw = $vipps->gateway();
        if (!$gw->express_checkout_available() || !$gw->cart_supports_express_checkout()) {
            $result = array('ok'=>0, 'msg'=>sprintf(__('%1$s is not available for this order','woo-vipps'), Vipps::ExpressCheckoutName()), 'url'=>false);
            return $result;
        }
        // Validate cart going forward using same logic as WC_Cart->check_cart() but not adding notices.
        $toolate = false;
        $msg = "";
        $valid  = WC()->cart->check_cart_item_validity();
        if ( is_wp_error( $valid) ) {
            $toolate = true;
            $msg = "<br>" .  $valid->get_error_message();
        }
        $stock = WC()->cart->check_cart_item_stock();
        if ( is_wp_error( $stock) ) {
            $toolate = true;
            $msg = "<br>" .  $stock->get_error_message();
        }

        if ($toolate) {
            $result = array('ok'=>0, 'msg'=>sprintf(__('Some of the products in your cart are no longer available in the quantities you have ordered. Please <a href="%1$s">edit your order</a> before continuing the checkout','woo-vipps'), wc_get_cart_url()) . $msg, 'url'=>false);
            return $result;
        }

        // Then the cookies. Cache proxies may have stripped tracking cookies from the header.
        // We'll re-add them from the POST, but possibly filtered by an allowlist.
        if (isset($args['cookies'])) {
            $args['cookies'] = self::restore_express_request_cookies($args['cookies']);
        }
        // There might be extra values here now, which would typically have been posted as POST arguments, in a form.
        // User-defined stuff and so on. We'll initiate the POST value with these to simulate this for backwards compatibility.
        $others =$args['post'] ?? [];
        foreach($args['post'] as $key=>$value) {
            $_POST[$key] = $value;
        }

        // Try to avoid re-purchasing the same order repeatedly. IOK 2026-09-02
        $current_hash = $vipps->create_order_hash();
        $confirmation = (bool) intval(($others['confirmed'] ?? 0));
        if (!$confirmation) {
            $result = $vipps->express_order_needs_confirmation($args, null,  $current_hash);
            if (!empty($result)) {
                return $result;
            }
        }

        $result = self::create_and_process_express_order($vipps);
        if ($result['ok'] == 1) {
            $orderid = $result['orderid'];
            WC()->session->set('woo_vipps_last_express', "$current_hash:$orderid:" . time());
            WC()->session->save_data();
        }
        return $result;

    }

    /**
     * Handle a Buy Now request for a single product or variation.
     * Ask for confirmation before replacing the cart. On a successful start,
     * keep the previous cart in the Woo session for the shopper's return.
     * CDX 2026-12-18
     */
    public static function start_single_product_checkout($vipps, $request) {
        $args = $request->get_json_params();
        if (!$args) {
            return new WP_Error('no_data', sprintf(__('No data passed to %s', 'woo-vipps'), Vipps::ExpressCheckoutName()), ['status' => 400]);
        }

        do_action('woo_vipps_before_start_single_product_express_checkout', $request);

        $result = ['ok' => 0, 'msg'=>'', 'orderid'=>0, 'url'=>''];

        // We receive the varid, prodid, sku and quantity directly. One of these. The sku is the dominant one. IOK 2026-08-27
        $varid = intval($args['variation_id'] ?? 0);
        $prodid = intval($args['product_id'] ?? 0);
        $sku = sanitize_text_field($args['sku'] ?? "");
        $quantity = max(1, intval($args['quantity'] ?? 0));

        // We expect the variations - that is, the fields named "attribute_..." to be sent as post fields.
        // We just need to sanitize them.
        $variations = [];
        $invars = $args['post'] ?? [];
        foreach ($invars as $key => $value) {
            if ( 'attribute_' !== substr( $key, 0, 10 ) ) {
                continue;
            }
            $variations[ sanitize_title( wp_unslash( $key ) ) ] = wp_unslash( $value );
        }

        // Then the cookies. Cache proxies may have stripped tracking cookies from the header.
        // We'll re-add them from the POST, but possibly filtered by an allowlist.
        if (isset($args['cookies'])) {
            $args['cookies'] = self::restore_express_request_cookies($args['cookies']);
        }

        // There might be extra values here now, which would typically have been posted as POST arguments, in a form.
        // User-defined stuff and so on. We'll initiate the POST value with these to simulate this for backwards compatibility.
        $others =$args['post'] ?? [];
        foreach($args['post'] as $key=>$value) {
            $_POST[$key] = $value;
        }

        // Since this is the REST api, we need to load the cart manually here. *Not* loading the cart could be an option but unpredictable. IOK 2026-08-27
        if ( is_null( WC()->cart ) ) {
            WC()->frontend_includes();
            if ( ! WC()->session instanceof WC_Session ) {
                WC()->session = new WC_Session_Handler();
                WC()->session->init();

                // If we don't have a session cookie, we need to set it, and also initialize the $_COOKIE value.  IOK 2026-09-29
                if (! WC()->session->get_session_cookie()) {
                    $store_session_cookie = function ( $options, $name, $value ) { $_COOKIE[$name] = $value; return $options;};
                    add_filter('woocommerce_set_cookie_options', $store_session_cookie, 10, 3);
                    try {
                        WC()->session->set_customer_session_cookie( true ); // We have to explicitly set the cookie if this session is fresh. IOK 2026-09-29
                    } finally {
                        remove_filter('woocommerce_set_cookie_options', $store_session_cookie, 10);
                    }
                }
            }
            if (is_null( WC()->customer)) {
                WC()->customer = new WC_Customer( get_current_user_id(), true );
            }
            WC()->cart = new WC_Cart();
            WC()->cart->get_cart_from_session();
        }

        // Try to avoid re-purchasing the same order repeatedly. IOK 2026-09-02
        // We calculate this here so we can add it to the session later. IOK 2026-09-09
        $orderspec = array('sku'=> $sku, 'product_id'=>$prodid, 'variation_id'=>$varid, 'quantity'=>$quantity);
        $current_hash = $vipps->create_order_hash($orderspec);

        // Now to handle "extra questions" for an order, including terms + conditions and "possible duplicate order" IOK 2026-09-09
        $confirmation = (bool) intval(($others['confirmed'] ?? 0));
        if (!$confirmation) {
            $result = $vipps->express_order_needs_confirmation($args, $orderspec, $current_hash);
            if (!empty($result)) {
                $response = new WP_REST_Response($result);
                $response->set_status(200);
                return $response;
            }
        }

        // Basically always return 200 after this, and always return an object with an 'ok' and a 'msg' value, possibly 'orderid' and 'url'.
        $result = self::start_product_order($vipps, $prodid, $varid, $sku, $quantity, $variations);
        // And if we're going to express now so let's note the order. IOK 2026-08-27. Now this assumes success, but *basically* I think this is ok.
        // We'll reset it on order failure I think. IOK 2026-08-20 FIXME
        if ($result['ok'] == 1) {
            $orderid = $result['orderid'];
            WC()->session->set('woo_vipps_last_express', "$current_hash:$orderid:" . time());
            WC()->session->save_data();
        }

        $response = new WP_REST_Response($result);
        $response->set_status(200);

        return $response;
    }

    // Common private method to do single product express checkout, used by the new REST express. IOK 2026-08-25
    private static function start_product_order($vipps, $prodid, $varid, $sku, $quantity=1, $variations=[]) {
        require_once(dirname(__DIR__) . "/gateways/WC_Gateway_Vipps.class.php");
        $gw = $vipps->gateway();

        if (!$gw->express_checkout_available()) {
            $result = array('ok'=>0, 'msg'=>sprintf(__('%1$s is not available for this order','woo-vipps'), Vipps::ExpressCheckoutName()), 'url'=>false);
            return $result;
        }
        // Here we will either have a product-id, a variant-id and a product-id, or just a SKU. The product-id will not be a variant - but
        // we'll double-check just in case. Also if we somehow *just* get a variant-id we should fix that too. But a SKU trumps all. IOK 2018-10-02

        // Find the product, or variation, and get everything in order so we can check existence, availability etc. IOK 2018-10-02
        // Moved rules around as the _sku variant broke in 3.6.1 for stores that didn't bother to update the database IOK 2019-04-24
        // This broke single-product purchases for variable products; fixed IOK 2019-05-21 thanks to Gaute Terland Nilsen @ Easyweb for the report
        try {
            if ($varid) {
                $product = wc_get_product($varid);
            } elseif ($prodid) {
                $product = wc_get_product($prodid);
            } elseif ($sku) {
                $skuid = wc_get_product_id_by_sku($sku);
                $product = wc_get_product($skuid);
            }
        } catch (Exception $e) {
            $result = array('ok'=>0, 'msg'=>__('Error finding product - cannot create order','woo-vipps'), 'url'=>false);
            return $result;
        }

        if (!$product) {
            $result = array('ok'=>0, 'msg'=>__('Unknown product, cannot create order','woo-vipps'), 'url'=>false);
            return $result;
        }

        $parentid = $product ? $product->get_parent_id() : null; // If the product is a variation, then the parent product is the parentid.
        $parent = $parentid ? wc_get_product($parentid) : null;

        // This can't really happen, but if it did..
        if ($prodid && $parentid && ($prodid != $parentid)) {
            $result = array('ok'=>0, 'msg'=>__('Selected product variant is not available','woo-vipps'), 'url'=>false);
            return $result;
        }
        if (!$gw->product_supports_express_checkout($product)) {
            $result = array('ok'=>0, 'msg'=>sprintf(__('%1$s is not available for this order','woo-vipps'), Vipps::ExpressCheckoutName()), 'url'=>false);
            return $result;
        }

        // Somebody addded the wrong SKU
        if ($product->get_type() == 'variable'){
            $result = array('ok'=>0, 'msg'=>__('Selected product variant is not available for purchase','woo-vipps'), 'url'=>false);
            return $result;
        }
        // Final check of availability
        if (!$product->is_purchasable() || !$product->is_in_stock()) {
            $result = array('ok'=>0, 'msg'=>__('Your product is temporarily no longer available for purchase','woo-vipps'), 'url'=>false);
            return $result;
        }

        // Now it should be safe to continue to the checkout process. IOK 2018-10-02
        // Create a new temporary cart for this order. We need to get (and save) the real session cart,
        // because some plugins actually override this.
        // NB: Please note the cart must have been loaded here, be aware when doing REST. IOK 2026-08-27
        $current_cart = clone WC()->cart;
        WC()->cart->empty_cart();

        if ($parent && $parent->get_type() == 'variable') {
            WC()->cart->add_to_cart($parent->get_id(),$quantity,$product->get_id(), $variations);
        } else {
            WC()->cart->add_to_cart($product->get_id(),$quantity);
        }
        WC()->session->save_data();

        $result = self::create_and_process_express_order($vipps);

        if ($result['ok'] ?? false) {
            // Single product purchase, so save any contents of the real cart
            $orderid = $result['orderid'];
            $order = wc_get_order($orderid);
            $order->update_meta_data('_vipps_single_product_express',true);
            $order->save();
            $vipps->save_cart($order,$current_cart);
        }

        return $result;
    }

    // Actually create a express checkout order object, with no shipping or personal information, returning information about
    // the result. The order should at this point be in a/the cart. For single product purchases, this is a different cart than
    // the main one; for cart purchases, it's just the WC()->cart object. IOK 2026-08-25
    private static function create_and_process_express_order($vipps) {
        $result = null;
        $gw = $vipps->gateway();
        try {
            $orderid = $gw->create_partial_order();
            do_action('woo_vipps_ajax_do_express_checkout', $orderid);
        } catch (Exception $e) {
            $result = array('ok'=>0, 'orderid'=>0, 'msg'=>__('Could not create order','woo-vipps') . ': ' . $e->getMessage(), 'url'=>false);
            return $result;
        }
        if (!$orderid) {
            $result = array('ok'=>0, 'orderid'=>0, 'msg'=>__('Could not create order','woo-vipps'), 'url'=>false);
            return $result;
        }

        try {
            $vipps->maybe_add_static_shipping($gw,$orderid);
        } catch (Exception $e) {
            $vipps->log(__("Error calculating static shipping", 'woo-vipps'), 'error');
            $vipps->log($e->getMessage(),'error');
            $result = array('ok'=>0, 'orderid'=>0, 'msg'=>__('Could not create order','woo-vipps'), 'url'=>false);
            return $result;
        }

        // Now pass this to the Woo gateway and get a redirect URL back IOK 2026-08-25
        $ok = $gw->process_payment($orderid);
        if ($ok && $ok['result'] == 'success') {
            $result = array('ok'=>1, 'orderid'=>$orderid, 'msg'=>'', 'url'=>$ok['redirect']);
            return $result;
        }
        $result = array('ok'=>0, 'orderid'=>$orderid, 'msg'=> sprintf(__('%1$s is temporarily unavailable.','woo-vipps'), $vipps->get_payment_method_name()), 'url'=>'');
        return $result;
    }

    // This is used to control an allowlist for the cookies sent in POST in express checkout.
    // This recieves an allowlist of the format ['_ga', '_sjbs*'] and compiles it into a javascript
    // structure with a list of exact names and a list of prefixes. Only matching cookies will then be sent. IOK 2026-12-11
    public static function compile_express_cookie_allowlist($allowlist): array {
        $rules = ['names' => [], 'prefixes' => []];
        foreach (is_array($allowlist) ? $allowlist : [] as $pattern) {
            if (!is_string($pattern) || $pattern === '') {
                continue;
            }
            $wildcard = strpos($pattern, '*');
            if ($wildcard === false) {
                $rules['names'][] = $pattern;
            } elseif ($wildcard > 0 && $wildcard === strlen($pattern) - 1) {
                $rules['prefixes'][] = substr($pattern, 0, $wildcard);
            }
        }
        return $rules;
    }

    // In express checkout, cookies are POSTed as well as sent in headers to make sure tracking cookies
    // aren't being deleted by proxies. If the 'woo_vipps_express_cookie_allowlist' filter is used, we'll filter
    // this list using the allowlist (of exact names and prefixes) before they are re-added to the _COOKIE global.
    private static function restore_express_request_cookies($cookies): array {
        if (!is_array($cookies)) {
            return [];
        }

        $allowlist = apply_filters('woo_vipps_express_cookie_allowlist', null);
        if ($allowlist !== null) {
            ['names' => $names, 'prefixes' => $prefixes] = self::compile_express_cookie_allowlist($allowlist);
            $cookies = array_filter($cookies, static function ($value, $key) use ($names, $prefixes) {
                if (!is_string($value)) {
                    return false;
                }
                $name = (string) $key;
                if (in_array($name, $names, true)) {
                    return true;
                }
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($name, $prefix)) {
                        return true;
                    }
                }
                return false;
            }, ARRAY_FILTER_USE_BOTH);
        }

        foreach ($cookies as $name => $value) {
            if (!isset($_COOKIE[$name])) {
                $_COOKIE[$name] = $value;
            }
        }
        return $cookies;
    }

    // True if the express checkout feature should be available
    public static function express_checkout_available($gateway) {
       if (! $gateway->is_available()) return false;
       $ok = 'yes' === $gateway->get_option('express_enabled');
       $ok = apply_filters('woo_vipps_express_checkout_available', $ok, $gateway);
       return $ok;
    }

    // Checkout and Express Checkout are very similarily restricted because they both replace the standard
    // Woo Checkout page, but express checkout is even more restricted, so we need to separate out the commonalities. IOK 2024-01-11
    public static function product_supports_checkout($gateway, $product) {
        $type = $product->get_type();
        $ok = in_array($type, $gateway->express_checkout_supported_product_types);
        $ok = apply_filters('woo_vipps_product_supports_checkout',$ok,$product);
        return $ok;
    }

    // Check to see if the product in question can be bought with express checkout IOK 2018-12-04
    public static function product_supports_express_checkout($gateway, $product) {
        // IOK 2023-12-12 Can only support express checkout for Vipps - not MobilePay (yet!)
        // IOK 2025-09-01 Now supports mobilepay
        // IOK 2026-11-17 These are now merged
        return apply_filters('woo_vipps_product_supports_express_checkout', $gateway->product_supports_checkout($product), $product);
    }

    // Almost the same as express checkout - unfortunately not *entirely* the same. IOK 2024-01-11
    public static function cart_supports_checkout($gateway, $cart=null) {
        if (!$cart) $cart = WC()->cart;
        if (!$cart) return false;
        # Not supported by Vipps
        if ($cart->cart_contents_total <= 0) return false;

        $supports  = true;
        foreach($cart->get_cart() as $key=>$val) {
            $prod = $val['data'];
            if (!is_a($prod, 'WC_Product')) continue;
            $product_supported = $gateway->product_supports_checkout($prod);
            if (!$product_supported) {
                $supports = false;
                break;
            }
        }
        $supports = apply_filters('woo_vipps_cart_supports_checkout', $supports, $cart);
        return $supports;
    }

    // Check to see if the cart passed (or the global one) can be bought with express checkout IOK 2018-12-04
    public static function cart_supports_express_checkout($gateway, $cart=null) {
        if (!$cart) $cart = WC()->cart;
        $supports  = true;
        if (!$cart) return $supports;
        # Not supported by Vipps
        if ($cart->cart_contents_total <= 0) return false;

        foreach($cart->get_cart() as $key=>$val) {
            $prod = $val['data'];
            if (!is_a($prod, 'WC_Product')) continue;
            $product_supported = $gateway->product_supports_express_checkout($prod);
            if (!$product_supported) {
                $supports = false;
                break;
            }
        }
        $supports = apply_filters('woo_vipps_cart_supports_express_checkout', $supports, $cart);
        return $supports;
    }

    // True if "Express checkout" should be displayed IOK 2018-06-18
    public static function show_express_checkout($gateway) {
        if (!$gateway->express_checkout_available()) return false;
        $show = 'yes' == $gateway->enabled && $gateway->cart_supports_express_checkout();

        if (is_checkout()) {
            $show = $show && $gateway->get_option('express_show_in_checkout') == 'yes';
        } else { // for cart, and all other contexts, since this is how the method functioned before we checked checkout explicitly. LP 2026-07-02
            $show = $show && $gateway->get_option('cartexpress') == 'yes';
        }
        // Earlier, we disabled this if Checkout was active; but we will now respect the setting in all
        // cases. Also, there is a filter. IOK 2026-02-19
        // Now there is also a separate setting for just checkout, 'express_show_in_checkout'. See above branch. LP 2026-07-01

        return apply_filters('woo_vipps_show_express_checkout', $show);
    }

    // This creates a simple hash for the 'current order' which we will store in the session if we proceed to checkout. We use this to
    // avoid/warn the user of duplicate purchases. IOK 2026-09-09
    public static function create_order_hash($args=null) {
        // If we have no arguments, we'll hash the cart.
        if (empty($args)) {
            $cartitems = WC()->cart->get_cart();
            $orderspec = array();
            foreach($cartitems as $item => $values) {
                $orderspec[] = array('sku'=> ($values['sku'] ?? ""), 'product_id'=>($values['product_id'] ?? 0), 'variation_id'=>($values['variation_id'] ?? 0), 'quantity'=>($values['quantity'] ?? 1));
            }
            $args = $orderspec;
        }
        return md5(serialize($args));
    }

    // Reuse the terms template without starting a purchase. Recurring can supply its own setting.
    public static function get_express_checkout_terms_html($vipps, ?bool $enabled = null): ?string {
        $gw = $vipps->gateway();
        $askForTerms = function_exists('wc_terms_and_conditions_checkbox_enabled') ? wc_terms_and_conditions_checkbox_enabled() : true;
        $askForTerms = $askForTerms && ($enabled ?? ($gw->get_option('expresscheckout_termscheckbox') == 'yes'));
        $askForTerms = apply_filters('woo_vipps_express_checkout_terms_and_conditions_checkbox_enabled', $askForTerms);
        if (!$askForTerms) return null;

        ob_start();
        try {
            wc_get_template('checkout/terms.php');
            $termsHTML = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        return apply_filters('woo_vipps_express_checkout_terms_and_conditions_html', $termsHTML);
    }

    // This method may provide HTML form elements to ask a user questions after starting
    // express checkout. It is used to detect duplicate orders, possibly for terms and conditions, and user-definiable customizations. IOK 2026-09-09
    // NULL productinfo means use the cart; the "current hash" is used to detect duplicates, and is calculated by the caller.
    public static function express_order_needs_confirmation($vipps, $args, $productinfo,  $current_hash) {
        $elements = [];
        $html = "";

        // First, let's check if we need to confirm the purchase.
        $last_express_purchase_hash = WC()->session->get('woo_vipps_last_express');
        if ($last_express_purchase_hash) {
            list($hash, $orderid,  $stamp) = explode(":", $last_express_purchase_hash);
            $cutoff = $stamp + apply_filters('woo_vipps_recent_order_cutoff', (3*60));
            if ($hash == $current_hash && (time() <= $cutoff )) {
                $order = wc_get_order($orderid);
                $status = $order ? $order->get_status() : false;
                // IOK TODO/FIXME actually, if the order is pending/failed/cancelled and *identical* to our current productinfo, we could plausibly do a restart here. Would probably require careful checking though, and
                // a different flow. IOK 2026-09-17
                if (in_array($status, ['on-hold', 'processing', 'completed'])) {
                    $header = __("Are you sure?",'woo-vipps');
                    $body = __("You recently completed an order with exactly the same products as you are buying now. There should be an email in your inbox from the previous purchase. Are you sure you want to order again?",'woo-vipps');
                    $elements['possible_duplicate'] = "<h1>$header</h1><p>$body</p>";
                    $vipps->log(__("It seems a customer is trying to re-order product(s) recently bought in the same session, asking user for confirmation", 'woo-vipps'), 'info');
                }
            }
        }

        $termsHTML = $vipps->get_express_checkout_terms_html();
        if (null !== $termsHTML) {
            $elements['terms'] = $termsHTML;
        }

        // Custom fields
        ob_start();
        do_action('woo_vipps_express_checkout_orderspec_form', $productinfo, $args);
        $extra_fields = ob_get_clean();
        if (!empty($extra_fields)) {
           $elements['extra'] = $extra_fields;
        }

        if (!empty($elements)) {
            $html = join("\n", array_values($elements));
            $msg = join(",", array_keys($elements));
            return ['ok'=>2, 'msg'=>$msg, 'html'=>$html, 'url'=>''];
        }

        return false;

    }

    // In some situations we have to empty the cart when the user goes to Vipps, so
    // we store it in the session and restore it if the users cancels. IOK 2018-05-07
    // Try to avoid this now 2018-12-10 - only do it for single-product checkouts. IOK 2018-10-12
    // Changed to use a serialized cart, which should be more compatible with subclassed carts and cart metadata.
    // Serialization errors are not yet handled - they can't be fixed but they could be signalled. IOK 2020-04-07
    public static function save_cart($order,$cart_to_save) {
        $carts = WC()->session->get('_vipps_carts');
        if (!$carts) $carts = array();
        $serialized = base64_encode(@serialize($cart_to_save->get_cart_contents()));
        $carts[$order->get_id()] = $serialized;
        WC()->session->set('_vipps_carts',$carts);
        do_action('woo_vipps_cart_saved');
    }

    /**
     * Consume the Buy Now snapshot for this order in the current session.
     * The caller clears the temporary cart first. Re-add the original products
     * through Woo so extensions can initialize their cart items again.
     * CDX 2026-12-18
     */
    public static function restore_cart($order) {
        global $woocommerce;
        $carts = $woocommerce->session->get('_vipps_carts');
        if (empty($carts)) return;
        $cart = null;
        $cartdata = @$carts[$order->get_id()];
        if ($cartdata) {
            $cart = @unserialize(@base64_decode($cartdata));
        }
        do_action('woo_vipps_restoring_cart',$order,$cart);
        unset($carts[$order->get_id()]);
        $woocommerce->session->set('_vipps_carts',$carts);
        // It will absolutely not work to just use set_cart_contents, because this will not
        // correctly initialize this 'new' cart. So we *have* to use add_to_cart at least once.  IOK 2020-04-07
        if (!empty($cart)) {
            foreach ($cart  as $cart_item_key => $values) {
                $id =$values['product_id'];
                $quant=$values['quantity'];
                $varid = @$values['variation_id'];
                $variation = @$values['variation'];
                // .. and there may be any number of other attributes, which we need to pass on.
                $cart_item_data = array();
                foreach($values as $key=>$value) {
                    if (in_array($key,array('product_id','quantity','variation_id','variation'))) continue;
                    $cart_item_data[$key] = $value;
                }
                $woocommerce->cart->add_to_cart($id,$quant,$varid,$variation,$cart_item_data);
            }
        }
        do_action('woo_vipps_cart_restored');
    }

    // Restore the cart that Buy Now replaced, including on failed and cancelled returns.
    // Woo retries payment against the order itself. CDX 2026-12-18
    public static function maybe_restore_cart($vipps, $orderid,$failed=false) {
        if (!$orderid) return;
        $o = null;
        try {
            $o = wc_get_order($orderid);
        } catch (Exception $e) {
            // Well, we tried.
        }
        if (!$o) return;
        if (!$o->get_meta('_vipps_single_product_express')) return;
        if ($failed && !apply_filters('woo_vipps_restore_cart_on_express_checkout_failure', true, $o)) return;
        // Another browser may have no snapshot, or a previous return may have consumed it.
        // In either case leave the current cart alone. CDX 2026-12-18
        $carts = WC()->session->get('_vipps_carts');
        if (!isset($carts[$o->get_id()])) return;
        // Restoring cart! But clear it first so we dont add this single product to the restored cart. LP 2026-09-22
        WC()->cart->empty_cart();
        $vipps->restore_cart($o);
    }

    // Should only be run when this is an order in our own session,
    // used in the ajax_check_order_status and vipps_payment methods, where we are
    // expecting a customer return that may be from Express Checkout. If it is, we may
    // have no customer email in the current session, which in 7.8.2 will stop the user from
    // viewing his or her orders. IOK 2023-07-17
    public static function maybe_set_session_customer_email($vipps, $order) {
        if ($order->get_meta('_vipps_express_checkout')) {
            $email = $order->get_billing_email();
            if ($email && WC()->customer) {
                WC()->customer->set_email($email);
                WC()->customer->set_billing_email($email);
                WC()->customer->save();
                WC()->session->set('tstamp', time()); // Just to ensure it is 'dirty'
            }  else {
                $vipps->log(__("Could not get user email from order before thankyou-page", 'woo-vipps'));
            }
        }
    }

    /**
     * Sign in an eligible shopper on successful browser return, before redirecting
     * to the thank-you page. Hosted Checkout accepts an editable billing email,
     * so only a new account created for this order in this request qualifies.
     * CDX 2026-12-18
     */
    public static function maybe_log_in_user($vipps, $order) {

        if (is_user_logged_in()) return;
        if (!$order || ! Vipps::is_vipps_order($order)) return;

        $do_login =  $order->get_meta('_vipps_express_checkout');

        // We will not log in Checkout users unless the option for that is true
        if ($order->get_meta('_vipps_checkout') && 'yes' != $vipps->gateway()->get_option('checkoutcreateuser')) {
            $do_login = false;
        }


        // Make this filterable because you may want to only log on some users
        $do_login = apply_filters('woo_vipps_login_user_on_express_checkout', $do_login, $order);
        if (!$do_login) return;

        $customer = $vipps->express_checkout_get_vipps_customer ($order);
        if( $customer) {
            if ($order->get_meta('_vipps_checkout')) {
                $order_id = $order->get_id();
                $created_id = self::$new_hosted_customers[$order_id] ?? null;
                unset(self::$new_hosted_customers[$order_id]);
                if (!$created_id || $created_id !== (int) $customer->get_id()) return;
            }
            $usermeta=get_userdata($customer->get_id());
            $iscustomer = (in_array('customer', $usermeta->roles) || in_array('subscriber', $usermeta->roles));
            // Ensure we don't have any admins with an additonal customer role logged in like this
            if($iscustomer && !user_can($customer->get_id(), 'manage_woocommerce') && !user_can($customer->get_id(),'manage_options'))  {
                do_action('express_checkout_before_customer_login', $customer, $order);

                $user = new WP_User( $customer->get_id());
                wp_set_current_user($customer->get_id(), $user->user_login);

                wp_set_auth_cookie($customer->get_id());
                do_action('wp_login', $user->user_login, $user);
            }
        }
    }

    // Populate a partial order in an isolated request for the callback worker or failsafe. CDX 2026-12-15
    /**
     * Populate one order when the callback worker or periodic failsafe runs
     * without the shopper's browser. The worker sends the payment details here
     * so session restoration is isolated. Recheck the order under the lock
     * because a return poll may have populated it while the request was in flight.
     * CDX 2026-12-18
     */
    public static function rest_order_set_shipping($gateway, $request) {
        $order_id = $request->get_param('order_id');
        // Serialize with return polling before restoring the order's Woo session. CDX 2026-12-14
        $lock = $gateway::lockOrder($order_id);
        if (!$lock) {
            return new WP_Error('order_locked', __('Unable to start payment right now. Please try again shortly.', 'woo-vipps'), ['status' => 409]);
        }
        try {
            return self::restore_session_and_set_shipping($gateway, $request, $order_id);
        } finally {
            $gateway::unlockOrder($lock);
        }
    }

    private static function restore_session_and_set_shipping($gateway, $request, $order_id) {
        $data = $request->get_param('vipps_order_data');
        $order = VippsPaymentLifecycle::reload_order($order_id);
        if (!is_a($order, 'WC_Order')) {
            return new WP_Error('order_not_found', __('Order not found', 'woo-vipps'), ['status' => 404]);
        }

        $is_express_or_checkout = $order->get_meta('_vipps_express_checkout');
        $order_populated = self::is_order_populated($order);
        if (!$is_express_or_checkout || $order_populated) {
            return new WP_Error('order_is_finalized', __('Order does not need to set shipping', 'woo-vipps'), ['status' => 409]);
        }

        // Ensure we use the same session as for the original order from here on. IOK 2019-10-21
        // IOK 2023-07-18 but because of the race condition issue, we cannot guarantee that any changes
        // made to the session here will be saved. Sorry.
        Vipps::instance()->callback_restore_session($order_id);

        // For Checkout version 3 there are no more userDetails, so we will add it, including defaults for anonymous purchases IOK 2023-01-10
        // This will also normalize userDetails, adding 'sub' where possible and fields for backwards compatibility. 2025-08-12
        // Address-free Express once needed a UserInfo lookup using sub. ePayment now supplies
        // the requested contact details directly in both polls and webhooks. CDX 2026-12-18
        $data = $gateway->ensure_userDetails($data, $order);

        // Epayment Express Checkout is of course also significantly different from both the old Express and from Checkout in the formatting here. IOK 2025-08-12
        $data = $gateway->normalizeShippingDetails($data, $order);

        // We should now always have shipping details.
        if (isset($data['shippingDetails'])) {
            $billing = isset($data['billingDetails']) ? $data['billingDetails'] : false;
            $gateway->set_order_shipping_details($order,$data['shippingDetails'], $data['userDetails'], $billing, $data);
        }
    }

    // Delete express checkout orders with no customer information - these were abandoned before the app started. IOK 2019-08-26
    // Mark only here. Scheduled cleanup checks population and billing email before deletion. CDX 2026-12-17
    public static function maybe_delete_order($gateway, $orderid) {
        $order = wc_get_order($orderid);
        if (!$order) return;
        if (! Vipps::is_vipps_order($order)) return false;
        $express = $order->get_meta('_vipps_express_checkout');
        if (!$express) return false;
        $email = $order->get_billing_email();
        if ($email) return false;

        // The merchant can opt into cleanup of abandoned Express orders. CDX 2026-12-17
        if ($gateway->get_option('deletefailedexpressorders')  != 'yes') return false;
        // Mark the order for later review by the cleanup job. IOK 2019-11-13, CDX 2026-12-17
        $order->update_meta_data('_vipps_delendum',1);
        $order->save();
        return true;
    }

    // This function will delete old orders that were cancelled before the Vipps action was completed. We keep them for
    // 10 minutes so we can work with them in hooks and callbacks after they are cancelled. IOK 2019-10-22
    public static function delete_old_cancelled_orders($vipps) {
        $limit = 30;
        $cutoff = time() - 600; // Ten minutes old orders: Delete them
        $oldorders = time() - (60*60*24*7); // Very old orders: Ignore them to make this work on sites with enormous order databases
        $delenda = [];

        if  ($vipps->useHPOS()) {
            $args = array(
                'status' => 'cancelled',
                'limit' => $limit,
                'date_modified' => "$oldorders...$cutoff",
                'meta_query' =>  [[ 'key'  => '_vipps_delendum', 'value' => 1 ]]
            );
            $delenda = wc_get_orders($args);
        } else {
            // Old-style orders, we'll just use SQL
            global $wpdb;
            $sql = $wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm on (pm.post_id = p.ID AND pm.meta_key = '_vipps_delendum') WHERE p.post_type = 'shop_order' AND p.post_status = 'wc-cancelled' AND p.post_modified_gmt >= %s AND p.post_modified_gmt <= %s AND pm.meta_value = 1 LIMIT %d",
                gmdate( 'Y-m-d H:i:s', $oldorders ),
                gmdate( 'Y-m-d H:i:s', $cutoff ),
                $limit
            );
            $order_ids = $wpdb->get_col($sql);
            foreach($order_ids as $did) {
                $d = wc_get_order($did);
                if ($d && !is_wp_error($d)) {
                    $delenda[] = $d;
                }
            }
        }

        foreach ($delenda as $del) {
            // Protect populated orders even if the billing email is missing. CDX 2026-12-17
            if (!self::is_order_populated($del) && !$del->get_billing_email()) {
                $del->delete(true);
            }  else {
                // Hosted Checkout can supply a useful contact email before population. IOK 2022-10-12, CDX 2026-12-17
                $del->delete_meta_data('_vipps_delendum');
                $del->save_meta_data(); // Keep protected orders out of subsequent cleanup batches. CDX 2026-12-15
            }
        }
    }

    // Suppress cancellation mail only until Express or hosted Checkout has populated the order.
    // A billing email alone does not establish that population succeeded. CDX 2026-12-15
    public static function cancelled_order_email_enabled($enabled, $order) {
        if (!$order instanceof WC_Order || !Vipps::is_vipps_order($order)) return $enabled;
        if (!$order->get_meta('_vipps_express_checkout')) return $enabled;
        return self::is_order_populated($order) ? $enabled : false;
    }
}
