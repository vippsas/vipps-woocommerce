# Payment operations follow-up

The [current operations module](../../payment/operations/README.md) was tagged `refactor-operations-tested-2026-12-17`. See [refund handling](../../payment/operations/refunds.md), the [Woo source map](woocommerce-refunds.md) and the separate [merchant notices proposal](payment-operation-notices.md).

**Woo testing, 2026-12-17.** Iver confirmed that capture and refund each ran once. After full capture and refund, pay-for-order no longer offered Vipps. A separate 99-øre refund failed as expected. Woo retained the Refunded status, logged the error and created no fallback manual refund.

## Partial capture by order line

**Planned internal API.** A caller identifies the order, the order lines and the quantities to capture. `VippsAccounting` calculates the eligible amount. `VippsOperations` checks the request, performs any necessary capture and records the result against the lines. Neither class needs a Woo fulfilment object. A future merchant interface could use the same API.

Woo fulfilments will be the first caller. Merchants must explicitly enable capture through fulfilments. Only then may the integration restrict actions such as editing or deleting a shipment whose items have been captured. Each restriction should explain which financial record it protects. Completing the order still captures the outstanding eligible amount, regardless of the setting.

These examples are acceptance criteria for the later fulfilments work. The current gateway handles refunds [before or after capture](../../payment/operations/refunds.md#starting-with-a-refund). The fulfilments branch adds a third case where part of a line has been captured.

### A return while another item is on backorder

Three identical chairs cost 100 NOK each. Two ship and the merchant captures 200 NOK. The customer returns one delivered chair. Woo records a 100 NOK line refund.

1. Apply the refund against the 100 NOK still available to withhold on **that line**. This avoids an irreversible provider refund while preserving the eventual amount owed.
2. When the third chair ships, accept the fulfilment with **zero additional capture**. The customer keeps two chairs and has paid 200 NOK.
3. Release the remaining 100 NOK when the order is completed.

Repeat with four chairs, two shipped and one returned. Shipping the last two is worth 200 NOK but requires only 100 NOK of new capture. If the merchant instead refunds 150 NOK on the original three-chair line, withhold 100 NOK and refund 50 NOK through Vipps.

Validate the allocation against the order totals and earlier operations first. An unrelated backordered line cannot absorb a refund for a fully captured line. Missing line allocations, unexplained differences and legitimate zero captures must be distinguishable.

### Divide a line without losing an øre

For an unchanged line without refunds, calculate the cumulative share in minor units. Multiply the line total including tax by the cumulative fulfilled quantity, divide by the ordered quantity, then round once. Subtract what was already captured on that line.

| Line total | First unit | Second unit | Third unit | Total captured |
| --- | ---: | ---: | ---: | ---: |
| 100.00 | 33.33 | 33.34 | 33.33 | 100.00 |
| 101.00 | 33.67 | 33.66 | 33.67 | 101.00 |

Shipping two units together must produce the same cumulative amount as shipping them separately. Replaying an unchanged fulfilment must collect nothing extra. Test edits, returns, shipping and fees separately before extending this calculation to them.

## Integration sequence

1. Implement and test the [internal partial capture API](#partial-capture-by-order-line) with Woo fulfilments unavailable. Cover line allocations, cumulative rounding, refunds, zero capture, retries and completion after partial capture. Agree on shipping and fee allocation before implementation.
2. Review the fulfilments branch against those tests. Add the opt-in integration separately. Verify that disabling it leaves Woo fulfilment actions unrestricted by the plugin. With it enabled, document and test the reason for each restriction, including edits, deletion and portal operations that leave the line allocation unknown.

Require Processing as the reservation status for fulfilment-based capture. Explain the conflict when enabling the feature with On hold or switching back while it is enabled. Preserve the legacy On hold workflow for stores that leave the feature disabled. Test both settings directions and keep the explicit Capture button available at the merchant's discretion. After a partial shipment, verify that manual capture collects only the eligible remainder and later shipments cannot collect it again.

## Regression case for cancellation after capture

[cancel_payment()](../../payment/gateways/WC_Gateway_Vipps.class.php#L2016) now records only the uncaptured amount as cancelled and clears the remaining reservation. For 300 NOK authorized and 200 NOK captured, the [regression test](../../tests/payment-reconciliation.php) expects 100 NOK cancelled and zero remaining, even if the 200 NOK was subsequently refunded. Previously the local calculation produced 300 NOK cancelled and −200 NOK remaining. The provider request is unchanged.

In the sandbox, compare `_vipps_cancelled` and `_vipps_capture_remaining` immediately after cancellation and again after a full payment refresh. The immediate financial lookup now checks that the reservation is closed before updating local balances. Repeat with the 60.38 NOK reservation below and with no prior capture. When integrating the fulfilments branch, omit its two writes to the retired `_vipps_cancel_remaining` field.

## Review older capture safeguards

- Check whether the Capture button still needs its one-øre tolerance now that finished capture is recorded. Test a reopened order, a released surplus and a partial portal capture. A negative display estimate can occur after release.
- Check the “Payment already captured” note when pre-capture refunds cover the entire total. Nothing due does not prove a capture occurred.

## Retrieve customer and shipping details only when needed

During hosted Checkout cancellation, the [session cleanup](../../payment/vipps_checkout/VippsCheckout.class.php#L100) can remove the session ID while the Express flag remains. A subsequent [payment lookup](../../payment/gateways/WC_Gateway_Vipps.class.php#L2185) can then normalize an ePayment response containing only an email address and no shipping details. [The regression test](../../tests/express-population.php) covers this input.

Review callers before separating financial lookups from customer and shipping data retrieval. Capture, refund, cancellation and release of remaining funds should request only the financial data they need. Where a provider includes customer data automatically, avoid unnecessary processing and extra lookups. Keep the full response available for populating partial orders, callers that display customer details and existing public methods and filters. Verify financial operations both before and after hosted session cleanup.

## Verify

Exercise capture by status transition and by admin action, full and partial refunds, unpaid cancellation, and release of the remaining authorization. Check representative orders created before the change and verify the merchant account used after a test/live switch. For both capture and refund, retry after provider success and an interrupted local save. Compare the request ID, provider totals, and locally recorded balances before and after replay. Record current behavior before adding line-level capture.

## Minimum amounts for partial operations

The [ePayment API](https://developer.vippsmobilepay.com/api/epayment/) lists capture and refund minimums of 100 øre for NOK, 1 øre for DKK and 1 cent for EUR. Iver observed a rejected sub-krone NOK capture and a successful release of a smaller remainder. The fulfilments branch already checks the capture minimum in `get_min_capture_amount()`. Keep provider limits outside the accounting arithmetic.

Test a 99-øre NOK capture, a final instalment below the minimum, an exact 100-øre capture, and a VAT-only refund on a 1 NOK capture. Check the merchant error, unchanged balances after rejection, and retry behavior. Confirm a 1-øre DKK capture and a 1-cent EUR refund independently. Keep release of the entire unused reservation separate from capture and refund limits.

## Shipping rounding regression

Iver verified this Express case on 2026-12-15. With a 1.00 NOK item including VAT and 47.50 NOK shipping before 25% VAT, Vipps reserved 60.38 NOK. WooCommerce captured 60.37 NOK and the plugin cancelled the remaining 0.01 NOK on completion. The shipping quote takes the larger of rounding the combined amount and adding separately rounded cost and VAT.

Repeat under the same Woo tax settings. Compare the [three checkout paths](../../payment/operations/README.md#example-2-rounding-the-reservation) before expecting a surplus. The Checkout Block reserved exactly 60.37 NOK in the December retest. Check the reservation, captured total and release independently. For partial fulfilments, distinguish a rounding remainder from funds still required for undelivered items. Also test release after items are removed.
