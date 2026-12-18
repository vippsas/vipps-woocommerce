# What happens to the original Express cart after an app switch?

Future discussion. Keep the current REST request, session restoration and callback delay while investigating. No cart cleanup policy has been selected.

## What happens today

- [Shipping quotations](../../payment/express/README.md#calculating-shipping-offers) use the original Woo customer and cart. Applying the selected rate uses its saved cost, taxes and metadata. It does not require the original shopping session.
- The return poll runs in the browser that returns. An in-app browser can start payment and the system browser can receive the return. With a fresh session the system browser shows an empty cart. The original browser can still show the purchased items when the shopper returns to it, even after successful payment. Any cleanup must target the original shopping session.
- When an authorized partial order still needs population, the delayed callback worker or periodic failsafe uses a [synchronous REST request](../../payment/express/VippsExpress.class.php#L1427). That request currently restores the original session. It does not explicitly empty the purchased cart. The worker reloads the order and handles payment completion outside that request.
- The [thank-you page](../../payment/Vipps.class.php#L1997) handles browser login and possible restoration of a cart saved before a single-product purchase. Creating or assigning a customer during population must remain independent of logging a shopper in.

## Which cart did the shopper buy?

- **Whole-cart purchase.** After success, clear the purchased cart if it is still unchanged. There is no earlier cart to restore.
- **Single-product Express.** The [product flow](../../payment/express/VippsExpress.class.php#L1006) replaces the shopping cart with a temporary cart for the selected product. On successful initiation it marks `_vipps_single_product_express` and [saves the previous cart](../../payment/express/VippsExpress.class.php#L1293) in the original session under `_vipps_carts`, keyed by order ID. After success the intended result is the previous cart, including any items already there. Preserve the failure filter `woo_vipps_restore_cart_on_express_checkout_failure`.

[maybe_restore_cart()](../../payment/express/VippsExpress.class.php#L1342) checks for a snapshot for this order in the current session before clearing the temporary cart. [restore_cart()](../../payment/express/VippsExpress.class.php#L1308) consumes that entry, so a later return leaves the restored cart alone. We still need to decide how to handle changes made before the first restoration and returns in a different browser.

## Two alternatives for population

- **Remove session restoration from the REST endpoint.** Keep the REST request initially and verify population in isolation. Only then decide whether to remove the REST call as well and populate the order directly in the scheduler worker. Keeping the isolated request without restoring the session remains an option.
- **Keep session restoration and manage the original cart inside the REST request.** Define which changes are safe and how the request would be reached when a return poll has already populated the order.

Both alternatives preserve the original session for shipping quotations. Review callback timing alongside this decision.

## Questions for the review

Start with two cases where the shopper never reaches the return handler. Put A in the cart and use Buy Now for B.

- **Initiation fails.** Express replaces A with B before creating the order. It saves A in the session only after payment starts successfully. A simulated gateway failure left B in the cart with no snapshot. Also check a rejected `add_to_cart()`, a partial-order creation error and a static shipping error. Decide whether to restore A immediately while the original cart is still available in memory.
- **The shopper reloads after initiation.** A snapshot may exist, but reloading the storefront does not establish that payment was abandoned. Determine whether the original session is still needed for shipping before replacing B, and account for any later cart edits.

1. Should we clear an unchanged purchased cart if the shopper never returns or returns in another browser? How can we tell that the original session still contains that cart? Preserve later additions, quantity changes and a pre-existing cart set aside for Buy Now. Consider an expired session and simultaneous edits in another tab.
2. When can we safely act? The existing REST request runs before WooCommerce has finished handling the payment attempt. If the return poll wins, the worker can skip that request altogether. Cleanup only inside that endpoint would miss successful cross-browser returns. Consider whether a separate operation after success is warranted. Repeated callbacks and retries must be harmless.
3. Coordinate with the [callback delay review](payment-lifecycle.md#review-confirmation-email-timing). A longer delay gives return polling more time but also leaves more time for the shopper to change the original cart. A shorter delay can overlap a return. Measure actual scheduler latency, confirmation email timing and how often each path runs. Timing alone cannot establish that the cart is unchanged.
4. Evaluate session restoration separately from REST isolation. If testing population without restoration, check shipping extensions, VAT, pickup metadata and customer assignment. If evaluating direct scheduler execution later, keep customer and cart state isolated between jobs and never authenticate a shopper in a worker.

## Browser handoff

When the original page resumes, can the [handoff logic](checkout-integration.md#handoff-smoke-checks) confirm the outcome and reconcile that browser’s cart? Distinguish a stale page from a cart still stored in WooCommerce. Refreshing the page alone can redisplay the same purchased items. A tab switch or app launch alone says nothing about payment success.

For a future review, consider checking the Woo order status before deciding whether to refresh the original page or reconcile its cart. Determine how that browser can identify and access the right order. The current history marker carries only a timestamp and refreshed paths. A pending order may still be waiting for the delayed callback. Keep the page intact while the outcome is unknown.

Also consider handling the next request in the original session, even if the shopper opens the cart directly without resuming the checkout page. Test both purchase types with A already in the cart. Buying the whole cart should leave it empty. Buying B through single-product Express should leave A exactly once, including after a later visit to the thank-you page.

## Verification

Try same-browser return, app switch with return in another browser, no return, a late return and a blocked callback. Compare guest and signed-in carts, including a cart changed after payment started. Inspect both browsers, the saved cart and the order. Check one shipping line where applicable, correct tax, one confirmation, no lost subsequent purchases and no payment restart from the old page. Include failed payments and [browser handoff checks](checkout-integration.md#handoff-smoke-checks).
