# Express checkout

[VippsExpress](VippsExpress.class.php) creates partial orders, manages the WooCommerce session used for shipping and populates the order with customer and shipping details. Hosted Vipps Checkout uses the same machinery. Express works when the hosted controller is absent.

## Following an Express purchase

1. [Start payment](#starting-express-checkout). The store creates a pending Woo order so Vipps has a reference. The customer can still abandon it.
2. [Quote shipping](#calculating-shipping-offers) when needed. The shipping callback asks what the shopper can choose. It can run several times and says nothing about payment success.
3. [Populate the order](#populating-a-partial-order) once the payment result supplies the customer and any selected rate. The [payment lifecycle](../lifecycle/README.md) handles the result on return, through a delayed payment callback if the shopper never returns, or through the periodic failsafe if the callback is missing.
4. [Restore the original cart](#return-and-cart-restoration) on a Buy Now return. A return can require cart restoration even when payment failed.

## Storefront buttons and landing pages

[VippsExpressFrontend](VippsExpressFrontend.class.php) registers the Express shortcodes and compatibility-mode add-to-cart redirect during `Vipps::init()`. During `after_setup_theme` it adds cart, mini-cart, classic checkout, product and catalog buttons. The [Cart and Checkout Block adapter](../checkout/Vipps.class.php#L86) calls `cart_express_checkout_button_html()` through the facade with the `cart_gutenberg` or `checkout_gutenberg` context. The public methods on [Vipps](../Vipps.class.php) still delegate to the frontend. Hooks now point directly to the frontend object.

- For a missing button, check the placement hook and gateway eligibility first. The Buy Now shortcode may be cached, so availability is checked later. Its `variant` identifies a product variation and `button_variant` selects the button appearance. General button rendering, product settings and shareable-link administration stay in `Vipps`.
- For a click that fails to start payment, follow [express-checkout.js](js/express-checkout.js) into the [REST initiation flow](#starting-express-checkout). The frontend adds order attribution and the cookie allowlist just before publication of `VippsConfig`. The [shared checkout runtime](../../shared/checkout/README.md) handles the SDK. The Express script's modification time also versions the SDK. Shared Payment styles remain in [vipps.css](../assets/css/vipps.css).
- For a shareable product link or compatibility-mode cart redirect, start at `Vipps::pre_special_page_actions()`. The frontend checks the cart nonce and contents for `do_express_checkout`. Both that page and `buy_product` load [vipps-purchase.js](js/vipps-purchase.js) to display progress and errors while the Express script starts payment.

The [product grid filter](VippsExpressFrontend.class.php#L461) and [Buy Now block product search](VippsExpressFrontend.class.php#L486) both use the catalog eligibility check. The REST route and locale selection stay in `Vipps`. The [legacy link redirect](VippsExpressFrontend.class.php#L471) runs before special-page handling to preserve old product links and QR codes.

Run [the storefront checks](../../tests/express-frontend.php) with PHP. In WooCommerce check button placement, a variable product, a shareable link and the compatibility redirect with a populated cart.

## Eligibility and confirmation

The public gateway methods delegate to [VippsExpress](VippsExpress.class.php#L1123). The gateway still owns its settings and supported product types. Both Express and hosted Checkout use the common product check. Express then applies its own product filter. Both reject nonpositive cart contents totals. With no cart available, the hosted cart check returns false and the Express cart check returns true. [Button visibility](VippsExpress.class.php#L1190) also depends on the separate checkout and cart settings.

[Confirmation](VippsExpress.class.php#L1242) checks the order hash against the last Express purchase in this session. For a recent match in on-hold, processing or completed status, it asks the shopper to confirm. The default window is three minutes. The response can combine the duplicate warning, [terms](VippsExpress.class.php#L1222) and extension fields. Recurring can still request terms through the public facade with its own setting.

## Starting Express checkout

[Vipps registers both REST routes](../Vipps.class.php#L401). The [public callbacks](../Vipps.class.php#L2711) keep their request checks, cache headers and locale handling. Follow the route into `VippsExpress` for the purchase itself.

- [Cart checkout](VippsExpress.class.php#L762) fires `woo_vipps_before_start_cart_express_checkout` with the REST request after checking for a JSON payload and before loading or checking the Woo cart. Pricing extensions can install filters here. The action also runs when a cart is already loaded and on confirmation requests. Single-product Buy Now skips it. Cart checkout checks availability and stock, then asks for confirmation if required. It returns an array.
- [Single-product checkout](VippsExpress.class.php#L847) accepts product, variation or SKU data. After checking for a JSON payload, it fires `woo_vipps_before_start_single_product_express_checkout` with the REST request, including on confirmation requests. This lets integrations such as Snap Pixel prepare before Woo adds the product. For a fresh guest session it exposes the new Woo cookie to the current request before loading the cart. After confirmation, [product validation](VippsExpress.class.php#L945) uses the variation ID first, then the product ID. Woo looks up the SKU only if both IDs are absent. This route wraps confirmation and purchase results in a REST response.
- Both routes copy the JSON `post` fields into `$_POST` for extensions that expect a Woo checkout form.

Both routes use the active Woo cart. The important distinction for Buy Now is how B enters a cart that already holds A.

- **Compatibility mode on.** [The browser](js/express-checkout.js#L739) clicks the product form’s Add to cart button so extensions can run. [Woo redirects to Express](VippsExpressFrontend.class.php#L334) with the resulting cart. This path uses cart checkout and takes no Buy Now snapshot.
- **Compatibility mode off.** When the shopper clicks Buy Now for B, Express clones the cart to remember A, then empties the active cart and adds B. Only once the gateway returns a payment redirect does Express mark the order as a single-product purchase and save A in the session for [restoration on return](VippsExpress.class.php#L1342). Leaving the page without returning can therefore leave B in the cart.

[create_and_process_express_order()](VippsExpress.class.php#L1033) creates the partial order, fires `woo_vipps_ajax_do_express_checkout`, applies optional static shipping and calls the gateway's `process_payment()`. Only successful starts record the purchase hash, order ID and timestamp in `woo_vipps_last_express`. See [payment initiation](../lifecycle/README.md) for attempt handling.

### Reading the REST response

The [Express controller](js/express-checkout.js#L130) reads `ok` from the response body. An HTTP 200 alone cannot tell you whether the order was created.

| `ok` | What the browser does |
| --- | --- |
| 2 | Show the confirmation form before creating an order. On confirmation, repeat the request with the form fields and `post.confirmed = 1`. |
| 1 | Give the payment URL to the SDK. The browser keeps the attempt locked while payment is in progress. Check the lifecycle for the actual payment outcome. |
| 0 | Clear the attempt, display the error and follow the optional redirect. An order may already exist if payment initiation failed. |

On a [landing page](js/vipps-purchase.js#L72), a tab that remembers auto-starting this URL offers manual retry on reload or history navigation. This guard controls the simulated click. It is separate from the [recent purchase check](#eligibility-and-confirmation) in the Woo session.

The controller waits for Woo before calling `trigger.open()`. Returning `null` from the SDK resolver used to pause for confirmation, but the SDK now logs an invalid URL before calling our error handler. Keeping confirmation outside the SDK lets the shopper cancel without opening a widget or leaving a promise pending. On success the resolver reads the URL from this attempt’s response. It never submits another order.

### Why Express sends cookies in JSON

Some cache proxies strip tracking cookies from the request headers. [getCookies()](js/express-checkout.js#L680) collects cookies visible to JavaScript, skipping `wordpress_test_cookie` and names starting with `wp-settings`. PHP uses the JSON copy to fill gaps in `$_COOKIE` for this request. Existing values take precedence.

The `woo_vipps_express_cookie_allowlist` filter controls only this extra copy. Return `null` for the default behaviour, `[]` to forward none, or an array such as `['_ga', 'sbjs_*']` for an exact name and a prefix. Matching is case-sensitive. Register the filter for both page rendering and REST requests. [JavaScript](js/express-checkout.js#L419) applies the rules after transaction hooks run, and [PHP](VippsExpress.class.php#L1089) checks them again before restoring cookies. The browser still sends its usual cookie header.

## Creating a partial order

[Express](VippsExpress.class.php#L1037) and [hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L514) call the [public gateway method](../gateways/WC_Gateway_Vipps.class.php#L2619). It passes the gateway object and the original `$ischeckout` argument to [VippsExpress::create_partial_order()](VippsExpress.class.php#L165). Hosted Checkout passes the string `'ischeckout'`, which reaches the `woo_vipps_express_checkout_created_via` filter unchanged.

Vipps needs an order reference before the shopper has supplied an address or chosen shipping. Express therefore creates a fresh pending order. It records the customer ID when available, discounts, tax, fees and coupons. Both flows set `_vipps_express_checkout` and record `_vipps_needs_shipping` separately. Hosted Checkout also sets `_vipps_api` to `epayment` and its caller marks the saved order with `_vipps_checkout`.

**Why Express controls order creation.** Classic checkout can resume a previous order and copy shipping from the Woo session. The Checkout Block builds a draft and copies customer details from the cart. In Express the shopper may choose a different address and shipping method in Vipps. Leave those fields empty until we know the actual values. Tracking and reporting extensions may already consume them when the order is first saved.

Like the Checkout Block, we use `WC_Checkout` to build product, fee, tax and coupon lines individually. We omit shipping at this stage. When reviewing a Woo upgrade, compare `WC_Checkout::create_order()` and the Store API's `OrderController::update_order_from_cart()` with our builder. Check which new responsibilities apply before the customer is known and which Woo already handles through hooks.

**When extensions see the order.** The cart total and the tax lines copied from the cart may already include shipping VAT. After `woo_vipps_before_calculate_totals_partial_order`, the builder calls `calculate_totals(true)` to calculate the amount from the order's own lines, which exclude shipping. Woo saves the order while updating taxes and again after calculating the total. Extensions listening to an early save can therefore see an order whose total is still being calculated.

By the time Express fires `woocommerce_checkout_create_order`, the order already has an ID and a calculated total. Classic checkout fires this hook before the first save of a new order. Keep the explicit save after the hook so extensions can change the order without another recalculation overwriting their changes.

For a non-empty cart the builder then reloads the order and stops if the order is missing or has no product lines. This check cannot detect a single missing line among several saved products. On success it fires `woo_vipps_express_checkout_order_created` and `woocommerce_checkout_update_order_meta`. The attribution setting controls whether Woo's attribution filters remain in place for `woocommerce_checkout_order_created`. On a checkout exception after order construction, the builder releases held coupons, fires the exception hook and rethrows.

Woo uses `woocommerce_checkout_order_created` to reserve stock when enabled. Express then handles static shipping and starts payment through the gateway. Hosted Checkout starts its own session. Neither path needs a completed shipping line at creation time.

### VAT-exempt carts

Classic checkout and the Checkout Block copy the cart customer's VAT exemption to the order. Our partial-order builder leaves Woo's `is_vat_exempt` metadata unset. When it recalculates order totals, Woo may therefore add VAT that a B2B extension removed from the cart.

The account starting Express may differ from the customer identified later by Vipps. Carrying the first customer's exemption over automatically could leave the merchant short after authorization. A merchant can refund excess VAT, but collecting more would require another payment. Stores that need to establish eligibility first can [restrict Express for VAT-exempt customers](../compatibility/README.md#vat-exempt-customers-and-express).

### Why we skip temporary coupon reservations

The partial order records discounts as coupon lines. Express still needs to [restore the cart](VippsExpress.class.php#L135) and [recalculate totals for shipping](VippsExpressShipping.class.php#L145), possibly several times as the shopper changes addresses. Woo counts temporary reservations when validating a coupon. If this order reserved the last use, Woo could reject the same coupon during shipping calculation and omit a free shipping option.

This leaves a risk that concurrent purchases claim the last use. Releasing and renewing a reservation around each shipping calculation would narrow that window, but another purchase could still take the coupon before we renew it. We have had no reports of concurrent use in Express. Revisit this if merchants report a problem or Woo can exclude the current order's own reservation during validation.

Customer-specific limits also depend on identity. A guest's billing email may only become known after authorization. Even for a logged-in shopper, the account that started checkout may differ from the customer assigned during population.

## Why the order carries a session cookie

A shipping callback arrives without the shopper's browser cookies. WooCommerce and shipping extensions need the original cart, customer and selected rates to calculate shipping and VAT. The order holds the cookie needed to locate the Woo session. The cart itself stays in WooCommerce session storage.

**Applying the chosen rate does not require the original session.** The rate already carries the cost and tax. Express copies them to the shipping line and updates tax totals from the order items. It also updates the current Woo customer when available. An extension may still consult that customer or the cart.

The REST endpoint currently restores the original session in an isolated request. It does not explicitly empty the purchased cart. Whether to use this access after an app switch or a missing return is a [separate cart management decision](../../refactor/refactor-jobs/express-original-cart.md).

| When | Where to look |
| --- | --- |
| Start Express | [Payment initiation](../lifecycle/VippsPaymentLifecycle.class.php#L101) checks `_vipps_express_checkout` and skips populated partial orders. [Hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L532) saves its session separately. Both use the gateway's public `save_session_in_order()`. |
| Save the session | [VippsExpress::save_session_in_order()](VippsExpress.class.php#L27) writes `express_customer_id` to the Woo session, saves it and stores the cookie as JSON in `_vipps_sessiondata` when available. This currently includes virtual purchases. |
| Quote shipping | The [shipping callback](VippsExpressShipping.class.php#L1167) restores the order's session before calculating rates. |
| Finish without a shopper return | The delayed callback worker and periodic failsafe use a synchronous [REST request](VippsExpress.class.php#L1435). The endpoint takes the order lock and rechecks whether the order is already populated before restoring the session. The worker reloads the order afterwards. See [shipping recovery](../lifecycle/README.md#how-shipping-survives-an-interrupted-request). |
| Shopper returns | The poll uses the browser's current Woo session. The [limited return token](../lifecycle/README.md#shipping-session-and-browser-return) allows order access across browsers independently of the saved cookie. |

## Restoring the customer and cart

The cookie in `_vipps_sessiondata` records the expiry time when the order was created. The shopper may have renewed the Woo session since then. If the saved cookie has expired, the callback handler removes it from the order and starts a fresh session without loading or deleting the shopper's session.

[Vipps::callback_restore_session()](../Vipps.class.php#L2463) delegates to [VippsExpress](VippsExpress.class.php#L79). It sets the order ID on the facade before WooCommerce initializes the session. [VippsCallbackSessionHandler](VippsCallbackSessionHandler.class.php#L44) reads that ID from global `$Vipps`. Load this subclass only when WooCommerce's session handler is available. The filter callable stays `Vipps::getCallbackSessionClass` so existing integrations can remove it.

The handler reads the saved cookie without logging in the shopper or sending a browser cookie. Express reconstructs the customer and sets base addresses pending the supplied address. It rebuilds cart items, including variations, through `woocommerce_get_cart_item_from_session`, restores coupons, fires `woocommerce_cart_loaded_from_session` and recalculates totals. Keep the chosen shipping methods across that recalculation because pickup methods may be unavailable in this request.

Plan for one reliable restoration per request. We discovered this when a single cron run tried to restore several customers' sessions in succession. Each partial order that needs population now gets its own REST request. [callback_destroy_session()](VippsExpress.class.php#L56) removes the filter and reinitializes Woo's normal handler. It does not delete the saved cookie.

## Calculating shipping offers

For Express orders requiring shipping, the [ePayment request](../api/VippsApi.class.php) sends Woo’s shipping destinations in `shipping.allowedCountries` for both fixed and dynamic rates. The `woo_vipps_checkout_countries` filter can narrow the list sent to Vipps. The quote handler independently checks Woo’s `get_shipping_countries()` before saving the address. Hosted Checkout continues to use selling countries for both the session and quotes.

The [HTTP callback](VippsExpressShipping.class.php#L1086) handles the request and session restoration. [Static shipping](VippsExpressShipping.class.php#L632) starts with the shop's base address. Hosted Checkout can also request new offers using the address already on the order. All three enter through [Vipps::vipps_shipping_details_callback_handler()](../Vipps.class.php#L2475).

1. [calculate_shipping_options()](VippsExpressShipping.class.php#L30) checks the destination, updates the order for a new address and sets the Woo customer location. It preserves the session's chosen methods across totals calculation. If the cart is empty, [maybe_reconstruct_cart()](VippsExpressShipping.class.php#L387) attempts to rebuild it from order lines.
2. The calculation uses the first package's rates and records the shipping tax rate for hosted dynamic pricing. Merchants using `woo_vipps_shipping_methods` without the newer callback setting take the [legacy path](VippsExpressShipping.class.php#L688) with tax in the ID. That path returns before the modern rate table is built.
3. [prepare_rates()](VippsExpressShipping.class.php#L216) applies sorting and default selection. Without a valid choice it prefers a non-pickup rate. After `woo_vipps_express_checkout_shipping_rates` the modern path empties any temporary cart.
4. [format_and_store_rates()](VippsExpressShipping.class.php#L272) takes the higher of two tax-inclusive rounding calculations and builds the original intermediate format for existing filters. [Express formatting](VippsExpressShipping.class.php#L439) uses order currency and [groups options](VippsExpressShipping.class.php#L516). The facade supplies [hosted formatting](../vipps_checkout/VippsCheckout.class.php#L1499) only for hosted requests. That formatter uses store currency. Both receive the rate map by reference so changes from filters survive storage.

## Quoted rates and pickup selection

[VippsExpressShipping](VippsExpressShipping.class.php) owns the private order-meta format for shipping offers. Each address selection replaces the previous table. The app is expected to select from the latest offer. The order stores the rates under `_vipps_express_checkout_shipping_method_table`. The separate Woo session map `vipps_shipping_rate_id_map` maps offer IDs to Woo rate IDs.

- **Quote.** `build_rate_table()` serializes the full Woo rate so extensions get their original metadata back without having to recalculate shipping. Base64 protects the bytes in text storage. Some pickup data previously failed to round-trip. The reader also accepts older, unencoded entries. [remove_failed_rates()](VippsExpressShipping.class.php#L876) drops all offers for failed rates, including suffixed pickup options. Express keeps the remaining options in each group and drops empty groups. Both formats retain a surviving default or select the first remaining entry.
- **Descriptions.** Express puts the Woo rate description in the option's `meta` field. A pickup location's display text takes precedence.
- **Pickup.** The existing `Vipps::express_add_pickup_location_options()` hook delegates to `add_pickup_location_options()`. For example, a choice ending in `:2` selects entry `i2` on the underlying rate. `resolve_rate()` supplies the chosen address in `$shipping['pickupPoint']` and clears the list on the rate before Express copies metadata to the line.
- **Hosted Checkout.** A coupon change can alter free shipping. Hosted Checkout checks `had_free_shipping()` and keeps the old table as an opaque snapshot. If the provider rejects the new offers, it restores that snapshot with `save_rate_table()`.
- **Applying the selection.** `resolve_rate()` restricts deserialization with `woo_vipps_express_checkout_allowed_shipping_classes` because order metadata can be edited. The defaults are `WC_Shipping_Rate` and `stdClass`. IDs without a leading `$` still use the legacy rate constructor and filter. Successful lookup clears the table on the order in memory. The shipping line stage saves that change with the order.

[Pickup display](VippsExpressShipping.class.php#L1195) adds carrier pickup details to confirmation pages and emails. WooCommerce renders its own `pickup_location` method.

## Normalizing customer and shipping details

The gateway still decides when to fetch details and which API to use. Its public methods delegate to Express for both hosted Checkout and Express orders.

1. [ensure_userDetails()](VippsExpress.class.php#L416) uses existing user details, otherwise billing, shipping or the anonymous customer filters, in that order. An email-only response keeps its email and gets empty name fields.
2. [normalizeShippingDetails()](VippsExpress.class.php#L492) expects normalized user details. It preserves supplied recipient fields, fills missing contact information and supplies the address and shipping option aliases expected by integrations.

For virtual purchases such as donations, Express can request name, email and phone without asking for an address. Both the ePayment poll and authorization webhook can supply these fields directly in `userDetails`. Earlier versions needed a separate UserInfo lookup using `sub`.

Express normalizes the poll's `profile.sub` and the webhook's top-level `sub` into `userDetails.sub` for the optional Login integration. Hosted Checkout skips the webhook fallback because the payer and the billing customer can differ.

The Login integration checks for an existing `_vipps_phone` because early eCom and ePayment responses lacked a subject identifier. When the phone is missing, population stores the billing phone and only writes `_vipps_id` and `_vipps_just_connected` if the subject is nonempty.

If the merchant requests an address even when shipping is unnecessary, Vipps can return a list of saved addresses without asking the shopper to select one. In the absence of a delivery address, we use the first entry in `userDetails.addresses`.

These methods prepare the response without writing to the order. Address conversion for the WooCommerce setters happens during population.

## Populating a partial order

The public [`WC_Gateway_Vipps::set_order_shipping_details()`](../gateways/WC_Gateway_Vipps.class.php#L2430) delegates to [VippsExpress::populate_partial_order()](VippsExpress.class.php#L268). The caller holds the order lock. The in-request guard rejects recursive calls for the same order and clears even if a hook throws. Populated partial orders skip this work.

Use `VippsExpress::is_order_populated($order)` to check the historical `_vipps_shipping_set` marker. It stays set across payment attempts. Ordinary WooCommerce checkout orders bypass this step and need no marker. The [payment lifecycle](../lifecycle/README.md#what-a-finalized-attempt-means) separately tracks whether WooCommerce handled the current payment attempt.

1. Store custom consent when provided. [apply_addresses()](VippsExpress.class.php#L342) handles hosted billing fallback, calls the gateway's public [address normalizer](VippsExpress.class.php#L555), saves the order and sets the session customer's locations for VAT.
2. [Apply shipping](#applying-the-shipping-line) before assigning a customer. The selected pickup point travels back in the shipping data for the final hook.
3. When assignment is requested, [customer lookup and creation](VippsExpress.class.php#L649) runs through `Vipps::express_checkout_get_vipps_customer()`. Hosted Checkout and Express use independent settings. Check the existing account, merchant overrides and `woo_vipps_create_user_on_express_checkout` before debugging account creation. When a customer is returned, handle the optional Login integration and reload the order.
4. Run `woo_vipps_set_order_shipping_details` and save the order. Only then clear `_vipps_shipping_line_saved` and publish `_vipps_shipping_set`, including for address-only orders. Refresh metadata on the caller's order if the reload replaced it.

## Applying the shipping line

[VippsExpress](VippsExpress.class.php#L301) calls [apply_shipping_line()](VippsExpressShipping.class.php#L908) after saving the addresses and updating the current Woo customer when available. The caller holds the order lock.

1. A supplied method ID requests a line. Without one, the order must require shipping and the reserved amount must exceed the base total by more than 0.01. A retry can also resume a saved item.
2. [Delivery details](VippsExpressShipping.class.php#L1012) include pickup and timeslot metadata. The final order hook receives the resolved pickup point. If the rate cannot be recovered, [unknown_rate()](VippsExpressShipping.class.php#L1045) uses the reserved amount minus the base total, applies `woo_vipps_unknown_shipping_rate_dummy`, adds a merchant note and logs a warning. A failed lookup leaves the table available for diagnosis.
3. After `woo_vipps_express_checkout_final_shipping_rate`, [hosted dynamic pricing](VippsExpressShipping.class.php#L1063) splits the amount from `_vipps_amount` above the base total into shipping and VAT using the stored tax rate.
4. Save the item with its base total or reuse it on retry. Add its cost and tax to the base directly. Woo's `calculate_totals()` can retax a tax-free rate. Run the special shipping method hook before saving `_vipps_shipping_line_saved`.

See [interrupted requests](../lifecycle/README.md#how-shipping-survives-an-interrupted-request) for the distinction between these markers.

## Return and cart restoration

On successful browser return, `Vipps::woocommerce_before_thankyou()` checks [login](VippsExpress.class.php#L1387) before redirecting and handles the [session email](VippsExpress.class.php#L1367) for shoppers who remain guests. Creating or assigning a customer while populating an order does not itself log the shopper in.

Hosted Checkout lets the shopper edit the billing email. An existing account matched by email can be assigned to the order, but that match cannot authorize login. With `checkoutcreateuser` enabled, only an account created for this order in the same request can be signed in automatically. The order and customer IDs survive an order reload in memory and are consumed at the login check. If a callback or periodic job created the account earlier, the shopper must sign in normally.

For single-product Express with compatibility mode off, [save_cart()](VippsExpress.class.php#L1293) stores the original cart contents in the session by order ID. If the cart held A and the shopper used Buy Now for B, a successful, failed or cancelled return should leave A in the cart. The shopper can retry B from the order. Both direct returns and waiting-page polls respect `woo_vipps_restore_cart_on_express_checkout_failure` on failure or cancellation.

[maybe_restore_cart()](VippsExpress.class.php#L1342) clears the temporary cart only when this session has a snapshot for the order. It consumes the snapshot and restores the items through Woo's add-to-cart API. A repeated return or a return in a different session without that snapshot leaves the current cart alone. See [original-cart handling](../../refactor/refactor-jobs/express-original-cart.md) for open questions about app switches and changes made before the first return.

## Abandoned partial orders

[Cancellation emails](VippsExpress.class.php#L1549) are suppressed for Express and hosted Checkout partial orders until `is_order_populated()` returns true. Populated orders retain WooCommerce's email setting. A billing email can arrive before population succeeds, so it protects the order from deletion independently of this notification rule.

Pending and recently cancelled partial orders remain visible to the merchant and give some indication of checkout activity. For Express, the [pending-to-cancelled hook](VippsExpress.class.php#L1485) marks orders without a billing email for cleanup when `deletefailedexpressorders` is enabled. [Hosted Checkout](../vipps_checkout/VippsCheckout.class.php#L1345) can also set `_vipps_delendum` independently, for example after a cart change.

[Scheduled cleanup](VippsExpress.class.php#L1504) selects at most 30 marked cancelled orders last modified between ten minutes and seven days ago. The delay gives hooks and callbacks time to finish. With both HPOS and legacy storage, cleanup permanently deletes an order only if it is still **unpopulated and has no billing email**. Otherwise it removes the marker and keeps the order.

Hosted Checkout can save a billing email and address before the shopper chooses shipping. The merchant may want to follow up even if the shopper abandoned that cart. Express usually gets those details during population. An earlier email may belong to the signed-in account and differ from the one the shopper would have chosen in Vipps. Either way, a billing email protects the order. A customer ID alone does not.

## Checks

Run the relevant script with `php tests/<filename>` from the plugin root.

| Change | Test |
| --- | --- |
| Storefront hooks, links and buttons | `express-frontend.php` |
| Eligibility, confirmation and cleanup | `express-rules.php` |
| REST initiation and Buy Now cart restoration | `express-initiation.php` |
| Partial-order creation and hooks | `express-partial-order.php` |
| When the session is saved | `payment-initiation.php` |
| Guest and signed-in session restoration | `express-session.php` |
| Express, static, hosted and legacy shipping offers | `express-quotes.php` |
| Rate storage, pickup, fallback, dynamic pricing and retry | `payment-shipping.php` |
| Addresses and account assignment | `express-population.php` |

Run `node tests/express-widget.js` to check the browser controller with a simulated SDK. In a browser, enable confirmation for Express and check the console while cancelling and confirming. Expect no SDK launch on cancellation and one launch after confirmation. Check both a desktop dialog and a mobile app switch.

In WooCommerce, verify a guest and a signed-in purchase with a coupon and pickup rate. Complete one by returning and one by closing the payment window. Check the chosen rate, VAT, customer and a single shipping line. Repeat with hosted Checkout where available.

For Buy Now, start each check with A in the cart and click Buy Now for B.

- With compatibility mode off, check that the order contains only B and the same browser gets A back after returning. Repeat with a failed or cancelled payment.
- With compatibility mode on, check that the order contains the contents of the cart after Woo adds B, normally A and B.

For a virtual product, turn off the request for an address and check that contact details arrive without a shipping line.
