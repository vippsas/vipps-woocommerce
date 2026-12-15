# Record the merchant account used for a one-time payment

## Implemented on the refactor branch

Each new ePayment or hosted Checkout attempt saves `_vipps_msn` with `_vipps_orderid` before the outbound request. Only the current pair is stored. Credentials and the environment come from the keyset. See [merchant selection](../../payment/api/README.md#merchant-selection-and-authentication) and [operations by MSN](../refactor-notes.md#epayment-msn-selection).

- Check the existing attempt using its recorded merchant. An authorized payment can return to the shop after a mode switch.
- Refuse to resume an open payment or start a retry across environments. Within one environment reuse the original open session or save the newly selected MSN with a new retry reference.
- If a recorded merchant is unavailable, report the configuration error. Older orders without an MSN retain the historical fallback without backfilling. Their original environment cannot be inferred.
- Check the MSN and reference before handling a callback. New scheduled jobs carry both values. The optional fifth argument allows older jobs to run with their original reference and payload checks.

## Keyset preparation

The [payment keyset](../../payment/gateways/README.md#merchant-selection-and-webhooks) now includes both configured merchants independently of test mode. [Automated checks](../../tests/payment-keyset.php) cover cached credentials, environment selection and webhook maintenance per merchant. Verify with real test and live credentials before relying on cross-environment operations.

The [initiation tests](../../tests/payment-initiation.php) cover both environment switches, same-environment merchant changes, interrupted starts, missing credentials, hosted sessions and existing-payment requests. The [callback tests](../../tests/payment-callback-attempt.php) cover stale jobs and merchant mismatches. The broader merchant settings design remains a [separate job](api.md#merchant-configuration-follow-up).

## Orders overview after 7.0.0

Keep the [test order badge](../../payment/gateways/README.md#merchant-selection-and-webhooks) on individual order details only for 7.0.0. Add it to the HPOS and legacy orders lists well after release, once merchants have had time to upgrade and most orders in everyday use have a recorded MSN. Older test orders can remain unmarked, so the absence of a badge cannot establish that a payment was live.

Reuse the details screen's MSN check. Verify both lists after switching modes and with an older order or a merchant that is no longer configured.

## Verify in WooCommerce

- Create a payment, switch the merchant or test/live setting, and check the MSN and endpoint used for each existing-payment operation. Cover both switch directions and a missing keyset.
- Reuse an open attempt, then exercise a new retry with a different reference. Include a delayed event for the earlier reference and an interrupted initiation where the provider outcome is uncertain.
- Exercise the agreed fallback on an order created before the fix. Verify upgrade and rollback with pending work on both HPOS and legacy order storage.
