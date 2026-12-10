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

    public static function render(array $attrs) {
        $escaped_attrs = [];
        foreach($attrs as $k => $v) {
           $escaped_attrs[$k] = esc_attr($v);
        }

        // id attribute
        $id = $escaped_attrs['id'] ?? '';
        $id_str = $id ? "id='$id'" : '';

        // class attribute
        $class_str = '';
        if (isset($attrs['class'])) {
            if (is_array($attrs['class'])) {
                $class_str = implode(' ', $attrs['class']);
            } else if (is_string($attrs['class'])) {
                $class_str = $attrs['class'];
            }
        }

        // The html
        $html = <<<EOF
<vipps-mobilepay-button
    $id_str
    $class_str
    type="{$escaped_attrs['type']}"
    brand="{$escaped_attrs['brand']}"
    language="{$escaped_attrs['language']}"
    country="{$escaped_attrs['country']}"
    variant="{$escaped_attrs['variant']}"
    rounded="{$escaped_attrs['rounded']}"
    verb="{$escaped_attrs['verb']}"
    stretched="{$escaped_attrs['stretched']}"
    compact="{$escaped_attrs['compact']}"
></vipps-mobilepay-button>
EOF;
        return apply_filters('woo_vipps_html_button', $html, $attrs);
    }

    public static function normalize_language($language) {
        // Looks like button and badge web components now use 'da' instead of 'dk' for danish. LP 2026-08-11
        if ('dk' === $language) $language = 'da';
        if ('se' === $language) $language = 'sv';
        return $language;
    }
}
