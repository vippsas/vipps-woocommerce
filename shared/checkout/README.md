# Shared WooCommerce checkout

This module shares browser code between one-time payments and Recurring. Start with the controller that submitted the order if the URL is missing. Start with [the runtime](js/checkout-runtime.js) if several methods show the same problem with a dialog, spinner or return from browser history.

## Who starts payment?

| Flow | Where the payment URL comes from | When the SDK opens |
| --- | --- | --- |
| Wallet and Recurring in the Checkout Block | [Blocks controller](js/blocks-payment-controller.js) and Woo’s Store API success event | After Woo returns a payment or agreement URL. For an already successful payment, Woo follows the merchant return URL. |
| Classic checkout and pay-for-order | [Classic controller](js/classic-checkout-controller.js) submits the checkout form or requests payment for an existing order | After Woo returns a payment URL. Validation errors stay on the form. |
| [One-time Express](../../payment/express/js/express-checkout.js) | Payment’s Express REST routes | After any confirmation and a successful URL response. |
| [Recurring Express](../../recurring/assets/js/vipps-recurring-express.js) | Recurring’s own REST routes | Recurring calls `trigger.open()` first. The SDK then calls the resolver, which requests the URL and waits for any confirmation. Closing can leave an agreement available to resume. |
| Card | Woo’s gateway redirect | The card adapter leaves navigation to Woo. |

An Express button in a block still follows its own Express flow. For the Store API bridge, checkout validation and redirect handling see [Payment’s checkout guide](../../payment/checkout/README.md).

## Registration and dependencies

The [Blocks payment controller](js/blocks-payment-controller.js) exposes `registerVippsWidgetPaymentMethod(settings, method, filters)`. It registers the WooCommerce payment method, coordinates checkout submission, and hands the payment URL to the Vipps Widget SDK.

`VippsCheckoutAssets::register_blocks_payment_controller()` registers and returns the `vipps-blocks-payment-controller` WordPress handle. Wallet and Recurring request it from their own adapters, including when WooCommerce asks for handles before `wp_enqueue_scripts`. [Asset registration](VippsCheckoutAssets.class.php)

- Wallet keeps `wc-payment-method-vipps`. Its entry script reads `vipps_data` and calls the controller. [Wallet entry](../../payment/checkout/js/wc-payment-method-vipps.js)
- Recurring keeps `wc-payment-method-vipps_recurring`. Its entry script supplies recurring settings and filter names. It loads the shared controller independently of the wallet entry. [Recurring entry](../../recurring/assets/js/vipps-recurring-payment-method-block.js)
- Card keeps its own Blocks adapter and WooCommerce redirect behavior. [Card adapter](../../payment/checkout/VippsCard.class.php)

The [classic controller](js/classic-checkout-controller.js) owns WooCommerce's classic checkout and pay-for-order submission and SDK handoff. It accepts method IDs and an optional button binder. Both forms wait for a payment URL before opening the SDK. See [classic checkout](../../payment/checkout/README.md#classic-shortcode-checkout) and [pay-for-order](../../payment/checkout/README.md#pay-for-order) for validation and retry behaviour. The `vipps-classic-checkout` entry keeps the wallet's branded button and reads `VippsClassicCheckoutMethods`, which Recurring can extend. [Wallet classic entry](../../payment/checkout/js/vipps-classic-checkout.js)

| Script handle | Purpose |
| --- | --- |
| `vipps-checkout-config` | Prints the existing `VippsConfig` and `VippsLocale` globals. Card Blocks, the order-status checker, and hosted Checkout use it directly. |
| `vipps-checkout-runtime` | Loads the [shared runtime](js/checkout-runtime.js) after configuration and the Widget SDK. It owns the SDK host, dialogs, validation, overlays, and handoff helper, and is used by Blocks, both classic forms and both Express flows. |
| `vipps-widget-sdk` | Loads the remote Widget SDK after the bundled button component. PHP adds `data-vipps-widget-sdk` to its script tag. |
| `vipps-express-checkout` | Loads [`express-checkout.js`](../../payment/express/js/express-checkout.js) after the runtime and starts one-time Express. It is enqueued when the gateway offers Express. Purchase landing pages also declare it explicitly so older links can reach the existing unavailable-checkout response. |
| `vipps-gw` | Transitional backwards-compatibility alias for the former single gateway script handle. An explicit request loads Express, the runtime, and configuration. The plugin's own scripts use the specific handles above. |

Use the specific handles for new code. Reassess the alias once compatibility with older integrations has been checked.

The [shared checkout stylesheet](css/checkout.css) contains the dialog, spinner, handoff overlay, classic submit button, and theme fixes used by checkout. Payment's existing `vipps-gw` style and Recurring's checkout style both depend on `vipps-checkout-styles`. Recurring's spinner color overrides load after the shared rules.

The Widget SDK gets its web component through the [shared button module](../button/README.md). Payment calls the shared SDK registrar on `wp_loaded` and passes the modification time of `payment/express/js/express-checkout.js` as the cache key, so local edits invalidate the cached SDK script during development.

## Frontend configuration and translations

[VippsCheckoutConfig](VippsCheckoutConfig.class.php) publishes the two globals on the `vipps-checkout-config` handle. [Payment](../../payment/Vipps.class.php) supplies the defaults and calls the publisher from its existing `wp_enqueue_scripts` path.

| PHP filter | Receives and returns |
| --- | --- |
| `woo_vipps_checkout_config` | The associative array published as `VippsConfig`. |
| `woo_vipps_checkout_locale` | The associative array of translated strings published as `VippsLocale`. |

Register callbacks before Payment's `wp_enqueue_scripts` callback runs, for example during plugin initialization. Each callback receives the array returned by the previous callback and should return the full array with its changes. Standard WordPress filter priority determines the order. If two callbacks write the same key, the last value returned is published.

These globals are shared by all checkout methods on the page. Keep gateway-specific values in the relevant method's settings, especially when Payment and Recurring have different countries or branding. The separate `vipps-admin` localization keeps its existing payload and bypasses the frontend filters.

## Tracing a Checkout Block submission

Each call to [`registerVippsWidgetPaymentMethod()`](js/blocks-payment-controller.js) keeps a separate `submitting` flag for that payment method. Woo mounts the submit button and the description (`Content`) separately. The button starts an attempt, but the description subscribes to the Woo events that finish it. Keep those subscriptions when changing the description.

| Symptom | Where to look |
| --- | --- |
| Button remains busy | `VippsCheckoutPlaceOrderButton` checks Woo’s processing and redirect flags as well as local state. `setSubmitting(true)` locks the method before calling Woo. Check that `onCheckoutSuccess` or `onCheckoutFail` runs for the submission. |
| Wallet works but Recurring gets no URL | `getVippsCheckoutPaymentUrl()` accepts both wallet payment details and Woo’s redirect. The [wallet bridge](../../payment/checkout/VippsStoreApiPaymentBridge.class.php) handles only `vipps`. The [Recurring gateway](../../recurring/includes/wc-gateway-vipps-recurring.php) returns the agreement URL in `redirect`. Preserve the redirect fallback. |
| Woo navigates away from the widget | Check which method set `submitting` and the [empty redirect returned by the success observer](../../payment/checkout/README.md#why-the-empty-redirect-is-required). A merchant return URL takes precedence for a payment that already succeeded. |
| An Express customization affects both gateways | The [Recurring entry](../../recurring/assets/js/vipps-recurring-payment-method-block.js) remaps the description, label and ordinary payment visibility filters. Both methods still use `woo_vipps_checkout_block_express_button` and `woo_vipps_checkout_block_show_express_checkout`. Check the method settings passed to the filter. |

## One host, separate payment attempts

`ensureVippsWidgetHostStarted()` starts the desktop host once per page. It checks for `window.vipps.host` and sets `window.__vippsWidgetHostStarted` after calling `start()`. If the SDK is absent the flag stays unset, so another caller can try later. The runtime does not poll for the SDK.

Starting a host does not open payment. Each controller supplies a URL resolver and owns the trigger events for its attempt. The host presents the SDK dialog. Keep the backdrop focus workaround scoped to the open `#vipps-trigger-dialog`. It prevents default pointer, mouse and context-menu behaviour on the backdrop without handling clicks inside the payment frame.

### Express confirmation

The confirmation form belongs to the plugin. `createVippsMobilepayDialog()` creates a new dialog for each caller. One-time Express builds its dialog at script initialization using the shared brand settings. Recurring waits for the first confirmation request and supplies its own brand, country and dialog ID. Each controller supplies the form content and decides what confirmation or dismissal does.

`createVippsConfirmationValidation()` checks the terms checkbox when present and asks the browser to validate the form. Both Express callers pass the result, form and current attempt to `vippsValidateExpressCheckoutForm`. Its return value determines whether submission continues. An extension adding a requirement should preserve an existing failure.

## Why a spinner or button stays locked

`setVippsPaymentBusy(busy, owner)` tracks owners in a set. The first request creates or reuses `.vippsoverlay`. [Checkout CSS](css/checkout.css) displays it while the runtime sets `body.processing`. A second call with the same owner does not create a second claim. Release with the same key.

- For a spinner that never clears, trace `express`, `recurring-express`, `classic-checkout`, `order-pay` or the method-specific Blocks key such as `vipps-checkout-block`.
- For a success message that stays on screen, check the destination and the SDK success handler. `showVippsSuccessRedirectOverlay()` takes a separate owner such as `classic-redirect` so releasing the submission spinner leaves the page covered until navigation.
- If the spinner is gone but the form remains disabled, check the controller’s attempt. Classic checkout keeps fields locked while the widget is open. A spinner alone tells you nothing about payment status.

## Returning to a page that started payment

When the SDK supplies a return URL, `vippsParentRedirectUrl()` adds `pw=1` to identify the parent window. Each controller decides where to go if the URL is missing. See [the iframe workaround](../../payment/checkout/README.md#sdk-lifecycle-and-recovery).

A shopper can switch to the app and return in another browser. Going back to the original page may reveal an old dialog or disabled controls. A handoff marker records that a payment URL was available for navigation. It cannot tell us whether the shopper paid, restore a Woo cart or communicate with another browser.

| Flow | Where to look for stale page handling |
| --- | --- |
| One-time Express | `createVippsPaymentHandoff()` uses `vippsPaymentHandoff`. Express also reloads a persisted page after SDK success if no marker survives. |
| Recurring Express | The same helper uses `vippsRecurringExpressHandoff`. Recurring separately reloads a persisted page with an active attempt. Its `vippsRecurringExpressAttempt` ID is used to resume a request. |
| Blocks | `createVippsPaymentHandoff()` uses a separate marker per method, e.g. `vippsCheckoutPaymentHandoff`. Closing the widget after URL delivery without a redirect can also reload checkout so Woo accepts another submission. |
| Classic and pay-for-order | The classic controller checks in-memory state on a persisted `pageshow`. Classic reloads for an active attempt or prior handoff. Order-pay reloads in the leaving phase. |

The shared helper stores only `createdAt` and `refreshedPaths` in `sessionStorage`. The default lifetime is 30 minutes. On a history restore (`pageshow.persisted` or navigation type `back_forward`), it records the current pathname in `refreshedPaths` before reloading. If writing the guard fails, the helper skips the reload to avoid a loop. Switching tabs alone does not trigger a reload.

For example, going Back to the cart can trigger one refresh for that path. The helper’s own reload normally arrives as a fresh page load, which clears the whole marker, including `refreshedPaths`. A second Back navigation then has no marker to act on unless another handoff has occurred. The path guard matters while the marker still exists.

One-time Express keeps its own attempt locked after the spinner stops. If a second click starts another purchase, check `begin()` and `clearAttempt()` in the Express controller. Clearing the history marker does not unlock a button or empty the shopper’s cart. See [cart management after an app switch](../../refactor/refactor-jobs/express-original-cart.md).

## Checks

Run `node tests/blocks-widget.js`, `node tests/checkout-runtime.js`, `node tests/express-widget.js` and `node tests/classic-widget.js` from the plugin root. These cover the shared runtime and simulate Woo and SDK events. Verify real browser behaviour with wallet only, Recurring only and both enabled.

1. On a page with both methods, check that each registers once and both use one desktop host. Cancel one attempt and start another. Verify that the spinner clears and the second method can submit.
2. Leave terms unchecked, correct the form and retry. Check for a single payment request on the successful submission. Verify card checkout still follows Woo’s redirect.
3. Switch tabs during payment, then return. The original page should stay in place. Separately, navigate back through browser history and check that a stale page refreshes without reopening payment or looping.
