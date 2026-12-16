# Payment operations

The [gateway](../gateways/WC_Gateway_Vipps.class.php) uses [VippsOperations](VippsOperations.class.php) and [VippsAccounting](VippsAccounting.class.php) to calculate capture and refund amounts. The gateway still owns the hooks, provider requests for moving money, order updates and error reporting. See [Refund handling](refunds.md) for the difference between a Woo refund record, a gateway refund and a change to Refunded.

Start with two questions. **How much is still reserved at Vipps? How much of it should the merchant collect?** The answers can differ. For example, if a customer cancels one item before shipment, its price can remain reserved even though the merchant must never capture it.

## Why capture follows shipment

The original design followed Norwegian merchants' practice of reserving money at checkout and collecting it when the goods shipped. This addressed concerns about advance payment (*forskuddsbetaling*). Vipps supported separate authorization and capture from the start. Immediate capture through `SALE` originally required a separate merchant agreement. This history explains the plugin's defaults. It does not establish today's legal or contractual requirements.

Woo had no dedicated order status for an authorized payment awaiting capture. An early gateway used On hold for authorization and Processing to trigger capture as shipping began. Completed meant the goods had already shipped. Waiting until then risked discovering a failed capture after the parcel had left the warehouse.

The difficulty with On hold was what it communicated. Customers could receive emails suggesting a payment problem even though the reservation had succeeded. The plugin let merchants choose the reservation status and changed the default to Processing in December 2023, in line with other gateways and merchant workflows. See the [original gateway comments](../gateways/WC_Gateway_Vipps.class.php#L554-L575).

| [Reservation setting](../gateways/WC_Gateway_Vipps.class.php#L1307-L1320) | Status after authorization | Later statuses that trigger capture with the standard hooks |
| --- | --- | --- |
| Processing (current default) | Processing | Completed |
| On hold (original default) | On hold | Processing or Completed |

The [gateway registers capture hooks](../gateways/WC_Gateway_Vipps.class.php#L226-L244) after removing the configured reservation status from the list supplied by `woo_vipps_captured_statuses`. This is why the same Processing status can mean different things in two stores. Check the payment balances before concluding that money has moved.

For immediately deliverable goods, Woo can report that the order needs no processing. The gateway checks [needs_processing()](../gateways/WC_Gateway_Vipps.class.php#L858-L878) and attempts capture before Woo completes payment. This covers orders consisting entirely of virtual, downloadable products. It is a separate path from a payment Vipps has already captured as `SALE`.

The planned [fulfilments integration](#partial-capture-by-order-line) will require **Processing** as the reservation status. With On hold, moving the order to Processing could capture the entire balance before the first shipment. On hold remains a supported legacy choice for merchants who keep fulfilment-based capture disabled.

## Why merchants can capture manually

Shipment is the usual trigger, but Woo cannot infer every merchant's agreement with a customer. For example, a merchant making a bespoke kitchen may have agreed on an advance payment. The merchant decides when to use the [Capture button](../Vipps.class.php#L2299-L2326). Its default status options are Processing and On hold, subject to `woo_vipps_show_capture_button` and the remaining balance.

The [button handler](../Vipps.class.php#L2260-L2277) requests **the entire outstanding eligible amount** through the same gateway method as a status change. It does not select a deposit amount or mark items as shipped. Completing the order still requests capture of any outstanding eligible balance.

## Why we refresh before an operation and calculate balances afterwards

With the original eCom API, the plugin could assume it knew about every capture, refund and cancellation. Operations completed synchronously. Each response included the updated balances, later called the aggregate. The plugin could save those amounts and use them for the next operation.

In 2019 Vipps introduced the merchant portal. A merchant could now capture, refund or cancel a payment without Woo knowing. Even a perfectly consistent set of local balances could be out of date. The plugin began refreshing payment details before financial operations so merchants would not have to remember to synchronize orders manually.

The transition to ePayment changed what the plugin could know **after** an operation. Vipps can process some payments asynchronously, including card payments. The operation response no longer supplied updated balances, and an immediate lookup could still show the previous amounts. The plugin therefore began using dead reckoning. After a successful request it applies the amount to the balances it had before the request.

For a time Express still required eCom, so each operation had separate code for both APIs. Wallet and card operations now use ePayment throughout. The two reasons for keeping the local balances up to date remain independent. A refresh accounts for changes made elsewhere. Dead reckoning accounts for our own latest request while Vipps catches up.

When reviewing a caller, check where it obtained its balances. A successful arithmetic check alone cannot establish freshness. Conversely, an immediate second lookup can overwrite a more recent local calculation. The [capture entry points](#capture-entry-points) describe when the gateway currently performs a lookup.

## One payment, four amounts

Use one payment reference, merchant and currency throughout a calculation. The [payment lifecycle](../lifecycle/README.md) identifies the attempt. Use integer minor units (øre for NOK). The examples display NOK for readability.

| Amount | Existing order metadata | Meaning |
| --- | --- | --- |
| Authorized | `_vipps_amount` | Original reservation for an authorized payment |
| Captured | `_vipps_captured` | Total ever captured, including money subsequently refunded |
| Refunded | `_vipps_refunded` | Total returned through Vipps |
| Cancelled | `_vipps_cancelled` | Total released from the reservation without capture |

These are local copies of provider amounts. [Normalization](../lifecycle/VippsPaymentLifecycle.class.php#L888-L901) calculates balances from the payment details. [The gateway](../gateways/WC_Gateway_Vipps.class.php#L2236-L2274) stores them and also updates local amounts after successful operations. Check freshness and payment state before using them. An amount on a newly created payment alone does not establish authorization.

| Question | Calculation |
| --- | --- |
| How much is still reserved? | Authorized − captured − cancelled |
| How much of the captured money has the merchant retained through Vipps? | Captured − refunded |
| How much can Vipps still refund on a refundable payment? | Captured − refunded |

Capture moves money out of the reservation. A refund returns captured money to the customer and never restores the reservation. Cancellation releases **all** remaining reserved money. It cannot return captured money.

All amounts must be nonnegative. Captured plus cancelled cannot exceed authorized. Refunded cannot exceed captured. If these checks fail, reconcile the figures before deciding what to do. Rounding a negative balance up to zero would hide the discrepancy.

## Using VippsAccounting

Choose the lookup according to what the caller knows about this payment attempt.

| Method on `VippsOperations` | When to use it | Provider lookups |
| --- | --- | --- |
| `get_accounting($order)` | Read only the four local amounts, for example immediately after a successful update. | None |
| `get_or_refresh_accounting($order, $gateway)` | Local amounts are sufficient if consistent. Recover incomplete or contradictory metadata on older orders. | One if the local snapshot fails |
| `refresh_accounting($order, $gateway)` | A merchant may have captured or refunded money elsewhere. Use this in place of an existing required lookup. | One |

Accounting reads the [ePayment endpoint](../api/VippsApi.class.php#L1248) directly. Hosted wallet and card payments use the same merchant credentials and payment reference, even while a Checkout session exists. See the [Checkout guide](https://developer.vippsmobilepay.com/docs/APIs/checkout-api/checkout-api-guide/) and [local API specifications](../../refactor/docs/README.md). The refresh verifies the reference, state presence, four explicit amounts, supplied currencies and accounting consistency before saving. It passes only financial details to the compatibility normalizer. Session polling, customer information and shipping remain in the payment lifecycle.

**Legacy Finnish bank transfers** bypass ePayment. The [Checkout lifecycle](../lifecycle/VippsPaymentLifecycle.class.php#L846-L866) builds the captured balances for a successful transfer. A local snapshot remains available when those amounts are present. A forced refresh raises `VippsAccountingException` before making a request. Preserve the existing bank transfer exclusions when moving gateway callers. Review historical orders before removing this exception with Checkout.

A failed lookup or invalid response stops recovery. The caller must report the error and stop the operation. Never retry a failed refresh by falling back to the previous local balances.

Order metadata already represents minor units. The reader accepts integers, their decimal string representations and exact whole floats produced by the gateway's rounding. It never multiplies them by 100. Missing or malformed amounts raise `VippsAccountingException`. In particular, a missing cancellation amount on an older order needs investigation or a refresh before it can be treated as zero.

| Method | Result in minor units |
| --- | --- |
| `get_remaining_reserved_amount()` | Reservation still open at Vipps, including any surplus |
| `get_remaining_refundable_amount()` | Captured money still held, before checking payment method restrictions or manual refunds |
| `get_remaining_capturable_amount($order_total, $noncapturable)` | Outstanding capture on an open payment, checked against the reservation |
| `VippsAccounting::calculate_refund($amount, $capturable, $refundable)` | An array with the **increase** in `noncapturable` and the **new** provider `refund` amount |

For a line refund, supply only that line's eligible capture and refund balances. Withhold from future capture first. Only the excess requires a provider refund. If that amount is zero, skip the provider refund call. The current [API client](../api/VippsApi.class.php#L1209-L1214) substitutes the order total for a zero amount.

Invalid inputs (including strings, floats and negative amounts) raise `InvalidArgumentException`. Impossible balances or requests raise [VippsAccountingException](VippsAccountingException.class.php), a subclass of `DomainException`. Catch this specific exception to handle accounting discrepancies separately from other domain errors. The caller must validate and convert stored values before use and decide how to handle errors. For example, a payment can have valid provider balances even when the reservation falls short of an edited order total. The capture calculation then fails while the provider balances remain available.

Run `php tests/payment-accounting.php` from the plugin root. [The standalone tests](../../tests/payment-accounting.php) cover examples 1–4 and inconsistent inputs. Example 5 belongs to the later allocation of amounts across fulfilments.

Run `php tests/payment-operations.php` to [compare snapshots](../../tests/payment-operations.php) with both aggregate formats and the gateway's local writes after capture, refund and cancellation. The tests use a simulated provider.

The [release hook](../gateways/WC_Gateway_Vipps.class.php#L349) reads `_vipps_capture_remaining`. Cancellation releases that entire balance. Older orders may still contain an obsolete `_vipps_cancel_remaining` value. The plugin ignores it. The normalized transaction summary retains `remainingAmountToCancel` for the admin view and integrations.

### Example 1. Cancel an order after partial capture

| Event | Authorized | Captured | Refunded | Cancelled | Still reserved | Retained |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Payment authorized | 300 | 0 | 0 | 0 | 300 | 0 |
| Two items shipped | 300 | 200 | 0 | 0 | 100 | 200 |
| Return the captured money | 300 | 200 | 200 | 0 | 100 | 0 |
| Release the reservation | 300 | 200 | 200 | 100 | 0 | 0 |

The merchant issued one Woo instruction. Two provider operations were necessary. If either fails, record which one succeeded before retrying.

## Capture entry points

- **Status change or admin button.** [maybe_capture_payment()](../gateways/WC_Gateway_Vipps.class.php#L1763) checks the existing completion guards and refreshes from ePayment before capture. A merchant may already have captured in the portal. A failed refresh takes the normal capture failure path, clears the release flag and puts the order on hold unless the merchant's filter opts out.
- **Automatic capture.** [maybe_complete_payment()](../gateways/WC_Gateway_Vipps.class.php#L858) handles orders that need no processing before Woo completes payment. If authorization recorded only the amount and status, capture can require one additional ePayment lookup. The later status hook skips the duplicate capture.
- **Shared gateway method.** [capture_payment()](../gateways/WC_Gateway_Vipps.class.php#L1820) reads the order balances, recovering missing or inconsistent data once. It checks legacy direct sales separately. A zero amount needs no capture request. A positive amount uses the existing order key and capture counter. Only success advances the counter and updates the local balances.

The ePayment capture response contains no updated balances. Vipps can process captures asynchronously, so an immediate payment lookup may still show the balances from before capture. The gateway therefore uses [dead reckoning](../gateways/WC_Gateway_Vipps.class.php#L1898) until the next refresh. It adds the captured amount to both the cumulative capture and the refundable balance, and subtracts it from the remaining reservation.

## How much should we capture?

Woo supplies the order total including tax, shipping, fees and discounts. Use the total **before deducting Woo refund records**. The plugin records the portion of gateway refunds that must reduce future capture in `_vipps_noncapturable`. Vipps has no corresponding operation at the time we make this commitment.

For an open payment with consistent figures, the [capture calculation](VippsOperations.class.php#L113) is

> Outstanding capture = Woo order total − cumulative captured − noncapturable

Do not subtract provider refunds again. The refunded money is already part of cumulative captured. Do not subtract noncapturable money from the provider reservation either. It can remain reserved until cancellation.

Compare the result with the actual reservation. If the order was edited upwards beyond the reservation, the calculation exposes a shortfall. If an adjustment takes the total below what was captured, review the refund history. Neither case justifies silently changing the amount. Once the reservation is closed, further capture is impossible even if the Woo total still shows a difference.

### Example 2. Refund before capture

A 300 NOK order has three items. The customer cancels one worth 100 NOK before anything ships.

| Event | Still reserved | Captured | Noncapturable | Outstanding capture |
| --- | ---: | ---: | ---: | ---: |
| Authorization | 300 | 0 | 0 | 300 |
| Woo gateway refund of 100 | 300 | 0 | 100 | 200 |
| Capture on completion | 100 | 200 | 100 | 0 |
| Release the remainder | 0 | 200 | 100 | 0 |

Woo records a 100 NOK refund. The provider refund amount is zero. Deleting the Woo record would lose the explanation for the 100 NOK reduction.

### Example 3. Rounding the reservation

An Express order totals 60.37 NOK. Vipps reserved 60.38 NOK because shipping was rounded up. Capture 60.37 NOK and release 0.01 NOK. The extra øre is neither a refund nor a noncapturable order item. A reservation of one øre on its own says nothing about whether capture is finished.

## What Woo asks us to do

| Instruction | Intended outcome |
| --- | --- |
| Complete the order | Capture all outstanding eligible amounts even if Woo still shows unfulfilled items. Then release any surplus, subject to the existing release policy. |
| Refund part through the gateway | Reduce future capture where possible. Return any balance from captured money. With partial capture, make this decision for each affected line. |
| Refund the whole order | Account for prior refunds, return the remaining money owed and release any unused reservation. |
| Cancel the order | Release reserved money. If funds were captured, handle the refund first, preserving the [age limit and exceptions](../gateways/WC_Gateway_Vipps.class.php#L689-L735). |
| Record a manual refund | Allow this only once no capture decisions remain. Woo records the merchant's adjustment without calling Vipps. |
| Fulfil items early (opt-in, future) | Capture the eligible share of those lines. A valid shipment may require no capture. |

**Finishing capture, releasing a reservation and refunding money are separate decisions.** A fully captured order can still be refundable. A completed Woo order can still have a reservation awaiting release. An immediately captured bank transfer has its own [refund restriction](../gateways/WC_Gateway_Vipps.class.php#L738-L752).

The current `_vipps_capture_complete` flag coordinates [the later release hook](../gateways/WC_Gateway_Vipps.class.php#L318-L372). Cancellation and refund handlers also set it. It cannot prove that every provider operation succeeded. The [manual refund guard](refunds.md#manual-refund-eligibility) checks whether capture has finished independently of this flag. Preserve that distinction when reviewing the fulfilments branch.

See the [Woo refund and status map](../../refactor/refactor-jobs/woocommerce-refunds.md) for hook priorities, manual refunds, failure cleanup and deletion. Woo's remaining refundable amount includes the effect of manual refunds. The Vipps balance does not.

## Partial capture by order line

**Planned internal API.** A caller identifies the order, the order lines and the quantities to capture. `VippsAccounting` calculates the eligible amount. `VippsOperations` checks the request, performs any necessary capture and records the result against the lines. Neither class needs a Woo fulfilment object. A future merchant interface could use the same API.

Woo fulfilments will be the first caller. Merchants must explicitly enable capture through fulfilments. Only then may the integration restrict actions such as editing or deleting a shipment whose items have been captured. Each restriction should explain which financial record it protects. Completing the order still captures the outstanding eligible amount, regardless of the setting.

These examples are acceptance criteria for the later fulfilments work. The current gateway handles refunds [before or after capture](refunds.md#starting-with-a-refund). The fulfilments branch adds a third case where part of a line has been captured.

### Example 4. A return while another item is on backorder

Three identical chairs cost 100 NOK each. Two ship and the merchant captures 200 NOK. The customer returns one delivered chair. Woo records a 100 NOK line refund.

1. Apply the refund against the 100 NOK still available to withhold on **that line**. This avoids an irreversible provider refund while preserving the eventual amount owed.
2. When the third chair ships, accept the fulfilment with **zero additional capture**. The customer keeps two chairs and has paid 200 NOK.
3. Release the remaining 100 NOK when the order is completed.

Repeat with four chairs, two shipped and one returned. Shipping the last two is worth 200 NOK but requires only 100 NOK of new capture. If the merchant instead refunds 150 NOK on the original three-chair line, withhold 100 NOK and refund 50 NOK through Vipps.

Validate the allocation against the order totals and earlier operations first. An unrelated backordered line cannot absorb a refund for a fully captured line. Missing line allocations, unexplained differences and legitimate zero captures must be distinguishable.

### Example 5. Divide a line without losing an øre

For an unchanged line without refunds, calculate the cumulative share in minor units. Multiply the line total including tax by the cumulative fulfilled quantity, divide by the ordered quantity, then round once. Subtract what was already captured on that line.

| Line total | First unit | Second unit | Third unit | Total captured |
| --- | ---: | ---: | ---: | ---: |
| 100.00 | 33.33 | 33.34 | 33.33 | 100.00 |
| 101.00 | 33.67 | 33.66 | 33.67 | 101.00 |

Shipping two units together must produce the same cumulative amount as shipping them separately. Replaying an unchanged fulfilment must collect nothing extra. Test edits, returns, shipping and fees separately before extending this calculation to them.

## Where the code will live

- **VippsAccounting** calculates balances and proposed amounts from supplied values. Its tests run without Woo, WordPress or network access.
- **VippsOperations** reads and refreshes order amounts and calculates the capture due. It will later apply merchant policy, call [VippsApi](../api/VippsApi.class.php) for financial operations, persist results and report failures. Preserve gateway entry points, filters and retry identifiers.
- **VippsFulfillments** will translate Woo fulfilment events into quantities and line identities when the feature is integrated.

The [operations job](../../refactor/refactor-jobs/payment-operations.md) tracks extraction and integration checks. This design introduces no new metadata.
