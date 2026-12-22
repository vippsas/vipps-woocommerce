# Payment integration with WooCommerce checkout

Start with the form the shopper used. Several forms can reach the same gateway, but each has its own way of submitting the order and handling the payment URL.

| Shopper action | Who submits the order? | Who opens payment? |
| --- | --- | --- |
| Choose Vipps in the Checkout Block | Woo submits through the Store API | The [Blocks controller](../../shared/checkout/js/blocks-payment-controller.js) waits for the checkout success event |
| Choose Vipps in classic checkout | The [classic controller](../../shared/checkout/js/classic-checkout-controller.js) posts the Woo checkout form | The controller opens the SDK after Woo returns a payment URL |
| Pay for an existing order | The classic form uses the Store API route for that order | The same classic controller uses its order-pay branch |
| Click an Express button, including in a block | [Express](../express/README.md#starting-express-checkout) calls its own REST route | Express opens the SDK after any confirmation and a successful response |
| Choose card payment | Woo submits checkout normally | Woo follows the gateway redirect |

The [Payment facade](../Vipps.class.php) loads the Blocks adapters. The namespaced [Vipps](Vipps.class.php) class here is the wallet adapter. [VippsClassicCheckout](VippsClassicCheckout.class.php) registers classic hooks through the facade and renders the branded submit button and pay-for-order configuration.

The [shared controllers](../../shared/checkout/README.md) also serve Recurring. Its [Blocks entry](../../recurring/assets/js/vipps-recurring-payment-method-block.js) supplies a separate method ID and filters. Its [classic integration](../../recurring/includes/wc-vipps-recurring-express-checkout.php) can add `vipps_recurring` to `VippsClassicCheckoutMethods`. Test both methods when changing a shared controller. The one-time Express controller lives in Payment.

## Vipps (`vipps`)

`Vipps.class.php` registers the Blocks integration and supplies `vipps_data`.
`js/wc-payment-method-vipps.js` passes that data to the [shared Blocks controller](../../shared/checkout/README.md), which registers the label, description/event subscriber, and custom place-order button. Woo renders the button and event subscriber separately. They share the `submitting` flag for this method.

The wallet adapter registers `process_gutenberg_checkout_payment()` on
`woocommerce_rest_checkout_process_payment_with_context` and delegates to
[VippsStoreApiPaymentBridge](VippsStoreApiPaymentBridge.class.php). The bridge
handles the `vipps` method, calls the gateway, and maps its result into Store API
payment details. Its existing `woo_vipps_gutenberg_*` filters allow integrations
to supply or adjust the result. For a new payment, extensions can add fields
to the Store API response through `woo_vipps_gutenberg_checkout_payment_details`.
Hook priority 10 and the success status let
WooCommerce's legacy fallback skip a second payment call.

### Order creation and widget handoff

1. The button validates checkout and checks that Woo supplied `onSubmit`.
2. It sets the method’s `submitting` flag and calls `onSubmit()`. The flag
   prevents a second click and tells the success observer which method submitted.
3. `onPaymentSetup` supplies the payment method and `vipps_checkout_widget` marker.
   Its success response means request data is ready; it does not mean the customer
   has paid. The PHP bridge currently selects requests by payment method, not by
   this marker.
4. WooCommerce creates/processes the order through the Store API. The PHP bridge
   calls the gateway's normal `process_payment()` unless its pre-process filter
   supplies a result. The bridge puts the result in payment details and sets
   the status to success so Woo's legacy fallback skips a second gateway call.
5. For the submitting method, `onCheckoutSuccess` clears the flag and decides who navigates.
   Unrelated success events return `true` and leave Woo in control.

**Existing payment.** Check `vippsMerchantReturnUrl` first. It takes precedence
even if a payment URL is also present. The payment is already authorized or paid,
so the observer lets Woo follow the merchant return URL without opening the SDK.

**New payment.** The controller prefers `vippsPaymentUrl` and accepts the normal
`redirectUrl` as a fallback, including for Recurring agreements. Only now does
`openPayment()` create a trigger whose resolver returns the known URL.
The observer immediately returns `{ type: SUCCESS, redirectUrl: '' }`
to complete Woo checkout and clear its automatic redirect.

### Why the empty redirect is required

WooCommerce and the SDK can both receive the same payment URL. Delivering it to
the SDK does not consume or clear WooCommerce's stored redirect. Returning plain
`SUCCESS` or `true` lets WooCommerce complete checkout and navigate to that URL,
interrupting the widget flow.

WooCommerce's success observer handler passes the response to `SET_COMPLETE`.
The completion reducer accepts any string `redirectUrl`, including `''`, in place
of the stored URL. The checkout processor navigates only when its redirect is
nonempty. Preserve the explicit empty string; do not replace it with omission,
`null`, or `true`.

Source references (reviewed September 2026; upstream paths may change):

- [Checkout event contract](https://developer.woocommerce.com/docs/block-development/extensible-blocks/cart-and-checkout-blocks/checkout-payment-methods/checkout-flow-and-events/#oncheckoutsuccess)
- [Success observer handling](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/client/blocks/packages/public-api/block-data/checkout/utils.ts)
- [SET_COMPLETE redirect override](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/client/blocks/packages/public-api/block-data/checkout/reducers.ts)
- [Checkout navigation](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/client/blocks/assets/js/base/context/providers/cart-checkout/checkout-processor.ts)
- [Legacy gateway adapter and status guard](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/src/StoreApi/Legacy.php)

### SDK lifecycle and recovery

[The checkout runtime](../../shared/checkout/js/checkout-runtime.js) exposes
`ensureVippsWidgetHostStarted()` so Express and standard checkout share one desktop
host. Starting the host alone does not affect WooCommerce navigation.

The SDK normally opens a dialog on desktop. Mobile, tablet
and desktop fallback paths may navigate. The Blocks success and cancel handlers
follow the merchant return URL when supplied. These return URLs serve
a different purpose from the initial payment-session URL. See the
[Widget SDK documentation](https://developer.vippsmobilepay.com/docs/buttons-and-widgets/widget/).

**Why a return request can just say `ok`.** The SDK payment iframe and the
shop page can both reach the same return URL. [Payment’s return handler](../Vipps.class.php#L2985)
acknowledges an unmarked iframe request with `ok` and stops before polling.
The shop’s success and cancel handlers add `pw=1` (parent window) when following
an SDK return URL. This lets the shop handle the return even when the shop
itself is embedded. [Recurring’s return page](../../recurring/includes/pages/payment-redirect-page.php)
uses the same convention. For one-time payments the [return token](../lifecycle/README.md#shipping-session-and-browser-return)
still controls access to the order.

The success observer clears the submission flag before opening the widget.
Woo completes checkout when the observer returns. If the shopper closes the
widget or cancels without a redirect, the controller reloads checkout so the
shopper can submit again. Each trigger handles only its first outcome. A
`close` after a successful redirect must leave that navigation alone.

WooCommerce's processing/redirect flags also disable the
button. During the attempt, the runtime's `setVippsPaymentBusy()` shows the same
spinner and overlay as express checkout, reusing the existing `.vippsoverlay`
markup and `body.processing` styles. Each flow has its own owner key so clearing
one cannot hide the other's spinner. URL delivery or failure releases the overlay
for the SDK UI; unmounting the checkout button also releases its overlay owner.
The button exposes `aria-busy` while its attempt is pending.
Missing payment URLs return a retryable checkout error; checkout failures
release the button without opening the SDK. If the SDK is unavailable at handoff, the controller
uses full-page navigation directly. If the SDK is present but opening the widget
fails, `openPayment()` clears the history marker and logs the error. The observer returns an empty redirect
without waiting for the SDK outcome. Woo therefore has no automatic redirect
to fall back on and the shopper may need to reload manually.

A session-storage handoff marker lets the Blocks controller refresh a checkout page restored from browser history. A per-path guard prevents repeated reloads. A fresh page load clears the marker. Tab switches leave the active checkout page in place. The marker stores only the creation time and the paths already refreshed.

### When the widget has no URL to open

If Woo returns to the store directly or checkout reports a missing payment
URL, inspect `payment_result.payment_details` in the checkout
request’s network response. Look for `vippsMerchantReturnUrl` by key, including
in a list of key/value pairs. Compare with `processingResponse.paymentDetails`
in the Blocks success event. [The controller](../../shared/checkout/js/blocks-payment-controller.js)
normalizes these formats. If neither a merchant return URL nor a usable payment
URL reaches the observer, it reports a retryable checkout error.

## Card payment (`vipps_card`)

[VippsCard](VippsCard.class.php) supplies the settings for the [card component](js/wc-payment-method-vipps-card.js).
That component renders the label, card logos and description. The wallet bridge
ignores this method. Preserve Woo's normal redirect here. Clearing it as the
wallet observer does would leave the shopper on checkout.

## Express Vipps (`vippsexpress`)

`ExpressCheckoutButton` renders the [server-generated button markup](Vipps.class.php#L86). [`express-checkout.js`](../express/js/express-checkout.js) handles
the button and [requests the URL before opening the SDK](../express/README.md#reading-the-rest-response).
A confirmation prompt can therefore be dismissed without ever calling `trigger.open()`. Although registration maps `paymentMethodId` to `vipps`,
this Express flow uses its own REST request instead of the standard button’s Store API submission.
Its confirmation dialog and history-restoration helper remain in the shared checkout runtime.

## Classic shortcode checkout

`vipps-classic-checkout.js` binds the optional branded
`#vipps-classic-checkout-submit` button and starts the [shared classic controller](../../shared/checkout/js/classic-checkout-controller.js)
on the existing WooCommerce form. The controller handles
`checkout_place_order_vipps` synchronously, suppresses core's default AJAX request,
and submits the full checkout form to `wc_checkout_params.checkout_url`.
WooCommerce validates the form, creates or resumes the order and invokes the
gateway. The submit handler must return `false` immediately so Woo sends no
second request.

Both classic forms prepare the trigger before submitting but call `open()` only
after receiving a payment URL. The SDK resolver reads that URL from the current
attempt. When Woo rejects the form, for example because the terms were unchecked,
the shopper sees the Woo notice and the SDK never receives a null URL.
A merchant return URL goes directly to the store.

This adapter owns the response, so core does not also
redirect to the payment URL. It does not emit the classic success hook, whose
normal consumer would redirect or enter its generic error branch.

The script reuses the shared host and spinner. Form fields are serialized before
being disabled. Their prior disabled states are restored on a known checkout
failure. The form stays locked after URL delivery until the dialog exits, so
another payment cannot be submitted behind the dialog. A close/cancel without a
return URL reloads checkout. Restoring an old attempt from the back-forward cache also reloads.

Server checkout errors remain visible through WooCommerce's error presenter when
available, with a notice fallback for versions that do not pass the checkout
controller into the hook. Refresh/reload responses are honored. An unconfirmed
network result or unusable success response offers a reload link and blocks a
second POST. The controller never retries a possibly successful request automatically.
If the SDK fails after submission, a valid returned payment URL can be followed
directly without creating another payment.

The branded button is selected by the checked `payment_method` radio. For Vipps,
the script removes its `hidden` class and hides `#place_order`; for every other
gateway it restores the normal button. The switch is delegated so it survives
WooCommerce replacing the payment section after `updated_checkout`. The native
button remains the fallback when the branded button or JavaScript is unavailable.
The button uses the same form-submit path, so it does not bypass WooCommerce
validation or create a second payment request.

## Pay for order

Pay-for-order always renders the classic form, regardless of the shop's main checkout type.
Woo checks order access and any required guest email verification before firing
`before_woocommerce_pay_form`. [VippsClassicCheckout](VippsClassicCheckout.class.php)
then prints the configuration for this order. If the widget is missing, check
that the template fires this hook and that `#order_review` exists when
[`initOrderPay()`](../../shared/checkout/js/classic-checkout-controller.js) runs.
Without the form, order ID, endpoint, both address objects or SDK helpers,
the controller leaves submission to Woo.

The following example shows the shape of the configuration. Omit the order
key, nonce and customer details when sharing diagnostics.

```js
window.VippsOrderPayConfig = {
    orderId: 123,
    orderKey: 'wc_order_key_for_guest_links',
    billingEmail: 'customer@example.com',
    endpoint: '/wp-json/wc/store/v1/checkout/123',
    nonce: 'store-api-nonce',
    billingAddress: { first_name: '', last_name: '', address_1: '', city: '', state: '', postcode: '', country: '', email: '' },
    shippingAddress: { first_name: '', last_name: '', address_1: '', city: '', state: '', postcode: '', country: '' }
};
```
The controller posts to the existing order’s Store API endpoint. It sends
`payment_method` separately from `payment_data`, which contains the remaining
form fields and the widget marker. It excludes Woo’s form nonces and sends
the Store API nonce in the `Nonce` header when available. It reads the URL from
`payment_result.payment_details` or the redirect fallback. Never send this form
to cart checkout AJAX.

Before sending a Vipps request, it checks the same `terms-field` marker and
`terms` checkbox used by WooCommerce's native pay-for-order handler. Missing
terms are displayed using standard WooCommerce error-notice markup, and the page
scrolls to the notice. Once the controller takes over submission, recovery
depends on whether it already has a usable URL.

- Before a URL is available, a Store API error, missing URL or SDK setup failure
  releases the form and focuses the notice so the shopper can retry.
- A merchant return URL goes straight to the store. A payment URL opens the
  widget. If opening fails, the controller follows that payment URL once,
  even if the SDK both emits an error and rejects `open()`.
- Cancellation follows the supplied redirect when available. Closing without
  a redirect returns to the current order-pay page.

The controller never automatically resubmits an uncertain request.

## Loading and dependencies

The `vipps-classic-checkout` handle loads on classic checkout and pay-for-order,
including pay-for-order on shops whose main checkout uses Blocks. Its version
comes from `filemtime()` of its own script. The entry depends on the shared classic
controller, which loads `jquery`, `wc-checkout`, and the shared SDK runtime before
the customer submits.

## Checking the Checkout Block

Run `node tests/blocks-widget.js` for wallet and Recurring. In a browser, check
that validation failures leave the button usable. Close the desktop dialog
before entering a phone number and verify that checkout reloads once and allows
another payment method. On mobile, check that the app opens after the Store API
response and that returning to the store reaches the right order. A tab switch
alone should leave the original checkout intact.

If the amount shown before submission differs from the reservation, compare the
saved Woo order total with the amount sent by
[`epayment_initiate_payment()`](../api/VippsApi.class.php) first.
The [shipping VAT example](../operations/README.md#example-2-rounding-the-reservation)
shows why a difference of one øre can appear before the gateway runs.

## Checking the classic forms

Run `node tests/classic-widget.js` for both wallet and Recurring with simulated Woo responses and SDK events. In a browser, leave the terms unchecked and submit. Classic checkout should show Woo's validation notice. Pay-for-order checks the terms before sending its Store API request. Neither path should open the widget or log an invalid URL. Accept the terms and retry. Verify a single payment request and a single widget launch, then check closing the desktop dialog and returning from the mobile app.
