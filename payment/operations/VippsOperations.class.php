<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/VippsAccounting.class.php';

/**
 * Use a Woo order and its payment balances to decide how much to capture,
 * refund or release. VippsAccounting does the arithmetic in minor units.
 * This class reads and verifies the amounts, applies Woo policy and handles
 * release of unused funds. See README.md and refunds.md. CDX 2026-12-16
 */
final class VippsOperations {
    private ?array $release_statuses = null;
    private array $blocked_releases = [];

    /**
     * Have we finished capturing this payment, even if the order has been reopened?
     *
     * True means we intend to collect no more money. We might have captured the
     * full amount, a reduced amount, or nothing at all. A remaining reservation
     * may still need releasing and captured funds can still be refunded. CDX 2026-12-16
     */
    public static function has_finished_capturing(WC_Order $order): bool {
        return (bool) $order->get_meta('_vipps_capture_complete');
    }

    /**
     * Mark collection as finished and let the release check run.
     *
     * Call only after the last required capture or refund succeeds, including
     * when nothing was due. The caller saves the order with the balances.
     * A later failure must never reopen capture. CDX 2026-12-16
     */
    public function finish_capturing(WC_Order $order): void {
        unset($this->blocked_releases[$order->get_id()]);
        $order->update_meta_data('_vipps_capture_complete', true);
    }

    /**
     * Skip automatic release after a failure or when an old order needs review.
     *
     * Woo continues running status handlers even when a refund fails. Remember
     * the failure only for this order in this request. A successful retry can
     * lift the block without changing the payment history. CDX 2026-12-16
     */
    public function block_release(WC_Order $order): void {
        $this->blocked_releases[$order->get_id()] = true;
    }

    /**
     * Identify refunds Woo has marked as handled through a one-time Vipps gateway.
     * This includes reductions in future capture. Woo sets the flag only after
     * process_refund() succeeds, so it can still remove a failed attempt.
     * See refunds.md for the difference between a refund and a payout. CDX 2026-12-16
     */
    public static function is_gateway_refund($refund): bool {
        if (!$refund->get_refunded_payment('edit')) return false;
        $parent_id = $refund->get_parent_id('edit');
        $order = $parent_id ? wc_get_order($parent_id) : null;
        return $order instanceof WC_Order && Vipps::is_vipps_order($order);
    }

    /**
     * Prevent deletion of an individual gateway refund through Woo's order API.
     * Deleting its record cannot undo a payout or restore the amount we agreed
     * to withhold. Woo 8.1 added the veto. Keep hiding the delete link on all
     * supported versions. CDX 2026-12-16
     */
    public static function register_refund_deletion_hooks(): void {
        // HPOS deletes child refunds before removing the parent. Allow that cleanup
        // only for the order being deleted, even during nested deletions. CDX 2026-12-16
        $deleting_orders = [];
        add_action('woocommerce_before_delete_order', static function ($order_id) use (&$deleting_orders) {
            $deleting_orders[$order_id] = true;
        }, PHP_INT_MAX);
        add_action('woocommerce_delete_order', static function ($order_id) use (&$deleting_orders) {
            unset($deleting_orders[$order_id]);
        }, 0);

        add_filter('woocommerce_pre_delete_order_refund', static function ($result, $refund) use (&$deleting_orders) {
            if (isset($deleting_orders[$refund->get_parent_id('edit')])) return $result;
            return self::is_gateway_refund($refund) ? false : $result;
        }, 10, 2);
    }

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
     * Return the local snapshot when it is consistent. Otherwise retrieve and
     * save one fresh set of balances from Vipps.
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
     * Verify the response, save the balances and return a new snapshot.
     * Hosted wallet and card payments share their reference with ePayment.
     * Read the financial amounts directly, even when the order still has a
     * Checkout session. Customer and shipping details belong to the lifecycle.
     * CDX 2026-12-16
     *
     * @param bool $after_release Require confirmation that the reservation is closed
     *     before replacing the local calculation after a successful cancellation.
     * @throws VippsAccountingException If the payment or its balances cannot be verified.
     * @throws VippsAPIException If the provider lookup fails.
     */
    public function refresh_accounting(WC_Order $order, WC_Gateway_Vipps $gateway, bool $after_release = false): VippsAccounting {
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

        if ($gateway->interpret_vipps_order_status($payment['state']) === 'unknown') {
            throw new VippsAccountingException('Unrecognized payment state: ' . $payment['state']);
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

        if ($after_release && $accounting->get_remaining_reserved_amount() > 0) {
            throw new VippsAccountingException('Payment details do not yet confirm release of the reservation.');
        }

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
     * Return the outstanding amount in minor units for an open capture.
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
     * Allow manual refunds only after a capture and once no more is due.
     * A closed reservation rules out further capture. An open reservation
     * can consist entirely of a rounding surplus or an amount withheld after
     * a refund. In that case the merchant has also collected everything due.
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
        $capturable = $accounting->has_capture() || self::has_finished_capturing($order)
            ? 0 : $this->get_capture_amount($order, $accounting);
        return VippsAccounting::calculate_refund(
            $requested, $capturable, $accounting->get_remaining_refundable_amount()
        );
    }

    /**
     * List the Woo statuses that trigger a check for an unused reservation.
     * Use the same list for hook registration and the later release decision.
     * Status names omit the wc- prefix, as in woo_vipps_captured_statuses.
     * Adding a status here never schedules a capture or refund. CDX 2026-12-16
     */
    public function get_release_statuses(): array {
        return $this->release_statuses ??= apply_filters('woo_vipps_release_statuses', ['completed', 'refunded', 'cancelled']);
    }

    /**
     * Decide whether to release any funds still reserved for this order.
     *
     * When an order reaches Completed, Refunded or Cancelled, Vipps may still
     * hold money we no longer intend to collect. For example, a refund before
     * capture reduces what we collect but leaves the original reservation intact.
     * Release the remainder only once any required capture or refund has succeeded.
     *
     * Use the balances left by capture or refund, since a new lookup can still
     * show the amounts from before that operation. Recover incomplete balances
     * on older orders once. See README.md. CDX 2026-12-16
     *
     * @throws VippsAccountingException If the recovered balances are unusable.
     * @throws VippsAPIException If recovery from the provider fails.
     */
    public function should_release_reservation(WC_Order $order, WC_Gateway_Vipps $gateway): bool {
        // Also set in maybe_cancel and maybe_refund now - in all "final status" hooks. IOK 2026-01-28
        if (!self::has_finished_capturing($order)) return false;
        if (isset($this->blocked_releases[$order->get_id()])) return false;
        if ($order->get_meta('_vipps_api') === 'banktransfer') return false;

        $status = $order->get_status();
        if (!in_array($status, $this->get_release_statuses(), true)) return false;
        $payment = VippsPaymentLifecycle::get_payment_status($gateway, $order);
        if (!in_array($payment, ['authorized', 'complete'], true)) return false;

        // If not in the 'cancelled' state, allow merchants that do not reserve large amounts to opt out for safety IOK 2025-02-04
        if ($status !== 'cancelled' && apply_filters('woo_vipps_never_cancel_uncaptured_money', false, $order)) {
            return false;
        }

        $accounting = $this->get_or_refresh_accounting($order, $gateway);
        // For safety, on completed orders also only want to do this for orders that have had *something* captured. IOK 2025-02-04
        // Apply the same safeguard to custom release statuses. Only cancellation
        // and a full refund can release an entirely uncaptured order. CDX 2026-12-16
        if (!in_array($status, ['refunded', 'cancelled'], true) && !$accounting->has_capture()) return false;

        // IOK 2026-06-15 Nothing left to cancel, just return
        return $accounting->get_remaining_reserved_amount() > 0;
    }

    /**
     * Release the entire unused authorization and record the amount released.
     * The provider receives no amount. The order note and balances use the
     * reservation immediately before cancellation, including any rounding
     * surplus. A refund never increases that reservation. CDX 2026-12-16
     *
     * @return bool True on success, including when there is nothing to release.
     * @throws VippsAccountingException If the balances cannot be established.
     * @throws VippsAPIException If the provider rejects the operation.
     */
    public function release_reservation(WC_Order $order, WC_Gateway_Vipps $gateway): bool {
        // Skip bank transfers even if the expected capture is missing (IOK 2024-01-09).
        // They have no ePayment reservation. An ordinary ePayment reservation can
        // be released in full without a previous capture. CDX 2026-12-17
        if ($order->get_meta('_vipps_api') === 'banktransfer') return true;

        $accounting = $this->get_or_refresh_accounting($order, $gateway);
        $remaining = $accounting->get_remaining_reserved_amount();
        if (!$remaining) return true;

        // We'll use the same transaction id for all cancel jobs, as we can only do it completely. IOK 2018-05-07
        // IOK 2026-08-18 actually, epayment does *not* support partial cancellation - all remaining funds are cancelled.
        try {
            $gateway->api->epayment_cancel_payment($order, 1);
        } catch (Exception $e) {
            // A timeout does not tell us whether Vipps received the request.
            // Check the balances, but report the original error. CDX 2026-12-16
            $this->check_release($order, $gateway);
            throw $e;
        }

        // the epay v2 API would return transactionInfo and Summary with the result, the new epayment api returns nothing.
        // Removed epay branch 2025-08-12 IOK
        // Cancellation releases all uncaptured funds. Refunding a capture never restores the reservation. CDX 2026-12-15
        $cancelled = (int) $order->get_meta('_vipps_cancelled') + $remaining;
        // A direct call through the public gateway can also close a reservation. CDX 2026-12-16
        $this->finish_capturing($order);
        $order->update_meta_data('_vipps_cancel_timestamp', time());
        $order->update_meta_data('_vipps_cancelled', $cancelled);
        $order->update_meta_data('_vipps_capture_remaining', 0);
        $order->save();
        $order->add_order_note(sprintf(
            /* translators: 1: amount released, 2: currency, 3: payment provider. */
            __('%1$s %2$s released from the reservation at %3$s.', 'woo-vipps'),
            number_format_i18n($remaining / 100, 2), $order->get_currency(), $gateway->get_payment_method_name()
        ));

        $this->check_release($order, $gateway);
        return true;
    }

    /** Refresh status and balances after a release attempt without masking its outcome. CDX 2026-12-16 */
    private function check_release(WC_Order $order, WC_Gateway_Vipps $gateway): void {
        // We need to update the order details after the fact. We can't fix errors here though. IOK 2024-11-22
        // One financial lookup supplies both status and balances. Keep the local
        // result if the provider still reports the old reservation. CDX 2026-12-16
        try {
            $this->refresh_accounting($order, $gateway, true);
        } catch (Exception $e) {
            $gateway->log('Order ' . $order->get_id() . ': ' . $e->getMessage(), 'warning');
        }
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
