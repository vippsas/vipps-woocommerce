<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// These WordPress script handles are shared by payment and bundled Recurring. CDX
final class VippsCheckoutAssets {
    public const GATEWAY_SCRIPT = 'vipps-gw';
    public const CLASSIC_CHECKOUT_SCRIPT = 'vipps-classic-checkout';
    public const BLOCKS_PAYMENT_SCRIPT = 'wc-payment-method-vipps';
}
