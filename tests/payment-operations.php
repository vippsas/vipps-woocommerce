<?php

// Compare the order snapshot with the production normalization and gateway writers. CDX 2026-12-16
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
class WC_Payment_Gateway {}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';
require ABSPATH . 'payment/operations/VippsOperations.class.php';

class WC_Order {
    public array $meta = [];
    public array $saved = [];
    public int $saves = 0;
    public string $total = '300.00';
    public function get_total() { return $this->total; }
    public function get_currency() { return 'NOK'; }
    public function get_order_key() { return 'test-key'; }
    public function get_payment_method() { return 'vipps'; }
    public function add_order_note($note) {}
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save() { $this->saves++; $this->saved = $this->meta; }
}

function __($message, $domain) { return $message; }
function wc_format_decimal($amount, $precision) { return (string) $amount; }

// Record the gateway's outgoing arguments without performing any network requests. CDX 2026-12-16
class OperationsApi {
    public array $calls = [];
    public int $lookups = 0;
    public $response;
    public function epayment_get_payment($order) {
        $this->lookups++;
        if ($this->response === null) throw new LogicException('Unexpected provider lookup');
        if ($this->response instanceof Exception) throw $this->response;
        return $this->response;
    }

    public function epayment_capture_payment($order, $amount, $requestid) {
        $this->calls[] = ['capture', $amount, $requestid];
    }
    public function epayment_refund_payment($order, $requestid, $amount, $cents) {
        $this->calls[] = ['refund', $amount, $cents, $requestid];
    }
    public function epayment_cancel_payment($order, $requestid) {
        $this->calls[] = ['cancel', $requestid];
    }
}

class OperationsGateway extends WC_Gateway_Vipps {
    public function __construct() { $this->api = new OperationsApi(); }
    public function get_payment_method_name() { return 'Vipps'; }
    public function get_vipps_order_status($order, $statusdata = null) { return 'AUTHORIZED'; }
    public function get_payment_details($order) { throw new LogicException('Unexpected lifecycle lookup'); }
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
        expect($details['transactionSummary']['remainingAmountToCancel'], $reserved, 'transaction summary for admin and integrations');
        expect(array_key_exists('_vipps_cancel_remaining', $order->saved), false, 'no duplicate reservation stored');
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

// Compare the local results before a subsequent provider refresh can overwrite them. CDX 2026-12-16
foreach ([
    // Woo total, authorized, previously captured, withheld, new capture, release (øre). CDX 2026-12-16
    ['300.00', 30000, 0, 10000, 20000, 10000],
    ['300.00', 30000, 10000, 0, 20000, 0],
    ['60.37', 6038, 0, 0, 6037, 1],
] as [$total, $authorized, $captured, $withheld, $capture, $release]) {
    $gateway = new OperationsGateway();
    $order = new WC_Order();
    $order->total = $total;
    $order->meta = [
        '_vipps_api' => 'epayment', '_vipps_status' => 'AUTHORIZED',
        '_vipps_amount' => $authorized, '_vipps_captured' => $captured,
        '_vipps_cancelled' => 0, '_vipps_refunded' => 0, '_vipps_noncapturable' => $withheld,
        '_vipps_capture_remaining' => $authorized - $captured,
    ];
    $before = $operations->get_accounting($order);
    expect($before->get_remaining_capturable_amount((int) round($total * 100), $withheld), $capture, 'capture due');
    expect($gateway->capture_payment($order), true, 'capture succeeds');
    expect($gateway->api->calls[0][0], 'capture', 'capture request');
    expect((float) $gateway->api->calls[0][1], (float) $capture, 'capture amount in øre');
    expect($gateway->api->calls[0][2], '0:test-key', 'capture request ID');
    expect($gateway->capture_payment($order), true, 'repeat capture');
    expect(count($gateway->api->calls), 1, 'no duplicate capture');

    $after = $operations->get_accounting($order);
    expect($after->get_remaining_reserved_amount(), $release, 'reserved after capture');
    expect($after->get_remaining_refundable_amount(), $captured + $capture, 'refundable after capture');
    expect((int) $order->saved['_vipps_capture_remaining'], $release, 'saved capture balance');
    expect((int) $order->saved['_vipps_refund_remaining'], $captured + $capture, 'saved refund balance');

    expect($gateway->refund_payment($order, '1.25'), true, 'refund in NOK');
    expect($gateway->refund_payment($order, 200, true), true, 'refund in øre');
    expect($gateway->api->calls[1], ['refund', '1.25', false, '0:test-key'], 'first refund request');
    expect($gateway->api->calls[2], ['refund', 200, true, '1:test-key'], 'second refund request');
    $after = $operations->get_accounting($order);
    expect($after->get_remaining_reserved_amount(), $release, 'refund preserves reservation');
    expect($after->get_remaining_refundable_amount(), $captured + $capture - 325, 'two refunds');
    expect((int) $order->saved['_vipps_refund_remaining'], $after->get_remaining_refundable_amount(), 'saved after refund');

    if ($release > 0) {
        expect($gateway->cancel_payment($order), true, 'release succeeds');
        expect($gateway->api->calls[3], ['cancel', 1], 'release request');
        $after = $operations->get_accounting($order);
        expect($order->saved['_vipps_cancelled'], $release, 'saved release');
        expect($after->get_remaining_reserved_amount(), 0, 'nothing left reserved');
        expect($after->get_remaining_refundable_amount(), $captured + $capture - 325, 'release preserves refunds');
    }
}
echo "Gateway capture, refund and release checks passed.\n";

// Older transaction summaries may omit cancellation. Only an explicit refresh supplies the missing balance. CDX 2026-12-16
$order = new WC_Order();
$order->meta = ['_vipps_amount' => '30000', '_vipps_captured' => '20000', '_vipps_refunded' => '0'];
try {
    $operations->get_accounting($order);
    throw new RuntimeException('Missing cancellation treated as zero');
} catch (VippsAccountingException $expected) {
    expect($order->saves, 0, 'missing amount leaves order untouched');
}
$details = [
    'reference' => 'test-2',
    'state' => 'AUTHORIZED',
    'aggregate' => [
        'authorizedAmount' => ['value' => 30000, 'currency' => 'NOK'],
        'capturedAmount' => ['value' => 20000, 'currency' => 'NOK'],
        'refundedAmount' => ['value' => 0, 'currency' => 'NOK'],
        'cancelledAmount' => ['value' => 10000, 'currency' => 'NOK'],
    ],
];
$order->meta['_vipps_orderid'] = 'test-2';
$gateway->api->response = $details;
$fresh = $operations->get_or_refresh_accounting($order, $gateway);
expect($fresh->get_remaining_reserved_amount(), 0, 'release discovered on refresh');
expect($order->saved['_vipps_cancelled'], 10000, 'missing cancellation saved');
expect($operations->get_or_refresh_accounting($order, $gateway)->get_remaining_reserved_amount(), 0, 'reuse repaired balances');
expect($gateway->api->lookups, 1, 'one lookup for incomplete order');

$order->meta['_vipps_cancelled'] = 30000;
$operations->get_or_refresh_accounting($order, $gateway);
expect($gateway->api->lookups, 2, 'one lookup for inconsistent balances');
expect($order->saved['_vipps_cancelled'], 10000, 'repaired historical cancellation');

// A consistent snapshot can still be stale after a refund in the merchant portal. CDX 2026-12-16
$gateway->api->response['aggregate']['refundedAmount']['value'] = 5000;
$fresh = $operations->refresh_accounting($order, $gateway);
expect($fresh->get_remaining_refundable_amount(), 15000, 'explicit refresh sees external refund');
expect($gateway->api->lookups, 3, 'no duplicate lookup on forced refresh');

$incomplete = $details;
unset($incomplete['aggregate']['refundedAmount']);
$wrongCurrency = $details;
$wrongCurrency['aggregate']['authorizedAmount']['currency'] = 'DKK';
$inconsistent = $details;
$inconsistent['aggregate']['cancelledAmount']['value'] = 30000;
foreach ([[], ['status' => 'CANCEL'], ['reference' => 'other'] + $details, $incomplete, $wrongCurrency, $inconsistent] as $response) {
    $gateway->api->response = $response;
    $before = clone $order;
    $lookups = $gateway->api->lookups;
    try {
        $operations->refresh_accounting($order, $gateway);
        throw new RuntimeException('Unusable refresh returned a snapshot');
    } catch (VippsAccountingException $expected) {
        expect($gateway->api->lookups, $lookups + 1, 'no retry on unusable response');
        expect($order->meta, $before->meta, 'invalid refresh leaves balances alone');
        expect($order->saves, $before->saves, 'invalid refresh never saves');
    }
}
unset($order->meta['_vipps_cancelled']);
$gateway->api->response = new TemporaryVippsAPIException('timeout');
$lookups = $gateway->api->lookups;
try {
    $operations->get_or_refresh_accounting($order, $gateway);
    throw new RuntimeException('Failed recovery returned a snapshot');
} catch (TemporaryVippsAPIException $expected) {
    expect($gateway->api->lookups, $lookups + 1, 'no repeated lookup on timeout');
}
echo "Accounting recovery checks passed.\n";

// Wallet and card orders use ePayment regardless of the hosted session. CDX 2026-12-16
$order = new WC_Order();
$order->meta = ['_vipps_orderid' => 'test-2', '_vipps_checkout' => true, '_vipps_checkout_session' => 'session'];
foreach (['aggregate', 'transactionAggregate'] as $field) {
    $gateway->api->response = ['reference' => 'test-2', 'state' => 'AUTHORIZED', $field => $details['aggregate']];
    $fresh = $operations->refresh_accounting($order, $gateway);
    expect($fresh->get_remaining_refundable_amount(), 20000, 'hosted payment via ePayment');
    expect($order->saved['_vipps_status'], 'AUTHORIZED', 'payment state saved');
    expect($order->saved['_vipps_amount'], 30000, 'authorization saved');
    expect($order->saved['_vipps_checkout_session'], 'session', 'Checkout session unchanged');
}
$gateway->api->response = $incomplete;
$before = $order->saves;
try {
    $operations->refresh_accounting($order, $gateway);
    throw new RuntimeException('Accepted incomplete ePayment aggregate on hosted order');
} catch (VippsAccountingException $expected) {
    expect($order->saves, $before, 'all ePayment amounts required');
}
unset($order->meta['_vipps_checkout_session']);
$gateway->api->response = $details;
expect($operations->refresh_accounting($order, $gateway)->get_remaining_reserved_amount(), 0, 'after session cleanup');

$order->meta['_vipps_api'] = 'banktransfer';
$lookups = $gateway->api->lookups;
try {
    $operations->refresh_accounting($order, $gateway);
    throw new RuntimeException('Bank transfer accepted for ePayment lookup');
} catch (VippsAccountingException $expected) {
    expect($gateway->api->lookups, $lookups, 'bank transfer skips ePayment');
}
echo "Hosted payment accounting checks passed.\n";
