# Extract runtime payment settings

## Before

The WooCommerce gateways provide option access, form fields, and save hooks. The wallet gateway also migrates missing country settings, removes the old developer-mode option, and translates the old single-product Express setting before loading its options. Separately, `Vipps::init()` migrates button options and corrects an Express setting. The React admin bridge builds WooCommerce form input and saves through the gateway. [Gateway migrations](../../payment/gateways/WC_Gateway_Vipps.class.php#L146) · [Plugin initialization](../../payment/Vipps.class.php#L298) · [React save bridge](../../payment/admin/settings/VippsAdminSettings.class.php#L63)

## After

- `payment/settings/` owns payment-specific defaults, validation rules, interpretation of legacy values, and settings migrations. Its README documents the wallet and card option keys, the card gateway's fallback to wallet settings, and which feature owns each group of settings.
- The WooCommerce gateways remain the entry point for option access and saves. The React screen and its bridge stay in [`payment/admin/settings/`](admin-settings.md). Keep existing WooCommerce hooks, storage keys, defaults, and save behavior. Trace post-save effects such as credential cache invalidation, connection checks, webhook registration, and page setup before moving any of them.
- Start by extracting the existing migrations into named steps with documented inputs, outputs, and execution points. Preserve their current ordering and timing for the first move. Decide whether a versioned runner would simplify upgrades after the steps are mapped and tested.
- Settings supplies the configured merchant accounts and their test or live environments. The payment attempt owns the record of which account was actually used. Keep existing merchant selection during this extraction. [Attempt-level MSN persistence](payment-attempt-msn.md) is a separate, non-urgent correctness fix that also prepares for country-specific MSNs. The [API job](api.md) covers consuming account configuration.

## Follow-up for the Express master toggle

Move responsibility for synchronizing the master toggle fully into the settings UI, as LP suggested in [the PHP correction](../../payment/Vipps.class.php#L538). The [Express tab](../../payment/src/admin/settings/src/components/settings-menu/express-options-tab.tsx#L13) already sets all four placements when the master changes and enables the master whenever any placement is enabled. Verify the setup wizard and saved settings, including existing `off` values, before removing the correction from `Vipps::init()` so ordinary storefront requests no longer write this setting.

## Verify

Use saved option fixtures for the historical country, developer-mode, Express, and button-option cases. Verify direct upgrades, repeat execution, fresh installs, and preservation of already configured values. Compare wallet and card reads and saves through WooCommerce, including inherited card options and the existing option keys. When a touched migration changes credential configuration, verify that subsequent reads see the updated keyset. Keep any React UI relocation or merchant configuration redesign in its own job.
