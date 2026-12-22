# Extract the WooCommerce checkout integration

This job gives the payment-side WooCommerce adapters a clear home. The [shared checkout job](shared-checkout.md) established the shared asset contract. See the [checkout README](../../payment/checkout/README.md) for the behavior of each checkout path.

Give code used by both gateways an explicit shared home and interface. Wallet and card should work with bundled Recurring disabled, and Recurring should work with the one-time gateways disabled. Declare shared script dependencies by handle so either gateway can load what it needs.

## Before

| Checkout surface | Shared behavior and current owner |
| --- | --- |
| Checkout Block | Wallet reads `vipps_data`. Recurring supplies its own method ID, settings, and filters. Both call the shared controller for browser-side checkout submission and SDK handoff. [Shared controller](../../shared/checkout/README.md) · [Wallet registration](../../payment/checkout/js/wc-payment-method-vipps.js) · [Recurring caller](../../recurring/assets/js/vipps-recurring-payment-method-block.js) |
| Classic checkout | The shared controller handles form submission and the SDK handoff. Recurring adds `vipps_recurring` to `VippsClassicCheckoutMethods`. Wallet's branded submit button is selected by the payment entry. [Classic controller](../../shared/checkout/js/classic-checkout-controller.js) · [Wallet entry](../../payment/checkout/js/vipps-classic-checkout.js) · [Recurring configuration](../../recurring/includes/wc-vipps-recurring-express-checkout.php#L118) |
| Pay-for-order | The shared classic controller contains a separate branch for the existing-order Store API route. Recurring leaves subscription gateway-change screens on their existing redirect path. [Pay-for-order branch](../../shared/checkout/js/classic-checkout-controller.js#L13) · [Recurring development notes](../../recurring/DEVELOPMENT.md#express-checkout-for-subscriptions) |
| Recurring Express | Recurring owns the client purchase flow and its endpoints. It uses the shared SDK host, dialogs, validation, busy overlay, and handoff. [Recurring Express client](../../recurring/assets/js/vipps-recurring-express.js) · [Shared runtime](../../shared/checkout/js/checkout-runtime.js) |

## After

| Directory | Responsibility |
| --- | --- |
| `payment/checkout/` | Payment's integration with WooCommerce checkout. This is the home for the wallet and card Checkout Block adapters, the Store API payment bridge, and the classic and pay-for-order integration. |
| `payment/blocks/` | The blocks the plugin provides, with their registration, source, build configuration, and generated `dist/`. See the separate [editor-blocks job](editor-blocks.md). |
| `shared/checkout/` | Reusable checkout adapters and SDK helpers, with handle constants in `shared/checkout/VippsCheckoutAssets.class.php`. Wallet-specific registration and settings stay in `payment/checkout/`. [Shared checkout job](shared-checkout.md) |

## Implementation steps

1. The wallet and card adapters, their scripts, and the README have moved from `payment/Blocks/Payment/` to `payment/checkout/`. The move keeps class names, script handles, and Store API processing. The relocated checkout passed browser testing after the master merge.
2. The wallet adapter delegates to [VippsStoreApiPaymentBridge](../../payment/checkout/VippsStoreApiPaymentBridge.class.php). The original callback, hook timing, published filters and their payloads, and the success status are preserved. The extracted bridge passed Checkout Block browser testing.
3. [VippsClassicCheckout](../../payment/checkout/VippsClassicCheckout.class.php) owns Payment's classic checkout and pay-for-order hooks, markup, config, and script registration. The hook callbacks still use the existing Payment facade methods. Classic checkout and pay-for-order passed browser testing after the move. The plugin-provided blocks have their own refactor job.

The [jQuery follow-up](checkout-jquery.md) covers native checkout code and compatibility with existing classic hooks and Express events.

## Verify each step

- For the checkout directory move, verify that the wallet and card integrations still register and their script URLs resolve. Check the card logo URL, the ordinary WooCommerce redirect for card, and Recurring’s handle after the physical path changes.
- For the controller split, use the shared job's smoke checks. Verify that WooCommerce's redirect is cleared for an active widget attempt and that checkout submits only once.
- For the Store API bridge, exercise a new wallet payment, dialog close and retry, recovery of an already-paid order, and the normal card redirect. Include one wallet pay-for-order check because it also uses the Store API.
- For the classic move, verify wallet submission and switching to another method after a checkout refresh. Pay for an existing order on a shop whose main checkout uses Blocks, and check that the guest configuration is printed only after WooCommerce verifies access. Smoke-test Recurring's subscription payment-method change.
- The module README should let someone find the relevant checkout implementation without first reading either gateway's payment lifecycle.

## Handoff smoke checks

- Fail validation in the Checkout Block. The widget should stay closed and the shopper should be able to retry. After a successful submission, close the widget without a redirect. Checkout should reload once so the shopper can retry or choose another method.
- Switch tabs while a wallet or Recurring widget is active. The checkout page should stay loaded and retain the current attempt.
- Return from the app and revisit the original checkout through browser history. When a handoff marker calls for a refresh, the Blocks and Express history guards allow one refresh per path. Compare classic and pay-for-order separately because they have their own restored-page checks.
- Start Express in an in-app browser and finish payment in a fresh system browser. Reopen the original browser and inspect its cart before and after a refresh. Record whether purchased items remain in the Woo session and whether the old page tries to restart payment. See [original-cart handling](express-original-cart.md#browser-handoff).
- Retry a WooCommerce order that Vipps has already authorized or paid. Check that checkout follows the merchant return URL and recovers the existing payment. [Checkout behavior](../../payment/checkout/README.md#sdk-lifecycle-and-recovery)

Keep the SDK backdrop focus guard for now. Review whether the current SDK still needs it during the later investigation of app-return and stale-page behavior.
