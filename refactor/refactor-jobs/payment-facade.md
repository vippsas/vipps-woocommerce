# Keep the payment façade and simplify startup

## Before

`payment.php` creates global `$Vipps` and starts several features. `Vipps` registers hooks, exposes helpers, and looks up the gateway. WooCommerce can also construct gateway objects, whose constructors currently register payment and feature hooks. The two classes call into each other. [Bootstrap](../../payment/payment.php) · [Public singleton and hooks](../../payment/Vipps.class.php) · [Gateway constructor](../../payment/gateways/WC_Gateway_Vipps.class.php#L206)

## After

`payment.php` loads the payment modules and keeps the existing global `$Vipps` and `Vipps::instance()`. `Vipps` exposes the established payment interface, including `log()`, and delegates implementation to the feature owners. Wallet and card remain WooCommerce gateway adapters and expose their established methods. Each module registers its own hooks at the required time. Internal modules call the owner of a dependency directly.

Make this change incrementally with each extraction. Trace WooCommerce construction and singleton lookup before moving constructor hooks. Keep callable identities where integrations use them, including hooks that third parties remove by callback. Revisit a shared public façade if a cross-gateway need emerges.

## Review internal calls after the extractions

Keep the public entry points. Inside Payment, call the method that owns the work directly unless the intermediate call supplies behaviour the caller needs.

Start with [payment reconciliation](../../payment/lifecycle/VippsPaymentLifecycle.class.php). Both the callback worker and periodic check call `$gateway->set_order_status_by_payment_details()`. The [gateway method](../../payment/gateways/WC_Gateway_Vipps.class.php) immediately delegates back to the same lifecycle class. Check whether dispatch through a gateway subclass matters before making those internal calls direct. The [callback test](../../tests/payment-callback-attempt.php) currently substitutes this gateway method. Keep coverage of stale attempts and [the public gateway entry point](../../tests/payment-reconciliation.php).

Review the other delegating methods by caller. Separate external calls, registered hook callbacks and intentional subclass overrides from internal calls that simply pass arguments through. Document any necessary detour where a future reader might otherwise remove it.

## Verify

Exercise startup in storefront, admin, and scheduled contexts where the change applies. Check activation and deactivation hooks, wallet and card registration, access through global and singleton entry points, and that moved hooks still execute at the same priority and frequency. Confirm bundled Recurring loading and coexistence with the older standalone plugin where bootstrap is touched.
