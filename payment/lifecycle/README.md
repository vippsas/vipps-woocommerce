# One-time payment lifecycle

A shopper can authorize payment in the app and close it without returning to the store. Woo may still show **Pending payment**. To understand what happened, follow the payment reference through the return poll, delayed callback worker and periodic failsafe.

Keep three questions separate.

| Question | Where to look |
| --- | --- |
| Does a partial order have the customer and shipping information Woo needs? | [Population](#how-shipping-survives-an-interrupted-request) sets `_vipps_shipping_set`, including for address-only orders. |
| Has Woo handled this payment attempt? | [Finalization](#what-a-finalized-attempt-means) sets `_vipps_attempt_finalized` after Woo leaves pending, including a failed attempt. |
| Does the merchant intend to capture any more money? | [Operations](../operations/README.md#payment-states-for-one-order) checks `_vipps_capture_complete`. The order may still have reserved funds to release. |

[VippsPaymentLifecycle](VippsPaymentLifecycle.class.php) handles one-time wallet and card payments, including Express and hosted Vipps Checkout. Recurring has its own flow. The public methods on [WC_Gateway_Vipps](../gateways/WC_Gateway_Vipps.class.php) and [Vipps](../Vipps.class.php) remain the entry points for integrations. The lifecycle calls back through the supplied gateway so card settings and method overrides still apply.

## Where to start debugging

| Symptom | First place to look | What to compare |
| --- | --- | --- |
| A second click fails or sends the shopper back to an old window | [Start](VippsPaymentLifecycle.class.php#L29) and [existing attempt](VippsPaymentLifecycle.class.php#L299) | Woo status, lock result, provider status, saved URL and retry count |
| Payment was authorized but the customer is still waiting | [Return poll](VippsPaymentLifecycle.class.php#L436) | Compare raw and interpreted states. Both `AUTHORIZED` and historical `REFUNDED` map to `authorized`. Check Woo status, `_vipps_shipping_set` and `_vipps_attempt_finalized` |
| Callback arrived but nothing happened | [Receipt](VippsPaymentLifecycle.class.php#L612) and [worker](VippsPaymentLifecycle.class.php#L687) | Receipt time, scheduled action, reference on job, order and saved payload, and whether the order was still pending |
| No return and no usable callback | [Periodic scan](VippsPaymentLifecycle.class.php#L772) and [individual check](VippsPaymentLifecycle.class.php#L801) | Payment method, creation date, initiation time, reference and payment attempt finalization marker |
| Express is still pending after the delayed callback or periodic failsafe | [set_order_status_by_payment_details()](VippsPaymentLifecycle.class.php#L856) | REST result, reloaded order, shipping marker and saved callback data |
| Provider and Woo statuses disagree | [Normalization](VippsPaymentLifecycle.class.php#L1091), [interpretation](VippsPaymentLifecycle.class.php#L1058) and [transaction metadata](VippsPaymentLifecycle.class.php#L1023) | Provider state, legacy status, interpreted status and the path that acted on it |

## One order, several attempts

Classic checkout, pay-for-order, the [Store API bridge](../checkout/VippsStoreApiPaymentBridge.class.php) and [Express](../express/VippsExpress.class.php#L1058) reach the gateway's `process_payment()`. Express first creates an anonymous partial order. The Woo order ID and key stay stable. [`prepare_payment_attempt()`](VippsPaymentLifecycle.class.php#L232) pads the reference, applies `woo_vipps_orderid`, then appends the retry count to both the filtered reference and the idempotency key. Before sending the request it saves the reference as both `_vipps_orderid` and the Woo transaction ID, alongside the [merchant serial number](../../refactor/refactor-jobs/payment-attempt-msn.md) (MSN) in `_vipps_msn`.

1. `woo_vipps_before_process_payment` runs before the [order lock](VippsPaymentLifecycle.class.php#L1170). A start waits up to five seconds for a ten-second lease. The order must be pending or failed.
2. With an existing `_vipps_init_timestamp`, check the current payment at Vipps. For a `CREATED` ePayment in the same environment, prefer the [polled redirectUrl](https://developer.vippsmobilepay.com/api/epayment/#tag/QueryPayments/operation/getPayment) when its reference matches. Fall back to the saved `_vipps_orderurl` for that attempt. Hosted Checkout keeps its own session handling. Authorization or completion instead issues a merchant return URL with a separate recovery token. The original return token remains valid.
3. If the lookup fails temporarily or returns an unfamiliar state, show a checkout error and keep the same attempt for the next lookup. The gateway already translates HTTP 402 and 404 to `CANCEL`, so those responses count as known outcomes.
4. Only when the outcome is known and a new attempt is needed does `woo_vipps_enable_payment_retry` receive the proposed decision, order, interpreted status and next retry count. A permitted retry increments `_vipps_retry_count`. Refusing it cancels the Woo order.
5. A new start saves the Woo session cookie on the order only for partial orders that still need to be populated, then requests payment. Reuse and recovery return before this step.

[`initiate_payment_attempt()`](VippsPaymentLifecycle.class.php#L180) generates the callback and browser return tokens, then passes the [prepared attempt](../api/README.md#order-writes-and-retries) to the API client. The reference determines when to replace the token hashes.

- **New reference.** Save both hashes with the reference before the POST. Clear the old payment URL and recovery token. If Vipps accepts the payment but its reply is lost, the return link and shipping callback must already work. Separately, clear the previous callback receipt and periodic check markers.
- **Same reference.** Keep the existing hashes until the POST succeeds. A failed repeat request must leave the original payment accessible.

After success, `process_payment()` saves the URL and timestamp, sets `_vipps_status` to `CREATED`, clears the recovery token and `_vipps_attempt_finalized`, then runs `woo_vipps_before_redirect_to_vipps`.

On [HTTP 409](VippsPaymentLifecycle.class.php#L141) the plugin reloads the order. It reuses a saved URL if the initiation timestamp is less than ten seconds old. Otherwise it fires `woo_vipps_duplicate_order_id` and cancels the order. A timeout does not advance the timestamp. If a previous successful start left a timestamp, the next retry polls the new reference and can recover its URL. A timeout on the first start has no such timestamp. See the [initiation baseline](../../refactor/refactor-jobs/payment-initiation-baseline.md) for that remaining case.

The status lookup uses the recorded merchant. Recovery of an already authorized payment remains possible across a test/live switch. Before reopening the payment page or incrementing the retry counter, the lifecycle checks that both MSNs resolve to the same environment. Missing credentials or an environment mismatch stop the restart with a notice and a log entry. A new retry in the same environment uses the newly selected merchant. Older orders without an MSN use the configured merchant until a new attempt is created.

### Shipping session and browser return

[Express initiation](VippsPaymentLifecycle.class.php#L101) and [hosted Checkout session creation](../vipps_checkout/VippsCheckout.class.php#L532) call [save_session_in_order()](../gateways/WC_Gateway_Vipps.class.php#L2640). It saves the customer ID in the Woo session and the session cookie in `_vipps_sessiondata` on the order. The [shipping callback](../express/VippsExpressShipping.class.php#L1167) arrives without browser cookies and needs the original cart and customer for rates and VAT.

The periodic failsafe used to restore sessions inside the cron job. One run could process several Express orders, and we found that only the first session could be restored reliably. The periodic failsafe and delayed callback worker now use a [separate REST request](../express/VippsExpress.class.php#L1435) for each partial order that needs population. The endpoint currently restores the original session even for address-only orders. Applying a quoted rate does not require that session. See [original-cart handling and callback timing](../../refactor/refactor-jobs/express-original-cart.md).

Ordinary wallet and card starts skip that save. A retry on a populated partial order also skips it. Browser return still uses the limited or recovery token and records the order in the returning browser's `_vipps_session_orders`, even when the shopper returns in another browser.

## Three ways to finish

### Normal path when the shopper returns

The [return controller](../Vipps.class.php#L2985) checks the return token against the original and recovery tokens, even if Woo already has a session. It records the order in the returning browser’s session and normally polls once for a pending order. The poll takes the order lock without waiting and reloads the order. A busy lock or lookup error leaves the previous Woo status in place.

Repeated polls usually see an unchanged initiated payment and skip order writes. An unchanged `AUTHORIZED` or `SALE` can still need work if the previous request saved the provider status before populating the partial order. Resume that attempt unless `_vipps_attempt_finalized` is set. Check the provider value here because the legacy interpreter also groups `REFUNDED` under `authorized`.

If Woo still reports `pending`, the [waiting page](../assets/js/check-order-status.js) calls `Vipps::ajax_check_order_status()` after three seconds. Each check reads the Woo order and may poll Vipps once if it is still pending. Only a `waiting` response schedules another check. The delay is three seconds for the first 15 seconds, five seconds until one minute, then ten seconds. Slow requests never overlap. The controller's `$do_poll` switch controls only the initial return poll.

The waiting page sends the Woo order key and a nonce. The [AJAX handler](../Vipps.class.php#L2743) checks that the order belongs to the returning session. Both failed and cancelled Woo orders produce a `failed` response. Inspect `order_status` to distinguish a payment the shopper can retry from a cancellation.

The direct return and the waiting page both honor `woo_vipps_order_failed_redirect` for failed and cancelled orders. Without a custom redirect, a failed order goes to Woo’s order-received page, where the shopper can retry payment. A cancelled order stays on the cancellation page. Run `node tests/waiting-page.js` to check all four waiting-page outcomes.

The original eCom flow had to wait for a callback. A static file made that wait cheap. Now the store can ask Vipps directly even when no callback arrives. Callback receipt and the browser checks run independently.

Use [get_payment_status](VippsPaymentLifecycle.class.php#L410) to interpret the status already stored on the order. The return controller and waiting page use it after checking Woo status. Cancellation and refund handlers use it after their own payment details refresh. The public gateway method [check_payment_status](VippsPaymentLifecycle.class.php#L420) can also poll and finalize the payment attempt on a pending order when the stored status has advanced. The [hosted Checkout session poll](../vipps_checkout/VippsCheckout.class.php#L717) still uses that behavior.

### First failsafe when the shopper never returns

In the original API each order had its own callback. Today a shop subscribes to ePayment webhook events. A shopper who closes the app after authorizing payment may never trigger a return poll. The callback worker can finish the order in that case.

The callback can also arrive just as the shopper returns. Processing both immediately used to cause duplicate confirmation emails or duplicate Express shipping lines. Making the return poll wait for the callback handler could delay the shopper. The store therefore records the callback immediately and delays the worker by about a minute. Usually the return poll has already finished the order by then.

Follow the callback through three stages.

1. **Route the request.** The [HTTP controller](../Vipps.class.php#L2206) verifies the ePayment webhook and fires `woo_vipps_webhook_event`. For hosted Checkout it skips the webhook and waits for the dedicated callback with customer and shipping details. For other orders it forwards `ABORTED`, `EXPIRED`, `AUTHORIZED` and `TERMINATED` events only while the order is pending.
2. **Record receipt.** After checking the merchant and reference, `handle_callback()` saves `_vipps_callback_received_at` and `_vipps_callback_data`. It fires `woo_vipps_callback_received` with the order, payload and an empty transaction array, then queues the job. Despite its name, `woo_vipps_callback_handled_order` means scheduling succeeded. Woo may still be waiting for payment.
3. **Apply the outcome.** Look for `woo_vipps_action_process_callback` in Action Scheduler group `woo-vipps`. Arguments are the order ID, Checkout flag, webhook flag, reference and MSN. The reference must match on the job, payload and order. The worker checks the job's MSN against the payload and the payload's MSN against the order when recorded. Older jobs can omit the MSN. A mismatch stops the worker before it can process or clear another attempt's payload.

If Woo has already left pending, a matching job clears the payload and stops. Otherwise it calls `set_order_status_by_payment_details()`. A false return keeps the payload for diagnosis. A successful return clears it, including when the event describes an open payment. The periodic job polls independently.

#### Did the callback reach the store?

- `_vipps_callback_received_at` records a callback accepted by the lifecycle. A late webhook for an order that already left pending can be verified and skipped before this timestamp is written. Check the webhook log before concluding a firewall blocked delivery.
- `_vipps_callback_timestamp` supplies **Vipps response** on the order screen. The return poll uses local time. The worker and periodic job use the provider timestamp when supplied, otherwise local time. Any of these paths can set this field.

#### Where do the initial balances come from?

The callback worker builds an `aggregate` so that `normalizePaymentDetails()` can supply the same `transactionSummary` to code written for different Vipps APIs. The old eCom payment data lacked both an aggregate and a currency. Today the worker uses the currency from the callback amount, copies the amount for an authorization and fills the other balances with zeroes. Those zeroes describe what the worker assumes from the event.

For a fresh authorization the worker saves those initial balances before Woo completes payment. This lets the [refund panel](../operations/refunds.md#manual-refund-eligibility) recognize an uncaptured payment without an extra request. If the order already records any captured, refunded or cancelled amount, even zero, the callback leaves those balances alone. A periodic poll can replace them with a complete aggregate from Vipps. A merchant may have used the portal since authorization, so financial operations still [refresh accounting from ePayment](../operations/README.md).

### Second failsafe when the store never receives the callback

If a firewall blocks the callback, the store has no payload and never schedules the callback worker. The periodic job independently asks Vipps about pending payments. This lets the store recover even when the shopper never returned and no callback arrived. It also covers delayed callbacks and unsuccessful worker runs.

`vipps_cron_missing_callback_hook` scans pending `vipps` and `vipps_card` orders created in the last seven days. Each needs a reference and an initiation timestamp at least eight minutes old. A marked `_vipps_attempt_finalized` skips that order. The scan fetches provider details, handles raw `CANCEL` directly and otherwise calls `set_order_status_by_payment_details()` with shopper retries disabled. An unresolved payment can still be checked again.

The first periodic check adds an order note before contacting Vipps. It records whether a callback had reached the store at that point. A later callback can explain why the note says none had arrived even though `_vipps_callback_received_at` is now set. Compare that timestamp with `_vipps_periodic_check_started`, the time the note was recorded. Later checks still poll and log without repeating the note. A new ePayment reference clears both timestamps.

The order lock protects starts, return polling and the shipping writers described below. The delayed worker and periodic scan do not hold this lock across the REST request. The endpoint takes it in the request that restores the session. Preserve the lock extension points `woo_vipps_lock_order`, `woo_vipps_order_locked` and `woo_vipps_unlock_order`.

## Return polling, the delayed callback worker and the periodic failsafe

| Decision | Shopper returns | Delayed callback | Periodic failsafe |
| --- | --- | --- | --- |
| Source | [Gateway lookup](../gateways/WC_Gateway_Vipps.class.php#L2197) | Saved event | Fresh lookup |
| Population | In the shopper request after `woo_vipps_express_checkout_get_order_status` | Synchronous REST request | Same REST request |
| Failure eligible for retry | Yes, subject to [retry rules](#when-a-failed-payment-can-be-retried) | Same as return | No |
| Authorization balances | Save the poll result | Initialize from the event if absent | Save a complete aggregate |
| Direct sale (`SALE`) | Use the return lookup | Fetch fresh details before Woo completion | Shares the worker code and makes the extra lookup |

All three paths check population where needed and [record the outcome](#what-a-finalized-attempt-means) once Woo leaves pending.

## Why payment statuses are interpreted

Older APIs exposed order statuses such as `CAPTURED` and `REFUNDED`. When the API supplied only a log of operations, the plugin derived an order status from that history. When ePayment brought back an explicit status, the field was called `state`. The plugin exposes both `state` and `status` so existing hooks and filters can keep using the older field. Preserve each hook's values and compatibility fields such as `orderId`, `transactionSummary` and `transactionLogHistory` when changing normalization.

The [current ePayment state model](https://developer.vippsmobilepay.com/docs/APIs/epayment-api/api-guide/concepts/#payment-states) starts at `CREATED` and ends at `ABORTED`, `EXPIRED`, `AUTHORIZED` or `TERMINATED`. After authorization the state stays `AUTHORIZED` even after capture, refund or cancellation of the reservation. `CAPTURED`, `REFUNDED` and `CANCELLED` are [operation events](https://developer.vippsmobilepay.com/docs/APIs/webhooks-api/events/). Check the payment aggregate to determine how much remains available to capture or refund.

The [interpreter](VippsPaymentLifecycle.class.php#L1058) groups these values by what the plugin can do next. The result describes the payment attempt. A cancelled attempt can still leave the Woo order eligible for another attempt.

| Input | Interpretation | Meaning |
| --- | --- | --- |
| `CREATED` | `initiated` | The payment exists and we are waiting for a result. |
| `AUTHORIZED` | `authorized` | Authorization succeeded. Read the balances before moving money. |
| `ABORTED`, `EXPIRED`, `TERMINATED` | `cancelled` | This attempt ended without authorization. |
| `INITIATE` | `initiated` | Hosted Checkout can have a session before a payment exists at Vipps. Older ePayment attempts also used this value. |
| `CANCEL` | `cancelled` | A closed session or HTTP 402/404 can supply only a status. The return poll keeps the saved transaction details and applies the usual failure and retry rules. |
| `SALE` | `complete` | Immediate capture. The plugin supplies this value for successful Finnish bank transfers. |
| Missing or unrecognized value | `unknown` | Leave the outcome open for a later check. |

The Vipps APIs have changed somewhat over the years. The last group of aliases in the interpreter lets us read older orders. Spelling variants such as `AUTHORISED` carry no special meaning. Historical `CAPTURED` and `REFUNDED` both imply prior authorization and map to `authorized`.

The delayed callback worker and periodic failsafe share `set_order_status_by_payment_details()`, which checks literal `AUTHORIZED` and `SALE` when choosing completion. Check this method and the return poll before adding a state. The gateway's [payment_complete](../gateways/WC_Gateway_Vipps.class.php#L2457) handles autocapture and WooCommerce completion. Follow the gateway into [operations](../operations/README.md) for capture, refund and release.

## When Woo’s stock hold expires

The merchant chooses how long Woo holds stock. Vipps controls how long a shopper can pay. Either timer can expire first, so [the unpaid-order filter](VippsPaymentLifecycle.class.php#L1235) checks the current payment when Woo proposes cancellation. It respects an earlier veto.

- For ePayment, including Express, allow cancellation when Vipps reports a cancelled payment or returns HTTP 402 or 404. An empty response, a missing or unfamiliar state, or another lookup error blocks cancellation. If Woo cancelled the order during an outage, the store might be unable to release the reservation at Vipps and the periodic scan would skip the cancelled order.
- With a saved `_vipps_checkout_session`, [Vipps Checkout](../vipps_checkout/README.md#stock-hold) decides using the session state. If hosted session creation failed before that field was saved, the filter uses the ePayment lookup above. A missing session alone never proves that the payment was cancelled.

The **90-minute address check** runs separately during return polling. Hosted Checkout gives shoppers time to enter an address and choose shipping. Express usually resolves much faster but uses the same grace period. If payment succeeded, shipping details are missing and Woo has neither address, a poll more than 90 minutes after initiation cancels the order. No job is scheduled for that deadline.

## How shipping survives an interrupted request

[`VippsExpress::is_order_populated()`](../express/README.md#populating-a-partial-order) reads `_vipps_shipping_set`. This marker means [`VippsExpress::populate_partial_order()`](../express/VippsExpress.class.php#L268) finished addresses, any shipping line and tax, customer assignment, extension hooks and the final order save. Address-only orders also get this marker. Earlier versions wrote it at the start to discourage duplicate lines. Existing markers are still honored.

The return poll, [shipping REST endpoint](../gateways/WC_Gateway_Vipps.class.php#L2451) and [hosted Checkout gateway switch](../vipps_checkout/VippsCheckout.class.php#L185) take the same order lock and reload the order before writing. The REST endpoint returns HTTP 409 on contention before restoring the session. The poll leaves the order for a later check. The gateway switch asks the shopper to retry. A hook calling the writer recursively in the same request gets `false`. Callers outside the plugin must also hold the order lock and use a fresh order.

After the REST call, the worker checks the reloaded order because a timeout can occur even when population succeeded. If the order is still unpopulated, the worker leaves `_vipps_attempt_finalized` unset. The periodic failsafe can then poll Vipps and try again. We deliberately rely on that schedule to avoid maintaining a separate retry and backoff policy for the callback worker.

A lock cannot undo a partial save. Inspect these records if the order is still pending without `_vipps_shipping_set`.

- The Vipps shipping item carries `_vipps_shipping_base_total`, the order total before applying shipping. If only the item survived, a retry reuses it and computes the total from that base plus the saved shipping amount and tax.
- The temporary order field `_vipps_shipping_line_saved` records that the line, totals and special shipping hook have been handled. A retry skips that work when it finds both the line and this field. Completion clears the temporary field.
- A hook interrupted during execution can run again. Extensions should guard their own external side effects. The order lock has a finite lease, so test slow extensions separately.

## What a finalized attempt means

`_vipps_attempt_finalized` is intended to mean that WooCommerce has successfully handled the outcome of this payment attempt. That includes recording a failure or cancellation. A Vipps authorization alone is insufficient when Woo still needs to populate the partial order.

The periodic failsafe skips a marked attempt even if another plugin later puts the order back into `pending`. Starting a new attempt clears the marker.

The return poll, delayed callback worker and periodic failsafe call [save_attempt_outcome()](VippsPaymentLifecycle.class.php#L1007) after asking Woo to apply the outcome. The helper checks the Woo order object and sets the timestamp only once the order has left `pending`. If Woo stays pending after a terminal result, the callback worker retains its payload and the periodic job can try again. An open payment has no terminal result yet. The worker can discard that event without setting the marker. The periodic job also uses this helper after a direct `CANCEL` because the gateway can report cancellation without transaction details.

The marker cannot prevent concurrent processing. A periodic scan may already have read the pending order when the shopper returns. The delay before the first scan reduces the chance of overlap.

## When a failed payment can be retried

See the [payment state map](../operations/README.md#payment-states-for-one-order) for the distinction between a failed attempt and a paid order moved back to Failed or Pending. `payment_prevents_restart()` checks for finished capture, a positive captured amount, a capture timestamp or a Woo paid or completed date. Any one blocks a new Vipps payment even if the initiation timestamp is missing. The gateway checks this under the payment lock as well as when deciding whether to offer a retry.

A finalized attempt can be a failure. Two different decisions then affect the shopper.

| When | Decision | Filter |
| --- | --- | --- |
| Woo handles the failed attempt | Can the order stay failed so the shopper can use pay-for-order? | `woo_vipps_cancel_failed_orders` can force cancellation. |
| The shopper tries to pay again | May the plugin create a replacement attempt? | `woo_vipps_enable_payment_retry` can refuse a replacement. It runs only after [checking the existing attempt](#one-order-several-attempts). |

If the lookup shows an authorization that Woo has yet to handle, the plugin sends the shopper back to the store to recover that payment. No replacement is needed.

The return poll and waiting-page checks pass `$allow_retry = true` so the shopper can retry from the failure page via pay-for-order. The delayed callback worker also passes `true` because a shopper may still be waiting or returning from the app.

The periodic failsafe passes `false`. At this point the plugin assumes the shopper has left and cancels failed payments. A payment that is still in progress can remain pending.

When called, `woo_vipps_cancel_failed_orders` receives `false`, the order and the interpreted Vipps status. For example, both `TERMINATED` and `EXPIRED` become `cancelled`. The original provider status remains in `_vipps_status`. The periodic failsafe handles raw `CANCEL` before reaching this filter.

[Retry eligibility](VippsPaymentLifecycle.class.php#L398) also requires ordinary ePayment or a populated partial order. Allowing retry leaves the choice of `failed` or `cancelled` to the merchant's `status_on_fail` setting for eligible orders. An ineligible order, an invalid setting or a true result from `woo_vipps_cancel_failed_orders` forces cancellation. Returning false from the filter cannot override those other restrictions.

## Regression checks

Run from the repository root with PHP 8. Each script is independent and uses local fixtures.

- `php tests/payment-initiation.php` covers wallet, card, reuse, retry, paid recovery, lookup failure and overlapping start hooks.
- `php tests/payment-callback-attempt.php` covers a stale job for attempt A after B starts, missing references and duplicate jobs.
- `php tests/payment-reconciliation.php` covers pending and failed polls, short `CANCEL` responses with and without retry, Express return and periodic recovery after interrupted shipping, late callbacks, consistent failure filter arguments, hosted Checkout shipping timeouts, stock holds, callback balances, periodic notes and recovery when Woo stays pending.
- `php tests/payment-shipping.php` exercises the shipping writer and REST endpoint with simulated contention, recursive hooks, interrupted item and order processing, customer reload and address-only shipping.

These checks simulate provider, Woo and scheduler behavior. Use the [integration checklist](../../refactor/refactor-jobs/payment-lifecycle.md#verify) for actual sessions, shipping, notifications and timing.
