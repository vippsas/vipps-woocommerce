# Give the Vipps API client a clear boundary

## Before

`VippsApi` wraps WordPress HTTP transport, credentials and access tokens, and provider operations for ePayment, hosted Checkout, webhooks, receipts, QR codes, and user info. It asks the gateway for configuration. Some API methods also change WooCommerce order metadata while building a request. [API client](../../payment/api/VippsApi.class.php) · [Payment attempts](../../payment/lifecycle/README.md#one-order-several-attempts) · [Gateway keysets](../../payment/gateways/WC_Gateway_Vipps.class.php#L447)

## First extraction

The [API module](../../payment/api/README.md) contains the unchanged client and exception classes. The payment facade loads exceptions at startup. Both gateway classes load the client and supply their own gateway instance. The move preserves order writes, request filters and current merchant selection.

## Review on 2026-12-22

The lifecycle now owns ePayment attempt preparation, including the retry suffix, transaction ID and token timing. The [client](../../payment/api/README.md#order-writes-and-retries) receives an order and a prepared attempt. Check these remaining boundaries separately before moving more code.

- Hosted Checkout still constructs and saves a session reference and MSN. Its session can exist before a payment does. Consider the planned sunset before extracting this logic.
- [ePayment receipt timing](../../payment/api/README.md#when-does-the-app-get-the-receipt) now follows shipping selection and successful submission. Hosted Checkout still marks its order summary before the remote request. Keep that distinction in mind until retirement.
- `epayment_refund_payment()` substitutes the Woo order total for a falsey amount. With `$cents = true`, it treats that total as minor units while the gateway’s local accounting treats it as major units. The normal refund path skips zero. Review the public direct-call convention before moving amount selection to operations.

## Follow-up

`payment/api/` owns provider requests, authentication, transport, response parsing, and API error mapping. Preserve existing public API entry points and exception behavior as callers migrate. Give the client an explicit source for merchant configuration. Move order-level policy and mutations to the workflow that owns them in separate behavior-preserving changes.

Keep payment-specific adapters together until they present a clear reason to split. Inventory webhook administration, receipt and QR operations, and hosted Checkout callers before moving methods. Review historical filter payloads before simplifying provider normalization. Hosted Checkout retirement can reduce the formats that the internal payment flow needs to handle.

## Merchant configuration follow-up

Document how new requests choose an MSN and how operations on existing orders resolve the appropriate account. [Runtime payment settings](payment-settings.md) supplies configured accounts and their environments. The [payment attempt MSN job](payment-attempt-msn.md) fixes originating-account persistence and lookup independently of the API extraction. Agree separately on country-specific MSNs and any shared configuration model for payment, Recurring, or Login with Vipps. Keep the current option keys and the test/live distinction through the first extraction.

## Verify

Check request shapes, token lookup, environment selection, idempotency headers, and status and error mapping with representative responses. Smoke-test affected endpoints in the sandbox. Include a live check when a capability such as card initiation is unavailable there.
