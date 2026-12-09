# Payment refactor branch notes

8 December 2026 · CDX · Static review. No payment flows run.

These notes complement the [refactor plan](refactor.md). Observations below identify code to trace or behavior to verify.

## Discussion for tomorrow

1. **Merchant account on an existing order.** Iver confirmed that orders are tagged with their MSN. The ePayment call paths below show where today's code uses the configured merchant or an explicit MSN. Verify the intended behavior for an existing payment after a test/live switch. Using the current MSN to initiate a new payment is likely intentional.
2. **A single explicit poll can be followed by another.** The return controller polls a pending order, then calls `check_payment_status()`. That helper can poll again when WooCommerce remains pending but the stored Vipps status is beyond initiated. The controller already comments on this. Capture the triggering case and decide later whether the additional request is doing useful recovery work. Also trace what the waiting-page AJAX request can do with polling disabled at return. [Return controller](payment/Vipps.class.php#L5167) · [Payment status helper](payment/WC_Gateway_Vipps.class.php#L2434) · [Waiting-page AJAX](payment/Vipps.class.php#L4652)
3. **Shipping and attempt markers are written at different points.** `set_order_shipping_details()` saves `_vipps_shipping_set` up front to narrow the duplicate-shipping window. Background reconciliation later reads it as evidence that the REST operation finished. The return poll can set `_vipps_attempt_finalized` before its shipping block, whereas background reconciliation sets that marker after checking shipping. What happens if a shipping extension fails after the early save or the request stops mid-flight? Verify what is persisted, which path can recover, and when confirmation may fire. [Shipping writer](payment/WC_Gateway_Vipps.class.php#L3218) · [Return poll](payment/WC_Gateway_Vipps.class.php#L2476) · [Background reconciliation](payment/WC_Gateway_Vipps.class.php#L3704)
4. **Could a poll handle all successful finalization?** Keep recording callback data on the order and evaluate whether the delayed worker can poll when a pending order still needs work. A verified callback status may still be useful for terminal failures. Compare data and preserve historical hook and filter payloads before simplifying canonicalization. See the [post-extraction Express finalization job](refactor-jobs/express-finalization.md#investigate-using-polled-details-for-finalization). [Current callback and worker](payment/WC_Gateway_Vipps.class.php#L3547)
5. **Hosted Checkout cutoff on 30 April 2027.** Keep the direct-page redirect reachable even after hosted availability is disabled. Check what happens if a payment has been authorized remotely but the local hosted order is still missing shipping or customer data when the service shuts down. Also check when finalized orders may retain a Checkout session ID and which gateway reads still branch on it. [Payment details lookup](payment/WC_Gateway_Vipps.class.php#L2702) · [Hosted Checkout controller](payment/VippsCheckout.class.php)

## ePayment MSN selection

The gateway's current MSN comes from the configured live MSN or the test MSN when test mode is active and a test MSN is configured. The API uses the selected MSN to construct the request headers. This inventory describes the checked-in payment calls. [Gateway selection](payment/WC_Gateway_Vipps.class.php#L453) · [API headers](payment/VippsApi.class.php#L72)

| Operation | MSN used |
| --- | --- |
| Start an ePayment session through `process_payment()` | `epayment_initiate_payment()` selects the current gateway MSN. Likely appropriate for a new payment. The same API method starts a new retry session when applicable. [Initiation](payment/VippsApi.class.php#L492) |
| Check an existing payment's status | `epayment_get_payment()` accepts an explicit MSN and otherwise uses the current gateway MSN. The gateway's ePayment status path takes the fallback, including when `process_payment()` checks whether it can reuse an existing session. The WooCommerce unpaid-order check also takes the fallback. [API lookup](payment/VippsApi.class.php#L1213) · [Gateway lookup](payment/WC_Gateway_Vipps.class.php#L2768) · [Session reuse](payment/WC_Gateway_Vipps.class.php#L1937) · [Unpaid-order check](payment/Vipps.class.php#L2387) |
| Resolve the order from a webhook when a pending-order lookup misses | This call passes the verified webhook's MSN explicitly to `epayment_get_payment()`. [Webhook fallback](payment/Vipps.class.php#L2684) |
| Capture an existing payment | `epayment_capture_payment()` selects the current gateway MSN. [Capture](payment/VippsApi.class.php#L1143) |
| Cancel an existing payment | `epayment_cancel_payment()` selects the current gateway MSN. [Cancellation](payment/VippsApi.class.php#L1116) |
| Refund an existing payment | `epayment_refund_payment()` selects the current gateway MSN. [Refund](payment/VippsApi.class.php#L1174) |
| Read the payment event log | `epayment_get_payment_log()` selects the current gateway MSN. [Event log](payment/VippsApi.class.php#L1244) |

## Interfaces to preserve or inventory first

| Interface | Evidence and next check |
| --- | --- |
| Gateway methods and hooks | `Vipps::instance()->log()` has external callers per Iver. Card inherits wallet gateway methods and some options. Inventory the order-lock filters and action, callback hooks, failure redirect, and shipping filters with signature, context, and firing order. |
| Provider payloads | The webhook entry point accepts both `msn` and `merchantSerialNumber`. Callback processing constructs fields it needs from different event formats. `woo_vipps_callback_received` still receives a third argument, currently an empty transaction array. Sample the shapes exposed by receipt, status, and Express hooks before moving normalization. |
| Lock and queue | Initiation requests a 10-second lease and can wait up to five seconds. Return polling also uses the order lock. The default lock is a WordPress option row with expiry and release. The delayed callback and periodic scan are separate from it. Verify which locks cover each write, and whether fallback behavior relies on timing or on persisted guards. |
| Order state | Start with `_vipps_orderid`, `_vipps_status`, `_vipps_init_timestamp`, `_vipps_attempt_finalized`, callback data, and saved Express session, shipping rate, and finalization markers. Record the reader, writer, first supported format, and any behavior when missing. |
| REST finalization | A synchronous internal request restores the specific WooCommerce session saved with the order. The callback session handler can recover it reliably once, per Iver. Order billing and shipping and the WooCommerce customer location both matter. Reload after the request and check the stored result. Include selected shipping tax, confirmation ordering, and extensions expecting cart/session state in the regression cases. |
| Recurring consumers | Recurring Express uses payment's button rendering, terms, cart save/restore helpers, and classic checkout script. Its Blocks script uses the shared widget registration function. Exercise these consumers when moving a helper, changing an enqueue condition, or replacing a JS entry point. |
| Login with Vipps | Payment has installation and activation UI plus settings links. Iver confirmed that Login with Vipps enqueues the local button component as `vipps-button-webcomponent` when WooCommerce Vipps is active. Preserve that handle if asset registration moves. Detailed coordination belongs in a later session. |
| Frontend source | `payment/src/Blocks` builds registered editor-block assets. A second build configuration exists under `payment/src/admin/blocks`. Confirm whether it still has consumers before treating it as legacy. Blocks payment methods and classic checkout scripts have separate runtime entry points from the editor blocks. |

## Checkout integration follow-up

The [checkout integration job](refactor-jobs/checkout-integration.md) has the implementation sequence for `payment/checkout/`. The [editor-blocks job](refactor-jobs/editor-blocks.md) covers the move of block registration, sources, build, and `dist/` into `payment/blocks/`. The tab-switch investigation is deferred well beyond this extraction.

- The wallet and Recurring Blocks adapters currently register the same payment script. Recurring hardcodes its path under `payment/`. The first planned change is to give both sides shared handle constants and one registration path so payment can relocate the script without a corresponding change in Recurring. [Wallet Blocks adapter](payment/Blocks/Payment/Vipps.class.php#L73) · [Recurring Blocks adapter](recurring/includes/wc-vipps-recurring-blocks-support.php#L51)
- Preserve the current SDK handoff during the extraction. The Blocks controller can run its reload check on focus or when the tab becomes visible if a handoff marker exists. The Express handler in `vipps.js` tracks whether the page left the foreground first. Check whether returning to an in-progress tab can still discard the SDK context, and distinguish that from the intended refresh of an old page after app return and payment completion. Trace classic and pay-for-order behavior separately. [Blocks reload listeners](payment/Blocks/Payment/js/wc-payment-method-vipps.js#L200) · [Express foreground handling](payment/js/vipps.js#L427) · [Classic and pay-for-order README](payment/Blocks/Payment/README.md)

## Payment module boundaries

- **Express and hosted Checkout.** Move the session handler together with restoration into Express. It currently reads the order ID from global `$Vipps`, and the gateway writes `_vipps_sessiondata`. Map the payment-start writer and the shipping callback and REST readers before moving the code. Preserve the one reliable recovery and synchronous REST boundary. Hosted Checkout can call Express during the transition. The dependency runs from hosted Checkout to Express. [Session handler](payment/VippsCallbackSessionHandler.class.php) · [Session writer](payment/WC_Gateway_Vipps.class.php#L4130)
- **Compatibility.** The old Kustom/Klarna adapter has a loader in the compatibility file, and `Vipps` separately checks `KCO` before defaulting the payment method. Decide which behavior should survive when Kustom provides Vipps in its own window. Keep the transition notice decision separate from removal of the payment adapter. [Compatibility loader](payment/woo-vipps-compatibility.php#L125) · [Default gateway check](payment/Vipps.class.php#L3977)
- **QR codes.** Move the controller with its existing registration conditions, custom post type, metadata, admin routes, and remote synchronization behavior. Use the feature README to document how local and remote records are linked. [QR controller](payment/VippsQRCodeController.class.php#L45)
- **Admin banners.** Move the current class to `payment/admin/banners/` beside `payment/admin/settings/`. Preserve the `vipps_dismiss_notice` AJAX action, the `_vipps_dismissed_notices` option and dismissal keys, and the logo path when relocating the class. A rewrite can follow separately. [Banner controller](payment/VippsDismissibleAdminBanners.class.php#L62)

## Fulfilments branch

Iver noted that a separate branch connects independent WooCommerce order-line fulfilments to partial ePayment capture. It needs order-line bookkeeping for what was captured and what remains. This is the main reason to preserve the current restriction on manual refunds before capture. When the branch is ready, trace the exact metadata, how retries reconcile local and remote state, and how refunds and cancellation interact with an order that is only partly captured. These are merge-review items based on Iver's description of the branch. [Refund guard](payment/WC_Gateway_Vipps.class.php#L986) · [Capture entry point](payment/WC_Gateway_Vipps.class.php#L2148)

## Constraints confirmed by Iver

- The initial scope is `payment/`. Recurring is primarily Marcus and Everyday's area, with integration and some settings work by Iver.
- The delayed callback and periodic fallback are part of a stable production flow. The current orchestration can be redesigned once its behavior is understood and tests can catch regressions.
- Iver confirmed the hosted Checkout cutoff on 9 December 2026. The notice reads “Dagens Vipps Checkout-løsning deaktiveres 30. april 2027”. Use 00:00 CEST at the start of 30 April 2027. Finalized Checkout orders remain manageable as ePayment orders.
- Payment has two existing test setups using sandbox merchants. Card requires a live environment check. The repository includes [Recurring manual tests](recurring/tests/manual/manual-tests.md). Identify existing payment checks and any harness outside the checkout before choosing new tooling.
- Country, MSN, and credential configuration across payment, recurring, and login remain open design questions. Keep test and live behavior visible. Use CDX for new signed explanatory comments. Write durable `AGENTS.md` guidance after the plan and verification conventions have been established.
