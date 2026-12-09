# Shared WooCommerce checkout

The [Blocks payment controller](js/blocks-payment-controller.js) exposes `registerVippsWidgetPaymentMethod(settings, method, filters)`. It registers the WooCommerce payment method, coordinates checkout submission, and hands the payment URL to the Vipps Widget SDK.

`VippsCheckoutAssets::register_blocks_payment_controller()` registers and returns the `vipps-blocks-payment-controller` WordPress handle. Wallet and Recurring request it from their own adapters, including when WooCommerce asks for handles before `wp_enqueue_scripts`. The controller still uses `vipps-gw` for the shared SDK host and UI helpers. [Asset registration](../checkout-assets.php)

- Wallet keeps `wc-payment-method-vipps`. Its entry script reads `vipps_data` and calls the controller. [Wallet entry](../../payment/Blocks/Payment/js/wc-payment-method-vipps.js)
- Recurring keeps `wc-payment-method-vipps_recurring`. Its entry script supplies recurring settings and filter names. It loads the shared controller independently of the wallet entry. [Recurring entry](../../recurring/assets/js/vipps-recurring-payment-method-block.js)
- Card keeps its own Blocks adapter and WooCommerce redirect behavior. [Card adapter](../../payment/Blocks/Payment/VippsCard.class.php)

For the Store API bridge and the behavior of the SDK handoff, see the [checkout integration README](../../payment/Blocks/Payment/README.md). Verify wallet only, Recurring only, and both enabled. Each method should register once, submit checkout once, and hand the payment URL to the SDK. The checkout README explains why an active widget attempt clears WooCommerce's redirect.
