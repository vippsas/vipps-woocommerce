# One-time WooCommerce gateways

| Method | WooCommerce ID | Class |
| --- | --- | --- |
| Wallet | `vipps` | [WC_Gateway_Vipps](WC_Gateway_Vipps.class.php) extends `WC_Payment_Gateway` |
| Card | `vipps_card` | [WC_Gateway_VippsCard](WC_Gateway_VippsCard.class.php) extends `WC_Gateway_Vipps` |

A change to a wallet method can affect card through inheritance. Start with the [card overrides](WC_Gateway_VippsCard.class.php#L50) when comparing the two. Recurring has its own gateway.

## Merchant selection and webhooks

[`get_keyset()`](WC_Gateway_Vipps.class.php#L389) indexes complete live and test credentials by MSN in either mode. Each entry identifies the API environment. [`get_merchant_serial()`](WC_Gateway_Vipps.class.php#L381) selects the default merchant for new payments and the settings connection check. Existing payments use the [MSN saved with their reference](../../refactor/refactor-jobs/payment-attempt-msn.md).

Webhook maintenance covers both merchants. A failed lookup leaves that merchant's subscriptions alone. Duplicate cleanup applies only to the MSN that returned the webhook ID. The local signing secrets in `_woo_vipps_webhooks` are separate from the credential cache in `_vipps_keyset`. Run [the keyset checks](../../tests/payment-keyset.php) to exercise both environments with a simulated API.

The [admin order badge](../Vipps.class.php#L1128) identifies Vipps test payments only on the individual order details screen. The orders overview omits the badge because some older test orders cannot be identified. It reads the recorded MSN from the order and checks its keyset entry. The current store mode is irrelevant. An older order without an MSN or an order whose merchant is no longer configured has no badge.

## Loading and registration

[Vipps::gateway()](../Vipps.class.php#L266) checks that WooCommerce is loaded and returns the wallet singleton. [WooCommerce registration](../Vipps.class.php#L2628) passes the wallet instance when available, falling back to its class name. It passes the card class name. Both classes expose `instance()`, but WooCommerce can construct a card object itself.

[Checkout Block registration](../Vipps.class.php#L2200) loads card first. The card file requires its wallet parent. [Single-product Express](../express/VippsExpress.class.php#L935) loads the wallet directly. Keep both load orders working.

The [wallet constructor](WC_Gateway_Vipps.class.php#L190) sets up settings migration, refund checks and order-status hooks. The [card constructor](WC_Gateway_VippsCard.class.php#L57) initializes its own settings and save hook without calling the wallet constructor. Both create a [VippsApi](../api/README.md) client using the current gateway object.

## Where to investigate

- **Missing payment method.** Check [wallet availability](WC_Gateway_Vipps.class.php#L1765) and `woo_vipps_is_available`, or [card availability](WC_Gateway_VippsCard.class.php#L77) and `woo_vipps_card_payment_is_available`. Card calls WooCommerce's base availability check and excludes test mode. See the [subscription review](../../refactor/refactor-jobs/subscription-availability.md) for cart-specific behavior.
- **Unexpected settings.** [Card option lookup](WC_Gateway_VippsCard.class.php#L98) uses its own form fields for `enabled` and `description`. Other keys go to the wallet singleton. Adding a card field changes which gateway supplies that value. Card saves through WooCommerce's base method. The [wallet save path](WC_Gateway_Vipps.class.php#L2729) has additional side effects.
- **Starting or retrying payment.** Trace the [checkout adapter](../checkout/README.md) to [process_payment()](WC_Gateway_Vipps.class.php#L1826). Both gateways delegate to [payment lifecycle](../lifecycle/README.md), whose signatures accept the wallet class and therefore also its card subclass.
- **Capture, refund or cancellation.** Start with the wallet constructor's hooks, [process_refund()](WC_Gateway_Vipps.class.php#L977) and [maybe_capture_payment()](WC_Gateway_Vipps.class.php#L1837). Follow the [capture entry points](../operations/README.md#capture-entry-points) for balance refreshes and amount calculations. For a remaining reservation, follow [the release decision](../operations/README.md#releasing-the-remaining-reservation).

## Regression checks

Run the [CLI suites](../../tests) separately. Verify both class load orders and the card option fallback. Check wallet checkout, pay-for-order and Express. For card, verify its absence in test mode and use a live-capable environment to check availability and redirect. The [hierarchy review](../../refactor/refactor-jobs/payment-gateways.md) remains a separate decision.
