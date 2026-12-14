# Payment API client

[VippsApi](VippsApi.class.php) builds provider requests and interprets HTTP responses. The [wallet](../gateways/WC_Gateway_Vipps.class.php#L209) and [card](../gateways/WC_Gateway_VippsCard.class.php#L70) gateways each construct a client with themselves as its configuration source. Callers use `$gateway->api`. [Vipps](../Vipps.class.php#L37) loads the [exception classes](VippsAPIException.class.php) even before WooCommerce loads either gateway. The client also requires them directly.

## Where to start

| Symptom or change | Client and caller |
| --- | --- |
| Wrong reference, amount, payment method, customer scope or redirect | [epayment_initiate_payment()](VippsApi.class.php#L492) builds wallet, card and Express requests. The [lifecycle module](../lifecycle/README.md) decides whether to reuse an attempt or start another. |
| Payment status or history | [epayment_get_payment() and epayment_get_payment_log()](VippsApi.class.php#L1213) read payment details and events. Follow the [gateway](../gateways/WC_Gateway_Vipps.class.php#L2208) for order updates and compatibility with older status formats. |
| Cancel, capture or refund | [ePayment operations](VippsApi.class.php#L1116) use the stored reference and caller-supplied request IDs. Check the [gateway operations job](../../refactor/refactor-jobs/payment-operations.md) before changing amounts or retry behavior. |
| Hosted session | [initiate_checkout()](VippsApi.class.php#L777) and [modify, expire and read](VippsApi.class.php#L1008) serve [hosted Vipps Checkout](../vipps_checkout/README.md). |
| Webhook registration | [List, register and delete](VippsApi.class.php#L97) accept an MSN. The [gateway](../gateways/WC_Gateway_Vipps.class.php#L3481) manages local registrations. [Vipps](../Vipps.class.php#L2588) verifies incoming events. |
| Receipt or image | [Image upload](VippsApi.class.php#L197), [receipt data](VippsApi.class.php#L258) and [receipt submission](VippsApi.class.php#L397) also affect order metadata. Check the [gateway caller](../gateways/WC_Gateway_Vipps.class.php#L3128). |
| Merchant QR redirects | [Redirect operations and image download](VippsApi.class.php#L1293) serve the [QR admin module](../admin/qr-codes/README.md). Payment initiation has a separate QR flow. |

## Merchant selection and authentication

The [gateway](../gateways/WC_Gateway_Vipps.class.php#L413) resolves the current merchant serial number (MSN), credentials and test/live endpoint. [get_headers()](VippsApi.class.php#L72) obtains the token and subscription key for the selected MSN. [get_access_token()](VippsApi.class.php#L157) caches tokens under `_vipps_app_token_<sanitized MSN>` for half the returned lifetime. The plugin version in request headers is Payment's `WOO_VIPPS_VERSION`.

The originating MSN is **not recorded per attempt**. Payment lookup accepts an explicit MSN, including the verified webhook fallback. Cancellation, capture, refund and event history use the current merchant. See the [operation inventory](../../refactor/refactor-notes.md#epayment-msn-selection) and [separate MSN job](../../refactor/refactor-jobs/payment-attempt-msn.md).

## Order writes and retries

[Request construction](VippsApi.class.php#L550) applies `woo_vipps_orderid` before adding the retry suffix to both the reference and idempotency key. It saves the reference as `_vipps_orderid` and the Woo transaction ID **before sending the request**. A saved reference alone cannot establish whether the provider accepted the attempt. Preserve that ordering, the [final payload filter](VippsApi.class.php#L764) and the legacy `url` response field when changing initiation. See the [initiation baseline](../../refactor/refactor-jobs/payment-initiation-baseline.md).

## Transport and errors

[http_call()](VippsApi.class.php#L1357) uses WordPress HTTP, accepts absolute URLs and wraps non-JSON content such as SVG in `message`. [handle_http_response()](VippsApi.class.php#L1428) maps 409 to `VippsAPIDuplicateOrderId` and 502 to `TemporaryVippsAPIException`. A missing response code also takes the temporary path. A WordPress `WP_Error` is first mapped to 500, which takes the general `VippsAPIException` path. Inspect the operation wrapper before relying on a thrown exception. For example, `get_webhooks()` catches errors while `get_webhooks_raw()` propagates them.

## Checks

Run the PHP scripts in [tests](../../tests) separately. They exercise payment workflows with test doubles. For client changes, also inspect the outgoing URL, merchant headers, body, idempotency key and exception type with controlled HTTP responses. See the [API job](../../refactor/refactor-jobs/api.md) for sandbox and live checks.
