<?php

defined('ABSPATH') || exit;

final class VippsBranding {
    private const COUNTRY_BY_CURRENCY = ['NOK' => 'NO', 'SEK' => 'SE', 'EUR' => 'FI', 'DKK' => 'DK'];

    public static function merge_is_active(): bool {
        // Brands are merged after 12. january 2027, but it can be tested by defining the constant below in wp-config.php IOK 2026-11-27
        return (defined('WOO_VIPPS_BRAND_MERGED') && WOO_VIPPS_BRAND_MERGED === 'yes') || date('Y-m-d') >= '2027-01-12';
    }

    public static function company_name(bool $merged): string {
        return $merged ? __('Vipps', 'woo-vipps') : __('Vipps MobilePay', 'woo-vipps');
    }

    public static function country_from_currency(string $currency): ?string {
        return self::COUNTRY_BY_CURRENCY[$currency] ?? null;
    }

    public static function is_supported_country($country): bool {
        return in_array($country, self::COUNTRY_BY_CURRENCY, true);
    }

    public static function country_options(): array {
        return [
            'NO' => __('Norway', 'woo-vipps'),
            'SE' => __('Sweden', 'woo-vipps'),
            'FI' => __('Finland', 'woo-vipps'),
            'DK' => __('Denmark', 'woo-vipps'),
        ];
    }

    public static function uses_blue_branding($country): bool {
        return in_array($country, ['DK', 'FI'], true);
    }

    // Detect default payment method based on country code NT-2024-10-15
    public static function default_payment_method($country, bool $merged): string {
        return $merged || $country == 'NO' || $country == 'SE' ? 'Vipps' : 'MobilePay';
    }
}
