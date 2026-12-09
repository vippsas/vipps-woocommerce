# Extract the one-time payment lifecycle

## Before

The gateway starts and reuses attempts and handles return polling and the delayed callback worker. `Vipps` receives webhooks, handles the return page and waiting checks, and runs the periodic fallback. These entry points use different status and payload handling in places. [Initiation](../payment/WC_Gateway_Vipps.class.php#L1877) · [Return polling](../payment/WC_Gateway_Vipps.class.php#L2476) · [Callback intake](../payment/Vipps.class.php#L2598) · [Periodic recovery](../payment/Vipps.class.php#L3808)

## After

`payment/lifecycle/` owns attempt initiation and retry, the order lock around starts, payment status reconciliation, and when the result is applied in WooCommerce. The module exposes entry points for return, callback processing, and periodic recovery. The façade and gateways preserve established public calls, and each request or job keeps its hook and route contracts.

Characterize each path before consolidating it. Preserve callback recording, the queue delay, the waiting page, and the periodic fallback during the extraction. Express owns the shipping work required before payment completion. Ordinary orders can often advance on a verified authorization callback without Express data. Consider whether successful Express finalization can rely on a poll as a [follow-on investigation](express-finalization.md).

## Verify

Cover concurrent starts on one order, reuse and retry, pending on return, callback-only completion, no callback, and a later or duplicate event. Verify historic filter shapes and scheduling arguments. Ensure the lifecycle can hand authorization to WooCommerce and the [financial operations module](payment-operations.md) in the same order as today.
