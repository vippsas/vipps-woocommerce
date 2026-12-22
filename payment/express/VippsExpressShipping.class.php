<?php

defined('ABSPATH') || exit;

/**
 * Quote shipping for Express and hosted Checkout, then apply the selected rate.
 *
 * During a quote, Woo and shipping extensions use the customer's cart and
 * destination. Save the rates with their extension metadata on the order.
 * During population, use the ID returned by Vipps to recover the rate the
 * shopper chose. Applying a stored rate does not require a fresh quote.
 *
 * See [Applying the shipping line](README.md#applying-the-shipping-line).
 * CDX 2026-12-18
 */
final class VippsExpressShipping {
    private const RATE_TABLE = '_vipps_express_checkout_shipping_method_table';

    // This function calculates and returns one of two possible JSON representations to Vipps, one for Express and one for Checkout.
    // First, an intermediate representation is created, based on the original Express API. This is kept because users may still have filters
    // that expects this representation. Later, these are transformed and augmented for the newer APIs.  IOK 2025-08-14
    // Also used for Static Shipping for both representations.  IOK 2025-08-14
    /**
     * Return the delivery options for a destination, using the order address
     * when hosted Checkout requests a new quote without a new address.
     * A new address can be saved on the order at this point. The shopper
     * still has to choose a rate, so this does not mark the order populated.
     * CDX 2026-12-18
     */
    public static function calculate_shipping_options($vipps, $order, $vippsdata, $vippsorderid, $hosted_formatter = null) {
        $ischeckout = $hosted_formatter !== null;
        // This filter is used in sub-functions to keep track of what we are calculating for, without having to set globals or pass arguments. IOK 2025-08-14
        if ($ischeckout) add_filter('woo_vipps_is_vipps_checkout', '__return_true');

        // We may have an address already in the Order, and no *new* address, when recalculating shipping options after modifying the order.
        // We'll still create a $vippsdata struct so that old filters can do whatever is neccessary. IOK 2025-09-16
        $new_address = !empty($vippsdata);
        if (!$new_address) {
            $vippsdata['addressLine1'] =  $order->get_shipping_address_1();
            $vippsdata['addressLine2'] =  $order->get_shipping_address_2();
            $vippsdata['postCode'] = $order->get_shipping_postcode();
            $vippsdata['city'] = $order->get_shipping_city();
            $vippsdata['country'] = $order->get_shipping_country();
        }

        // First, check if we support selling to this country at all IOK 2026-10-14
        if (class_exists('WC_Countries')) {
            $countries = new WC_Countries();
            // Hosted Checkout uses selling countries for its address form.
            // Express checks Woo's shipping destinations before quoting rates. CDX 2026-12-22
            $allowed = $ischeckout ? $countries->get_allowed_countries() : $countries->get_shipping_countries();
            if (! array_key_exists($vippsdata['country'], $allowed)) {
               $vipps->log(sprintf(__("Order $vippsorderid wants shipping options for disallowed country %1\$s - allowed countries are %2\$s. Shipping will fail.", 'woo-vipps'), $vippsdata['country'], join(", ", array_keys($allowed))));

               // Early exit here.
               if ($ischeckout) {
                  return ['shippingDetails' => []];
               } else {
                  return [];
               }

            }
        }

       // Since we have legacy users that may have filters defined on these values, we will translate newer apis to the older ones.
       // so filters will continue to work for newer apis/checkout
       if (isset($vippsdata['streetAddress'])){
            $vippsdata['addressLine1'] = $vippsdata['streetAddress'];
            $vippsdata['addressLine2'] = "";
       }
       if (isset($vippsdata['region'])) {
            $vippsdata['city'] = $vippsdata['region'];
         }
       if (isset($vippsdata['postalCode'])) {
            $vippsdata['postCode'] = $vippsdata['postalCode'];
        }
        // Translations for different versions of the API end

        $addressid = isset($vippsdata['addressId']) ? $vippsdata['addressId'] : "";
        $addressline1 = $vippsdata['addressLine1'];
        $addressline2 = $vippsdata['addressLine2'];

        // IOK 2019-08-26 apparently the apps contain a lot of addresses with duplicate lines
        if ($addressline1 == $addressline2) $addressline2 = '';
        if (!$addressline2) $addressline2 = '';

        $country = $vippsdata['country'];
        $city = $vippsdata['city'];
        $postcode= $vippsdata['postCode'];

        // Old code here treated "Sofienberggata 12" as a special Vipps pro-forma address; this is no longer necessary.
        // If we have gotten a new address from Express or Checkout, update the order. IOK 2025-09-16.
        if ($new_address) {
            $order->set_billing_address_1($addressline1);
            $order->set_billing_address_2($addressline2);
            $order->set_billing_city($city);
            $order->set_billing_postcode($postcode);
            $order->set_billing_country($country);
            $order->set_shipping_address_1($addressline1);
            $order->set_shipping_address_2($addressline2);
            $order->set_shipping_city($city);
            $order->set_shipping_postcode($postcode);
            $order->set_shipping_country($country);
            $order->save();
        }

        // This is *essential* to get VAT calculated correctly. That calculation uses the customer, which uses the session.IOK 2019-10-25
        // We don't *save* this to the customer, because this may happen in a callback from Checkout where the customers' session is live and
        // the address info is from Checkout (and not necessarily the customers real address). IOK 2025-09-12
        if (WC()->customer) {
            WC()->customer->set_billing_location($country,'',$postcode,$city);
            WC()->customer->set_shipping_location($country,'',$postcode,$city);
        } else {
            $vipps->log("No customer! when trying to calculate shipping");
        }

        // If you need to do something before the cart is manipulated, this is where it must be done.
        // It is possible for a plugin to require a session when manipulating the cart, which could
        // currently crash the system. This could be used to avoid that. IOK 2019-10-09
        do_action('woo_vipps_shipping_details_before_cart_creation', $order, $vippsorderid, $vippsdata);

        // calculate_totals() overwrites the session chosen_shipping_methods to default if it think it changed,
        // which will be true if the pickup points are missing from previously. Pickup points only get loaded in woos checkout.
        // So reset this to what it was before calling calculate_totals(). LP 2025-11-05
        // To be more specific if the *list of available methods* change, it will reset the chosen shipping method,
        // even if the chosen shipping method is actually still available. We need to call calculate_totals on the cart,
        // so we need to save + restore this.
        $chosen = null;
        $all_chosen = null;
        if (is_a(WC()->session, 'WC_Session_Handler')) {
            $all_chosen =  WC()->session->get( 'chosen_shipping_methods' );
            if (!empty($all_chosen)) $chosen= $all_chosen[0];
        }

        //  Previously, we would create a shoppingcart at this point, because we would not have access to the 'live' one,
        // but it turns out this isn't actually possible. Any cart so created will become "the" cart for the Woo front end,
        // and anyway, some plugins override the class of the cart, so just using WC_Cart will sometimes break.
        //  Now however, the session is stored in the order, and the cart will not have been deleted, so we should
        // now be able to calculate shipping for the actual cart with no further manipulation. IOK 2020-04-08

        // Turns out it is possible for the session - and the cart - to have been deleted at this point, for whatever reason.
        // Login will do it, probably some other plugins as well. So if we have no cart at this point, we will ressurect the
        // probable cart based on the order. This is only neccessary because Woo will not let us calculate shipping for an *order*.
        // IOK 2024-04-09
        $cart_is_reconstructed = self::maybe_reconstruct_cart($vipps, $order->get_id());

        WC()->cart->calculate_totals();

        // See above. Restore chosen shipping methods if neccessary. IOK 2025-11-05
        if ($all_chosen) {
            WC()->session->set('chosen_shipping_methods', $all_chosen);
        }

        $acart = WC()->cart;

        $shipping_methods = array();
        $shipping_tax_rates = WC_Tax::get_shipping_tax_rates();


        // If no shipping is required (for virtual products, say) ensure we send *something* back IOK 2018-09-20
        if (!$acart->needs_shipping()) {
            $no_shipping_taxes = WC_Tax::calc_shipping_tax('0', $shipping_tax_rates);
            $shipping_methods['none_required:0'] = new WC_Shipping_Rate('none_required:0',__('No shipping required','woo-vipps'),0,$no_shipping_taxes, 'none_required', 0);
        } else {
            // Ensure the shipping packages we use has the current order address IOK 2025-09-12
            $destination = [ 'country' => $country, 'state' => '', 'postcode' => $postcode, 'city'=> $city, 'address' => $addressline1, 'address_1' => $addressline1, 'address_2' => $addressline2 ];
            add_filter('woocommerce_cart_shipping_packages', function ($packages)  use($destination) {
               $new = [];
               foreach($packages as $package) {
                   $package['destination'] =  $destination;
                   $new[] = $package;
               }
               return $new;
            });

            $packages = apply_filters('woo_vipps_shipping_callback_packages', WC()->cart->get_shipping_packages());
            $shipping =  WC()->shipping->calculate_shipping($packages);

            $shipping_methods = WC()->shipping->packages[0]['rates']; // the 'rates' of the first package is what we want.
         }

        // No exit here, because developers can add more methods using the filter below. IOK 2018-09-20
        if (empty($shipping_methods)) {
            $name = $ischeckout ? Vipps::CheckoutName() : Vipps::ExpressCheckoutName();
            $vipps->log(sprintf(__('Could not find any applicable shipping methods for %1$s - order %2$d will fail', 'woo-vipps', 'warning'), $name, $order->get_id()), 'debug');
            $vipps->log(sprintf(__('Address given for %1$s was %2$s', 'woo-vipps'), $order->get_id(),
              ($addressline1 . " " .  $addressline2 . " " .  $city . " " .  $postcode . " " .  $country)
            ), 'debug');

        }

        // Add shipping tax rates to the *order* so we can calculate this correctly when using Checkouts
        // 'dynamic pricing' 2023-01-26
        // Which may be deprecated, but anyway, for future use IOK 2025-08-14
        $taxrate = 0;
        if (is_array($shipping_tax_rates) && !empty($shipping_tax_rates)) {
          $taxrate = current($shipping_tax_rates)['rate'];
        }
        $order->update_meta_data('_vipps_shipping_tax_rates', $taxrate);

        // Merchant is using the old 'woo_vipps_shipping_methods' filter, and hasn't chosen to disable it. Use the legacy method.
        // IOK 2025-08-14 I think we should add a deprecation notice to this now. It really should not be used anymore. FIXME
        if (has_action('woo_vipps_shipping_methods') &&  $vipps->gateway()->get_option('newshippingcallback') != 'new') {
            return $vipps->legacy_shipping_callback_handler($shipping_methods, $chosen, $addressid, $vippsorderid, $order, $acart);
        }

        $methods = self::prepare_rates($vipps, $shipping_methods, $chosen, $order, $acart);

        // Just to be sure, if the current cart was reconstructed from an order, we will delete it now after
        // last use of $acart
        if ($cart_is_reconstructed) {
            WC()->cart->empty_cart();
        }

        return self::format_and_store_rates($vipps, $methods, $order, $addressid, $vippsorderid, $hosted_formatter);
    }

    private static function prepare_rates($vipps, $shipping_methods, $chosen, $order, $acart) {
        // Earlier we sorted shipping methods based on price; currently we just use WooCommerce's order, but we
        // provide this filter for people who would prefer the old logic.
        $shipping_methods = apply_filters('woo_vipps_sort_shipping_methods', $shipping_methods, $order);

        // IOK 2020-02-13 Ok, new method!  We are going to provide a list full of metadata for the users to process this time, which we will massage into the final Vipps method list
        $methods = array();
        $i=-1;

        foreach ($shipping_methods as  $key=>$rate) {
            $i++;
            $method = array();
            $method['priority'] = $i;
            $method['default'] = false;
            $method['rate'] = $rate;
            $methods[$key]= $method;
        }
        $chosen = apply_filters('woo_vipps_default_shipping_method', $chosen, $shipping_methods, $order);

        if ($chosen && !isset($methods[$chosen]))  {
            $chosen = null; // Actually that isn't available
            $vipps->log(sprintf(__("Unavailable shipping method set as default in the %1\$s %2\$s shipping callback - check the 'woo_vipps_default_shipping_method' filter",'debug'), $vipps->get_payment_method_name(), Vipps::ExpressCheckoutName()));
        }

        if (!$chosen) {
            // Find first method that isn't 'local_pickup'
            // or pickup_location. IOK 2025-05-07
            foreach($methods as $key=>&$data) {
              $mid = $data['rate']->get_method_id();
              if ($mid != 'local_pickup' && $mid != 'pickup_location') {
                 $chosen = $key;
                 break;
              }
            }
            // Ok, just pick the first
            if (!$chosen) {
               foreach($methods as $key=>&$data) {
                 $chosen = $key;
                 break;
               }

            }
        }
        if (isset($methods[$chosen])) {
            $methods[$chosen]['default'] = true;
        }
        $methods = apply_filters('woo_vipps_express_checkout_shipping_rates', $methods, $order, $acart);
        return $methods;
    }

    /**
     * Build the response and save the rates behind its option IDs.
     * Formatters may change the mapping, so build the table afterwards.
     * If one rate cannot be stored, omit its options and keep the others.
     * CDX 2026-12-18
     */
    private static function format_and_store_rates($vipps, $methods, $order, $addressid, $vippsorderid, $hosted_formatter) {
        $vippsmethods = array();

        // Just a utility from shippingMethodIds to the non-serialized rates, and from the same to the non-serialized
        // shipping methods - the last stores settings, the first store metadata
        // The ratemap will be used to store a table in the order from an arbitrary ID key to the calculated shipping rate IOK 2025-08-15
        $ratemap = array();
        $methodmap = array();

        // We need access to the extended settings of the shipping methods.
        // This is for the 'new' local pickup feature for Woo. IOK 2025-08-14
        $methods_classes = WC()->shipping->get_shipping_method_class_names();
        $methods_classes['pickup_location'] = 'Automattic\WooCommerce\Blocks\Shipping\PickupLocation'; // Loaded using the "load" hook, after the registered methods, so we need to add it specially.

        // Store a table of ratemap key => WC_Shipping_Rate id in the session, so we don't have to load and deserialize the rates from the ratemap,
        // e.g used in the Checkout ajax poll shipping-change event. LP 2026-03-20
        $rate_id_map = [];

        $has_free_shipping = false;
        foreach($methods as $method) {
           $rate = $method['rate'];
           $methodid = $rate->get_method_id();

           // Extended settings are stored in these objects
           $methodclass = $methods_classes[$methodid] ?? null;
           $shipping_method = $methodclass ? new $methodclass($rate->get_instance_id()) : null;

           $tax  = $rate->get_shipping_tax() ?: 0;
           $cost = $rate->get_cost() ?: 0;

           if ($cost == 0 && ($methodid != 'local_pickup' && $methodid != 'pickup_location')) {
              $has_free_shipping = true;
           }

           // Give each offer a fresh key. The same Woo method can quote different rates for different destinations.
           // The returned key identifies a rate in the latest table on this order. CDX 2026-12-18
           $rand = md5($methodid . bin2hex(random_bytes(32))); // Random enough, 32 chars
           // Ensure this never is over 100 chars. Use a dollar sign to indicate 'new method' IOK 2020-02-14
           // Reserve 8 chars to contain a : and an option index for Express Checkout IOK 2025-08-15
           // IOK 2025-08-14 "new" method is the current system; the legacy system has shipping method ids with different naming conventions. Again, to be deprecated. FIXME.
           $key = '$' . substr($methodid,0,58) . '$' . $rand;
           $vippsmethod = array();
           $vippsmethod['isDefault'] = @$method['default'] ? 'Y' :'N';
           $vippsmethod['priority'] = $method['priority'];

           $rate_id_map[$key] = $rate->get_id();

           // It seems woo actually computes rounding of prices and taxes *separately* when computing
           // shipping costs, but we can't really assume this (or that all plugins do this, and so on.)
           // Therefore we compute shipping cost with rounding *both ways* and choose the more expensive one -
           // this way we should reserve enough money to complete the order in all cases. IOK 2025-09-30
           $shippingcostA = sprintf("%.2F",wc_format_decimal($cost+$tax,''));
           $shippingcostB = sprintf("%.2F",wc_format_decimal($cost, '') + wc_format_decimal($tax,''));
           $shippingcost = max($shippingcostA, $shippingcostB);

           $vippsmethod['shippingCost'] = $shippingcost;
           $vippsmethod['shippingMethod'] = html_entity_decode($rate->get_label());
           $vippsmethod['shippingMethodId'] = $key;
           $vippsmethods[]=$vippsmethod;

           // Metadata and settings stored for later use for Checkout
           // and express checkout - basically, for each *key* have the corresponding object. IOK 2025-08-15
           // After formatting, store the rates on the order. The method instances are only used during formatting.
           // resolve_rate() retrieves the chosen rate during population. CDX 2026-12-18
           $ratemap[$key]=$rate;
           $methodmap[$key]=$shipping_method;
        }

        if (is_a(WC()->session, 'WC_Session')) {
            WC()->session->set('vipps_shipping_rate_id_map', $rate_id_map);
        } else {
            /* translators: order id */
            $vipps->log(sprintf(__('Could not store shipping rate id map in session for order %1$s, session was not ok', 'woo_vipps'), $order->get_id()), 'error');
        }


        // This then is the old Express Checkout format, which we have exposed in filters. IOK 2025-08-14
        $return = array('addressId'=>intval($addressid), 'orderId'=>$vippsorderid, 'shippingDetails'=>$vippsmethods);
        $return = apply_filters('woo_vipps_vipps_formatted_shipping_methods', $return); // Mostly for debugging

        // IOK 2021-11-16 Checkout uses a slightly different syntax and format.
        // IOK 2025-08-15 and new Express yet another slightly different format.
        // IOK 2025-08-15 pass the ratemap as a reference, so transforms can update them
        if ($hosted_formatter) {
            $return = $hosted_formatter($return, $ratemap, $methodmap, $order);
        } else { // New express format. LP 2025-05-26
            $return = $vipps->express_format_shipping_methods($return, $ratemap, $methodmap, $order);
            $return = $vipps->express_group_shipping_methods($return, $ratemap, $methodmap, $order);
            $return = apply_filters('woo_vipps_express_json_shipping_methods', $return, $order); // wat
        }

        list($storedmethods, $errormethods) = self::build_rate_table($ratemap, $has_free_shipping);
        foreach ($errormethods as $key) {
            $label = html_entity_decode($ratemap[$key]->get_label());
            $vipps->log(sprintf(__("Cannot use shipping method %2\$s in %1\$s %3\$s: the shipping method isn't serializable.", 'woo-vipps'), $vipps->get_payment_method_name(), $label, Vipps::ExpressCheckoutName()), 'error');
            $vipps->log($ratemap[$key], 'error');
        }

        if ($errormethods) {
            if ($hosted_formatter) {
                $return['shippingDetails'] = self::remove_failed_rates($return['shippingDetails'], $errormethods, true);
            } else {
                $return = self::remove_failed_rates($return, $errormethods, false);
            }
        }

        self::save_rate_table($order, $storedmethods);
        return $return;
    }

    // In certain situations the session may have no cart, which among other things makes it impossible for us to calculate shipping.
    // We must therefore reconstruct the cart as close to what it were before calculating shipping; and we must delete it afterwards
    // because it may not be correct wrt meta values and so forth. Based on cart-sessions "populate_cart_from_order" used in the "order again" path.
    // Returns "true" if cart is reconstructed from the order, else false.
    // IOK 2024-04-08
    private static function maybe_reconstruct_cart($vipps, $order_id) {
        if (!WC()->cart->is_empty()) return false;
        $vipps->log(sprintf(__("No cart, so will try to calculate shipping based on order contents for order %1\$d", 'woo-vipps'),   $order_id), 'error');
        try {
            $order = wc_get_order( $order_id );
            $cart = array();
            $inital_cart_size = 0;
            $order_items = $order->get_items();
            foreach ( $order_items as $item ) {
                $product_id     = (int) $item->get_product_id();
                $quantity       = $item->get_quantity();
                $variation_id   = (int) $item->get_variation_id();
                $variations     = array();
                $cart_item_data = array();
                $product        = $item->get_product();
                if ( ! $product ) {
                    continue;
                }
                if ( ! $variation_id && $product->is_type( 'variable' ) )  continue;
                // We ignore the out-of-stock rule here, it doesn't matter for shipping in this case IOK 2024-04-09
                foreach ( $item->get_meta_data() as $meta ) {
                    if ( taxonomy_is_product_attribute( $meta->key ) || meta_is_product_attribute( $meta->key, $meta->value, $product_id ) ) {
                        $variations[ $meta->key ] = $meta->value;
                    }
                }
                $cart_id          = WC()->cart->generate_cart_id( $product_id, $variation_id, $variations, $cart_item_data );
                $product_data     = wc_get_product( $variation_id ? $variation_id : $product_id );
                $cart[ $cart_id ] = array_merge(
                    $cart_item_data,
                    array(
                        'key'          => $cart_id,
                        'product_id'   => $product_id,
                        'variation_id' => $variation_id,
                        'variation'    => $variations,
                        'quantity'     => $quantity,
                        'data'         => $product_data,
                        'data_hash'    => wc_get_cart_item_data_hash( $product_data ),
                    )
                );

            }
            WC()->cart->set_cart_contents($cart);
            WC()->cart->calculate_totals();
            WC()->cart->set_session();
            return true;
        } catch (Exception $e) {
            $vipps->log(sprintf(__("Error regenerating cart from order %1\$d:  %2\$s", 'woo-vipps'), $order_id,   $e->getMessage()), 'error');
            return false;
        }
    }

    // Translate from the old to the new express format. LP 2025-05-26
    public static function express_format_shipping_methods ($return, &$ratemap, $methodmap, $order) {
        $translated = array();
        $currency = $order->get_currency();

        // First, we'll translate the legacy format originally used by express to the new one (that may
        // still be in use by filters etc), then add hooks to modify options and other new features.
        // IOK 2025-11-19
        foreach ($return['shippingDetails']  as $m) {
            $m2 = array();
            $options = [];

            $m2['isDefault'] = ($m['isDefault']=='Y') ? true : false;
            $m2['priority'] = $m['priority'];
            $m2['brand'] = 'OTHER'; // the default. This is replaced for certain brands. LP 2025-05-26
            $m2['type'] = 'OTHER'; // default, replaced for certain types. LP 2025-05-26

            $id = $m['shippingMethodId'];
            $rate = $ratemap[$id];
            $shipping_method = $methodmap[$id];

            if ($rate->method_id == 'pickup_location') {
                $m2['type'] = 'PICKUP_POINT';
            }

            // Each shipping method needs a list of options at this point.
            $options = [];


            // A rate can have a delivery time as a string in both Woo and Express
            $delivery_time = "";
            if (version_compare(WC_VERSION, '9.2.0', '>=')) {
                $delivery_time = $rate->get_delivery_time();
            }

            // And some rates have metadata, such as pickup locations (local_delivery).
            $meta = $rate->get_meta_data();
            // We can also support descriptions, in the "meta" field
            $description = $rate->get_description();

            $option = [];
            $option['priority'] = $m['priority'];
            $option['name'] = $m['shippingMethod'];
            $option['id'] = $id;
            $option['amount'] = [ 'value' => round(100*$m['shippingCost']), 'currency' => $currency ];
            if ($delivery_time) $option['estimatedDelivery'] = $delivery_time;
            if ($description) $option['meta'] = $description;
            $options[] = $option;

            if (isset($meta['brand'])) {
                $m2['brand'] = $meta['brand'];
            } else {
                // specialcase some known methods so they get brands, and put the label into the description
                if ($shipping_method && is_a($shipping_method, 'WC_Shipping_Method') && get_class($shipping_method) == 'WC_Shipping_Method_Bring_Pro') {
                    $m2['brand'] = "POSTEN";
                }
                $m2['brand'] = apply_filters('woo_vipps_shipping_method_brand', $m2['brand'],$shipping_method, $rate);
            }

            if ($m2['brand'] != "OTHER" && isset($meta['type'])) {
                $m2['type'] = apply_filters('woo_vipps_shipping_method_type', $meta['type'], $shipping_method, $rate);
            }
            $m2['options'] = $options;

            // Now allow custom code to modify both the rate (adding metadata, mostly) and the Vipps shipping method (probably adding
            // options, changing the brand etc) IOK 2025-11-19
            // For an example, see the express_add_pickup_location_options method. IOK 2025-11-19
            list ($rate, $m2) = apply_filters('woo_vipps_modify_express_checkout_rate', [$rate, $m2], $shipping_method, $rate, $order);
            $ratemap[$id] = $rate; // Modify the ratemaps copy with any new data here - ratemap is passed by reference IOK 2025-11-19

            $translated[] = $m2;
        }

        return $translated;
    }

    // Group certain shipping methods together in the new express format, into a group of options for one method (for example pickup locations). LP 2025-06-04
    // $order not used, will keep for now so to have a similar signature to express_format_shipping_methods, also it might be used in future change of this method. LP 2025-08-18
    public static function express_group_shipping_methods($methods, &$ratemap, $methodmap, $order) {
        if (!$methods) return $methods;
        $grouped = [];
        $maybe_groupable_methods = $methods;
        while (!empty($maybe_groupable_methods)) {
            $first = array_shift($maybe_groupable_methods);
            $first_id = preg_replace("!:.+$!", "",  $first['options'][0]['id']); // strip option index from 'augmented' methods.
            $first_rate = $ratemap[$first_id];
            $first_method = $methodmap[$first_id];

            $rest = [];
            foreach ($maybe_groupable_methods as $candidate) {
                $candidate_id = preg_replace("!:.+$!", "",  $candidate['options'][0]['id']); // strip option index from 'augmented' methods.
                $candidate_rate = $ratemap[$candidate_id];
                $candidate_method = $methodmap[$candidate_id];

                // By default, we will group all rates that are pickup_location-s. LP 2025-08-18
                $is_pickup = $first_rate->method_id === $candidate_rate->method_id && $first_rate->method_id === 'pickup_location';
                $should_group = apply_filters('woo_vipps_express_should_group_shipping_methods', $is_pickup, $first_rate, $first_method, $candidate_rate, $candidate_method);

                if ($should_group) {
                    $first_options = $first['options'];
                    $second_options = $candidate['options'];

                    $first['options'] = array_merge($first_options, $second_options);

                    // Reset default-ness and priority to the highest value from the merged methods.
                    if ($candidate['isDefault']) $first['isDefault'] = true;
                    if ($candidate['priority'] < $first['priority']) $first['priority'] = $candidate['priority'];

                } else {
                    $rest[] = $candidate;
                }

            }
            $grouped[] = $first;

            // Start over again with the ones who weren't grouped to the first method of the list. LP 2025-08-18
            $maybe_groupable_methods = $rest;
        }

        return $grouped;
    }

    // This adds extra options for express checkout shipping rates that implement the 'woo_vipps_shipping_method_pickup_points' filter,
    // making these into groups with a dropdown for the exact shipping location as separate options.
    // This will create multiple pointers to the same shipping rate, which will be extended with a metadata field containing the pickup point.
    // That is, this is *not* for local_pickup, but for legacy local pickup and other shipping methods that have the same rate price, but
    // allows the user to select a location. IOK 2025-08-15
    public static function add_pickup_location_options ( $data, $shipping_method, $rate, $order) {
        list ($rate, $m2) = $data;
        $pickup_points = apply_filters('woo_vipps_shipping_method_pickup_points', [], $rate, $shipping_method, $order);
        if (empty($pickup_points)) return $data;
        if (count($m2['options'])>1) return $data;

        $index = 0;
        $pickup_point_table = [];
        $option = $m2['options'][0];
        $id = $option['id'];

        foreach($pickup_points as $point) {
            $index++; // Start at 1
            $entry = $option; // This is a copy in PHP

            $addr = [];
            foreach(['name', 'address', 'postalCode', 'city', 'country'] as $key) {
                $v = trim($point[$key]);
                if (!empty($v)) $addr[$key] = $v;
            }
            // To avoid confusion, force the keys to be strings. IOK 2025-08-15
            $pickup_point_table["i".$index] = $addr;

            // This is for display in the App only IOK 2025-08-15
            $description = join(", ", array_values($addr));
            $description = trim(apply_filters('woo_vipps_shipping_option_meta', trim($description, " ,"), $rate, $shipping_method, $order));
            if ($description) $entry['meta'] = $description;

            // IOK 2025-06-04 Since we are here mapping several Express rates to a single Woo rate,
            // we need to add a suffix, which is removed in resolve_rate().
            $entry['id'] = $id . ":" . $index;
            $entry['name'] = $point['name'];
            $options[] = $entry;
        }
        // If we have pickup points added, then store them in a table in the rate itself. We'll strip that value when applying the selection. IOK 2025-08-15, CDX 2026-12-18
        // This gets stored in the orders ratemap on return. IOK 2025-11-19
        if (!empty($pickup_point_table)) {
            $rate->add_meta_data('_vipps_pickupPoints', $pickup_point_table);
        }
        $m2['options'] = $options;
        $m2['type'] = 'PICKUP_POINT';

        return [$rate, $m2];
    }

    // Based on either a logged-in user, or the stores' default address, get the address to use when using
    // the Express Checkout static shipping feature
    // This is neccessary because WC()->customer->set_shipping_address_to_base() only sets country and state.
    // IOK 2020-03-18
    public static function get_static_shipping_address_data () {
        // This is the format used by the Vipps callback, we are going to mimic this.
        // IOK 2025-05-08 now also using the format used by Checkout in addition to Express. -- streetAddress, postalCode, region
        $defaultdata = array('addressId'=>0, "addressLine1"=>"", "addressLine2"=>"", "streetAddress"=>"", "country"=>"NO", "city"=>"", "postalCode"=>"", "postCode"=>"", "addressType"=>"Home");
        // IOK 2025-08-14 previously this used the customers' address if logged in or available, but that I think was a mistake - since this is intended to be static, ensure we use the base address only.
        $countries=new WC_Countries();
        $defaultdata['country'] = $countries->get_base_country();
        $defaultdata['city'] = $countries->get_base_city();
        $defaultdata['region'] = $countries->get_base_city();
        $defaultdata['postalCode'] = $countries->get_base_postcode();
        $defaultdata['postCode'] =   $countries->get_base_postcode();
        $defaultdata['streetAddress'] = $countries->get_base_address();
        $defaultdata['addressLine1'] = $countries->get_base_address();
        return $defaultdata;
    }

    // This calculates and adds static shipping info to a partial order for express checkout if merchant has enabled this. IOK 2020-03-19
    // Made visible for consistency with add_static_shipping. IOK 2021-10-22
    public static function maybe_add_static_shipping($vipps, $gw, $orderid, $ischeckout=false) {
        $key = $ischeckout ? 'enablestaticshipping_checkout' :  'enablestaticshipping';
        $ok = $gw->get_option($key) == 'yes';
        $ok = apply_filters('woo_vipps_enable_static_shipping', $ok, $orderid);
        if ($ok) {
            return $vipps->add_static_shipping($gw, $orderid, $ischeckout);
        }
    }

    // And this function adds static shipping no matter what. It may need to be used in plugins, hence visible. IOK 2021-10-22
    public static function add_static_shipping ($vipps, $gw, $orderid, $ischeckout=false) {
        $order = wc_get_order($orderid);
        $prefix  = $gw->get_orderprefix();
        $vippsorderid =  apply_filters('woo_vipps_orderid', $prefix.$orderid, $prefix, $order);
        $addressinfo = $vipps->get_static_shipping_address_data();

        // Both Checkout and new Express Checkout supports LocalPickup, so add it (it is normally only present for Gutenberg checkout)
        // Add special shipping methods (LocalPickup etc);
        $vipps->load_extra_shipping_methods($order, $addressinfo, $ischeckout);

        $options = $vipps->vipps_shipping_details_callback_handler($order, $addressinfo,$vippsorderid, $ischeckout);

        if ($options) {
            $order->update_meta_data('_vipps_static_shipping', $options);
            $order->save();
        }
    }

    // Support local pickup. This is normally only registered when the Gutenberg Checkout block is either on the
    // 'checkout-page' or in some template; but that's not nececssarily the case if Vipps Checkout is active.
    // Supported also in express checkout. 2026-02-25
    // We'll add this if admin has stored *any* pickup locations at any point. IOK 2026-02-25
    // Afterwards, we need to post-process this, because *each* location gets a different rate. See the VippsCheckout class.
    public static function maybe_load_pickup_locations () {
        $locations = get_option('pickup_location_pickup_locations', array());
        if (!empty($locations) && class_exists('Automattic\WooCommerce\Blocks\Shipping\PickupLocation')) {
            $ok = wc()->shipping->register_shipping_method( new Automattic\WooCommerce\Blocks\Shipping\PickupLocation() );
        }
    }

    // Checkout and Express Checkout allows loading specific kinds of shipping methods with non-standard APIs, such as PickupLocations. IOK 2025-05-08
    // Must be called *early*. IOK 2025-05-08. Called in callback methods, and if using static shipping, in the 'start session' callback.
    public static function load_extra_shipping_methods($order, $addressdata, $ischeckout=false) {
        // If we need to add more shipping methods *before* the shipping callback starts, it must be done before we load the session. IOK 2025-05-06
        add_action('woocommerce_load_shipping_methods', function () use ($order, $addressdata) {
            // Previously we loaded PickupLocations here; we now do that if any are defined at all. The old custom filter still runs though,
            // and last. IOK 2026-02-25
            do_action('woo_vipps_express_load_shipping_methods', $order, $addressdata);
        }, 99);
    }

    // IOK 2020-02-13 This method implements the *old* style of providing shipping methods to Vipps Express Checkout.
    // It is 'stateless' in that it doesn't need to serialize shipping methods or anything like that - but precisely because of this,
    // metadata isn't possible to provide, and it reqires to send VAT separately coded into the shipping method ID which is pretty
    // clumsy. This method will currently only be used if a merchant has overridden the 'woo_vipps_shipping_methods' filter and hasn't chosen
    // the setting that overrides this.
    public static function legacy_shipping_callback_handler ($shipping_methods, $chosen, $addressid, $vippsorderid, $order, $acart) {
        do_action('woo_vipps_legacy_shipping_methods', $order); // This will probably be mostly for debugging.

        // If no shipping is required (for virtual products, say) ensure we send *something* back IOK 2018-09-20
        if (!$acart->needs_shipping()) {
            $methods = array(array('isDefault'=>'Y','priority'=>'0','shippingCost'=>'0.00','shippingMethod'=>__('No shipping required','woo-vipps'),'shippingMethodId'=>'Free:Free;0'));
            $return = array('addressId'=>intval($addressid), 'orderId'=>$vippsorderid, 'shippingDetails'=>$methods);
            return $return;
        }

        $free = 0;
        $defaultset = 0;
        $methods = array();
        foreach ($shipping_methods as  $rate) {
            $method = array();
            $method['priority'] = 0;
            $tax  = $rate->get_shipping_tax() ?: 0;
            $cost = $rate->get_cost() ?: 0;

            $method['shippingCost'] = sprintf("%.2F",wc_format_decimal($cost+$tax,''));
            $method['shippingMethod'] = html_entity_decode($rate->get_label());
            // We may not really need the tax stashed here, but just to be sure.
            $method['shippingMethodId'] = $rate->get_id() . ";" . $tax;
            $methods[]= $method;

            // If we qualify for free shipping, make it the default. Thanks to Emely Bakke for reporting. IOK 2019-11-15
            if (preg_match("!^free_shipping!",$rate->get_id())) {
                $free=1;
                $defaultset=1;
                $chosen = $rate->get_id();
            }
        }
        usort($methods, function($method1, $method2) {
                return $method1['shippingCost'] - $method2['shippingCost'];
                });
        $priority=0;
        foreach($methods as &$method) {
            $rateid = explode(";",$method['shippingMethodId'],2);
            if (!empty($rateid) && $rateid[0] == $chosen) {
                $defaultset=1;
                $method['isDefault'] = 'Y';
            } else {
                $method['isDefault'] = 'N';
            }
            $method['priority']=$priority;
            $priority++;
        }
        // If we don't have free shipping, select the first (cheapest) option, unless that is 'local pickup'. IOK 2019-11-26
        // Or pickup_location, same thing. IOK 2025-05-07
        if(!$defaultset && !empty($methods)) {
            foreach($methods as &$method) {
                if (!preg_match("!^(local_pickup|pickup_location)!",$method['shippingMethodId'])) {
                    $defaultset=1;
                    $method['isDefault'] = 'Y';
                    break;
                }
            }
        }
        // Or the first if we stil have no default method.
        if (!$defaultset &&!empty($methods)) {
            $methods[0]['isDefault'] = 'Y';
        }

        $return = array('addressId'=>intval($addressid), 'orderId'=>$vippsorderid, 'shippingDetails'=>$methods);
        $return = apply_filters('woo_vipps_shipping_methods', $return,$order,$acart);

        return $return;
    }

    public static function get_rate_table($order) {
        return $order->get_meta(self::RATE_TABLE);
    }

    public static function save_rate_table($order, $table) {
        $order->update_meta_data(self::RATE_TABLE, $table);
        $order->save_meta_data();
    }

    public static function had_free_shipping($table) {
        return $table['_meta_has_free_shipping'] ?? false;
    }

    /**
     * Prepare the order's rate table and return it alongside the IDs that
     * failed serialization. Keep each Woo rate intact so carrier-specific
     * metadata survives the round trip through Vipps.
     * CDX 2026-12-18
     */
    public static function build_rate_table($ratemap, $has_free_shipping) {
        // We need to store the WC_Shipping_Rate objects with all its meta data in the database until return from Vipps. IOK 2020-02-17
        $storedmethods = array();
        $errormethods = array();
        foreach($ratemap as $key => $rate) {
            $serialized = '';
            try {
                // We use serialize here instead of json_encode because we need the object back.
                // we base64-encode the serialized object, because it is to be stored in a database in a text field. IOK 2025-12-12
                $raw = @serialize($rate);
                $serialized = $raw ? @base64_encode($raw) : null;
                if (!$serialized) {
                    throw new Exception("Could not serialize rate $key");
                }
                // Retrieve these precalculated rates on return from Vipps IOK 2020-02-14
                $storedmethods[$key] = $serialized;
            } catch (Exception $e) {
                $errormethods[] = $key;
            }
        }

        // We'll also store whether or not this set of rates include free shipping in some way. IOK 2025-09-16
        $storedmethods['_meta_has_free_shipping'] = $has_free_shipping;
        $storedmethods['_is_base64'] = true;

        return [$storedmethods, $errormethods];
    }

    // A pickup selection also supplies pickupPoint for the order and shipping line. CDX 2026-12-14
    /**
     * Recover the quoted Woo rate from the selected shippingMethodId.
     * Legacy IDs use the details supplied with the selection. For stored rates,
     * a suffix can select a pickup point, which is copied back into $shipping.
     * The caller handles a missing or unreadable rate.
     * CDX 2026-12-18
     */
    public static function resolve_rate($gateway, $order, &$shipping) {
        $method = $shipping['shippingMethodId'];
        if (substr($method, 0, 1) != '$') {
            // This is the old way of adding shipping. We should probably deprecate this sometime soon. IOK 2026-01-28
            return self::get_legacy_express_checkout_shipping_rate($shipping);
        }

        $shipping_rate = null;
        // Strip suffixes if we have several Express rates mapping to the same Woo rate (eg. for Posten). IOK 2025-05-04
        $matches = [];
        preg_match("!^(?P<key>[^:]+):?(?P<option_index>.+)?$!", $method, $matches);
        $key = $matches['key'] ?? "";
        $option_index = intval(trim($matches['option_index'] ?? "")); // 0 is never an index
        $shipping_table = self::get_rate_table($order);
        $is_base64 = $shipping_table ? ( $shipping_table['_is_base64'] ?? false) : false;

        if (is_array($shipping_table) && isset($shipping_table[$key])) {
            $decoded = $is_base64 ? @base64_decode($shipping_table[$key]) : $shipping_table[$key];

            // Shop managers can edit order metadata. Limit the classes PHP may instantiate when reading a rate. IOK 2026-09-18, CDX 2026-12-18
            $allowed_classes = apply_filters('woo_vipps_express_checkout_allowed_shipping_classes', [WC_Shipping_Rate::class, \stdClass::class]);
            $shipping_rate = $decoded ? @unserialize($decoded, ['allowed_classes' => $allowed_classes]) : null;
            $shipping_rate = is_a($shipping_rate,'WC_Shipping_Rate') ? $shipping_rate : null;

            if (!$shipping_rate) {
                $gateway->log(sprintf(__("%1\$s: Could not deserialize the chosen shipping method %2\$s for order %3\$d", 'woo-vipps'), Vipps::ExpressCheckoutName(), $method, $order->get_id()), 'error');
                $gateway->log(sprintf(__("Serialized data was %1\$s", 'woo-vipps'), $decoded),  'error');
            } else {
                // Special-case the Woo pickup location methods. IOK 2026-01-28
                if ($option_index) {
                   $meta = $shipping_rate->get_meta_data();
                   $option_table = $meta['_vipps_pickupPoints'] ?? [];
                   // force string table IOK 2025-08-15
                   $point =  $option_table["i".$option_index] ?? "";
                   if ($point) {
                       $shipping['pickupPoint'] = $point;
                   }
                   $shipping_rate->add_meta_data('_vipps_pickupPoints', null);
                }
                // Empty this when done, but not if there was an error - let the merchant be able to debug. IOK 2020-02-14
                $order->update_meta_data(self::RATE_TABLE, null);
            }
        }
        return $shipping_rate;
    }

    // Previously, shipping rates were added by creating them here with metadata packed into the shippingMethodId. This is from 1.4.0 only
    // used when the woo_vipps_shipping_methods filter has been overriden by the merchant. IOK 2020-02-14
    private static function get_legacy_express_checkout_shipping_rate($shipping) {
        $method = $shipping['shippingMethodId'];
        list ($rate,$tax) = explode(";",$method);
        // The method ID is encoded in the rate ID but we apparently must still send it to the WC_Shipping_Rate constructor. IOK 2018-06-01
        // Unfortunately, Vipps won't accept long enought 'shipingMethodId' for us to actually stash all the information we need. IOK 2018-06-01
        list ($method,$product) = explode(":",$rate);
        $tax = wc_format_decimal($tax,'');
        $label = $shipping['shippingMethod'];
        $cost = wc_format_decimal($shipping['shippingCost'],''); // This is inclusive of tax
        $costExTax= wc_format_decimal($cost-$tax,'');
        $shipping_rate = new WC_Shipping_Rate($rate,$label,$costExTax,array(array('total'=>$tax)), $method, $product);
        $shipping_rate = apply_filters('woo_vipps_express_checkout_shipping_rate',$shipping_rate,$costExTax,$tax,$method,$product);
        return $shipping_rate;
    }

    // Hosted offers are flat. An Express group can mix several rates, each with pickup suffixes. CDX 2026-12-14
    private static function remove_failed_rates($methods, $failed_ids, $hosted) {
        $failed = array_fill_keys($failed_ids, true);
        $available = static function ($option) use ($failed) {
            $id = preg_replace('!:\d+$!', '', $option['id']);
            return !isset($failed[$id]);
        };

        $remaining = [];
        $has_default = false;
        foreach ($methods as $method) {
            if ($hosted) {
                if (!$available($method)) continue;
            } else {
                $method['options'] = array_values(array_filter($method['options'], $available));
                if (!$method['options']) continue;
            }
            if (!empty($method['isDefault'])) $has_default = true;
            $remaining[] = $method;
        }
        if ($remaining && !$has_default) $remaining[0]['isDefault'] = true;
        return $remaining;
    }

    // The gateway has saved the address and set the Woo customer location for VAT. Pass any
    // resolved pickup point back to the final shipping hook. CDX 2026-12-15
    /**
     * Add the selected rate and its tax to the saved base amount once.
     * Reuse a line left by an interrupted attempt. On an address-only order
     * there may be no line to add. VippsExpress still has to finish customer
     * assignment and run the order hook before marking the order populated.
     * CDX 2026-12-18
     */
    public static function apply_shipping_line($gateway, $order, &$shipping, $alldata) {
        // We may need the order total early on, so start with that
        $ordertotal = $order->get_total() ?: 0;

        // The item can survive an interrupted order save. Reuse it and the original total on retry. CDX 2026-12-14
        $it = null;
        foreach ($order->get_items('shipping') as $line) {
            $base = $line->get_meta('_vipps_shipping_base_total');
            if (is_numeric($base)) {
                $it = $line;
                $ordertotal = $base;
                break;
            }
        }

        $vipps_reserved = $alldata['paymentDetails']['amount']['value'] ?? null;
        // i dont expect order total to ever be greater than vipps reserved total here, so i dont use abs(). LP 2026-01-28
        $diff_reserved_ordertotal = is_numeric($vipps_reserved) ? ($vipps_reserved / 100 - $ordertotal) : 0;

        // Now do shipping, if it exists IOK 2021-09-02
        $method = isset($shipping['shippingMethodId']) ? $shipping['shippingMethodId'] : false;

        // We will add a shipping rate either if there has been passed a shipping method; or if this
        // is an order that needs shipping and the amount reserved at vipps is greater than the order total
        // (with a bit of tolerance for rounding errors). If we *don't* have a shipping method but we know
        // we need a shipping rate; this is an error condition that the merchant needs  to resolve. We'll add a fake
        // 'Unknown' rate to ensure we capture the right amount and add this fact to the order log. Code by LP, comment by IOK 2026-01-28
        $needs_shipping = $method || $order->get_meta('_vipps_needs_shipping');
        $tol = 0.01;
        $has_shipping = $method || $diff_reserved_ordertotal > $tol;

        $line_saved = $it && $order->get_meta('_vipps_shipping_line_saved');
        if (!$line_saved && ($it || ($needs_shipping && $has_shipping))) {
            $shipping_rate=null;

            // Try to find the shipping rate. LP 2026-01-28
            if ($method) {
                $shipping_rate = self::resolve_rate($gateway, $order, $shipping);
                self::apply_delivery_details($order, $shipping_rate, $shipping);
            }

            // We know we need a shipping rate, and what its price has to be, so ensure we have one by making one up if missing. LP 2026-01-28
            if (!$shipping_rate) {
                $shipping_rate = self::unknown_rate($gateway, $order, $method, $diff_reserved_ordertotal);
            }

            $shipping_rate = apply_filters('woo_vipps_express_checkout_final_shipping_rate', $shipping_rate, $order, $shipping);
            self::apply_dynamic_cost($order, $shipping_rate, $ordertotal);

            if (!$it) {
                $it = new WC_Order_Item_Shipping();
                $it->set_shipping_rate($shipping_rate);
                $it->set_order_id( $order->get_id() );
                // This should actually have been done by the "set_shipping_rate" call above, but as of 3.9.2 at least, this does not work.
                // Therefore, do it manually/forcefully IOK 2020-02-17
                foreach($shipping_rate->get_meta_data() as $key => $value) {
                    $it->add_meta_data($key,$value,true);
                }
                $it->add_meta_data('_vipps_shipping_base_total', $ordertotal, true);
                $it->save();

                $order->add_item($it);
            }

            $total_shipping = $it->get_total() ?: 0;
            $total_shipping_tax = $it->get_total_tax() ?: 0;

            // Try to avoid calculate_totals, because this will recalculate shipping _without checking if the rate
            // in question actually should use tax_. Therefore we will just add the pre-calculated values, so that the
            // value reserved at Vipps and the order total is the same. IOK 2022-10-03
            // Use Woo's shipping item tax total here. If the displayed VAT differs,
            // check whether "Prices entered with tax" is set to Yes and "Round tax at
            // subtotal level, instead of rounding per line" is unchecked. Even when
            // shipping is entered without VAT, Woo uses the PRODUCT price setting
            // to choose how to round shipping VAT. With those settings, Woo versions
            // before 11.5 default to rounding exact halves down, so 47.50 NOK at 25%
            // gives 11.875 NOK in VAT, stored as a tax total of 11.87 but displayed as 11.88.
            // Refunding the displayed shipping amount can then leave only 0.99 NOK
            // to refund on a 1 NOK item, below the Vipps minimum. Keep the higher
            // shipping quote for authorization. We release any surplus after capture. CDX 2026-12-17
            $order->set_shipping_total($total_shipping);
            $order->set_shipping_tax($total_shipping_tax);

            $order->set_total($ordertotal + $total_shipping + $total_shipping_tax);
            $order->update_taxes(); // Necessary for the admin view only; does not recalculate order.

            // Add an early hook for Checkout orders with special shipping methods
            $metadata = $shipping_rate->get_meta_data();
            if (isset($metadata['type'])) {
                do_action('woo_vipps_checkout_special_shipping_method', $order, $shipping_rate, $metadata['type']);
            }

            // A later customer or extension failure must not repeat the shipping charge or special method hook. CDX 2026-12-14
            $order->update_meta_data('_vipps_shipping_line_saved', true);
            $order->save();
            // NB: WE DO NOT CALL CALCULATE TOTALS!
            // THIS WILL CALCULATE SHIPPING FOR TAX IF THERE IS A TAX RATE FOR THE GIVEN AREA WITH THE 'shipping' PROPERTY CHECKED - EVEN IF THE SHIPPING RATE IT SELF IS NOT THUS CONFIGURED.
            // Same thing happens when using the "recalculate" button in the backend
            // This will *only* affect users that choose "No tax" for the shipping rates themselves, which is mostly just wrong, but we want to ensure consistency here since this is hard
            // to debug.
            // $order->calculate_totals(true);
        }
    }

    private static function apply_delivery_details($order, $shipping_rate, $shipping) {
        // Possible extra metadata from Checkout IOK 2023-01-17
        // Store in the order, but also in the shipping rate so it will be visible in the order screen
        // along with the shipping ragte
        if (isset($shipping['pickupPoint'])) {
            $order->update_meta_data('vipps_checkout_pickupPoint', $shipping['pickupPoint']);
            if ($shipping_rate) {
                $pp = $shipping['pickupPoint'];
                $addr = [];
                foreach(['address', 'postalCode', 'city', 'country'] as $key) {
                    $v = trim($pp[$key]);
                    if (!empty($v)) $addr[] = trim($pp[$key]);
                }

                $shipping_rate->add_meta_data('pickup_location', $pp['name']);
                $shipping_rate->add_meta_data('pickup_address', join(", ", $addr));
                $shipping_rate->add_meta_data('pickup_details', ""); // Not supported by the API unfortunately. IOK 2025-06-07
            }
        }
        if (isset($shipping['timeslot'])) {
            $order->update_meta_data('vipps_checkout_timeslot', $shipping['timeslot']);
            if ($shipping_rate) {
                $pp = $shipping['timeslot'];
                $slot = "";
                $slot .= sprintf(__("Date: %s", 'woo-vipps'), ($pp['date'] ?? ""));
                $slot .= " " . sprintf(__("Start: %s", 'woo-vipps'), ($pp['start'] ?? ""));
                $slot .= " " . sprintf(__("End: %s", 'woo-vipps'), ($pp['end'] ?? ""));
                $shipping_rate->add_meta_data('vipps_delivery_timeslot', $slot);
                $shipping_rate->add_meta_data('vipps_delivery_timeslot_id', $pp['id']);
            }
        }
    }

    private static function unknown_rate($gateway, $order, $method, $diff_reserved_ordertotal) {
        $shipping_rate = new WC_Shipping_Rate(
                'UNKNOWN',
                sprintf(__('Unknown shipping: please check the shipping details at %1$s', 'woo-vipps'), Vipps::CompanyName()),
                $diff_reserved_ordertotal,
                [],
                'UNKNOWN',
                0,
                );
        $shipping_rate = apply_filters('woo_vipps_unknown_shipping_rate_dummy', $shipping_rate, $order);

        // Add an error log for the merchants to quote to us.
        $msg = sprintf(__("%1\$s Could not retrieve any shipping rate for this order, with method %2\$s",'woo-vipps'), $gateway->get_payment_method_name(), $method) . " " .  $order->get_id();
        $order->add_order_note($msg);
        $gateway->log($msg,  'warning');
        return $shipping_rate;
    }

    private static function apply_dynamic_cost($order, $shipping_rate, $ordertotal) {
        // Recover the Shipping Method class
        $methods_classes = WC()->shipping->get_shipping_method_class_names();
        $methodclass = $methods_classes[$shipping_rate->get_method_id()] ?? null;
        $shipping_method = $methodclass ? new $methodclass($shipping_rate->get_instance_id()) : null;
        $is_vipps_checkout_shipping = $shipping_method && is_a($shipping_method, 'VippsCheckout_Shipping_Method');

        // Some Checkout-specific shipping methods calculate the cost in the Vipps window.
        if ($is_vipps_checkout_shipping && $shipping_method->dynamic_cost) {
            $vippsamount = intval($order->get_meta('_vipps_amount'));
            $shipping_tax_rate = floatval($order->get_meta('_vipps_shipping_tax_rates'));
            $compareamount = $ordertotal * 100;
            $amountdiff = $vippsamount-$compareamount; // this is the *actual* shipping cost at this point
            $diffnotax = ($amountdiff / (100 + $shipping_tax_rate)); // Adjusted to correct values actually
            $difftax = WC_Tax::round($amountdiff/100 - $diffnotax);
            $actual = $amountdiff/100 - $difftax;

            $shipping_rate->set_cost($actual);
            $shipping_rate->set_taxes( [ 1 => $difftax] );
        }
    }

    // Getting shipping methods/costs for a given order to Vipps for express checkout
    public static function vipps_shipping_details_callback($vipps) {
        Vipps::nocache();

        $raw_post = @file_get_contents( 'php://input' );
        $result = @json_decode($raw_post,true);

        if (!$result) {
           if (empty(trim($raw_post))) {
               status_header(400, "Empty address info");
               print "No address";
           } else {
               status_header(400, "Invalid JSON");
               print "Invalid JSON";
           }
           $error = json_last_error_msg();
           $vipps->log(sprintf(__("Error getting customer data in the %1\$s shipping details callback: %2\$s",'woo-vipps'), $vipps->get_payment_method_name(), $error));
           $vipps->log(__("Raw input was ", 'woo-vipps'));
           $vipps->log($raw_post);
           exit();
        }

        // IOK 2025-08-15 Express Checkout (now) passes the reference/order-id in the data, but Checkout passes it in the URL, which we
        // capture in a callback= parameter added at the end. Format is
        //  '/v3/checkout/woodigitalt4780/shippingDetails'
        $vippsorderid = "";
        $callback = sanitize_text_field($_REQUEST['callback'] ?? "");
        do_action('woo_vipps_shipping_details_callback', $result,$raw_post,$callback); // This is for debugging. IOK 2025-08-15

        if ($callback) {
            $data = array_reverse(explode("/",$callback));
            $vippsorderid = !empty($data) ? ($data[1] ?? "") : ""; // Second element - callback is  /v3/checkout/woodigitalt4780/shippingDetails
        } elseif (isset($result['reference'])) {
            $vippsorderid = $result['reference'];
        }

        $orderid = intval($_REQUEST['id'] ?? 0);
        if (!$orderid) {
            status_header(404, "Unknown order");
            print "Unknown order";
            $vipps->log(sprintf(__('Could not find %1$s order with id:', 'woo-vipps'), $vipps->get_payment_method_name()) . " " . $vippsorderid . "\n" . __('Callback was:', 'woo-vipps') . " " . $callback, 'error');
            exit();
        }

        // This is for debugging sites where shipping handling fails because of blocks etc IOK 2026-01-15
        $vipps->log(sprintf(__("Received shipping callback for order %d", 'woo-vipps'), $orderid));

        do_action('woo_vipps_shipping_details_callback_order', $orderid, $vippsorderid);

        $order = wc_get_order($orderid);
        if (!$order) {
            status_header(404, "Unknown order");
            print "Unknown order";
            $vipps->log(__('Could not find Woo order with id:', 'woo-vipps') . " " . $orderid, 'error');
            exit();
        }
        if (!Vipps::is_vipps_order($order)) {
            status_header(400, "Invalid order");
            print "Invalid order";
            $vipps->log(__('Invalid order for shipping callback:', 'woo-vipps') . " " . $orderid, 'error');
            exit();
        }
        // a small bit of security
        if (!$order->get_meta('_vipps_authtoken') || (!wp_check_password($_REQUEST['tk'], $order->get_meta('_vipps_authtoken')))) {
            status_header(403, "Wrong auth");
            print "Wrong auth";
            $vipps->log("Wrong authtoken on shipping details callback", 'error');
            exit();
        }
        if ($vippsorderid != $order->get_meta('_vipps_orderid')) {
            status_header(400, "Invalid order id");
            print "Invalid order id";
            $vipps->log(sprintf(__("Wrong %1\$s Orderid on shipping details callback", 'woo-vipps'), $vipps->get_payment_method_name()), 'warning');
            exit();
        }

        // If we are doing this for Checkout after version 3, communicate to any shipping methods with
        // special support for Checkout that this is in fact happening. IOK 2023-01-19
        // This needs to be done before "calculate totals".
        // Moved from "vipps_shipping_details_callback_handler" because we need it before restoring sessions. IOK 2025-05-06
        $ischeckout = $order->get_meta('_vipps_checkout');

        $vipps->callback_restore_session($orderid);

        // If we need to add more shipping methods *before* the shipping callback starts, it must be done before we load the session. IOK 2025-05-06
        // here we will add support for PickupLocations. Also called for static shipping.
        // IOK 2025-08-14 now also supported for Express Checkout
        $vipps->load_extra_shipping_methods($order, $result, $ischeckout);

        $return = $vipps->vipps_shipping_details_callback_handler($order, $result,$vippsorderid, $ischeckout);

        // Express checkout wants the data wrapped in a object with a 'groups' attribute, Checkout wants thing unwrapped.
        // Dispatch on the known type. IOK 2025-08-15
        if ($ischeckout) {
           $return = $return['shippingDetails'];
        } else {
            // Note that this is of course different from both Checkout and static shipping.
           $return = [ "groups" => $return ];
        }

        $json = json_encode($return);

        header("Content-type: application/json; charset=UTF-8");
        print $json;
        // Just to be sure, save any changes made to the session by plugins/hooks IOK 2019-10-22
        if (is_a(WC()->session, 'WC_Session_Handler')) WC()->session->save_data();
        exit();
    }

    // If local pickup has been added to express/checkout by filters, add this to emails/confirmation pages. IOK 2025-08-15
    public static function display_pickup_location($shipping, $order, $tax_display) {
        if (!is_a($order, 'WC_Order')) return $shipping;
        if (! Vipps::is_vipps_order($order)) return $shipping;
        $shipping_method = current( $order->get_shipping_methods() );

        if (empty($shipping_method))  return $shipping;

        // Handled by Woo Central IOK 2025-08-15
        if ('pickup_location' == $shipping_method->get_method_id()) {
            return $shipping;
        }

        $details         = trim($shipping_method->get_meta( 'pickup_details' ));
        $location        = trim($shipping_method->get_meta( 'pickup_location' ));
        $address         = trim($shipping_method->get_meta( 'pickup_address' ));

        if (!empty($location) || !empty($address)) {
           $shipping .= "<br><strong>" .  __( 'Pickup location', 'woocommerce' ) . ":</strong>";
        }
        if (!empty($location))  $shipping .= esc_html($location);
        if (!empty($address)) $shipping .= "<br>" . esc_html($address);
        if (!empty($details)) $shipping .= "<br><small>" . esc_html($details) . "</small>";

        return $shipping;
    }
}
