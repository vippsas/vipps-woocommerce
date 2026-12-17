# Express checkout

[VippsExpress](VippsExpress.class.php) creates partial orders, manages the WooCommerce session used for shipping and populates the order with customer and shipping details. Hosted Vipps Checkout uses the same machinery. Express works when the hosted controller is absent.

## Storefront buttons and landing pages

[VippsExpressFrontend](VippsExpressFrontend.class.php) registers the Express shortcodes and compatibility-mode add-to-cart redirect during `Vipps::init()`. During `after_setup_theme` it adds cart, mini-cart, classic checkout, product and catalog buttons. The [Cart and Checkout Block adapter](../checkout/Vipps.class.php#L87) calls `cart_express_checkout_button_html()` through the facade with the `cart_gutenberg` or `checkout_gutenberg` context. The public methods on [Vipps](../Vipps.class.php) still delegate to the frontend. Hooks now point directly to the frontend object.

- For a missing button, check the placement hook and gateway eligibility first. The Buy Now shortcode may be cached, so availability is checked later. Its `variant` identifies a product variation and `button_variant` selects the button appearance. General button rendering, product settings and shareable-link administration stay in `Vipps`.
- For a click that fails to start payment, follow [express-checkout.js](js/express-checkout.js) into the [REST initiation flow](#starting-express-checkout). The frontend adds order attribution and the cookie allowlist just before publication of `VippsConfig`. The [shared checkout runtime](../../shared/checkout/README.md) handles the SDK. The Express script's modification time also versions the SDK. Shared Payment styles remain in [vipps.css](../assets/css/vipps.css).
- For a shareable product link or compatibility-mode cart redirect, start at `Vipps::pre_special_page_actions()`. The frontend checks the cart nonce and contents for `do_express_checkout`. Both that page and `buy_product` load [vipps-purchase.js](js/vipps-purchase.js) to display progress and errors while the Express script starts payment.

The [product grid filter](VippsExpressFrontend.class.php#L439) and [Buy Now block product search](VippsExpressFrontend.class.php#L464) both use the catalog eligibility check. The REST route and locale selection stay in `Vipps`. The [legacy link redirect](VippsExpressFrontend.class.php#L449) runs before special-page handling to preserve old product links and QR codes.

Run [the storefront checks](../../tests/express-frontend.php) with PHP. In WooCommerce check button placement, a variable product, a shareable link and the compatibility redirect with a populated cart.

## Eligibility and confirmation

The public gateway methods delegate to [VippsExpress](VippsExpress.class.php#L1025). The gateway still owns its settings and supported product types. Both Express and hosted Checkout use the common product check. Express then applies its own product filter. Both reject nonpositive cart contents totals. With no cart available, the hosted cart check returns false and the Express cart check returns true. [Button visibility](VippsExpress.class.php#L1092) also depends on the separate checkout and cart settings.

[Confirmation](VippsExpress.class.php#L1144) checks the order hash against the last Express purchase in this session. For a recent match in on-hold, processing or completed status, it asks the shopper to confirm. The default window is three minutes. The response can combine the duplicate warning, [terms](VippsExpress.class.php#L1124) and extension fields. Recurring can still request terms through the public facade with its own setting.

## Starting Express checkout

[Vipps registers both REST routes](../Vipps.class.php#L394). The [public callbacks](../Vipps.class.php#L2835) keep their request checks, cache headers and locale handling. Follow the route into `VippsExpress` for the purchase itself.

- [Cart checkout](VippsExpress.class.php#L670) fires `woo_vipps_before_start_cart_express_checkout` with the REST request after checking for a JSON payload and before loading or checking the Woo cart. Pricing extensions can install filters here. The action also runs when a cart is already loaded and on confirmation requests. Single-product Buy Now skips it. Cart checkout checks availability and stock, then asks for confirmation if required. It returns an array.
- [Single-product checkout](VippsExpress.class.php#L749) accepts product, variation or SKU data. After checking for a JSON payload, it fires `woo_vipps_before_start_single_product_express_checkout` with the REST request, including on confirmation requests. This lets integrations such as Snap Pixel prepare before Woo adds the product to the temporary cart. For a fresh guest session it exposes the new Woo cookie to the current request before loading the cart. Confirmation precedes [product validation and temporary cart creation](VippsExpress.class.php#L847). A successful start marks the order and saves the previous cart for restoration. This route wraps confirmation and purchase results in a REST response.
- Both paths restore posted cookies without replacing existing cookies. [Allowlist compilation](VippsExpress.class.php#L972) serves both the JavaScript configuration and server-side filtering. The existing POST fields remain available to extensions.

[create_and_process_express_order()](VippsExpress.class.php#L935) creates the partial order, fires `woo_vipps_ajax_do_express_checkout`, applies optional static shipping and calls the gateway's `process_payment()`. Only successful starts record the purchase hash, order ID and timestamp in `woo_vipps_last_express`. See [payment initiation](../lifecycle/README.md) for attempt handling.

## Creating a partial order

[Express](VippsExpress.class.php#L939) and [hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L514) call the [public gateway method](../gateways/WC_Gateway_Vipps.class.php#L2543). It passes the gateway object and the original `$ischeckout` argument to [VippsExpress::create_partial_order()](VippsExpress.class.php#L130). Hosted Checkout passes the string `'ischeckout'`, which reaches the `woo_vipps_express_checkout_created_via` filter unchanged.

The shopper can still be anonymous and the shipping destination unknown. Normal checkout would require those details too early. The builder uses WooCommerce's individual line-item methods to create a pending order from the current cart. It records the customer ID when available, discounts, tax, fees and coupons. Both flows set `_vipps_express_checkout` and record `_vipps_needs_shipping` separately. Hosted Checkout also sets `_vipps_api` to `epayment` and its caller marks the saved order with `_vipps_checkout`.

Preserve the checkout context and hook order. Pricing extensions run before the order is built. The builder calculates order totals, fires `woocommerce_checkout_create_order`, saves, then fires `woo_vipps_express_checkout_order_created` and `woocommerce_checkout_update_order_meta`. The attribution setting controls whether Woo's attribution filters remain in place for `woocommerce_checkout_order_created`. On a checkout exception after order construction, the builder releases held coupons, fires the exception hook and rethrows.

Express then handles static shipping and starts payment through the gateway. Hosted Checkout starts its own session. Neither path needs a completed shipping line at creation time.

## Why the order carries a session cookie

A shipping callback arrives without the shopper's browser cookies. WooCommerce and shipping extensions need the original cart, customer and selected rates to calculate shipping and VAT. The order holds the cookie needed to locate the Woo session. The cart itself stays in WooCommerce session storage.

**Applying the chosen rate does not require the original session.** The rate already carries the cost and tax. Express copies them to the shipping line and updates tax totals from the order items. It also updates the current Woo customer when available. An extension may still consult that customer or the cart.

The REST endpoint currently restores the original session in an isolated request. It does not explicitly empty the purchased cart. Whether to use this access after an app switch or a missing return is a [separate cart management decision](../../refactor/refactor-jobs/express-original-cart.md).

| When | Where to look |
| --- | --- |
| Start Express | [Payment initiation](../lifecycle/VippsPaymentLifecycle.class.php#L101) checks `_vipps_express_checkout` and skips populated partial orders. [Hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L532) saves its session separately. Both use the gateway's public `save_session_in_order()`. |
| Save the session | [VippsExpress::save_session_in_order()](VippsExpress.class.php#L9) writes `express_customer_id` to the Woo session, saves it and stores the cookie as JSON in `_vipps_sessiondata` when available. This currently includes virtual purchases. |
| Quote shipping | The [shipping callback](VippsExpressShipping.class.php#L1113) restores the order's session before calculating rates. |
| Finish without a shopper return | The delayed callback worker and periodic failsafe use a synchronous [REST request](VippsExpress.class.php#L1312). The endpoint takes the order lock and rechecks whether the order is already populated before restoring the session. The worker reloads the order afterwards. See [shipping recovery](../lifecycle/README.md#how-shipping-survives-an-interrupted-request). |
| Shopper returns | The poll uses the browser's current Woo session. The [limited return token](../lifecycle/README.md#shipping-session-and-browser-return) allows order access across browsers independently of the saved cookie. |

## Restoring the customer and cart

[Vipps::callback_restore_session()](../Vipps.class.php#L2463) delegates to [VippsExpress](VippsExpress.class.php#L54). It sets the order ID on the facade before WooCommerce initializes the session. [VippsCallbackSessionHandler](VippsCallbackSessionHandler.class.php#L34) reads that ID from global `$Vipps`. Load this subclass only when WooCommerce's session handler is available. The filter callable stays `Vipps::getCallbackSessionClass` so existing integrations can remove it.

The handler reads the saved cookie without logging in the shopper or sending a browser cookie. Express reconstructs the customer and sets base addresses pending the supplied address. It rebuilds cart items, including variations, through `woocommerce_get_cart_item_from_session`, restores coupons, fires `woocommerce_cart_loaded_from_session` and recalculates totals. Keep the chosen shipping methods across that recalculation because pickup methods may be unavailable in this request.

Plan for one reliable restoration per request. We discovered this when a single cron run tried to restore several customers' sessions in succession. Each partial order that needs population now gets its own REST request. [callback_destroy_session()](VippsExpress.class.php#L38) removes the filter and reinitializes Woo's normal handler. It does not delete the saved cookie.

## Calculating shipping offers

The [HTTP callback](VippsExpressShipping.class.php#L1032) handles the request and session restoration. [Static shipping](VippsExpressShipping.class.php#L608) starts with the shop's base address. Hosted Checkout can also request new offers using the address already on the order. All three enter through [Vipps::vipps_shipping_details_callback_handler()](../Vipps.class.php#L2597).

1. [calculate_shipping_options()](VippsExpressShipping.class.php#L12) checks the destination, updates the order for a new address and sets the Woo customer location. It preserves the session's chosen methods across totals calculation. If the cart is empty, [maybe_reconstruct_cart()](VippsExpressShipping.class.php#L363) attempts to rebuild it from order lines.
2. The calculation uses the first package's rates and records the shipping tax rate for hosted dynamic pricing. Merchants using `woo_vipps_shipping_methods` without the newer callback setting take the [legacy path](VippsExpressShipping.class.php#L664) with tax in the ID. That path returns before the modern rate table is built.
3. [prepare_rates()](VippsExpressShipping.class.php#L198) applies sorting and default selection. Without a valid choice it prefers a non-pickup rate. After `woo_vipps_express_checkout_shipping_rates` the modern path empties any temporary cart.
4. [format_and_store_rates()](VippsExpressShipping.class.php#L248) takes the higher of two tax-inclusive rounding calculations and builds the original intermediate format for existing filters. [Express formatting](VippsExpressShipping.class.php#L415) uses order currency and [groups options](VippsExpressShipping.class.php#L492). The facade supplies [hosted formatting](../vipps_checkout/VippsCheckout.class.php#L1499) only for hosted requests. That formatter uses store currency. Both receive the rate map by reference so changes from filters survive storage.

## Quoted rates and pickup selection

[VippsExpressShipping](VippsExpressShipping.class.php) owns the private order-meta format for shipping offers. Each address selection replaces the previous table. The app is expected to select from the latest offer. The separate Woo session map `vipps_shipping_rate_id_map` maps offer IDs to Woo rate IDs.

- **Quote.** `build_rate_table()` serializes the full Woo rate so extensions get their original metadata back without having to recalculate shipping. Base64 protects the bytes in text storage. Some pickup data previously failed to round-trip. The reader also accepts older, unencoded entries. [remove_failed_rates()](VippsExpressShipping.class.php#L839) drops all offers for failed rates, including suffixed pickup options. Express keeps the remaining options in each group and drops empty groups. Both formats retain a surviving default or select the first remaining entry.
- **Descriptions.** Express puts the Woo rate description in the option's `meta` field. A pickup location's display text takes precedence.
- **Pickup.** The existing `Vipps::express_add_pickup_location_options()` hook delegates to `add_pickup_location_options()`. For example, a choice ending in `:2` selects entry `i2` on the underlying rate. `resolve_rate()` supplies the chosen address in `$shipping['pickupPoint']` and clears the list on the rate before Express copies metadata to the line.
- **Hosted Checkout.** A coupon change can alter free shipping. Hosted Checkout checks `had_free_shipping()` and keeps the old table as an opaque snapshot. If the provider rejects the new offers, it restores that snapshot with `save_rate_table()`.
- **Completion.** `resolve_rate()` restricts deserialization with `woo_vipps_express_checkout_allowed_shipping_classes` because order metadata can be edited. The defaults are `WC_Shipping_Rate` and `stdClass`. IDs without a leading `$` still use the legacy rate constructor and filter. Successful lookup clears the table on the order in memory. The shipping line stage saves that change with the order.

[Pickup display](VippsExpressShipping.class.php#L1141) adds carrier pickup details to confirmation pages and emails. WooCommerce renders its own `pickup_location` method.

## Normalizing customer and shipping details

The gateway still decides when to fetch details and which API to use. Its public methods delegate to Express for both hosted Checkout and Express orders.

1. [ensure_userDetails()](VippsExpress.class.php#L347) uses existing user details, otherwise billing, shipping or the anonymous customer filters, in that order. An email-only response keeps its email and gets empty name fields.
2. [normalizeShippingDetails()](VippsExpress.class.php#L417) expects normalized user details. It preserves supplied recipient fields, fills missing contact information and supplies the address and shipping option aliases expected by integrations.

These methods prepare the response without writing to the order. Address conversion for the WooCommerce setters happens during population.

## Populating a partial order

The public [`WC_Gateway_Vipps::set_order_shipping_details()`](../gateways/WC_Gateway_Vipps.class.php#L2354) delegates to [VippsExpress::populate_partial_order()](VippsExpress.class.php#L213). The caller holds the order lock. The in-request guard rejects recursive calls for the same order and clears even if a hook throws. Populated partial orders skip this work.

Use `VippsExpress::is_order_populated($order)` to check the historical `_vipps_shipping_set` marker. It stays set across payment attempts. Ordinary WooCommerce checkout orders bypass this step and need no marker. The [payment lifecycle](../lifecycle/README.md#what-a-finalized-attempt-means) separately tracks whether WooCommerce handled the current payment attempt.

1. Store custom consent when provided. [apply_addresses()](VippsExpress.class.php#L279) handles hosted billing fallback, calls the gateway's public [address normalizer](VippsExpress.class.php#L480), saves the order and sets the session customer's locations for VAT.
2. [Apply shipping](#applying-the-shipping-line) before assigning a customer. The selected pickup point travels back in the shipping data for the final hook.
3. When assignment is requested, [customer lookup and creation](VippsExpress.class.php#L566) runs through `Vipps::express_checkout_get_vipps_customer()`. Hosted Checkout and Express use independent settings. Check the existing account, merchant overrides and `woo_vipps_create_user_on_express_checkout` before debugging account creation. When a customer is returned, handle the optional Login integration and reload the order.
4. Run `woo_vipps_set_order_shipping_details` and save the order. Only then clear `_vipps_shipping_line_saved` and publish `_vipps_shipping_set`, including for address-only orders. Refresh metadata on the caller's order if the reload replaced it.

## Applying the shipping line

[VippsExpress](VippsExpress.class.php#L238) calls [apply_shipping_line()](VippsExpressShipping.class.php#L864) after saving the addresses and updating the current Woo customer when available. The caller holds the order lock.

1. A supplied method ID requests a line. Without one, the order must require shipping and the reserved amount must exceed the base total by more than 0.01. A retry can also resume a saved item.
2. [Delivery details](VippsExpressShipping.class.php#L958) include pickup and timeslot metadata. The final order hook receives the resolved pickup point. If the rate cannot be recovered, [unknown_rate()](VippsExpressShipping.class.php#L991) uses the reserved amount minus the base total, applies `woo_vipps_unknown_shipping_rate_dummy`, adds a merchant note and logs a warning. A failed lookup leaves the table available for diagnosis.
3. After `woo_vipps_express_checkout_final_shipping_rate`, [hosted dynamic pricing](VippsExpressShipping.class.php#L1009) splits the amount from `_vipps_amount` above the base total into shipping and VAT using the stored tax rate.
4. Save the item with its base total or reuse it on retry. Add its cost and tax to the base directly. Woo's `calculate_totals()` can retax a tax-free rate. Run the special shipping method hook before saving `_vipps_shipping_line_saved`.

See [interrupted requests](../lifecycle/README.md#how-shipping-survives-an-interrupted-request) for the distinction between these markers.

## Return and cart restoration

The thank-you handler in `Vipps` calls [login](VippsExpress.class.php#L1274) and [guest email handling](VippsExpress.class.php#L1258) in the shopper's request. Creating or assigning a customer while populating an order does not itself log the shopper in.

For single-product Express, [save_cart()](VippsExpress.class.php#L1195) stores the original cart in the session by order ID. [maybe_restore_cart()](VippsExpress.class.php#L1237) clears the temporary cart and restores the saved items through Woo's add-to-cart API. Failure handling respects `woo_vipps_restore_cart_on_express_checkout_failure`. See [original-cart handling](../../refactor/refactor-jobs/express-original-cart.md) before changing this sequence.

## Abandoned partial orders

[Cancellation emails](VippsExpress.class.php#L1441) are suppressed for Express and hosted Checkout partial orders until `is_order_populated()` returns true. Populated orders retain WooCommerce's email setting. A billing email can arrive before population succeeds, so it protects the order from deletion independently of this notification rule.

[Marking](VippsExpress.class.php#L1377) and [scheduled cleanup](VippsExpress.class.php#L1396) keep abandoned partial orders off the merchant's order screen. The pending-to-cancelled hook marks Vipps partial orders without a billing email when `deletefailedexpressorders` is enabled. Hosted Checkout can also set `_vipps_delendum` independently.

Each cleanup run selects at most 30 marked cancelled orders last modified between ten minutes and seven days ago. Both HPOS and legacy storage use the same final email check. Orders without a billing email are permanently deleted. If an email has arrived, cleanup saves the removal of the marker and leaves the order intact.

## Checks

Run `php tests/express-rules.php` for eligibility, confirmation and cleanup, `php tests/express-initiation.php` for both REST entry points, `php tests/express-population.php` for address handling and account assignment, `php tests/express-quotes.php` for Express, static, hosted and legacy offers, `php tests/express-partial-order.php` for both creation paths and their hooks, `php tests/express-session.php` for guest and signed-in recovery, `php tests/payment-initiation.php` for the storage conditions and `php tests/payment-shipping.php` for rate storage, pickup selection, missing rates, dynamic pricing, interruption and retry. In WooCommerce, verify a guest and a signed-in purchase with a coupon and pickup rate. Complete one by returning and one by closing the payment window. Check the chosen rate, VAT, customer and a single shipping line. Repeat with hosted Checkout where available.

For the remaining shipping and orchestration work, see the [Express extraction plan](../../refactor/refactor-jobs/express.md).
