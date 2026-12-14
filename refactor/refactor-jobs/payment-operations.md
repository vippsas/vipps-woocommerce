# Extract capture, refund, and cancellation

## Before

`WC_Gateway_Vipps` registers order-status hooks and implements capture, refund, cancellation, and release of remaining authorization. Some paths are entered through order-screen actions. The current refund guard blocks manual WooCommerce refunds before capture. The ePayment transport lives in `VippsApi`. [Gateway refund guard](../../payment/gateways/WC_Gateway_Vipps.class.php#L987) · [Capture](../../payment/gateways/WC_Gateway_Vipps.class.php#L1905) · [ePayment calls](../../payment/api/VippsApi.class.php#L1116)

## After

`payment/operations/` owns when and how much to capture, refund, cancel, or release. It records and reconciles results against the order and calls the API module for provider requests. WooCommerce gateway methods and admin actions delegate to it through their existing interfaces.

Preserve hook order, amount calculations, idempotency, and the manual-refund rule during the move. This gives the separate fulfilments branch one place to integrate order-line partial capture when it is ready for review.

## Verify

Exercise capture by status transition and by admin action, full and partial refunds, unpaid cancellation, and release of the remaining authorization. Check representative orders created before the change and verify the merchant account used after a test/live switch. For both capture and refund, retry after provider success and an interrupted local save. Compare the request ID, provider totals, and locally recorded balances before and after replay. Record current behavior before extraction. Line-level fulfilments remain a separate job.
