# Payment operations

Use this module to trace a change in the money on a one-time Vipps or card payment.

| Question | Start here |
| --- | --- |
| What triggered an operation, and what will Woo tell the merchant? | [WC_Gateway_Vipps](../gateways/WC_Gateway_Vipps.class.php) handles status changes, admin actions, capture and refund requests, and errors. |
| What can we do with this order? | [VippsOperations](VippsOperations.class.php) verifies the payment, applies the rules for the order and releases unused reservations. |
| How much can we collect, refund or release? | [VippsAccounting](VippsAccounting.class.php) calculates from supplied amounts in minor units. A snapshot has no order reference and makes no API calls. |
| Why do Woo and Vipps show different refunds? | [Refund handling](refunds.md) traces both refund buttons and the Refunded and Cancelled status changes. |

Start with two questions. **How much is still reserved at Vipps? How much of it should the merchant collect?** The answers can differ. For example, if a customer cancels one item before shipment, its price can remain reserved even though the merchant must never capture it.

## What Woo asks us to do

Start in [WC_Gateway_Vipps](../gateways/WC_Gateway_Vipps.class.php). The wallet gateway registers the order status hooks for both wallet and card. A status change tells us what Woo wants to happen. Check the payment balances and order notes to see what succeeded.

| Trigger | Entry point | What happens |
| --- | --- | --- |
| Authorization of goods that need no processing | `maybe_complete_payment()` | Attempt automatic capture before Woo completes payment. |
| Enter a capture status (normally Completed) or press Capture | `maybe_capture_payment()` | Check for a previous capture and collect the outstanding eligible amount. |
| Refund through the gateway | `process_refund()` | Before capture, withhold the amount from future collection. After a capture, return money through Vipps. |
| Refund manually | `woocommerce_create_refund()` | Check eligibility before Woo records a refund handled outside Vipps. |
| Enter Refunded | `maybe_refund_order()` | Refund the outstanding Woo balance before Woo can record a manual refund. |
| Enter Cancelled | `maybe_cancel_order()` | Check for captured funds and the [age safeguard](refunds.md#starting-with-a-status-change) before refunding. |
| After the other status handlers on Completed, Refunded or Cancelled by default | `maybe_cancel_reserved_amount()` | Check whether we can [release the unused reservation](#releasing-the-remaining-reservation). |

**Cancelling a Woo order can require two operations.** Refund any money owed from earlier captures, then release what remains reserved. The provider's cancellation call only does the second part. Pressing Capture directly does not itself trigger a status change or the automatic release check.

## Payment states for one order

**A merchant can reopen a Woo order for editing. That does not reopen the payment.** Moving a paid order from Completed to Processing or On hold and back to Completed must never collect the money twice. Moving it to Pending or Failed must never start a replacement payment.

Each row describes what can still happen to the money on one payment reference. Derive the phase from the payment history and balances. There is no separate phase field on the order.

| Phase | How to recognize it | What can happen next |
| --- | --- | --- |
| Awaiting authorization | Payment has started but Vipps has yet to confirm the outcome. | Resume or check the existing attempt. If it fails without authorization, the [retry rules](../lifecycle/README.md#when-a-failed-payment-can-be-retried) may allow a new attempt. |
| Capture open | Vipps has authorized the payment and the merchant still intends to collect money. | Capture the eligible amount. Before the first capture a gateway refund reduces future capture. After any capture the current gateway can only refund captured money. |
| Capture finished, release outstanding | No further capture is intended, but Vipps still holds a reservation. | Release the remainder when permitted. Captured money can still be refunded. A failed release leaves the payment in this phase. |
| Only refunds remain | Nothing is reserved and Vipps still holds captured money. | Refund up to the eligible balance. Check previous manual refunds and payment method restrictions first. |
| No money remains at Vipps | An authorized payment has no reservation and no captured money left to return. | No further financial operation on this payment. This includes releasing the entire reservation without ever capturing. |

An exact capture can go straight from open capture to only refunds remaining. A pre-capture refund can instead leave the whole reservation to release. A refund after capture never restores the ability to capture that money again. See the [Express example](refunds.md#worked-example-from-an-express-order) for a payment where Woo has nothing left to refund even though Vipps still holds 46.50 NOK.

### Three different milestones

| Question | Where to look |
| --- | --- |
| Has the partial order been populated? | `VippsExpress::is_order_populated()` concerns the information needed to make the order usable, including shipping where required. |
| Has Woo handled this payment attempt? | [`_vipps_attempt_finalized`](../lifecycle/README.md#what-a-finalized-attempt-means) also covers unsuccessful attempts. A handled failure alone cannot prove that the customer paid. |
| Have we finished collecting money? | Capture can finish with a full capture, a reduced capture or no capture at all. The [balances](#one-payment-four-amounts) tell us what remains to release or refund. |

### Capture history and release permission

**Have we finished capturing?** `VippsOperations::has_finished_capturing()` reads `_vipps_capture_complete`. A true value means we intend to collect no more money on this payment. It says nothing about how much we collected.

`finish_capturing()` records this decision after collecting the eligible amount, resolving a full refund or cancellation, or successfully releasing the reservation. It also covers cases where nothing was due. The caller saves the order. A failed first capture leaves collection open for a retry. A later failure never erases this history.

**May we release the remainder now?** A failed refund can leave both captured and reserved funds on the same payment. Woo keeps running status handlers after the failure. `block_release()` tells `should_release_reservation()` to skip automatic release for this order in the current request. A successful retry that calls `finish_capturing()` lifts the block. The block expires at the end of the request.

**May we start a new payment?** The [lifecycle retry check](../lifecycle/README.md#when-a-failed-payment-can-be-retried) also uses capture evidence and Woo’s paid and completed dates. Older orders may lack the marker. Its absence alone cannot establish that a payment is safe to restart.

## One payment, four amounts

Use one payment reference, merchant and currency throughout a calculation. The [payment lifecycle](../lifecycle/README.md) identifies the attempt. Use integer minor units (øre for NOK). The examples display NOK for readability.

| Amount | Existing order metadata | Meaning |
| --- | --- | --- |
| Authorized | `_vipps_amount` | Original reservation for an authorized payment |
| Captured | `_vipps_captured` | Total ever captured, including money subsequently refunded |
| Refunded | `_vipps_refunded` | Total returned through Vipps |
| Cancelled | `_vipps_cancelled` | Total released from the reservation without capture |

These are local copies of provider amounts. [Normalization](../lifecycle/VippsPaymentLifecycle.class.php#L1091) calculates balances from the payment details. [The gateway](../gateways/WC_Gateway_Vipps.class.php#L2314) stores them and also updates local amounts after successful operations. Check freshness and payment state before using them. An amount on a newly created payment alone does not establish authorization.

| Question | Calculation |
| --- | --- |
| How much is still reserved? | Authorized − captured − cancelled |
| How much of the captured money has the merchant retained through Vipps? | Captured − refunded |
| How much can Vipps still refund on a refundable payment? | Captured − refunded |

Capture moves money out of the reservation. A refund returns captured money to the customer and never restores the reservation. Cancellation releases **all** remaining reserved money. It cannot return captured money.

All amounts must be nonnegative. Captured plus cancelled cannot exceed authorized. Refunded cannot exceed captured. If these checks fail, reconcile the figures before deciding what to do. Rounding a negative balance up to zero would hide the discrepancy.

## Capture entry points

- **Status change or admin button.** [maybe_capture_payment()](../gateways/WC_Gateway_Vipps.class.php#L1835) checks the existing completion guards and refreshes from ePayment before capture. A merchant may already have captured in the portal. A failed refresh takes the normal capture failure path, blocks automatic release and puts the order on hold unless the merchant's filter opts out.
- **Automatic capture.** [maybe_complete_payment()](../gateways/WC_Gateway_Vipps.class.php#L863) handles orders that need no processing before Woo completes payment. The return poll supplies the balances. When they are missing or inconsistent, capture can require one additional ePayment lookup. The later status hook skips the duplicate capture.
- **Shared gateway method.** [capture_payment()](../gateways/WC_Gateway_Vipps.class.php#L1899) reads the order balances, recovering missing or inconsistent data once. It checks legacy direct sales separately. When nothing remains due, record that capture has finished without sending a capture request. A positive amount uses the existing order key and capture counter. Only a successful capture request advances the counter and updates the local balances.

The ePayment capture response contains no updated balances. Vipps can process captures asynchronously, so an immediate payment lookup may still show the balances from before capture. The gateway therefore uses [dead reckoning](../gateways/WC_Gateway_Vipps.class.php#L1987) until the next refresh. It adds the captured amount to both the cumulative capture and the refundable balance, and subtracts it from the remaining reservation.

## How much should we capture?

Woo supplies the order total including tax, shipping, fees and discounts. Use the total **before deducting Woo refund records**. The plugin records the portion of gateway refunds that must reduce future capture in `_vipps_noncapturable`. Vipps has no corresponding operation at the time we make this commitment.

For an open payment with consistent figures, the [capture calculation](VippsOperations.class.php#L197) is

> Outstanding capture = Woo order total − cumulative captured − noncapturable

Do not subtract provider refunds again. The refunded money is already part of cumulative captured. Do not subtract noncapturable money from the provider reservation either. It can remain reserved until cancellation.

Compare the result with the actual reservation. If the order was edited upwards beyond the reservation, the calculation exposes a shortfall. If an adjustment takes the total below what was captured, review the refund history. Neither case justifies silently changing the amount. Once the reservation is closed, further capture is impossible even if the Woo total still shows a difference.

### Example 1. Refund before capture

A 300 NOK order has three items. The customer cancels one worth 100 NOK before anything ships.

| Event | Still reserved | Captured | Noncapturable | Outstanding capture |
| --- | ---: | ---: | ---: | ---: |
| Authorization | 300 | 0 | 0 | 300 |
| Woo gateway refund of 100 | 300 | 0 | 100 | 200 |
| Capture on completion | 100 | 200 | 100 | 0 |
| Release the remainder | 0 | 200 | 100 | 0 |

Woo records a 100 NOK refund. The provider refund amount is zero. Deleting the Woo record would lose the explanation for the 100 NOK reduction.

### Example 2. Rounding the reservation

In the December 2026 tests, a 1.00 NOK product including VAT and 47.50 NOK shipping before 25% VAT gave exactly 11.875 NOK shipping VAT. Product prices included VAT and tax rounding at subtotal level was off. Woo displayed 11.88 on the shipping line but stored 11.87 as the shipping tax in the Blocks and Express orders.

| Checkout | Woo order total | Vipps reservation | What accounts for the difference |
| --- | ---: | ---: | --- |
| Checkout Block | 60.37 | 60.37 | The cart displayed 60.38. The Store API recalculated the order before payment. |
| Express | 60.37 | 60.38 | Vipps reserved the higher shipping quote before the plugin added the shipping line to the order. |
| Classic | 60.38 | — | Classic copied the cart total. Only the Woo order total is recorded here. |

For Express, capture 60.37 NOK and release 0.01 NOK. There is no surplus to release on the Blocks order. A reservation of one øre on its own says nothing about whether capture is finished.

For either 60.37 NOK order, refunding the displayed shipping of 59.38 leaves 0.99 NOK for the product. Vipps rejected that final refund in testing. Check the stored shipping tax and Woo tax settings before investigating the refund calculation. See [`VippsExpressShipping::apply_shipping_line()`](../express/VippsExpressShipping.class.php) for how we apply the selected rate.

## When capture fails or the button is missing

1. Check the reservation status and [capture triggers](#why-capture-follows-shipment). A failed status or button capture normally puts the order On hold. The `woo_vipps_on_hold_on_failed_capture` filter can disable that transition. Check the order notes before retrying.
2. Check [`Vipps::order_item_add_capture_button()`](../Vipps.class.php#L2306). After any capture the button treats less than two minor units remaining after withholding as a possible rounding surplus. This display rule predates the finished-capture marker. It does not set a minimum for the actual capture or release.
3. Check `_vipps_capture_failures`. Some shops automate capture and keep trying even after a reservation expires. After ten counted failures, `capture_payment()` stops sending capture requests. Temporary API exceptions and failures during the preceding balance lookup do not increment this counter.

### Getting complete transaction details

The order metabox originally let merchants retrieve transaction details for support. **Requesting complete details also re-enables capture attempts** after the failure limit. Use [Vipps::ajax_vipps_payment_details()](../Vipps.class.php#L1677) to trace this action. The ordinary balance refresh leaves the counter alone.

On a non-pending order, retrieving payment details saves the refreshed payment metadata and resets the failure counter. This lets the merchant reconcile changes made in the Vipps portal. It neither retries capture nor extends an expired reservation. Check the transaction before deciding whether to retry. The merchant can use the information to correct a missing address manually. The refresh leaves customer addresses alone.

For pending orders the handler displays the details without saving the refreshed balances or the counter reset. This avoids a competing write while the [payment lifecycle](../lifecycle/README.md) may be processing the customer's return, a delayed callback or periodic recovery.

## Releasing the remaining reservation

Even after an order reaches Completed, Refunded or Cancelled, Vipps may still hold funds the merchant no longer intends to collect. For example, if the customer cancels one item before shipment, the merchant captures less than the original reservation. Releasing the difference makes those funds available to the customer again.

[maybe_cancel_reserved_amount()](../gateways/WC_Gateway_Vipps.class.php) is the single automatic release path. It runs after the status handlers have dealt with capture or refund. See [capture history and release permission](#capture-history-and-release-permission).

`woo_vipps_captured_statuses` controls when to attempt capture. `woo_vipps_release_statuses` controls when to check for release. Register the filter before gateway hook registration and use Woo status names without the `wc-` prefix. Adding `shipped` to the release list applies the same safeguards as Completed. Capture still needs its own trigger.

| Woo status | Before release |
| --- | --- |
| Completed | Finish capture first. Require evidence of an actual capture before releasing a surplus. |
| Refunded | Finish the [Woo refund](refunds.md) first. A full refund before capture can leave the entire authorization to release. |
| Cancelled | Check for a capture, including one made in the portal. Refund captured money through Woo first. An order older than the automatic refund threshold with captured money needs merchant review. Skip automatic release in that case. |

`VippsOperations::should_release_reservation()` requires finished capture, no block and an eligible status. Only payments interpreted as `authorized` or `complete` qualify. The `woo_vipps_never_cancel_uncaptured_money` filter can prevent release on all eligible statuses except Cancelled. An explicit cancellation overrides this opt-out. Historical bank transfers have no reservation to release.

Use the snapshot from the preceding operation. Recover missing or inconsistent amounts once from ePayment. The remaining reservation is the authorization less cumulative capture and cancellation. A cached `_vipps_capture_remaining` can be stale. A zero balance needs no request or note.

The public `cancel_payment()` delegates to `VippsOperations::release_reservation()`. Vipps receives the payment reference and the same request ID (1) on every attempt. The API releases the whole remaining reservation and takes no amount. On success, save the cumulative amount released, set the remaining reservation to zero and add one note for the amount just released. This can include an extra øre from rounding.

One ePayment lookup then refreshes both status and balances. If it fails or still shows an open reservation, keep the local calculation and log the discrepancy. A timeout can occur after Vipps receives the request. Report the original error and check the balances in that case too. Only provider confirmation can establish that the reservation was released after a timeout.

Older orders may still contain an obsolete `_vipps_cancel_remaining` value. The plugin ignores it. The normalized transaction summary retains `remainingAmountToCancel` for the admin view and integrations.

### Example 3. Cancel an order after partial capture

Take the 300 NOK order from example 1. Woo has already recorded a 100 NOK refund before capture. This time the merchant presses Capture while the order is still Processing. That collects the remaining 200 NOK and leaves 100 NOK reserved. The merchant then cancels the order within the automatic refund period. Woo has exactly 200 NOK left to refund.

| Event | Authorized | Captured | Refunded | Cancelled | Still reserved | Retained |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Payment authorized | 300 | 0 | 0 | 0 | 300 | 0 |
| Withhold 100 through a Woo refund | 300 | 0 | 0 | 0 | 300 | 0 |
| Capture the eligible amount | 300 | 200 | 0 | 0 | 100 | 200 |
| Return the captured money | 300 | 200 | 200 | 0 | 100 | 0 |
| Release the reservation | 300 | 200 | 200 | 100 | 0 | 0 |

The single change to Cancelled requires two provider operations. If either fails, check which one succeeded before retrying.

## Why we refresh before an operation and calculate balances afterwards

With the original eCom API, the plugin could assume it knew about every capture, refund and cancellation. Operations completed synchronously. Each response included the updated balances, later called the aggregate. The plugin could save those amounts and use them for the next operation.

In 2019 Vipps introduced the merchant portal. A merchant could now capture, refund or cancel a payment without Woo knowing. Even a perfectly consistent set of local balances could be out of date. The plugin began refreshing payment details before financial operations so merchants would not have to remember to synchronize orders manually.

The transition to ePayment changed what the plugin could know **after** an operation. Vipps can process some payments asynchronously, including card payments. The operation response no longer supplied updated balances, and an immediate lookup could still show the previous amounts. The plugin therefore began using dead reckoning. After a successful request it applies the amount to the balances it had before the request.

For a time Express still required eCom, so each operation had separate code for both APIs. Wallet and card operations now use ePayment throughout. The two reasons for keeping the local balances up to date remain independent. A refresh accounts for changes made elsewhere. Dead reckoning accounts for our own latest request while Vipps catches up.

When reviewing a caller, check where it obtained its balances. A successful arithmetic check alone cannot establish freshness. Conversely, an immediate second lookup can overwrite a more recent local calculation. The [capture entry points](#capture-entry-points) describe when the gateway currently performs a lookup.

## Using VippsAccounting

Choose the lookup according to what the caller knows about this payment attempt.

| Method on `VippsOperations` | When to use it | Provider lookups |
| --- | --- | --- |
| `get_accounting($order)` | Read only the four local amounts, for example immediately after a successful update. | None |
| `get_or_refresh_accounting($order, $gateway)` | Local amounts are sufficient if consistent. Recover incomplete or contradictory metadata on older orders. | One if the local snapshot fails |
| `refresh_accounting($order, $gateway)` | A merchant may have captured or refunded money elsewhere. Use this in place of an existing required lookup. | One |

Accounting reads the [ePayment endpoint](../api/VippsApi.class.php#L1204) directly. Hosted wallet and card payments use the same merchant credentials and payment reference, even while a Checkout session exists. See the [Checkout guide](https://developer.vippsmobilepay.com/docs/APIs/checkout-api/checkout-api-guide/) and [local API specifications](../../refactor/docs/README.md). The refresh verifies the reference, a recognized payment state, four explicit amounts, supplied currencies and accounting consistency before saving. It passes only financial details to the compatibility normalizer. Session polling, customer information and shipping remain in the payment lifecycle.

**Legacy Finnish bank transfers** bypass ePayment. The [Checkout lifecycle](../lifecycle/VippsPaymentLifecycle.class.php#L1091) builds the captured balances for a successful transfer. A local snapshot remains available when those amounts are present. A forced refresh raises `VippsAccountingException` before making a request. Review historical orders before removing this exception with Checkout.

A failed lookup or invalid response stops recovery. The caller must report the error and stop the operation. Never retry a failed refresh by falling back to the previous local balances.

The four provider amounts in order metadata already represent minor units. The reader accepts integers, their decimal string representations and exact whole floats produced by the gateway's rounding. It never multiplies them by 100. Missing or malformed amounts raise `VippsAccountingException`. In particular, a missing cancellation amount on an older order needs investigation or a refresh before it can be treated as zero.

| Method | Result in minor units |
| --- | --- |
| `get_remaining_reserved_amount()` | Reservation still open at Vipps, including any surplus |
| `get_remaining_refundable_amount()` | Captured money still held, before checking payment method restrictions or manual refunds |
| `get_remaining_capturable_amount($order_total, $noncapturable)` | Outstanding capture on an open payment, checked against the reservation |
| `VippsAccounting::calculate_refund($amount, $capturable, $refundable)` | An array with the **increase** in `noncapturable` and the **new** provider `refund` amount |

The calculator can split a refund across both balances. The [current gateway](refunds.md#starting-with-a-refund) supplies only one eligible balance at a time. If that amount is zero, skip the provider refund call. The [legacy gateway helper](refunds.md#starting-with-a-refund) substitutes the order total for zero. The API client requires a positive integer in minor units.

Invalid inputs to `VippsAccounting` (including strings, floats and negative amounts) raise `InvalidArgumentException`. Impossible balances or requests raise [VippsAccountingException](VippsAccountingException.class.php), a subclass of `DomainException`. Catch this specific exception to handle accounting discrepancies separately from other domain errors. The caller must validate and convert stored values before use and decide how to handle errors. For example, a payment can have valid provider balances even when the reservation falls short of an edited order total. The capture calculation then fails while the provider balances remain available.

## Why capture follows shipment

The original design followed Norwegian merchants' practice of reserving money at checkout and collecting it when the goods shipped. This addressed concerns about advance payment (*forskuddsbetaling*). Vipps supported separate authorization and capture from the start. Immediate capture through `SALE` originally required a separate merchant agreement. This history explains the plugin's defaults. It does not establish today's legal or contractual requirements.

Woo had no dedicated order status for an authorized payment awaiting capture. An early gateway used On hold for authorization and Processing to trigger capture as shipping began. Completed meant the goods had already shipped. Waiting until then risked discovering a failed capture after the parcel had left the warehouse.

The difficulty with On hold was what it communicated. Customers could receive emails suggesting a payment problem even though the reservation had succeeded. The plugin let merchants choose the reservation status and changed the default to Processing in December 2023, in line with other gateways and merchant workflows. See the [original gateway comments](../gateways/WC_Gateway_Vipps.class.php#L523).

| [Reservation setting](../gateways/WC_Gateway_Vipps.class.php#L1380) | Status after authorization | Later statuses that trigger capture with the standard hooks |
| --- | --- | --- |
| Processing (current default) | Processing | Completed |
| On hold (original default) | On hold | Processing or Completed |

The [gateway registers capture hooks](../gateways/WC_Gateway_Vipps.class.php#L235) after removing the configured reservation status from the list supplied by `woo_vipps_captured_statuses`. This is why the same Processing status can mean different things in two stores. Check the payment balances before concluding that money has moved.

For immediately deliverable goods, Woo can report that the order needs no processing. The gateway checks [needs_processing()](../gateways/WC_Gateway_Vipps.class.php#L863) and attempts capture before Woo completes payment. This covers orders consisting entirely of virtual, downloadable products. It is a separate path from a payment Vipps has already captured as `SALE`.

## Why merchants can capture manually

Shipment is the usual trigger, but Woo cannot infer every merchant's agreement with a customer. For example, a merchant making a bespoke kitchen may have agreed on an advance payment. The merchant decides when to use the [Capture button](../Vipps.class.php#L2306). Its default status options are Processing and On hold, subject to `woo_vipps_show_capture_button` and the remaining balance.

The [button handler](../Vipps.class.php#L2278) requests **the entire outstanding eligible amount** through the same gateway method as a status change. It does not select a deposit amount or mark items as shipped. Completing the order still requests capture of any outstanding eligible balance.

## Regression checks

Run these from the plugin root. The tests use local fixtures.

- `php tests/payment-accounting.php` checks the arithmetic independently of Woo.
- `php tests/payment-operations.php` checks provider balances, capture, release and retries.
- `php tests/payment-refunds.php` checks refund decisions and the interaction between Woo status handlers.
- `php tests/payment-initiation.php` checks payment restarts and recovery.

In Woo, complete an order with a surplus reservation. Verify one capture and one release. Reopen it for editing, change the total, then complete it again. Verify there is no further capture. Move it to Pending or Failed and check that Vipps cannot start another payment. Compare with a genuine failed attempt that can be retried.

See [refund checks](refunds.md#woo-integration-checks) for failure cases and the [operations follow-up](../../refactor/refactor-jobs/payment-operations.md) for the proposed partial capture API and fulfilment examples.
