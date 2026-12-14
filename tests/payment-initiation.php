<?php

// CLI regression checks for the production gateway and API client with local WooCommerce and HTTP fixtures. CDX 2026-12-11
if (PHP_SAPI !== 'cli') {
    exit;
}

define('ABSPATH', dirname(__DIR__) . '/');
define('WC_VERSION', 'test');
define('WOO_VIPPS_VERSION', 'test');

class WC_Payment_Gateway {}

class WC_Order {
    public array $meta;
    public array $saved_meta;
    public array $notes = [];
    public string $transaction_id = '';

    public function __construct(public string $status = 'pending', private string $method = 'vipps', array $meta = []) {
        $this->meta = $this->saved_meta = $meta;
    }

    public function get_id() { return 42; }
    public function get_order_key() { return 'order-key'; }
    public function get_payment_method() { return $this->method; }
    public function get_status() { return $this->status; }
    public function has_status($statuses) { return in_array($this->status, (array) $statuses, true); }
    public function set_status($status) { $this->status = $status; }
    public function update_status($status, $note) { $this->set_status($status); $this->add_order_note($note); $this->save(); }
    public function get_currency() { return 'NOK'; }
    public function get_total() { return '120.00'; }
    public function get_meta($name) { return $this->meta[$name] ?? ''; }
    public function update_meta_data($name, $value) { $this->meta[$name] = $value; }
    public function delete_meta_data($name) { unset($this->meta[$name]); }
    public function set_transaction_id($reference) { $this->transaction_id = $reference; }
    public function add_order_note($note) { $this->notes[] = $note; }
    public function save_meta_data() { $this->saved_meta = $this->meta; }
    public function save() { $this->save_meta_data(); }
}

class WC_Countries {
    public function get_allowed_countries() { return ['NO' => 'Norway']; }
}

class WC_Session_Handler {
    private array $data = [];
    public function get($key) { return $this->data[$key] ?? null; }
    public function set($key, $value) { $this->data[$key] = $value; }
    public function save_data() {}
    public function get_session_cookie() { return ['customer', 'session-expiry', 'session-expiring', 'hash']; }
}

require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

class TestPaymentGateway extends WC_Gateway_Vipps {
    public function __construct() { $this->api = new TestPaymentApi($this); }
    public function get_merchant_serial() { return '111111'; }
    public function get_orderprefix() { return 'test'; }
    public function get_key($msn = '') { return 'test-subscription-key'; }
    public function apiurl($msn = '') { return 'https://vipps.test'; }
    public function payment_callback_url($token = '', $reference = 0) { return 'https://shop.test/callback'; }
    public function shipping_details_callback_url($token = '', $reference = 0) { return 'https://shop.test/shipping'; }
    public function get_option($key, $empty_value = null) { return $empty_value; }
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type = 'info') {}
}

class TestPaymentApi extends VippsApi {
    public function get_access_token($msn = '', $force = 0) { return 'test-token'; }
    public function get_receipt_data($order) { return []; }
}

class TestPaymentFacade extends Vipps {
    public function payment_return_url() { return 'https://shop.test/return'; }
    public function createCallbackSignal($order, $ok = 0) {}
}

function WC() { return $GLOBALS['woo']; }
function wc_get_order($id) {
    expect($id, $GLOBALS['order']->get_id(), 'order fetched');
    return $GLOBALS['order'];
}
function __($message, $domain) { return $message; }
function get_current_user_id() { return 0; }
function get_bloginfo($field) { return 'test'; }
function home_url() { return 'https://shop.test'; }
function wp_hash_password($token) { return hash('sha256', $token); }
function wc_format_decimal($value, $decimals) { return $value; }
function wc_add_notice($message, $type) { $GLOBALS['notices'][] = [$message, $type]; }
function add_query_arg($key, $value, $url = null) {
    return is_array($key) ? $value . '?' . http_build_query($key)
        : $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query([$key => $value]);
}

function has_filter($hook) { return $hook === 'woo_vipps_lock_order'; }
function has_action($hook) { return $hook === 'woo_vipps_unlock_order'; }
function apply_filters($hook, $value, ...$args) {
    if ($hook === 'woo_vipps_lock_order') {
        expect([$value, ...$args], [42, 10, 5000], 'order lock argument contract');
        if ($GLOBALS['lock_held']) {
            return false;
        }
        return $GLOBALS['lock_held'] = true;
    }
    return $value;
}
function do_action($hook, ...$args) {
    $GLOBALS['actions'][] = [$hook, $args];
    if ($hook === 'woo_vipps_unlock_order') {
        expect($GLOBALS['lock_held'], true, 'a held lock is released');
        $GLOBALS['lock_held'] = false;
    }
}

function is_wp_error($result) { return false; }
function wp_remote_retrieve_response_code($result) { return $result['status']; }
function wp_remote_retrieve_response_message($result) { return 'test response'; }
function wp_remote_retrieve_headers($result) { return ['content-type' => 'application/json']; }
function wp_remote_retrieve_body($result) { return json_encode($result['body'], JSON_THROW_ON_ERROR); }
function wp_remote_request($url, $args) {
    $GLOBALS['requests'][] = [$url, $args];
    if ($args['method'] === 'GET') {
        return $GLOBALS['status_response'];
    }

    expect($args['method'], 'POST', 'new ePayment request method');
    $body = json_decode($args['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($GLOBALS['order']->saved_meta['_vipps_orderid'], $body['reference'], 'reference saved before the POST');
    if ($GLOBALS['overlap']) {
        $GLOBALS['overlap'] = false;
        expect($GLOBALS['gateway']->process_payment(42), [], 'second start with a busy lock');
        expect(count($GLOBALS['requests']), 1, 'blocked start made no request');
        expect($GLOBALS['lock_held'], true, 'blocked start left the first lock held');
    }

    return ['status' => 201, 'body' => ['redirectUrl' => 'https://pay.test/' . $body['reference']]];
}

function expect($actual, $expected, string $label): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function setup_payment(WC_Order $test_order, string $remote_state = 'CREATED', int $response_code = 200): void {
    $GLOBALS['gateway'] = new TestPaymentGateway();
    $GLOBALS['Vipps'] = new TestPaymentFacade();
    $GLOBALS['woo'] = (object) ['session' => new WC_Session_Handler(), 'customer' => null];
    $GLOBALS['order'] = $test_order;
    $GLOBALS['status_response'] = ['status' => $response_code,
        'body' => ['reference' => $test_order->get_meta('_vipps_orderid'), 'state' => $remote_state, 'aggregate' => []]];
    $GLOBALS['requests'] = $GLOBALS['actions'] = $GLOBALS['notices'] = [];
    $GLOBALS['lock_held'] = $GLOBALS['overlap'] = false;
    $_POST = [];
}

function expect_new_payment(array $request, string $reference, string $key, string $type = 'WALLET'): void {
    [$url, $args] = $request;
    $data = json_decode($args['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($url, 'https://vipps.test/epayment/v1/payments', 'payment endpoint');
    expect($args['headers']['Idempotency-Key'], $key, 'idempotency key');
    expect($data['reference'], $reference, 'sent reference');
    expect($data['paymentMethod']['type'], $type, 'payment type');
    expect($GLOBALS['order']->saved_meta['_vipps_orderid'], $reference, 'saved reference');
    expect($GLOBALS['order']->transaction_id, $reference, 'WooCommerce transaction ID');
    expect($GLOBALS['order']->saved_meta['_vipps_orderurl'], 'https://pay.test/' . $reference, 'saved redirect');
    expect($GLOBALS['order']->saved_meta['_vipps_status'], 'INITIATE', 'saved provider status');
    expect($GLOBALS['lock_held'], false, 'lock released');
}

$reference = 'test0042';
$old_url = 'https://pay.test/original';
$existing = ['_vipps_orderid' => $reference, '_vipps_init_timestamp' => 123, '_vipps_orderurl' => $old_url];

foreach (['vipps' => 'WALLET', 'vipps_card' => 'CARD'] as $method => $type) {
    setup_payment(new WC_Order('pending', $method));
    expect($gateway->process_payment(42), ['result' => 'success', 'redirect' => 'https://pay.test/' . $reference], 'fresh result');
    expect(count($requests), 1, 'one fresh request');
    expect_new_payment($requests[0], $reference, 'order-key', $type);
    expect(array_column($actions, 0), ['woo_vipps_before_process_payment', 'woo_vipps_before_redirect_to_vipps', 'woo_vipps_unlock_order'], 'fresh hook order');
    expect($woo->session->get('_vipps_session_orders'), [42 => 1], 'order available to session status checks');
    expect(isset($order->saved_meta['_vipps_sessiondata']), false, 'ordinary payment skips shipping session');
    expect($woo->session->get('express_customer_id'), null, 'ordinary payment leaves Express customer untouched');
    $data = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
    parse_str(parse_url($data['returnUrl'], PHP_URL_QUERY), $return_args);
    expect($order->saved_meta['_vipps_limited_session'], wp_hash_password($return_args['ls']), 'browser return token retained');
}
echo "Fresh wallet and card starts passed.\n";

foreach ([true, false] as $needs_shipping) {
    setup_payment(new WC_Order('pending', 'vipps', ['_vipps_express_checkout' => 1, '_vipps_needs_shipping' => $needs_shipping]));
    expect($gateway->process_payment(42)['result'], 'success', 'Express start');
    expect(json_decode($order->saved_meta['_vipps_sessiondata'], true), $woo->session->get_session_cookie(), 'Express session saved for finalization');
    expect($woo->session->get('express_customer_id'), 0, 'Express guest customer recorded');
}
echo "Express session storage with and without physical shipping passed.\n";

setup_payment(new WC_Order('pending', 'vipps', $existing));
expect($gateway->process_payment(42), ['result' => 'success', 'redirect' => $old_url], 'open-session reuse');
expect(count($requests), 1, 'reuse only polls');
expect($requests[0][1]['method'], 'GET', 'reuse request method');
expect($order->saved_meta, $existing, 'attempt metadata unchanged on reuse');
expect($lock_held, false, 'reuse releases lock');

setup_payment(new WC_Order('failed', 'vipps', $existing + ['_vipps_retry_count' => 1, '_vipps_attempt_finalized' => true]), 'EXPIRED');
expect($gateway->process_payment(42), ['result' => 'success', 'redirect' => 'https://pay.test/' . $reference . '-2'], 'expired attempt redirect');
expect(count($requests), 2, 'retry polls then starts');
expect_new_payment($requests[1], $reference . '-2', 'order-key-2');
expect($order->saved_meta['_vipps_retry_count'], 2, 'incremented retry index');
expect(isset($order->saved_meta['_vipps_attempt_finalized']), false, 'new attempt clears finalized marker');
expect($order->status, 'pending', 'retry moves failed order back to pending');

setup_payment(new WC_Order('failed', 'vipps', $existing + ['_vipps_express_checkout' => 1, '_vipps_shipping_set' => true]), 'EXPIRED');
expect($gateway->process_payment(42)['result'], 'success', 'retry after Express finalization');
expect(isset($order->saved_meta['_vipps_sessiondata']), false, 'finalized retry skips shipping session');

setup_payment(new WC_Order('pending', 'vipps', $existing), 'CREATED', 502);
expect($gateway->process_payment(42), [], 'status lookup error result');
expect($order->status, 'cancelled', 'default outcome after a status lookup error');
expect(count($requests), 1, 'status lookup error made no new request');
expect($lock_held, false, 'failed lookup releases lock');
echo "Reuse, expired-attempt retry, and status-lookup failure passed.\n";

foreach (['AUTHORIZED', 'CAPTURED'] as $state) {
    $original_session = ['_vipps_limited_session' => 'original-hash'];
    setup_payment(new WC_Order('failed', 'vipps', $existing + $original_session), $state);
    $result = $gateway->process_payment(42);
    expect($result['result'], 'success', 'paid-attempt result');
    expect($result['vippsMerchantReturnUrl'], $result['redirect'], 'paid-attempt redirect');
    expect(str_starts_with($result['redirect'], 'https://shop.test/return?ls='), true, 'merchant return target');
    parse_str(parse_url($result['redirect'], PHP_URL_QUERY), $return_args);
    expect($return_args['id'], '42', 'merchant return order ID');
    expect($order->saved_meta['_vipps_recovery_session'], wp_hash_password($return_args['ls']), 'recovery token stored as hash');
    expect($order->saved_meta['_vipps_limited_session'], $original_session['_vipps_limited_session'], 'original return remains valid');
    expect($order->saved_meta['_vipps_orderid'], $reference, 'original reference retained');
    expect($order->status, 'pending', 'failed order eligible for recovery');
    expect(count($requests), 1, 'paid recovery made no new payment request');
    expect($lock_held, false, 'paid recovery releases lock');
}
echo "Authorized and captured order recovery passed.\n";

setup_payment(new WC_Order());
$overlap = true;
expect($gateway->process_payment(42)['result'], 'success', 'first overlapping request completes');
expect(count($requests), 1, 'one request during overlap');
expect(array_column($notices, 1), ['error'], 'blocked start gets an error notice');
expect($lock_held, false, 'first start releases lock');
$status_response['body']['reference'] = $reference;
expect($gateway->process_payment(42)['redirect'], 'https://pay.test/' . $reference, 'later attempt reuses saved redirect');
expect($requests[1][1]['method'], 'GET', 'later attempt only polls');
echo "Overlapping starts through the lock hooks passed.\n";
