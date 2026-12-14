# Extract Express checkout

## Current extraction

[Session management](../../payment/express/README.md) moved first. The public gateway and `Vipps` methods delegate to `VippsExpress`. The special Woo session handler loads only during restoration.

1. [Partial-order creation](../../payment/express/README.md#creating-a-partial-order) now lives in `VippsExpress`. The [regression test](../../tests/express-partial-order.php) passed before and after extraction for Express and hosted Checkout. Iver confirmed both callback and poll completion after the preceding session move.
2. [Rate storage and selection](../../payment/express/README.md#quoted-rates-and-pickup-selection) now live in `VippsExpressShipping`, including pickup options and legacy decoding. Hosted Checkout uses the same accessors for recalculation and rollback. [Calculation and Express formatting](../../payment/express/README.md#calculating-shipping-offers) have moved too, including static offers and temporary cart recovery. The [quote test](../../tests/express-quotes.php) passed before and after this step. Test these changes together in WooCommerce before moving shipping line application and the missing-rate fallback.
3. Let `VippsExpress` coordinate customer details, rate application and customer assignment behind `set_order_shipping_details()`. Preserve the caller's order lock, reentrancy guard, save points, hooks and completion markers.
4. Move [initiation](../../payment/Vipps.class.php#L3335), eligibility, confirmation and frontend assets in subsequent steps. Review shareable links and Buy Now separately.

## After

`payment/express/` owns eligibility and confirmation, anonymous partial-order creation, shipping quotes and rate selection, and finalization of customer and shipping details. Keep the callback session handler with the restoration code that rebuilds the WooCommerce customer and cart. Keep the [shipping session contract](../../payment/lifecycle/README.md#shipping-session-and-browser-return) intact. Express and hosted Checkout save the cookie for shipping callbacks and REST finalization. Browser return access works independently.

Express calls the one-time payment entry point to initiate payment. Hosted Checkout can depend on the Express session and shipping helpers during the transition. Express can run with hosted Checkout absent. Keep established methods and routes callable from their current entry points while moving the behavior.

Preserve the dedicated synchronous REST request for background shipping finalization and the single reliable recovery of the order's saved session. The [finalization and reconciliation job](express-finalization.md) is a follow-on after this extraction.

## Discuss later

The builder calls `woo_vipps_create_express_checkout_cart_contents`, but the returned array is never passed to WooCommerce. The line builders receive the current cart. Check the original intent and whether extensions depend on side effects before changing that behavior. The extraction keeps the filter and its timing.

## Verify

Cover a guest and a signed-in shopper, shippable and non-shippable products, applying a saved rate with its tax and pickup details, and completion after customer return and in the background. Check shipping totals against the authorization, customer details before confirmation, and the absence of duplicate shipping lines if more than one reconciliation path runs.

## Shipping questions for later

- Review the response filtering in `VippsExpressShipping::format_and_store_rates()`. With multiple serialization failures it appends survivors from the original list for each failed key, which can duplicate offers or reintroduce rejected ones. Express checks only the first option of each group. The error log also uses the last label from the calculation loop. Cover both response formats before changing this.
- Check whether Express should display Woo rate descriptions. `express_format_shipping_methods()` writes the description to `$entry['meta']` but appends `$option`. Check pickup descriptions and merchant filters before changing the response.
- Review usage of `woo_vipps_shipping_methods` and `woo_vipps_express_checkout_shipping_rate` before considering deprecation. Preserve both during extraction.
- Keep the existing class allowlist. If a merchant encounters an unsupported carrier class, investigate with the shipping plugin author. Avoid inferring trusted classes from editable order data.
