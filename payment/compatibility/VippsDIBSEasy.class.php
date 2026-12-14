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

class VippsDIBSEasy {
    public static function register_hooks() {
        add_action('template_redirect', [self::class, 'check_received_order']);
    }

    // IOK 2022-06-28 This plugin erroneously tries to create an order on the order-received page when reached via the
    // Vipps Express Checkout route. Reported, but avoiding the issue by disabling it on this page.
    public static function check_received_order() {
        if (!is_order_received_page()) return;
        global $wp;
        if (!isset($wp->query_vars['order-received'])) return;
        $order_id  = absint($wp->query_vars['order-received']);
        $order = wc_get_order($order_id);
        if (!$order || is_wp_error($order)) {
            return;
        }
        if (! Vipps::is_vipps_order($order)) {
            return;
        }
        add_filter('option_woocommerce_dibs_easy_settings', [self::class, 'disable_gateway'], 10, 2);
    }

    public static function disable_gateway($value, $option) {
        if (!empty($value)) {
            $value['enabled'] = 'no';
            $value['description'] = '#yolo';
            $value['test_mode'] = 'no';
        }
        return $value;
    }
}
