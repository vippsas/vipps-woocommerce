<?php

// Compare the order snapshot with the production normalization and gateway writers. CDX 2026-12-16
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
class WC_Payment_Gateway {}
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';
require ABSPATH . 'payment/operations/VippsOperations.class.php';

class WC_Order {
    public array $meta = [];
    public int $saves = 0;
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save() { $this->saves++; }
}

class OperationsGateway extends WC_Gateway_Vipps {
    public function __construct() {}
    public function get_payment_details($order) { throw new LogicException('Unexpected provider lookup'); }
}

function expect($actual, $expected, string $case): void {
    if ($actual !== $expected) throw new RuntimeException("$case got " . var_export($actual, true));
}

$operations = new VippsOperations();
$gateway = new OperationsGateway();
$order = new WC_Order();
foreach (['aggregate', 'transactionAggregate'] as $field) {
    foreach ([
        // Authorized, captured, refunded, cancelled, still reserved, still refundable. CDX 2026-12-16
        [30000, 0, 0, 0, 30000, 0],
        [30000, 20000, 5000, 0, 10000, 15000],
        [30000, 20000, 20000, 10000, 0, 0],
        [6038, 6037, 0, 1, 0, 6037],
    ] as [$authorized, $captured, $refunded, $cancelled, $reserved, $refundable]) {
        $details = VippsPaymentLifecycle::normalizePaymentDetails($gateway, [
            'reference' => 'test-1',
            'paymentDetails' => [
                'state' => 'AUTHORIZED',
                $field => [
                    'authorizedAmount' => ['value' => $authorized],
                    'capturedAmount' => ['value' => $captured],
                    'refundedAmount' => ['value' => $refunded],
                    'cancelledAmount' => ['value' => $cancelled],
                ],
            ],
        ]);
        $gateway->update_vipps_payment_details($order, $details);
        $before = clone $order;
        $snapshot = $operations->get_accounting($order);
        expect($order->meta, $before->meta, 'snapshot leaves metadata untouched');
        expect($order->saves, $before->saves, 'snapshot never saves');
        expect($snapshot->get_remaining_reserved_amount(), $reserved, 'reserved');
        expect($snapshot->get_remaining_refundable_amount(), $refundable, 'refundable');
        expect($order->get_meta('_vipps_capture_remaining'), $reserved, 'gateway capture balance');
        expect($order->get_meta('_vipps_cancel_remaining'), $reserved, 'gateway cancellation balance');
        expect($order->get_meta('_vipps_refund_remaining'), $refundable, 'gateway refund balance');
    }
}

// Simulate a reloaded order followed by an in-memory update with stale cached balances. CDX 2026-12-16
$order->meta = array_map('strval', $order->meta);
$before = $operations->get_accounting($order);
$order->meta['_vipps_captured'] = 6037.0;
$order->meta['_vipps_refunded'] = 1000.0;
$after = $operations->get_accounting($order);
expect($before->get_remaining_refundable_amount(), 6037, 'prior snapshot unchanged');
expect($after->get_remaining_refundable_amount(), 5037, 'new snapshot uses cumulative amounts');

foreach (['', false, -1, '0.5', '1e3', '1x', 0.5, PHP_INT_MAX . '0', 6038] as $invalid) {
    $order->meta['_vipps_refunded'] = $invalid;
    try {
        $operations->get_accounting($order);
        throw new RuntimeException('Accepted invalid refund amount ' . var_export($invalid, true));
    } catch (VippsAccountingException $expected) {}
}
echo "Payment operation snapshot checks passed.\n";
