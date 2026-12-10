<?php

defined('ABSPATH') || exit;

final class VippsCheckoutConfig {
    public static function publish_config(array $config): void {
        // Let both gateway families contribute before WordPress prints the checkout globals. CDX
        $config = apply_filters('woo_vipps_checkout_config', $config);
        wp_localize_script(VippsCheckoutAssets::CHECKOUT_CONFIG_SCRIPT, 'VippsConfig', $config);
    }

    public static function publish_locale(array $strings): void {
        $strings = apply_filters('woo_vipps_checkout_locale', $strings);
        wp_localize_script(VippsCheckoutAssets::CHECKOUT_CONFIG_SCRIPT, 'VippsLocale', $strings);
    }
}
