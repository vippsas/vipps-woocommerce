# Payment gateways and the optional common parent

## Relocation

The [gateways module](../../payment/gateways/README.md) now holds the [wallet](../../payment/gateways/WC_Gateway_Vipps.class.php) and [card](../../payment/gateways/WC_Gateway_VippsCard.class.php) classes previously at the root of Payment. Registration stays in `Vipps`. The move preserves class names, gateway IDs, singleton access, hook registration and settings fallback.

## Later decision

Revisit the hierarchy after financial operations, Express and runtime settings have clear owners. If enough common WooCommerce adapter behavior remains, consider an abstract class extending `WC_Payment_Gateway` with wallet and card as siblings.

Today card extends wallet. [Lifecycle methods](../../payment/lifecycle/VippsPaymentLifecycle.class.php#L29) explicitly accept `WC_Gateway_Vipps`. Making card a sibling would break those calls unless the parameter types change. Trace third-party type checks and inherited methods too. Account for the separate constructors and the difference between registering an instance and registering a class name.

Keep the current hierarchy if the common behavior is small or integrations still depend on that relationship. Verify each method separately and both together before changing it.
