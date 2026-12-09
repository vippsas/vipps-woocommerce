# Isolate theme and plugin compatibility

## Before

`woo-vipps-compatibility.php` registers workarounds for third-party themes and plugins and loads the old Kustom/Klarna adapter. Some related decisions still live in the payment classes, including a `KCO` check when choosing the default payment method. [Compatibility file](../payment/woo-vipps-compatibility.php) · [Kustom/Klarna adapter](../payment/VippsKCSupport.class.php)

## After

`payment/compatibility/` owns third-party adapters and workaround registration. Start with the existing compatibility file and a README. Describe each workaround's trigger, the behavior it protects, and the hooks it uses. Move scattered third-party checks as their purpose and dependencies become clear.

The native Kustom payment window is the transition point for reviewing removal of the old adapter. Inventory the loader, iframe hooks, and default gateway behavior independently. Coordinate the separate retirement notice with the [admin banners job](admin-banners.md).

## Verify

For a relocation, check that each affected integration still loads under the same conditions and that a shop without that integration still starts normally. For Kustom removal, verify the native Vipps payment path and agree on which old hooks and conditions can be retired.
