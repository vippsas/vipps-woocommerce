# Review payment availability for WooCommerce Subscriptions

Future job. Keep the current decisions intact while splitting the [compatibility module](compatibility.md).

## Before

- The [wallet gateway](../../payment/gateways/WC_Gateway_Vipps.class.php#L1771) applies `woo_vipps_is_available` after its standard checks. [Payment compatibility](../../payment/compatibility/README.md#other-integrations) registers its callback immediately at priority 10 with two arguments. An unavailable gateway stays unavailable. When `WC_Subscriptions_Cart` exists, the callback checks the cart, renewals and products on the order being paid, then offers `woo_vipps_support_subscription_cart` a chance to override the result. This last filter also runs for ordinary carts.
- [Card](../../payment/gateways/WC_Gateway_VippsCard.class.php#L77) uses `woo_vipps_card_payment_is_available` instead. Verify what WooCommerce Subscriptions itself excludes before concluding that a payment method is offered incorrectly.
- All Products for WooCommerce Subscriptions adds a separate choice on ordinary products. Payment checks the selected scheme through `WCS_ATT_Cart` for Express and hosted Vipps Checkout. These two cart filters register on `after_setup_theme` at priority 10.
- [Recurring](../../recurring/includes/wc-gateway-vipps-recurring.php#L1090) has its own availability checks. A merchant can use WooCommerce Subscriptions without enabling Vipps Recurring.

## After

Document which payment methods should be offered for each purchase type and which component enforces each rule. Keep one-time eligibility effective independently of Recurring. Agree any changes to Recurring with Everyday. Share a check only where the decisions actually match.

## Verify

1. Record the methods offered in classic and block checkout for an ordinary cart, a subscription, a mixed cart and a renewal. Compare the same All Products item purchased once and on a subscription scheme.
2. Check pay-for-order with an empty cart and with an unrelated cart. Record whether the order or the current cart determines availability.
3. Compare Recurring enabled and disabled. Check Express and, while supported, hosted Checkout separately. Account for card being unavailable in test mode.
4. Verify the merchant override and the early exit for an already unavailable wallet. Check an ordinary purchase with both subscription extensions absent.
