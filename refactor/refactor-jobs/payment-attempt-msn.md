# Record the merchant account used for a one-time payment

## Problem

The gateway selects a merchant serial number (MSN) when it creates an ePayment. It saves the provider reference on the WooCommerce order but omits the originating MSN. Most subsequent operations use the currently configured merchant. After a merchant or test/live switch, even the lookup that decides whether an attempt can be reused may query a different account. [Initiation writes](../../payment/api/VippsApi.class.php#L563) · [Current callers by operation](../refactor-notes.md#epayment-msn-selection)

## Scope

Treat this as a payment correctness fix with its own release and verification. Record the MSN actually used for each new payment attempt alongside its provider reference. Use that association for reuse checks, status, capture, cancellation, refund, and event-log reads. Account for delayed callbacks and queued work that refer to an earlier attempt on the same WooCommerce order. The verified webhook already supplies an MSN on one lookup path.

Resolve the credentials and API environment for the recorded MSN. The current keyset includes the test merchant only when test mode is enabled. Define how to report unavailable credentials and how to handle older payments whose merchant cannot be established. A current setting alone is insufficient evidence for backfilling an older order. The broader merchant settings design has its own [follow-up](api.md#merchant-configuration-follow-up). [Keyset construction](../../payment/gateways/WC_Gateway_Vipps.class.php#L462)

## Verify

- Create a payment, switch the merchant or test/live setting, and check the MSN and endpoint used for each existing-payment operation. Cover both switch directions and a missing keyset.
- Reuse an open attempt, then exercise a new retry with a different reference. Include a delayed event for the earlier reference and an interrupted initiation where the provider outcome is uncertain.
- Exercise the agreed fallback on an order created before the fix. Verify upgrade and rollback with pending work on both HPOS and legacy order storage.
