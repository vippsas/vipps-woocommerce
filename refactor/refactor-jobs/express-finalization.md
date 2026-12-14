# Separate Express finalization from payment reconciliation

Start this job after the Express module has been extracted with its current behavior intact. The extraction should put session recovery, customer and cart restoration, and shipping finalization in `payment/express/`. This follow-up can then change how reconciliation asks Express to finish an order.

## Current flow

- On customer return, the gateway polls Vipps and can apply Express shipping in the shopper's request. A shopper whose order is still pending sees the waiting page. [Return poll](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L265)
- The webhook records callback information and queues a worker roughly a minute later. The worker normally has no finalization work if the return path already completed the order. It covers the cases where the shopper does not return or the return poll cannot finish. The periodic status check is the fallback when callbacks are missing or delayed. [Callback and worker](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L425) · [Periodic status check](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L588)
- Background reconciliation uses a synchronous REST request to recover the specific WooCommerce session saved on the order. It reloads the order after the request. Keep this boundary and the single reliable session recovery in view when deciding whether and when to mark the order ready. [Background reconciliation](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L648) · [Shipping endpoint](../../payment/gateways/WC_Gateway_Vipps.class.php#L2951)

The [shipping writer and recovery checks](../../payment/lifecycle/README.md#how-shipping-survives-an-interrupted-request) now separate the order lock from the completion marker. In WooCommerce, interrupt processing after the shipping line is saved and during the final hook. Verify one line, unchanged VAT and total, customer assignment, and one confirmation after recovery. Also check a REST request that overlaps return polling, and hosted Checkout switching to another payment method.

## Boundary to define

Reconciliation determines the outcome at Vipps. Express determines whether the order is ready for WooCommerce payment completion. Define what Express reports when finalization succeeded, was already done, or is still incomplete. Inventory when the return and background paths write `_vipps_shipping_set` and `_vipps_attempt_finalized`, including what happens when the REST request times out or a shipping extension fails. Preserve shipping and VAT accuracy, customer details before confirmation, and the ability to recover without adding a duplicate shipping line.

## Related work

The [webhook polling job](webhook-polling.md) will use this boundary to share payment reconciliation across return, callback and periodic recovery while preserving the separate session needed for Express shipping.
