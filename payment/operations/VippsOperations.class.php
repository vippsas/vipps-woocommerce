<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/VippsAccounting.class.php';

/**
 * Connect Woo orders to the [payment accounting model](README.md).
 * Keep Woo's metadata formats out of the calculations. CDX 2026-12-16
 */
final class VippsOperations {
    /**
     * What do the amounts currently on this order tell us about the payment?
     *
     * Read a new snapshot without contacting Vipps or changing the order.
     * The caller checks the payment attempt and decides when to refresh it.
     * Cached remaining balances can be stale, so derive them from the four
     * cumulative amounts each time. CDX 2026-12-16
     *
     * @throws VippsAccountingException If an amount is missing, invalid or
     *     inconsistent with the other amounts.
     */
    public function get_accounting(WC_Order $order): VippsAccounting {
        return new VippsAccounting(
            $this->get_amount($order, '_vipps_amount'),
            $this->get_amount($order, '_vipps_captured'),
            $this->get_amount($order, '_vipps_refunded'),
            $this->get_amount($order, '_vipps_cancelled')
        );
    }

    /**
     * Read an amount already expressed in minor units. Woo can return a decimal
     * integer string after storage. The gateway's round() calls can leave a
     * whole number as a float on the in-memory order. At 2^53 a double can
     * no longer distinguish every consecutive integer. CDX 2026-12-16
     *
     * @throws VippsAccountingException If conversion could lose information.
     */
    private function get_amount(WC_Order $order, string $key): int {
        $value = $order->get_meta($key);
        if ($value === '' || $value === null) {
            throw new VippsAccountingException("Missing payment amount in $key.");
        }
        if (is_string($value) && (string) (int) $value === $value) {
            $value = (int) $value;
        } elseif (is_float($value) && $value >= 0 && $value < 2 ** 53 && (float) (int) $value === $value) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0) {
            throw new VippsAccountingException("Invalid payment amount in $key.");
        }
        return $value;
    }
}
