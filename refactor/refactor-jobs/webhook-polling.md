# Use ePayment webhooks to trigger polling

Future lifecycle job after [hosted Vipps Checkout retirement](hosted-checkout.md). Coordinate with [Populating partial orders](express-population.md). This is a simplification of the current design.

## Before

The [delayed worker](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L508) builds payment details from the event name and amount, including a synthetic aggregate. The return poll and periodic failsafe already fetch payment details from Vipps. Maintaining both representations makes it harder to tell whether the three paths will reach the same decision.

## After

Use a verified webhook as a signal to check the payment. Use the current payment details for both successful and failed outcomes. Accept the extra lookup when the worker actually needs to resolve a payment. A shopper who has already completed the order on return should incur no extra lookup.

1. Preserve webhook verification, matching to the payment attempt, immediate recording, waiting-page signal, receipt hooks and the roughly one-minute delay.
2. Reload the order when the worker runs. Skip completed or superseded attempts. Check the reference again before applying the result so a retry during the lookup cannot affect the new attempt.
3. Share the interpretation of polled details across the return poll, worker and periodic failsafe. Keep the [different retry policies](../../payment/lifecycle/README.md#when-a-failed-payment-can-be-retried) and the synchronous REST request for Express shipping outside the shopper's session.
4. If the payment is still `CREATED` or the lookup fails temporarily, leave the attempt eligible for recovery. Keep the periodic scan independent of webhook delivery.

## Retain the original webhook for debugging

Today the worker normally clears `_vipps_callback_data` after processing or finding that the order has already moved on. Preserve the received payload and its receipt time for diagnosis, associated with the correct payment reference. A developer should be able to compare what Vipps sent with the subsequent poll even when the shopper returned first. Keeping an event for inspection must never make it pending work again.

Agree on storage, retention and access before implementation, including how to handle multiple events per attempt and personal data. Avoid writing full payloads to general logs.

## Verify

- Recheck the ePayment and webhook documentation against sandbox responses, especially event timing, available Express fields and retry guidance.
- Cover ordinary and Express payments with and without a return, missing callbacks, terminal failures, delayed provider updates, failed lookups, duplicate events and a new attempt started while a job is running.
- Compare the [callback receipt hook](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L479) and [Express status hook](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L344) before and after the change. Preserve field names, values, argument positions and timing. Remove synthetic fields only where no external contract needs them.
- Verify one shipping line, correct VAT, one confirmation and financial metadata available before WooCommerce completion. For any remaining direct sales, reuse fresh poll results where possible.
- Verify the original payload is available after processing and that a stale worker cannot clear a newer event or process a retained event twice.
