# Extract Express checkout

**Completed 15 December 2026.** The tested revision is `4edd0259`, tagged `refactor-express-tested-2026-12-15`. All 11 standalone PHP test suites passed. Iver confirmed that WooCommerce sent the cancellation email for a populated order, suppressed it for a partial order and passed the remaining functional checks.

## Extraction history

[Session management](../../payment/express/README.md) moved first. The public gateway and `Vipps` methods delegate to `VippsExpress`. The special Woo session handler loads only during restoration.

1. [Partial-order creation](../../payment/express/README.md#creating-a-partial-order) now lives in `VippsExpress`. The [regression test](../../tests/express-partial-order.php) passed before and after extraction for Express and hosted Checkout. Iver confirmed both callback and poll completion after the preceding session move.
2. [Rate storage and selection](../../payment/express/README.md#quoted-rates-and-pickup-selection) now live in `VippsExpressShipping`, including pickup options and legacy decoding. Hosted Checkout uses the same accessors for recalculation and rollback. [Calculation and Express formatting](../../payment/express/README.md#calculating-shipping-offers) have moved too, including static offers and temporary cart recovery. The [quote test](../../tests/express-quotes.php) passed before and after this step. Iver confirmed that WooCommerce testing passed for the combined quote and storage changes. [Shipping line application](../../payment/express/README.md#applying-the-shipping-line) and the missing-rate fallback have since moved. The [shipping test](../../tests/payment-shipping.php) covers both sides of this move. Iver confirmed the shipping totals and [one-øre release](payment-operations.md#shipping-rounding-regression).
3. [Populating a partial order](../../payment/express/README.md#populating-a-partial-order) now lives in `VippsExpress`. [Customer and shipping normalization](../../payment/express/README.md#normalizing-customer-and-shipping-details) also lives there. The gateway and `Vipps` retain their public entry points. Verify guest and signed-in purchases, account creation settings, pickup, VAT and one shipping line on return and delayed callback.
4. [Initiation](../../payment/express/README.md#starting-express-checkout) now lives in `VippsExpress` for cart and single-product REST requests. [The initiation test](../../tests/express-initiation.php) exercises the public callbacks. Verify a fresh guest session and a variation purchase with a pre-existing cart in WooCommerce.
5. [Eligibility and confirmation](../../payment/express/README.md#eligibility-and-confirmation), both shipping controllers, return helpers and [abandoned-order cleanup](../../payment/express/README.md#abandoned-partial-orders) now live in Express. The public methods and hook registrations remain in place. Cleanup now persists removal of the deletion marker when a billing email arrives.
6. Iver confirmed that the warnings were gone and Express worked before the frontend move. [VippsExpressFrontend](../../payment/express/README.md#storefront-buttons-and-landing-pages) now owns the storefront hooks, shortcodes, Buy Now and cart landing pages, and both Express scripts. General button rendering and product administration remain in `Vipps`. The [frontend checks](../../tests/express-frontend.php) cover the public methods and new hook owner. Iver confirmed the buttons and links worked in WooCommerce.
7. The final review moved product grid buttons, Buy Now product search and legacy product redirects into the frontend, and pickup display into shipping. [Cancellation emails](../../payment/express/README.md#abandoned-partial-orders) now respect WooCommerce settings once Express or hosted Checkout has populated the order.

## After

`payment/express/` owns eligibility and confirmation, anonymous partial-order creation, shipping quotes and rate selection, and populating partial orders with customer and shipping details. Keep the callback session handler with the restoration code that rebuilds the WooCommerce customer and cart. Keep the [shipping session contract](../../payment/lifecycle/README.md#shipping-session-and-browser-return) intact. Express and hosted Checkout save the cookie for shipping quotes. The REST endpoint also restores the session today. Applying the saved rate works independently of that restoration. See [original-cart handling](express-original-cart.md). Browser return access works independently.

Express calls the one-time payment entry point to initiate payment. Hosted Checkout can depend on the Express session and shipping helpers during the transition. Express can run with hosted Checkout absent. Keep established methods and routes callable from their current entry points while moving the behavior.

Preserve the dedicated synchronous REST request for populating partial orders without a shopper return and the single reliable recovery of the order's saved session. The [partial order population and payment reconciliation job](express-population.md) is a follow-on after this extraction.

## Discuss later

The current partial order reserves an order ID before the shopper supplies an address. If considering Woo checkout drafts instead, first compare stock reservation and release, order visibility, expiry, promotion and late callbacks. Keep the existing pending-order model during extraction.


The builder calls `woo_vipps_create_express_checkout_cart_contents`, but the returned array is never passed to WooCommerce. The line builders receive the current cart. Check the original intent and whether extensions depend on side effects before changing that behavior. The extraction keeps the filter and its timing.

## Verify

Cover a guest and a signed-in shopper, shippable and non-shippable products, applying a saved rate with its tax and pickup details, and completion after customer return and in the background. Check shipping totals against the authorization, customer details before confirmation, and the absence of duplicate shipping lines if more than one reconciliation path runs.

## Shipping questions for later

- Review usage of `woo_vipps_shipping_methods` and `woo_vipps_express_checkout_shipping_rate` before considering deprecation. Preserve both during extraction.
- Keep the existing class allowlist. If a merchant encounters an unsupported carrier class, investigate with the shipping plugin author. Avoid inferring trusted classes from editable order data.
