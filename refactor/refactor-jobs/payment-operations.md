# Extract capture, refund, and cancellation

Start with the [accounting model and worked examples](../../payment/operations/README.md) and the [WooCommerce refund and status map](woocommerce-refunds.md). Keep the Woo refund balance, Vipps balances and line allocations distinct.

Separate feature for later discussion — [persistent notices for failed captures and refunds](payment-operation-notices.md).

## Extraction sequence

**Woo testing, 2026-12-17.** Iver confirmed that capture and refund each ran once. After full capture and refund, pay-for-order no longer offered Vipps. A separate 99-øre refund failed as expected. Woo retained the Refunded status, logged the error and created no fallback manual refund.

Use the [payment state map](../../payment/operations/README.md#payment-states-for-one-order) to check that capture history survives a temporary block on release. Test a paid order reopened for editing, a failed first capture followed by a retry, a failed refund after capture, a failed release, and a paid order moved back to Pending or Failed. Include a genuinely failed attempt as a control. Verify that adding a status to `woo_vipps_release_statuses` schedules a release check independently of capture.

The [standalone calculator](../../payment/operations/VippsAccounting.class.php) and [accounting tests](../../tests/payment-accounting.php) cover provider balances, outstanding capture and the refund split for a single set of balances. The [order reader](../../payment/operations/VippsOperations.class.php) has [comparison tests](../../tests/payment-operations.php) against both normalized aggregate formats, local capture, refund and cancellation writes, and recovery of incomplete or inconsistent metadata.

**Capture accounting tested on 2026-12-16.** Iver reported that all capture test cases passed, including rounding and cancellation. The gateway now uses [accounting for capture](../../payment/operations/README.md#capture-entry-points). Status and admin captures require current balances. Direct and automatic capture recover missing or inconsistent local amounts once. Keep historical bank transfers out of ePayment refreshes. Review that exception at Checkout retirement.

**Refund accounting ready for Woo testing, 2026-12-16.** Verify the [gateway calculations and status failure guard](../../payment/operations/refunds.md#woo-integration-checks). The [manual refund guard and order screen](woocommerce-refunds.md#manual-refund-guard-and-order-screen) are ready for testing. [Refund deletion protection](../../payment/operations/refunds.md#deleting-a-refund) has standalone coverage and needs Woo testing. Manual refund deletion remains open for discussion.

**[Release of remaining reservations](../../payment/operations/README.md#releasing-the-remaining-reservation) ready for Woo testing.** Verify a reservation without capture, a completed order with a surplus, a refund before capture and the age safeguard on a captured order. Confirm one release note and no generic payment cancellation note. Then review the operations module as a whole before moving on to fulfilments.

1. Agree on the accounting examples. Turn them into standalone tests for integer amounts. Separate expected results from tests that document existing discrepancies.
2. Introduce `VippsAccounting` and replace calculations incrementally. Compare local balances with normalized provider responses for the same payment reference. Preserve existing metadata and public methods.
3. Extract `VippsOperations` and move hooks one path at a time. Verify retries, hook priorities and the order of provider calls and local saves.
4. Review and fix discrepancies separately. Include failed gateway refunds followed by Woo's manual fallback, manual-refund eligibility and messaging, and protection against deleting gateway refunds while allowing Woo to clean up failed attempts.
5. Implement and test the [internal partial capture API](../../payment/operations/README.md#partial-capture-by-order-line) with Woo fulfilments unavailable. Cover line allocations, cumulative rounding, refunds, zero capture, retries and completion after partial capture. Agree on shipping and fee allocation before implementation.
6. Review the fulfilments branch against those tests. Add the opt-in integration separately. Verify that disabling it leaves Woo fulfilment actions unrestricted by the plugin. With it enabled, document and test the reason for each restriction, including edits, deletion and portal operations that leave the line allocation unknown.

Woo fulfilments provide the initial merchant interface. A separate UI can use the same internal API later if merchants need one. No public partial capture API or additional UI is planned for this extraction.

Require Processing as the reservation status for fulfilment-based capture. Explain the conflict when enabling the feature with On hold or switching back while it is enabled. Preserve the legacy On hold workflow for stores that leave the feature disabled. Test both settings directions and keep the explicit Capture button available at the merchant's discretion. After a partial shipment, verify that manual capture collects only the eligible remainder and later shipments cannot collect it again.

## Regression case for cancellation after capture

[cancel_payment()](../../payment/gateways/WC_Gateway_Vipps.class.php#L2015) now records only the uncaptured amount as cancelled and clears the remaining reservation. For 300 NOK authorized and 200 NOK captured, the [regression test](../../tests/payment-reconciliation.php) expects 100 NOK cancelled and zero remaining, even if the 200 NOK was subsequently refunded. Previously the local calculation produced 300 NOK cancelled and −200 NOK remaining. The provider request is unchanged.

In the sandbox, compare `_vipps_cancelled` and `_vipps_capture_remaining` immediately after cancellation and again after a full payment refresh. The immediate financial lookup now checks that the reservation is closed before updating local balances. Repeat with the 60.38 NOK reservation below and with no prior capture. When integrating the fulfilments branch, omit its two writes to the retired `_vipps_cancel_remaining` field.

## Before

`WC_Gateway_Vipps` registers order-status hooks and implements capture, refund, cancellation, and release of remaining authorization. Some paths are entered through order-screen actions. The current refund guard blocks manual WooCommerce refunds until capture is finished. The ePayment transport lives in `VippsApi`. [Gateway refund guard](../../payment/gateways/WC_Gateway_Vipps.class.php#L918) · [Capture](../../payment/gateways/WC_Gateway_Vipps.class.php#L1837) · [ePayment calls](../../payment/api/VippsApi.class.php#L1153)

## After

`payment/operations/` owns when and how much to capture, refund, cancel, or release. It records and reconciles results against the order and calls the API module for provider requests. WooCommerce gateway methods and admin actions delegate to it through their existing interfaces.

Preserve hook order, amount calculations, idempotency, and the manual-refund rule during the move. This gives the separate fulfilments branch one place to integrate order-line partial capture when it is ready for review.

## Retrieve customer and shipping details only when needed

During hosted Checkout cancellation, the [session cleanup](../../payment/vipps_checkout/VippsCheckout.class.php#L100) can remove the session ID while the Express flag remains. A subsequent [payment lookup](../../payment/gateways/WC_Gateway_Vipps.class.php#L2107) can then normalize an ePayment response containing only an email address and no shipping details. [The regression test](../../tests/express-population.php) covers this input.

Review callers before separating financial lookups from customer and shipping data retrieval. Capture, refund, cancellation and release of remaining funds should request only the financial data they need. Where a provider includes customer data automatically, avoid unnecessary processing and extra lookups. Keep the full response available for populating partial orders, callers that display customer details and existing public methods and filters. Verify financial operations both before and after hosted session cleanup.

## Verify

Exercise capture by status transition and by admin action, full and partial refunds, unpaid cancellation, and release of the remaining authorization. Check representative orders created before the change and verify the merchant account used after a test/live switch. For both capture and refund, retry after provider success and an interrupted local save. Compare the request ID, provider totals, and locally recorded balances before and after replay. Record current behavior before extraction. Line-level fulfilments remain a separate job.

## Minimum amounts for partial operations

The [ePayment API](https://developer.vippsmobilepay.com/api/epayment/) lists capture and refund minimums of 100 øre for NOK, 1 øre for DKK and 1 cent for EUR. Iver observed a rejected sub-krone NOK capture and a successful release of a smaller remainder. The fulfilments branch already checks the capture minimum in `get_min_capture_amount()`. Keep provider limits outside the accounting arithmetic.

Test a 99-øre NOK capture, a final instalment below the minimum, an exact 100-øre capture, and a VAT-only refund on a 1 NOK capture. Check the merchant error, unchanged balances after rejection, and retry behavior. Confirm a 1-øre DKK capture and a 1-cent EUR refund independently. Keep release of the entire unused reservation separate from capture and refund limits.

## Shipping rounding regression

Iver verified this case on 2026-12-15. With a 1.00 NOK item including VAT and 47.50 NOK shipping before 25% VAT, Vipps reserved 60.38 NOK. WooCommerce captured 60.37 NOK and the plugin cancelled the remaining 0.01 NOK on completion. The shipping quote takes the larger of rounding the combined amount and adding separately rounded cost and VAT.

Repeat under the same Woo tax settings. Check the reservation, captured total and release independently. For partial fulfilments, distinguish a rounding remainder from funds still required for undelivered items. Also test release after items are removed.
