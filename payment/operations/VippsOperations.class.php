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
            $this->amount($order->get_meta('_vipps_amount'), '_vipps_amount'),
            $this->amount($order->get_meta('_vipps_captured'), '_vipps_captured'),
            $this->amount($order->get_meta('_vipps_refunded'), '_vipps_refunded'),
            $this->amount($order->get_meta('_vipps_cancelled'), '_vipps_cancelled')
        );
    }

    /**
     * Can we use the local balances, or must we recover them from Vipps?
     *
     * Try one lookup if an older order lacks amounts or the totals disagree.
     * When current provider data is required even for consistent orders,
     * call refresh_accounting() directly. CDX 2026-12-16
     *
     * @throws VippsAccountingException If the refreshed balances are unusable.
     * @throws VippsAPIException If the provider lookup fails.
     */
    public function get_or_refresh_accounting(WC_Order $order, WC_Gateway_Vipps $gateway): VippsAccounting {
        try {
            return $this->get_accounting($order);
        } catch (VippsAccountingException $e) {
            return $this->refresh_accounting($order, $gateway);
        }
    }

    /**
     * What balances does Vipps report for this payment attempt now?
     *
     * Hosted wallet and card payments share their reference with ePayment.
     * Read the financial amounts directly, even when the order still has a
     * Checkout session. Customer and shipping details belong to the lifecycle.
     * CDX 2026-12-16
     *
     * @throws VippsAccountingException If the payment or its balances cannot be verified.
     * @throws VippsAPIException If the provider lookup fails.
     */
    public function refresh_accounting(WC_Order $order, WC_Gateway_Vipps $gateway): VippsAccounting {
        $reference = (string) $order->get_meta('_vipps_orderid');
        if ($reference === '') {
            throw new VippsAccountingException('Missing payment reference for accounting refresh.');
        }
        if ($order->get_meta('_vipps_api') === 'banktransfer') {
            throw new VippsAccountingException('Checkout bank transfers have no ePayment balances to refresh.');
        }

        $payment = $gateway->api->epayment_get_payment($order);
        if (($payment['reference'] ?? null) !== $reference) {
            throw new VippsAccountingException('Could not confirm the payment reference for accounting refresh.');
        }
        if (empty($payment['state']) || !is_string($payment['state'])) {
            throw new VippsAccountingException('Missing payment state for accounting refresh.');
        }

        // Validate the four ePayment amounts before compatibility normalization
        // can substitute zero for an omitted value. CDX 2026-12-16
        $aggregate = $payment['transactionAggregate'] ?? $payment['aggregate'] ?? [];
        $amounts = [];
        foreach (['authorizedAmount', 'capturedAmount', 'refundedAmount', 'cancelledAmount'] as $key) {
            if (isset($aggregate[$key]['currency']) && $aggregate[$key]['currency'] !== $order->get_currency()) {
                throw new VippsAccountingException("Unexpected currency for $key in payment details.");
            }
            $amounts[$key] = $this->amount($aggregate[$key]['value'] ?? null, $key);
        }
        $accounting = new VippsAccounting(
            $amounts['authorizedAmount'],
            $amounts['capturedAmount'],
            $amounts['refundedAmount'],
            $amounts['cancelledAmount']
        );

        // Reuse the gateway's metadata writer without passing personal data. CDX 2026-12-16
        $details = VippsPaymentLifecycle::normalizePaymentDetails($gateway, [
            'reference' => $reference,
            'paymentDetails' => ['state' => $payment['state'], 'aggregate' => $aggregate],
        ]);
        $gateway->update_vipps_payment_details($order, $details);
        return $accounting;
    }

    /**
     * How much should we collect to finish capturing this Woo order?
     *
     * Woo supplies the total in major units before refunds. Only the part of
     * earlier refunds withheld from capture reduces the amount still due.
     * Orders without such a refund have no noncapturable entry. CDX 2026-12-16
     *
     * @throws VippsAccountingException If the order and payment do not agree.
     */
    public function get_capture_amount(WC_Order $order, VippsAccounting $accounting): int {
        $total = round(wc_format_decimal($order->get_total(), '') * 100);
        $withheld = $order->get_meta('_vipps_noncapturable');
        return $accounting->get_remaining_capturable_amount(
            $this->amount($total, 'order total'),
            $withheld === '' ? 0 : $this->amount($withheld, '_vipps_noncapturable')
        );
    }

    /**
     * Can Woo record a manual refund without affecting what we must capture?
     *
     * Require a capture first. Once the reservation is closed we cannot collect
     * any more. While it is open, check whether anything is still due. A rounding
     * surplus or an earlier refund may leave money reserved only for release.
     * CDX 2026-12-16
     *
     * @throws VippsAccountingException If we cannot establish the outstanding capture.
     */
    public function can_refund_manually(WC_Order $order, VippsAccounting $accounting): bool {
        if (!$accounting->has_capture()) return false;
        return $accounting->get_remaining_reserved_amount() === 0
            || $this->get_capture_amount($order, $accounting) === 0;
    }

    /**
     * How should the gateway honour this Woo refund?
     *
     * Woo supplies the new refund in major units and has already saved its
     * provisional refund record. Use the requested amount directly. Before
     * capture, each refund reduces what we can still collect. After any capture
     * we can only return captured money until we know which lines are eligible
     * for a reduction in future capture. See refunds.md. CDX 2026-12-16
     *
     * @return array{noncapturable: int, refund: int} New amounts in minor units.
     * @throws VippsAccountingException If the request or balances are invalid.
     */
    public function get_refund_amounts(WC_Order $order, VippsAccounting $accounting, $amount): array {
        if (!is_numeric($amount) || $amount < 0) {
            throw new VippsAccountingException('Invalid Woo refund amount.');
        }
        // $amount is float, round to int. Thanks to @Razko90 for finding (https://github.com/vippsas/vipps-woocommerce/pull/423)
        $requested = $this->amount(round($amount * 100), 'refund amount');
        $capturable = $accounting->has_capture() ? 0 : $this->get_capture_amount($order, $accounting);
        return VippsAccounting::calculate_refund(
            $requested, $capturable, $accounting->get_remaining_refundable_amount()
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
    private function amount($value, string $key): int {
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
