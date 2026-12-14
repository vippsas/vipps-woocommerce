# Move dismissible banners into admin

## Before

`Vipps` loaded the root-level banner class during admin initialization. The class renders Login with Vipps and Kustom transition notices, and an AJAX handler stores dismissals. The general admin script sends the dismissal request. [Banner class](../../payment/admin/banners/VippsDismissibleAdminBanners.class.php) · [Admin dismissal script](../../payment/admin/js/admin.js#L387)

## After

See the [module README](../../payment/admin/banners/README.md) for the current entry points and dependencies.

`payment/admin/banners/` contains banner registration, rendering, and dismissal, with a short README. The first move keeps the current behavior, including the `vipps_dismiss_notice` action, dismissal keys, the `_vipps_dismissed_notices` option, and logo resolution. Place this module beside `payment/admin/settings/`.

The broader banner rewrite is deferred. Decide how long the Kustom transition notice should survive independently of moving or retiring hosted Checkout code.

## Verify

Check who sees each existing banner, whether logos load, and whether a previously dismissed banner stays dismissed after the move. Dismiss a visible banner and check that a reload preserves the result.
