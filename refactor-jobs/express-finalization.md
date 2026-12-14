# Separate Express finalization from payment reconciliation

Start this job after the Express module has been extracted with its current behavior intact. The extraction should put session recovery, customer and cart restoration, and shipping finalization in `payment/express/`. This follow-up can then change how reconciliation asks Express to finish an order.

## Current flow

- On customer return, the gateway polls Vipps and can apply Express shipping in the shopper's request. A shopper whose order is still pending sees the waiting page. [Return poll](../payment/lifecycle/VippsPaymentLifecycle.class.php#L265)
- The webhook records callback information and queues a worker roughly a minute later. The worker normally has no finalization work if the return path already completed the order. It covers the cases where the shopper does not return or the return poll cannot finish. The periodic status check is the fallback when callbacks are missing or delayed. [Callback and worker](../payment/lifecycle/VippsPaymentLifecycle.class.php#L425) · [Periodic status check](../payment/lifecycle/VippsPaymentLifecycle.class.php#L588)
- Background reconciliation uses a synchronous REST request to recover the specific WooCommerce session saved on the order. It reloads the order after the request. Keep this boundary and the single reliable session recovery in view when deciding whether and when to mark the order ready. [Background reconciliation](../payment/lifecycle/VippsPaymentLifecycle.class.php#L648) · [Shipping endpoint](../payment/WC_Gateway_Vipps.class.php#L3007)

The [shipping writer and recovery checks](../payment/lifecycle/README.md#how-shipping-survives-an-interrupted-request) now separate the order lock from the completion marker. In WooCommerce, interrupt processing after the shipping line is saved and during the final hook. Verify one line, unchanged VAT and total, customer assignment, and one confirmation after recovery. Also check a REST request that overlaps return polling, and hosted Checkout switching to another payment method.

## Boundary to define

Reconciliation determines the outcome at Vipps. Express determines whether the order is ready for WooCommerce payment completion. Define what Express reports when finalization succeeded, was already done, or is still incomplete. Inventory when the return and background paths write `_vipps_shipping_set` and `_vipps_attempt_finalized`, including what happens when the REST request times out or a shipping extension fails. Preserve shipping and VAT accuracy, customer details before confirmation, and the ability to recover without adding a duplicate shipping line.

## Investigate using polled details for finalization

Before choosing an approach, re-read the Vipps MobilePay documentation for the APIs in scope and compare it with recent sandbox responses. Check status and event semantics, field availability, when payment details become visible, and the documented limits and retry guidance. Consider waiting until hosted Checkout is retired so its API does not have to be included in the redesign.

Focus on whether **successful Express finalization** can use payment details from a Vipps API poll. The return request can still poll immediately. The delayed callback worker could check whether the order is pending and, if needed, fetch the same details itself. The periodic failsafe could use that same reconciliation path. A shopper closing the browser must still be covered. Evaluate ordinary orders separately, since a verified authorization callback can be enough when the order already has its customer and shipping details.

Continue receiving callbacks and storing their information on the order. Consider using a verified callback status directly for terminal failures if its meaning and retry behavior match what the gateway expects. Compare the actual poll and callback fields before deciding whether a poll always has enough information to finalize, especially for Express customer and shipping data. Check cases where the callback arrives before the poll exposes the same status, where the API is temporarily unavailable, and where events are replayed or arrive out of order.

If this works, successful finalization may need fewer internal payload translations. Map existing actions and filters first. Preserve the historical field names, values, argument positions, and timing where integrations rely on them, even if internal code no longer uses those shapes. Start with the callback-received hook and the Express status hook, and capture examples from both sources before changing normalization. [Callback receipt hook](../payment/lifecycle/VippsPaymentLifecycle.class.php#L479) · [Express status hook](../payment/lifecycle/VippsPaymentLifecycle.class.php#L344)

For direct sales (`SALE`), keep the financial metadata update before WooCommerce completion so hooks see the captured amount. When revisiting reconciliation, check whether the periodic failsafe can reuse its freshly polled details while the delayed worker still refreshes potentially stale callback data.
