# Give QR code management its own module

## Before

`payment.php` loaded the root-level QR controller. The controller registers the `vipps_qr_code` post type and admin pages, tracks local metadata, and uses `VippsApi` to synchronize with Vipps. Registration depends on store configuration and the `woo_vipps_support_qr_codes` filter. [QR controller](../../payment/admin/qr-codes/VippsQRCodeController.class.php#L45) · [Remote QR methods](../../payment/api/VippsApi.class.php#L1285)

## After

See the [module README](../../payment/admin/qr-codes/README.md) for the current entry points and dependencies.

`payment/admin/qr-codes/` contains the controller, screen-specific JavaScript and CSS, and its README. The controller keeps ownership of post records, admin presentation, and synchronization. The API client remains responsible for remote transport. Preserve the post type, metadata, capabilities, admin action names, and filter. Document how local posts correspond to remote QR codes.

## Verify

Check the submenu and existing records after relocation. Exercise creation or updates and synchronization in an appropriate test environment, including trash and restore if the moved hooks cover them. Check that the existing filter still suppresses registration.
