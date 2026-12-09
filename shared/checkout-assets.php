<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// These WordPress script handles are shared by payment and bundled Recurring. CDX
final class VippsCheckoutAssets {
    public const GATEWAY_SCRIPT = 'vipps-gw';
    public const CLASSIC_CHECKOUT_SCRIPT = 'vipps-classic-checkout';
    public const BLOCKS_PAYMENT_SCRIPT = 'wc-payment-method-vipps';
    public const BLOCKS_CONTROLLER_SCRIPT = 'vipps-blocks-payment-controller';

    // Either Blocks adapter can request the controller before wp_enqueue_scripts. CDX
    public static function register_blocks_payment_controller(): string {
        $path = 'checkout/js/blocks-payment-controller.js';
        wp_register_script(
            self::BLOCKS_CONTROLLER_SCRIPT,
            plugins_url($path, __FILE__),
            ['wp-hooks', 'wp-element', self::GATEWAY_SCRIPT],
            filemtime(__DIR__ . '/' . $path),
            true
        );
        return self::BLOCKS_CONTROLLER_SCRIPT;
    }
}
