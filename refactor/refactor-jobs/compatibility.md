# Isolate theme and plugin compatibility

## Before

`woo-vipps-compatibility.php` registered workarounds for third-party themes and plugins and loaded the old Kustom/Klarna adapter. Some related decisions still live in the payment classes, including a `KCO` check when choosing the default payment method. [Current loader](../../payment/compatibility/VippsCompatibility.class.php) · [Kustom/Klarna adapter](../../payment/compatibility/VippsKCSupport.class.php)

## After

`payment/compatibility/` owns third-party adapters and workaround registration. The [module README](../../payment/compatibility/README.md) maps each integration to its activation conditions and hooks. Move scattered third-party checks as their purpose and dependencies become clear.

The native Kustom payment window is the transition point for reviewing removal of the old adapter. Inventory the loader, iframe hooks, and default gateway behavior independently. Coordinate the separate retirement notice with the [admin banners job](admin-banners.md).

## Conditional loading

Payment loads `VippsCompatibility.class.php` at startup. The loader checks extensions explicitly at the original `after_setup_theme` priorities, 10 and 20. Each adapter lives in its own file. Kustom retains `init()`.

Express now starts through REST. YITH Name Your Price and Snap Pixel use the cart and single-product startup actions respectively. The Smart Coupons workaround and its three global callbacks were retired because Express no longer needs to override `wp_doing_ajax` during order item creation.

The wallet availability filter registers immediately and checks for WooCommerce Subscriptions when the filter runs. Review [subscription availability](subscription-availability.md) separately after extraction.

## Verify

For a relocation, check that each affected integration still loads under the same conditions and that a shop without that integration still starts normally. For Kustom removal, verify the native Vipps payment path and agree on which old hooks and conditions can be retired.
