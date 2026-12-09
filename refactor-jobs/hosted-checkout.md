# Isolate hosted Vipps Checkout before retirement

Extract hosted Vipps Checkout into `payment/vipps_checkout/` while the service is still active. This gives us time to verify the move against a working hosted flow before deactivation at **00:00 CEST on 30 April 2027**. The WooCommerce payment adapters have their own home in `payment/checkout/`.

## Before

The hosted controller and shipping method classes live at the root of `payment/`. The bootstrap loads them conditionally, and hosted routes and settings also reach into the main payment classes. The hosted scripts live in `payment/js/`.

## After extraction and before the cutoff

1. Move the hosted controller, its shipping method classes, and feature-specific registration and glue into the module. Keep the existing classes, shipping method IDs, hooks, routes, shortcode, and script handles stable. Update relative asset paths when moving files. [Controller](../payment/VippsCheckout.class.php) · [Shipping methods](../payment/VippsCheckoutShippingMethods.php) · [Bootstrap](../payment/payment.php)
2. Give the module a README that maps page replacement, session start and polling, callbacks, shipping, assets, and its dependencies. Hosted Checkout can call into Express for order session and shipping behavior. Keep Express usable with the hosted module absent.
3. Verify a hosted purchase while the service still works, then verify wallet and Express with hosted Checkout disabled. Ship the cutoff guard and redirect before deactivation. Keep the redirect reachable after the hosted module is removed. [Cutoff behavior and checks](../refactor.md#hosted-checkout-cutoff-and-fallback)

## After the cutoff

Remove retired hosted code after deciding how to handle unfinished orders and checking that finalized orders remain manageable through ePayment. Review removal of the old Kustom/Klarna adapter as a separate compatibility change.
