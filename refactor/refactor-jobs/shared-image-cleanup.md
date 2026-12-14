# Retire unused shared images

## Before

Of the 47 files in [shared images](../../shared/images/README.md), the current Payment and Recurring code selects 23 across the supported branding modes. The following 24 had no active repository references in the PHP, frontend sources, or shipped scripts. The inventory includes the dynamic Recurring variants used by checkout, admin notices, and Kustom. Direct image URLs supplied by merchants or used by other plugins require a separate check.

| Group | Files to review |
| --- | --- |
| Alternate blue artwork | `Vipps_Pay_Mark_Large_blue.png`, `Vipps_Pay_Mark_Large_blue.svg`, `Vipps_Pay_Mark_Medium_blue.png`, `Vipps_Pay_Mark_Medium_blue.svg`, `Vipps_Pay_Mark_Small_blue.png`, `Vipps_logo_DK-FI_blue_RGB.png` |
| Checkout promotional artwork | `dk_vm_checkout_app-teaser_2400x1600.webp`, `no_vippsmobilepay_checkout_app-teaser_2400x1600.webp`, `hurtigkasse.svg` |
| Legacy rectangular payment marks | `mobilepay-rectangular-pay-DK.svg`, `mobilepay-rectangular-pay-EN.svg`, `mobilepay-rectangular-pay-FI.svg`, `mobilepay-rectangular-pay-short-FI.svg`, `vipps-rectangular-pay-EN.svg`, `vipps-rectangular-pay-NO.svg` |
| Standalone MobilePay artwork | `mobilepay-logo.png`, `mobilepay-white.svg` |
| Old Recurring login promotion | `recurring-legacy/vipps-logg-inn-neg.png` (commented-out notice), `recurring-legacy/vipps-logg-inn.png` |
| Older logos and banners | `vipps-mobilepay-banner.png`, `vipps-mobilepay-logo-only.png`, `vipps_logo_negativ_rgb.png`, `vipps_logo_rgb.png`, `vmp-logo-128x128.png` |

## After

Keep the artwork selected by current code and files with confirmed compatibility uses. Remove the remaining unused files once the inventory is checked against the release branch and known integrations. Review the byte-identical `vmp-logo.png` and `recurring-legacy/vipps-mobilepay-logo.png` separately within this job. Both are currently selected, and the Recurring notice can use the shared file once any direct callers have been accounted for.

## Verify

- Recheck literal and computed paths, including the public Recurring image lookup, Login with Vipps, and saved Kustom image URLs and notice overrides.
- Exercise the image resolver for wallet, card, and Recurring before and after the brand merge. Confirm that all selected files ship in the plugin and load in WooCommerce.
