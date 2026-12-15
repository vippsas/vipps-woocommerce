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
    if (in_array($name, ['woo_vipps_unknown_shipping_rate_dummy', 'woo_vipps_express_checkout_final_shipping_rate'])) {
        $GLOBALS['rate_filters'][] = $name;
    }
    if ($name === 'woo_vipps_shipping_method_pickup_points') return $GLOBALS['points'];
    return $value;
}
function interrupt_at($point) {
    if ($GLOBALS['interrupt'] === $point) throw new RuntimeException($point);
}
function do_action($name, ...$args) {
    if ($name === 'woo_vipps_checkout_special_shipping_method') $GLOBALS['special']++;
    if ($name === 'woo_vipps_set_order_shipping_details') {
        $GLOBALS['final_shipping'] = $args[1];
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
    public $total = 100, $notes = [];
    public function add_order_note($message) { $this->notes[] = $message; }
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
class WC_Tax {
    public static function round($amount) { return round($amount, 2); }
}
class VippsCheckout_Shipping_Method {
    public $dynamic_cost = true;
}
class WC_Shipping_Rate {
    public function __construct($id = '', $label = '', public $cost = 16, public $taxes = [4], public $method = 'pickup', $instance = 0) {}
    public function get_instance_id() { return 1; }
    public function set_cost($amount) { $this->cost = $amount; }
    public function set_taxes($taxes) { $this->taxes = $taxes; }
    private $meta = ['type' => 'pickup'];
    public function get_meta_data() { return $this->meta; }
    public function add_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function get_method_id() { return $this->method; }
}
class WC_Order_Item_Shipping {
    private $meta = [];
    public function add_meta_data($key, $value, $unique) { $this->meta[$key] = $value; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public $rate;
    public function set_shipping_rate($rate) { $this->rate = $rate; }
    public function set_order_id($id) {}
    public function get_total() { return $this->rate->cost; }
    public function get_total_tax() { return array_sum($this->rate->taxes); }
    public function save() {
        $GLOBALS['items'][] = $this;
        interrupt_at('item saved');
    }
}

class ShippingGateway extends WC_Gateway_Vipps {
    public static $locked = false;
    public function __construct() {}
    public $warnings = [];
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type = 'info') {
        if ($type === 'warning') $this->warnings[] = $what;
    }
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
    public function get_shipping_method_class_names() { return ['dynamic' => VippsCheckout_Shipping_Method::class]; }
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
expect($final_shipping['pickupPoint'], $pickup, 'selected point reaches final hook');
expect($items[0]->get_meta('pickup_location'), 'Ås', 'selected location on line');
expect($items[0]->get_meta('carrier'), "data\xff", 'carrier metadata survives storage');
expect($items[0]->get_meta('_vipps_pickupPoints'), '', 'other locations removed');
expect($saved->get_meta($tableKey), '', 'consumed table cleared');

$saved->meta[$tableKey] = ['$broken' => serialize(new stdClass())];
$shipping = ['shippingMethodId' => '$broken'];
expect(VippsExpressShipping::resolve_rate($gateway, $saved, $shipping), null, 'non-rate rejected');
expect($saved->get_meta($tableKey), ['$broken' => serialize(new stdClass())], 'retain failed lookup for diagnosis');

$gateway::$locked = true;
foreach ([[], ['shippingMethodId' => '$missing']] as $shipping) {
    $items = $rate_filters = $gateway->warnings = [];
    $saved = new WC_Order();
    $order = wc_get_order(42);
    $gateway->set_order_shipping_details($order, $shipping, [], false, ['paymentDetails' => ['amount' => ['value' => 12350]]]);
    expect($rate_filters, ['woo_vipps_unknown_shipping_rate_dummy', 'woo_vipps_express_checkout_final_shipping_rate'], 'fallback filter order');
    expect($items[0]->rate->get_method_id(), 'UNKNOWN', 'missing rate');
    expect($items[0]->get_total(), 23.5, 'authorized difference');
    expect($saved->total, 123.5, 'fallback matches authorization');
    expect(count($saved->notes), 1, 'merchant note');
    expect($gateway->warnings, $saved->notes, 'same message logged');
}

$items = [];
$saved = new WC_Order();
$saved->meta[$tableKey] = ['$dynamic' => serialize(new WC_Shipping_Rate('dynamic', '', 0, [], 'dynamic'))];
$saved->meta['_vipps_amount'] = 13750;
$saved->meta['_vipps_shipping_tax_rates'] = 25;
$slot = ['id' => 'morning', 'date' => '2026-12-16', 'start' => '08', 'end' => '10'];
$gateway->set_order_shipping_details(wc_get_order(42), ['shippingMethodId' => '$dynamic', 'timeslot' => $slot], []);
$gateway::$locked = false;
expect($items[0]->get_total(), 30.0, 'hosted dynamic net amount');
expect($items[0]->get_total_tax(), 7.5, 'hosted dynamic tax');
expect($saved->total, 137.5, 'hosted order total');
expect($saved->get_meta('vipps_checkout_timeslot'), $slot, 'time slot on order');
expect($items[0]->get_meta('vipps_delivery_timeslot_id'), 'morning', 'time slot on line');
echo "Shipping recovery, overlap, address-only, pickup, fallback and dynamic pricing passed.\n";
