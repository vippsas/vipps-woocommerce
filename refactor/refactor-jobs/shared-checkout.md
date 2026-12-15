# Extract shared checkout assets and SDK code

## Before

Both Blocks adapters register the payment script, and Recurring resolves a path inside `payment/`. That script defines the reusable controller and also registers wallet using `vipps_data`. Recurring Express loads `vipps-gw` for UI and SDK helpers alongside one-time Express code. [Recurring registration](../../recurring/includes/wc-vipps-recurring-blocks-support.php#L51) · [Current wallet adapter](../../payment/checkout/js/wc-payment-method-vipps.js) · [Recurring Express](../../recurring/assets/js/vipps-recurring-express.js)

## After

- `woo-vipps.php` loads `shared/shared.php` before payment and bundled Recurring. That bootstrap loads `shared/checkout/VippsCheckoutAssets.class.php`, which defines shared handles including `vipps-gw`, `vipps-classic-checkout`, and `wc-payment-method-vipps`. The registration owner keeps the physical paths.
- `shared/checkout/` owns reusable checkout code and registration for the assets it provides. Wallet and Recurring supply their own method settings. The plugin can load the shared code with either gateway family disabled.
- First centralize registration. Everyday updates the Recurring adapter to use that registration before the payment script moves. Then separate the reusable Blocks controller from wallet registration. Keep wallet's existing handle and have both adapters depend on the shared controller. The [payment checkout job](checkout-integration.md) owns the wallet and card adapters.
- Extract the shared SDK host, dialog and validation factories, busy overlay, and handoff helpers from the original gateway script. Keep the existing `vipps-gw` handle and leave one-time Express behavior with payment. Trace Recurring's globals, translations, styles, and initialization order before switching its dependency.
- Preserve `vipps-button-webcomponent` for Login with Vipps. Admin and block-editor previews must still be able to load the local button without requesting the Widget SDK, with the correct pre- or post-brand-merge variant. [Current SDK and button registration](../../payment/Vipps.class.php#L1191)

## Verify

Before and after the initial registration change, request Blocks handles before `wp_enqueue_scripts` with wallet only, Recurring only, and both enabled. Verify that each dependency resolves. For the controller and helper extractions, smoke-test one-time-only, recurring-only, and both enabled. Check that method registration stays distinct and there is one SDK host when both run. Use the [handoff smoke checks](checkout-integration.md#handoff-smoke-checks) to verify the behavior merged from master.

## Blocks extraction status

Wallet and Recurring now request the same controller through the [shared asset registration](../../shared/checkout/VippsCheckoutAssets.class.php). Each keeps its existing entry script and method settings. PHP registration and JavaScript method registration were checked with wallet only, Recurring only, and both adapters loaded in either order. Iver confirmed that Blocks, classic checkout, pay-for-order, and Express worked after the JavaScript extraction. The [module README](../../shared/checkout/README.md) maps the new entry points.

## JavaScript extraction status

- SDK host, dialogs, confirmation validation, overlays, and handoff helpers moved to the [shared checkout runtime](../../shared/checkout/js/checkout-runtime.js). Recurring Express and the Blocks controller depend on its handle. One-time Express uses `vipps-express-checkout` for [`express-checkout.js`](../../payment/express/js/express-checkout.js). Card Blocks, hosted Checkout, and the order-status checker load config and strings through `vipps-checkout-config`. The standalone purchase landing page declares the Express handle directly. The legacy `vipps-gw` handle is a transitional, opt-in alias for the former single-handle bundle. Review whether to remove it later.
- Classic checkout and pay-for-order submission now live in the [shared classic controller](../../shared/checkout/js/classic-checkout-controller.js). The [payment entry](../../payment/checkout/js/vipps-classic-checkout.js) owns wallet button selection and reads `VippsClassicCheckoutMethods`. Recurring still adds its method through that existing contract and preserves the subscription gateway-change exception. [Recurring configuration](../../recurring/includes/wc-vipps-recurring-express-checkout.php#L118)
- The two bundled button scripts, registration, and markup renderer now live in [shared/button](../../shared/button/README.md). The Widget SDK, admin and editor previews, and Login with Vipps continue to use `vipps-button-webcomponent`. Payment calls the shared button registrar from its existing hook.
- Shared checkout owns the remote Widget SDK registration and its script tag marker. Payment invokes the registrar with the existing file modification time. The shared stylesheet loads ahead of the existing Payment and Recurring checkout styles.

PHP and JavaScript checks with stubs covered early registration, shared localization, a single SDK host, classic method bindings, and the pay-for-order guard. The dependency checks also covered configuration-only consumers, the conditional Express enqueue, explicit purchase-page loading, and the opt-in legacy alias. The next browser check covers image rendering for both branding configurations.

## Shared brand images

Runtime images from `payment/img/` and `recurring/assets/images/` now live under `shared/images/`. [VippsBrandImages](../../shared/branding/VippsBrandImages.class.php) selects the artwork for each surface. The existing payment and Recurring gateway APIs delegate to it. Both Kustom integrations recognize the prior bundled default in stored settings. See the [image README](../../shared/images/README.md) for the surface-specific rules and verification scope.

The [shared image cleanup job](shared-image-cleanup.md) records the unused artwork candidates and the remaining PNG duplicate.

## Checkout configuration and translations

Frontend publication now lives in [VippsCheckoutConfig](../../shared/checkout/VippsCheckoutConfig.class.php). Payment still builds both base arrays. The [shared checkout README](../../shared/checkout/README.md#frontend-configuration-and-translations) lists the two PHP filters and explains when contributors must register them.

The frontend handle, global names, base payloads, and late enqueue timing are preserved. The public `Vipps::script_add_vippslocale()` method remains callable, including for the separate `vipps-admin` localization. Review ownership of individual defaults when moving the data producers. Verify that each gateway can contribute on its own, the two contributions coexist, and the globals are printed before their consumers.
