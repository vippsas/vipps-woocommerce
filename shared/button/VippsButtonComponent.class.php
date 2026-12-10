<?php

defined('ABSPATH') || exit;

final class VippsButtonComponent {
    // Login with Vipps uses this handle when the WooCommerce plugin is active. CDX
    public const SCRIPT_HANDLE = 'vipps-button-webcomponent';

    public static function register(bool $brand_merged): void {
        // Button web component downloaded from https://cdn.vippsmobilepay.com/js/button/button.js. LP 2026-06-24
        // Changes after brand merge on 12. january. IOK 2026-11-17
        $path = $brand_merged ? 'js/vipps-button-v2.js' : 'js/vipps-button.js';
        wp_register_script(
            self::SCRIPT_HANDLE,
            plugins_url($path, __FILE__),
            [],
            filemtime(__DIR__ . '/' . $path),
            ['in_footer' => false]
        );
    }
}
