# Payment compatibility

[Payment startup](../payment.php#L65) loads [VippsCompatibility](VippsCompatibility.class.php) once, after block registration. Only this loader is unconditional. It registers the wallet availability filter immediately and loads the Subscriptions adapter on demand when the wallet passes its initial checks and WooCommerce Subscriptions is present. The remaining checks run on `after_setup_theme` at priorities 10 and 20, when third-party classes and functions are available. Each matching check loads its adapter directly. To add an integration, put its activation conditions in the loader and its named callbacks in its own class file. Preserve the registration order when integrations share hooks, especially the two newsletter consent filters.

## VAT-exempt customers and Express

Stores using a B2B extension can direct exempt customers through ordinary Woo checkout. This is an optional store policy. See [how partial orders handle VAT exemption](../express/README.md#vat-exempt-carts).

If the extension already knows the customer is exempt, return false from `woo_vipps_express_checkout_available`. Otherwise preserve the incoming value. Both [cart checkout](../express/VippsExpress.class.php#L786) and [Buy Now](../express/VippsExpress.class.php#L949) check availability on the server.

For a rule specific to the current cart, `woo_vipps_cart_supports_express_checkout` receives the cart as its second argument. Buy Now checks availability before building its temporary cart, so this filter alone cannot cover that path. Check when the B2B extension sets the exemption before relying on either filter.

## Kustom / Klarna Checkout

The [loader](VippsCompatibility.class.php) checks for `KCO`, `KCO_WC_VERSION` at least 2.0.0 and an enabled Vipps gateway. If Krokedil's `kcoepm_create_order_vipps` already handles `kco_wc_api_request_args`, the loader skips the bundled adapter to avoid registering Vipps twice.

[VippsKCSupport](VippsKCSupport.class.php#L39) offers Vipps as an external payment method in the KCO iframe. Hosted Vipps Checkout has its [own controller](../vipps_checkout/VippsCheckout.class.php).

| Symptom | Where to look |
| --- | --- |
| Settings or logo missing | `kco_wc_gateway_settings` adds the `epm_vipps_*` fields. [Request construction](VippsKCSupport.class.php#L88) maps a saved default URL under `payment/img/` to the [shared logo](../../shared/branding/VippsBrandImages.class.php#L56). Custom URLs pass through. |
| Vipps missing or offered for the wrong cart | `kco_wc_api_request_args` at priority 90 checks activation and gateway availability through `woo_vipps_activate_kco_external_payment`. Even when disabled, the adapter sends an external methods array because KCO caches the list. |
| External payment fails on submit | For `kco-external-payment=vipps`, `kco_wc_klarna_order_pre_submit` removes the Norwegian phone prefix and spaces. `kco_wc_before_submit` selects Vipps and accepts the terms, then fires `woo_vipps_klarna_checkout_support_on_submit_javascript`. |
| Wrong default method on the next checkout | The adapter sets `vipps_via_klarna` in the Woo session. `woocommerce_checkout_order_processed` and `woo_vipps_before_redirect_to_vipps` restore `kco` and clear the flag. |
| Another gateway button missing | On `init`, `woo_vipps_remove_klarna_another_payment_button` filters the setting that removes the button from `kco_wc_after_order_review`. |

When reviewing retirement, check the [default gateway decision](../Vipps.class.php#L2778), [payment method correction](../gateways/WC_Gateway_Vipps.class.php#L2074) and [admin notice](../admin/banners/VippsDismissibleAdminBanners.class.php#L117) separately. The correction also handles other gateways. Recurring owns its own integration.

## Other integrations

| Trigger | Hook and behavior |
| --- | --- |
| [YITH Name Your Price](VippsYITHNameYourPrice.class.php) | After premium initialization, the priority 20 loader registers the adapter when YITH is present. [Cart Express](../express/VippsExpress.class.php#L769) fires `woo_vipps_before_start_cart_express_checkout` to load frontend pricing filters before cart restoration. Check that a customer-entered price survives into the order. Single-product Buy Now is unaffected. |
| [Tutor LMS](VippsTutorLMS.class.php) | `woo_vipps_before_create_express_checkout_order` installs `tutor_is_gift_item` to defer enrollment on a partial order. `woo_vipps_set_order_shipping_details` enrolls the customer once identified. |
| [Snap Pixel](VippsSnapPixel.class.php) | On `woo_vipps_before_start_single_product_express_checkout`, remove Snap Pixel’s priority 10 `woocommerce_add_to_cart` callback before Buy Now builds its temporary cart. This protects the REST response from inline JavaScript and leaves ordinary cart requests alone. |
| [NGINX Helper](VippsNginxHelper.class.php) | `woocommerce_new_order_note_data` removes the priority 200 comment purge callback from `wp_insert_comment` so order notes do not purge the cache. |
| [DIBS Easy](VippsDIBSEasy.class.php) | On a Vipps order-received page, `template_redirect` filters `option_woocommerce_dibs_easy_settings` for that request to prevent a second order. |
| [MonsterInsights](VippsMonsterInsights.class.php) | `woo_vipps_express_checkout_order_created` calls `save_user_cid` when available to retain tracking on Express orders. |
| [MailerLite](VippsMailerLite.class.php) | With an authenticated account and hosted Checkout enabled, `option_mailerlite_disable_checkout_sync` disables lost-cart sync. If checkout consent is configured, use `woo_vipps_checkout_consent_query`, `woo_vipps_set_order_shipping_details` and `woo_vipps_before_thankyou` to collect and process consent. |
| [Mailchimp](VippsMailchimp.class.php) | With Mailchimp configured and hosted Checkout enabled, customize `woo_vipps_checkout_consent_query` and record subscription consent on hosted orders at `woo_vipps_set_order_shipping_details`. |
| [All Products for WooCommerce Subscriptions](VippsAllProductsSubscriptions.class.php) | A cart item with a subscription scheme disables hosted Checkout and Express through `woo_vipps_cart_supports_checkout` and `woo_vipps_cart_supports_express_checkout`. |
| [WooCommerce Subscriptions](VippsSubscriptions.class.php) | `woo_vipps_is_available` checks subscription carts, renewals and pay-for-order products. `woo_vipps_support_subscription_cart` filters the resulting one-time gateway availability. |

## Verification

Start with a shop without the affected extension, then enable it and exercise the matching row above. For KCO verify the adapter loads only once, a saved legacy logo resolves, a custom logo survives, and the session returns to KCO after external payment. For the [subscription availability review](../../refactor/refactor-jobs/subscription-availability.md) check an ordinary cart, a subscription cart, a renewal and pay-for-order. When testing shipping hooks include [Express recovery](../lifecycle/README.md#how-shipping-survives-an-interrupted-request).
