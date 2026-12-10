<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// These WordPress script handles are shared by payment and bundled Recurring. CDX
final class VippsCheckoutAssets {
    public const LEGACY_GATEWAY_SCRIPT = 'vipps-gw';
    public const EXPRESS_CHECKOUT_SCRIPT = 'vipps-express-checkout';
    public const CLASSIC_CHECKOUT_SCRIPT = 'vipps-classic-checkout';
    public const BLOCKS_PAYMENT_SCRIPT = 'wc-payment-method-vipps';
    public const BLOCKS_CONTROLLER_SCRIPT = 'vipps-blocks-payment-controller';
    public const CLASSIC_CONTROLLER_SCRIPT = 'vipps-classic-checkout-controller';
    public const CHECKOUT_CONFIG_SCRIPT = 'vipps-checkout-config';
    public const CHECKOUT_RUNTIME_SCRIPT = 'vipps-checkout-runtime';

    // The configuration handle prints localized data without loading a JavaScript file. CDX
    public static function register_checkout_config(): string {
        wp_register_script(self::CHECKOUT_CONFIG_SCRIPT, false, [], null, true);
        return self::CHECKOUT_CONFIG_SCRIPT;
    }

    public static function register_checkout_runtime(): string {
        $path = 'checkout/js/checkout-runtime.js';
        wp_register_script(
            self::CHECKOUT_RUNTIME_SCRIPT,
            plugins_url($path, __FILE__),
            [self::register_checkout_config(), 'vipps-widget-sdk'],
            filemtime(__DIR__ . '/' . $path),
            true
        );
        return self::CHECKOUT_RUNTIME_SCRIPT;
    }

    // Either Blocks adapter can request the controller before wp_enqueue_scripts. CDX
    public static function register_blocks_payment_controller(): string {
        $path = 'checkout/js/blocks-payment-controller.js';
        wp_register_script(
            self::BLOCKS_CONTROLLER_SCRIPT,
            plugins_url($path, __FILE__),
            ['wp-hooks', 'wp-element', 'wp-i18n', 'wp-html-entities', self::register_checkout_runtime()],
            filemtime(__DIR__ . '/' . $path),
            true
        );
        return self::BLOCKS_CONTROLLER_SCRIPT;
    }

    public static function register_classic_checkout_controller(): string {
        $path = 'checkout/js/classic-checkout-controller.js';
        wp_register_script(
            self::CLASSIC_CONTROLLER_SCRIPT,
            plugins_url($path, __FILE__),
            ['jquery', 'wc-checkout', self::register_checkout_runtime()],
            filemtime(__DIR__ . '/' . $path),
            true
        );
        return self::CLASSIC_CONTROLLER_SCRIPT;
    }
}
