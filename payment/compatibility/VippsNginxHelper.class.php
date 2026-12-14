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

class VippsNginxHelper {
    public static function register_hooks() {
        add_filter('woocommerce_new_order_note_data', [self::class, 'prevent_cache_purge']);
    }

    // Default setup of NGINX Helper purges on comment insertion, which includes order notes.
    // We'll remove this action in the very last filter before wp_insert_comment is called,
    // when still adding order notes. IOK 2026-08-25
    public static function prevent_cache_purge($data) {
        global $wp_filter;
        if (empty($wp_filter['wp_insert_comment'])) return $data;
        $callbacks = $wp_filter['wp_insert_comment']->callbacks[200] ?? [];
        $f = null;
        foreach($callbacks as $callback) {
            $fun = $callback['function'];
            if (is_array($fun) && isset( $fun[0], $fun[1]) && $fun[1] == 'purge_post_on_comment') {
                $f = $fun; break;
            }
        }
        if ($f) {
            remove_action('wp_insert_comment', $f, 200);
        }
        return $data;
    }
}
