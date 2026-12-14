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

// Report version externally
// This is the Payment version. The combined plugin and Recurring have their own versions. CDX
define('WOO_VIPPS_VERSION', '7.0.0');

define( 'WC_VIPPS_PAYMENT_MAIN_FILE', __FILE__ );

// Legacy way of starting test mode - please use developer- and test-modes from now on. IOK 2019-08-30
if ( ! defined('VIPPS_TEST_MODE' )) {
    define('VIPPS_TEST_MODE', false);
}

/* Instantiate the singleton, stash it in a global and add hooks. IOK 2018-02-07 */
require_once(dirname(__FILE__) . '/Vipps.class.php');
global $Vipps;
$Vipps = Vipps::instance();
Vipps::register_hooks();

/* The QR Code functionality is in its own class for modularity reasons. It is a singleton too. */
require_once(dirname(__FILE__) . '/admin/qr-codes/VippsQRCodeController.class.php');
VippsQRCodeController::register_hooks();

/* If Checkout is activated, load its support. It can still be turned on and off. */
if (get_option('woo_vipps_checkout_activated', false)) {
    require_once(dirname(__FILE__) . '/vipps_checkout/VippsCheckout.class.php');
    VippsCheckout::register_hooks();
}

// Register built Gutenberg blocks. LP 15.11.2024
require_once __DIR__ . '/blocks/woo-vipps-blocks.php';

// Helper code for specific plugins, themes etc
require_once __DIR__ . '/compatibility/VippsCompatibility.class.php';
VippsCompatibility::register_hooks();

add_action ('before_woocommerce_init', function () {
 $url = sanitize_text_field($_SERVER['REQUEST_URI']);
 # This removes cookies for the wc-api callback events for the vipps plugin, to be 100% sure no sessions are restored when they ought not be IOK 2020-07-01
 # Re-added and modified IOK 2022-06-20
 if (preg_match('!(wc_gateway_vipps|vipps_shipping_details|vipps-consent-removal)!', $url) && preg_match('!\bwc-api\b!', $url)) {
    // Disallow woo from setting any cookies for these URLs. This happens very early, so we need to do this a bit awkwardly.
    add_filter('woocommerce_set_cookie_enabled', function ($val,$name ,$value, $expire, $secure) {
                return false;
    }, 999, 5);
    // Any cookies that was previously set: Remove them.
    foreach($_COOKIE as $key=>$value) unset($_COOKIE[$key]);
 }
},1);

// Load the extra Checkout Shipping classes only when necessary
add_action( 'woocommerce_shipping_init', function () {
    if (!class_exists('VippsCheckout_Shipping_Method') && get_option('woo_vipps_checkout_activated', false)) {
        require_once(dirname(__FILE__) . '/vipps_checkout/VippsCheckoutShippingMethods.php');
    }
});
