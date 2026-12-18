<?php

defined('ABSPATH') || exit;

/**
 * Load the wallet UI for classic checkout and pay-for-order. The shared
 * classic controller submits the form using the route appropriate to each page.
 * See payment/checkout/README.md. CDX 2026-12-18
 */
final class VippsClassicCheckout {
    public static function register_checkout_hooks(Vipps $vipps): void {
        add_action('wp_enqueue_scripts', array($vipps, 'enqueue_classic_checkout_scripts'), 20);
        add_action('before_woocommerce_pay_form', array($vipps, 'print_order_pay_config'));
    }

    public static function register_template_hooks(Vipps $vipps): void {
        add_action('woocommerce_review_order_after_submit', array($vipps, 'add_checkout_button_for_classic'));
        add_action('woocommerce_pay_order_after_submit', array($vipps, 'add_checkout_button_for_classic'));
    }

    // These scripts are used only for the classic shortcode checkout and the pay-for-order screen. IOK 2026-09-15
    public static function enqueue_scripts(): void {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
            return;
        }
        // Pay-for-order always uses the classic form, even on stores whose checkout page uses Blocks. CDX 2026-12-11
        if ( ! is_checkout_pay_page() ) {
            $utils = '\\Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils';
            $uses_checkout_block = is_callable( array( $utils, 'is_checkout_block_default' ) )
                ? $utils::is_checkout_block_default()
                : has_block( 'woocommerce/checkout', wc_get_page_id( 'checkout' ) );

            if ( $uses_checkout_block ) {
                return;
            }
        }

        // This script uses jQuery because the classic checkout screen does too. IOK 2026-09-15
        $relative_path = 'js/vipps-classic-checkout.js';
        wp_enqueue_script(
            VippsCheckoutAssets::CLASSIC_CHECKOUT_SCRIPT,
            plugins_url( $relative_path, __FILE__ ),
            array( VippsCheckoutAssets::register_classic_checkout_controller() ),
            filemtime( plugin_dir_path( __FILE__ ) . $relative_path ),
            true
        );
    }

    // WooCommerce renders this hook after validating order access and any guest email verification.
    public static function print_order_pay_config($order): void {
        $config = array(
            'orderId'         => $order->get_id(),
            'orderKey'        => $order->get_order_key(),
            'billingEmail'    => $order->get_billing_email(),
            'endpoint'        => rest_url('wc/store/v1/checkout/' . $order->get_id()),
            'nonce'           => wp_create_nonce('wc_store_api'),
            'billingAddress'  => $order->get_address('billing'),
            'shippingAddress' => $order->get_address('shipping'),
        );
        wp_print_inline_script_tag('window.VippsOrderPayConfig = ' . wp_json_encode($config, JSON_HEX_TAG) . ';');
    }

    // The browser swaps this button in when the customer selects Vipps. CDX 2026-12-11
    public static function print_submit_button(Vipps $vipps): void {
        $button = $vipps->get_html_button_for_context('checkout');
        $submit = "<div class='vipps-classic-checkout-container'><button id='vipps-classic-checkout-submit' class='hidden vipps-submit-wrapper' type='submit'>$button</button></div>";
        echo $submit;
    }
}
