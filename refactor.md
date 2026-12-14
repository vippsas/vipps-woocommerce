# Payment refactor plan

Working draft for discussion. The module layout below describes the planned changes.

## Outcome and scope

For any payment issue, a maintainer should be able to start from the customer action, background job, or setting involved, find who owns the behavior, and identify its callers, data, and tests. Before changing a module, they should be able to tell which payment methods, integrations, and existing orders could be affected.

Start in `payment/`. Keep the bundled Recurring integration working. Everyday manages the changes in `recurring/`. Agree on shared interfaces with them before moving files their adapters consume. Treat Login with Vipps as an integration boundary for a later session. Hosted Vipps Checkout is scheduled for deactivation on **30 April 2027**. Existing hosted orders keep the operations supported by their original payment method, including the gateway refund restriction for historical bank transfers.

## Where to start today

| Area | Entry points and where to look next |
| --- | --- |
| Plugin startup and upgrade | [woo-vipps.php](woo-vipps.php) loads [payment/payment.php](payment/payment.php) and [recurring/maybe_load.php](recurring/maybe_load.php). Follow `Vipps::register_hooks()` and gateway initialization for WooCommerce hooks. The recurring loader handles coexistence with the old standalone plugin. |
| One-time wallet and card | [WC_Gateway_Vipps](payment/WC_Gateway_Vipps.class.php) delegates `process_payment()` to the [lifecycle module](payment/lifecycle/README.md) and handles capture, cancellation and refund. [WC_Gateway_VippsCard](payment/WC_Gateway_VippsCard.class.php) inherits the one-time flow and falls back to the wallet gateway for settings outside its own form. [VippsApi](payment/VippsApi.class.php) builds the ePayment request and selects wallet or card. |
| Return, waiting page, webhook, and recovery | [Vipps](payment/Vipps.class.php) owns the return controller, AJAX waiting-page checks, callback entry point and cron registration. The lifecycle module handles the periodic scan, return polling and background reconciliation. [check-order-status.js](payment/js/check-order-status.js) is the waiting-page client. |
| Express | Start at the Express REST methods and `create_and_process_express_order()` in [Vipps](payment/Vipps.class.php). Follow `create_partial_order()`, the shipping callback, and the gateway's `rest_order_set_shipping()` and `set_order_shipping_details()`. [VippsCallbackSessionHandler](payment/VippsCallbackSessionHandler.class.php) recovers the saved session. |
| Classic and Blocks checkout | [Classic checkout script](payment/checkout/js/vipps-classic-checkout.js), [Payment checkout module](payment/checkout/README.md), which owns the wallet and card adapters and the Store API bridge. Recurring consumes some of these assets and registration helpers. |
| Editor blocks | [Block registration](payment/blocks/woo-vipps-blocks.php) loads the generated files in `payment/blocks/dist`. The current build command for those blocks lives in [payment/src/blocks](payment/src/blocks/package.json). |
| Hosted Checkout | [VippsCheckout](payment/VippsCheckout.class.php), [Checkout shipping methods](payment/VippsCheckoutShippingMethods.php), and [Checkout browser code](payment/js/vipps-checkout.js). Shared session, status, API, shipping, and admin branches also need an inventory. |
| Admin and merchant accounts | [VippsAdminSettings](payment/admin/settings/VippsAdminSettings.class.php) supplies the settings screen and save handlers. [React source and build configuration](payment/src/admin/settings) produce the loaded bundle under `payment/admin/settings/dist`. The gateway defines settings, MSN lookup, and credential selection. |
| QR codes | [VippsQRCodeController](payment/VippsQRCodeController.class.php) registers the post type, admin screens, and local synchronization hooks. [VippsApi](payment/VippsApi.class.php#L1293) supplies the remote operations. |
| Dismissible admin banners | [VippsDismissibleAdminBanners](payment/VippsDismissibleAdminBanners.class.php) renders the Login with Vipps and Kustom transition banners and handles dismissal. [Admin JavaScript](payment/js/admin.js#L404) sends the dismissal request. |
| Compatibility | [Payment compatibility hooks](payment/woo-vipps-compatibility.php), [Recurring development notes](recurring/DEVELOPMENT.md), and calls from Recurring into payment PHP and JS. Inventory the Login with Vipps touchpoints from the payment side for now. |

## Payment module sketch

`Vipps` remains the public interface for the payment side. Keep established methods callable and delegate to the module that owns the behavior. The WooCommerce wallet and card classes remain gateway adapters. Trace when WooCommerce instantiates them and when `Vipps::gateway()` obtains the singleton before moving constructor hooks. Revisit a shared public interface later if there is a concrete need across payment and Recurring.

| Proposed home | Responsibility |
| --- | --- |
| `payment/payment.php` and `Vipps` | Startup and stable public interface. See the [façade and startup job](refactor-jobs/payment-facade.md). |
| `payment/gateways/` | Optional late home for the wallet and card WooCommerce adapters and a common abstract parent. See the [gateway module proposal](refactor-jobs/payment-gateways.md). |
| `payment/checkout/` | WooCommerce payment integration, including Checkout Block adapters, the Store API payment bridge, classic checkout, and pay-for-order. See the [checkout integration job](refactor-jobs/checkout-integration.md). |
| `payment/blocks/` | The plugin's Badge and Buy Now blocks, with their registration, source, and build output. See the [editor-blocks job](refactor-jobs/editor-blocks.md). |
| `shared/checkout/` | Shared checkout code, styles, SDK registration, and asset contracts used by payment and Recurring. See the [shared checkout job](refactor-jobs/shared-checkout.md). |
| `shared/button/` | Bundled button web component and its stable WordPress handle. See the [button README](shared/button/README.md). |
| `shared/branding/` and `shared/images/` | Brand and country rules, artwork, and image selection for payment and Recurring. See the [branding README](shared/branding/README.md). |
| `payment/express/` | Anonymous partial orders, eligibility and confirmation, shipping quotes, and finalization. Owns the callback session handler and recovery of the saved session, customer, and cart. See the [Express extraction job](refactor-jobs/express.md). |
| `payment/vipps_checkout/` | Retiring hosted Checkout controller, shipping classes, and feature-specific glue. Hosted Checkout can depend on Express for session and shipping behavior. See the [hosted Checkout job](refactor-jobs/hosted-checkout.md). |
| `payment/compatibility/` | Theme and third-party plugin workarounds, including review of the old Kustom/Klarna adapter. See the [compatibility job](refactor-jobs/compatibility.md). |
| `payment/qr-codes/` | QR code registration, admin screens, post type and metadata, and synchronization. See the [QR code job](refactor-jobs/qr-codes.md). |
| `payment/settings/` | Runtime defaults, validation, legacy settings, and migrations, accessed through the WooCommerce gateways. See the [payment settings job](refactor-jobs/payment-settings.md). |
| `payment/admin/settings/` | The React settings UI and PHP bridge to the WooCommerce save path. See the [admin settings job](refactor-jobs/admin-settings.md). |
| `payment/admin/banners/` | Admin banner rendering and dismissal. The initial move preserves behavior. See the [admin banners job](refactor-jobs/admin-banners.md). |
| `payment/lifecycle/` | Owns starts, retries, locking, status interpretation, return polling, queued callbacks and periodic recovery. See the [module README](payment/lifecycle/README.md) and the [payment lifecycle job](refactor-jobs/payment-lifecycle.md). |
| `payment/operations/` | Candidate home for capture, refund, cancellation, and authorization release. See the [payment operations job](refactor-jobs/payment-operations.md). |
| `payment/api/` | Candidate home for provider transport, authentication, and payloads. See the [API job](refactor-jobs/api.md). |

## Current behavior to capture

1. Standard checkout passes an existing WooCommerce order to the gateway. Express makes an anonymous partial order first because the normal checkout requires customer information and, for shippable orders, shipping. Both start or reuse an ePayment session and record the attempt on the order.
2. The initiation lock protects against simultaneous payment requests for the same order. On store return the controller normally polls once, then shows the waiting page if the result is still pending. `$do_poll` lets developers exercise the callback path.
3. The callback records data and schedules work roughly a minute later, giving the return path time to finish. This covers shoppers who close the window. A periodic check covers missing or delayed callbacks, including shops whose firewall blocks them. The lock, queue delay, and periodic check each cover a different case.
4. Express uses the order's saved WooCommerce session and customer context to complete shipping. The session can only be reliably recovered once. Background processing uses a dedicated synchronous REST request for that recovery. It reloads the order and checks persisted shipping state before payment completion. WooCommerce and extensions need the restored context for cart and shipping behavior. WooCommerce also uses the customer location for VAT. Preserve the selected rate's cost and tax so the order total matches the authorized amount.
5. The gateway records authorization and completes the WooCommerce payment after any required Express shipping work. Authorization and capture are distinct. Capture may occur immediately for eligible orders or later through an order-status transition or an admin action. The order does not record the merchant serial number (MSN) used to initiate the payment. Track this in the separate [payment attempt MSN job](refactor-jobs/payment-attempt-msn.md).

## Compatibility to verify in every relevant slice

- Give components used by both one-time payments and bundled Recurring an explicit shared home and interface. Each gateway should work with the other disabled. A maintainer changing one gateway's code should be able to tell when they are touching a dependency of the other. See the [checkout integration job](refactor-jobs/checkout-integration.md) for the first example.
- Trace known callers of `Vipps` and `WC_Gateway_Vipps`, including subclasses and other plugins. Keep established public entry points such as `Vipps::instance()->log()` callable. Record arguments, defaults, accepted inputs, return values, and side effects before changing a signature or moving behavior. A small delegating method can keep a public entry point stable.
- Inventory hooks and filters near each slice. Record arguments, data shapes, priority, when they fire, and who can replace the result. Capture original-provider payloads and historically translated payloads separately where callers see both.
- Trace persistent and asynchronous contracts. Include gateway IDs, existing order metadata, option keys, queued action names and arguments, callback and REST routes, and any URL or page dependency. Check upgrades where an order or scheduled job was created before the code changed. Verify HPOS and legacy WooCommerce storage where the slice touches storage.
- Trace asset dependencies including script handles, localized data, registration functions, and the source-to-shipped-bundle path. Exercise classic checkout and Checkout Blocks separately when both use the changed behavior.
- Preserve asset cache keys when moving registration code. Where a script uses `filemtime()`, carry over which file determines its version so local edits still invalidate the cache during development. Raise changes to the version source or timing for discussion before implementing them. [Widget SDK example](shared/checkout/README.md)
- Keep the version sources separate. `WOO_VIPPS_VERSION` is the Payment version reported in its API headers. The combined plugin version is in the root plugin header, and `WC_VIPPS_RECURRING_VERSION` is the Recurring version. The values can coincide and can also advance independently. [Payment version](payment/payment.php) · [Combined plugin header](woo-vipps.php) · [Recurring version](recurring/recurring.php)
- Add types to extracted internal boundaries where they describe observed data and improve the tests. Map existing PHP inputs and subclass overrides before adding types to published signatures. Provider payloads can omit fields or vary by source.

## Subprojects

Each subproject can be reviewed and verified on its own. **Start with the shared checkout asset contract**, then move the payment-side checkout integration. Capture current behavior before moving it. Build a baseline before changing behavior in later slices too. Leave pending live checks visible in the verification record.

| Subproject | Work | Exit checks |
| --- | --- | --- |
| First implementation. [Shared checkout](refactor-jobs/shared-checkout.md) and [WooCommerce checkout integration](refactor-jobs/checkout-integration.md) | Start with shared script handles and remove Recurring's dependency on a literal payment path. Separate the reusable Blocks controller from wallet registration and move the payment adapters and README to `payment/checkout/` in focused changes. | Verify shared registration with the one-time gateway disabled and smoke-test the Blocks handoff after the controller split. Locate the PHP and JavaScript entry points from the module READMEs. |
| 1. Payment map and regression baseline | Trace the flow and its stored data, hooks, job boundaries, and public entry points. Choose an automated test setup that can cover WooCommerce orders and hooks, and record how to use the two existing sandbox setups. Start with initiation, return and recovery, and Express shipping. | Record the outcome of concurrent starts, including one that outlasts the lock lease, and of a delayed callback job that runs after a retry. Cover pending on return, polling disabled, callback without customer return, no callback, and the Express order before and after finalization. Record the outcomes observed today, including unexpected ones. |
| 2. One-time payment lifecycle and provider data | Give the [lifecycle](refactor-jobs/payment-lifecycle.md), [financial operations](refactor-jobs/payment-operations.md), and [API client](refactor-jobs/api.md) clear owners. Keep gateway entry points and card overrides usable. Map return, callback, and periodic status data before introducing a shared internal representation. Move one path at a time. | Wallet and card build the intended requests. Retry and reuse keep the correct attempt. Status tests cover representative historical payloads and missing optional fields. Hook consumers see compatible data. Verify MSN selection after a test/live switch for the existing-payment operations listed in the [branch inventory](refactor-notes.md#epayment-msn-selection). |
| 3. [Express partial order and shipping](refactor-jobs/express.md) | Give partial order creation, shipping quotes, and finalization explicit owners. Keep request and session handling close to the Express workflow, with clear calls into shared payment operations. Carry over the authenticated REST boundary where background processing needs it. | Shipping and VAT agree with the authorized amount. Verify original session restoration, saved-rate and pickup metadata, guest and logged-in checkout, return and background completion, and retry after an ambiguous REST response. Verify no duplicate shipping item or premature confirmation. |
| After the Express extraction. [Express finalization and reconciliation](refactor-jobs/express-finalization.md) | Make order readiness explicit and preserve session recovery. | Verify shipping, VAT and customer details before completion, including interrupted requests. |
| After hosted Checkout retirement. [Webhook-triggered polling](refactor-jobs/webhook-polling.md) | Use polled payment details for both success and failure. Retain webhook payloads for debugging. | Verify no extra lookup after a completed return, recovery without a return or webhook, and compatible hook payloads. |
| 4. [Hosted Checkout extraction and retirement](refactor-jobs/hosted-checkout.md) | Move hosted Checkout into `payment/vipps_checkout/` and verify the module while the service is still active. Ship the cutoff guard and direct-page redirect before 30 April 2027. Agree on handling for unfinished hosted orders, then remove obsolete code after the cutoff. | Verify a hosted purchase before the cutoff. At the cutoff, normal checkout uses the configured WooCommerce checkout, visits to the retired page redirect there, and old tabs cannot start hosted sessions. Verify ePayment operations on finalized ePayment orders and existing refund behavior on historical bank transfers. Check whether older orders still need hosted payment-details reads. |
| 5. [Plugin-provided editor blocks](refactor-jobs/editor-blocks.md) | Give Badge, Buy Now, and cart Buy Now a home in `payment/blocks/` with their registration, source, build configuration, and generated `dist/`. | Build from the new location and verify saved blocks still resolve in the editor and on the storefront. |
| 6. Runtime settings, admin settings, and banners | Start the [runtime settings extraction](refactor-jobs/payment-settings.md) with existing migrations and keep the WooCommerce gateway entry points. Give [React settings](refactor-jobs/admin-settings.md) and [banners](refactor-jobs/admin-banners.md) their own admin homes. | Verify historical upgrade cases and repeat execution. Check settings round trips and banner dismissals in their respective jobs. Merchant accounts and country settings retain their current meaning. |
| Independent fix. [Record the payment attempt’s MSN](refactor-jobs/payment-attempt-msn.md) | Persist the originating MSN with the provider reference and use it for later operations on that payment. | Verify retries, test/live switches, unavailable credentials, and older orders without a recorded MSN. |
| 7. [Merchant configuration design](refactor-jobs/api.md#merchant-configuration-follow-up) | Inventory the separate payment, recurring, and Login with Vipps configurations and their test and live keysets. Consider country-specific MSNs once provider requirements and integration ownership are clearer. | Agree on new-order account selection, credential resolution for existing orders, and migration or rollback behavior before changing settings or storage. |

The cutoff guard can ship independently of the other refactor slices. Reconsider the reconciliation design after the baseline is in place, and simplify compatibility paths only when their remaining consumers are understood.

After the classic checkout move is tested, see the [jQuery follow-up](refactor-jobs/checkout-jquery.md) for removing direct script dependencies and preserving the legacy event contracts that are still in use.

### Checkout handoff and module documentation

Preserve the handoff behavior merged from master. The [checkout job](refactor-jobs/checkout-integration.md#handoff-smoke-checks) covers tab switches, browser-history restoration, and recovery of an existing payment.

Give each extracted module a colocated README. A maintainer should be able to begin there and find the module's responsibilities, PHP and JavaScript entry points, caller-facing hooks and assets, relevant persisted state, and build and verification steps. Describe timing or compatibility constraints that are easy to miss, and link to adjacent modules where their behavior matters. Keep the repository map short and link to these READMEs for detail.

### Hosted Checkout cutoff and fallback

- Use one cutoff for hosted availability and new hosted sessions. Disable them starting at **00:00 CEST on 30 April 2027** (`2027-04-30T00:00:00+02:00`), independent of the shop's configured time zone. Gate WooCommerce's hosted page override and guard session initiation on the server, including requests from tabs already open at the cutoff. [Availability check](payment/WC_Gateway_Vipps.class.php#L1820) · [Page override](payment/VippsCheckout.class.php#L1365) · [Session start handler](payment/VippsCheckout.class.php#L477)
- Keep a lightweight redirect for direct visits to the retired hosted page, including pages that use the hosted shortcode. Resolve the destination from the shop's configured WooCommerce checkout page so the hosted page override cannot send the shopper back there. Check for a missing or identical destination to avoid loops. Keep the shopper's cart and preserve WooCommerce payment and order-received routes. [Page handler](payment/VippsCheckout.class.php#L331)
- Verify behavior immediately before and at the cutoff with a controllable clock, with the old activation setting still enabled, and with a hosted tab open across the boundary. Test classic and Blocks checkout destinations. Everyday owns the Recurring page override and the shortcode that can start a session on a direct visit. The [hosted Checkout job](refactor-jobs/hosted-checkout.md) covers payment-side checks for existing orders after sunset.

### Future integration with WooCommerce fulfilments

An existing branch uses WooCommerce's experimental fulfilments feature to capture only the order lines being delivered. Keep that branch's merge and financial behavior review separate from the first checkout extraction. When extracting capture, cancellation, and refund logic, account for the future need to reconcile line-level amounts with the payment's authorization, captures, refunds, and remaining balance. Preserve the current rule that blocks manual WooCommerce refunds before capture. Such a refund can make it unclear how much to capture and how much to release. [Current refund guard](payment/WC_Gateway_Vipps.class.php#L986)

Before merging the fulfilments branch, review the line-level bookkeeping against existing orders and actual ePayment results. Cover separate deliveries, split quantities if supported, taxes and discounts, rounding, refunds after a partial capture, and cancellation of what remains authorized. Verify that replayed or concurrent fulfilments and a retry after remote capture succeeds but the local write fails cannot double-capture or lose track of a capture. Check that older orders and orders without fulfilments can still be captured and refunded through their existing paths.

## Verification and handoff

| Where | What it should cover |
| --- | --- |
| Automated tests | Use representative provider payloads for mapping and transition tests. Exercise WooCommerce integration for persisted orders, hook contracts, session behavior, queued jobs, capture or refund, and concurrency cases where possible. |
| Existing sandbox setups | Verify real wallet and Express flows, browser return, shipping and tax, callback processing, and the periodic recovery path. Exercise both classic and Blocks when affected. |
| Live environment | Record features that require an agreed live check. Card initiation is the known example because the test environment does not implement it. |

For each completed subproject, record the changes to entry points and persisted data, the tests and environments actually exercised, any cases still outstanding, and what happens if the change is reverted after orders or jobs have been created. Update the navigation map when ownership moves. At the end, distill proven navigation and verification guidance into `AGENTS.md`. Sign and date new explanatory comments, especially comments about the change being made. Use `CDX YYYY-MM-DD` for Codex comments.

Branch observations and questions are in [refactor-notes.md](refactor-notes.md).
