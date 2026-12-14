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

class VippsCompatibility {
    public static function register_hooks() {
        add_action('after_setup_theme', [self::class, 'initialize_late'], 20);
        add_action('after_setup_theme', [self::class, 'initialize']);
        add_filter('woo_vipps_is_available', [self::class, 'subscription_availability'], 10, 2);
    }

    public static function initialize() {
        // IOK 2020-03-17: Klarna Checkout now supports external payment methods, such as Vipps. This is great, but we need first to check
        // that any user hasn't already installed the free plugin for this created by Krokedil. If they have, this filter will be present:
        if (class_exists('KCO') && defined('KCO_WC_VERSION') && version_compare(KCO_WC_VERSION, '2.0.0', '>=')
            && Vipps::instance()->gateway()->enabled == 'yes'
            && !has_filter('kco_wc_api_request_args', 'kcoepm_create_order_vipps')) {
            require_once __DIR__ . '/VippsKCSupport.class.php';
            VippsKCSupport::init();
        }

        if (class_exists('DIBS_Easy')) {
            require_once __DIR__ . '/VippsDIBSEasy.class.php';
            VippsDIBSEasy::register_hooks();
        }

        if (class_exists('MonsterInsights_eCommerce_WooCommerce_Integration')) {
            require_once __DIR__ . '/VippsMonsterInsights.class.php';
            VippsMonsterInsights::register_hooks();
        }

        if (class_exists('WC_SC_Purchase_Credit')) {
            require_once __DIR__ . '/VippsSmartCoupons.class.php';
            VippsSmartCoupons::register_hooks();
        }

        if (class_exists('MailerLite\Includes\Classes\Settings\MailerLiteSettings')
            && get_option('ml_account_authenticated') && Vipps::instance()->gateway()->get_option('vipps_checkout_enabled') == 'yes') {
            require_once __DIR__ . '/VippsMailerLite.class.php';
            VippsMailerLite::register_hooks();
        }

        if (function_exists('mailchimp_is_configured') && class_exists('MailChimp_Service')
            && mailchimp_is_configured() && Vipps::instance()->gateway()->get_option('vipps_checkout_enabled') == 'yes') {
            require_once __DIR__ . '/VippsMailchimp.class.php';
            VippsMailchimp::register_hooks();
        }

        if (class_exists('WCS_ATT_Cart')) {
            require_once __DIR__ . '/VippsAllProductsSubscriptions.class.php';
            VippsAllProductsSubscriptions::register_hooks();
        }
    }

    public static function initialize_late() {
        // Support Yith WooCommerce Name your price. We need to load the front-end filters when doing express checkout - otherwise price will be zero.
        // Unfortunately, we can't do this before priority 10 for plugins loaded to support their 'premium' stuff. IOK 2021-09-29
        if (function_exists('YITH_Name_Your_Price_Frontend') && is_admin() && defined('DOING_AJAX') && DOING_AJAX
            && isset($_REQUEST['action']) && $_REQUEST['action'] == 'do_express_checkout') {
            require_once __DIR__ . '/VippsYITHNameYourPrice.class.php';
            VippsYITHNameYourPrice::initialize();
        }

        if (class_exists('Tutor\WooCommerce')) {
            require_once __DIR__ . '/VippsTutorLMS.class.php';
            VippsTutorLMS::register_hooks();
        }

        if (class_exists('snap_pixel_functions')) {
            require_once __DIR__ . '/VippsSnapPixel.class.php';
            VippsSnapPixel::register_hooks();
        }

        if (class_exists('FastCGI_Purger')) {
            require_once __DIR__ . '/VippsNginxHelper.class.php';
            VippsNginxHelper::register_hooks();
        }
    }

    public static function subscription_availability($ok, $gateway) {
        // Subscriptions may load after Payment registers this filter. CDX 2026-12-14
        if (!$ok || !class_exists('WC_Subscriptions_Cart')) return $ok;

        require_once __DIR__ . '/VippsSubscriptions.class.php';
        return VippsSubscriptions::is_available($ok);
    }
}
