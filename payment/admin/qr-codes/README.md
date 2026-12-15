# Merchant QR codes

[Payment startup](../../payment.php#L52) loads [VippsQRCodeController](VippsQRCodeController.class.php#L45). Registration requires `woo-vipps-configured` and a truthy `woo_vipps_support_qr_codes` filter. Keep `init` available outside admin. It registers the non-public, REST-enabled `vipps_qr_code` post type and the metadata, trash, delete and restore hooks.

## From a local post to a merchant redirect

1. [save_post()](VippsQRCodeController.class.php#L394) records the destination type in `_vipps_qr_urltype` and the product or page ID in `_vipps_qr_pid`. It resolves a permalink or accepts a literal URL. **Write `_vipps_qr_url` last.** Its metadata filter starts synchronization before WordPress stores the URL.
2. [synch_url()](VippsQRCodeController.class.php#L484) uses `_vipps_qr_id` to identify the remote redirect. New IDs default to the gateway prefix, `-qr-` and the post slug, filtered by `woo_vipps_qr_id`. Imported posts retain the remote ID. When `_vipps_qr_stored` is set, the controller looks up the existing redirect through [VippsApi](../../api/VippsApi.class.php#L1329).
3. The controller creates missing redirects or updates existing ones. An unchanged URL with an existing redirect and cached image skips the update. The downloaded SVG lives in `_vipps_qr_img`. Returning false from the metadata filter prevents the URL write on failure. Check the log and `_vipps_qr_errors` for edit-screen feedback.
4. [Trash and permanent deletion](VippsQRCodeController.class.php#L446) attempt to delete the remote redirect and clear its local ID, image and stored flag. Restoring a post uses its saved URL to recreate the redirect. Use a disposable code when testing this path.

## Admin and synchronization

- The QR Codes submenu requires `manage_woocommerce`. The [product shareable links panel](../../Vipps.class.php#L1457) links to the same list. The controller owns the editor, download controls and import dialog markup. [qr-codes.js](qr-codes.js) switches destination fields, handles SVG and PNG downloads and opens the import dialog. [qr-codes.css](qr-codes.css) styles both screens.
- [admin_enqueue_scripts()](VippsQRCodeController.class.php#L103) loads these assets only on the editor (`vipps_qr_code`, WooCommerce enhanced select) and list (`edit-vipps_qr_code`, jQuery UI dialog). The editor passes the sanitized filename and the size filtered by `woo_vipps_qr_png_size` through `data-filename` and `data-png-size` on `#qrimage`.
- [Unsynchronized codes](VippsQRCodeController.class.php#L122) are remote IDs absent from local metadata. The remote list and the difference are cached for a day in `_woo_vipps_qr_codes` and `_woo_vipps_unsynched_qr_codes`. Saving a destination invalidates both.
- [handle_unsynched()](VippsQRCodeController.class.php#L169) handles `admin_post_vipps_qr_handle_unsynched`. Import creates local posts and writes the URL through the same synchronization path. Delete removes selected redirects at Vipps.

## Checks

Verify the filter can suppress registration. Check an existing code, create a disposable one, change its destination and scan it again. Check SVG and PNG downloads, trash and restore, and import of a remote-only test code.
