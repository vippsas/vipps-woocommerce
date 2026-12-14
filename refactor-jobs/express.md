# Extract Express checkout

## Before

Express entry points and shipping quotes live in `Vipps`. The gateway creates the partial order, saves session information, registers the shipping REST endpoint, and applies shipping and customer data. The callback session handler gets the order ID from global `$Vipps`. [Express entry point](../payment/Vipps.class.php#L4089) · [Partial order and session writer](../payment/gateways/WC_Gateway_Vipps.class.php#L3224) · [Session handler](../payment/VippsCallbackSessionHandler.class.php)

## After

`payment/express/` owns eligibility and confirmation, anonymous partial-order creation, shipping quotes and rate selection, and finalization of customer and shipping details. Keep the callback session handler with the restoration code that rebuilds the WooCommerce customer and cart. Map all writers and readers of `_vipps_sessiondata` before relocating them, including the gateway's payment-start writer.

Express calls the one-time payment entry point to initiate payment. Hosted Checkout can depend on the Express session and shipping helpers during the transition. Express can run with hosted Checkout absent. Keep established methods and routes callable from their current entry points while moving the behavior.

Preserve the dedicated synchronous REST request for background shipping finalization and the single reliable recovery of the order's saved session. The [finalization and reconciliation job](express-finalization.md) is a follow-on after this extraction.

## Verify

Cover a guest and a signed-in shopper, shippable and non-shippable products, applying a saved rate with its tax and pickup details, and completion after customer return and in the background. Check shipping totals against the authorization, customer details before confirmation, and the absence of duplicate shipping lines if more than one reconciliation path runs.
