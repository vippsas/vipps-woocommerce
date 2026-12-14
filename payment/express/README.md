# Express checkout

[VippsExpress](VippsExpress.class.php) creates partial orders and manages the WooCommerce session used for shipping. Hosted Vipps Checkout uses the same machinery. Express works when the hosted controller is absent.

## Creating a partial order

[Express](../Vipps.class.php#L4013) and [hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L511) call the [public gateway method](../gateways/WC_Gateway_Vipps.class.php#L3224). It passes the gateway object and the original `$ischeckout` argument to [VippsExpress::create_partial_order()](VippsExpress.class.php#L128). Hosted Checkout passes the string `'ischeckout'`, which reaches the `woo_vipps_express_checkout_created_via` filter unchanged.

The shopper can still be anonymous and the shipping destination unknown. Normal checkout would require those details too early. The builder uses WooCommerce's individual line-item methods to create a pending order from the current cart. It records the customer ID when available, discounts, tax, fees and coupons. Both flows set `_vipps_express_checkout` and record `_vipps_needs_shipping` separately. Hosted Checkout also sets `_vipps_api` to `epayment` and its caller marks the saved order with `_vipps_checkout`.

Preserve the checkout context and hook order. Pricing extensions run before the order is built. The builder calculates order totals, fires `woocommerce_checkout_create_order`, saves, then fires `woo_vipps_express_checkout_order_created` and `woocommerce_checkout_update_order_meta`. The attribution setting controls whether Woo's attribution filters remain in place for `woocommerce_checkout_order_created`. On a checkout exception after order construction, the builder releases held coupons, fires the exception hook and rethrows.

Express then handles static shipping and starts payment through the gateway. Hosted Checkout starts its own session. Neither path needs a completed shipping line at creation time.

## Why the order carries a session cookie

A shipping callback arrives without the shopper's browser cookies. WooCommerce and shipping extensions need the original cart, customer and selected rates to calculate shipping and VAT. The order holds the cookie needed to locate the Woo session. The cart itself stays in WooCommerce session storage.

| When | Where to look |
| --- | --- |
| Start Express | [Payment initiation](../lifecycle/VippsPaymentLifecycle.class.php#L73) checks `_vipps_express_checkout` and skips orders with `_vipps_shipping_set`. [Hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L529) saves its session separately. Both use the gateway's public `save_session_in_order()`. |
| Save the session | [VippsExpress::save_session_in_order()](VippsExpress.class.php#L7) writes `express_customer_id` to the Woo session, saves it and stores the cookie as JSON in `_vipps_sessiondata` when available. Include virtual purchases because finalization can still need the customer. |
| Quote shipping | The [shipping callback](../Vipps.class.php#L2891) restores the order's session before calculating rates. |
| Finish without a shopper return | The delayed callback worker and periodic failsafe use a synchronous [REST request](../gateways/WC_Gateway_Vipps.class.php#L3009). The endpoint takes the order lock and rechecks whether finalization is needed before restoring the session. The worker reloads the order afterwards. See [shipping recovery](../lifecycle/README.md#how-shipping-survives-an-interrupted-request). |
| Shopper returns | The poll uses the browser's current Woo session. The [limited return token](../lifecycle/README.md#shipping-session-and-browser-return) allows order access across browsers independently of the saved cookie. |

## Restoring the customer and cart

[Vipps::callback_restore_session()](../Vipps.class.php#L2785) delegates to [VippsExpress](VippsExpress.class.php#L52). It sets the order ID on the facade before WooCommerce initializes the session. [VippsCallbackSessionHandler](VippsCallbackSessionHandler.class.php#L34) reads that ID from global `$Vipps`. Load this subclass only when WooCommerce's session handler is available. The filter callable stays `Vipps::getCallbackSessionClass` so existing integrations can remove it.

The handler reads the saved cookie without logging in the shopper or sending a browser cookie. Express reconstructs the customer and sets base addresses pending the supplied address. It rebuilds cart items, including variations, through `woocommerce_get_cart_item_from_session`, restores coupons, fires `woocommerce_cart_loaded_from_session` and recalculates totals. Keep the chosen shipping methods across that recalculation because pickup methods may be unavailable in this request.

Plan for one reliable restoration per request. Keep the separate REST request for finalization. [callback_destroy_session()](VippsExpress.class.php#L36) removes the filter and reinitializes Woo's normal handler. It does not delete the saved cookie.

## Checks

Run `php tests/express-partial-order.php` for both creation paths and their hooks, `php tests/express-session.php` for guest and signed-in recovery, `php tests/payment-initiation.php` for the storage conditions and `php tests/payment-shipping.php` for interruption and retry. In WooCommerce, verify a guest and a signed-in purchase with a coupon and pickup rate. Complete one by returning and one by closing the payment window. Check the chosen rate, VAT, customer and a single shipping line. Repeat with hosted Checkout where available.

For the remaining shipping and orchestration work, see the [Express extraction plan](../../refactor/refactor-jobs/express.md).
