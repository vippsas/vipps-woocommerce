# Payment API client

[VippsApi](VippsApi.class.php) builds provider requests and interprets HTTP responses. The [wallet](../gateways/WC_Gateway_Vipps.class.php#L209) and [card](../gateways/WC_Gateway_VippsCard.class.php#L70) gateways each construct a client with themselves as its configuration source. Callers use `$gateway->api`. [Vipps](../Vipps.class.php#L37) loads the [exception classes](VippsAPIException.class.php) even before WooCommerce loads either gateway. The client also requires them directly.

## Where to start

| Symptom or change | Client and caller |
| --- | --- |
| Wrong reference, amount, payment method, customer scope or redirect | [epayment_initiate_payment()](VippsApi.class.php#L527) builds wallet, card and Express requests. The [lifecycle module](../lifecycle/README.md) decides whether to reuse an attempt or start another. |
| Payment status or history | [epayment_get_payment() and epayment_get_payment_log()](VippsApi.class.php#L1248) read payment details and events. Follow the [gateway](../gateways/WC_Gateway_Vipps.class.php#L2119) for order updates and compatibility with older status formats. |
| Cancel, capture or refund | [ePayment operations](VippsApi.class.php#L1153) use the stored reference and caller-supplied request IDs. Check the [gateway operations job](../../refactor/refactor-jobs/payment-operations.md) before changing amounts or retry behavior. |
| Hosted session | [initiate_checkout()](VippsApi.class.php#L813) and [modify, expire and read](VippsApi.class.php#L1045) serve [hosted Vipps Checkout](../vipps_checkout/README.md). |
| Webhook registration | [List, register and delete](VippsApi.class.php#L133) accept an MSN. The [gateway](../gateways/WC_Gateway_Vipps.class.php#L2719) manages local registrations. [Vipps](../Vipps.class.php#L2377) verifies incoming events. |
| Receipt or image | [Image upload](VippsApi.class.php#L233), [receipt data](VippsApi.class.php#L297) and [receipt submission](VippsApi.class.php#L436) also affect order metadata. Check the [gateway caller](../gateways/WC_Gateway_Vipps.class.php#L2436). |
| Merchant QR redirects | [Redirect operations and image download](VippsApi.class.php#L1329) serve the [QR admin module](../admin/qr-codes/README.md). Payment initiation has a separate QR flow. |

## Merchant selection and authentication

The [gateway](../gateways/WC_Gateway_Vipps.class.php#L379) resolves the current merchant serial number (MSN), credentials and test/live endpoint. [get_headers()](VippsApi.class.php#L115) obtains the token and subscription key for the selected MSN. [get_access_token()](VippsApi.class.php#L200) caches tokens under `_vipps_app_token_<sanitized MSN>` for half the returned lifetime. The plugin version in request headers is Payment's `WOO_VIPPS_VERSION`.

Test mode, including `VIPPS_TEST_MODE`, requires a separate test MSN, client ID, secret and subscription key. If that account is unavailable, the gateway returns an empty current MSN so the settings page can still load. The API client raises `VippsAPIConfigurationException` before looking up a token or starting payment. An existing order with a recorded live MSN can still be queried, captured or refunded using its live credentials.

[`get_payment_msn()`](VippsApi.class.php#L78) uses the order's recorded MSN for status, financial operations, event history, receipts and hosted sessions. Unavailable credentials raise `VippsAPIConfigurationException`. Older orders fall back to the current merchant without backfilling. A lookup by reference alone can supply an explicit MSN, as the verified webhook does.

[`get_start_msn()`](VippsApi.class.php#L86) selects the merchant for a new attempt and rejects a change between live and test. A same-environment retry can use a different merchant. See the [operation inventory](../../refactor/refactor-notes.md#epayment-msn-selection).

## Order writes and retries

[Request construction](VippsApi.class.php#L585) applies `woo_vipps_orderid` before adding the retry suffix to both the reference and idempotency key. Both ePayment and hosted Checkout save `_vipps_msn`, `_vipps_orderid` and the Woo transaction ID **before sending the request**. A saved reference alone cannot establish whether the provider accepted the attempt. Preserve that ordering, the [final payload filter](VippsApi.class.php#L800) and the legacy `url` response field when changing initiation. See the [initiation baseline](../../refactor/refactor-jobs/payment-initiation-baseline.md).

## Transport and errors

[http_call()](VippsApi.class.php#L1399) uses WordPress HTTP, accepts absolute URLs and wraps non-JSON content such as SVG in `message`.

- If WordPress returns `WP_Error`, the client throws `TemporaryVippsAPIException` with the MSN and the WordPress message. There is no HTTP status, so `responsecode` stays null. For repeated timeouts, check whether the merchant’s firewall allows outbound requests to the selected API endpoint.
- [handle_http_response()](VippsApi.class.php#L1468) treats a missing response code and HTTP 502 as temporary. An actual HTTP 500 remains a general `VippsAPIException`. HTTP 409 maps to `VippsAPIDuplicateOrderId`.
- Token retrieval propagates temporary failures. The admin connection check reports the diagnostic and still marks the check unsuccessful. Other token exceptions are wrapped in `VippsAPIConfigurationException`.

A timeout does not tell us whether Vipps processed a request. The client does not automatically resend it. Check the existing payment before starting another attempt.

Inspect the operation wrapper before relying on a thrown exception. For example, `get_webhooks()` catches errors while `get_webhooks_raw()` propagates them.

## Checks

Run `php tests/payment-keyset.php` and `php tests/payment-keyset.php --forced-test` to check both ways of enabling test mode. Run the PHP scripts in [tests](../../tests) separately. They exercise payment workflows with test doubles. For client changes, also inspect the outgoing URL, merchant headers, body, idempotency key and exception type with controlled HTTP responses. See the [API job](../../refactor/refactor-jobs/api.md) for sandbox and live checks.
