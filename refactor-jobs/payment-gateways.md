# Consider a Payment gateways module

This is an optional late job. Revisit it after checkout, the payment lifecycle, financial operations, and runtime settings have clear owners. At that point, judge whether the remaining shared WooCommerce adapter code warrants a common base class.

## Current layout

`WC_Gateway_Vipps` extends `WC_Payment_Gateway` and serves as both the wallet adapter and the base for `WC_Gateway_VippsCard`. Card inherits payment behavior and some settings from wallet. [Wallet gateway](../payment/WC_Gateway_Vipps.class.php) · [Card gateway](../payment/WC_Gateway_VippsCard.class.php)

## Candidate layout

Put three class files in `payment/gateways/`. An abstract gateway would extend `WC_Payment_Gateway` and own the WooCommerce adapter behavior common to both methods. The existing wallet and card classes would extend it and delegate to the modules that own payment processing and settings.

## Before deciding

Trace internal and third-party reliance on card being a subclass of wallet, including type checks, inherited methods, overrides, and settings fallback. Preserve gateway class names and IDs, singleton access, and hook behavior. Verify both checkout methods independently and together. If the remaining common code is small or the inheritance contract is still relied on, keep the existing hierarchy.
