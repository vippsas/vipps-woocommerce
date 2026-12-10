# Shared branding

[VippsBranding](VippsBranding.class.php) owns the company name, the brand merge rule, the supported countries and currency mapping, and default payment brand by country. Payment and Recurring each keep their own merchant country and settings.

`Vipps::$brand_merged` remains the compatibility flag. The Payment facade initializes it using the shared merge rule and delegates the existing public company name and country methods. The wallet gateway still exposes its default payment method lookup, while Recurring can resolve the same default without constructing the wallet gateway.

[VippsBrandImages](VippsBrandImages.class.php) resolves artwork for both gateway families. The [image README](../images/README.md) maps the surfaces to their artwork and documents the existing image APIs.
