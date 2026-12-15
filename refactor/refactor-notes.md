# Payment refactor branch notes

Updated 9 December 2026 · CDX · Static review. No payment flows run.

These notes complement the [refactor plan](refactor.md). Observations below identify code to trace or behavior to verify.

## Findings and open questions

1. **Merchant account on an existing order.** New payment attempts store their originating MSN. Orders predating the change still depend on the configured merchant. The inventory below describes current account selection. The [payment attempt MSN job](refactor-jobs/payment-attempt-msn.md) covers persistence, retries, and older orders.
2. **Return polling and interrupted shipping.** The return controller and waiting-page checks now use the Woo status returned by the poll. A pending order with unchanged `AUTHORIZED` or `SALE` can resume if the attempt is unfinalized. The public payment status helper still polls for other callers. Verify the waiting page with delayed shipping in WooCommerce. [Return controller](../payment/Vipps.class.php#L3100) · [Stored payment status](../payment/lifecycle/VippsPaymentLifecycle.class.php#L261) · [Waiting-page AJAX](../payment/Vipps.class.php#L2857)
3. **Populating partial orders and finalizing payment attempts.** [`VippsExpress::populate_partial_order()`](../payment/express/VippsExpress.class.php#L213) now sets `_vipps_shipping_set` after the final save. The [shipping recovery notes](../payment/lifecycle/README.md#how-shipping-survives-an-interrupted-request) cover the order lock, partial line saves and retries. Use `VippsExpress::is_order_populated($order)` to read that marker across retries. Iver confirmed that the separate `_vipps_attempt_finalized` marker means WooCommerce has successfully handled the attempt. Check whether the marker can persist if WooCommerce fails to apply the outcome, since it is assigned before the status transition. Also check the periodic scan's raw `CANCEL` shortcut, which bypasses the marker. Verify recovery with a slow shipping extension and real WooCommerce storage. [Return poll](../payment/lifecycle/VippsPaymentLifecycle.class.php#L275) · [Background reconciliation](../payment/lifecycle/VippsPaymentLifecycle.class.php#L664)
4. **Webhook-triggered polling.** Agreed for a [future lifecycle job](refactor-jobs/webhook-polling.md) after hosted Checkout retirement. Keep the original event for debugging and use a poll to resolve both successful and failed payments when the delayed worker still has work to do.
5. **Hosted Checkout cutoff on 30 April 2027.** Keep the direct-page redirect reachable even after hosted availability is disabled. Check what happens if a payment has been authorized remotely but the local hosted order is still missing shipping or customer data when the service shuts down. Also check when populated partial orders may retain a Checkout session ID and which gateway reads still branch on it. [Payment details lookup](../payment/gateways/WC_Gateway_Vipps.class.php#L2119) · [Hosted Checkout controller](../payment/vipps_checkout/VippsCheckout.class.php)
6. **Confirmation email delay.** Iver confirmed that poll and callback processing work after the Express session move. [Review the callback delay](refactor-jobs/payment-lifecycle.md#review-confirmation-email-timing) for shoppers who never return, accounting for actual scheduler latency and overlap with return polling.

## ePayment MSN selection

The gateway's current MSN comes from the configured live MSN or the test MSN when test mode is active and a test MSN is configured. The API uses the selected MSN to construct the request headers. This inventory describes the checked-in payment calls. [Gateway selection](../payment/gateways/WC_Gateway_Vipps.class.php#L414) · [API headers](../payment/api/VippsApi.class.php#L108)

| Operation | MSN used |
| --- | --- |
| Start an ePayment session through `process_payment()` | `epayment_initiate_payment()` selects the current gateway MSN. It records the selected MSN with the reference. Retry requires the same environment. [Initiation](../payment/api/VippsApi.class.php#L527) |
| Check an existing payment's status | `epayment_get_payment()` uses the saved MSN for an order, including reuse and unpaid-order checks. Older orders retain the previous fallback. [API lookup](../payment/api/VippsApi.class.php#L1248) · [Gateway lookup](../payment/gateways/WC_Gateway_Vipps.class.php#L2185) · [Session reuse](../payment/lifecycle/VippsPaymentLifecycle.class.php#L181) · [Unpaid-order check](../payment/Vipps.class.php#L2139) |
| Resolve the order from a webhook when a pending-order lookup misses | This call passes the verified webhook's MSN explicitly to `epayment_get_payment()`. [Webhook fallback](../payment/Vipps.class.php#L2399) |
| Capture an existing payment | `epayment_capture_payment()` uses the recorded MSN, falling back only for older orders. [Capture](../payment/api/VippsApi.class.php#L1180) |
| Cancel an existing payment | `epayment_cancel_payment()` uses the recorded MSN, falling back only for older orders. [Cancellation](../payment/api/VippsApi.class.php#L1153) |
| Refund an existing payment | `epayment_refund_payment()` uses the recorded MSN, falling back only for older orders. [Refund](../payment/api/VippsApi.class.php#L1209) |
| Read the payment event log | `epayment_get_payment_log()` uses the recorded MSN, falling back only for older orders. [Event log](../payment/api/VippsApi.class.php#L1280) |

## Interfaces to preserve or inventory first

| Interface | Evidence and next check |
| --- | --- |
| Gateway methods and hooks | `Vipps::instance()->log()` has external callers per Iver. Card inherits wallet gateway methods and some options. Inventory the order-lock filters and action, callback hooks, failure redirect, and shipping filters with signature, context, and firing order. |
| Provider payloads | The webhook entry point accepts both `msn` and `merchantSerialNumber`. Callback processing constructs fields it needs from different event formats. `woo_vipps_callback_received` still receives a third argument, currently an empty transaction array. Sample the shapes exposed by receipt, status, and Express hooks before moving normalization. |
| Lock and queue | Initiation requests a 10-second lease and can wait up to five seconds. Return polling also uses the order lock. The default lock is a WordPress option row with expiry and release. The delayed callback and periodic scan are separate from it. Verify which locks cover each write, and whether fallback behavior relies on timing or on persisted guards. |
| Order state | Start with `_vipps_msn`, `_vipps_orderid`, `_vipps_status`, `_vipps_init_timestamp`, `_vipps_attempt_finalized`, callback data, and the saved Express session, shipping rate, `_vipps_shipping_line_saved` and `_vipps_shipping_set`. Record the reader, writer, first supported format, and any behavior when missing. |
| Populating partial orders via REST | A synchronous internal request restores the specific WooCommerce session saved with the order. The callback session handler can recover it reliably once, per Iver. Quoting rates needs the cart and customer. Applying a stored rate does not require the original session. See [original-cart handling](refactor-jobs/express-original-cart.md) before changing restoration or callback timing. Reload after the request and check the stored result. Include selected shipping tax, confirmation ordering, and extensions expecting cart/session state in the regression cases. |
| Recurring consumers | Recurring Express uses payment's button rendering, terms, cart save/restore helpers, and classic checkout script. Its Blocks script uses the shared widget registration function. Exercise these consumers when moving a helper, changing an enqueue condition, or replacing a JS entry point. |
| Login with Vipps | Payment has installation and activation UI plus settings links. Iver confirmed that Login with Vipps enqueues the local button component as `vipps-button-webcomponent` when WooCommerce Vipps is active. Preserve that handle if asset registration moves. Detailed coordination belongs in a later session. |
| Frontend source | `payment/src/blocks` builds registered editor-block assets. A second build configuration exists under `payment/src/admin/blocks`. Confirm whether it still has consumers before treating it as legacy. Blocks payment methods and classic checkout scripts have separate runtime entry points from the editor blocks. |

## Checkout integration follow-up

The [shared checkout job](refactor-jobs/shared-checkout.md) covers the shared asset contract and SDK extraction. The [checkout integration job](refactor-jobs/checkout-integration.md) covers `payment/checkout/` and records the handoff smoke checks. The [editor-blocks job](refactor-jobs/editor-blocks.md) covers block registration, sources, build, and `dist/` in `payment/blocks/`.

- The wallet and Recurring Blocks adapters request the controller through `VippsCheckoutAssets::register_blocks_payment_controller()`. Recurring's Blocks adapter now depends on the shared handle. It can load without the wallet entry script. [Shared checkout module](../shared/checkout/README.md) · [Recurring Blocks adapter](../recurring/includes/wc-vipps-recurring-blocks-support.php#L51)
- Master removed the focus and visibility reload listeners from the Blocks and Express handoff helpers. Keep the SDK backdrop focus guard in the shared runtime because focus shifts may affect the dialog separately. Review whether the current SDK still needs the guard in the later handoff investigation. History restoration still uses a handoff marker. [Handoff smoke checks](refactor-jobs/checkout-integration.md#handoff-smoke-checks) · [Shared runtime](../shared/checkout/js/checkout-runtime.js)

## Payment module boundaries

- **Country and branding.** The shared branding module owns the country and currency rules, default payment brand, and image selection. The public country helpers on `Vipps` delegate to it. Recurring keeps its own country setting and migration, and uses the country for the post-merge logo, button color, and automatic capture when enabled for Denmark or Finland. [Shared branding module](../shared/branding/README.md) · [Recurring migration and branding](../recurring/includes/wc-gateway-vipps-recurring.php#L2604)
- **Express and hosted Checkout.** [Session management](../payment/express/README.md) now lives in Express. The handler still reads the order ID from global `$Vipps`. Keep the synchronous REST boundary and preserve the original session filter callback. Hosted Checkout consumes Express helpers. Express must run with hosted Checkout absent.
- **Compatibility.** The old Kustom/Klarna adapter loads through `VippsCompatibility`, and `Vipps` separately checks `KCO` before defaulting the payment method. Decide which behavior should survive when Kustom provides Vipps in its own window. Keep the transition notice decision separate from removal of the payment adapter. [Compatibility loader](../payment/compatibility/VippsCompatibility.class.php) · [Default gateway check](../payment/Vipps.class.php#L2768)
- **QR codes.** The [QR module](../payment/admin/qr-codes/README.md) maps local posts to merchant redirects. The module loads its own assets on the QR list and editor. Registration stays at Payment startup.
- **Admin banners.** The [banner module](../payment/admin/banners/README.md) sits beside settings. General admin notices share its dismissal mechanism. The rewrite and Kustom notice retirement remain separate decisions.

## Fulfilments branch

Iver noted that a separate branch connects independent WooCommerce order-line fulfilments to partial ePayment capture. It needs order-line bookkeeping for what was captured and what remains. This is the main reason to preserve the current restriction on manual refunds before capture. When the branch is ready, trace the exact metadata, how retries reconcile local and remote state, and how refunds and cancellation interact with an order that is only partly captured. These are merge-review items based on Iver's description of the branch. [Refund guard](../payment/gateways/WC_Gateway_Vipps.class.php#L902) · [Capture entry point](../payment/gateways/WC_Gateway_Vipps.class.php#L1816)

## Constraints confirmed by Iver

- The initial scope is `payment/`. Recurring is primarily Marcus and Everyday's area, with integration and some settings work by Iver.
- The delayed callback and periodic fallback are part of a stable production flow. The current orchestration can be redesigned once its behavior is understood and tests can catch regressions.
- Iver confirmed the hosted Checkout cutoff on 9 December 2026. The notice reads “Dagens Vipps Checkout-løsning deaktiveres 30. april 2027”. Use 00:00 CEST at the start of 30 April 2027. Existing ePayment orders retain their capture and refund paths. Historical bank transfers retain their gateway refund restriction. A hosted session ID can still route a details read to the hosted service after sunset.
- Payment has two existing test setups using sandbox merchants. Card requires a live environment check. The repository includes [Recurring manual tests](../recurring/tests/manual/manual-tests.md). Identify existing payment checks and any harness outside the checkout before choosing new tooling.
- Country, MSN, and credential configuration across payment, recurring, and login remain open design questions. Keep test and live behavior visible. Use CDX for new signed explanatory comments. Write durable `AGENTS.md` guidance after the plan and verification conventions have been established.
