<?php

// Check the public Express decisions and scheduled cleanup with in-memory orders. CDX 2026-12-15
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
class WC_Payment_Gateway {}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function WC() { return $GLOBALS['wc']; }
function is_checkout() { return $GLOBALS['checkout']; }
function __($value, $domain) { return $value; }
function apply_filters($hook, $value, ...$args) {
    if ($hook === 'woo_vipps_product_supports_express_checkout' && $GLOBALS['exclude']) return false;
    return $value;
}
function do_action($hook, ...$args) {
    if ($hook === 'woo_vipps_express_checkout_orderspec_form' && $GLOBALS['extra']) echo 'extra';
}
function wc_get_template($file) { echo 'terms'; }
function wc_get_order($id) { return $GLOBALS['orders'][$id]; }
function wc_get_orders($args) {
    expect($args['status'], 'cancelled', 'cancelled orders only');
    expect($args['limit'], 30, 'cleanup limit');
    expect($args['meta_query'][0]['key'], '_vipps_delendum', 'cleanup flag');
    return array_filter($GLOBALS['orders'], fn($o) => $o->get_meta('_vipps_delendum'));
}
class WC_Product {
    public function get_type() { return 'simple'; }
}
class RulesGateway extends WC_Gateway_Vipps {
    public $enabled = 'yes';
    public $options = ['express_enabled'=>'yes', 'cartexpress'=>'yes'];
    public function __construct() { $this->express_checkout_supported_product_types = ['simple']; }
    public function is_available() { return true; }
    public function get_option($key) { return $this->options[$key] ?? 'no'; }
}
class RulesVipps extends Vipps {
    public function __construct() {}
    public function gateway() { return $GLOBALS['gateway']; }
    public function useHPOS() { return true; }
    public function log($what, $type='info') {}
}
class WC_Order {}
class RulesOrder extends WC_Order {
    public $email = '', $deleted = false, $meta = ['_vipps_express_checkout'=>1], $stored = [];
    public function get_payment_method() { return 'vipps'; }
    public function get_status() { return 'processing'; }
    public function get_billing_email() { return $this->email; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function delete_meta_data($key) { unset($this->meta[$key]); }
    public function save_meta_data() { $this->stored = $this->meta; }
    public function save() { $this->save_meta_data(); }
    public function delete($force) { $this->deleted = $force; }
}

$vipps = new RulesVipps();
$gateway = new RulesGateway();
$orders = [1=>new RulesOrder(), 2=>new RulesOrder(), 3=>new RulesOrder()];
$checkout = $exclude = $extra = false;
$wc = (object) ['cart'=>null, 'session'=>new class {
    public $last;
    public function get($key) { return $this->last; }
}];
expect($gateway->cart_supports_checkout(), false, 'hosted without cart');
expect($gateway->cart_supports_express_checkout(), true, 'Express without cart');
$wc->cart = new class {
    public $cart_contents_total = 10;
    public function get_cart() { return [['product_id'=>9, 'data'=>new WC_Product()]]; }
};
expect($gateway->show_express_checkout(), true, 'cart setting');
$checkout = true;
expect($gateway->show_express_checkout(), false, 'separate checkout setting');
$exclude = true;
expect($gateway->cart_supports_checkout(), true, 'shared product filter');
expect($gateway->cart_supports_express_checkout(), false, 'Express-specific product filter');
$wc->cart->cart_contents_total = 0;
expect($gateway->cart_supports_checkout(), false, 'zero total');
$hash = $vipps->create_order_hash();
expect($vipps->express_order_needs_confirmation([], null, $hash), false, 'no confirmation');
expect($vipps->get_express_checkout_terms_html(true), 'terms', 'explicit terms override');
$wc->session->last = "$hash:1:" . time();
$gateway->options['expresscheckout_termscheckbox'] = 'yes';
$extra = true;
$result = $vipps->express_order_needs_confirmation([], null, $hash);
expect($result['msg'], 'possible_duplicate,terms,extra', 'confirmation order');
expect($result['ok'], 2, 'confirmation response');

$cancelled = new RulesOrder();
$cancelled->email = 'buyer@example.test';
foreach (['Express', 'hosted Checkout'] as $flow) {
    if ($flow === 'hosted Checkout') $cancelled->meta['_vipps_checkout_session'] = 'session';
    unset($cancelled->meta['_vipps_shipping_set']);
    expect(VippsExpress::cancelled_order_email_enabled(true, $cancelled), false, "$flow partial with email");
    $cancelled->meta['_vipps_shipping_set'] = true;
    expect(VippsExpress::cancelled_order_email_enabled(true, $cancelled), true, "$flow populated");
    expect(VippsExpress::cancelled_order_email_enabled(false, $cancelled), false, "$flow disabled by Woo");
}
expect(VippsExpress::cancelled_order_email_enabled(true, null), true, 'no order');
expect(VippsExpress::cancelled_order_email_enabled(true, $orders[1]), false, 'anonymous partial order');

expect($gateway->maybe_delete_order(1), false, 'cleanup disabled');
$gateway->options['deletefailedexpressorders'] = 'yes';
unset($orders[3]->meta['_vipps_express_checkout']);
expect(VippsExpress::cancelled_order_email_enabled(true, $orders[3]), true, 'ordinary cancellation');
expect($gateway->maybe_delete_order(3), false, 'ordinary order');
expect($gateway->maybe_delete_order(1), true, 'mark abandoned order');
expect($gateway->maybe_delete_order(2), true, 'mark before customer data arrives');
$orders[2]->email = 'buyer@example.test';
$orders[4] = new RulesOrder();
expect($gateway->maybe_delete_order(4), true, 'mark before population finishes');
$orders[4]->meta['_vipps_shipping_set'] = true;

// Hosted Checkout can mark an abandoned session directly after a cart change. CDX 2026-12-17
$orders[5] = new RulesOrder();
$orders[5]->meta += ['_vipps_checkout'=>1, '_vipps_delendum'=>1];
$orders[5]->email = 'checkout@example.test';
$vipps->delete_old_cancelled_orders();
expect($orders[1]->deleted, true, 'delete marked anonymous order');
expect($orders[2]->deleted, false, 'protect order with email');
expect(isset($orders[2]->stored['_vipps_delendum']), false, 'persist removal of obsolete marker');
expect($orders[4]->deleted, false, 'keep populated order even without a billing email');
expect($orders[5]->deleted, false, 'keep unpopulated hosted order with billing email');
foreach ([4, 5] as $id) {
    expect($orders[$id]->stored['_vipps_express_checkout'], 1, 'save retained order metadata');
    expect(isset($orders[$id]->stored['_vipps_delendum']), false, 'clear cleanup marker on retained order');
}
echo "Express eligibility, confirmation, cancellation emails and abandoned-order cleanup passed.\n";
