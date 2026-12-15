# One-time WooCommerce gateways

| Method | WooCommerce ID | Class |
| --- | --- | --- |
| Wallet | `vipps` | [WC_Gateway_Vipps](WC_Gateway_Vipps.class.php) extends `WC_Payment_Gateway` |
| Card | `vipps_card` | [WC_Gateway_VippsCard](WC_Gateway_VippsCard.class.php) extends `WC_Gateway_Vipps` |

A change to a wallet method can affect card through inheritance. Start with the [card overrides](WC_Gateway_VippsCard.class.php#L50) when comparing the two. Recurring has its own gateway.

## Loading and registration

[Vipps::gateway()](../Vipps.class.php#L266) checks that WooCommerce is loaded and returns the wallet singleton. [WooCommerce registration](../Vipps.class.php#L2692) passes the wallet instance when available, falling back to its class name. It passes the card class name. Both classes expose `instance()`, but WooCommerce can construct a card object itself.

[Checkout Block registration](../Vipps.class.php#L2238) loads card first. The card file requires its wallet parent. [Single-product Express](../express/VippsExpress.class.php#L842) loads the wallet directly. Keep both load orders working.

The [wallet constructor](WC_Gateway_Vipps.class.php#L190) sets up settings migration, refund checks and order-status hooks. The [card constructor](WC_Gateway_VippsCard.class.php#L57) initializes its own settings and save hook without calling the wallet constructor. Both create a [VippsApi](../api/README.md) client using the current gateway object.

## Where to investigate

- **Missing payment method.** Check [wallet availability](WC_Gateway_Vipps.class.php#L1700) and `woo_vipps_is_available`, or [card availability](WC_Gateway_VippsCard.class.php#L77) and `woo_vipps_card_payment_is_available`. Card calls WooCommerce's base availability check and excludes test mode. See the [subscription review](../../refactor/refactor-jobs/subscription-availability.md) for cart-specific behavior.
- **Unexpected settings.** [Card option lookup](WC_Gateway_VippsCard.class.php#L98) uses its own form fields for `enabled` and `description`. Other keys go to the wallet singleton. Adding a card field changes which gateway supplies that value. Card saves through WooCommerce's base method. The [wallet save path](WC_Gateway_Vipps.class.php#L2668) has additional side effects.
- **Starting or retrying payment.** Trace the [checkout adapter](../checkout/README.md) to [process_payment()](WC_Gateway_Vipps.class.php#L1761). Both methods delegate to [payment lifecycle](../lifecycle/README.md), whose signatures accept the wallet class and therefore also its card subclass.
- **Capture, refund or cancellation.** Start with the wallet constructor's hooks, [process_refund()](WC_Gateway_Vipps.class.php#L916) and [maybe_capture_payment()](WC_Gateway_Vipps.class.php#L1767). See the [operations job](../../refactor/refactor-jobs/payment-operations.md) before moving these responsibilities.

## Regression checks

Run the [CLI suites](../../tests) separately. Verify both class load orders and the card option fallback. Check wallet checkout, pay-for-order and Express. For card, verify its absence in test mode and use a live-capable environment to check availability and redirect. The [hierarchy review](../../refactor/refactor-jobs/payment-gateways.md) remains a separate decision.
