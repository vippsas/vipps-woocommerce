<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Register the browser dependencies shared by Payment and Recurring.
 * Each adapter requests the controller it uses and registers its own entry
 * script. Keep the public handles stable when moving the underlying files.
 * See shared/checkout/README.md. CDX 2026-12-18
 */
final class VippsCheckoutAssets {
    public const LEGACY_GATEWAY_SCRIPT = 'vipps-gw';
    public const EXPRESS_CHECKOUT_SCRIPT = 'vipps-express-checkout';
    public const CLASSIC_CHECKOUT_SCRIPT = 'vipps-classic-checkout';
    public const BLOCKS_PAYMENT_SCRIPT = 'wc-payment-method-vipps';
    public const BLOCKS_CONTROLLER_SCRIPT = 'vipps-blocks-payment-controller';
    public const CLASSIC_CONTROLLER_SCRIPT = 'vipps-classic-checkout-controller';
    public const CHECKOUT_CONFIG_SCRIPT = 'vipps-checkout-config';
    public const CHECKOUT_RUNTIME_SCRIPT = 'vipps-checkout-runtime';
    public const WIDGET_SDK_SCRIPT = 'vipps-widget-sdk';
    public const CHECKOUT_STYLE = 'vipps-checkout-styles';

    // The configuration handle prints localized data without loading a JavaScript file. CDX
    public static function register_checkout_config(): string {
        wp_register_script(self::CHECKOUT_CONFIG_SCRIPT, false, [], null, true);
        return self::CHECKOUT_CONFIG_SCRIPT;
    }

    public static function register_checkout_runtime(): string {
        $path = 'js/checkout-runtime.js';
        wp_register_script(
            self::CHECKOUT_RUNTIME_SCRIPT,
            plugins_url($path, __FILE__),
            [self::register_checkout_config(), self::WIDGET_SDK_SCRIPT],
            filemtime(__DIR__ . '/' . $path),
            true
        );
        return self::CHECKOUT_RUNTIME_SCRIPT;
    }

    // Payment supplies the Express script modification time as the SDK cache
    // key. Keep this independent of the plugin release version. CDX 2026-12-18
    public static function register_widget_sdk($version): void {
        wp_register_script(
            self::WIDGET_SDK_SCRIPT,
            'https://cdn.vippsmobilepay.com/js/widget-sdk/vipps-widget.js',
            [VippsButtonComponent::SCRIPT_HANDLE],
            $version,
            ['in_footer' => true]
        );
        add_filter('script_loader_tag', [self::class, 'mark_widget_sdk_script'], 10, 2);
    }

    public static function mark_widget_sdk_script($tag, $handle) {
        if ($handle === self::WIDGET_SDK_SCRIPT) {
            return preg_replace('!^<script!', '<script data-vipps-widget-sdk ', $tag);
        }
        return $tag;
    }

    public static function register_checkout_styles(): string {
        $path = 'css/checkout.css';
        wp_register_style(self::CHECKOUT_STYLE, plugins_url($path, __FILE__), [], filemtime(__DIR__ . '/' . $path));
        return self::CHECKOUT_STYLE;
    }

    // Either Blocks adapter can request the controller before wp_enqueue_scripts. CDX
    public static function register_blocks_payment_controller(): string {
        $path = 'js/blocks-payment-controller.js';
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
        $path = 'js/classic-checkout-controller.js';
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
