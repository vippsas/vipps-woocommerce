# One-time payment lifecycle

Start here when one WooCommerce order has several payment attempts, a customer comes back before payment is ready, or the store has to finish the order without the customer.

[VippsPaymentLifecycle](VippsPaymentLifecycle.class.php) decides when to start or reuse a payment, when to change an order and when to hand it to WooCommerce for completion. Wallet and card share this flow. Express and hosted Vipps Checkout also use reconciliation. Recurring has its own flow.

The existing public methods on [WC_Gateway_Vipps](../WC_Gateway_Vipps.class.php) and [Vipps](../Vipps.class.php) remain the entry points. The lifecycle calls back through those objects where the original code used overridable methods. This keeps the actual gateway instance, including card settings, and lets existing integrations keep calling the same methods. Both classes load this file because the gateway can be loaded lazily.

## Where to start debugging

| Symptom | First place to look | What to compare |
| --- | --- | --- |
| A second click fails or sends the shopper back to an old window | [Start](VippsPaymentLifecycle.class.php#L8) and [existing attempt](VippsPaymentLifecycle.class.php#L176) | Woo status, lock result, provider status, saved URL and retry count |
| Payment was authorized but the customer is still waiting | [Return poll](VippsPaymentLifecycle.class.php#L265) | Stored and polled status **after interpretation**, Woo status, shipping and finalization markers |
| Callback arrived but nothing happened | [Receipt](VippsPaymentLifecycle.class.php#L426) and [worker](VippsPaymentLifecycle.class.php#L509) | Receipt time, scheduled action, reference on job, order and saved payload, and whether the order was still pending |
| No return and no usable callback | [Periodic scan](VippsPaymentLifecycle.class.php#L589) and [individual check](VippsPaymentLifecycle.class.php#L618) | Payment method, creation date, initiation time, reference and finalization marker |
| Express is still pending after the delayed callback or periodic failsafe | [set_order_status_by_payment_details()](VippsPaymentLifecycle.class.php#L649) | REST result, reloaded order, shipping marker and saved callback data |
| Provider and Woo statuses disagree | [Normalization](VippsPaymentLifecycle.class.php#L842), [interpretation](VippsPaymentLifecycle.class.php#L796) and [transaction metadata](VippsPaymentLifecycle.class.php#L769) | Provider state, legacy status, interpreted status and the path that acted on it |

## One order, several attempts

Classic checkout, pay-for-order, the [Store API bridge](../checkout/VippsStoreApiPaymentBridge.class.php) and [Express](../Vipps.class.php#L4089) reach the gateway's `process_payment()`. Express first creates an anonymous partial order. The Woo order ID and key stay stable. The [API client](../VippsApi.class.php#L492) builds an attempt-specific reference and idempotency key using the retry count. It saves the reference as `_vipps_orderid` and the transaction ID before sending the request.

1. `woo_vipps_before_process_payment` runs before the [order lock](VippsPaymentLifecycle.class.php#L908). A start waits up to five seconds for a ten-second lease. The order must be pending or failed.
2. With an existing `_vipps_init_timestamp`, check the current payment at Vipps. An open session with a saved `_vipps_orderurl` reuses it. Authorization or completion instead issues a merchant return URL with a separate recovery token. The original return token remains valid.
3. Otherwise `woo_vipps_enable_payment_retry` receives the proposed decision, order, interpreted status and next retry count. An unknown lookup result defaults to no retry, which currently cancels the order. A permitted retry increments `_vipps_retry_count`.
4. A new start saves the Woo session and requests payment. Success stores the URL, timestamp, callback and return token hashes, sets `_vipps_status` to `INITIATE`, clears the recovery token and finalization marker, then runs `woo_vipps_before_redirect_to_vipps`. Reuse and recovery return earlier.

A duplicate reference has a separate [409 fallback](VippsPaymentLifecycle.class.php#L147). See the [initiation baseline](../../refactor-jobs/payment-initiation-baseline.md) for the unresolved timeout and retry cases. The order does not yet record its originating [merchant serial number](../../refactor-jobs/payment-attempt-msn.md).

## Three ways to finish

### Normal path when the shopper returns

The [return controller](../Vipps.class.php#L5037) verifies the session and normally polls once for a pending order. The poll reloads the order, takes the order lock without waiting and exits early on unchanged interpreted status. A busy lock or lookup error leaves the previous Woo status in place. [check_payment_status](VippsPaymentLifecycle.class.php#L251) can poll again if Woo still says pending but the stored Vipps status has advanced. The controller owns redirects and the [waiting-page checks](../Vipps.class.php#L4581). Its local `$do_poll` switch only controls polling at return.

### First failsafe when the shopper never returns

A shopper can authorize payment and close the window without coming back to the store. In that case the return poll never runs, so the callback worker can finish the order without the shopper.

The callback can also arrive just as the shopper returns. Processing both immediately used to cause duplicate confirmation emails or duplicate Express shipping lines. Making the return poll wait for the callback handler could delay the shopper. The store therefore records the callback immediately and delays the worker by about a minute. Usually the return poll has already finished the order by then.

The [HTTP controller](../Vipps.class.php#L2533) verifies and routes the request. Hosted Checkout has its own callback. For ePayment the controller selects ABORTED, EXPIRED, AUTHORIZED and TERMINATED for callback handling. Receipt checks merchant and reference, signals the waiting page, saves `_vipps_callback_received_at` and `_vipps_callback_data`, then fires `woo_vipps_callback_received` with order, payload and an empty transaction array. The receipt timestamp is distinct from `_vipps_callback_timestamp` written with transaction metadata.

Action Scheduler runs `woo_vipps_action_process_callback` in group `woo-vipps` about a minute later. Its arguments are order ID, Checkout flag, webhook flag and payment reference. The worker requires a matching reference on job, order and stored payload before processing **or clearing** anything. A matching job clears the payload if Woo has already moved on. For a pending order it builds payment details from the event and calls `set_order_status_by_payment_details()`. A failed shipping check leaves the payload available.

### Second failsafe when the store never receives the callback

If a firewall blocks the callback, the store has no payload and never schedules the callback worker. The periodic job independently asks Vipps about pending payments. This lets the store recover even when the shopper never returned and no callback arrived. It also covers delayed callbacks and unsuccessful worker runs.

`vipps_cron_missing_callback_hook` scans pending `vipps` and `vipps_card` orders created in the last seven days. Each needs a reference and an initiation timestamp at least eight minutes old. A marked `_vipps_attempt_finalized` skips that order. The scan fetches provider details, handles raw `CANCEL` directly and otherwise calls `set_order_status_by_payment_details()` with retry disabled.

The lock protects starts and return polling. The queue and scan use separate checks. The delay does not guarantee mutual exclusion. Preserve the lock extension points `woo_vipps_lock_order`, `woo_vipps_order_locked` and `woo_vipps_unlock_order`.

## Return polling, the delayed callback worker and the periodic failsafe

| Decision | Poll on customer return | Delayed callback worker and periodic failsafe |
| --- | --- | --- |
| Source | [Gateway lookup](../WC_Gateway_Vipps.class.php#L2207) | Reconstructed callback details or a fresh lookup |
| Express shipping | Runs in the shopper request after `woo_vipps_express_checkout_get_order_status` with the payment details | Calls the [shipping endpoint](../WC_Gateway_Vipps.class.php#L2971) synchronously so a separate request can recover the order's saved Woo session. Reloads the order even after a timeout |
| Finalization marker | Written on changed status before Express shipping | Written for a terminal outcome after checking required shipping |
| Retry on failure | Allowed for eligible orders | The delayed worker allows retry for eligible orders. The periodic failsafe disables it |
| Direct sale | Refreshes payment details before Woo completion | Refreshes details after Woo completion |

[Retry eligibility](VippsPaymentLifecycle.class.php#L239) accepts ordinary ePayment or an order with shipping set. The [shipping writer](../WC_Gateway_Vipps.class.php#L2651) sets its marker early to limit duplicates. An interrupted write needs investigation before treating the marker as proof that every shipping step finished. See [Express finalization](../../refactor-jobs/express-finalization.md).

Keep compatibility fields such as `orderId`, `status`, `transactionSummary` and `transactionLogHistory` when changing normalization. Interpreted `authorized` includes CAPTURED and REFUNDED. The delayed callback worker and periodic failsafe share `set_order_status_by_payment_details()`, which checks literal AUTHORIZED and SALE when choosing completion. Check this method and the return poll before adding a state. The gateway's [payment_complete](../WC_Gateway_Vipps.class.php#L3024) handles autocapture and WooCommerce completion. Capture, refund and release remain gateway operations.

## When a failed payment can be retried

The return poll and waiting-page checks pass `$allow_retry = true` so the shopper can retry from the failure page via pay-for-order. The delayed callback worker is the first failsafe for shoppers who never return. It also passes `true` because a shopper may still be waiting or returning from the app. A failure should have the same retry policy whichever request handles it first.

The periodic failsafe passes `false`. At this point the plugin assumes the shopper has left and cancels failed payments. A payment that is still in progress can remain pending.

When called, `woo_vipps_cancel_failed_orders` receives `false`, the order and the interpreted Vipps status. For example, both `TERMINATED` and `EXPIRED` become `cancelled`. The original provider status remains in `_vipps_status`. The periodic failsafe handles raw `CANCEL` before reaching this filter.

Allowing retry leaves the choice of `failed` or `cancelled` to the merchant's `status_on_fail` setting for eligible orders. An ineligible order, an invalid setting or a true result from `woo_vipps_cancel_failed_orders` forces cancellation. Returning false from the filter cannot override those other restrictions.

## Regression checks

Run from the repository root with PHP 8. Each script is independent and uses local fixtures.

- `php tests/payment-initiation.php` covers wallet, card, reuse, retry, paid recovery, lookup failure and overlapping start hooks.
- `php tests/payment-callback-attempt.php` covers a stale job for attempt A after B starts, missing references and duplicate jobs.
- `php tests/payment-reconciliation.php` covers pending and failed polls, Express return, late callbacks, consistent failure filter arguments, hosted Checkout shipping timeouts and periodic wallet and card recovery.

These checks simulate provider, Woo and scheduler behavior. Use the [integration checklist](../../refactor-jobs/payment-lifecycle.md#verify) for actual sessions, shipping, notifications and timing.
