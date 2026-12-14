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

class VippsSmartCoupons {
    public static function register_hooks() {
        add_action('woo_vipps_before_calculate_totals_partial_order', [self::class, 'register_item_hooks']);
    }

    // For WooCommerce Smart Coupons, which at 6.9.0 thought that doing_ajax and WP_ADMIN => this was an admin call
    // IOK 2022-12-19 reported, but many older versions are likely to exist
    public static function register_item_hooks($order) {
        add_action('woocommerce_new_order_item', 'woo_vipps_add_no_ajax', 9);
        add_action('woocommerce_new_order_item', 'woo_vipps_remove_no_ajax', 11);
    }

    public static function pretend_not_doing_ajax($doingit) {
        if ($doingit && isset($_REQUEST['action']) &&
            ($_REQUEST['action'] == 'do_single_product_express_checkout' ||
            $_REQUEST['action'] == 'do_express_checkout')) {
            return false;
        }
        return $doingit;
    }

    public static function add_no_ajax() {
        add_filter('wp_doing_ajax', 'woo_vipps_pretend_not_doing_ajax');
    }

    public static function remove_no_ajax() {
        remove_filter('wp_doing_ajax', 'woo_vipps_pretend_not_doing_ajax');
    }
}

// Keep the original callback names so integrations can still remove these hooks. CDX 2026-12-14
function woo_vipps_pretend_not_doing_ajax($doingit) {
    return VippsSmartCoupons::pretend_not_doing_ajax($doingit);
}

function woo_vipps_add_no_ajax() {
    VippsSmartCoupons::add_no_ajax();
}

function woo_vipps_remove_no_ajax() {
    VippsSmartCoupons::remove_no_ajax();
}
