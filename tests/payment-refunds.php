<?php

// Exercise the gateway in Woo's status hook order without moving money. CDX 2026-12-16
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
class WC_Payment_Gateway {}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

class WC_Order {
    public $id;
    public $status = 'refunded';
    public $refunded = 0;
    public $notes = [];
    public $meta = [
        '_vipps_orderid' => 'test', '_vipps_status' => 'AUTHORIZED', '_vipps_api' => 'epayment',
        '_vipps_captured' => 1000, '_vipps_refund_remaining' => 1000,
        '_vipps_capture_complete' => true, '_vipps_capture_remaining' => 1,
    ];
    public function __construct($id) { $this->id = $id; }
    public function get_id() { return $this->id; }
    public function get_payment_method() { return 'vipps'; }
    public function get_status() { return $this->status; }
    public function get_total() { return 10; }
    public function get_total_refunded() { return $this->refunded; }
    public function get_currency() { return 'NOK'; }
    public function get_date_created() { return new DateTime(); }
    public function get_items($types) { return []; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function add_order_note($note) { $this->notes[] = $note; }
    public function save() {}
}

class RefundGateway extends WC_Gateway_Vipps {
    public $fail = true;
    public $requests = [];
    public $releases = [];
    public function __construct() {
        $this->register_refunded_status_hooks();
        $this->api = new class {
            public function epayment_get_payment($order) {
                return ['reference' => 'test', 'state' => 'AUTHORIZED', 'aggregate' => [
                    'authorizedAmount' => ['value' => 1001],
                    'capturedAmount' => ['value' => 1000],
                    'refundedAmount' => ['value' => $order->refunded * 100],
                    'cancelledAmount' => ['value' => 0],
                ]];
            }
        };
    }
    public function update_vipps_payment_details($order, $details = null) { return $order; }
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type = 'info') {}
    public function refund_payment($order, $amount = 0, $cents = false) {
        $this->requests[] = [$amount, $cents];
        if ($this->fail) throw new Exception('Test refund failed');
        return true;
    }
    public function cancel_payment($order) { $this->releases[] = $order->id; return true; }
}

class WP_Error {
    private $message;
    public function __construct($code, $message) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function __($message, $domain) { return $message; }
function wc_get_order($id) { return $GLOBALS['orders'][$id]; }
function wc_format_decimal($amount) { return (string) round($amount, 6); }
function wc_switch_to_site_locale() {}
function wc_restore_locale() {}
function apply_filters($hook, $value) { return $value; }
function add_action($hook, $callback, $priority = 10, $args = 1) {
    $GLOBALS['hooks'][$hook][$priority][] = $callback;
}
function doing_action($hook) { return $hook === 'woocommerce_order_status_refunded' && $GLOBALS['in_status']; }

// Model Woo's pre-save check and removal of the provisional refund after a gateway error. CDX 2026-12-16
function wc_create_refund($args) {
    global $gateway, $attempts;
    $attempts[] = $args;
    $order = wc_get_order($args['order_id']);
    try {
        $gateway->woocommerce_create_refund(new stdClass(), $args);
    } catch (Exception $e) {
        return new WP_Error('refund', $e->getMessage());
    }
    if (!empty($args['refund_payment'])) {
        $result = $gateway->process_refund($order->id, $args['amount']);
        if (is_wp_error($result)) return $result;
    }
    $order->refunded += $args['amount'];
    return new stdClass();
}

function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
}

$gateway = new RefundGateway();
$orders = [1 => new WC_Order(1), 2 => new WC_Order(2)];
$manual = ['order_id' => 1, 'amount' => 10, 'line_items' => []];
// Woo's priority 10 handler sees the entire outstanding balance after failure. CDX 2026-12-16
add_action('woocommerce_order_status_refunded', function ($id) use ($manual) {
    check(!is_wp_error(wc_create_refund(['order_id' => 2] + $manual)), 'Independent manual refund blocked');
    check(is_wp_error(wc_create_refund($manual)), 'Woo recorded a manual refund after the gateway failed');
});
add_action('woocommerce_order_status_refunded', [$gateway, 'maybe_cancel_reserved_amount'], 99);
$in_status = true;
ksort($hooks['woocommerce_order_status_refunded']);
foreach ($hooks['woocommerce_order_status_refunded'] as $callbacks) {
    foreach ($callbacks as $callback) $callback(1);
}
$in_status = false;
check($gateway->requests === [[1000, true]], 'Expected a failed gateway request');
check($orders[1]->refunded === 0 && $orders[1]->notes, 'Failed refund must leave the balance and a note');
check(!$orders[1]->meta['_vipps_capture_complete'] && !$gateway->releases, 'Released after failure');
check(!is_wp_error(wc_create_refund($manual)), 'Later manual correction blocked');

$orders[3] = new WC_Order(3);
$orders[3]->status = 'cancelled';
$gateway->maybe_cancel_order(3);
$gateway->maybe_cancel_reserved_amount(3);
check(!$gateway->releases && !$orders[3]->meta['_vipps_capture_complete'], 'Released after cancellation refund failed');

$attempts = [];
$gateway->fail = false;
$gateway->requests = [];
$orders[4] = new WC_Order(4);
$orders[4]->refunded = 4;
$orders[4]->meta['_vipps_capture_complete'] = false;
$gateway->maybe_refund_order(4);
check($orders[4]->refunded == 10 && $orders[4]->meta['_vipps_capture_complete'], 'Remaining refund failed');
$gateway->maybe_refund_order(4);
$orders[4]->refunded = 10.00000000001;
$gateway->maybe_refund_order(4);
check(count($attempts) === 1 && $gateway->requests === [[600, true]], 'Expected one request for the remaining amount');
echo "Payment refund checks passed.\n";
