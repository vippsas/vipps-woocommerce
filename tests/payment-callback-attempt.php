<?php

// CLI regression check for a callback job that runs after payment is retried. CDX 2026-12-11
if (PHP_SAPI !== 'cli') {
    exit;
}

define('ABSPATH', dirname(__DIR__) . '/');

class WC_Payment_Gateway {}

class WC_Order {
    public array $meta = ['_vipps_orderid' => 'attempt-a'];
    public string $status = 'pending';
    public array $notes = [];

    public function get_id() { return 42; }
    public function get_status() { return $this->status; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function delete_meta_data($key) { unset($this->meta[$key]); }
    public function save_meta_data() {}
    public function add_order_note($note) { $this->notes[] = $note; }
}

require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

class TestCallbackGateway extends WC_Gateway_Vipps {
    public array $processed = [];

    public function __construct() {}
    public function get_keyset() { return ['test-msn' => [], 'other-msn' => []]; }
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type = 'info') {}
    public function set_order_status_by_payment_details($order, $data, $allow_retry = true) {
        $this->processed[] = [$data['orderId'], $data['state']];
        $order->status = $data['state'] === 'AUTHORIZED' ? 'processing' : 'failed';
        return true;
    }
}

function __($message, $domain) { return $message; }
function wc_get_order($id) { return $id === 42 ? $GLOBALS['order'] : null; }
function clean_post_cache($id) {}
function do_action($hook, ...$args) {}
function as_schedule_single_action($time, $hook, $args, $group, $unique) {
    expect($hook, 'woo_vipps_action_process_callback', 'scheduled hook');
    expect($group, 'woo-vipps', 'scheduled group');
    $GLOBALS['jobs'][] = $args;
    return count($GLOBALS['jobs']);
}

function expect($actual, $expected, string $label): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$Vipps = new class {
    public function createCallbackSignal($order, $status) {}
};
$order = new WC_Order();
$gateway = new TestCallbackGateway();
$jobs = [];
$first = ['orderId' => 'attempt-a', 'merchantSerialNumber' => 'test-msn', 'name' => 'TERMINATED',
    'amount' => ['currency' => 'NOK', 'value' => 12000]];
$second = array_replace($first, ['orderId' => 'attempt-b', 'name' => 'AUTHORIZED']);

expect($gateway->handle_callback($first, $order, false, true), true, 'enqueue attempt A');
expect($jobs[0], ['order_id' => 42, 'is_checkout' => false, 'is_webhook' => true,
    'payment_reference' => 'attempt-a', 'payment_msn' => 'test-msn'], 'job is bound to attempt A');

$order->update_meta_data('_vipps_orderid', 'attempt-b');
expect($gateway->action_process_callback(...array_values($jobs[0])), false, 'ignore A after B starts');
expect($order->status, 'pending', 'A does not fail B');
expect($gateway->processed, [], 'A did not reach reconciliation');
expect($order->get_meta('_vipps_callback_data'), $first, 'stale job did not modify stored data');

$wrong_payload = array_replace($jobs[0], ['payment_reference' => 'attempt-b']);
expect($gateway->action_process_callback(...array_values($wrong_payload)), false, 'B job cannot use A payload');
expect($gateway->processed, [], 'mismatched payload did not reach reconciliation');

$order->update_meta_data('_vipps_msn', 'test-msn');
$wrong_merchant = array_replace($second, ['merchantSerialNumber'=>'other-msn']);
expect($gateway->handle_callback($wrong_merchant, $order, false, true), false, 'reject another configured MSN');
expect(count($jobs), 1, 'wrong merchant not queued');
expect($order->get_meta('_vipps_callback_data'), $first, 'wrong merchant cannot overwrite callback data');
expect($gateway->handle_callback($second, $order, false, true), true, 'enqueue attempt B');
expect($gateway->action_process_callback(...array_values($jobs[0])), false, 'ignore A with B payload present');
expect($order->status, 'pending', 'A does not process B early');
$order->status = 'processing';
expect($gateway->action_process_callback(...array_values($jobs[0])), false, 'ignore A for a completed B');
expect($order->get_meta('_vipps_callback_data'), $second, 'A does not clear B payload');
$order->status = 'pending';

expect($gateway->action_process_callback(42, false, true), false, 'ignore jobs without a reference');
expect($order->get_meta('_vipps_callback_data'), $second, 'unscoped job does not clear B payload');
$stale = array_replace($jobs[1], ['payment_msn'=>'other-msn']);
expect($gateway->action_process_callback(...array_values($stale)), false, 'stale job with identical reference');
$order->update_meta_data('_vipps_msn', 'other-msn');
expect($gateway->action_process_callback(...array_values($jobs[1])), false, 'order merchant changed after scheduling');
expect($order->get_meta('_vipps_callback_data'), $second, 'wrong merchant cannot clear stored payload');
$order->update_meta_data('_vipps_msn', 'test-msn');
$gateway->action_process_callback(...array_values($jobs[1]));
expect($gateway->processed, [['attempt-b', 'AUTHORIZED']], 'matching job processes B once');
expect($order->status, 'processing', 'B uses its own authorization');
expect($order->get_meta('_vipps_callback_data'), '', 'B clears its processed data');
expect($gateway->action_process_callback(...array_values($jobs[1])), false, 'duplicate job finds no payload');
expect($gateway->processed, [['attempt-b', 'AUTHORIZED']], 'duplicate job does not reconcile');

echo "Queued callbacks are scoped to their payment attempt.\n";
