<?php

// Exercise the gateway in Woo's status hook order without moving money. CDX 2026-12-16
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
define('DAY_IN_SECONDS', 86400);
class WC_Payment_Gateway {}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

class WC_Order {
    public $id;
    public $age = 0;
    public $status = 'refunded';
    public $method = 'vipps';
    public $total = 10;
    public $refunded = 0;
    public $notes = [];
    public $meta = [
        '_vipps_orderid' => 'test', '_vipps_status' => 'AUTHORIZED', '_vipps_api' => 'epayment',
        '_vipps_captured' => 1000, '_vipps_refund_remaining' => 1000,
        '_vipps_capture_complete' => true, '_vipps_capture_remaining' => 1,
    ];
    public function __construct($id) { $this->id = $id; }
    public function get_id() { return $this->id; }
    public function get_payment_method() { return $this->method; }
    public function get_status() { return $this->status; }
    public function get_total() { return $this->total; }
    public function get_order_key() { return 'order-key'; }
    public function get_total_refunded() { return $this->refunded; }
    public function get_currency() { return 'NOK'; }
    public function get_date_created() { return new DateTime("-$this->age days"); }
    public function get_items($types) { return []; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function add_order_note($note, $customer = false) {
        check(!$customer, 'Private refund information sent to customer');
        $this->notes[] = $note;
    }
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
function did_action($hook) { return 0; }
function wc_get_price_decimals() { return 2; }
function number_format_i18n($amount, $decimals) { return number_format($amount, $decimals, ',', ' '); }
function wc_switch_to_site_locale() {}
function wc_restore_locale() {}
function apply_filters($hook, $value) { return $value; }
function add_action($hook, $callback, $priority = 10, $args = 1) {
    $GLOBALS['hooks'][$hook][$priority][] = $callback;
}
function doing_action($hook) { return $hook === 'woocommerce_order_status_refunded' && $GLOBALS['in_status']; }

// Model Woo's pre-save check and removal of the provisional refund after a gateway error. CDX 2026-12-16
function wc_create_refund($args) {
    global $gateway, $attempts, $refund_id;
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
    $gateway->note_manual_refund(++$refund_id, $args);
    return new stdClass();
}

function check($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
}

$refund_id = 0;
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
check(VippsOperations::has_finished_capturing($orders[1]), 'Failed refund reopened capture');
check(!$gateway->releases, 'Released after failure');
check(!is_wp_error(wc_create_refund($manual)), 'Later manual correction blocked');

$orders[20] = new WC_Order(20);
$orders[20]->meta['_vipps_status'] = 'UNRECOGNIZED';
$in_status = true;
check($gateway->maybe_refund_order(20) === false, 'unknown state permitted a status refund');
check(is_wp_error(wc_create_refund(['order_id' => 20] + $manual)), 'unknown state allowed automatic manual refund');
$in_status = false;
$orders[20]->status = 'cancelled';
check($gateway->maybe_cancel_order(20) === false, 'unknown state permitted cancellation');
check($gateway->maybe_cancel_reserved_amount(20) === false, 'unknown state permitted release');
check(count($gateway->requests) === 1 && !$gateway->releases, 'unknown state moved money');

$orders[3] = new WC_Order(3);
$orders[3]->status = 'cancelled';
$gateway->maybe_cancel_order(3);
$gateway->maybe_cancel_reserved_amount(3);
check(VippsOperations::has_finished_capturing($orders[3]), 'Failed cancellation refund reopened capture');
check(!$gateway->releases, 'Released after cancellation refund failed');

// An accidental cancellation of an old completed order must not use release
// permission left over from its original capture. CDX 2026-12-16
$orders[8] = new WC_Order(8);
$orders[8]->status = 'cancelled';
$orders[8]->age = 31;
$before_cancel = $gateway->requests;
$gateway->maybe_cancel_order(8);
$gateway->maybe_cancel_reserved_amount(8);
check($gateway->requests === $before_cancel && !$gateway->releases, 'Old order automatically refunded or released');
check(str_contains($orders[8]->notes[0], 'older than 30 days'), 'Age warning missing');
check(VippsOperations::has_finished_capturing($orders[8]), 'Age safeguard reopened capture');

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
// Retry on the same order after an earlier failure. The old block should
// last only until the required refund succeeds. CDX 2026-12-16
$gateway->maybe_cancel_order(3);
$orders[3]->meta += ['_vipps_amount'=>1001, '_vipps_refunded'=>1000, '_vipps_cancelled'=>0];
$gateway->maybe_cancel_reserved_amount(3);
check($gateway->releases === [3], 'Successful retry did not permit release');

// Iver's Express order reserved one øre more than Woo's total. Only the
// manual refund should remain in the provider's retained balance. CDX 2026-12-16
$gateway = new class extends WC_Gateway_Vipps {
    public function __construct() {
        $this->api = new class {
            public $captured = 0;
            public $cancelled = 0;
            public $refunded = 0;
            public function epayment_get_payment($order) {
                return ['reference' => 'test', 'state' => 'AUTHORIZED', 'aggregate' => [
                    'authorizedAmount' => ['value' => 25838],
                    'capturedAmount' => ['value' => $this->captured],
                    'refundedAmount' => ['value' => $this->refunded],
                    'cancelledAmount' => ['value' => $this->cancelled],
                ]];
            }
            public function epayment_capture_payment($order, $amount, $requestid) {
                $this->captured += $amount;
            }
            public function epayment_cancel_payment($order, $requestid) {
                $this->cancelled = 25838 - $this->captured;
            }
            public function epayment_refund_payment($order, $requestid, $amount) {
                check(is_int($amount) && $amount > 0, 'Expected positive refund in minor units');
                $this->refunded += $amount;
            }
        };
    }
    public function get_payment_method_name() { return 'Vipps'; }
    public function get_vipps_order_status($order, $statusdata = null) { return 'AUTHORIZED'; }
    public function log($what, $type = 'info') {}
    public function update_vipps_payment_details($order, $details = null) {
        return $details ? parent::update_vipps_payment_details($order, $details) : $order;
    }
};
$refund_id = 7342;
$order = $orders[5] = new WC_Order(5);
$order->status = 'processing';
$order->total = 258.37;
$order->meta = ['_vipps_orderid' => 'test', '_vipps_api' => 'epayment', '_vipps_status' => 'AUTHORIZED'];
$manual = ['order_id' => 5, 'amount' => '46.50'];
check(is_wp_error(wc_create_refund($manual)) && !$order->notes, 'Rejected manual refund left a note');
check(!is_wp_error(wc_create_refund(['order_id' => 5, 'amount' => '11.88', 'refund_payment' => true])), 'Pre-capture refund failed');
check($order->get_meta('_vipps_noncapturable') === 1188, 'Wrong pre-capture reduction');
$order->status = 'completed';
$gateway->maybe_capture_payment(5);
$gateway->maybe_cancel_reserved_amount(5);
$release_notes = array_slice($order->notes, -1);
check($release_notes === ['11,89 NOK released from the reservation at Vipps.'], 'Missing release amount');
check(!preg_grep('/Payment cancelled|cancelled to free up/', $order->notes), 'Misleading cancellation note');
check($gateway->api->captured === 24649 && $gateway->api->cancelled === 1189, 'Rounding surplus should be released');
check(!is_wp_error(wc_create_refund($manual)), 'Manual refund failed');
check($gateway->api->refunded === 0, 'Manual refund moved money');
$order->status = 'refunded';
$gateway->maybe_refund_order(5);
$gateway->maybe_cancel_reserved_amount(5);
check($gateway->api->refunded === 19999, 'Incorrect final gateway refund');
check(round($order->refunded * 100) == 25837, 'Outstanding Woo balance');
check($order->get_meta('_vipps_refund_remaining') == 4650, 'Provider should retain the manual amount');
$gateway->note_manual_refund(7344, ['refund_id' => 7344] + $manual);
$notes = preg_grep('/refunded manually/', $order->notes);
check(count($notes) === 1 && reset($notes) === '46,50 NOK refunded manually', 'Expected one localized manual refund note');
$order->method = 'vipps_card';
$gateway->note_manual_refund(7350, $manual);
check(end($order->notes) === '46,50 NOK refunded manually', 'Missing card refund note');
$count = count($order->notes);
$order->method = 'vipps_recurring';
$gateway->note_manual_refund(7351, $manual);
check(count($order->notes) === $count, 'Unrelated gateway logged a manual refund');
echo "Payment refund checks passed.\n";

// Exercise Woo's pre-delete filter separately from the order editor. A null
// result lets Woo proceed with deletion. A false result vetoes it. CDX 2026-12-16
function add_filter($hook, $callback, $priority = 10, $args = 1) {
    add_action($hook, $callback, $priority, $args);
}

class WC_Order_Refund {
    private $parent;
    private $processed;
    public function __construct($parent, $processed) {
        $this->parent = $parent;
        $this->processed = $processed;
    }
    public function get_parent_id($context) { return $this->parent; }
    public function get_refunded_payment($context) { return $this->processed; }
}

VippsOperations::register_refund_deletion_hooks();
$before = $hooks['woocommerce_before_delete_order'][PHP_INT_MAX][0];
$after = $hooks['woocommerce_delete_order'][0][0];
$delete = $hooks['woocommerce_pre_delete_order_refund'][10][0];
$orders[6] = new WC_Order(6);
$orders[6]->meta['_vipps_captured'] = 0;
$orders[6]->meta['_vipps_noncapturable'] = 1188;
$orders[7] = new WC_Order(7);
$orders[7]->method = 'vipps_card';
$withheld = new WC_Order_Refund(6, true);
$paid = new WC_Order_Refund(7, true);
$manual = new WC_Order_Refund(7, false);
check($delete(null, $withheld) === false, 'Deletion would obscure the reduction in future capture');
check($delete(null, $paid) === false, 'Deletion would obscure a card refund');
check($delete(null, $manual) === null, 'Manual correction or failed attempt blocked');
check($delete(false, $manual) === false, 'Existing manual refund veto lost');
check($delete(null, new WC_Order_Refund(5, true)) === null, 'Recurring refund blocked');
check($delete(null, new WC_Order_Refund(0, true)) === null, 'Unattached refund blocked');
$before(6);
check($delete(null, $withheld) === null, 'Parent deletion would orphan the refund');
check($delete(null, $paid) === false, 'Parent deletion affected another order');
$before(7);
check($delete(null, $paid) === null, 'Nested parent deletion blocked');
$after(7);
check($delete(null, $paid) === false && $delete(null, $withheld) === null, 'Nested cleanup lost parent scope');
$after(6);
check($delete(null, $withheld) === false, 'Parent deletion exception outlived the operation');
echo "Refund deletion checks passed.\n";
