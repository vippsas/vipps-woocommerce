# Brand images

[VippsBrandImages](../branding/VippsBrandImages.class.php) owns bundled image paths and the rules for selecting artwork. [The shared bootstrap](../shared.php) loads it before payment and Recurring.

| Surface | Image selection |
| --- | --- |
| Company logo and payment gateway icons | Combined logo before the merge. After the merge, Denmark and Finland use the blue symbol and Norway and Sweden use the orange symbol. |
| Wallet payment mark | Classic checkout keeps its existing mark by payment method. Wallet Blocks uses the blue mark for Denmark and Finland after the merge. |
| Recurring | The Recurring gateway passes its own brand and country preference. The orange Vipps mark is shared with Payment. Recurring-specific legacy variants are in `recurring-legacy/`, including the white logo used after the merge. |
| Card marks, banners and capture controls | Each surface keeps its existing artwork. |

`Vipps::get_company_logo()` and `WC_Gateway_Vipps_Recurring::get_brand_image_url()` remain the existing integration entry points. Wallet Blocks continues to pass its mark through `woo_vipps_block_logo_url`. `Vipps::$brand_merged` remains the merge switch.

Both Kustom integrations recognize the previous bundled default when it is already saved. External references to the previous static URLs need to follow the move.

Check image rendering before and after the merge in wallet Blocks and classic checkout, Recurring, Card, and the admin settings and notices. For the merged view, check at least one blue and one orange merchant country. The [shared checkout README](../checkout/README.md) covers checkout scripts.

See the [shared image cleanup job](../../refactor/refactor-jobs/shared-image-cleanup.md) for the unused artwork inventory.
