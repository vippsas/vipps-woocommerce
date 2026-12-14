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

class VippsTutorLMS {
    public static function register_hooks() {
        add_action('woo_vipps_before_create_express_checkout_order', [self::class, 'defer_enrollment']);
        add_action('woo_vipps_set_order_shipping_details', [self::class, 'enroll_customer'], 10, 3);
    }

    // IOK 2026-02-18 Pretend express/checout orders are gifts for the purposes of tutor. This will stop the system from trying to enrollment when the order is still partial.
    public static function defer_enrollment($cart) {
        add_filter('tutor_is_gift_item', [self::class, 'treat_as_gift'], 99, 2);
    }

    public static function treat_as_gift($yesno, $item) {
        return true;
    }

    // After we have the customer, proceed with the tutor logic. IOK 2026-02-18
    public static function enroll_customer($order, $shipping, $user) {
        if (empty($order)) return;
        $order_id = $order->get_id();
        $enrolled = false;
        // This logic is from the Admin Create Order branch of tutors' enrollment logic. IOK 2026-02-18
        try {
            foreach ( $order->get_items() as $item ) {
                $product_id    = $item->get_product_id();
                $if_has_course = tutor_utils()->product_belongs_with_course( $product_id );
                if ( $if_has_course ) {
                    $course_id   = $if_has_course->post_id;
                    $customer_id = $order->get_customer_id();
                    tutor_utils()->do_enroll( $course_id, $order_id, $customer_id );
                    $enrolled = true;
                }
            }
            if ($enrolled) {
                $order->save();
            }
        } catch (Exception $e) {
            Vipps::instance()->log("An error occured while trying to enroll user: " . $e->getMessage(), 'debug');
        }
    }
}
