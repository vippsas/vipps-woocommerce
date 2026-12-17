<?php

// Compare the order snapshot with the production normalization and gateway writers. CDX 2026-12-16
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
class WC_Payment_Gateway {}
class WP_Error {
    public function __construct($code, $message) {}
}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

class WC_Order {
    public array $meta = [];
    public array $saved = [];
    public int $saves = 0;
    public string $total = '300.00';
    public string $status = 'completed';
    public string $method = 'vipps';
    public array $notes = [];
    public function get_id() { return 42; }
    public function get_status() { return $this->status; }
    public function set_status($status, $note) { $this->status = $status; }
    public function needs_processing() { return false; }
    public function get_total() { return $this->total; }
    public function get_currency() { return 'NOK'; }
    public function get_order_key() { return 'test-key'; }
    public function get_payment_method() { return $this->method; }
    public function add_order_note($note) { $this->notes[] = $note; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save() { $this->saves++; $this->saved = $this->meta; }
}

function number_format_i18n($amount, $decimals) { return number_format($amount, $decimals, ',', ' '); }
function __($message, $domain) { return $message; }
function wc_format_decimal($amount, $precision) { return (string) $amount; }
function wc_get_order($id) { return $GLOBALS['order']; }
function did_action($hook) { return $GLOBALS['payment_completing'] ?? false; }
function apply_filters($hook, $value, ...$args) {
    return $GLOBALS['test_filters'][$hook] ?? $value;
}
function add_action($hook, $callback, $priority = 10) {
    $GLOBALS['test_actions'][$hook][$priority] = $callback;
}

// Record the gateway's outgoing arguments without performing any network requests. CDX 2026-12-16
class OperationsApi {
    public array $calls = [];
    public int $lookups = 0;
    public $response;
    public $capture_error;
    public $refund_error;
    public $cancel_error;
    public function epayment_get_payment($order) {
        $this->lookups++;
        if ($this->response === null) throw new LogicException('Unexpected provider lookup');
        if ($this->response instanceof Exception) throw $this->response;
        return $this->response;
    }

    public function epayment_capture_payment($order, $amount, $requestid) {
        $this->calls[] = ['capture', $amount, $requestid];
        if ($this->capture_error) throw $this->capture_error;
    }
    public function epayment_refund_payment($order, $requestid, $amount, $cents) {
        $this->calls[] = ['refund', $amount, $cents, $requestid];
        if ($this->refund_error) throw $this->refund_error;
    }
    public function epayment_cancel_payment($order, $requestid) {
        $this->calls[] = ['cancel', $requestid];
        if ($this->cancel_error) throw $this->cancel_error;
    }
}

class OperationsGateway extends WC_Gateway_Vipps {
    public function __construct() { $this->api = new OperationsApi(); }
    public function get_payment_method_name() { return 'Vipps'; }
    public function get_vipps_order_status($order, $statusdata = null) { return 'AUTHORIZED'; }
    public function get_payment_details($order) { throw new LogicException('Unexpected lifecycle lookup'); }
    public function log($what, $type = 'info') {}
    public function register_release_hooks() { $this->register_reservation_release_hooks(); }
    public function auto_capture($order) { return $this->maybe_complete_payment($order); }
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
    expect($gateway->api->calls[0][1], $capture, 'capture amount in øre');
    expect($gateway->api->calls[0][2], '0:test-key', 'capture request ID');
    expect($gateway->capture_payment($order), true, 'repeat capture');
    expect(count($gateway->api->calls), 1, 'no duplicate capture');
    expect($gateway->api->lookups, 0, 'no lookup for complete local balances');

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
foreach ([[], ['status' => 'CANCEL'], ['reference' => 'other'] + $details, ['state' => 'UNRECOGNIZED'] + $details, $incomplete, $wrongCurrency, $inconsistent] as $response) {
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

// Exercise both routes into the public capture method, including the later release hook. CDX 2026-12-16
$Vipps = new class {
    public function store_admin_notices() {}
};
$authorized = $details;
$authorized['aggregate']['capturedAmount']['value'] = 0;
$authorized['aggregate']['cancelledAmount']['value'] = 0;
$gateway = new OperationsGateway();
$gateway->api->response = $authorized;
$order = new WC_Order();
$order->meta = ['_vipps_orderid' => 'test-2', '_vipps_status' => 'AUTHORIZED', '_vipps_api' => 'epayment'];
$initial = clone $order;
$order->meta['_vipps_noncapturable'] = '10000';
$gateway->maybe_capture_payment(42);
expect($gateway->api->lookups, 1, 'status capture refreshes once');
expect($gateway->api->calls, [['capture', 20000, '0:test-key']], 'honour earlier Woo refund');
expect($order->saved['_vipps_capture_complete'], true, 'ready for release');
$gateway->maybe_cancel_reserved_amount(42);
expect($gateway->api->calls[1], ['cancel', 1], 'release surplus after capture');
expect($order->saved['_vipps_cancelled'], 10000, 'released only the withheld amount');
expect($gateway->api->lookups, 2, 'one financial lookup after release');
expect($order->saved['_vipps_captured'], 20000, 'stale provider reply must not undo local capture');
expect($gateway->maybe_cancel_reserved_amount(42), false, 'repeated release skipped');
expect(count($gateway->api->calls), 2, 'no duplicate release after delayed provider update');

// A portal capture overrides valid-looking local balances. CDX 2026-12-16
$gateway = new OperationsGateway();
$order = clone $initial;
$order->method = 'vipps_card';
$order->meta += ['_vipps_amount' => 30000, '_vipps_captured' => 0, '_vipps_cancelled' => 0, '_vipps_refunded' => 0];
$gateway->api->response = $authorized;
$gateway->api->response['aggregate']['authorizedAmount']['value'] = 30100;
$gateway->api->response['aggregate']['capturedAmount']['value'] = 30000;
$gateway->maybe_capture_payment(42);
expect($gateway->api->lookups, 1, 'card status capture checks for external capture');
expect($gateway->api->calls, [], 'already captured in portal');
expect($order->saved['_vipps_capture_complete'], true, 'external capture accounted for');

// An edit can increase the total even if Vipps still has a surplus reserved.
// Neither the Woo status path nor the public gateway method can collect again. CDX 2026-12-16
$order->total = '301.00';
foreach (['on-hold', 'processing', 'completed'] as $status) {
    $order->status = $status;
    expect($gateway->maybe_capture_payment(42), true, 'finished capture remains finished');
    expect($gateway->capture_payment($order), true, 'direct call on a reopened order');
    expect($order->status, $status, 'preserve edited order status');
}
expect($gateway->api->lookups, 1, 'reopening does not repeat the original lookup');
expect($gateway->api->calls, [], 'reopening never spends the surplus');

foreach ([new TemporaryVippsAPIException('timeout'), $incomplete, $wrongCurrency, $inconsistent] as $failure) {
    $order = clone $initial;
    $order->method = 'vipps_card';
    $gateway->api->response = $failure;
    $order->status = 'completed';
    $order->meta['_vipps_capture_remaining'] = 10000;
    $lookups = $gateway->api->lookups;
    expect($gateway->maybe_capture_payment(42), false, 'failed refresh stops capture');
    expect($gateway->api->lookups, $lookups + 1, 'one failed lookup');
    expect(VippsOperations::has_finished_capturing($order), false, 'failed first capture leaves capture open');
    expect($order->status, 'on-hold', 'failed capture follows Woo status policy');
    $gateway->maybe_cancel_reserved_amount(42);
    expect($gateway->api->calls, [], 'no capture or release using stale data');
}

$gateway = new OperationsGateway();
$gateway->api->response = $authorized;
$order = clone $initial;
$order->total = '300.01';
expect($gateway->maybe_capture_payment(42), false, 'one øre shortfall');
expect($gateway->api->calls, [], 'no silent reduction to reservation');
expect($order->get_meta('_vipps_capture_failures'), '', 'no provider failure counted');
$order->total = '300.00';
$order->status = 'completed';
$gateway->maybe_capture_payment(42);
expect($gateway->api->calls, [['capture', 30000, '0:test-key']], 'retry after failed first capture');
expect(VippsOperations::has_finished_capturing($order), true, 'successful retry finishes capture');

$gateway = new OperationsGateway();
$gateway->api->response = $authorized;

$order = clone $initial;
$gateway->api->capture_error = new VippsAPIException('capture rejected');
expect($gateway->auto_capture($order), false, 'automatic capture rejected');
expect($order->get_meta('_vipps_capture_transid'), '', 'retain request ID');
expect($order->get_meta('_vipps_capture_failures'), 1, 'capture failure counted');
expect($order->get_meta('_vipps_captured'), 0, 'rejected capture leaves balance intact');
expect(str_contains(implode(' ', $order->notes), 'automatically captured'), false, 'no false success note');
$gateway->api->capture_error = null;
expect($gateway->auto_capture($order), true, 'retry automatic capture');
expect($gateway->api->calls[1], $gateway->api->calls[0], 'retry same capture request');
expect($order->saved['_vipps_capture_complete'], true, 'automatic capture also finishes collection');
expect($order->saved['_vipps_capture_transid'], 1, 'advance ID after success');
expect($gateway->api->lookups, 1, 'one automatic recovery');
$payment_completing = true;
$gateway->maybe_capture_payment(42);
expect($gateway->api->lookups, 1, 'completion guard skips another refresh');
expect(count($gateway->api->calls), 2, 'completion guard skips another capture');
$payment_completing = false;

$order = clone $initial;
$order->meta['_vipps_api'] = 'banktransfer';
$order->meta['_vipps_status'] = 'SALE';
expect($gateway->maybe_capture_payment(42), true, 'immediate capture');
expect($gateway->capture_payment($order), true, 'direct bank transfer call');
expect($gateway->api->lookups, 1, 'no ePayment lookup for bank transfer');
expect(count($gateway->api->calls), 2, 'no bank transfer capture');
echo "Gateway capture integration checks passed.\n";

// Woo has already created a provisional refund. Use the requested amount once,
// then check the next capture against the accumulated reductions. CDX 2026-12-16
$gateway = new OperationsGateway();
$gateway->api->response = $authorized;
$order = clone $initial;
expect($gateway->process_refund(42, '10.29'), true, 'first refund before capture');
expect($gateway->process_refund(42, 89.71), true, 'second refund before capture');
expect($gateway->process_refund(42, '200.01') instanceof WP_Error, true, 'cumulative refund exceeds total');
expect($order->saved['_vipps_noncapturable'], 10000, 'only successful reductions accumulate');
expect($gateway->api->calls, [], 'no provider refund before capture');
$gateway->maybe_capture_payment(42);
expect($gateway->api->calls, [['capture', 20000, '0:test-key']], 'capture after two refunds');

// The portal has already returned part of the captured money. The reservation
// has been released, so we can still refund but cannot capture. CDX 2026-12-16
$gateway = new OperationsGateway();
$gateway->api->response = $details;
$gateway->api->response['aggregate']['refundedAmount']['value'] = 5000;
$order->meta['_vipps_checkout'] = true;
$order->method = 'vipps_card';
expect($gateway->process_refund(42, 150.01) instanceof WP_Error, true, 'portal refund limits gateway refund');
expect($gateway->process_refund(42, 0), true, 'zero refund');
expect($gateway->process_refund(42, -1) instanceof WP_Error, true, 'negative refund');
expect($gateway->api->calls, [], 'rejected and zero requests never reach refund endpoint');
$gateway->api->refund_error = new Exception('Simulated refund failure');
expect($gateway->process_refund(42, '150.00') instanceof WP_Error, true, 'failed provider refund');
expect($order->saved['_vipps_refunded'], 5000, 'failed request leaves provider total alone');
$gateway->api->refund_error = null;
expect($gateway->process_refund(42, '150.00'), true, 'retry succeeds');
expect($gateway->api->lookups, 5, 'one financial lookup per request');
expect($gateway->api->calls, array_fill(0, 2, ['refund', 15000, true, '0:test-key']), 'reuse request ID after failure');
expect($order->saved['_vipps_refund_transid'], 1, 'advance refund ID on success');
expect($order->saved['_vipps_refunded'], 20000, 'local refund total after retry');
expect($order->saved['_vipps_refund_remaining'], 0, 'nothing left to refund');

$gateway = new OperationsGateway();
$order = clone $initial;
$gateway->api->response = $details;
$gateway->api->response['aggregate']['cancelledAmount']['value'] = 0;
$gateway->api->response['aggregate']['refundedAmount']['value'] = 20000;
expect($gateway->process_refund(42, 1) instanceof WP_Error, true, 'previous capture fully refunded');
expect($order->get_meta('_vipps_noncapturable'), '', 'no reduction against unrelated reservation');
$order->meta['_vipps_refund_remaining'] = 30000;
foreach ([$incomplete, new Exception('Provider offline')] as $failure) {
    $gateway->api->response = $failure;
    expect($gateway->process_refund(42, 1) instanceof WP_Error, true, 'no fallback to stale amounts');
}
$order->meta['_vipps_api'] = 'banktransfer';
expect($gateway->process_refund(42, 1) instanceof WP_Error, true, 'bank transfer cannot be refunded');
expect($gateway->api->lookups, 3, 'bank transfer skips lookup');
expect($gateway->api->calls, [], 'no unverified refunds');
echo "Gateway refund integration checks passed.\n";

// Re-render the order items after each change, as Woo does on AJAX updates.
// The panel reads local balances. The server must check again on submission. CDX 2026-12-16
function wp_json_encode($value, $flags) { return json_encode($value, $flags); }
function refund_panel($gateway, $order) {
    $before = $gateway->api->lookups;
    ob_start();
    $gateway->show_manual_refund_restriction($order);
    $panel = ob_get_clean();
    expect($gateway->api->lookups, $before, 'no provider lookup for the order screen');
    return $panel;
}
function submit_manual_refund($gateway) {
    try {
        $gateway->woocommerce_create_refund(new stdClass(), ['order_id' => 42, 'refund_payment' => false]);
        return true;
    } catch (Exception $e) {
        return $e->getMessage();
    }
}
$gateway = new OperationsGateway();
$order = clone $initial;
expect(refund_panel($gateway, $order), '', 'older order needs verification');
$gateway->api->response = $authorized;
$blocked = submit_manual_refund($gateway);
expect(is_string($blocked), true, 'uncaptured order blocked');
$panel = refund_panel($gateway, $order);
expect(str_contains($panel, 'button.do-manual-refund') && str_contains($panel, $blocked), true, 'manual button and explanation');
expect(str_contains($panel, 'do-api-refund'), false, 'leave gateway button alone');
$order->method = 'vipps_card';
$gateway->api->response['aggregate']['capturedAmount']['value'] = 20000;
$order->meta['_vipps_capture_complete'] = true;
expect(submit_manual_refund($gateway), $blocked, 'partial capture with stale completion flag');
expect(refund_panel($gateway, $order), $panel, 'card partial capture');
$order->meta['_vipps_noncapturable'] = 10000;
expect(refund_panel($gateway, $order), '', 'only withheld money remains');
expect(submit_manual_refund($gateway), true, 'manual adjustment after earlier reduction');
unset($order->meta['_vipps_noncapturable']);
$gateway->api->response = $details;
expect(submit_manual_refund($gateway), true, 'closed reservation after partial capture');
expect(refund_panel($gateway, $order), '', 'no capture possible after release');
$gateway->api->response = $authorized;
$gateway->api->response['aggregate']['authorizedAmount']['value'] = 30001;
$gateway->api->response['aggregate']['capturedAmount']['value'] = 30000;
expect(submit_manual_refund($gateway), true, 'one surplus øre can only be released');
expect(refund_panel($gateway, $order), '', 'rounding surplus keeps manual refund visible');
$gateway->api->response = new Exception('Provider offline');
expect(submit_manual_refund($gateway), 'Could not verify the payment for a manual refund.', 'reject stale balances');
$lookups = $gateway->api->lookups;
$order->meta['_vipps_api'] = 'banktransfer';
expect(submit_manual_refund($gateway), true, 'manual refund for captured bank transfer');
expect(refund_panel($gateway, $order), '', 'bank transfer has no gateway refund option');
$order = clone $initial;
$order->method = 'vipps_recurring';
expect(submit_manual_refund($gateway), true, 'leave recurring alone');
expect(refund_panel($gateway, $order), '', 'leave recurring panel alone');
expect($gateway->api->lookups, $lookups, 'no ePayment lookup for bank transfer or recurring');
echo "Manual refund eligibility checks passed.\n";

// The status handler refreshes before deciding whether a refund is needed.
// Release the remaining reservation only after any required refund succeeds. CDX 2026-12-16
$gateway = new OperationsGateway();
$gateway->api->response = $authorized;
$order = clone $initial;
$order->status = 'cancelled';
$order->meta['_vipps_capture_complete'] = true;
$gateway->api->response = new Exception('Provider unavailable');
expect($gateway->maybe_cancel_order(42), false, 'failed cancellation lookup');
expect($order->saved['_vipps_capture_complete'], true, 'lookup failure preserves finished capture');
expect($gateway->maybe_cancel_reserved_amount(42), false, 'no release after lookup failure');
$gateway->api->response = $authorized;
$gateway->maybe_cancel_order(42);
expect($gateway->api->calls, [], 'preparing a cancelled order does not itself release funds');
$order->status = 'completed';
expect($gateway->maybe_cancel_reserved_amount(42), false, 'completion requires a capture');
$order->status = 'refunded';
$test_filters['woo_vipps_never_cancel_uncaptured_money'] = true;
expect($gateway->maybe_cancel_reserved_amount(42), false, 'merchant opts out on refund');
$order->status = 'cancelled';
$gateway->api->cancel_error = new Exception('Cancellation refused');
expect($gateway->maybe_cancel_reserved_amount(42), false, 'release error reported');
expect($order->saved['_vipps_cancelled'], 0, 'failed request preserves balances');
expect($order->get_meta('_vipps_cancel_timestamp'), '', 'failed request has no timestamp');
expect(VippsOperations::has_finished_capturing($order), true, 'a failed release never reopens capture');
expect($gateway->capture_payment($order), true, 'a release retry cannot become a capture');
expect(preg_grep('/released from/', $order->notes), [], 'failed request has no success note');
$gateway->api->cancel_error = null;
$gateway->api->response['aggregate']['cancelledAmount']['value'] = 30000;
expect($gateway->maybe_cancel_reserved_amount(42), true, 'cancellation overrides release opt-out');
expect($gateway->api->calls, [['cancel', 1], ['cancel', 1]], 'same request ID on release retry');
expect($order->saved['_vipps_cancelled'], 30000, 'release the entire uncaptured payment');
expect($order->saved['_vipps_capture_remaining'], 0, 'no reservation after cancellation');
expect(array_values(preg_grep('/released from/', $order->notes)), ['300,00 NOK released from the reservation at Vipps.'], 'one release note');
unset($test_filters['woo_vipps_never_cancel_uncaptured_money']);

$gateway = new OperationsGateway();
$order = clone $initial;
$order->status = 'refunded';
$order->meta['_vipps_capture_complete'] = true;
$gateway->api->response = $details;
expect($gateway->maybe_cancel_reserved_amount(42), false, 'old order already released in portal');
expect($gateway->api->lookups, 1, 'recover missing amounts once');
expect($gateway->api->calls, [], 'no unnecessary release');
// The provider may have accepted a request before the connection failed. CDX 2026-12-16
$order = clone $initial;
$order->status = 'cancelled';
$gateway->api->response = $authorized;
$gateway->maybe_cancel_order(42);
$gateway->api->cancel_error = new Exception('Timeout after sending the request');
$gateway->api->response['aggregate']['cancelledAmount']['value'] = 30000;
expect($gateway->maybe_cancel_reserved_amount(42), false, 'timeout is reported');
expect($order->get_meta('_vipps_cancelled'), 30000, 'provider confirms release after timeout');
expect($gateway->maybe_cancel_reserved_amount(42), false, 'confirmed release is not repeated');
expect($gateway->api->calls, [['cancel', 1]], 'only one release request');
echo "Release policy checks passed.\n";

// A custom release status may trigger release but never authorizes it by itself. CDX 2026-12-16
$gateway = new OperationsGateway();
$test_actions = [];
$gateway->register_release_hooks();
expect(array_keys($test_actions), [
    'woocommerce_order_status_completed', 'woocommerce_order_status_refunded', 'woocommerce_order_status_cancelled',
], 'default release hooks');

$test_actions = [];
$test_filters['woo_vipps_release_statuses'] = ['shipped', 'refunded', 'cancelled'];
$gateway = new OperationsGateway();
$gateway->register_release_hooks();
unset($test_filters['woo_vipps_release_statuses']);
expect(isset($test_actions['woocommerce_order_status_completed']), false, 'removed status has no release hook');
$shipped = $test_actions['woocommerce_order_status_shipped'][99];
$order = clone $initial;
$order->status = 'shipped';
$gateway->api->response = $authorized;
expect($shipped(42), false, 'custom status alone cannot enable release');
$order->meta['_vipps_capture_complete'] = true;
expect($shipped(42), false, 'custom status requires actual capture');
$order->meta['_vipps_captured'] = 29999;
$order->status = 'completed';
expect($shipped(42), false, 'recheck current status against configured list');
$order->status = 'shipped';
$test_filters['woo_vipps_never_cancel_uncaptured_money'] = true;
expect($shipped(42), false, 'custom status respects merchant opt-out');
unset($test_filters['woo_vipps_never_cancel_uncaptured_money']);
expect($shipped(42), true, 'custom status releases remaining reservation');
expect($gateway->api->calls, [['cancel', 1]], 'custom release status never starts capture');
echo "Custom release status checks passed.\n";
