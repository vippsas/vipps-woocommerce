# Extract shared checkout assets and SDK code

## Before

Both Blocks adapters register the payment script, and Recurring resolves a path inside `payment/`. That script defines the reusable controller and also registers wallet using `vipps_data`. Recurring Express loads `vipps-gw` for UI and SDK helpers alongside one-time Express code. [Recurring registration](../recurring/includes/wc-vipps-recurring-blocks-support.php#L51) · [Blocks controller](../payment/Blocks/Payment/js/wc-payment-method-vipps.js) · [Recurring Express](../recurring/assets/js/vipps-recurring-express.js)

## After

- `woo-vipps.php` loads `shared/shared.php` before payment and bundled Recurring. That bootstrap loads `shared/checkout-assets.php`, which defines shared handles including `vipps-gw`, `vipps-classic-checkout`, and `wc-payment-method-vipps`. The registration owner keeps the physical paths.
- `shared/checkout/` owns reusable checkout code and registration for the assets it provides. Wallet and Recurring supply their own method settings. The plugin can load the shared code with either gateway family disabled.
- First centralize registration. Everyday updates the Recurring adapter to use that registration before the payment script moves. Then separate the reusable Blocks controller from wallet registration. Keep wallet's existing handle and have both adapters depend on the shared controller. The [payment checkout job](checkout-integration.md) owns the wallet and card adapters.
- Extract the shared SDK host, dialog and validation factories, busy overlay, and handoff helpers from `vipps.js` in a separate change. Keep the existing `vipps-gw` handle and leave one-time Express behavior with payment. Trace Recurring's globals, translations, styles, and initialization order before switching its dependency.
- Preserve `vipps-button-webcomponent` for Login with Vipps. Admin and block-editor previews must still be able to load the local button without requesting the Widget SDK, with the correct pre- or post-brand-merge variant. [Current SDK and button registration](../payment/Vipps.class.php#L1222)

## Verify

Before and after the initial registration change, request Blocks handles before `wp_enqueue_scripts` with wallet only, Recurring only, and both enabled. Verify that each dependency resolves. For the controller and helper extractions, smoke-test one-time-only, recurring-only, and both enabled. Check that method registration stays distinct and there is one SDK host when both run. Preserve reload and handoff behavior. The tab-switch investigation remains deferred.

## Blocks extraction status

Wallet and Recurring now request the same controller through the [shared asset registration](../shared/checkout-assets.php). Each keeps its existing entry script and method settings. PHP registration and JavaScript method registration were checked with wallet only, Recurring only, and both adapters loaded in either order. Browser checkout and SDK handoff still need a WooCommerce smoke test. The [module README](../shared/checkout/README.md) maps the new entry points.
