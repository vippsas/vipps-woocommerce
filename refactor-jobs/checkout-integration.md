# Extract the WooCommerce checkout integration

This is the first implementation job in the [refactor plan](../refactor.md). Its goal is to let maintainers move files in `payment/` without breaking Recurring and to give the WooCommerce and Vipps Widget SDK integration a clear home. Use the [existing checkout README](../payment/Blocks/Payment/README.md) for the detailed behavior of each checkout path.

Give code used by both gateways an explicit shared home and interface. Wallet and card should work with bundled Recurring disabled, and Recurring should work with the one-time gateways disabled. Declare shared script dependencies by handle so either gateway can load what it needs.

## What is shared today

| Checkout surface | Shared behavior and current owner |
| --- | --- |
| Checkout Block | The payment script both defines `registerVippsWidgetPaymentMethod(settings, method, filters)` and reads `vipps_data` to register the wallet method. Recurring calls the same function with its own method ID, settings, and filters. The function owns the browser-side checkout submission and SDK handoff. [Controller and wallet registration](../payment/Blocks/Payment/js/wc-payment-method-vipps.js) · [Recurring caller](../recurring/assets/js/vipps-recurring-payment-method-block.js) |
| Classic checkout | The payment script handles form submission and the SDK handoff. Recurring adds `vipps_recurring` to `VippsClassicCheckoutMethods`. Wallet's branded submit button is selected separately. [Classic adapter](../payment/js/vipps-classic-checkout.js) · [Recurring configuration](../recurring/includes/wc-vipps-recurring-express-checkout.php#L108) |
| Pay-for-order | The classic script contains a separate branch for the existing-order Store API route. Recurring leaves subscription gateway-change screens on their existing redirect path. [Pay-for-order branch](../payment/js/vipps-classic-checkout.js#L56) · [Recurring development notes](../recurring/DEVELOPMENT.md#express-checkout-for-subscriptions) |
| Recurring Express | Recurring owns the client purchase flow and its endpoints. It uses shared helpers from `payment/js/vipps.js` for the SDK host, dialogs, validation, busy overlay, and handoff. [Recurring Express client](../recurring/assets/js/vipps-recurring-express.js) · [Payment helper script](../payment/js/vipps.js) |

## Target layout

| Directory | Responsibility |
| --- | --- |
| `payment/checkout/` | Payment's integration with WooCommerce checkout. This is the home for the wallet and card Checkout Block adapters, the Store API payment bridge, and eventually the classic and pay-for-order adapters. The checkout README lives here and points to any entry points still elsewhere. |
| `payment/blocks/` | The blocks the plugin provides, with their registration, source, build configuration, and generated `dist/`. See the separate [editor-blocks job](editor-blocks.md). |
| `shared/` | Checkout assets and SDK helpers intentionally shared with Recurring. Wallet-specific registration and settings stay in `payment/checkout/`. |

## Implementation steps

1. **Put the shared asset names in `shared/checkout-assets.php`.** The branch already centralizes Blocks script registration in payment, and Recurring no longer resolves its file path. Move the shared handles `vipps-gw`, `vipps-classic-checkout`, and `wc-payment-method-vipps` to the small root-level file and load it before both consumers. Keep their values stable. Leave the physical paths with the code that registers each asset, since Recurring no longer needs them. Keep `shared/` flat. [Current payment registration](../payment/Vipps.class.php#L1228) · [Recurring dependency](../recurring/includes/wc-vipps-recurring-blocks-support.php#L51)
2. **Move the checkout integration and its README.** Move `payment/Blocks/Payment/` into `payment/checkout/`. Update payment's PHP includes and script registration paths for wallet and card. Keep the classic and pay-for-order code in its current files for this move and link to it from the relocated README. The existing blocks and their `dist/` stay in place until the editor-blocks job. Preserve class names, script handles, and checkout behavior through the move.
3. **Split the Blocks controller from wallet registration.** Move the reusable function to a shared script with a WordPress handle Recurring can depend on. Keep a small wallet entry point in `payment/checkout/` that reads `vipps_data` and calls the shared function. Preserve the existing wallet handle and ensure its dependencies load the controller first. Recurring keeps its own registration and supplies its own data and filters. The shared controller must load even when wallet checkout is disabled. Keep the payment gateway logic and Store API processing behavior stable.
4. **Document the new boundary.** Carry the shared SDK material from the existing README into the shared module's README. Point to the wallet and recurring entry points and show who owns registration, localized data, dependencies, and the PHP bridge. Evaluate classic checkout, pay-for-order, and the `vipps.js` helpers as separate extractions. Their current differences and consumers should be visible before moving them.

### Later step for the shared helpers in `vipps.js`

Move the SDK host, dialog and validation factories, busy overlay, and handoff helper that Recurring uses into a script registered in `shared/`. Keep one-time Express behavior in `payment/js/vipps.js`. Keep the existing `vipps-gw` handle and have it depend on the shared script. Point Recurring at the shared handle once its complete dependencies are accounted for, including localized strings, styles, and the order of initialization.

The Widget SDK depends on the locally bundled button component. The editor and payment settings can enqueue that component directly. Login with Vipps also enqueues it by the same handle when WooCommerce Vipps is active, per Iver. Preserve the exact `vipps-button-webcomponent` handle and its independent loading, including the local pre- and post-brand-merge variants. If asset registration moves, verify that Login with Vipps still resolves the handle when the one-time gateways are disabled. [Script registration](../payment/Vipps.class.php#L1240) · [Settings preview](../payment/admin/settings/VippsAdminSettings.class.php#L372)

Verify the helper extraction in one-time-only and recurring-only configurations, and check that a page with both enabled loads a single SDK host. Keep the existing handoff behavior through this work.

## Verify each step

- For the asset-name change, check that both Blocks adapters request the expected script and that Recurring can obtain it with the wallet gateway disabled. PHP lint and a focused registration check are sufficient for the mechanical change.
- For the checkout directory move, verify that the wallet and card integrations still register and their script URLs resolve. Check that Recurring still resolves the same handle after the physical path changes.
- For the controller split, smoke-test wallet and Recurring Blocks checkout. Check that each hands one payment URL to the SDK and that WooCommerce's redirect is cleared for an active widget attempt. Keep the existing `registerVippsWidgetPaymentMethod()` contract, return handling, and fallback behavior.
- The module README should let someone find the relevant checkout implementation without first reading either gateway's payment lifecycle.

## Deferred handoff research

Preserve the current reload and SDK handoff behavior throughout this job. Revisit it much later as a separate investigation. Its purpose is to clear stale payment dialogs and avoid restarting a payment when a shopper returns from the app in another browser page and later revisits the original page. The open question is whether switching tabs during an active payment can reload the original page, lose the payment context, and interfere with return to store. Compare Blocks, classic, pay-for-order, and Express independently when that work resumes. [Existing handoff description](../payment/Blocks/Payment/README.md#sdk-lifecycle-and-recovery)
