# Shared WooCommerce checkout

The [Blocks payment controller](js/blocks-payment-controller.js) exposes `registerVippsWidgetPaymentMethod(settings, method, filters)`. It registers the WooCommerce payment method, coordinates checkout submission, and hands the payment URL to the Vipps Widget SDK.

`VippsCheckoutAssets::register_blocks_payment_controller()` registers and returns the `vipps-blocks-payment-controller` WordPress handle. Wallet and Recurring request it from their own adapters, including when WooCommerce asks for handles before `wp_enqueue_scripts`. [Asset registration](../VippsCheckoutAssets.class.php)

- Wallet keeps `wc-payment-method-vipps`. Its entry script reads `vipps_data` and calls the controller. [Wallet entry](../../payment/Blocks/Payment/js/wc-payment-method-vipps.js)
- Recurring keeps `wc-payment-method-vipps_recurring`. Its entry script supplies recurring settings and filter names. It loads the shared controller independently of the wallet entry. [Recurring entry](../../recurring/assets/js/vipps-recurring-payment-method-block.js)
- Card keeps its own Blocks adapter and WooCommerce redirect behavior. [Card adapter](../../payment/Blocks/Payment/VippsCard.class.php)

| Script handle | Purpose |
| --- | --- |
| `vipps-checkout-config` | Prints the existing `VippsConfig` and `VippsLocale` globals. Card Blocks, the order-status checker, and hosted Checkout use it directly. |
| `vipps-checkout-runtime` | Loads the [shared runtime](js/checkout-runtime.js) after configuration and the Widget SDK. It owns the SDK host, dialogs, validation, overlays, and handoff helper, and is used by Blocks, classic checkout, and Recurring Express. |
| `vipps-express-checkout` | Loads [`express-checkout.js`](../../payment/js/express-checkout.js) after the runtime and starts one-time Express. It is enqueued when the gateway offers Express. Purchase landing pages also declare it explicitly so older links can reach the existing unavailable-checkout response. |
| `vipps-gw` | Transitional backwards-compatibility alias for the former single gateway script handle. An explicit request loads Express, the runtime, and configuration. The plugin's own scripts use the specific handles above. |

Use the specific handles for new code. Reassess the alias once compatibility with older integrations has been checked. Checkout styles still load through the existing payment CSS, which has its own `vipps-gw` style handle.

The Widget SDK gets its web component through the [shared button module](../button/README.md). The [shared checkout job](../../refactor-jobs/shared-checkout.md#follow-up-for-checkout-configuration-and-translations) records the planned contribution points for `VippsConfig` and `VippsLocale`.

The [classic controller](js/classic-checkout-controller.js) owns WooCommerce's classic checkout and pay-for-order submission and SDK handoff. It accepts method IDs and an optional button binder. The `vipps-classic-checkout` entry keeps the wallet's branded button and reads `VippsClassicCheckoutMethods`, which Recurring can extend. [Wallet classic entry](../../payment/js/vipps-classic-checkout.js)

For the Store API bridge and the behavior of the SDK handoff, see the [checkout integration README](../../payment/Blocks/Payment/README.md). Verify wallet only, Recurring only, and both enabled. Each method should register once, submit checkout once, and hand the payment URL to the SDK. The checkout README explains why an active widget attempt clears WooCommerce's redirect.
