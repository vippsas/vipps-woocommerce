# Isolate hosted Vipps Checkout before retirement

The [hosted Vipps Checkout module](../../payment/vipps_checkout/README.md) now contains the controller, shipping classes and both hosted scripts. This gives us time to verify the move against a working hosted flow before deactivation at **00:00 CEST on 30 April 2027**. The WooCommerce payment adapters have their own home in `payment/checkout/`.

## Before

The hosted controller and shipping method classes lived at the root of `payment/`. The bootstrap loads them conditionally, and hosted routes and settings also reach into the main payment classes. The hosted scripts lived in `payment/assets/js/`.

## After extraction and before the cutoff

1. Payment retains both conditional loads. The controller registers its hooks at startup and shipping classes load during `woocommerce_shipping_init`. Class names, shipping IDs, hooks, routes, shortcode and script handles are unchanged. [Controller](../../payment/vipps_checkout/VippsCheckout.class.php) · [Shipping methods](../../payment/vipps_checkout/VippsCheckoutShippingMethods.php) · [Bootstrap](../../payment/payment.php)
2. Leave mixed widget styles in `payment/assets/css/vipps.css` until stylesheet loading is reviewed or hosted Checkout is retired. Hosted Checkout can call into Express for order session and shipping behavior. Keep Express usable with the hosted module absent.
3. Verify a hosted purchase while the service still works, then verify wallet and Express with hosted Checkout disabled. Ship the cutoff guard and redirect before deactivation. Keep the redirect reachable after the hosted module is removed. [Cutoff behavior and checks](../refactor.md#hosted-checkout-cutoff-and-fallback)

## After the cutoff

The cutoff stops new sessions. Orders with `_vipps_checkout_session` still take the hosted branch in `get_payment_details()`. Retain that read path while existing orders need it and confirm how long the provider will serve it. Before removing it, exercise these cases with the hosted endpoint unavailable. [Details lookup](../../payment/gateways/WC_Gateway_Vipps.class.php#L2119)

- On a populated order with a finalized ePayment attempt and a stored hosted session ID, open transaction details and verify capture and refund from the order screen where eligible.
- On a historical bank transfer, verify that the order still shows its payment method and the gateway refund remains unavailable. An existing order or fixture is enough for this check. [Refund eligibility](../../payment/gateways/WC_Gateway_Vipps.class.php#L761)
- On an order authorized remotely but missing local customer or shipping details, establish what can be recovered and what requires merchant follow-up.

Everyday manages the corresponding Recurring cutoff, including direct visits to its hosted shortcode with a subscription cart. [Recurring page override](../../recurring/includes/wc-vipps-recurring-checkout.php#L549) · [Shortcode session creation](../../recurring/includes/wc-vipps-recurring-checkout.php#L669)

When removing hosted Checkout, check external callers of the public `WC_Gateway_Vipps::check_payment_status()` method. Remove it and its lifecycle implementation together with the [last internal caller](../../payment/vipps_checkout/VippsCheckout.class.php#L714). Keep `VippsPaymentLifecycle::get_payment_status()` for reading stored status.

In a simulated successful Finnish bank transfer, poll normalization produced `SALE` while the delayed worker supplied a top-level `AUTHORIZED` that took precedence over the nested `SALE`. No merchant issue has been reported. The gateway separately checks `_vipps_api = banktransfer` before making capture, cancellation or refund requests. Retain support for existing orders when reviewing status normalization after retirement.

Review removal of the old Kustom/Klarna adapter as a separate compatibility change.
