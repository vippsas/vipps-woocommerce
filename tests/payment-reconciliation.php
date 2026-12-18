<?php

// Exercise the public entry points with local order, provider and REST fixtures. CDX 2026-12-14
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
class WC_Payment_Gateway {}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

class WC_Order {
    public $paid = null;
    public $completed = null;
    public function get_date_paid($context) { return $this->paid; }
    public function get_date_completed($context) { return $this->completed; }
    public $status = 'pending';
    public $meta = ['_vipps_status' => 'INITIATE', '_vipps_api' => 'epayment'];
    public $completions = 0;
    public $stay_pending = false;

    public function __construct(public int $id, public string $method = 'vipps') {
        $this->meta['_vipps_orderid'] = "ref-$id";
        $this->meta['_vipps_init_timestamp'] = time() - 600;
        $GLOBALS['orders'][$id] = $this;
    }

    public function get_id() { return $this->id; }
    public function get_currency() { return 'NOK'; }
    public function get_payment_method() { return $this->method; }
    public function has_shipping_address() { return false; }
    public function has_billing_address() { return false; }
    public function get_status() { return $this->status; }
    public function get_meta($name) { return $this->meta[$name] ?? ''; }
    public function update_meta_data($name, $value) { $this->meta[$name] = $value; }
    public function delete_meta_data($name) { unset($this->meta[$name]); }
    public function update_status($status, $note) {
        expect($this->get_meta('_vipps_attempt_finalized'), '', 'no marker before status change');
        if (!$this->stay_pending) $this->status = $status;
    }
    public function save() {}
    public function save_meta_data() {}
    public $notes = [];
    public function add_order_note($note) { return array_push($this->notes, $note); }
    public function payment_complete() {
        expect($this->get_meta('_vipps_attempt_finalized'), '', 'no marker during payment_complete');
        if ($this->stay_pending) return false;
        if ($this->get_meta('_vipps_express_checkout')) {
            expect($this->get_meta('_vipps_shipping_set'), true, 'shipping before completion');
        }
        if ($this->get_meta('_vipps_status') === 'SALE') {
            expect($this->get_meta('_vipps_captured'), 12000, 'captured amount visible at Woo completion');
        }
        $this->completions++;
        $this->status = 'processing';
    }
}

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function number_format_i18n($amount, $decimals) { return number_format($amount, $decimals, ',', ' '); }
function __($message, $domain) { return $message; }
function wc_get_order($id) { return $GLOBALS['orders'][$id]; }
function wc_get_orders($args) {
    expect($args['status'], 'pending', 'scan status');
    expect($args['limit'], -1, 'scan limit');
    return array_filter($GLOBALS['orders'], fn($o) => $o->method === $args['payment_method'] && $o->status === 'pending');
}
function clean_post_cache($id) {}
function do_action($hook, ...$args) { $GLOBALS['actions'][$hook][] = $args; }
function apply_filters($hook, $value, ...$args) {
    if ($hook === 'woo_vipps_cancel_failed_orders') $GLOBALS['failures'][] = $args[1];
    return $value;
}
function get_rest_url($site, $route, $scheme) { return $route; }
function is_wp_error($response) { return false; }
function wp_remote_post($url, $args) {
    expect($url, Vipps::get_rest_url('v1', '/order-set-shipping'), 'shipping route');
    $data = $args['body']['vipps_order_data'];
    expect($data['orderId'], $data['reference'], 'legacy order ID');
    expect($data['status'], $data['state'], 'legacy payment status');
    expect($data['transactionLogHistory'], [], 'legacy transaction log');
    expect(array_key_exists('epaymentLog', $data), true, 'ePayment log placeholder');
    expect(isset($data['transactionSummary']['remainingAmountToCapture']), true, 'legacy summary');
    expect(isset($data['_vipps_reconstructed_aggregate']), false, 'internal source flag stays local');
    $order = clone wc_get_order($args['body']['order_id']);
    expect($order->get_meta('_vipps_attempt_finalized'), '', 'background still awaiting shipping');
    if ($GLOBALS['shipping_succeeds']) $order->meta['_vipps_shipping_set'] = true;
    $GLOBALS['orders'][$order->id] = $order;
    return ['response' => ['code' => 504], 'body' => 'timeout'];
}

function details($id, $state) {
    $data = ['reference' => "ref-$id", 'status' => $state, 'state' => $state,
        'shippingDetails' => ['city' => 'Oslo'], 'userDetails' => [],
        'paymentDetails' => ['state' => $state, 'paymentMethod' => 'WALLET',
            'amount' => ['currency' => 'NOK', 'value' => 12000], 'aggregate' => []]];
    if ($state === 'AUTHORIZED') {
        $data['transactionSummary'] = ['capturedAmount' => 0, 'refundedAmount' => 0, 'cancelledAmount' => 0,
            'remainingAmountToCapture' => 12000, 'remainingAmountToRefund' => 0];
    }
    return $data;
}

class ReconciliationGateway extends WC_Gateway_Vipps {
    public $states = [];
    public $aggregates = [];
    public $polls = [];
    public $missing_shipping = false;
    public $interrupt_shipping = false;
    public $skip_shipping = false;
    public static $locked = false;
    public function __construct() {}
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type = 'info') {}
    public function get_option($key, $empty_value = null) { return 'failed'; }
    public static function lockOrder($order, $seconds = 30, $wait_for_milliseconds = 0) {
        if (self::$locked) return false;
        return self::$locked = true;
    }
    public static function unlockOrder($lock) { self::$locked = false; }
    public function get_payment_details($order) {
        $this->polls[] = $order->id;
        $state = $this->states[$order->id];
        if ($state instanceof Exception) throw $state;
        if ($state === 'CANCEL') return ['state' => 'CANCEL', 'status' => 'CANCEL'];
        $data = details($order->id, $state);
        if (isset($this->aggregates[$order->id])) {
            $data['paymentDetails']['aggregate'] = $this->aggregates[$order->id];
        }
        if ($state === 'SALE') {
            $data['transactionSummary'] = ['capturedAmount' => 12000, 'refundedAmount' => 0, 'remainingAmountToCapture' => 0, 'remainingAmountToRefund' => 12000];
        }
        if ($this->missing_shipping) unset($data['shippingDetails']);
        return $data;
    }
    public function reset_erroneous_payment_method($order) {}
    public function payment_complete($order, $transactionid = '') {
        if ($order->get_meta('_vipps_callback_data') && $order->get_meta('_vipps_status') === 'AUTHORIZED') {
            (new VippsOperations())->get_accounting($order);
        }
        $order->payment_complete();
    }
    public function set_order_shipping_details($order, $shipping, $user, $billing=false, $alldata=null, $assigncustomer=true) {
        if ($this->interrupt_shipping) throw new RuntimeException('shipping interrupted');
        expect($order->get_meta('_vipps_attempt_finalized'), '', 'return waits for shipping');
        if (!$this->skip_shipping) $order->meta['_vipps_shipping_set'] = true;
    }
}

class ReconciliationVipps extends Vipps {
    public function __construct() {}
    public function woocommerce_before_thankyou($orderid) { throw new RuntimeException('premature thank you'); }
    public function gateway() { return $GLOBALS['gateway']; }
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type = 'info') {}
}

$Vipps = new ReconciliationVipps();
$gateway = new ReconciliationGateway();
$order = new WC_Order(1);
foreach (['CREATED', new Exception('temporary')] as $state) {
    $gateway->states[1] = $state;
    expect($gateway->poll_and_check_order_status($order), 'pending', 'wait on return');
    expect($order->get_meta('_vipps_attempt_finalized'), '', 'waiting leaves attempt open');
    expect($gateway::$locked, false, 'unlock on early return');
}
$order->meta['_vipps_express_checkout'] = true;
$gateway->states[1] = 'AUTHORIZED';
expect($gateway->poll_and_check_order_status($order), 'processing', 'Express return');
expect((bool) $order->get_meta('_vipps_attempt_finalized'), true, 'successful Express return finalized');
expect($actions['woo_vipps_express_checkout_get_order_status'][0], [details(1, 'AUTHORIZED')], 'Express hook');
$order->meta['_vipps_callback_data'] = ['orderId' => 'ref-1'];
$gateway->action_process_callback(1, false, true, 'ref-1');
expect($order->completions, 1, 'late callback after return');
expect($order->get_meta('_vipps_callback_data'), '', 'late callback cleanup');

$order = new WC_Order(2);
$gateway->states[2] = 'TERMINATED';
expect($gateway->poll_and_check_order_status($order), 'failed', 'retryable failure on return');
$order = new WC_Order(3);
$order->meta['_vipps_callback_data'] = ['orderId' => 'ref-3', 'reference' => 'ref-3',
    'name' => 'TERMINATED', 'amount' => ['value' => 12000, 'currency' => 'NOK']];
$gateway->action_process_callback(3, false, true, 'ref-3');
expect($order->status, 'failed', 'retryable failure by webhook');
expect($failures, ['cancelled', 'cancelled'], 'return and callback pass the same interpreted status');
expect($order->get_meta('_vipps_status'), 'TERMINATED', 'callback retains provider status');

$order = new WC_Order(4);
$order->meta['_vipps_express_checkout'] = true;
$order->meta['_vipps_callback_data'] = ['orderId' => 'ref-4', 'reference' => 'ref-4',
    'sessionState' => 'PaymentSuccessful', 'paymentMethod' => 'Wallet',
    'paymentDetails' => details(4, 'AUTHORIZED')['paymentDetails']];
$shipping_succeeds = false;
$gateway->action_process_callback(4, true, false, 'ref-4');
$order = wc_get_order(4);
expect($order->status, 'pending', 'missing background shipping');
expect($order->get_meta('_vipps_attempt_finalized'), '', 'eligible for recovery');
expect(isset($order->meta['_vipps_callback_data']), true, 'retain failed payload');
$shipping_succeeds = true;
$gateway->action_process_callback(4, true, false, 'ref-4');
expect(wc_get_order(4)->completions, 1, 'shipping persisted despite timeout');

$order = new WC_Order(5);
$order->meta['_vipps_attempt_finalized'] = time();
$order = new WC_Order(6);
$order->meta['_vipps_init_timestamp'] = time();
$order = new WC_Order(7);
$order->meta['_vipps_orderid'] = '';
new WC_Order(8);
new WC_Order(9, 'vipps_card');
$gateway->polls = [];
$gateway->states = [8 => 'AUTHORIZED', 9 => 'EXPIRED'];
$Vipps->cron_check_for_missing_callbacks();
expect($gateway->polls, [8, 9], 'scan skips ineligible orders and continues');
expect(wc_get_order(8)->completions, 1, 'missing callback recovery');
expect(wc_get_order(9)->status, 'cancelled', 'scan disables retry');
expect($failures, ['cancelled', 'cancelled', 'cancelled'], 'periodic failure filter also receives interpreted status');
expect(wc_get_order(9)->get_meta('_vipps_status'), 'EXPIRED', 'scan retains provider status');
// The periodic failsafe must still see an authorized order if return shipping never finished. CDX 2026-12-14
foreach ([10 => 'AUTHORIZED', 11 => 'SALE', 12 => 'AUTHORIZED'] as $id => $state) {
    $order = new WC_Order($id);
    $order->meta['_vipps_express_checkout'] = true;
    $gateway->states[$id] = $state;
    $gateway->missing_shipping = $id === 10;
    $gateway->interrupt_shipping = $id === 11;
    $gateway->skip_shipping = $id === 12;
    try {
        expect($gateway->poll_and_check_order_status($order), 'pending', 'return awaiting address');
        expect($gateway->interrupt_shipping, false, 'expected shipping interruption');
    } catch (RuntimeException $e) {
        expect($e->getMessage(), 'shipping interrupted', 'shipping exception');
        expect($gateway->interrupt_shipping, true, 'unexpected shipping interruption');
    }
    expect($gateway::$locked, false, 'return releases lock');
    expect($order->get_meta('_vipps_status'), $state, 'provider status recorded');
    expect($order->get_meta('_vipps_attempt_finalized'), '', 'interrupted return remains recoverable');
    expect($order->completions, 0, 'no premature completion');
}
$gateway->missing_shipping = $gateway->interrupt_shipping = $gateway->skip_shipping = false;
$gateway->polls = [];
$Vipps->cron_check_for_missing_callbacks();
expect($gateway->polls, [10, 11, 11, 12], 'scan retries incomplete returns and refreshes the direct sale');
foreach ([10, 11, 12] as $id) {
    expect(wc_get_order($id)->completions, 1, 'recovered after shipping');
    expect((bool) wc_get_order($id)->get_meta('_vipps_attempt_finalized'), true, 'recovered attempt finalized');
}
$order = new WC_Order(13);
$order->meta['_vipps_express_checkout'] = true;
$order->meta['_vipps_init_timestamp'] = time() - 91 * 60;
$gateway->states[13] = 'AUTHORIZED';
$gateway->missing_shipping = true;
expect($gateway->poll_and_check_order_status($order), 'cancelled', 'poll reports expired cancellation');
expect($order->status, 'cancelled', 'expired session without an address');
expect((bool) $order->get_meta('_vipps_attempt_finalized'), true, 'expired cancellation finalized');
$order = new WC_Order(14);
$gateway->states[14] = 'SALE';
$gateway->polls = [];
expect($gateway->poll_and_check_order_status($order), 'processing', 'direct sale on return');
expect($gateway->polls, [14], 'return reuses direct sale details');
// Exercise the return controller with authorization already stored but shipping still unavailable. CDX 2026-12-14
function sanitize_text_field($value) { return $value; }
function wp_check_password($value, $hash) { return $value === $hash; }
function WC() { return $GLOBALS['wc']; }
function plugins_url($path, $file) { return $path; }
function wp_register_script(...$args) {}
function wp_enqueue_script($handle, ...$args) { $GLOBALS['scripts'][] = $handle; }
function add_filter($name, $callback) { $GLOBALS['filters'][$name] = $callback; }
$wc = (object) ['session' => new class {
    public function has_session() { return true; }
    public function get($key) { return []; }
    public function set($key, $value) {}
    public function save_data() {}
}];
$order = new WC_Order(15);
$order->meta['_vipps_express_checkout'] = true;
$order->meta['_vipps_limited_session'] = 'test';
$order->meta['_vipps_status'] = 'AUTHORIZED';
$gateway->states[15] = 'AUTHORIZED';
$gateway->polls = [];
$_GET = ['id' => 15, 'ls' => 'test'];
$controller = new ReflectionMethod(Vipps::class, 'handle_payment_poll_and_redirect');
if (PHP_VERSION_ID < 80100) $controller->setAccessible(true);
$controller->invoke($Vipps);
expect($gateway->polls, [15], 'one poll on return');
expect($scripts, ['check-vipps'], 'waiting page while shipping unavailable');
expect($order->completions, 0, 'no completion without shipping');
expect($Vipps->check_order_status($order), 'pending', 'waiting page stays pending');
$gateway->missing_shipping = false;
expect($Vipps->check_order_status($order), 'processing', 'unchanged authorization resumes shipping');
expect($gateway->polls, [15, 15, 15], 'one lookup per waiting check');
expect($order->completions, 1, 'recovered once');
$order->status = 'pending';
expect($Vipps->check_order_status($order), 'pending', 'finalized attempt left alone');
expect($order->completions, 1, 'no duplicate completion');

foreach (['AUTHORIZED', 'SALE', 'REFUNDED'] as $state) {
    $order = new WC_Order(16);
    $order->meta['_vipps_status'] = $gateway->states[16] = $state;
    $gateway->poll_and_check_order_status($order, true);
    expect($order->completions, $state === 'REFUNDED' ? 0 : 1, 'unchanged ' . $state);
}
$order = new WC_Order(17);
$order->meta['_vipps_status'] = $gateway->states[17] = 'AUTHORIZED';
$gateway->polls = [];
expect(VippsPaymentLifecycle::get_payment_status($gateway, $order), 'authorized', 'read stored status');
expect($gateway->polls, [], 'stored status never polls');
expect($order->status, 'pending', 'stored status leaves order untouched');
expect($gateway->check_payment_status($order), 'authorized', 'legacy check returns current status');
expect($gateway->polls, [17], 'legacy check still polls a pending authorization');
expect($order->completions, 1, 'legacy check can complete payment');

// The refund panel must recognize a fresh authorization without a manual refresh. CDX 2026-12-17
$order = new WC_Order(18);
$gateway->states[18] = 'AUTHORIZED';
$gateway->polls = [];
expect($gateway->poll_and_check_order_status($order), 'processing', 'ordinary authorization');
$operations = new VippsOperations();
$balances = $operations->get_accounting($order);
expect($balances->get_remaining_reserved_amount(), 12000, 'reservation saved from return poll');
expect($operations->can_refund_manually($order, $balances), false, 'manual refund unavailable before capture');
expect($gateway->polls, [18], 'reuse the authorization response');
foreach ([
    'initiated' => ['CREATED', 'INITIATE', 'REGISTER', 'REGISTERED'],
    'authorized' => ['AUTHORIZED', 'AUTHORISED', 'RESERVE', 'RESERVED', 'CAPTURED', 'REFUNDED'],
    'cancelled' => ['ABORTED', 'EXPIRED', 'TERMINATED', 'CANCEL', 'CANCELLED', 'VOID', 'AUTOREVERSAL',
                    'AUTOCANCEL', 'AUTO_CANCEL', 'RESERVE_FAILED', 'FAILED', 'REJECTED'],
    'complete' => ['SALE'],
    'unknown' => [null, '', 'UNRECOGNIZED'],
] as $outcome => $states) {
    foreach ($states as $state) expect($gateway->interpret_vipps_order_status($state), $outcome, 'interpret ' . $state);
}

$order = new WC_Order(19);
$gateway->states[19] = 'UNRECOGNIZED';
$original = $order->meta;
expect($gateway->poll_and_check_order_status($order), 'pending', 'unrecognized status on return');
expect($gateway->set_order_status_by_payment_details($order, details(19, 'UNRECOGNIZED'), false), false, 'unresolved recovery');
expect($order->meta, $original, 'retain last known state and leave recovery open');
$gateway->states[19] = 'AUTHORIZED';
expect($gateway->poll_and_check_order_status($order), 'processing', 'recover after an unknown state');
expect($order->completions, 1, 'complete exactly once');
// Woo may leave the attempt pending even after Vipps has supplied a final result. CDX 2026-12-17
foreach ([20 => 'AUTHORIZED', 21 => 'SALE', 22 => 'TERMINATED'] as $id => $state) {
    $order = new WC_Order($id);
    $gateway->states[$id] = $state;
    $order->stay_pending = true;
    expect($gateway->poll_and_check_order_status($order), 'pending', "incomplete return $state");
    expect($order->get_meta('_vipps_attempt_finalized'), '', "return keeps $state recoverable");
    $order->stay_pending = false;
    $Vipps->check_status_of_pending_order($order, false);
    expect($order->status, $state === 'TERMINATED' ? 'cancelled' : 'processing', "periodic recovery $state");
    expect((bool) $order->get_meta('_vipps_attempt_finalized'), true, "recovery marks $state");
}
$order = new WC_Order(23);
$order->meta['_vipps_callback_data'] = ['orderId' => 'ref-23', 'reference' => 'ref-23',
    'name' => 'AUTHORIZED', 'amount' => ['value' => 12000, 'currency' => 'NOK']];
$order->stay_pending = true;
$gateway->action_process_callback(23, false, true, 'ref-23');
expect($order->get_meta('_vipps_attempt_finalized'), '', 'incomplete callback remains recoverable');
expect(isset($order->meta['_vipps_callback_data']), true, 'retain payload when Woo stays pending');
$order->stay_pending = false;
$gateway->states[23] = 'AUTHORIZED';
expect($gateway->poll_and_check_order_status($order), 'processing', 'return recovers incomplete callback');
expect((bool) $order->get_meta('_vipps_attempt_finalized'), true, 'return marks recovered payment');
$order = new WC_Order(24);
$gateway->states[24] = 'CANCEL';
$order->stay_pending = true;
$Vipps->check_status_of_pending_order($order, false);
expect($order->get_meta('_vipps_attempt_finalized'), '', 'pending cancellation remains recoverable');
$order->stay_pending = false;
$Vipps->check_status_of_pending_order($order, false);
expect($order->status, 'cancelled', 'periodic cancellation without transaction details');
expect((bool) $order->get_meta('_vipps_attempt_finalized'), true, 'periodic cancellation finalizes attempt');

// A short CANCEL response resolves the attempt without supplying new transaction data. CDX 2026-12-17
foreach ([30 => 'failed', 31 => 'cancelled'] as $id => $expected) {
    $order = new WC_Order($id);
    $gateway->states[$id] = 'CANCEL';
    $saved = ['_vipps_amount' => 6038, '_vipps_currency' => 'NOK', '_vipps_callback_timestamp' => 123];
    $order->meta += $saved;
    $allow_retry = $expected === 'failed';
    expect($gateway->poll_and_check_order_status($order, $allow_retry), $expected, 'return respects retry policy');
    expect($order->get_meta('_vipps_status'), 'CANCEL', 'return retains synthetic cancellation');
    foreach ($saved as $key => $value) {
        expect($order->get_meta($key), $value, "short cancellation preserves $key");
    }
    expect((bool) $order->get_meta('_vipps_attempt_finalized'), true, 'return finalizes cancelled attempt');
}

// Capture what was known at the first check, even if the lookup fails. CDX 2026-12-17
foreach ([25 => 'No callback received from Vipps.', 26 => 'Callback received from Vipps, but the order is still pending.'] as $id => $message) {
    $order = new WC_Order($id);
    if ($id === 26) $order->meta['_vipps_callback_received_at'] = time();
    $gateway->states[$id] = new Exception('temporary');
    $Vipps->check_status_of_pending_order($order, false);
    $started = $order->get_meta('_vipps_periodic_check_started');
    expect((bool) $started, true, 'first periodic check recorded despite lookup failure');
    $order->meta['_vipps_callback_received_at'] = time();
    $gateway->states[$id] = 'CREATED';
    $Vipps->check_status_of_pending_order($order, false);
    expect($order->notes, ["Periodic payment check started. $message"], 'one diagnostic note per attempt');
    expect($order->get_meta('_vipps_periodic_check_started'), $started, 'preserve first check time');
    expect(array_slice($gateway->polls, -2), [$id, $id], 'periodic polling continues');
}
// Both kinds of callback and a provider lookup must give the refund panel usable balances. CDX 2026-12-17
expect($operations->get_accounting(wc_get_order(4))->get_remaining_reserved_amount(), 12000, 'hosted callback authorization');
$gateway->polls = [];
foreach ([27 => false, 28 => true] as $id => $express) {
    $order = new WC_Order($id);
    $order->meta['_vipps_express_checkout'] = $express;
    $order->meta['_vipps_callback_data'] = ['orderId' => "ref-$id", 'reference' => "ref-$id",
        'name' => 'AUTHORIZED', 'amount' => ['value' => 6038, 'currency' => 'NOK']];
    $gateway->action_process_callback($id, false, true, "ref-$id");
    $order = wc_get_order($id);
    $balances = $operations->get_accounting($order);
    expect($balances->get_remaining_reserved_amount(), 6038, 'callback uses the authorized amount');
    expect($operations->can_refund_manually($order, $balances), false, 'no manual refund before capture');
}
expect($gateway->polls, [], 'initializing callback balances needs no lookup');

$order = new WC_Order(29);
$gateway->states[29] = 'AUTHORIZED';
$gateway->aggregates[29] = [
    'authorizedAmount' => ['value'=>12000], 'capturedAmount' => ['value'=>5000],
    'refundedAmount' => ['value'=>700], 'cancelledAmount' => ['value'=>200],
];
$order->stay_pending = true;
$Vipps->check_status_of_pending_order($order, false);
expect($operations->get_accounting($order)->get_remaining_reserved_amount(), 6800, 'periodic lookup saves reported balances');
$order->stay_pending = false;
$order->meta['_vipps_callback_data'] = ['orderId' => 'ref-29', 'reference' => 'ref-29',
    'name' => 'AUTHORIZED', 'amount' => ['value' => 12000, 'currency' => 'NOK']];
$gateway->action_process_callback(29, false, true, 'ref-29');
expect($order->get_meta('_vipps_captured'), 5000, 'callback preserves capture');
expect($order->get_meta('_vipps_refunded'), 700, 'callback preserves refund');
expect($order->get_meta('_vipps_cancelled'), 200, 'callback preserves release');
expect($order->get_meta('_vipps_refund_remaining'), 4300, 'callback preserves remaining refundable amount');
echo "Return, delayed processing and periodic recovery checks passed.\n";

// Releasing the reservation must leave captured money alone, even after a refund. CDX 2026-12-15
$gateway->api = new class {
    public function epayment_cancel_payment($order, $requestid) { return []; }
    public function epayment_get_payment($order) { throw new Exception('Status temporarily unavailable'); }
};
foreach ([
    // Authorized, captured, refunded, expected cancelled (øre). CDX 2026-12-15
    [30000, 20000, 0, 10000],
    [30000, 20000, 20000, 10000],
    [6038, 6037, 0, 1],
    [30000, 0, 0, 30000],
] as [$authorized, $captured, $refunded, $cancelled]) {
    $order = new WC_Order(18);
    $gateway->states[18] = 'AUTHORIZED';
    $order->meta['_vipps_cancelled'] = 0;
    $order->meta['_vipps_amount'] = $authorized;
    $order->meta['_vipps_captured'] = $captured;
    $order->meta['_vipps_refunded'] = $refunded;
    $order->meta['_vipps_capture_remaining'] = $authorized - $captured;
    expect($gateway->cancel_payment($order), true, 'release reservation');
    expect($order->get_meta('_vipps_cancelled'), $cancelled, 'cancelled amount');
    expect(array_key_exists('_vipps_cancel_remaining', $order->meta), false, 'no duplicate reservation on release');
    expect($order->get_meta('_vipps_capture_remaining'), 0, 'remaining to capture');
}
echo "Reservation release checks passed.\n";

// Exercise Woo's stock hold independently of the return poll. CDX 2026-12-17
require_once ABSPATH . 'payment/api/VippsAPIException.class.php';
$gateway->api = new class {
    public $result;
    public $calls = [];
    private function lookup($type) {
        $this->calls[] = $type;
        if ($this->result instanceof Exception) throw $this->result;
        return $this->result;
    }
    public function epayment_get_payment($order) { return $this->lookup('payment'); }
    public function checkout_get_session_info($order) { return $this->lookup('session'); }
};
$order = new WC_Order(19, 'other');
expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, true, $order), true, 'other gateway');
$order->method = 'vipps_card';
expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, false, $order), false, 'prior veto');
$order->status = 'processing';
expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, true, $order), true, 'leave processing alone');
expect($gateway->api->calls, [], 'no unnecessary lookup');
$order->status = 'pending';
foreach (['CREATED'=>false, 'AUTHORIZED'=>false, 'EXPIRED'=>true, 'UNRECOGNIZED'=>false] as $state => $cancel) {
    $gateway->api->result = ['state'=>$state];
    expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, true, $order), $cancel, $state);
}
foreach ([null, [], ['reference'=>'ref-19'], ['state'=>null], ['state'=>'']] as $result) {
    $gateway->api->result = $result;
    expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, true, $order), false, 'missing ePayment state protects order');
}
$order->method = 'vipps';
$order->meta['_vipps_express_checkout'] = true;
foreach ([false, true] as $hosted) {
    $order->meta['_vipps_checkout_session'] = $hosted;
    foreach ([402=>true, 404=>true, 502=>false] as $code => $cancel) {
        $gateway->api->result = new VippsAPIException();
        $gateway->api->result->responsecode = $code;
        expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, true, $order), $cancel, "lookup $code");
        expect(end($gateway->api->calls), $hosted ? 'session' : 'payment', 'stock hold lookup');
    }
}
foreach (['PaymentInitiated'=>false, 'PaymentSuccessful'=>false, 'SessionCreated'=>true, 'SessionExpired'=>true, 'PaymentTerminated'=>true] as $state => $cancel) {
    $gateway->api->result = ['sessionState'=>$state];
    expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, true, $order), $cancel, $state);
}
foreach (['ERROR'=>false, 'EXPIRED'=>true] as $result => $cancel) {
    $gateway->api->result = $result;
    expect(VippsPaymentLifecycle::cancel_unpaid_order($Vipps, true, $order), $cancel, "hosted session result $result");
}
echo "Stock hold checks passed.\n";

// A cart change detaches the old session even if Vipps cannot confirm the outcome. CDX 2026-12-17
$hosted = new class extends VippsCheckout {
    public function gateway() { return $GLOBALS['gateway']; }
    public function log($what, $type='info') {}
};
$wc->session = new class {
    public $data = [];
    public function set($key, $value) { $this->data[$key] = $value; }
};
foreach (['ERROR', new Exception('offline'), ['sessionState'=>'PaymentSuccessful'],
    ['sessionState'=>'PaymentInitiated'], 'EXPIRED', ['sessionState'=>'SessionCreated']] as $result) {
    $order = new class(32) extends WC_Order {
        public function set_status($status, $note, $manual) { $this->status = $status; }
    };
    $order->meta['_vipps_checkout_session'] = ['token'=>'saved'];
    $wc->session->data = ['vipps_checkout_current_pending'=>32, 'vipps_address_hash'=>'hash'];
    $gateway->api->result = $result;
    $hosted->abandonVippsCheckoutOrder($order);
    $cancel = $result === 'EXPIRED' || $result === ['sessionState'=>'SessionCreated'];
    expect($wc->session->data, ['vipps_checkout_current_pending'=>0, 'vipps_address_hash'=>false], 'detach hosted session');
    expect($order->status, $cancel ? 'cancelled' : 'pending', 'abandon only an unpaid session');
    expect((bool) $order->get_meta('_vipps_delendum'), $cancel, 'protect unresolved order from cleanup');
}
echo "Hosted Checkout abandonment checks passed.\n";
