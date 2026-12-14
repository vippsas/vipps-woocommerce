<?php

// Run the real shipping writer and REST entry point with in-memory Woo records. CDX 2026-12-14
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
define('WC_VERSION', '9.0');
class WC_Payment_Gateway {}
class WP_Error {
    public function __construct(public $code, $message, $data) {}
}
class Vipps {
    public static function ExpressCheckoutName() { return 'Express'; }
    public static function CompanyName() { return 'Vipps'; }
    public static function instance() { return $GLOBALS['vipps']; }
    public function callback_restore_session($id) { $GLOBALS['restores']++; }
    public function express_checkout_get_vipps_customer($order) { return true; }
}

require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function __($text, $domain) { return $text; }
function clean_post_cache($id) {}
function wc_get_order($id) { return clone $GLOBALS['saved']; }
function WC() { return $GLOBALS['wc']; }
function apply_filters($name, $value, ...$args) {
    if ($name === 'woo_vipps_shipping_method_pickup_points') return $GLOBALS['points'];
    return $value;
}
function interrupt_at($point) {
    if ($GLOBALS['interrupt'] === $point) throw new RuntimeException($point);
}
function do_action($name, ...$args) {
    if ($name === 'woo_vipps_checkout_special_shipping_method') $GLOBALS['special']++;
    if ($name === 'woo_vipps_set_order_shipping_details') {
        expect($args[0]->get_meta('_vipps_shipping_set'), '', 'completion not yet signalled');
        expect(wc_get_order(42)->get_meta('_vipps_shipping_set'), '', 'no persisted completion in hook');
        expect($GLOBALS['gateway']->set_order_shipping_details($args[0], [], []), false, 'recursive shipping hook');
        $result = $GLOBALS['gateway']->rest_order_set_shipping($GLOBALS['request']);
        expect($result->code, 'order_locked', 'overlapping REST request is rejected');
        expect($GLOBALS['gateway']->poll_and_check_order_status($args[0]), 'pending', 'overlapping return waits');
        interrupt_at('final hook');
    }
}

class WC_Order {
    public $meta = ['_vipps_express_checkout' => true, '_vipps_needs_shipping' => true];
    public $total = 100;
    public function get_id() { return 42; }
    public function get_status() { return 'pending'; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function delete_meta_data($key) { unset($this->meta[$key]); }
    public function read_meta_data($force) { $this->meta = $GLOBALS['saved']->meta; }
    public function save_meta_data() { $GLOBALS['saved']->meta = $this->meta; }
    public function save() { $GLOBALS['saved'] = clone $this; }
    public function get_items($type) { return $GLOBALS['items']; }
    public function add_item($item) {}
    public function get_total() { return $this->total; }
    public function set_total($amount) { $this->total = $amount; }
    public function update_taxes() {}
    public function __call($name, $args) {
        if (!preg_match('/^set_(billing|shipping)_/', $name)) throw new RuntimeException($name);
    }
}
class WC_Shipping_Rate {
    private $meta = ['type' => 'pickup'];
    public function get_meta_data() { return $this->meta; }
    public function add_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function get_method_id() { return 'pickup'; }
}
class WC_Order_Item_Shipping {
    private $meta = [];
    public function add_meta_data($key, $value, $unique) { $this->meta[$key] = $value; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function set_shipping_rate($rate) {}
    public function set_order_id($id) {}
    public function get_total() { return 16; }
    public function get_total_tax() { return 4; }
    public function save() {
        $GLOBALS['items'][] = $this;
        interrupt_at('item saved');
    }
}

class ShippingGateway extends WC_Gateway_Vipps {
    public static $locked = false;
    public function __construct() {}
    public function log($what, $type = 'info') {}
    public static function lockOrder($order, $seconds=30, $wait_for_milliseconds=0) {
        if (self::$locked) return false;
        return self::$locked = true;
    }
    public static function unlockOrder($lock) { self::$locked = false; }
    public function ensure_userDetails($vippsdata, $order) { return $vippsdata; }
    public function normalizeShippingDetails($result, $order) { return $result; }
    public function canonicalize_vipps_address($address, $user) {
        return array_fill_keys(['email','mobileNumber','firstName','lastName','addressLine1','city','postCode','country'], 'test');
    }
}

$gateway = new ShippingGateway();
$vipps = new Vipps();
$wc = (object) ['customer' => null, 'shipping' => new class {
    public function get_shipping_method_class_names() { return []; }
}];
$request = new class {
    public function get_param($name) {
        if ($name === 'order_id') return 42;
        return ['shippingDetails' => ['shippingMethodId' => '$pickup'], 'userDetails' => [],
            'paymentDetails' => ['amount' => ['value' => 12000]]];
    }
};

foreach (['item saved', 'final hook'] as $point) {
    $items = [];
    $restores = $special = 0;
    $saved = new WC_Order();
    $saved->meta['_vipps_express_checkout_shipping_method_table'] = ['$pickup' => serialize(new WC_Shipping_Rate())];
    $interrupt = $point;
    try {
        $gateway->rest_order_set_shipping($request);
        throw new RuntimeException('missed interruption');
    } catch (RuntimeException $e) {
        expect($e->getMessage(), $point, 'interrupted shipping');
    }
    expect($gateway::$locked, false, 'lock released on interruption');
    expect($saved->get_meta('_vipps_shipping_set'), '', 'interruption remains recoverable');
    expect(count($items), 1, 'one persisted item before retry');
    $interrupt = null;
    $gateway->rest_order_set_shipping($request);
    expect(count($items), 1, 'retry reuses persisted item');
    expect($saved->total, 120, 'shipping and tax applied once');
    expect($special, 1, 'completed shipping stage runs once');
    expect($saved->get_meta('_vipps_shipping_set'), true, 'shipping finalized');
    expect($saved->get_meta('_vipps_shipping_line_saved'), '', 'temporary progress cleared');
    expect($gateway->rest_order_set_shipping($request)->code, 'order_is_finalized', 'late duplicate');
    expect($restores, 2, 'overlap and duplicate skip session recovery');
    expect($gateway::$locked, false, 'lock released on early exit');
}

$items = [];
$saved = new WC_Order();
$saved->meta['_vipps_needs_shipping'] = false;
$order = wc_get_order(42);
$gateway::$locked = true;
$gateway->set_order_shipping_details($order, [], []);
$gateway::$locked = false;
expect($order->get_meta('_vipps_shipping_set'), true, 'caller sees completion after customer reload');
expect(count($items), 0, 'address-only order needs no line');

$items = [];
$saved = new WC_Order();
$pickup = ['name' => 'Ås', 'address' => 'Gate 2', 'postalCode' => '1430', 'city' => 'Ås', 'country' => 'NO'];
$rate = new WC_Shipping_Rate();
$points = [['name' => 'First'] + $pickup, $pickup];
$group = ['options' => [['id' => '$pickup']]];
list($rate, $group) = VippsExpressShipping::add_pickup_location_options([$rate, $group], null, $rate, $saved);
expect(array_column($group['options'], 'id'), ['$pickup:1', '$pickup:2'], 'pickup choices share a rate');
$rate->add_meta_data('carrier', "data\xff");
$bad = new WC_Shipping_Rate();
$bad->add_meta_data('invalid', function () {});
list($table, $errors) = VippsExpressShipping::build_rate_table(['$pickup' => $rate, '$bad' => $bad], false);
expect($errors, ['$bad'], 'only unserializable rate rejected');
expect($table, ['$pickup' => base64_encode(serialize($rate)), '_meta_has_free_shipping' => false, '_is_base64' => true], 'stored format');
$tableKey = '_vipps_express_checkout_shipping_method_table';
VippsExpressShipping::save_rate_table($saved, $table);
$order = wc_get_order(42);
$gateway::$locked = true;
$gateway->set_order_shipping_details($order, ['shippingMethodId' => '$pickup:2'], []);
$gateway::$locked = false;
expect($saved->get_meta('vipps_checkout_pickupPoint'), $pickup, 'selected pickup point on order');
expect($items[0]->get_meta('pickup_location'), 'Ås', 'selected location on line');
expect($items[0]->get_meta('carrier'), "data\xff", 'carrier metadata survives storage');
expect($items[0]->get_meta('_vipps_pickupPoints'), '', 'other locations removed');
expect($saved->get_meta($tableKey), '', 'consumed table cleared');

$saved->meta[$tableKey] = ['$broken' => serialize(new stdClass())];
$shipping = ['shippingMethodId' => '$broken'];
expect(VippsExpressShipping::resolve_rate($gateway, $saved, $shipping), null, 'non-rate rejected');
expect($saved->get_meta($tableKey), ['$broken' => serialize(new stdClass())], 'retain failed lookup for diagnosis');
echo "Shipping interruption, retry, overlap, address-only and pickup checks passed.\n";
