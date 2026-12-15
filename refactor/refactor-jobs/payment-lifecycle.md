# Extract the one-time payment lifecycle

Start with the [payment initiation and retry baseline](payment-initiation-baseline.md). It records the observed CLI behavior and the remaining sandbox concurrency checks.

The [lifecycle module](../../payment/lifecycle/README.md) was extracted on 14 December 2026. Iver confirmed that both the return poll and delayed callback worked after the Express session extraction.

## Before

The gateway handled starts, retries, return polling and the delayed callback worker. `Vipps` handled the return page, waiting checks, webhook intake and periodic recovery. To check how one payment attempt could be finalized, a developer had to follow both classes.

## After

[VippsPaymentLifecycle](../../payment/lifecycle/VippsPaymentLifecycle.class.php) owns attempt initiation and retry, locking, payment status interpretation, return polling, callback recording and processing, and periodic recovery. The existing gateway and façade methods delegate to it. HTTP verification, routes, the waiting page, shipping implementation and WooCommerce completion stay with their existing owners.

The return poll handles status and Express shipping differently from the delayed callback worker and periodic failsafe. The [module README](../../payment/lifecycle/README.md#return-polling-the-delayed-callback-worker-and-the-periodic-failsafe) compares them. See the separate jobs for [Populating partial orders](express-population.md) and [webhook-triggered polling](webhook-polling.md).

## Why callbacks are delayed

The return-page poll is the usual completion path. The queued callback covers shoppers who never return. Vipps callbacks have sometimes arrived around the same time as the shopper's return. When both paths finalized the payment attempt immediately, Express could add shipping twice and a standard order could send its confirmation email twice. Locking between those paths could make the returning shopper wait. The confirmation page, signal files, and periodic status checks remain available. The callback now queues status processing about a minute after receipt to give the return poll a head start. The short initiation lock addresses a separate problem, overlapping calls to `process_payment()`.

A callback belongs to its Vipps payment attempt. Receipt checks the callback reference against the order's current reference. The delayed job carries that reference along with the WooCommerce order ID. Before applying or clearing the stored payload, the worker checks that both the order and the payload still match the job's reference. Jobs queued without a reference are ignored. The [callback regression check](../../tests/payment-callback-attempt.php) covers a retry with and without a newer callback already stored. [Callback receipt and enqueue](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L441) · [Delayed worker](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L522)

On 14 December 2026, Iver confirmed that the order completed after he closed the payment window without returning to the store. The retry case remains covered by the CLI regression check.

## Review confirmation email timing

When the shopper never returns, the [60-second delay](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L503) postpones WooCommerce completion and the confirmation email. Action Scheduler may add more time before the worker actually starts. Is a shorter head start for the return poll sufficient?

Measure callback receipt, scheduled and actual worker start, order completion and email dispatch separately. Compare these with typical return-poll timing. Check both ordinary and Express orders, including a slow shipping extension and a return during worker execution. Require one confirmation, one shipping line where applicable and no unnecessary wait for returning shoppers. Include [original-cart handling after an app switch](express-original-cart.md). A return in another browser may populate the order before the worker runs, so the worker may never access the original cart. Keep the delay unchanged pending review. This question can be addressed independently of webhook-triggered polling.

## Failure filter compatibility

The callback worker and periodic failsafe now pass the interpreted status to `woo_vipps_cancel_failed_orders`, matching the return poll. Integrations that previously checked for `TERMINATED` or `EXPIRED` in the third argument should check for `cancelled` or read `_vipps_status` from the order when they need the provider value. The [retry policy](../../payment/lifecycle/README.md#when-a-failed-payment-can-be-retried) is unchanged.

## Verify

The [initiation](../../tests/payment-initiation.php), [callback](../../tests/payment-callback-attempt.php) and [reconciliation](../../tests/payment-reconciliation.php) CLI checks passed after extraction. The reconciliation checks also passed before moving those paths. The no-return test above predates the extraction.

For WooCommerce testing, record the order ID, reference, final status, shipping lines and confirmation count for each relevant case.

1. Pay normally through the Checkout Block and classic checkout. Check the payment reaches Woo once and a later callback does not repeat completion. Exercise the card redirect where available.
2. Use pay-for-order to revisit an open attempt, retry an expired attempt and recover one already paid. Only the expired retry should create a new reference. See the [start baseline](payment-initiation-baseline.md) for overlapping requests and the longer lease-expiry case.
3. Return before the payment is ready. Check the waiting page resolves. Exercise the callback path with polling disabled at return when practical.
4. Complete a shippable Express order normally, then another without returning. Check addresses, shipping, tax and one confirmation after the scheduled worker. Exercise a hosted Vipps Checkout order while available.
5. With neither return nor callback, run the missing-callback job once the attempt is eight minutes old. Check that an order with a finalized payment attempt does not prevent recovery of the next eligible order.
6. Check a cancellation against the configured failed-order status. For a retry with a queued callback from attempt A, verify that running A's job preserves B's payload and status. The CLI regression covers that ordering deterministically.

Keep the [financial operations](payment-operations.md) handoff under observation for both automatic and later capture.
