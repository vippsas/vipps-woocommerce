<?php

require_once __DIR__ . '/VippsAccountingException.class.php';

/**
 * An immutable snapshot of the financial state of a single Vipps payment.
 *
 * Use it to decide how much to capture, refund or release. All amounts are
 * integers in minor currency units (øre for NOK). The caller handles order
 * updates and API calls and creates a new snapshot when the balances change.
 *
 * See [accounting examples](README.md) and [Woo refund handling](refunds.md).
 * CDX 2026-12-16
 */
final class VippsAccounting {
    private int $captured;
    private int $reserved;
    private int $refundable;

    /**
     * Establish the balances for one authorized payment from its cumulative totals.
     * Supply all four amounts for the same payment attempt at the same point in time.
     * CDX 2026-12-16
     *
     * @param int $authorized Original reservation.
     * @param int $captured   Total ever captured, including money later refunded.
     * @param int $refunded   Captured money returned to the customer through Vipps.
     * @param int $cancelled  Money released from the reservation without capture.
     * @throws InvalidArgumentException If an amount is not a nonnegative integer.
     * @throws VippsAccountingException If captures and cancellations exceed the
     *     authorization or refunds exceed captures.
     */
    public function __construct($authorized, $captured, $refunded, $cancelled) {
        self::check_amounts([
            'authorized' => $authorized,
            'captured' => $captured,
            'refunded' => $refunded,
            'cancelled' => $cancelled,
        ]);
        if ($captured > $authorized || $cancelled > $authorized - $captured) {
            throw new VippsAccountingException('Captured and cancelled amounts exceed the authorization.');
        }
        if ($refunded > $captured) {
            throw new VippsAccountingException('Refunded amount exceeds the amount captured.');
        }

        $this->captured = $captured;
        $this->reserved = $authorized - $captured - $cancelled;
        $this->refundable = $captured - $refunded;
    }

    /**
     * How much of the customer's money would cancelling the reservation release now?
     *
     * This includes any surplus and amounts we have agreed to leave uncaptured.
     * Refunding captured money never restores the reservation. CDX 2026-12-16
     */
    public function get_remaining_reserved_amount(): int {
        return $this->reserved;
    }

    /**
     * Has any money ever been collected on this payment? A full refund reduces
     * the refundable balance to zero but leaves the capture in its history.
     * CDX 2026-12-16
     */
    public function has_capture(): bool {
        return $this->captured > 0;
    }

    /**
     * How much captured money has yet to be refunded through Vipps?
     *
     * This is the upper limit for a provider refund. The caller must also check
     * whether the payment method supports refunds and account for any money
     * returned to the customer outside Vipps. CDX 2026-12-16
     */
    public function get_remaining_refundable_amount(): int {
        return $this->refundable;
    }

    /**
     * How much should we capture if the merchant completes the order now?
     *
     * Zero means nothing is due given these amounts. The caller decides when to
     * finish capturing and whether to release a surplus. CDX 2026-12-17
     *
     * Money already captured counts towards the order total even after a refund,
     * so we never collect it a second time. CDX 2026-12-16
     *
     * @param int $order_total    Woo order total before deducting refund records.
     * @param int $noncapturable  Total reduction in future capture already promised
     *                            to honour earlier Woo refunds.
     * @throws InvalidArgumentException If an amount is not a nonnegative integer.
     * @throws VippsAccountingException If the order total implies a negative
     *     capture or the reservation cannot cover the amount still due.
     */
    public function get_remaining_capturable_amount($order_total, $noncapturable): int {
        self::check_amounts([
            'order_total' => $order_total,
            'noncapturable' => $noncapturable,
        ]);
        $outstanding = $order_total - $this->captured;
        if ($noncapturable > $outstanding) {
            throw new VippsAccountingException('Captured and noncapturable amounts exceed the order total.');
        }
        $outstanding -= $noncapturable;
        if ($outstanding > $this->reserved) {
            throw new VippsAccountingException('The remaining reservation cannot cover the outstanding capture.');
        }
        return $outstanding;
    }

    /**
     * How much of a new Woo refund can we honour by collecting less later,
     * and how much must we return through Vipps now?
     *
     * Reduce future capture first because returning captured money is irreversible.
     * For a line refund, use only that line's balances. For example, if Woo refunds
     * 150 NOK on a line with 100 NOK still to capture and 200 NOK already captured,
     * withhold 100 NOK from future capture and refund 50 NOK through Vipps.
     * CDX 2026-12-16
     *
     * @param int $amount     New refund requested in Woo.
     * @param int $capturable Amount still due for capture before this refund.
     * @param int $refundable Captured amount available to refund through Vipps.
     * @return array{noncapturable: int, refund: int} Add 'noncapturable' to the
     *     amount already withheld. Send 'refund' to Vipps only if positive.
     * @throws InvalidArgumentException If an amount is not a nonnegative integer.
     * @throws VippsAccountingException If the two balances cannot cover the refund.
     */
    public static function calculate_refund($amount, $capturable, $refundable): array {
        self::check_amounts([
            'amount' => $amount,
            'capturable' => $capturable,
            'refundable' => $refundable,
        ]);
        $withhold = min($amount, $capturable);
        $refund = $amount - $withhold;
        if ($refund > $refundable) {
            throw new VippsAccountingException('Requested refund exceeds the available capture and refund balances.');
        }
        return ['noncapturable' => $withhold, 'refund' => $refund];
    }

    /**
     * Validate each amount before arithmetic so a caller without strict_types
     * cannot silently convert a fractional amount to an integer. CDX 2026-12-16
     *
     * @param array<string, mixed> $amounts Values keyed by parameter name.
     * @throws InvalidArgumentException If an amount is not a nonnegative integer.
     */
    private static function check_amounts(array $amounts): void {
        foreach ($amounts as $name => $amount) {
            if (!is_int($amount) || $amount < 0) {
                throw new InvalidArgumentException("$name must be a nonnegative integer in minor units.");
            }
        }
    }
}
