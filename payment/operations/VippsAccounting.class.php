<?php

// One authorized payment, in integer minor units. All amounts are cumulative. CDX 2026-12-15
final class VippsAccounting {
    private int $captured;
    private int $reserved;
    private int $refundable;

    public function __construct($authorized, $captured, $refunded, $cancelled) {
        self::check_amounts(compact('authorized', 'captured', 'refunded', 'cancelled'));
        if ($captured > $authorized || $cancelled > $authorized - $captured) {
            throw new DomainException('Captured and cancelled amounts exceed the authorization.');
        }
        if ($refunded > $captured) {
            throw new DomainException('Refunded amount exceeds the amount captured.');
        }

        $this->captured = $captured;
        $this->reserved = $authorized - $captured - $cancelled;
        $this->refundable = $captured - $refunded;
    }

    public function get_remaining_reserved_amount(): int {
        return $this->reserved;
    }

    public function get_remaining_refundable_amount(): int {
        return $this->refundable;
    }

    // Use the original Woo total before deducting refunds. Captured includes money later refunded. CDX 2026-12-15
    public function get_remaining_capturable_amount($order_total, $noncapturable): int {
        self::check_amounts(compact('order_total', 'noncapturable'));
        $outstanding = $order_total - $this->captured;
        if ($noncapturable > $outstanding) {
            throw new DomainException('Captured and noncapturable amounts exceed the order total.');
        }
        $outstanding -= $noncapturable;
        if ($outstanding > $this->reserved) {
            throw new DomainException('The remaining reservation cannot cover the outstanding capture.');
        }
        return $outstanding;
    }

    // Supply both balances for the same line when allocating a line refund. Return changes, not totals. CDX 2026-12-15
    public static function calculate_refund($amount, $capturable, $refundable): array {
        self::check_amounts(compact('amount', 'capturable', 'refundable'));
        $withhold = min($amount, $capturable);
        $refund = $amount - $withhold;
        if ($refund > $refundable) {
            throw new DomainException('Requested refund exceeds the available capture and refund balances.');
        }
        return ['noncapturable' => $withhold, 'refund' => $refund];
    }

    // An int parameter can silently coerce amounts from callers without strict_types. CDX 2026-12-15
    private static function check_amounts(array $amounts): void {
        foreach ($amounts as $name => $amount) {
            if (!is_int($amount) || $amount < 0) {
                throw new InvalidArgumentException("$name must be a nonnegative integer in minor units.");
            }
        }
    }
}
