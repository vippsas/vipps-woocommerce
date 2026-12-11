# Extract the one-time payment lifecycle

Start with the [payment initiation and retry baseline](payment-initiation-baseline.md). It records the observed CLI behavior and the remaining sandbox concurrency checks.

## Before

The gateway starts and reuses attempts and handles return polling and the delayed callback worker. `Vipps` receives webhooks, handles the return page and waiting checks, and runs the periodic fallback. These entry points use different status and payload handling in places. [Initiation](../payment/WC_Gateway_Vipps.class.php#L1877) · [Return polling](../payment/WC_Gateway_Vipps.class.php#L2476) · [Callback intake](../payment/Vipps.class.php#L2598) · [Periodic recovery](../payment/Vipps.class.php#L3808)

## After

`payment/lifecycle/` owns attempt initiation and retry, the order lock around starts, payment status reconciliation, and when the result is applied in WooCommerce. The module exposes entry points for return, callback processing, and periodic recovery. The façade and gateways preserve established public calls, and each request or job keeps its hook and route contracts.

Characterize each path before consolidating it. Preserve callback recording, the queue delay, the waiting page, and the periodic fallback during the extraction. Express owns the shipping work required before payment completion. Ordinary orders can often advance on a verified authorization callback without Express data. Consider whether successful Express finalization can rely on a poll as a [follow-on investigation](express-finalization.md).

## Why callbacks are delayed

The return-page poll is the usual completion path. The queued callback covers shoppers who never return. Vipps callbacks have sometimes arrived around the same time as the shopper's return. When both paths finalized the order immediately, Express could add shipping twice and a standard order could send its confirmation email twice. Locking between those paths could make the returning shopper wait. The confirmation page, signal files, and periodic status checks remain available. The callback now queues status processing about a minute after receipt to give the return poll a head start. The short initiation lock addresses a separate problem, overlapping calls to `process_payment()`.

A callback belongs to its Vipps payment attempt. Receipt checks the callback reference against the order's current reference. The delayed job is queued by WooCommerce order ID and reads the order's saved callback payload. Verify whether a callback for attempt A can still affect a pending attempt B after a retry. Include a case where B has already stored its own callback, so handling or discarding A's queued work does not discard B's data. This is a code-review finding pending a regression check. [Callback receipt and enqueue](../payment/WC_Gateway_Vipps.class.php#L3519) · [Delayed worker](../payment/WC_Gateway_Vipps.class.php#L3601)

## Verify

Cover concurrent starts on one order, reuse and retry, pending on return, callback-only completion, no callback, and a later or duplicate event. Include a start that outlasts the ten-second lock lease. Queue a callback for attempt A, start attempt B on the same order, then run the queued job. Record which reference and callback data it uses and whether it changes B’s status, shipping, or confirmation. Verify historic filter shapes and scheduling arguments. Ensure the lifecycle can hand authorization to WooCommerce and the [financial operations module](payment-operations.md) in the same order as today.
