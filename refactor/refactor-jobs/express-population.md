# Separate populating partial orders from payment reconciliation

Start this job after the Express module has been extracted with its current behavior intact. [VippsExpress](../../payment/express/README.md#populating-a-partial-order) restores the session, customer and cart and populates partial orders. This follow-up can then change how reconciliation asks Express to populate a partial order.

## Current flow

- On customer return, the gateway polls Vipps and can apply Express shipping in the shopper's request. A shopper whose order is still pending sees the waiting page. [Return poll](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L330)
- The webhook records callback information and queues a worker roughly a minute later. The worker normally has no work left if the return path already completed the order. It covers the cases where the shopper does not return or the return poll cannot finish. The periodic status check is the fallback when callbacks are missing or delayed. [Callback and worker](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L506) · [Periodic status check](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L666)
- Background reconciliation uses a synchronous REST request to recover the specific WooCommerce session saved on the order. It reloads the order after the request. Keep this boundary and the single reliable session recovery in view when deciding whether and when to mark the order ready. [Background reconciliation](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L750) · [Shipping endpoint](../../payment/gateways/WC_Gateway_Vipps.class.php#L2375)

The [shipping writer and recovery checks](../../payment/lifecycle/README.md#how-shipping-survives-an-interrupted-request) now separate the order lock from the completion marker. In WooCommerce, interrupt processing after the shipping line is saved and during the final hook. Verify one line, unchanged VAT and total, customer assignment, and one confirmation after recovery. Also check a REST request that overlaps return polling, and hosted Checkout switching to another payment method.

## Boundary to define

Reconciliation determines the outcome at Vipps. Express uses `populate_partial_order()` to apply customer and shipping details. Check `is_order_populated()` before finalizing the payment attempt. Define what Express reports when the partial order was populated, was already populated, or still needs work. Inventory when the return and background paths write `_vipps_shipping_set` and `_vipps_attempt_finalized`, including what happens when the REST request times out or a shipping extension fails. Preserve shipping and VAT accuracy, customer details before confirmation, and the ability to recover without adding a duplicate shipping line.

## Related work

The [webhook polling job](webhook-polling.md) will use this boundary to share payment reconciliation across return, callback and periodic recovery while keeping session recovery for shipping quotations. Applying stored rates does not require the original session. Review [cart handling after app switches](express-original-cart.md) separately before changing the REST boundary.
