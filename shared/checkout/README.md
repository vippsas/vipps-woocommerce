# Shared WooCommerce checkout

The [Blocks payment controller](js/blocks-payment-controller.js) exposes `registerVippsWidgetPaymentMethod(settings, method, filters)`. It registers the WooCommerce payment method, coordinates checkout submission, and hands the payment URL to the Vipps Widget SDK.

`VippsCheckoutAssets::register_blocks_payment_controller()` registers and returns the `vipps-blocks-payment-controller` WordPress handle. Wallet and Recurring request it from their own adapters, including when WooCommerce asks for handles before `wp_enqueue_scripts`. [Asset registration](VippsCheckoutAssets.class.php)

- Wallet keeps `wc-payment-method-vipps`. Its entry script reads `vipps_data` and calls the controller. [Wallet entry](../../payment/checkout/js/wc-payment-method-vipps.js)
- Recurring keeps `wc-payment-method-vipps_recurring`. Its entry script supplies recurring settings and filter names. It loads the shared controller independently of the wallet entry. [Recurring entry](../../recurring/assets/js/vipps-recurring-payment-method-block.js)
- Card keeps its own Blocks adapter and WooCommerce redirect behavior. [Card adapter](../../payment/checkout/VippsCard.class.php)

| Script handle | Purpose |
| --- | --- |
| `vipps-checkout-config` | Prints the existing `VippsConfig` and `VippsLocale` globals. Card Blocks, the order-status checker, and hosted Checkout use it directly. |
| `vipps-checkout-runtime` | Loads the [shared runtime](js/checkout-runtime.js) after configuration and the Widget SDK. It owns the SDK host, dialogs, validation, overlays, and handoff helper, and is used by Blocks, classic checkout, and Recurring Express. |
| `vipps-widget-sdk` | Registers the remote Widget SDK with the marker that the shared runtime recognizes. It loads after the bundled button component. |
| `vipps-express-checkout` | Loads [`express-checkout.js`](../../payment/express/js/express-checkout.js) after the runtime and starts one-time Express. It is enqueued when the gateway offers Express. Purchase landing pages also declare it explicitly so older links can reach the existing unavailable-checkout response. |
| `vipps-gw` | Transitional backwards-compatibility alias for the former single gateway script handle. An explicit request loads Express, the runtime, and configuration. The plugin's own scripts use the specific handles above. |

Use the specific handles for new code. Reassess the alias once compatibility with older integrations has been checked.

The [shared checkout stylesheet](css/checkout.css) contains the dialog, spinner, handoff overlay, classic submit button, and theme fixes used by checkout. Payment's existing `vipps-gw` style and Recurring's checkout style both depend on `vipps-checkout-styles`. Recurring's spinner color overrides load after the shared rules.

The Widget SDK gets its web component through the [shared button module](../button/README.md). Payment calls the shared SDK registrar on `wp_loaded` and passes the modification time of `payment/express/js/express-checkout.js` as the cache key, so local edits invalidate the cached SDK script during development.

## Frontend configuration and translations

[VippsCheckoutConfig](VippsCheckoutConfig.class.php) publishes the two globals on the `vipps-checkout-config` handle. [Payment](../../payment/Vipps.class.php) supplies the defaults and calls the publisher from its existing `wp_enqueue_scripts` path.

| PHP filter | Receives and returns |
| --- | --- |
| `woo_vipps_checkout_config` | The associative array published as `VippsConfig`. |
| `woo_vipps_checkout_locale` | The associative array of translated strings published as `VippsLocale`. |

Register callbacks before Payment's `wp_enqueue_scripts` callback runs, for example during plugin initialization. Each callback receives the array returned by the previous callback and should return the full array with its changes. Standard WordPress filter priority determines the order. If two callbacks write the same key, the last value returned is published.

These globals are shared by all checkout methods on the page. Keep gateway-specific values in the relevant method's settings, especially when Payment and Recurring have different countries or branding. The separate `vipps-admin` localization keeps its existing payload and bypasses the frontend filters.

The [classic controller](js/classic-checkout-controller.js) owns WooCommerce's classic checkout and pay-for-order submission and SDK handoff. It accepts method IDs and an optional button binder. Both forms wait for a payment URL before opening the SDK. See [classic checkout](../../payment/checkout/README.md#classic-shortcode-checkout) and [pay-for-order](../../payment/checkout/README.md#pay-for-order) for validation and retry behaviour. The `vipps-classic-checkout` entry keeps the wallet's branded button and reads `VippsClassicCheckoutMethods`, which Recurring can extend. [Wallet classic entry](../../payment/checkout/js/vipps-classic-checkout.js)

For the Store API bridge and the behavior of the SDK handoff, see the [checkout integration README](../../payment/checkout/README.md). Verify wallet only, Recurring only, and both enabled. Each method should register once, submit checkout once, and hand the payment URL to the SDK. The checkout README explains why an active widget attempt clears WooCommerce's redirect.
