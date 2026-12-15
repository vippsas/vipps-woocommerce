# Dismissible admin banners

[Vipps::admin_init()](../../Vipps.class.php#L442) loads [VippsDismissibleAdminBanners](VippsDismissibleAdminBanners.class.php#L62) and calls `add()`. The AJAX handler registers even when the store is unconfigured. Rendering requires `woo-vipps-configured` and an undismissed key.

| Notice | Key | Additional conditions |
| --- | --- | --- |
| [Login with Vipps](VippsDismissibleAdminBanners.class.php#L84) | `vippslogin01` | Requires `get_plugins()`. An installed Login with Vipps plugin automatically records a dismissal, even when inactive. |
| [Kustom transition](VippsDismissibleAdminBanners.class.php#L117) | `vippskustom01` | Requires the hosted `VippsCheckout` class and the gateway setting `vipps_checkout_enabled` set to `yes`. The [Kustom payment adapter](../../compatibility/README.md) has separate activation rules. |

Both notices use `VippsBrandImages::payment_banner_logo()` from [shared branding](../../../shared/branding/VippsBrandImages.class.php) and [admin notice styles](../css/admin.css#L34).

## Dismissal is shared across the site

[Admin JavaScript](../js/admin.js#L381) reads the notice's `data-key` and posts `vipps_dismiss_notice` with `VippsConfig.vippssecnonce` in `vipps_sec`. The [AJAX handler](VippsDismissibleAdminBanners.class.php#L69) records a timestamp under that key in the site option `_vipps_dismissed_notices` and flushes the cache. [Vipps::add_vipps_admin_notice()](../../Vipps.class.php#L1013) also uses this mechanism for keyed notices. Keep existing keys stable to avoid showing previously dismissed notices again.

## Checks

Check both notices and logos on a configured store with the relevant conditions. Dismiss one, reload and confirm the other is unaffected. Check an existing dismissal and the automatic Login dismissal. Review Kustom notice retirement separately from the [banner rewrite](../../../refactor/refactor-jobs/admin-banners.md).
