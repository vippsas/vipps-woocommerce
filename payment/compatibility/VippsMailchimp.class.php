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

class VippsMailchimp {
    public static function register_hooks() {
        add_filter('woo_vipps_checkout_consent_query', [self::class, 'consent_label']);
        add_action('woo_vipps_set_order_shipping_details', [self::class, 'record_consent']);
    }

    public static function consent_label($text) {
        $opts = get_option('mailchimp-woocommerce');
        $text = ($opts['newsletter_label'] ?? false) ? $opts['newsletter_label']  : $text;
        return $text;
    }

    // This should annotate the order correctly, straight before the order changes status to 'processing'.
    public static function record_consent($order) {
        if (class_exists('MailChimp_Service')) {
            $is_checkout = $order->get_meta('_vipps_checkout');
            $consent = intval($order->get_meta('_vipps_custom_consent_provided'));
            if ($consent && $is_checkout) {
                $order->update_meta_data('mailchimp_woocommerce_is_subscribed', true);
                $order->save();
            }
        }
    }
}
