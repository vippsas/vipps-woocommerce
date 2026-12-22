# Payment API client

[VippsApi](VippsApi.class.php) builds provider requests and interprets HTTP responses. The [wallet](../gateways/WC_Gateway_Vipps.class.php#L209) and [card](../gateways/WC_Gateway_VippsCard.class.php#L70) gateways each construct a client with themselves as its configuration source. Callers use `$gateway->api`. [Vipps](../Vipps.class.php#L37) loads the [exception classes](VippsAPIException.class.php) even before WooCommerce loads either gateway. The client also requires them directly.

## Where to start

| Symptom or change | Client and caller |
| --- | --- |
| Wrong reference, amount, payment method, customer scope or redirect | [epayment_initiate_payment()](VippsApi.class.php#L540) builds wallet, card and Express requests. The [lifecycle module](../lifecycle/README.md) decides whether to reuse an attempt or start another. |
| Payment status or history | [epayment_get_payment() and epayment_get_payment_log()](VippsApi.class.php#L1204) read payment details and events. Follow the [gateway](../gateways/WC_Gateway_Vipps.class.php#L2119) for order updates and compatibility with older status formats. |
| Cancel, capture or refund | [ePayment operations](VippsApi.class.php#L1109) use the stored reference and caller-supplied request IDs. Check the [gateway operations job](../../refactor/refactor-jobs/payment-operations.md) before changing amounts or retry behavior. |
| Hosted session | [initiate_checkout()](VippsApi.class.php#L769) and [modify, expire and read](VippsApi.class.php#L1001) serve [hosted Vipps Checkout](../vipps_checkout/README.md). |
| Webhook registration | [List, register and delete](VippsApi.class.php#L143) accept an MSN. The [gateway](../gateways/WC_Gateway_Vipps.class.php#L2719) manages local registrations. [Vipps](../Vipps.class.php#L2377) verifies incoming events. |
| Receipt or image | [Image upload](VippsApi.class.php#L240), [receipt data](VippsApi.class.php#L304) and [receipt submission](VippsApi.class.php#L443) also affect order metadata. Check the [gateway caller](../gateways/WC_Gateway_Vipps.class.php#L2519). |
| Merchant QR redirects | [Redirect operations and image download](VippsApi.class.php#L1285) serve the [QR admin module](../admin/qr-codes/README.md). Payment initiation has a separate QR flow. |

## Merchant selection and authentication

The [gateway](../gateways/WC_Gateway_Vipps.class.php#L379) resolves the current merchant serial number (MSN), credentials and test/live endpoint. [get_headers()](VippsApi.class.php#L115) obtains the token and subscription key for the selected MSN. [get_access_token()](VippsApi.class.php#L200) caches tokens under `_vipps_app_token_<sanitized MSN>` for half the returned lifetime. The plugin version in request headers is Payment's `WOO_VIPPS_VERSION`.

Test mode, including `VIPPS_TEST_MODE`, requires a separate test MSN, client ID, secret and subscription key. If that account is unavailable, the gateway returns an empty current MSN so the settings page can still load. The API client raises `VippsAPIConfigurationException` before looking up a token or starting payment. An existing order with a recorded live MSN can still be queried, captured or refunded using its live credentials.

[`get_payment_msn()`](VippsApi.class.php#L78) uses the order's recorded MSN for status, financial operations, event history, receipts and hosted sessions. Unavailable credentials raise `VippsAPIConfigurationException`. Older orders fall back to the current merchant without backfilling. A lookup by reference alone can supply an explicit MSN, as the verified webhook does.

[`get_start_msn()`](VippsApi.class.php#L86) selects the merchant for a new attempt and rejects a change between live and test. A same-environment retry can use a different merchant. See the [operation inventory](../../refactor/refactor-notes.md#epayment-msn-selection).

## Order writes and retries

Start through `WC_Gateway_Vipps::process_payment()`. The [lifecycle](../lifecycle/README.md#one-order-several-attempts) decides whether to reuse, recover or replace a payment. It saves the reference, transaction ID, MSN and new attempt’s token hashes before calling the client. A saved reference alone cannot establish whether Vipps accepted the request.

The PHP signature changed in 7.0. `epayment_initiate_payment($order, array $attempt)` replaces the old positional arguments. The lifecycle supplies these fields:

| Field | Purpose |
| --- | --- |
| `msn`, `reference`, `idempotency_key` | Identify the merchant, payment and creation request. Send these values unchanged. |
| `return_url`, `callback_token` | Send the browser back to the store and authenticate dynamic shipping requests. Keep both out of logs. |
| `phone`, `static_shipping` | Supply optional customer input and any fixed Express rates removed from the order during preparation. |
| `include_receipt` | Include order lines when the merchant permits receipts and the order has all its shipping information. |

The client assembles the payload from the attempt and Woo order, applies the [final payload filter](VippsApi.class.php#L733), sends the request and exposes `redirectUrl` under the legacy `url` key too. Hosted Checkout still prepares its own session reference in `initiate_checkout()`. See the [API follow-ups](../../refactor/refactor-jobs/api.md) and [initiation tests](../../tests/payment-initiation.php).

### Which amount does the refund endpoint receive?

`epayment_refund_payment($order, $requestid, $amount)` sends a positive integer in minor units unchanged. The optional legacy fourth argument must be truthy if supplied. Passing `false` used to request conversion from major units and now raises `InvalidArgumentException` before any HTTP request. Use the [gateway refund helper](../operations/refunds.md#starting-with-a-refund) for major units or the legacy order-total default.

### When does the app get the receipt?

[Vipps order details are immutable](https://developer.vippsmobilepay.com/docs/APIs/order-management-api/order-management-api-guide/). Wallet, card and Express payments without outstanding shipping choices can include the receipt at initiation. For Express with shipping, even a fixed list of rates leaves the choice to the customer. Wait until the partial order has been populated. The existing `payment_complete_at_shutdown()` request then sends the receipt through Order Management with the selected shipping line and VAT.

The gateway checks **Send receipt to app** and `woo_vipps_send_receipt` before including a receipt and again at payment completion. A filter may therefore run twice. The unrestricted final payload filter can still change the request. On successful creation, the client reports whether the final payload included a receipt as `receipt_sent`. The lifecycle saves `_vipps_receipt_sent` with the payment URL and clears it for a new reference. The later `add_receipt()` skips a marked payment and otherwise sets the marker after successful submission. Delivery remains best effort. A timeout can leave delivery uncertain.

The plugin only applies `woo_vipps_payment_expires_at` when including an initial receipt. [Long-lived requests](https://developer.vippsmobilepay.com/docs/APIs/epayment-api/api-guide/features/long-living-payments/) extend the customer's approval window. Capture deadlines are separate. Hosted Checkout retains its own order summary and receipt handling.

ePayment and Order Management use `bottomLine.paymentSources.giftCard` and `bottomLine.posId`. The existing filters keep their inputs. `woo_vipps_order_giftcard_amount` supplies major units, which the builder converts to minor units. `woo_vipps_order_terminalid` supplies the POS identifier. Hosted Checkout still receives `giftCardAmount` and `terminalId` under `orderBottomLine` when creating or updating a session.

### Payment succeeded but the app shows no order details

For receipts sent at initiation, [ePayment checks the order lines](https://developer.vippsmobilepay.com/docs/APIs/epayment-api/api-guide/features/pre-built-order-management-api-integration/#order-details-not-shown-when-accepting-the-payment). A payment can succeed even if Vipps omits the receipt. `_vipps_receipt_sent` records submission, not confirmation of display.

Compare the sum of the submitted `orderLines[].totalAmount` values with `amount.value`, then check each line’s net amount, VAT and tax rate. Use the actual request amounts. In the [shipping VAT example](../operations/README.md#example-2-rounding-the-reservation), Woo displayed 11.88 NOK in shipping VAT but stored 11.87 NOK. That can make the displayed lines add up to 60.38 NOK on a 60.37 NOK order. The display discrepancy alone does not establish what Vipps received.


### Payment metadata

`woo_vipps_payment_metadata` runs once per ePayment creation request. It receives an empty array and the Woo order ID. Return custom fields in priority order. The plugin adds the original Woo ID as `orderid` after the filter, even when the payment reference has a retry suffix. That leaves four of the five fields for extensions. The client keeps the first four valid custom entries and enforces the existing key and value limits of 100 and 500 bytes. The final `woo_vipps_epayment_initiate_payment_data` filter can still override the entire request. Use the dedicated metadata filter to add fields without accidentally dropping `orderid`.

## Transport and errors

[http_call()](VippsApi.class.php#L1349) uses WordPress HTTP, accepts absolute URLs and wraps non-JSON content such as SVG in `message`.

- If WordPress returns `WP_Error`, the client throws `TemporaryVippsAPIException` with the MSN and the WordPress message. There is no HTTP status, so `responsecode` stays null. For repeated timeouts, check whether the merchant’s firewall allows outbound requests to the selected API endpoint.
- [handle_http_response()](VippsApi.class.php#L1418) treats a missing response code and HTTP 502 as temporary. An actual HTTP 500 remains a general `VippsAPIException`. HTTP 409 maps to `VippsAPIDuplicateOrderId`.
- Token retrieval propagates temporary failures. The admin connection check reports the diagnostic and still marks the check unsuccessful. Other token exceptions are wrapped in `VippsAPIConfigurationException`.

A timeout does not tell us whether Vipps processed a request. The client does not automatically resend it. Check the existing payment before starting another attempt.

Inspect the operation wrapper before relying on a thrown exception. For example, `get_webhooks()` catches errors while `get_webhooks_raw()` propagates them.

## Checks

Run `php tests/payment-keyset.php` and `php tests/payment-keyset.php --forced-test` to check both ways of enabling test mode. Run the PHP scripts in [tests](../../tests) separately. They exercise payment workflows with test doubles. For client changes, also inspect the outgoing URL, merchant headers, body, idempotency key and exception type with controlled HTTP responses. See the [API job](../../refactor/refactor-jobs/api.md) for sandbox and live checks.
