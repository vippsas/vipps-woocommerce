# Payment refactor plan

Working draft for discussion. This is a plan for independently testable changes. No implementation has started.

## Outcome and scope

For any payment issue, a maintainer should be able to start from the customer action, background job, or setting involved, find who owns the behavior, and identify its callers, data, and tests. Before changing a module, they should be able to tell which payment methods, integrations, and existing orders could be affected.

Start in `payment/`. Keep the bundled Recurring integration working. Marcus and Everyday own most of `recurring/`, so internal refactoring there is a separate discussion. Treat Login with Vipps as an integration boundary for a later session. Hosted Vipps Checkout is scheduled for deactivation on **30 April 2027**. Completed hosted Checkout orders are ePayment orders and can continue to be managed through ePayment.

## Where to start today

| Area | Entry points and where to look next |
| --- | --- |
| Plugin startup and upgrade | [woo-vipps.php](woo-vipps.php) loads [payment/payment.php](payment/payment.php) and [recurring/maybe_load.php](recurring/maybe_load.php). Follow `Vipps::register_hooks()` and gateway initialization for WooCommerce hooks. The recurring loader handles coexistence with the old standalone plugin. |
| One-time wallet and card | [WC_Gateway_Vipps](payment/WC_Gateway_Vipps.class.php) owns `process_payment()`, payment retry, capture, cancellation, and refund. [WC_Gateway_VippsCard](payment/WC_Gateway_VippsCard.class.php) inherits the one-time flow and falls back to the wallet gateway for settings outside its own form. [VippsApi](payment/VippsApi.class.php) builds the ePayment request and selects wallet or card. |
| Return, waiting page, webhook, and recovery | [Vipps](payment/Vipps.class.php) owns the return controller, AJAX waiting-page checks, callback entry point, and periodic scan. The gateway has separate return-poll and background status-processing methods. [check-order-status.js](payment/js/check-order-status.js) is the waiting-page client. |
| Express | Start at the Express REST methods and `create_and_process_express_order()` in [Vipps](payment/Vipps.class.php). Follow `create_partial_order()`, the shipping callback, and the gateway's `rest_order_set_shipping()` and `set_order_shipping_details()`. [VippsCallbackSessionHandler](payment/VippsCallbackSessionHandler.class.php) recovers the saved session. |
| Classic and Blocks checkout | [Classic checkout script](payment/js/vipps-classic-checkout.js), [Blocks payment adapters](payment/Blocks/Payment), and Store API registration in [Vipps](payment/Vipps.class.php). Recurring consumes some of these assets and registration helpers. |
| Editor blocks | [Block registration](payment/Blocks/woo-vipps-blocks.php) loads the generated files in `payment/Blocks/dist`. The current build command for those blocks lives in [payment/src/Blocks](payment/src/Blocks/package.json). |
| Hosted Checkout | [VippsCheckout](payment/VippsCheckout.class.php), [Checkout shipping methods](payment/VippsCheckoutShippingMethods.php), and [Checkout browser code](payment/js/vipps-checkout.js). Shared session, status, API, shipping, and admin branches also need an inventory. |
| Admin and merchant accounts | [VippsAdminSettings](payment/admin/settings/VippsAdminSettings.class.php) supplies the settings screen and save handlers. [React source and build configuration](payment/src/admin/settings) produce the loaded bundle under `payment/admin/settings/dist`. The gateway defines settings, MSN lookup, and credential selection. |
| Compatibility | [Payment compatibility hooks](payment/woo-vipps-compatibility.php), [Recurring development notes](recurring/DEVELOPMENT.md), and calls from Recurring into payment PHP and JS. Inventory the Login with Vipps touchpoints from the payment side for now. |

## Current behavior to capture

1. Standard checkout passes an existing WooCommerce order to the gateway. Express makes an anonymous partial order first because the normal checkout requires customer information and, for shippable orders, shipping. Both start or reuse an ePayment session and record the attempt on the order.
2. The initiation lock protects against simultaneous payment requests for the same order. On store return the controller intends one immediate poll, then shows the waiting page if the result is still pending. `$do_poll` lets developers exercise the callback path. Verify the conditional second poll noted in the code before assuming the network call count.
3. The callback records data and schedules work roughly a minute later, giving the return path time to finish. This covers shoppers who close the window. A periodic check covers missing or delayed callbacks, including shops whose firewall blocks them. The lock, queue delay, and periodic check each cover a different case.
4. Express uses the order's saved WooCommerce session and customer context to complete shipping. The session can only be reliably recovered once. Background processing uses a dedicated synchronous REST request for that recovery. It reloads the order and checks persisted shipping state before payment completion. WooCommerce and extensions need the restored context for cart and shipping behavior. WooCommerce also uses the customer location for VAT. Preserve the selected rate's cost and tax so the order total matches the authorized amount.
5. The gateway records authorization and completes the WooCommerce payment after any required Express shipping work. Authorization and capture are distinct. Capture may occur immediately for eligible orders or later through an order-status transition or an admin action. Iver confirmed that orders carry their MSN to distinguish test and live orders. Trace where each payment operation resolves the MSN before changing credential selection.

## Compatibility to verify in every relevant slice

- Trace known callers of `Vipps` and `WC_Gateway_Vipps`, including subclasses and other plugins. Keep established public entry points such as `Vipps::instance()->log()` callable. Record arguments, defaults, accepted inputs, return values, and side effects before changing a signature or moving behavior. A small delegating method can keep a public entry point stable.
- Inventory hooks and filters near each slice. Record arguments, data shapes, priority, when they fire, and who can replace the result. Capture original-provider payloads and historically translated payloads separately where callers see both.
- Trace persistent and asynchronous contracts. Include gateway IDs, existing order metadata, option keys, queued action names and arguments, callback and REST routes, and any URL or page dependency. Check upgrades where an order or scheduled job was created before the code changed. Verify HPOS and legacy WooCommerce storage where the slice touches storage.
- Trace asset dependencies including script handles, localized data, registration functions, and the source-to-shipped-bundle path. Exercise classic checkout and Checkout Blocks separately when both use the changed behavior.
- Add types to extracted internal boundaries where they describe observed data and improve the tests. Map existing PHP inputs and subclass overrides before adding types to published signatures. Provider payloads can omit fields or vary by source.

## Subprojects

Each subproject can be reviewed and verified on its own. If one needs several changes, keep its acceptance conditions and split the implementation into smaller reviews. Build a baseline before changing behavior. Leave pending live checks visible in the verification record.

| Subproject | Work | Exit checks |
| --- | --- | --- |
| 1. Payment map and regression baseline | Trace the flow and its stored data, hooks, job boundaries, and public entry points. Choose an automated test setup that can cover WooCommerce orders and hooks, and record how to use the two existing sandbox setups. Start with initiation, return and recovery, and Express shipping. | Two concurrent starts cannot create competing payments. Cover pending on return, polling disabled, callback without customer return, no callback, and the Express order before and after finalization. Record the outcomes observed today, including unexpected ones. |
| 2. One-time payment lifecycle and provider data | Give session initiation, status interpretation, and payment operations clear owners. Keep gateway entry points and card overrides usable. Map return, callback, and periodic status data before introducing a shared internal representation. Move one path at a time. | Wallet and card build the intended requests. Retry and reuse keep the correct attempt. Status tests cover representative historical payloads and missing optional fields. Hook consumers see compatible data. Verify MSN selection after a test/live switch for the existing-payment operations listed in the [branch inventory](refactor-notes.md#epayment-msn-selection). |
| 3. Express partial order and shipping | Give partial order creation, shipping quotes, and finalization explicit owners. Keep request and session handling close to the Express workflow, with clear calls into shared payment operations. Carry over the authenticated REST boundary where background processing needs it. | Shipping and VAT agree with the authorized amount. Verify original session restoration, saved-rate and pickup metadata, guest and logged-in checkout, return and background completion, and retry after an ambiguous REST response. Verify no duplicate shipping item or premature confirmation. |
| 4. Hosted Checkout retirement | Ship the cutoff guard and direct-page redirect before 30 April 2027. Map hosted routes, frontend, settings, shipping, API, metadata, and any remaining recurring integration. Agree on merchant or support handling for unfinished hosted orders. Remove obsolete code after verifying what survives. | At the cutoff, normal checkout uses the configured WooCommerce checkout, direct visits to the old page redirect there, and a stale browser cannot start a hosted session. Finalized pre-cutoff orders remain manageable with ePayment. Operators have an agreed path for unfinished orders. Changes inside Recurring are coordinated with Everyday. |
| 5. Checkout and settings navigation | Make classic, Blocks payment methods, editor blocks, and React admin readily traceable from entry points to source and runtime output. Clarify how admin forms read, validate, and save options. Keep changes to shared assets verifiable with Recurring. | A maintainer can locate and build the relevant source. Verify frontend availability, option round trips, and shared asset registrations touched by the slice. Merchant accounts and country settings retain their current meaning. |
| 6. Merchant configuration design | Inventory the separate payment, recurring, and Login with Vipps configurations and their test and live keysets. Use the recorded order MSN as a starting point for the historical-order contract. Consider country-specific MSNs once provider requirements and integration ownership are clearer. | Agree on new-order account selection, credential resolution for existing orders, and migration or rollback behavior before changing settings or storage. |

The cutoff guard can ship independently of the other refactor slices. Reconsider the reconciliation design after the baseline is in place, and simplify compatibility paths only when their remaining consumers are understood.

### Hosted Checkout cutoff and fallback

- Use one cutoff for hosted availability and new hosted sessions. Disable them starting at **00:00 CEST on 30 April 2027** (`2027-04-30T00:00:00+02:00`), independent of the shop's configured time zone. Gate WooCommerce's hosted page override and guard session initiation on the server, including requests from tabs already open at the cutoff. [Availability check](payment/WC_Gateway_Vipps.class.php#L1820) · [Page override](payment/VippsCheckout.class.php#L1350) · [Session start handler](payment/VippsCheckout.class.php#L456)
- Keep a lightweight redirect for direct visits to the retired hosted page, including pages that use the hosted shortcode. Resolve the destination from the shop's configured WooCommerce checkout page so the hosted page override cannot send the shopper back there. Check for a missing or identical destination to avoid loops. Keep the shopper's cart and preserve WooCommerce payment and order-received routes. [Page handler](payment/VippsCheckout.class.php#L316)
- Verify behavior immediately before and at the cutoff with a controllable clock, with the old activation setting still enabled, and with a hosted tab open across the boundary. Test classic and Blocks checkout destinations. Identify the Recurring hosted page override with Everyday so it cannot redirect affected shoppers back to retired Checkout. Verify capture and refund on a finalized hosted order through ePayment. [Recurring page override](recurring/includes/wc-vipps-recurring-checkout.php#L549)

## Verification and handoff

| Where | What it should cover |
| --- | --- |
| Automated tests | Use representative provider payloads for mapping and transition tests. Exercise WooCommerce integration for persisted orders, hook contracts, session behavior, queued jobs, capture or refund, and concurrency cases where possible. |
| Existing sandbox setups | Verify real wallet and Express flows, browser return, shipping and tax, callback processing, and the periodic recovery path. Exercise both classic and Blocks when affected. |
| Live environment | Record features that require an agreed live check. Card initiation is the known example because the test environment does not implement it. |

For each completed subproject, record the changes to entry points and persisted data, the tests and environments actually exercised, any cases still outstanding, and what happens if the change is reverted after orders or jobs have been created. Update the navigation map when ownership moves. At the end, distill proven navigation and verification guidance into `AGENTS.md`. Sign new explanatory comments consistently as CDX.

Branch observations and questions are in [refactor-notes.md](refactor-notes.md).
