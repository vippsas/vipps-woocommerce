# Refund handling

When investigating a refund, check three things separately.

- **What has Woo recorded?** The order total less `get_total_refunded()` gives the balance Woo can still refund. Manual refunds count towards this total.
- **What has Vipps returned?** Compare the captured and refunded amounts at Vipps. A merchant may have acted in the portal, and an asynchronous operation may still be pending.
- **What should we still capture?** A refund before capture reduces what the merchant should collect. The money can remain reserved until the final release.

The entry points below are in [WC_Gateway_Vipps](../gateways/WC_Gateway_Vipps.class.php). See also the [accounting model](README.md) and [Woo hook and storage map](../../refactor/refactor-jobs/woocommerce-refunds.md).

## Starting with a refund

Woo calls `wc_create_refund()` for both refund buttons. Our `woocommerce_create_refund()` runs before Woo saves the refund. A manual refund records an adjustment in Woo without asking Vipps to move money. A manual adjustment cannot tell us how much less to collect later. See [manual refund eligibility](#manual-refund-eligibility).

After Woo saves a new manual refund, `woocommerce_refund_created` calls `note_manual_refund()`. The private order note reads “46.50 NOK refunded manually” for a manual refund of that amount. Rejected attempts, edits and gateway refunds skip this note.

For a gateway refund Woo saves a provisional refund and passes the requested amount to `process_refund()`. Use the supplied amount directly. Recomputing it from the Woo balance after that save risks counting the request twice.

`process_refund()` calls [VippsOperations::refresh_accounting()](VippsOperations.class.php) once for current ePayment balances. A merchant may already have issued a refund in the portal. A failed lookup or an inconsistent response returns an error to Woo before we change the amount withheld or request a refund. The surrounding status handlers have their own payment status checks.

`VippsOperations::get_refund_amounts()` rounds the requested amount to minor units and supplies the eligible balances to [VippsAccounting::calculate_refund()](VippsAccounting.class.php). The current gateway gives it one source of funds at a time.

| Payment at the time of the request | Current gateway behaviour |
| --- | --- |
| Capture open, nothing captured, ePayment | Check the amount against the outstanding capture after earlier reductions. Add it to `_vipps_noncapturable`. No refund request goes to Vipps. |
| Some money captured | Use cumulative captured less cumulative refunded. Send only a positive, covered amount to `refund_payment()` in minor units. A fully refunded capture still counts as a previous capture. |
| Zero amount | Keep the Woo note and skip the request. The legacy gateway helper interprets zero as the entire order total. |
| Hosted Checkout bank transfer | The gateway cannot refund this payment method. |

For example, refunding NOK 20 before capture on a NOK 100 reservation leaves NOK 80 to collect. After capturing NOK 100, the same refund sends NOK 20 back through Vipps. Both leave NOK 80 in Woo. Only the first leaves a reservation to release.

A partial capture in the portal does not tell us which items the merchant shipped. Until we have line allocations, an unrelated backorder must never absorb a refund for a shipped item. A request exceeding the captured balance after any capture therefore fails. See the [future fulfilment examples](../../refactor/refactor-jobs/payment-operations.md#partial-capture-by-order-line).

Direct callers of `WC_Gateway_Vipps::refund_payment()` can supply major units or pass `true` as the third argument for minor units. Omitting the amount, passing `null` or passing numeric zero requests the original Woo order total in either case. This legacy shortcut does not calculate the remaining refundable balance. Use `process_refund()` for Woo refunds.

The gateway resolves the amount once. For example, `refund_payment($order, 0, true)` on a 120 NOK order sends 12,000 øre and adds 12,000 øre to the local refunded amount. See the [request and balance regression test](../../tests/payment-initiation.php).

After a successful provider request, `refund_payment()` advances the request counter and updates local totals by adding the amount sent. ePayment can process refunds asynchronously and does not supply updated balances in the response. A failed request leaves the counter unchanged for a retry.

On a gateway error Woo removes the provisional refund. On success it marks the refund as handled through the gateway. A full refund can itself change the order status to Refunded. By then Woo usually has a zero balance, so the status handler has nothing further to request.

## Manual refund eligibility

`VippsOperations::can_refund_manually()` requires a capture and no outstanding capture decision. It checks the payment balances independently of Woo status and `_vipps_capture_complete`.

| Payment | Manual refund |
| --- | --- |
| Nothing captured | Blocked |
| Partial capture with more to collect | Blocked |
| Capture finished, only rounding surplus or withheld funds remain reserved | Allowed |
| Some money captured and the rest released | Allowed |

The order items panel uses local balances. Woo renders `woocommerce_order_item_add_action_buttons` again when it reloads the panel over AJAX. For a blocked payment, `show_manual_refund_restriction()` adds CSS inside the panel to hide only the manual button and explain why. If local balances are incomplete or inconsistent, the panel leaves the control available for verification on submission.

The pre-save guard refreshes ePayment balances before accepting a manual refund. If verification fails it rejects the request. Historical Checkout bank transfers have no ePayment lookup or gateway refund button. They retain the local check for a recorded capture.

## Worked example from an Express order

The Woo order total was 258.37 NOK. Rounding up the shipping reservation brought the authorization to 258.38 NOK. The merchant first refunded 11.88 NOK through the gateway before capture.

| Event | Result |
| --- | --- |
| Complete the order | Capture 258.37 − 11.88 = 246.49 NOK. |
| Release the remaining reservation | Cancel 258.38 − 246.49 = 11.89 NOK, including the extra øre. |
| Record a manual refund of 46.50 NOK | Woo records the refund and the private note. Vipps still holds 246.49 NOK. |
| Change the status to Refunded | Woo requests 258.37 − 11.88 − 46.50 = 199.99 NOK through Vipps. |

Woo now has zero left to refund. Vipps still shows 246.49 − 199.99 = 46.50 NOK retained. The manual refund explains the difference. [The regression test](../../tests/payment-refunds.php) checks the sequence and the single manual refund note.

The extra øre may be due to a WooCommerce rounding bug. Woo displayed 11.88 NOK in shipping VAT on the order line but used 11.87 NOK in the order total.

## Starting with a status change

Changing the status to **Refunded** reverses the sequence. Woo has already saved the status when the refund handlers run. WordPress ignores the return value of an action, so returning an error alone cannot stop the next handler.

| Priority on `woocommerce_order_status_refunded` | What happens |
| --- | --- |
| 9 | `maybe_refund_order()` checks the payment status. For eligible orders the gateway's `wc_order_fully_refunded()` requests the positive Woo balance through the gateway with the remaining refundable lines. A zero or negative balance needs no request. |
| 10 | Woo's global `wc_order_fully_refunded()` checks the balance again. If money remains, it tries to record a manual refund without lines. After a reported gateway failure our pre-save guard rejects that amount-only fallback for this order. |
| 11 | The gateway clears only the guard against Woo’s automatic manual refund. A later manual adjustment goes through the ordinary checks. The marker lives only in memory. |
| 99 | `maybe_cancel_reserved_amount()` checks whether it can release any remaining reservation. A failed full refund [blocks automatic release](README.md#capture-history-and-release-permission) for this order in this request. Earlier capture history stays intact. |

Changing the status to **Cancelled** also calls the gateway's full-refund helper for captured payments or `SALE`, subject to the existing age limit (30 days by default, filtered by `woo_vipps_cancel_refund_days_threshold`). A reported refund failure also prevents release here. Woo's automatic manual refund belongs only to the Refunded transition.

The age limit came from a real incident. A merchant accidentally cancelled an old, high-value completed order. For orders older than the threshold, measured from order creation, the gateway warns the merchant and skips the automatic refund. Preserve this safeguard when changing cancellation handling. It applies specifically to cancellation, so the merchant can still deliberately request a refund on an older order.

## Deleting a refund

Deleting a Woo record cannot reverse a Vipps payout. Before capture, it would also erase the explanation for a reduction in future capture. [VippsOperations::is_gateway_refund()](VippsOperations.class.php) checks Woo's `refunded_payment` flag and the parent order's payment method. The order editor hides the delete link for these wallet and card refunds. On Woo 8.1 and later, `woocommerce_pre_delete_order_refund` also returns false when a caller tries to delete one through Woo's refund object.

| Situation | What Woo can delete |
| --- | --- |
| Gateway refund succeeds, including a reduction before capture | The individual refund is protected, even if a later hook throws and Woo attempts cleanup. Check the saved record before retrying. |
| Gateway refund fails | Woo can remove the provisional record because it has yet to set the flag. |
| Manual refund | Woo's existing deletion rules still apply. Deleting a genuine external payout can make the amount available for refund again in Woo. |
| Permanent deletion of the parent order | HPOS can remove that order's own child refunds between `woocommerce_before_delete_order` and `woocommerce_delete_order`. Protection remains active on other orders. |

Woo 8.0 lacks the veto filter. Direct post or data store deletion can also bypass the object API. The [Woo source map](../../refactor/refactor-jobs/woocommerce-refunds.md#what-deleting-a-refund-does) covers these limits. In particular, Woo's AJAX handler can emit `woocommerce_refund_deleted` after a veto. Reload the order and check the actual refund and totals.

## Diagnosing a failure

**The order can still say Refunded or Cancelled after a failed request.** Check the gateway error in the order notes. Woo may add its own reminder to return funds even if its manual fallback was rejected. Check the actual refund records and the provider transaction before retrying, especially after a timeout. The plugin does not automatically reverse the status or retry the request.

Run `php tests/payment-operations.php` for balance checks and simulated provider requests. Run `php tests/payment-refunds.php` for status transitions and the manual fallback.

## Woo integration checks

- Open the refund panel before capture and after Woo refreshes the order items. Check that only the manual button is hidden, the explanation appears and Cancel still works. Check again after capture and confirm the manual button returns.
- Before capture, refund two parts of an order through the gateway. Complete it and check that only the remaining total was captured and the surplus released.
- After capture, make a partial refund and then refund the balance. Check each request amount and the cumulative provider total. Repeat by changing the status directly to Refunded.
- Refund part in the merchant portal. Confirm that Woo cannot refund more than the provider still holds. Check that the merchant sees an error without a new refund record.
- Check a hosted wallet order and an order with a rounded-up reservation. Confirm the surplus øre stays separate from refunds.

On disposable sandbox orders with both HPOS and post storage, check that the delete link is absent for gateway refunds and that a forced Woo REST deletion leaves the refund and totals intact on Woo 8.1+. Confirm that a failed refund leaves no provisional record. Separately verify that permanently deleting a test parent removes its children.

For a failure check, use a sandbox order with captured funds and force the gateway refund to fail. Change the status to Refunded and reload. Verify the error note, unchanged Woo refund balance, absence of a replacement manual refund and no release request. Repeat with a recent Cancelled order. On a successful full refund after a partial one, verify exactly one new request for the outstanding balance.
