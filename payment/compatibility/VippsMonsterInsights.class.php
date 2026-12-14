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

class VippsMonsterInsights {
    public static function register_hooks() {
        add_action('woo_vipps_express_checkout_order_created', [self::class, 'save_tracking']);
    }

    // IOK 2022-11-24 support adwords-tracking with Monster Insights
    public static function save_tracking($orderid) {
        $mi = MonsterInsights_eCommerce_WooCommerce_Integration::get_instance();
        $vipps = Vipps::instance();
        if (method_exists($mi, 'save_user_cid')) {
            $vipps->log("Saving monster insights tracking info to order $orderid", 'debug');
            $mi->save_user_cid($orderid);
        } else {
            $vipps->log("Tried adding monster insights session to order $orderid, but save_user_cid does not exist in object", 'debug');
        }
    }
}
