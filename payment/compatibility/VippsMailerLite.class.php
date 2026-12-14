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

class VippsMailerLite {
    public static function register_hooks() {
        // If checkout is active, don't support saving "lost carts"
        add_filter('option_mailerlite_disable_checkout_sync', [self::class, 'disable_sync'], 10, 2);

        $checkout = MailerLite\Includes\Classes\Settings\MailerLiteSettings::getInstance()->getMlOption('checkout', 'no');
        if ($checkout == 'yes') {
            add_filter('woo_vipps_checkout_consent_query', [self::class, 'consent_label']);
            add_action('woo_vipps_set_order_shipping_details', [self::class, 'record_consent']);
            add_action('woo_vipps_before_thankyou', [self::class, 'process_subscription'], 10, 2);
        }
    }

    public static function disable_sync($value, $option) {
        return 1;
    }

    public static function consent_label($text) {
        return MailerLite\Includes\Classes\Settings\MailerLiteSettings::getInstance()->getMlOption('checkout_label');
    }

    public static function record_consent($order) {
        if (class_exists('MailerLite\Includes\Classes\Process\OrderProcess')) {
            $consent = intval($order->get_meta('_vipps_custom_consent_provided'));
            if ($consent) {
                MailerLite\Includes\Classes\Process\OrderProcess::getInstance()->setOrderCustomerSubscribe($order->get_id());
            }
        }
    }

    // Finalize the job only right before the thankyou page
    public static function process_subscription($orderid, $order) {
        if (class_exists('MailerLite\Includes\Classes\Process\OrderProcess')) {
            $consent = intval($order->get_meta('_vipps_custom_consent_provided'));
            if ($consent) {
                MailerLite\Includes\Classes\Process\OrderProcess::getInstance()->processOrderSubscription($orderid);
            }
        }
    }
}
