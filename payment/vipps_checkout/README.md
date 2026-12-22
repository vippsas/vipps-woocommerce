# Hosted Vipps Checkout

This module serves the hosted checkout page and its SDK. For the wallet and card methods inside WooCommerce's own checkout, start in [payment/checkout](../checkout/README.md).

## Loading and page selection

[Payment startup](../payment.php#L55) loads [VippsCheckout](VippsCheckout.class.php#L55) when `woo_vipps_checkout_activated` is set. That option records activation history. A shop can subsequently disable the feature while the class is still loaded.

- [maybe_override_checkout_page_id()](VippsCheckout.class.php#L1386) filters WooCommerce's checkout page ID. It preserves the configured Woo checkout page, Checkout Block pages and pay-for-order in its page checks. It asks the [gateway](../gateways/WC_Gateway_Vipps.class.php) whether the hosted page is available.
- [template_redirect()](VippsCheckout.class.php#L331) handles coupon validation and marks pages containing `[vipps_checkout]` as checkout pages with caching disabled. The [shortcode](VippsCheckout.class.php#L1228) delegates order-pay and order-received endpoints to WooCommerce and enqueues the hosted script for a nonempty cart.

## Session and payment

The `checkoutcreateuser` setting allows customer creation. Hosted billing emails are editable, so existing accounts require normal sign-in. See [login on browser return](../express/README.md#return-and-cart-restoration) for the distinction between accounts created during the return poll and those created by a callback.

| Task | Start here |
| --- | --- |
| Start or resume checkout | [Session start](VippsCheckout.class.php#L477) uses the Woo session's `vipps_checkout_current_pending` order. The shortcode and AJAX handler withhold the saved iframe token across a test/live switch or if the original MSN is unavailable. Status, modification and expiry use the saved MSN. New orders use the partial-order machinery shared with Express. [VippsApi](../api/VippsApi.class.php) initiates the hosted session, stored in `_vipps_checkout_session` on the order. |
| Follow a browser event | [init()](VippsCheckout.class.php#L364) registers logged-in and guest AJAX actions. [Session polling](VippsCheckout.class.php#L703) uses the order in the Woo session. The gateway's `check_payment_status()` can finalize a pending payment attempt. |
| Debug a widget or coupon | [Widget actions](VippsCheckout.class.php#L1017) extend `woo_vipps_checkout_callback_actions`. The [browser callback](VippsCheckout.class.php#L618) dispatches these actions. |
| Follow a payment notification | The [server callback](../Vipps.class.php#L2206) verifies the hosted callback and passes it to [payment lifecycle](../lifecycle/README.md). The ePayment webhook branch skips hosted orders expecting the full callback. |
| Switch payment method | [choose_other_gw()](VippsCheckout.class.php#L185) handles the `vipps_gw` admin-post action. Keep the order lock while [populating the partial order](../express/README.md#populating-a-partial-order). [maybe_proceed_to_payment()](VippsCheckout.class.php#L130) reads `_vc_proceed` on pay-for-order. |
| Investigate an abandoned session | Check [cart changes and abandonment](VippsCheckout.class.php#L1334) and [session expiry on cancellation](VippsCheckout.class.php#L100). |

## Stock hold

When Woo proposes cancelling an unpaid order with a saved hosted session, [payment lifecycle](../lifecycle/README.md#when-woos-stock-hold-expires) loads the class on demand even if the activation option is absent. [can_cancel_unpaid_order()](VippsCheckout.class.php#L1666) protects `PaymentInitiated` and `PaymentSuccessful`. If the [session lookup](../api/VippsApi.class.php#L1067) returns `ERROR`, the store cannot tell whether payment succeeded, so it leaves the order for Woo’s next check. `EXPIRED` allows cancellation.

When the cart changes, [abandonVippsCheckoutOrder()](VippsCheckout.class.php#L1345) clears the browser’s pending order ID and address hash. It uses the same session check before cancelling the old order. On `ERROR` or an exception, the shopper can start over while the old order stays pending for reconciliation. Only a cancelled order is marked for [scheduled cleanup](../express/README.md#abandoned-partial-orders).

## Shipping

[Payment](../payment.php#L82) checks activation again on `woocommerce_shipping_init` before loading [shipping classes](VippsCheckoutShippingMethods.php). This runs after WooCommerce supplies its base class. The file registers a second callback at priority 20 on the same hook. It extends flat rate, free shipping and local pickup settings. Carrier registration also checks `vipps_checkout_enabled` and individual settings for Posten, PostNord, Helthjem, Porterbuddy and Posti.

For rate conversion, follow the [shared shipping calculation](../express/VippsExpressShipping.class.php#L356) into [format_shipping_methods()](VippsCheckout.class.php#L1499). Express must continue working when hosted Checkout has never been activated.

## Assets and checks

[Script registration](VippsCheckout.class.php#L450) keeps the hosted SDK handle `vipps-sdk`, [vipps-checkout](js/vipps-checkout.js) and [vipps-checkout-widgets](js/vipps-checkout-widgets.js). Both local scripts use file modification times. The main script also uses jQuery, WordPress hooks and [shared configuration](../../shared/checkout/README.md). [Fonts](../assets/css/fonts.css) and [widget styles](../assets/css/vipps.css#L35) remain in Payment's common assets.

Test a hosted purchase with shipping, a coupon and return to store. Check the direct shortcode page, switching gateways and cancellation. With hosted Checkout disabled, verify normal Woo checkout and Express. The [retirement plan](../../refactor/refactor-jobs/hosted-checkout.md) covers the separate cutoff, fallback redirect and access to existing orders.
