# One-time payment lifecycle

Start here when one WooCommerce order has several payment attempts, a customer comes back before payment is ready, or the store has to finish the order without the customer.

[VippsPaymentLifecycle](VippsPaymentLifecycle.class.php) decides when to start or reuse a payment, when to change an order and when to hand it to WooCommerce for completion. Wallet and card share this flow. Express and hosted Vipps Checkout also use reconciliation. Recurring has its own flow.

The existing public methods on [WC_Gateway_Vipps](../gateways/WC_Gateway_Vipps.class.php) and [Vipps](../Vipps.class.php) remain the entry points. The lifecycle calls back through those objects where the original code used overridable methods. This keeps the actual gateway instance, including card settings, and lets existing integrations keep calling the same methods. Both classes load this file because the gateway can be loaded lazily.

## Where to start debugging

| Symptom | First place to look | What to compare |
| --- | --- | --- |
| A second click fails or sends the shopper back to an old window | [Start](VippsPaymentLifecycle.class.php#L8) and [existing attempt](VippsPaymentLifecycle.class.php#L183) | Woo status, lock result, provider status, saved URL and retry count |
| Payment was authorized but the customer is still waiting | [Return poll](VippsPaymentLifecycle.class.php#L296) | Stored and polled status **after interpretation**, Woo status, `_vipps_shipping_set` and `_vipps_attempt_finalized` |
| Callback arrived but nothing happened | [Receipt](VippsPaymentLifecycle.class.php#L467) and [worker](VippsPaymentLifecycle.class.php#L541) | Receipt time, scheduled action, reference on job, order and saved payload, and whether the order was still pending |
| No return and no usable callback | [Periodic scan](VippsPaymentLifecycle.class.php#L628) and [individual check](VippsPaymentLifecycle.class.php#L657) | Payment method, creation date, initiation time, reference and payment attempt finalization marker |
| Express is still pending after the delayed callback or periodic failsafe | [set_order_status_by_payment_details()](VippsPaymentLifecycle.class.php#L704) | REST result, reloaded order, shipping marker and saved callback data |
| Provider and Woo statuses disagree | [Normalization](VippsPaymentLifecycle.class.php#L934), [interpretation](VippsPaymentLifecycle.class.php#L901) and [transaction metadata](VippsPaymentLifecycle.class.php#L866) | Provider state, legacy status, interpreted status and the path that acted on it |

## One order, several attempts

Classic checkout, pay-for-order, the [Store API bridge](../checkout/VippsStoreApiPaymentBridge.class.php) and [Express](../express/VippsExpress.class.php#L935) reach the gateway's `process_payment()`. Express first creates an anonymous partial order. The Woo order ID and key stay stable. The [API client](../api/VippsApi.class.php#L527) builds an attempt-specific reference and idempotency key using the retry count. It saves the reference as `_vipps_orderid` and the transaction ID before sending the request.

1. `woo_vipps_before_process_payment` runs before the [order lock](VippsPaymentLifecycle.class.php#L1009). A start waits up to five seconds for a ten-second lease. The order must be pending or failed.
2. With an existing `_vipps_init_timestamp`, check the current payment at Vipps. An open session can reuse its saved `_vipps_orderurl` only within the same environment. Authorization or completion instead issues a merchant return URL with a separate recovery token. The original return token remains valid.
3. If the lookup fails temporarily or returns an unfamiliar state, show a checkout error and keep the same attempt for the next lookup. The gateway already translates HTTP 402 and 404 to `CANCEL`, so those responses count as known outcomes.
4. Only when the outcome is known and a new attempt is needed does `woo_vipps_enable_payment_retry` receive the proposed decision, order, interpreted status and next retry count. A permitted retry increments `_vipps_retry_count`. Refusing it cancels the Woo order.
5. A new start saves the Woo session cookie on the order only for partial orders that still need to be populated, then requests payment. Success stores the URL, timestamp, callback and return token hashes, sets `_vipps_status` to `CREATED`, clears the recovery token and `_vipps_attempt_finalized`, then runs `woo_vipps_before_redirect_to_vipps`. Reuse and recovery return earlier.

A duplicate reference has a separate [409 fallback](VippsPaymentLifecycle.class.php#L149). See the [initiation baseline](../../refactor/refactor-jobs/payment-initiation-baseline.md) for the unresolved timeout and retry cases. The API saves [the merchant serial number](../../refactor/refactor-jobs/payment-attempt-msn.md) as `_vipps_msn` with `_vipps_orderid` before sending the request.

The status lookup uses the recorded merchant. Recovery of an already authorized payment remains possible across a test/live switch. Before reopening the payment page or incrementing the retry counter, the lifecycle checks that both MSNs resolve to the same environment. Missing credentials or an environment mismatch stop the restart with a notice and a log entry. A new retry in the same environment uses the newly selected merchant. Older orders without an MSN use the configured merchant until a new attempt is created.

### Shipping session and browser return

[Express initiation](VippsPaymentLifecycle.class.php#L83) and [hosted Checkout session creation](../vipps_checkout/VippsCheckout.class.php#L532) call [save_session_in_order()](../gateways/WC_Gateway_Vipps.class.php#L2640). It saves the customer ID in the Woo session and the session cookie in `_vipps_sessiondata` on the order. The [shipping callback](../express/VippsExpressShipping.class.php#L1113) arrives without browser cookies and needs the original cart and customer for rates and VAT.

The periodic failsafe used to restore sessions inside the cron job. One run could process several Express orders, and we found that only the first session could be restored reliably. The periodic failsafe and delayed callback worker now use a [separate REST request](../express/VippsExpress.class.php#L1312) for each partial order that needs population. The endpoint currently restores the original session even for address-only orders. Applying a quoted rate does not require that session. See [original-cart handling and callback timing](../../refactor/refactor-jobs/express-original-cart.md).

Ordinary wallet and card starts skip that save. A retry on a populated partial order also skips it. Browser return still uses the limited or recovery token and records the order in the returning browser's `_vipps_session_orders`, even when the shopper returns in another browser.

## Three ways to finish

### Normal path when the shopper returns

The [return controller](../Vipps.class.php#L2985) verifies the session and normally polls once for a pending order. The poll takes the order lock without waiting and reloads the order. A busy lock or lookup error leaves the previous Woo status in place.

Repeated polls usually see an unchanged initiated payment and skip order writes. An unchanged `AUTHORIZED` or `SALE` can still need work if the previous request saved the provider status before populating the partial order. Resume that attempt unless `_vipps_attempt_finalized` is set. Check the provider value here because the legacy interpreter also groups `REFUNDED` under `authorized`.

If Woo still reports `pending`, the [waiting page](../assets/js/check-order-status.js) calls `Vipps::ajax_check_order_status()` after three seconds. Each check reads the Woo order and may poll Vipps once if it is still pending. Only a `waiting` response schedules another check. The delay is three seconds for the first 15 seconds, five seconds until one minute, then ten seconds. Slow requests never overlap. The controller's `$do_poll` switch controls only the initial return poll.

The original eCom flow had to wait for a callback. A static file made that wait cheap. Now the store can ask Vipps directly even when no callback arrives. Callback receipt and the browser checks run independently.

Use [get_payment_status](VippsPaymentLifecycle.class.php#L282) to interpret the status already stored on the order. The return controller and waiting page use it after checking Woo status. Cancellation and refund handlers use it after their own payment details refresh. The public gateway method [check_payment_status](VippsPaymentLifecycle.class.php#L286) can also poll and finalize the payment attempt on a pending order when the stored status has advanced. The [hosted Checkout session poll](../vipps_checkout/VippsCheckout.class.php#L717) still uses that behavior.

### First failsafe when the shopper never returns

The name “callback” dates from an API where each order had its own callback. For ePayment the plugin subscribes to webhook events and uses the payment reference to match an event to an attempt. The plugin requires this subscription for timely recovery, but delivery of an individual event is never guaranteed. Hosted Vipps Checkout still has its own callback.

A shopper can authorize payment and close the window without coming back to the store. In that case the return poll never runs, so the callback worker can finish the order without the shopper.

The callback can also arrive just as the shopper returns. Processing both immediately used to cause duplicate confirmation emails or duplicate Express shipping lines. Making the return poll wait for the callback handler could delay the shopper. The store therefore records the callback immediately and delays the worker by about a minute. Usually the return poll has already finished the order by then.

The [HTTP controller](../Vipps.class.php#L2206) verifies and routes the request. For ePayment the controller selects ABORTED, EXPIRED, AUTHORIZED and TERMINATED for callback handling. Receipt checks merchant and reference, saves `_vipps_callback_received_at` and `_vipps_callback_data`, then fires `woo_vipps_callback_received` with order, payload and an empty transaction array.

When investigating a suspected firewall problem, distinguish the two timestamps.

- `_vipps_callback_received_at` records when the store received a callback, even if the return poll had already finished the order. Starting an ePayment attempt with a new reference clears this timestamp. Resuming the same attempt preserves it.
- `_vipps_callback_timestamp` supplies **Vipps response** on the order screen. Its name dates from when callbacks were the main source of payment results. The return poll uses the local time. The callback worker and periodic failsafe use the timestamp supplied by Vipps when available, otherwise the local time. This field alone cannot tell you whether a callback arrived.

Action Scheduler runs `woo_vipps_action_process_callback` in group `woo-vipps` about a minute later. Its arguments are order ID, Checkout flag, webhook flag, payment reference and MSN. The worker checks the queued MSN against the stored payload and the payload against the order's recorded MSN. Jobs queued before MSN support can omit the fifth argument. The worker requires a matching reference on job, order and stored payload before processing **or clearing** anything. A matching job clears the payload if Woo has already moved on. For a pending order it builds payment details from the event and calls `set_order_status_by_payment_details()`. A failed shipping check leaves the payload available.

The callback worker builds an `aggregate` so that `normalizePaymentDetails()` can supply the same `transactionSummary` to code written for different Vipps APIs. The old eCom payment data lacked both an aggregate and a currency. Today the worker uses the currency from the callback amount, copies the amount for an authorization and fills the other balances with zeroes. Those zeroes describe what the worker assumes from the event.

For a fresh authorization the worker saves those initial balances before Woo completes payment. This lets the [refund panel](../operations/refunds.md#manual-refund-eligibility) recognize an uncaptured payment without an extra request. If the order already records any captured, refunded or cancelled amount, even zero, the callback leaves those balances alone. A periodic poll can replace them with a complete aggregate from Vipps. A merchant may have used the portal since authorization, so financial operations still [refresh accounting from ePayment](../operations/README.md).

### Second failsafe when the store never receives the callback

If a firewall blocks the callback, the store has no payload and never schedules the callback worker. The periodic job independently asks Vipps about pending payments. This lets the store recover even when the shopper never returned and no callback arrived. It also covers delayed callbacks and unsuccessful worker runs.

`vipps_cron_missing_callback_hook` scans pending `vipps` and `vipps_card` orders created in the last seven days. Each needs a reference and an initiation timestamp at least eight minutes old. A marked `_vipps_attempt_finalized` skips that order. The scan fetches provider details, handles raw `CANCEL` directly and otherwise calls `set_order_status_by_payment_details()` with retry disabled.

The first periodic check adds an order note before contacting Vipps. It records whether a callback had reached the store at that point. A later callback can explain why the note says none had arrived even though `_vipps_callback_received_at` is now set. Compare that timestamp with `_vipps_periodic_check_started`, the time the note was recorded. Later checks still poll and log without repeating the note. A new ePayment reference clears both timestamps.

The order lock protects starts, return polling and the shipping writers described below. The delayed worker and periodic scan do not hold this lock across the REST request. The endpoint takes it in the request that restores the session. Preserve the lock extension points `woo_vipps_lock_order`, `woo_vipps_order_locked` and `woo_vipps_unlock_order`.

## Return polling, the delayed callback worker and the periodic failsafe

| Decision | Poll on customer return | Delayed callback worker and periodic failsafe |
| --- | --- | --- |
| Source | [Gateway lookup](../gateways/WC_Gateway_Vipps.class.php#L2197) | Reconstructed callback details or a fresh lookup |
| Express shipping | Runs in the shopper request after `woo_vipps_express_checkout_get_order_status` with the payment details | Calls the [shipping endpoint](../gateways/WC_Gateway_Vipps.class.php#L2451) synchronously. That request currently restores the original session in isolation. Reloads the order even after a timeout |
| Payment attempt finalization marker | Written for a terminal outcome after checking required shipping. A missing address leaves the attempt open until the session times out and the order is cancelled | Written for a terminal outcome after checking required shipping |
| Retry on failure | Allowed for eligible orders | The delayed worker allows retry for eligible orders. The periodic failsafe disables it |
| Authorization balances | Saves the balances from the poll with the transaction metadata. The refund panel can then identify an uncaptured payment without another lookup. | The callback initializes balances from the authorization event. The periodic failsafe saves the balances supplied by a complete payment aggregate. |
| Direct sale (`SALE`) | Saves details from the return poll before Woo completion | Fetches and saves fresh details before Woo completion because the queued callback can be stale. The periodic failsafe shares this code and currently makes the extra lookup too |

[Retry eligibility](VippsPaymentLifecycle.class.php#L270) accepts ordinary ePayment or an order with shipping set.

## Why payment statuses are interpreted

Older APIs exposed order statuses such as `CAPTURED` and `REFUNDED`. When the API supplied only a log of operations, the plugin derived an order status from that history. When ePayment brought back an explicit status, the field was called `state`. The plugin exposes both `state` and `status` so existing hooks and filters can keep using the older field. Preserve each hook's values and compatibility fields such as `orderId`, `transactionSummary` and `transactionLogHistory` when changing normalization.

The [current ePayment state model](https://developer.vippsmobilepay.com/docs/APIs/epayment-api/api-guide/concepts/#payment-states) starts at `CREATED` and ends at `ABORTED`, `EXPIRED`, `AUTHORIZED` or `TERMINATED`. After authorization the state stays `AUTHORIZED` even after capture, refund or cancellation of the reservation. `CAPTURED`, `REFUNDED` and `CANCELLED` are [operation events](https://developer.vippsmobilepay.com/docs/APIs/webhooks-api/events/). Check the payment aggregate to determine how much remains available to capture or refund.

The [interpreter](VippsPaymentLifecycle.class.php#L901) groups these values by what the plugin can do next. The result describes the payment attempt. A cancelled attempt can still leave the Woo order eligible for another attempt.

| Input | Interpretation | Meaning |
| --- | --- | --- |
| `CREATED` | `initiated` | The payment exists and we are waiting for a result. |
| `AUTHORIZED` | `authorized` | Authorization succeeded. Read the balances before moving money. |
| `ABORTED`, `EXPIRED`, `TERMINATED` | `cancelled` | This attempt ended without authorization. |
| `INITIATE` | `initiated` | Hosted Checkout can have a session before a payment exists at Vipps. Older ePayment attempts also used this value. |
| `CANCEL` | `cancelled` | The gateway uses this for a closed session or a lookup it treats as definitive. |
| `SALE` | `complete` | Immediate capture. The plugin supplies this value for successful Finnish bank transfers. |
| Missing or unrecognized value | `unknown` | Leave the outcome open for a later check. |

The Vipps APIs have changed somewhat over the years. The last group of aliases in the interpreter lets us read older orders. Spelling variants such as `AUTHORISED` carry no special meaning. Historical `CAPTURED` and `REFUNDED` both imply prior authorization and map to `authorized`.

The delayed callback worker and periodic failsafe share `set_order_status_by_payment_details()`, which checks literal `AUTHORIZED` and `SALE` when choosing completion. Check this method and the return poll before adding a state. The gateway's [payment_complete](../gateways/WC_Gateway_Vipps.class.php#L2457) handles autocapture and WooCommerce completion. Capture, refund and release remain gateway operations.

## When Woo’s stock hold expires

The merchant chooses how long Woo holds stock. Vipps controls how long a shopper can pay. Either timer can expire first, so [the unpaid-order filter](VippsPaymentLifecycle.class.php#L1072) checks the current payment when Woo proposes cancellation. It respects an earlier veto.

- For ePayment, including Express, allow cancellation when Vipps reports a cancelled payment or returns HTTP 402 or 404. An empty response, a missing or unfamiliar state, or another lookup error blocks cancellation. If Woo cancelled the order during an outage, the store might be unable to release the reservation at Vipps and the periodic scan would skip the cancelled order.
- For an order with a saved hosted session, [Vipps Checkout](../vipps_checkout/README.md#stock-hold) decides using the session state.

The **90-minute address check** runs separately during return polling. Hosted Checkout gives shoppers time to enter an address and choose shipping. Express usually resolves much faster but uses the same grace period. If payment succeeded, shipping details are missing and Woo has neither address, a poll more than 90 minutes after initiation cancels the order. No job is scheduled for that deadline.

## How shipping survives an interrupted request

[`VippsExpress::is_order_populated()`](../express/README.md#populating-a-partial-order) reads `_vipps_shipping_set`. This marker means [`VippsExpress::populate_partial_order()`](../express/VippsExpress.class.php#L213) finished addresses, any shipping line and tax, customer assignment, extension hooks and the final order save. Address-only orders also get this marker. Earlier versions wrote it at the start to discourage duplicate lines. Existing markers are still honored.

The return poll, [shipping REST endpoint](../gateways/WC_Gateway_Vipps.class.php#L2451) and [hosted Checkout gateway switch](../vipps_checkout/VippsCheckout.class.php#L185) take the same order lock and reload the order before writing. The REST endpoint returns HTTP 409 on contention before restoring the session. The poll leaves the order for a later check. The gateway switch asks the shopper to retry. A hook calling the writer recursively in the same request gets `false`. Callers outside the plugin must also hold the order lock and use a fresh order.

After the REST call, the worker checks the reloaded order because a timeout can occur even when population succeeded. If the order is still unpopulated, the worker leaves `_vipps_attempt_finalized` unset. The periodic failsafe can then poll Vipps and try again. We deliberately rely on that schedule to avoid maintaining a separate retry and backoff policy for the callback worker.

A lock cannot undo a partial save. Inspect these records if the order is still pending without `_vipps_shipping_set`.

- The Vipps shipping item carries `_vipps_shipping_base_total`, the order total before applying shipping. If only the item survived, a retry reuses it and computes the total from that base plus the saved shipping amount and tax.
- The temporary order field `_vipps_shipping_line_saved` records that the line, totals and special shipping hook have been handled. A retry skips that work when it finds both the line and this field. Completion clears the temporary field.
- A hook interrupted during execution can run again. Extensions should guard their own external side effects. The order lock has a finite lease, so test slow extensions separately.

## What a finalized attempt means

`_vipps_attempt_finalized` is intended to mean that WooCommerce has successfully handled the outcome of this payment attempt. That includes recording a failure or cancellation. A Vipps authorization alone is insufficient when Woo still needs to populate the partial order.

The periodic failsafe skips a marked attempt even if another plugin later puts the order back into `pending`. Starting a new attempt clears the marker.

The return poll, delayed callback worker and periodic failsafe call [save_attempt_outcome()](VippsPaymentLifecycle.class.php#L854) after asking Woo to apply the outcome. The helper checks the Woo order object and sets the timestamp only once the order has left `pending`. If Woo leaves it pending, the callback worker retains its payload and the periodic job can try again. The periodic job also uses this helper after a direct `CANCEL` because the gateway can report cancellation without transaction details.

The marker cannot prevent concurrent processing. A periodic scan may already have read the pending order when the shopper returns. The delay before the first scan reduces the chance of overlap.

## When a failed payment can be retried

See the [payment state map](../operations/README.md#payment-states-for-one-order) for the distinction between a failed attempt and a paid order moved back to Failed or Pending. `payment_prevents_restart()` checks for finished capture, a positive captured amount, a capture timestamp or a Woo paid or completed date. Any one blocks a new Vipps payment even if the initiation timestamp is missing. The gateway checks this under the payment lock as well as when deciding whether to offer a retry.

A finalized attempt can be a failure. That marker alone must allow the normal retry checks to run. When Vipps has authorized an attempt that Woo has yet to handle, the existing attempt lookup can recover it without a new charge.

The return poll and waiting-page checks pass `$allow_retry = true` so the shopper can retry from the failure page via pay-for-order. The delayed callback worker is the first failsafe for shoppers who never return. It also passes `true` because a shopper may still be waiting or returning from the app. A failure should have the same retry policy whichever request handles it first.

The periodic failsafe passes `false`. At this point the plugin assumes the shopper has left and cancels failed payments. A payment that is still in progress can remain pending.

When called, `woo_vipps_cancel_failed_orders` receives `false`, the order and the interpreted Vipps status. For example, both `TERMINATED` and `EXPIRED` become `cancelled`. The original provider status remains in `_vipps_status`. The periodic failsafe handles raw `CANCEL` before reaching this filter.

Allowing retry leaves the choice of `failed` or `cancelled` to the merchant's `status_on_fail` setting for eligible orders. An ineligible order, an invalid setting or a true result from `woo_vipps_cancel_failed_orders` forces cancellation. Returning false from the filter cannot override those other restrictions.

## Regression checks

Run from the repository root with PHP 8. Each script is independent and uses local fixtures.

- `php tests/payment-initiation.php` covers wallet, card, reuse, retry, paid recovery, lookup failure and overlapping start hooks.
- `php tests/payment-callback-attempt.php` covers a stale job for attempt A after B starts, missing references and duplicate jobs.
- `php tests/payment-reconciliation.php` covers pending and failed polls, Express return and periodic recovery after interrupted shipping, late callbacks, consistent failure filter arguments, hosted Checkout shipping timeouts and periodic wallet and card recovery.
- `php tests/payment-shipping.php` exercises the shipping writer and REST endpoint with simulated contention, recursive hooks, interrupted item and order processing, customer reload and address-only shipping.

These checks simulate provider, Woo and scheduler behavior. Use the [integration checklist](../../refactor/refactor-jobs/payment-lifecycle.md#verify) for actual sessions, shipping, notifications and timing.
