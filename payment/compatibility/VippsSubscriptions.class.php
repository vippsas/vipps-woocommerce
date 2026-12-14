<?php
/*
This file is part of the plugin Pay with Vipps and MobilePay for WooCommerce
Copyright (c) 2019 WP-Hosting AS

MIT License

Copyright (c) 2019 WP-Hosting AS

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
*/
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

class VippsSubscriptions {
    // Anti-support for WooCommerce subscriptions; but allow turning it off using an (advanced) setting or filter. IOK 2021-10-26
    // Turn off on "pay for order" too
    public static function is_available($ok) {
        $paying_for_order = absint( get_query_var( 'order-pay' ) );
        if (WC_Subscriptions_Cart::cart_contains_subscription()) {
            $ok = false;
        }
        if (function_exists('wcs_cart_contains_renewal') && wcs_cart_contains_renewal()) {
            $ok = false;
        }
        if ($paying_for_order && class_exists('WC_Subscriptions_Product')) {
            $order = wc_get_order($paying_for_order);
            if (is_a($order,'WC_Order')) {
                foreach ( $order->get_items() as $item_id => $item ) {
                    if (is_a($item, 'WC_Order_Item_Product')) {
                        $prod = $item->get_product();
                        if (is_a($prod, 'WC_Product')) {
                            if (WC_Subscriptions_Product::is_subscription($prod)) {
                                $ok = false; break;
                            }
                        }
                    }
                }
            }
        }
        return apply_filters('woo_vipps_support_subscription_cart', $ok);
    }
}
