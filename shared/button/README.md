# Vipps button web component

[VippsButtonComponent](VippsButtonComponent.class.php) registers the local script with WordPress as `vipps-button-webcomponent`. The [plugin's shared bootstrap](../shared.php) loads the class. [Payment's script registration](../../payment/Vipps.class.php) calls it on `wp_loaded`, passing the current brand merge flag.

- [Before the brand merge](js/vipps-button.js), the component supports Vipps and MobilePay branding.
- [After the brand merge](js/vipps-button-v2.js), the component uses the merged branding.

Keep the handle stable for Login with Vipps. The storefront, admin settings, and block editor can enqueue the local component directly. The storefront Widget SDK depends on that same handle. The local script stays in the header and uses the file's modification time as its version.

The class also renders button markup and normalizes the component's language codes. The existing `Vipps` methods resolve appearance, brand, country, and the store language before delegating. The `woo_vipps_html_button` filter still receives the markup and resolved attributes. Recurring supplies its own brand and country through its existing adapter.

Verify that both variants load from the plugin and that the admin settings and editor previews render with only the local button script enqueued for the component. On storefront checkout, verify that the Widget SDK loads after the button. With Login with Vipps active, check that both plugins use a single registered copy.
