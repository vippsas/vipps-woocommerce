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
    public $paid = null;
    public $completed = null;
    public function get_date_paid($context) { return $this->paid; }
    public function get_date_completed($context) { return $this->completed; }
    public array $meta;
    public array $saved_meta;
    public array $notes = [];
    public array $shipping = [];
    public array $products = [];
    public function get_items($type = 'line_item') {
        if ($type === 'line_item') return $this->products;
        return $type === 'shipping' ? $this->shipping : [];
    }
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
    public function get_billing_country() { return 'NO'; }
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
    public function get_allowed_countries() { return ['NO' => 'Norway', 'DK' => 'Denmark', 'SE' => 'Sweden']; }
    public function get_shipping_countries() { return ['NO' => 'Norway', 'DK' => 'Denmark']; }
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
    public $selected = '111111';
    public function get_merchant_serial() { return $this->selected; }
    public function get_keyset() {
        return [111111=>['testmode'=>1], 222222=>['testmode'=>0], 333333=>['testmode'=>1]];
    }
    public function get_orderprefix() { return 'test'; }
    public function get_key($msn = '') { return isset($this->get_keyset()[$msn]) ? 'key-' . $msn : false; }
    public function apiurl($msn = '') { return $this->get_keyset()[$msn]['testmode'] ? 'https://vipps.test' : 'https://live.test'; }
    public function get_clientid($msn = '') { return 'client-' . $msn; }
    public function get_secret($msn = '') { return 'secret-' . $msn; }
    public function payment_callback_url($token = '', $reference = 0) { return 'https://shop.test/callback'; }
    public function shipping_details_callback_url($token = '', $reference = 0) { return 'https://shop.test/shipping'; }
    public $receipts = 'yes';
    public function get_option($key, $empty_value = null) { return $key === 'sendreceipts' ? $this->receipts : $empty_value; }
    public function order_add_vipps_categories($order) {}
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type = 'info') {}
}

class TestPaymentApi extends VippsApi {
    public function get_access_token($msn = '', $force = 0) { return 'token-' . $msn; }
}

class TestPaymentFacade extends Vipps {
    public function payment_return_url() { return 'https://shop.test/return'; }
}

class VippsCheckout {
    public static function instance() { return new self(); }
    public function external_payment_methods() { return []; }
}
function is_checkout_pay_page() { return true; }
function get_query_var($key) { return 42; }
function absint($id) { return abs((int) $id); }
function wc_clean($value) { return $value; }
function sanitize_text_field($value) { return trim($value); }
function wc_terms_and_conditions_page_id() { return 10; }
function wc_get_product($id) { return $id === 123 ? new stdClass() : false; }
function get_permalink($id) { return $id === 123 ? 'https://shop.test/product' : 'https://shop.test/terms'; }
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
    if ($hook === 'woo_vipps_customerInteraction') {
        expect([$value, ...$args], ['CUSTOMER_NOT_PRESENT', 42], 'interaction filter default and order ID');
        return $GLOBALS['interaction'] ?? $value;
    }
    if ($hook === 'woo_vipps_payment_customer_data') {
        expect($args, [42], 'customer filter order ID');
        $GLOBALS['customer_input'] = $value;
        return $GLOBALS['customer_override'] ?? $value;
    }
    if ($hook === 'woo_vipps_order_giftcard_amount') return $GLOBALS['gift_card'] ?? $value;
    if ($hook === 'woo_vipps_order_terminalid') return $GLOBALS['terminal'] ?? $value;
    if ($hook === 'woo_vipps_checkout_countries' && isset($GLOBALS['exclude_country'])) {
        expect($args, [42], 'country filter receives the order ID');
        return array_diff($value, [$GLOBALS['exclude_country']]);
    }
    if ($hook === 'woo_vipps_send_receipt') return $GLOBALS['receipt_override'] ?? $value;
    if ($hook === 'woo_vipps_payment_expires_at') return $GLOBALS['expiry'] ?? $value;
    if ($hook === 'woo_vipps_epayment_initiate_payment_data' && !empty($GLOBALS['strip_receipt'])) {
        unset($value['receipt']);
    }
    if ($hook === 'woo_vipps_payment_metadata') {
        $GLOBALS['metadata_calls'][] = [$value, ...$args];
        return $GLOBALS['custom_metadata'] ?? $value;
    }
    if ($hook === 'woo_vipps_epayment_initiate_payment_data' && isset($GLOBALS['payload_metadata'])) {
        $value['metadata'] = $GLOBALS['payload_metadata'];
    }
    if ($hook === 'woo_vipps_orderid' && isset($GLOBALS['reference_filter'])) {
        return ($GLOBALS['reference_filter'])($value, ...$args);
    }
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

class WP_Error {
    public function get_error_message() { return 'Connection timed out'; }
}
function is_wp_error($result) { return $result instanceof WP_Error; }
function sanitize_title($value) { return $value; }
function get_transient($name) { return false; }
function update_option($name, $value, $autoload) { $GLOBALS['options'][$name] = $value; }
function wp_remote_retrieve_response_code($result) { return $result['status']; }
function wp_remote_retrieve_response_message($result) { return 'test response'; }
function wp_remote_retrieve_headers($result) { return ['content-type' => 'application/json']; }
function wp_remote_retrieve_body($result) { return json_encode($result['body'], JSON_THROW_ON_ERROR); }
function wp_remote_request($url, $args) {
    $GLOBALS['requests'][] = [$url, $args];
    if (!str_ends_with($url, '/epayment/v1/payments') && !str_ends_with($url, '/checkout/v3/session')) {
        return $GLOBALS['status_response'];
    }

    expect($args['method'], 'POST', 'new ePayment request method');
    $body = json_decode($args['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($GLOBALS['order']->saved_meta['_vipps_orderid'], $body['reference'], 'reference saved before the POST');
    expect($GLOBALS['order']->saved_meta['_vipps_msn'], $args['headers']['Merchant-Serial-Number'], 'MSN saved with reference before POST');
    if (!empty($GLOBALS['interrupt'])) return new WP_Error();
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
    expect($GLOBALS['order']->saved_meta['_vipps_status'], 'CREATED', 'saved provider status');
    expect($GLOBALS['lock_held'], false, 'lock released');
}

$reference = 'test0042';
$old_url = 'https://pay.test/original';
$existing = ['_vipps_orderid' => $reference, '_vipps_init_timestamp' => 123, '_vipps_callback_received_at' => 124, '_vipps_periodic_check_started' => 125, '_vipps_orderurl' => $old_url];

// Exercise the real gateway and API client together. The Woo order total is
// 120 NOK even when direct callers normally supply øre. CDX 2026-12-22
foreach ([[0, true, 12000], [null, false, 12000], ['1.25', false, 125], [125, true, 125]] as [$amount, $cents, $expected]) {
    setup_payment(new WC_Order('processing', 'vipps', $existing + ['_vipps_captured' => 12000]));
    expect($gateway->refund_payment($order, $amount, $cents), true, 'direct refund succeeds');
    $body = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($body['modificationAmount'], ['value' => $expected, 'currency' => 'NOK'], 'refund sent in øre');
    expect($order->saved_meta['_vipps_refunded'], $expected, 'saved refund matches request');
    expect($order->saved_meta['_vipps_refund_remaining'], 12000 - $expected, 'remaining refundable balance');
}
setup_payment(new WC_Order('processing', 'vipps', $existing));
foreach ([[0], [-1], [1.25], [125, false]] as $args) {
    try {
        $gateway->api->epayment_refund_payment($order, 'refund', ...$args);
        throw new RuntimeException('Invalid API refund accepted');
    } catch (InvalidArgumentException $expected_error) {
        expect($requests, [], 'invalid refund rejected before HTTP');
    }
}
echo "Gateway refund defaults and API amounts passed.\n";

foreach (['vipps' => 'WALLET', 'vipps_card' => 'CARD'] as $method => $type) {
    setup_payment(new WC_Order('pending', $method));
    expect($gateway->process_payment(42), ['result' => 'success', 'redirect' => 'https://pay.test/' . $reference], 'fresh result');
    expect(count($requests), 1, 'one fresh request');
    expect_new_payment($requests[0], $reference, 'order-key', $type);
    expect($order->saved_meta['_vipps_receipt_sent'], true, 'receipt sent at initiation');
    expect(array_column($actions, 0), ['woo_vipps_before_process_payment', 'woo_vipps_before_redirect_to_vipps', 'woo_vipps_unlock_order'], 'fresh hook order');
    $gateway->payment_complete_at_shutdown(42, 'order-key');
    expect(count($requests), 1, 'no duplicate receipt after payment');
    expect($woo->session->get('_vipps_session_orders'), [42 => 1], 'order available to session status checks');
    expect(isset($order->saved_meta['_vipps_sessiondata']), false, 'ordinary payment skips shipping session');
    expect($woo->session->get('express_customer_id'), null, 'ordinary payment leaves Express customer untouched');
    $data = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($data['customerInteraction'] ?? null, 'CUSTOMER_NOT_PRESENT', 'online interaction at request root');
    expect(array_key_exists('customer', $data), false, 'omit customer without a phone');
    parse_str(parse_url($data['returnUrl'], PHP_URL_QUERY), $return_args);
    expect($order->saved_meta['_vipps_limited_session'], wp_hash_password($return_args['ls']), 'browser return token retained');
}
echo "Fresh wallet and card starts passed.\n";

$interaction = 'CUSTOMER_PRESENT';
foreach (['91234567', 'invalid'] as $phone) {
    setup_payment(new WC_Order());
    $_POST['vippsphone'] = $phone;
    $gateway->process_payment(42);
    $data = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($data['customerInteraction'], 'CUSTOMER_PRESENT', 'in-store override at request root');
    $expected_customer = $phone === 'invalid' ? [] : ['phoneNumber' => '4791234567'];
    expect($customer_input, $expected_customer, 'customer filter receives only identity data');
    expect($data['customer'] ?? null, $expected_customer ?: null, 'omit empty customer after normalization');
}
$customer_override = ['phoneNumber' => '4798765432'];
setup_payment(new WC_Order());
$_POST['vippsphone'] = '91234567';
$gateway->process_payment(42);
$data = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
expect($data['customer'], $customer_override, 'customer filter can replace the normalized number');
unset($interaction, $customer_override, $customer_input);

// Custom fields cannot displace the Woo ID. The final payload filter
// retains control over the entire request. CDX 2026-12-22
$four_fields = ['a'=>'one', 'b'=>'two', 'c'=>'three', 'd'=>'four'];
$invalid_fields = [str_repeat('x', 101)=>'long key', 'long value'=>str_repeat('x', 501)];
foreach ([
    [[], null, []],
    [$invalid_fields, null, []],
    [['orderid'=>'wrong'] + $invalid_fields + $four_fields + ['e'=>'five'], null, $four_fields],
    [['a'=>'one'], ['b'=>'two'], []],
] as [$custom_metadata, $payload_metadata, $expected_fields]) {
    setup_payment(new WC_Order());
    $metadata_calls = [];
    $gateway->process_payment(42);
    expect($metadata_calls, [[[], 42]], 'one metadata filter call with empty fields and Woo ID');
    $body = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
    expect($body['metadata'], $payload_metadata ?? (['orderid'=>42] + $expected_fields), 'reserved Woo ID or explicit payload override');
}
unset($custom_metadata, $payload_metadata);

$gift_card = '12.34';
$terminal = 'test-pos';
$expiry = time() + 3600;
foreach ([true, false] as $needs_shipping) {
    setup_payment(new WC_Order('pending', 'vipps', ['_vipps_express_checkout' => 1, '_vipps_needs_shipping' => $needs_shipping]));
    expect($gateway->process_payment(42)['result'], 'success', 'Express start');
    expect(json_decode($order->saved_meta['_vipps_sessiondata'], true), $woo->session->get_session_cookie(), 'Express session saved for finalization');
    expect($woo->session->get('express_customer_id'), 0, 'Express guest customer recorded');
    $body = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
    expect(isset($body['receipt']), !$needs_shipping, 'wait for selected shipping before sending receipt');
    expect(isset($body['expiresAt']), !$needs_shipping, 'custom expiry requires an initial receipt');
    expect($body['shipping']['allowedCountries'] ?? null, $needs_shipping ? ['NO', 'DK'] : null, 'Express shipping destinations');
    if ($needs_shipping) {
        $order->products[] = new class {
            public function get_product_id() { return 123; }
            public function get_name() { return 'Product'; }
            public function get_quantity() { return 2; }
            public function get_subtotal() { return '80.00'; }
            public function get_subtotal_tax() { return '20.00'; }
            public function get_total() { return '76.00'; }
            public function get_total_tax() { return '19.00'; }
        };
        $order->shipping[] = new class {
            public function get_name() { return 'Delivery'; }
            public function get_method_id() { return 'flat_rate'; }
            public function get_total() { return '20.00'; }
            public function get_total_tax() { return '5.00'; }
        };
        $gateway->payment_complete_at_shutdown(42, 'order-key');
        expect(str_ends_with($requests[1][0], '/order-management/v2/ecom/receipts/' . $reference), true, 'deferred receipt endpoint');
        [$product, $line] = json_decode($requests[1][1]['body'], true, 512, JSON_THROW_ON_ERROR)['orderLines'];
        expect($product['productUrl'], 'https://shop.test/product', 'product receipt link');
        expect([$product['unitInfo']['unitPrice'], $product['discount']], [5000, 500], 'product price and discount');
        expect(array_key_exists('productUrl', $line), false, 'shipping never inherits the product link');
        expect([$line['unitInfo']['quantity'], $line['taxRate'], $line['discount']], ['1', 2500, 0], 'shipping unit, VAT rate and discount');
        expect([$line['isShipping'], $line['totalAmount'], $line['totalTaxAmount']], [true, 2500, 500], 'selected shipping with VAT');
        expect($order->saved_meta['_vipps_receipt_sent'], true, 'deferred receipt saved');
    }
    $receipt = $needs_shipping ? json_decode($requests[1][1]['body'], true, 512, JSON_THROW_ON_ERROR) : $body['receipt'];
    $bottom = $receipt['bottomLine'];
    expect($bottom['paymentSources']['giftCard'], 1234, 'gift card in minor units');
    expect($bottom['posId'], 'test-pos', 'filtered POS ID');
    expect(array_key_exists('terminalId', $bottom) || array_key_exists('giftCardAmount', $bottom), false, 'no deprecated receipt fields');
}
foreach ([['no', null], ['yes', false]] as [$setting, $receipt_override]) {
    setup_payment(new WC_Order());
    $gateway->receipts = $setting;
    $gateway->process_payment(42);
    $body = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
    expect(isset($body['receipt']) || isset($body['expiresAt']), false, 'disabled receipts omit expiry too');
    $gateway->payment_complete_at_shutdown(42, 'order-key');
    expect(count($requests), 1, 'disabled receipts stay disabled after payment');
}
unset($expiry, $receipt_override, $gift_card, $terminal);
setup_payment(new WC_Order());
$strip_receipt = true;
$gateway->process_payment(42);
unset($strip_receipt);
expect(isset($order->saved_meta['_vipps_receipt_sent']), false, 'final filter removed the receipt');
setup_payment(new WC_Order());
$interrupt = true;
$gateway->process_payment(42);
$interrupt = false;
expect(isset($order->saved_meta['_vipps_receipt_sent']), false, 'timeout does not confirm receipt submission');
echo "Receipt timing, shipping, expiry and merchant preferences passed.\n";
// The reference filter sees the padded ID before the retry suffix. Shipping
// options are consumed by this POST, even though preparation clears the meta. CDX 2026-12-22
$fixed = [['id'=>'pickup', 'amount'=>['currency'=>'NOK', 'value'=>100]]];
setup_payment(new WC_Order('pending', 'vipps', $existing + [
    '_vipps_express_checkout'=>1, '_vipps_needs_shipping'=>true, '_vipps_static_shipping'=>$fixed, '_vipps_receipt_sent'=>true
]), 'EXPIRED');
$reference_filter = function ($value, $prefix, $order) use ($reference) {
    expect([$value, $prefix, $order], [$reference, 'test', $GLOBALS['order']], 'reference filter input');
    return 'custom-' . $value;
};
$exclude_country = 'NO';
expect($gateway->process_payment(42)['result'], 'success', 'filtered Express start');
unset($reference_filter, $exclude_country);
expect_new_payment($requests[1], 'custom-' . $reference . '-1', 'order-key-1');
$body = json_decode($requests[1][1]['body'], true, 512, JSON_THROW_ON_ERROR);
expect($body['shipping']['allowedCountries'], ['DK'], 'filtered destinations remain a list for fixed rates');
expect($body['shipping']['fixedOptions'], $fixed, 'preserve fixed shipping in request');
expect(isset($order->saved_meta['_vipps_receipt_sent']), false, 'previous receipt belongs to the old reference');
expect(isset($order->saved_meta['_vipps_static_shipping']), false, 'consume fixed shipping');
expect($order->saved_meta['_vipps_prefix'], 'test', 'save original prefix');
echo "Express session storage, fixed shipping and filtered reference passed.\n";

// Moving a paid order backwards must not offer a fresh payment, even if the
// previous session looks reusable or its start timestamp is missing. CDX 2026-12-16
$methods = ['vipps'=>true, 'vipps_card'=>true, 'other'=>true];
foreach (['pending', 'failed'] as $status) {
    foreach (['paid', 'completed', '_vipps_capture_complete', '_vipps_capture_timestamp', '_vipps_captured'] as $evidence) {
        $meta = ['_vipps_api'=>'epayment'] + ($status === 'pending' ? $existing : []);
        $reopened = new WC_Order($status, 'vipps_card', $meta);
        if ($evidence === 'paid' || $evidence === 'completed') {
            $reopened->$evidence = new DateTime();
        } else {
            $reopened->meta[$evidence] = $reopened->saved_meta[$evidence] = 1;
        }
        setup_payment($reopened, 'EXPIRED');
        $before = clone $order;
        expect($Vipps->payment_gateway_filter($methods), ['other'=>true], 'reopened order hides both methods');
        expect($Vipps->woocommerce_my_account_my_orders_actions(['pay'=>true], $order), [], 'no repeat pay link');
        expect($gateway->process_payment(42), [], 'block reopened order with ' . $evidence);
        expect($order == $before, true, 'blocked restart leaves the order untouched');
        expect($requests, [], 'blocked restart makes no provider request');
        expect($lock_held, false, 'blocked restart releases lock');
        expect($notices[0][1], 'error', 'explain refused restart');
    }
}
echo "Reopened order restart checks passed.\n";

setup_payment(new WC_Order('pending', 'vipps', $existing));
expect($gateway->process_payment(42), ['result' => 'success', 'redirect' => $old_url], 'open-session reuse');
expect(count($requests), 1, 'reuse only polls');
expect($requests[0][1]['method'], 'GET', 'reuse request method');
expect($order->saved_meta, $existing, 'attempt metadata unchanged on reuse');
expect($lock_held, false, 'reuse releases lock');

// Vipps can accept replacement B even if the POST times out. A poll of B
// must never redirect the customer to expired attempt A. CDX 2026-12-22
setup_payment(new WC_Order('failed', 'vipps', $existing + [
    '_vipps_express_checkout'=>1, '_vipps_needs_shipping'=>true,
    '_vipps_limited_session'=>'old-return', '_vipps_authtoken'=>'old-callback',
    '_vipps_recovery_session'=>'old-recovery',
]), 'EXPIRED');
$interrupt = true;
expect($gateway->process_payment(42), [], 'timeout starting replacement');
$interrupt = false;
$replacement = json_decode($requests[1][1]['body'], true, 512, JSON_THROW_ON_ERROR);
parse_str(parse_url($replacement['returnUrl'], PHP_URL_QUERY), $args);
expect($order->saved_meta['_vipps_orderid'], $reference . '-1', 'replacement reference persisted');
expect(isset($order->saved_meta['_vipps_orderurl']), false, 'discard expired URL');
expect(isset($order->saved_meta['_vipps_recovery_session']), false, 'discard expired recovery token');
expect($order->saved_meta['_vipps_init_timestamp'], 123, 'timeout does not advance initiation time');
expect($order->saved_meta['_vipps_limited_session'], wp_hash_password($args['ls']), 'replacement return hash');
expect($order->saved_meta['_vipps_authtoken'], wp_hash_password($replacement['shipping']['dynamicOptions']['callbackAuthorizationToken']), 'replacement shipping callback hash');
$status_response['body'] = ['reference'=>$reference.'-1', 'state'=>'CREATED', 'aggregate'=>[], 'redirectUrl'=>'https://pay.test/replacement'];
expect($gateway->process_payment(42), ['result'=>'success', 'redirect'=>'https://pay.test/replacement'], 'resume B from poll');
expect(array_column(array_column($requests, 1), 'method'), ['GET','POST','GET'], 'no third payment');

setup_payment(new WC_Order('pending', 'vipps', $existing));
$status_response['body']['redirectUrl'] = 'https://pay.test/current';
expect($gateway->process_payment(42)['redirect'], 'https://pay.test/current', 'prefer polled URL over stored URL');
expect($order->saved_meta, $existing, 'poll does not replace saved attempt data');
$status_response['body']['reference'] = 'another-attempt';
expect($gateway->process_payment(42)['redirect'], $old_url, 'ignore URL for another reference');

setup_payment(new WC_Order('pending', 'vipps', $existing + ['_vipps_checkout_session'=>['token'=>'session']]));
$status_response['body']['redirectUrl'] = 'https://pay.test/unused';
expect($gateway->process_payment(42)['redirect'], $old_url, 'hosted session keeps its own redirect');

setup_payment(new WC_Order('failed', 'vipps', $existing + ['_vipps_retry_count' => 1, '_vipps_attempt_finalized' => true]), 'EXPIRED');
expect($gateway->process_payment(42), ['result' => 'success', 'redirect' => 'https://pay.test/' . $reference . '-2'], 'expired attempt redirect');
expect(count($requests), 2, 'retry polls then starts');
expect_new_payment($requests[1], $reference . '-2', 'order-key-2');
expect($order->saved_meta['_vipps_retry_count'], 2, 'incremented retry index');
expect(isset($order->saved_meta['_vipps_attempt_finalized']), false, 'new attempt clears finalized marker');
expect(isset($order->saved_meta['_vipps_callback_received_at']), false, 'new attempt clears previous callback receipt');
expect(isset($order->saved_meta['_vipps_periodic_check_started']), false, 'new attempt gets its own periodic note');
expect($order->status, 'pending', 'retry moves failed order back to pending');

setup_payment(new WC_Order('failed', 'vipps', $existing + ['_vipps_express_checkout' => 1, '_vipps_shipping_set' => true]), 'EXPIRED');
expect($gateway->process_payment(42)['result'], 'success', 'retry after Express finalization');
expect(isset($order->saved_meta['_vipps_sessiondata']), false, 'finalized retry skips shipping session');

// Neither a failed lookup nor a new provider state proves that we can replace
// the attempt or send the customer to the old payment window. CDX 2026-12-17
foreach ([['CREATED', 502], ['UNRECOGNIZED', 200]] as [$state, $code]) {
    foreach (['pending', 'failed'] as $status) {
        setup_payment(new WC_Order($status, 'vipps', $existing), $state, $code);
        expect($gateway->process_payment(42), [], 'unresolved restart returns an error');
        expect($notices[0][1], 'error', 'explain the failed restart');
        expect($order->status, $status, 'preserve Woo status');
        expect($order->saved_meta, $existing, 'keep original attempt intact');
        expect(count($requests), 1, 'only look up the original attempt');
        expect($lock_held, false, 'failed lookup releases lock');
    }
}
echo "Reuse, expired-attempt retry, and unresolved status checks passed.\n";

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

function expect_merchant($request, $msn, $endpoint) {
    [$url, $args] = $request;
    expect(parse_url($url, PHP_URL_HOST), $endpoint, 'merchant endpoint');
    expect($args['headers']['Merchant-Serial-Number'], $msn, 'merchant header');
    expect($args['headers']['Authorization'], 'Bearer token-' . $msn, 'merchant token');
    expect($args['headers']['Ocp-Apim-Subscription-Key'], 'key-' . $msn, 'merchant subscription key');
}

foreach ([['111111', '222222', 'vipps.test'], ['222222', '111111', 'live.test']] as [$original, $selected, $host]) {
    $attempt = $existing + ['_vipps_msn'=>$original];
    foreach (['CREATED', 'EXPIRED'] as $state) {
        setup_payment(new WC_Order('pending', 'vipps', $attempt), $state);
        $gateway->selected = $selected;
        expect($gateway->process_payment(42), [], 'refuse cross-environment resume or retry');
        expect_merchant($requests[0], $original, $host);
        expect(count($requests), 1, 'only inspect original attempt');
        expect($order->saved_meta, $attempt, 'blocked restart preserves reference, MSN and retry count');
        expect($order->status, 'pending', 'blocked restart does not cancel');
        expect(count($notices), 1, 'shopper notified');
        expect($lock_held, false, 'blocked restart releases lock');
    }
    setup_payment(new WC_Order('pending', 'vipps', $attempt), 'AUTHORIZED');
    $gateway->selected = $selected;
    expect(isset($gateway->process_payment(42)['vippsMerchantReturnUrl']), true, 'recover already paid order');
    $api = $gateway->api;
    $api->epayment_capture_payment($order, 100);
    $api->epayment_refund_payment($order, 'refund', 50, true);
    $api->epayment_cancel_payment($order);
    $api->epayment_get_payment_log($order);
    $api->add_receipt($order);
    $api->get_receipt($order);
    $api->add_category($order, 'https://shop.test/order', null);
    $status_response['body'] = ['imageId'=>'receipt-image'];
    $api->add_image_for_merchant($api->get_payment_msn($order), 'fixture', true);
    expect(count($requests), 9, 'existing payment operations');
    foreach ($requests as $request) expect_merchant($request, $original, $host);
}

setup_payment(new WC_Order('pending', 'vipps', $existing + ['_vipps_msn'=>'333333']));
expect($gateway->process_payment(42)['redirect'], $old_url, 'open session keeps its original merchant');
expect_merchant($requests[0], '333333', 'vipps.test');
expect(count($requests), 1, 'no new request on resume');
expect($order->saved_meta['_vipps_msn'], '333333', 'resume preserves saved MSN');

setup_payment(new WC_Order('pending', 'vipps', $existing + ['_vipps_msn'=>'333333']), 'EXPIRED');
expect($gateway->process_payment(42)['result'], 'success', 'same-environment merchant change');
expect_merchant($requests[0], '333333', 'vipps.test');
expect_merchant($requests[1], '111111', 'vipps.test');
expect_new_payment($requests[1], $reference . '-1', 'order-key-1');
expect($order->saved_meta['_vipps_msn'], '111111', 'retry records the new merchant');

setup_payment(new WC_Order('pending', 'vipps', $existing + ['_vipps_msn'=>'999999']));
expect($gateway->process_payment(42), [], 'missing merchant blocks restart');
expect($order->status, 'pending', 'missing credentials do not cancel');
try {
    $gateway->api->epayment_capture_payment($order, 100);
    throw new RuntimeException('capture must reject missing credentials');
} catch (VippsAPIConfigurationException $e) {
    expect(str_contains($e->getMessage(), '999999'), true, 'configuration error identifies MSN');
}
expect($requests, [], 'missing merchant never sends requests to the default account');

setup_payment(new WC_Order());
$interrupt = true;
expect($gateway->process_payment(42), [], 'interrupted initiation');
$interrupt = false;
expect(str_contains($notices[0][0], 'temporarily unavailable'), true, 'transport failure follows temporary initiation path');
expect($order->saved_meta['_vipps_msn'], '111111', 'timeout retains MSN');
expect(isset($order->saved_meta['_vipps_init_timestamp']), false, 'no timestamp for an interrupted first start');
$before = $order->saved_meta;
$interrupt = true;
expect($gateway->process_payment(42), [], 'interrupted replay of same reference');
$interrupt = false;
expect($order->saved_meta['_vipps_limited_session'], $before['_vipps_limited_session'], 'failed replay keeps original return hash');
expect($order->saved_meta['_vipps_authtoken'], $before['_vipps_authtoken'], 'failed replay keeps original callback hash');
$gateway->selected = '222222';
expect($gateway->process_payment(42), [], 'MSN protected even without an initiation timestamp');
expect(count($requests), 2, 'no additional POST across environments');

setup_payment(new WC_Order());
$api = $gateway->api;
$gift_card = '12.34';
$terminal = 'test-pos';
$api->initiate_checkout([], $order, 'https://shop.test/return', 'auth');
$hosted = json_decode($requests[0][1]['body'], true, 512, JSON_THROW_ON_ERROR);
expect($hosted['configuration']['countries']['supported'], ['NO', 'DK', 'SE'], 'hosted Checkout keeps selling countries');
$gateway->selected = '222222';
$api->checkout_get_session_info($order);
$api->checkout_modify_session($order);
$modified = json_decode($requests[2][1]['body'], true, 512, JSON_THROW_ON_ERROR);
foreach ([$hosted, $modified] as $session) {
    $bottom = $session['transaction']['orderSummary']['orderBottomLine'];
    expect($bottom, ['currency'=>'NOK', 'tipAmount'=>0, 'giftCardAmount'=>1234, 'terminalId'=>'test-pos'], 'hosted summary preserves Checkout fields');
}
unset($gift_card, $terminal);
$api->checkout_expire_session($order);
expect(count($requests), 4, 'hosted session operations');
foreach ($requests as $request) {
    expect_merchant($request, '111111', 'vipps.test');
    expect($request[1]['headers']['client_id'], 'client-111111', 'hosted client ID');
    expect($request[1]['headers']['client_secret'], 'secret-111111', 'hosted client secret');
}
$api->epayment_get_payment($reference, '222222');
expect_merchant($requests[4], '222222', 'live.test');
echo "Merchant selection, environment restrictions and hosted Checkout passed.\n";

// Exercise the real token request as well as an order lookup with a cached token. CDX 2026-12-22
setup_payment(new WC_Order());
$client = new VippsApi($gateway);
$status_response = new WP_Error();
try {
    $client->get_access_token('111111');
    throw new RuntimeException('expected a token transport failure');
} catch (TemporaryVippsAPIException $e) {
    expect($e->responsecode, null, 'no synthetic HTTP status');
    expect(str_contains($e->getMessage(), 'Connection timed out'), true, 'retain WordPress diagnostic');
}
foreach ([[new WP_Error(), TemporaryVippsAPIException::class, null],
          [['status'=>500, 'body'=>[]], VippsAPIException::class, 500],
          [['status'=>502, 'body'=>[]], TemporaryVippsAPIException::class, 502]] as [$status_response, $type, $code]) {
    try {
        $gateway->api->get_webhooks_raw('111111');
        throw new RuntimeException('expected a webhook lookup failure');
    } catch (VippsAPIException $e) {
        expect(get_class($e), $type, 'transport or provider exception');
        expect($e->responsecode, $code, 'actual HTTP status');
    }
}
$gateway->api = $client;
$status_response = new WP_Error();
[$ok, $message] = $gateway->check_connection();
expect($ok, false, 'connection check fails');
expect(str_contains($message, 'Connection timed out'), true, 'connection check reports transport failure');
$status_response = ['status'=>401, 'body'=>[]];
expect($gateway->check_connection(), [false, 'Your client key or secret is wrong.'], 'credential rejection unchanged');
echo "API transport and authentication errors passed.\n";
