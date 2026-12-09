# Give the plugin's editor blocks their own directory

This job covers Vipps Badge, Buy Now, and cart Buy Now. These are blocks the plugin registers for use in WordPress pages and templates. The WooCommerce Checkout Block payment adapters belong to the separate [checkout integration job](checkout-integration.md).

## Current layout

- [Registration and editor configuration](../payment/Blocks/woo-vipps-blocks.php) load the generated blocks from `payment/Blocks/dist/`.
- [Source and build configuration](../payment/src/Blocks/package.json) use `wp-scripts` to build into that runtime directory. The build copies the PHP render files.
- [A second block build configuration](../payment/src/admin/blocks/package.json) sits under the admin source tree. Trace any consumers before proposing changes there.

## Move and verify

1. Bring the active registration, source, build configuration, and generated `dist/` together under `payment/blocks/`. Update the payment bootstrap, build output path, and relative asset paths. Add a README with the build command and the source-to-runtime mapping.
2. Preserve the registered block names, attributes, generated script handles, and editor configuration objects that existing pages and templates rely on. Keep the current WooCommerce version gate for Buy Now and cart Buy Now and preserve the button and badge assets used by the editor.
3. Build from the new location and confirm the runtime files resolve, including the PHP renders. Open an existing page or template using these blocks and check editor preview and storefront rendering. Check the supported and gated WooCommerce cases for Buy Now. Verify the lowercase directory paths are recorded correctly so the package works on case-sensitive filesystems.
