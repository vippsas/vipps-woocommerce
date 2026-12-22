# Payment initiation and retry baseline

Recorded 2026-12-11 against `d97b72a3`. The [CLI checks](../../tests/payment-initiation.php) exercise the production gateway and ePayment request builder with in-memory WooCommerce objects and simulated HTTP responses. They cover the Payment lifecycle up to its redirect.

## Why retry works this way

Vipps originally called the required payment identifier an order ID and now calls it a reference. One WooCommerce order could only use that identifier once. Adding an attempt suffix gave a retried payment its own reference while keeping the WooCommerce order ID and order key stable. Before choosing whether to reuse, replace, or recover an attempt, the gateway checks its current status with Vipps.

The short, portable database lock was added after two calls to `process_payment()` could overlap, such as on a double-click. Iver confirmed the database lock has already been tested. Keep its lease and wait unchanged during the extraction.

## Entry points and contracts

At initiation, `process_payment()` translates between a WooCommerce order and a Vipps payment attempt. It gives WooCommerce the redirect or error result it expects and carries out the attempt handling needed by Vipps. The Store API bridge maps that gateway result for Store API callers.

- [`WC_Gateway_Vipps::process_payment()`](../../payment/gateways/WC_Gateway_Vipps.class.php#L1747) is the WooCommerce gateway entry point for wallet and card. It is used by classic checkout and pay-for-order. The [Store API bridge](../../payment/checkout/VippsStoreApiPaymentBridge.class.php#L26) calls the same gateway entry point for wallet, including the Checkout Block and the wallet pay-for-order Store API flow. [Express](../../payment/express/VippsExpress.class.php#L1033) calls it after creating a partial order.
- `woo_vipps_before_process_payment` fires before locking. Initiation asks for a ten-second lease and waits up to five seconds. The lock covers the status lookup, attempt creation, and saved result. `woo_vipps_before_redirect_to_vipps` runs after a fresh or replacement attempt is saved. Reuse and paid-order recovery return earlier.
- [The lifecycle](../../payment/lifecycle/README.md#one-order-several-attempts) stores `_vipps_orderid` and the WooCommerce transaction ID before sending the request. A retry appends the retry index to both the provider reference and the request's idempotency key. The WooCommerce order key stays the same.
- A new reference is saved with its callback and limited-session hashes before the POST. Successful initiation stores the session URL, timestamp and `_vipps_status = CREATED`. Since 2026-12-14 only Express starts for partial orders that still need to be populated save the Woo session cookie here. Hosted Checkout saves it separately. A new attempt clears `_vipps_attempt_finalized` and any recovery session. Paid-order recovery keeps the original reference and limited session, and saves a separate `_vipps_recovery_session` hash.

## Observed results

Run `php tests/payment-initiation.php` from the repository root. It needs PHP and uses no network, WordPress install, or provider credentials.

| Case | Observed in the CLI checks |
| --- | --- |
| Fresh start | Wallet and card each make one POST with the intended payment type. The reference is stored before the call and the returned session URL is saved afterward. |
| Open session | The gateway prefers the matching ePayment poll URL, falls back to the saved URL and leaves attempt metadata intact. Hosted Checkout keeps its own redirect. |
| Replacement POST times out | After A expires, B has its own token hashes and no saved URL. A poll of B in CREATED returns B’s URL without another POST. |
| Known expired attempt | The gateway polls, increments the retry index, saves a new reference, and sends a new idempotency key. A failed WooCommerce order returns to pending. |
| Authorized or captured attempt | The gateway returns the merchant recovery URL and makes no new POST. The original return token stays valid. A failed WooCommerce order returns to pending. |
| Contended lock through the public lock hooks | A simulated second start returns an error notice without making a provider request or releasing the first lock. A later start polls and reuses the first attempt. |
| Temporary lookup failure or unfamiliar state | A simulated HTTP 502 or unrecognized state returns a checkout error. Pending and failed orders keep their status and attempt details. No retry filter or new POST runs. |

## Follow-ups after extraction

- **Temporary lookup failures.** Verify how classic checkout, pay-for-order, the Store API bridge and Express surface the error.
- **Initiation latency.** Measure fresh starts and retries separately. Break down time spent waiting for the lock, obtaining credentials, checking an existing payment, saving the session and order, and requesting a new payment. Also record how long the lock is held. Distinguish cached access-token reads from provider requests and compare retry cases that only need a lookup with those that start a new attempt. Use the timings to decide what work can safely be removed or deferred.
- **Unknown outcome after a create request.** The existing retry path checks the saved reference when an initiation timestamp exists. If a create request returns 409, the gateway reloads the order and reuses its saved URL when the initiation timestamp is less than ten seconds old. Otherwise it fires `woo_vipps_duplicate_order_id` and cancels the order. This fallback handles a second start after another request has saved a URL. The stale URL after a replacement timeout was reproduced and fixed. A first POST that times out still has no initiation timestamp. A failed replay of the same reference keeps the original hashes. A rebuilt create request generates a fresh return token, while an idempotent replay requires the same request data as well as the same key. [Existing retry check](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L299) · [409 fallback](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L141) · [ePayment errors](https://developer.vippsmobilepay.com/docs/APIs/epayment-api/api-guide/errors/)

## Sandbox concurrency procedure

Use an isolated WooCommerce test shop with a wallet sandbox merchant and an unpaid order. Use two independent HTTP workers for the same order. Add a temporary test-only delay at `woo_vipps_epayment_initiate_payment_data` for the first worker and this fixture order. Record each worker's start time, provider call type, reference and idempotency key, result, and the order's saved state. Keep return and session tokens out of the record.

1. Delay the first worker for about two seconds. Start the second while the first holds the lease. Check whether it waits, polls, and reuses the saved URL, and whether the provider sees a single POST.
2. Delay the first worker past the five-second wait but keep it within the ten-second lease. Start the second immediately. Check the timeout response and verify whether it makes any provider request.
3. Hold the first worker at the same point for more than ten seconds. Start the second after the lease expires and while the first is still running. Record whether both reach the provider and which reference and response end up on the order. The [database lock](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L1170) clears expired leases on entry and has no lease renewal. The CLI test does not exercise this timing or provider idempotency.

Use this procedure to reproduce lock timing cases when needed. Rerun the CLI checks after the initiation extraction. Trace shopper returns, callbacks and how Express populates partial orders separately.
