# Extract the WooCommerce checkout integration

This job gives the payment-side WooCommerce adapters a clear home. Establish the shared asset contract in the [shared checkout job](shared-checkout.md) before moving files. Use the [existing checkout README](../payment/Blocks/Payment/README.md) for the detailed behavior of each checkout path.

Give code used by both gateways an explicit shared home and interface. Wallet and card should work with bundled Recurring disabled, and Recurring should work with the one-time gateways disabled. Declare shared script dependencies by handle so either gateway can load what it needs.

## Before

| Checkout surface | Shared behavior and current owner |
| --- | --- |
| Checkout Block | Wallet reads `vipps_data`. Recurring supplies its own method ID, settings, and filters. Both call the shared controller for browser-side checkout submission and SDK handoff. [Shared controller](../shared/checkout/README.md) · [Wallet registration](../payment/Blocks/Payment/js/wc-payment-method-vipps.js) · [Recurring caller](../recurring/assets/js/vipps-recurring-payment-method-block.js) |
| Classic checkout | The shared controller handles form submission and the SDK handoff. Recurring adds `vipps_recurring` to `VippsClassicCheckoutMethods`. Wallet's branded submit button is selected by the payment entry. [Classic controller](../shared/checkout/js/classic-checkout-controller.js) · [Wallet entry](../payment/js/vipps-classic-checkout.js) · [Recurring configuration](../recurring/includes/wc-vipps-recurring-express-checkout.php#L118) |
| Pay-for-order | The shared classic controller contains a separate branch for the existing-order Store API route. Recurring leaves subscription gateway-change screens on their existing redirect path. [Pay-for-order branch](../shared/checkout/js/classic-checkout-controller.js#L13) · [Recurring development notes](../recurring/DEVELOPMENT.md#express-checkout-for-subscriptions) |
| Recurring Express | Recurring owns the client purchase flow and its endpoints. It uses the shared SDK host, dialogs, validation, busy overlay, and handoff. [Recurring Express client](../recurring/assets/js/vipps-recurring-express.js) · [Shared runtime](../shared/checkout/js/checkout-runtime.js) |

## After

| Directory | Responsibility |
| --- | --- |
| `payment/checkout/` | Payment's integration with WooCommerce checkout. This is the home for the wallet and card Checkout Block adapters, the Store API payment bridge, and eventually the classic and pay-for-order adapters. The checkout README lives here and points to any entry points still elsewhere. |
| `payment/blocks/` | The blocks the plugin provides, with their registration, source, build configuration, and generated `dist/`. See the separate [editor-blocks job](editor-blocks.md). |
| `shared/checkout/` | Reusable checkout adapters and SDK helpers, with handle constants in `shared/checkout/VippsCheckoutAssets.class.php`. Wallet-specific registration and settings stay in `payment/checkout/`. [Shared checkout job](shared-checkout.md) |

## Implementation steps

1. Move the payment-specific contents of `payment/Blocks/Payment/` and its README into `payment/checkout/`. Update payment's PHP includes and script registration paths for wallet and card. Preserve class names, script handles, and Store API processing. The plugin-provided blocks move separately.
2. Keep the classic and pay-for-order files in place for the first move. Link to them from the relocated README, then move them in a further slice once their registrations and dependencies are clear.
3. Use the relocated README to map checkout entry points, localized data, and the PHP bridge. Carry descriptions of shared SDK behavior into the shared module README and link the two.

## Verify each step

- For the checkout directory move, verify that the wallet and card integrations still register and their script URLs resolve. Check the card logo URL, the ordinary WooCommerce redirect for card, and Recurring’s handle after the physical path changes.
- For the controller split, use the shared job's smoke checks. Verify that WooCommerce's redirect is cleared for an active widget attempt and that checkout submits only once.
- The module README should let someone find the relevant checkout implementation without first reading either gateway's payment lifecycle.

## Handoff smoke checks

- Switch tabs while a wallet or Recurring widget is active. The checkout page should stay loaded and retain the current attempt.
- Return from the app and revisit the original checkout through browser history. When a handoff marker calls for a refresh, the Blocks and Express history guards allow one refresh per path. Compare classic and pay-for-order separately because they have their own restored-page checks.
- Retry a WooCommerce order that Vipps has already authorized or paid. Check that checkout follows the merchant return URL and recovers the existing payment. [Checkout behavior](../payment/Blocks/Payment/README.md#sdk-lifecycle-and-recovery)

Keep the SDK backdrop focus guard for now. Review whether the current SDK still needs it during the later investigation of app-return and stale-page behavior.
