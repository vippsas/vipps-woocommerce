# Express checkout

[VippsExpress](VippsExpress.class.php) creates partial orders and manages the WooCommerce session used for shipping. Hosted Vipps Checkout uses the same machinery. Express works when the hosted controller is absent.

## Creating a partial order

[Express](../Vipps.class.php#L3339) and [hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L511) call the [public gateway method](../gateways/WC_Gateway_Vipps.class.php#L3167). It passes the gateway object and the original `$ischeckout` argument to [VippsExpress::create_partial_order()](VippsExpress.class.php#L130). Hosted Checkout passes the string `'ischeckout'`, which reaches the `woo_vipps_express_checkout_created_via` filter unchanged.

The shopper can still be anonymous and the shipping destination unknown. Normal checkout would require those details too early. The builder uses WooCommerce's individual line-item methods to create a pending order from the current cart. It records the customer ID when available, discounts, tax, fees and coupons. Both flows set `_vipps_express_checkout` and record `_vipps_needs_shipping` separately. Hosted Checkout also sets `_vipps_api` to `epayment` and its caller marks the saved order with `_vipps_checkout`.

Preserve the checkout context and hook order. Pricing extensions run before the order is built. The builder calculates order totals, fires `woocommerce_checkout_create_order`, saves, then fires `woo_vipps_express_checkout_order_created` and `woocommerce_checkout_update_order_meta`. The attribution setting controls whether Woo's attribution filters remain in place for `woocommerce_checkout_order_created`. On a checkout exception after order construction, the builder releases held coupons, fires the exception hook and rethrows.

Express then handles static shipping and starts payment through the gateway. Hosted Checkout starts its own session. Neither path needs a completed shipping line at creation time.

## Why the order carries a session cookie

A shipping callback arrives without the shopper's browser cookies. WooCommerce and shipping extensions need the original cart, customer and selected rates to calculate shipping and VAT. The order holds the cookie needed to locate the Woo session. The cart itself stays in WooCommerce session storage.

| When | Where to look |
| --- | --- |
| Start Express | [Payment initiation](../lifecycle/VippsPaymentLifecycle.class.php#L73) checks `_vipps_express_checkout` and skips orders with `_vipps_shipping_set`. [Hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L529) saves its session separately. Both use the gateway's public `save_session_in_order()`. |
| Save the session | [VippsExpress::save_session_in_order()](VippsExpress.class.php#L9) writes `express_customer_id` to the Woo session, saves it and stores the cookie as JSON in `_vipps_sessiondata` when available. Include virtual purchases because finalization can still need the customer. |
| Quote shipping | The [shipping callback](../Vipps.class.php#L2875) restores the order's session before calculating rates. |
| Finish without a shopper return | The delayed callback worker and periodic failsafe use a synchronous [REST request](../gateways/WC_Gateway_Vipps.class.php#L2952). The endpoint takes the order lock and rechecks whether finalization is needed before restoring the session. The worker reloads the order afterwards. See [shipping recovery](../lifecycle/README.md#how-shipping-survives-an-interrupted-request). |
| Shopper returns | The poll uses the browser's current Woo session. The [limited return token](../lifecycle/README.md#shipping-session-and-browser-return) allows order access across browsers independently of the saved cookie. |

## Restoring the customer and cart

[Vipps::callback_restore_session()](../Vipps.class.php#L2785) delegates to [VippsExpress](VippsExpress.class.php#L54). It sets the order ID on the facade before WooCommerce initializes the session. [VippsCallbackSessionHandler](VippsCallbackSessionHandler.class.php#L34) reads that ID from global `$Vipps`. Load this subclass only when WooCommerce's session handler is available. The filter callable stays `Vipps::getCallbackSessionClass` so existing integrations can remove it.

The handler reads the saved cookie without logging in the shopper or sending a browser cookie. Express reconstructs the customer and sets base addresses pending the supplied address. It rebuilds cart items, including variations, through `woocommerce_get_cart_item_from_session`, restores coupons, fires `woocommerce_cart_loaded_from_session` and recalculates totals. Keep the chosen shipping methods across that recalculation because pickup methods may be unavailable in this request.

Plan for one reliable restoration per request. Keep the separate REST request for finalization. [callback_destroy_session()](VippsExpress.class.php#L38) removes the filter and reinitializes Woo's normal handler. It does not delete the saved cookie.

## Calculating shipping offers

The [HTTP callback](../Vipps.class.php#L2794) handles the request and session restoration. [Static shipping](VippsExpressShipping.class.php#L608) starts with the shop's base address. Hosted Checkout can also request new offers using the address already on the order. All three enter through [Vipps::vipps_shipping_details_callback_handler()](../Vipps.class.php#L2902).

1. [calculate_shipping_options()](VippsExpressShipping.class.php#L12) checks the destination, updates the order for a new address and sets the Woo customer location. It preserves the session's chosen methods across totals calculation. If the cart is empty, [maybe_reconstruct_cart()](VippsExpressShipping.class.php#L363) attempts to rebuild it from order lines.
2. The calculation uses the first package's rates and records the shipping tax rate for hosted dynamic pricing. Merchants using `woo_vipps_shipping_methods` without the newer callback setting take the [legacy path](VippsExpressShipping.class.php#L664) with tax in the ID. That path returns before the modern rate table is built.
3. [prepare_rates()](VippsExpressShipping.class.php#L198) applies sorting and default selection. Without a valid choice it prefers a non-pickup rate. After `woo_vipps_express_checkout_shipping_rates` the modern path empties any temporary cart.
4. [format_and_store_rates()](VippsExpressShipping.class.php#L248) takes the higher of two tax-inclusive rounding calculations and builds the original intermediate format for existing filters. [Express formatting](VippsExpressShipping.class.php#L415) uses order currency and [groups options](VippsExpressShipping.class.php#L492). The facade supplies [hosted formatting](../vipps_checkout/VippsCheckout.class.php#L1483) only for hosted requests. That formatter uses store currency. Both receive the rate map by reference so changes from filters survive storage.

## Quoted rates and pickup selection

[VippsExpressShipping](VippsExpressShipping.class.php) owns the private order-meta format for shipping offers. Each address selection replaces the previous table. The app is expected to select from the latest offer. The separate Woo session map `vipps_shipping_rate_id_map` maps offer IDs to Woo rate IDs.

- **Quote.** `build_rate_table()` serializes the full Woo rate so extensions get their original metadata back without having to recalculate shipping. Base64 protects the bytes in text storage. Some pickup data previously failed to round-trip. The reader also accepts older, unencoded entries. [remove_failed_rates()](VippsExpressShipping.class.php#L839) drops all offers for failed rates, including suffixed pickup options. Express keeps the remaining options in each group and drops empty groups. Both formats retain a surviving default or select the first remaining entry.
- **Descriptions.** Express puts the Woo rate description in the option's `meta` field. A pickup location's display text takes precedence.
- **Pickup.** The existing `Vipps::express_add_pickup_location_options()` hook delegates to `add_pickup_location_options()`. For example, a choice ending in `:2` selects entry `i2` on the underlying rate. `resolve_rate()` supplies the chosen address in `$shipping['pickupPoint']` and clears the list on the rate before the gateway copies metadata to the line.
- **Hosted Checkout.** A coupon change can alter free shipping. Hosted Checkout checks `had_free_shipping()` and keeps the old table as an opaque snapshot. If the provider rejects the new offers, it restores that snapshot with `save_rate_table()`.
- **Completion.** `resolve_rate()` restricts deserialization with `woo_vipps_express_checkout_allowed_shipping_classes` because order metadata can be edited. The defaults are `WC_Shipping_Rate` and `stdClass`. IDs without a leading `$` still use the legacy rate constructor and filter. Successful lookup clears the table on the order in memory. The gateway owns the subsequent save.
- **Missing rate.** A failed lookup leaves the table available for diagnosis. The gateway can still add an `UNKNOWN` line using the difference between the authorized amount and the order total. Check the order note and logs to help the merchant recover the delivery details.

## Checks

Run `php tests/express-quotes.php` for Express, static, hosted and legacy offers, `php tests/express-partial-order.php` for both creation paths and their hooks, `php tests/express-session.php` for guest and signed-in recovery, `php tests/payment-initiation.php` for the storage conditions and `php tests/payment-shipping.php` for rate storage, pickup selection, interruption and retry. In WooCommerce, verify a guest and a signed-in purchase with a coupon and pickup rate. Complete one by returning and one by closing the payment window. Check the chosen rate, VAT, customer and a single shipping line. Repeat with hosted Checkout where available.

For the remaining shipping and orchestration work, see the [Express extraction plan](../../refactor/refactor-jobs/express.md).
