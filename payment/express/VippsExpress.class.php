<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/VippsExpressShipping.class.php';

final class VippsExpress {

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

        $contents = WC()->cart->get_cart_contents();
        $contents = apply_filters('woo_vipps_create_express_checkout_cart_contents',$contents);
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
            $order->calculate_totals(true);

            // Added to support third-party plugins that wants to do stuff with the order before it is saved. IOK 2020-07-03
            do_action('woocommerce_checkout_create_order', $order, array());

            $orderid = $order->save();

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
                if (isset($user['sub'])) {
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

        // This is *essential* to get VAT calculated correctly. That calculation uses the customer, which uses the session, which we will have restored at this point.IOK 2019-10-25
        if (WC()->customer) {
            WC()->customer->set_billing_email($billing['email']);
            WC()->customer->set_email($billing['email']);

            $country = $billing['country'] ?? ($address['country'] ?? "");
            WC()->customer->set_billing_location($country,'',$billing['postalCode'],$billing['region']);
            WC()->customer->set_shipping_location($address['country'],'',$address['postalCode'],$address['region']);
        }

        return $billing;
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

    // Get the customer that corresponds to the current order, maybe creating the customer if it does not exist yet and
    // the settings allow it.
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
}
