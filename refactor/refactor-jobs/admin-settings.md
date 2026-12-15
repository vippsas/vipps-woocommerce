# Consolidate the payment settings interface

## Before

The PHP settings bridge and generated React bundle are in `payment/admin/settings/`. The app's source and build configuration live under `payment/src/admin/settings/`. `Vipps` wires menus and admin hooks, and the gateway defines settings, defaults, migrations, and some save behavior. [PHP settings bridge](../../payment/admin/settings/VippsAdminSettings.class.php) · [React source](../../payment/src/admin/settings) · [Gateway form fields](../../payment/gateways/WC_Gateway_Vipps.class.php#L1032)

## After

`payment/admin/settings/` is the starting point for the UI and PHP bridge to the WooCommerce save path. Put the app source and build next to the runtime bundle when that move is practical. The README maps settings screens and save actions to the option definitions, validations, and generated assets. [Runtime settings](payment-settings.md) owns payment defaults, validation rules, and migrations. Keep gateway option semantics and credential routing stable while moving the UI. [Merchant configuration follow-up](api.md#merchant-configuration-follow-up)

## Verify

Build the app from its documented location. Open the settings and relevant subpages, save and reload settings, and check existing stored options. Verify capability checks, nonces, translations, and frontend-visible changes for any setting whose save path moves. Use test credentials for connection checks.
