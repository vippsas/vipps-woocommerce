<?php

defined('ABSPATH') || exit;

// Callers supply their own country and merge state so payment and Recurring can keep separate settings. CDX
final class VippsBrandImages {
    public static function uses_blue_branding($country): bool {
        return in_array($country, ['DK', 'FI'], true);
    }

    public static function company_logo(bool $merged, $country): string {
        if (!$merged) {
            return self::url('vmp-logo.png');
        }
        return self::url(self::uses_blue_branding($country) ? 'Vipps_symbol_DK-FI_blue_RGB.png' : 'vipps-smile-orange.png');
    }

    public static function wallet_mark($payment_method, bool $blue = false): string {
        if ($blue) {
            return self::url('Vipps_Pay_Mark_Small_blue.svg');
        }
        return self::url($payment_method === 'Vipps' ? 'vipps-mark.svg' : 'mobilepay-mark.png');
    }

    public static function card_mark(): string {
        return self::url('cclogos.svg');
    }

    public static function recurring_image(string $brand, string $variant, bool $merged, bool $blue): string {
        if ($variant === 'mark' && ($merged || $brand === 'vipps')) {
            return self::wallet_mark('Vipps', $merged && $blue);
        }

        if ($merged) {
            $asset = match ($variant) {
                'mark-icon' => $blue ? 'Vipps_symbol_DK-FI_blue_RGB.svg' : 'vipps-smile-orange.png',
                'logo', 'logo-black' => $blue ? 'Vipps_logo_DK-FI_blue_RGB.svg' : 'vipps-rgb-orange-pos.svg',
                default => null,
            };
            if ($asset !== null) {
                return self::url($asset);
            }
        }

        return self::url('recurring-legacy/' . $brand . '-' . $variant . '.svg');
    }

    public static function recurring_notice_logo(): string {
        return self::url('recurring-legacy/vipps-mobilepay-logo.png');
    }

    public static function payment_banner_logo(): string {
        return self::url('vipps-rgb-orange-neg.svg');
    }

    public static function capture_button_logo(): string {
        return self::url('vipps_logo_negativ_rgb_transparent.png');
    }

    public static function kustom_logo(): string {
        return self::url('vipps-rgb-sort.png');
    }

    private static function url(string $asset): string {
        return plugins_url('images/' . $asset, __FILE__);
    }
}
