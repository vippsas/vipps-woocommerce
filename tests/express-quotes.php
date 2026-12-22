<?php

// Exercise the public shipping callback with the real Express and hosted formatters. CDX 2026-12-14
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
define('WC_VERSION', '9.2.0');
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function __($text, $domain) { return $text; }
function WC() { return $GLOBALS['wc']; }
function wc_get_order($id) { return $GLOBALS['order']; }
function wc_format_decimal($value, $precision) { return round($value, 2); }
function get_woocommerce_currency() { return 'DKK'; }
function add_filter($name, $callback) { $GLOBALS['filters'][$name] = $callback; }
function add_action($name, $callback, $priority) { add_filter($name, $callback); }
function do_action($name, ...$args) {}
function has_action($name) { return $name === 'woo_vipps_shipping_methods' && $GLOBALS['legacy']; }
function apply_filters($name, $value, ...$args) {
    $GLOBALS['events'][] = $name;
    if ($name === 'woo_vipps_modify_express_checkout_rate') {
        $replacement = clone $value[0];
        $replacement->meta['carrier'] = 'saved';
        $value[0] = $replacement;
    }
    if ($name === 'woo_vipps_express_should_group_shipping_methods' && !isset($GLOBALS['filters'][$name])) return true;
    if (isset($GLOBALS['filters'][$name])) return $GLOBALS['filters'][$name]($value, ...$args);
    return $value;
}
class QuoteVipps extends Vipps {
    public function __construct() {}
    public function gateway() { return $this; }
    public function get_option($key) { return $key === 'newshippingcallback' ? 'old' : 'yes'; }
    public function get_orderprefix() { return 'shop'; }
    public $errors = [];
    public function get_payment_method_name() { return 'Vipps'; }
    public function log($what, $type='info') {
        if ($type !== 'error') throw new RuntimeException($what);
        $this->errors[] = $what;
    }
}
class WC_Countries {
    public function get_base_country() { return 'NO'; }
    public function get_base_city() { return 'Oslo'; }
    public function get_base_postcode() { return '0001'; }
    public function get_base_address() { return 'Shop'; }
    public function get_allowed_countries() { return ['NO' => 'Norway', 'SE' => 'Sweden']; }
    public function get_shipping_countries() { return ['NO' => 'Norway']; }
}
class WC_Session {
    public $data = ['chosen_shipping_methods' => ['flat_rate:2']];
    public function get($key) { return $this->data[$key]; }
    public function set($key, $value) { $this->data[$key] = $value; }
}
class WC_Session_Handler extends WC_Session {}
class WC_Tax {
    public static function get_shipping_tax_rates() { return [['rate' => 25]]; }
}
class WC_Shipping_Rate {
    public $meta = [];
    public function __construct(public $method_id, public $id, public $cost) {}
    public function get_id() { return $this->id; }
    public function get_method_id() { return $this->method_id; }
    public function get_label() { return $this->meta['label'] ?? 'A &amp; B'; }
    public function get_cost() { return $this->cost; }
    public function get_shipping_tax() { return $this->cost / 4; }
    public function get_description() { return 'Door delivery'; }
    public function add_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function get_delivery_time() { return 'Tomorrow'; }
    public function get_meta_data() { return $this->meta; }
}
$wc = (object) [
    'session' => new WC_Session_Handler(),
    'customer' => new class {
        public function set_billing_location(...$args) {}
        public function set_shipping_location(...$args) {}
    },
    'cart' => new class {
        public function is_empty() { return false; }
        public function calculate_totals() { WC()->session->set('chosen_shipping_methods', []); }
        public function needs_shipping() { return true; }
        public function get_shipping_packages() { return apply_filters('woocommerce_cart_shipping_packages', [[]]); }
    },
    'shipping' => new class {
        public $packages;
        public function calculate_shipping($packages) {
            $this->packages = $packages;
            $this->packages[0]['rates'] = [
                'local_pickup:1' => new WC_Shipping_Rate('local_pickup', 'local_pickup:1', 0),
                'flat_rate:2' => new WC_Shipping_Rate('flat_rate', 'flat_rate:2', 16),
            ];
        }
        public function get_shipping_method_class_names() { return []; }
    },
];
$order = new class {
    public $meta = [], $address = [];
    public function get_id() { return 42; }
    public function get_currency() { return 'NOK'; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function save() {}
    public function save_meta_data() {}
    public function __call($name, $args) {
        if (str_starts_with($name, 'set_')) $this->address[substr($name, 4)] = $args[0];
        else return $this->address[substr($name, 4)];
    }
};
$vipps = new QuoteVipps();
$legacy = false;
$address = ['streetAddress' => 'Gate 1', 'country' => 'NO', 'postalCode' => '1430', 'region' => 'Ås'];
$restricted = new class extends QuoteVipps {
    public function log($what, $type='info') { $this->errors[] = $what; }
};
$outside = ['country' => 'SE'] + $address;
expect($restricted->vipps_shipping_details_callback_handler($order, $outside, 'shop42', false), [], 'no Express rates for a selling-only country');
expect($order->address, [], 'reject before updating the order address');
$groups = $vipps->vipps_shipping_details_callback_handler($order, $address, 'shop42', false);
expect($wc->shipping->packages[0]['destination']['postcode'], '1430', 'package destination');
expect($wc->session->get('chosen_shipping_methods'), ['flat_rate:2'], 'preserve choice across totals');
expect(count($groups), 1, 'custom grouping');
expect($groups[0]['isDefault'], true, 'merged default');
$option = $groups[0]['options'][1];
expect($option['amount'], ['value' => 2000.0, 'currency' => 'NOK'], 'tax-inclusive Express amount');
expect($option['name'], 'A & B', 'label');
expect($option['estimatedDelivery'], 'Tomorrow', 'delivery time');
expect($wc->session->get('vipps_shipping_rate_id_map')[$option['id']], 'flat_rate:2', 'session rate ID');
expect($order->get_meta('_vipps_shipping_tax_rates'), 25, 'tax rate');
expect(VippsExpressShipping::had_free_shipping(VippsExpressShipping::get_rate_table($order)), false, 'ignore free pickup');
$shipping = ['shippingMethodId' => $option['id']];
$selected = VippsExpressShipping::resolve_rate($vipps, $order, $shipping);
expect($selected->meta['carrier'], 'saved', 'filter replacement stored');

$vipps->maybe_add_static_shipping($vipps, 42);
expect($wc->shipping->packages[0]['destination']['address'], 'Shop', 'static base address');
expect(count($order->get_meta('_vipps_static_shipping')[0]['options']), 2, 'static options');

require_once ABSPATH . 'payment/vipps_checkout/VippsCheckout.class.php';
$events = [];
$hosted = $vipps->vipps_shipping_details_callback_handler($order, [], 'shop42', true);
expect(array_keys($hosted), ['shippingDetails'], 'hosted response');
expect($hosted['shippingDetails'][1]['amount'], ['value' => 2000.0, 'currency' => 'DKK'], 'hosted currency');
expect(in_array('woo_vipps_checkout_json_shipping_methods', $events), true, 'hosted filter');
expect(in_array('woo_vipps_express_json_shipping_methods', $events), false, 'Express filter skipped');

expect($vipps->errors, [], 'no errors on normal quotes');
expect($option['meta'] ?? null, 'Door delivery', 'Woo description');

// Two failed rates, one of them the default. Group one failed rate with a valid pickup rate. CDX 2026-12-14
add_filter('woo_vipps_sort_shipping_methods', function ($rates) {
    $rates['other:3'] = new WC_Shipping_Rate('other', 'other:3', 18);
    $rates['other:4'] = new WC_Shipping_Rate('other', 'other:4', 20);
    foreach ($rates as $id => $rate) {
        $rate->meta['label'] = $id;
        if (in_array($id, $GLOBALS['broken'], true)) $rate->meta['bad'] = function () {};
    }
    return $rates;
});
add_filter('woo_vipps_express_should_group_shipping_methods', function ($default, $first, $method, $candidate) {
    return $first->id === 'local_pickup:1' && $candidate->id === 'other:3';
});
add_filter('woo_vipps_modify_express_checkout_rate', [$vipps, 'express_add_pickup_location_options']);
add_filter('woo_vipps_shipping_method_pickup_points', function ($points, $rate) {
    if ($rate->id !== 'other:3') return [];
    $address = ['address' => 'Gate 1', 'postalCode' => '1430', 'city' => 'Ås', 'country' => 'NO'];
    return [['name' => 'East', 'id' => 'east'] + $address, ['name' => 'West', 'id' => 'west'] + $address];
});
$broken = ['local_pickup:1', 'flat_rate:2'];
$groups = $vipps->vipps_shipping_details_callback_handler($order, $address, 'shop42', false);
expect(array_column($groups, 'isDefault'), [true, false], 'first surviving group becomes default');
expect(array_column($groups[0]['options'], 'name'), ['East', 'West'], 'both pickup options survive');
expect($groups[0]['options'][1]['meta'], 'West, Gate 1, 1430, Ås, NO', 'pickup overrides description');
expect(count($vipps->errors), 4, 'message and rate per failure');
foreach ($broken as $i => $id) expect(str_contains($vipps->errors[2*$i], $id), true, 'failed label');
$hosted = $vipps->vipps_shipping_details_callback_handler($order, $address, 'shop42', true);
expect(array_column($hosted['shippingDetails'], 'title'), ['other:3', 'other:4'], 'hosted survivors once each');
expect(array_column($hosted['shippingDetails'], 'isDefault'), [true, false], 'hosted replacement default');

$broken = ['other:3'];
$groups = $vipps->vipps_shipping_details_callback_handler($order, $address, 'shop42', false);
expect(array_column($groups[0]['options'], 'name'), ['local_pickup:1'], 'remove failed suffixed options');
expect(array_column($groups, 'isDefault'), [false, true, false], 'keep surviving default');
$broken = ['local_pickup:1', 'flat_rate:2', 'other:3', 'other:4'];
expect($vipps->vipps_shipping_details_callback_handler($order, $address, 'shop42', false), [], 'no surviving groups');
expect($vipps->vipps_shipping_details_callback_handler($order, $address, 'shop42', true), ['shippingDetails' => []], 'no hosted offers');

$legacy = true;
$legacyQuote = $vipps->vipps_shipping_details_callback_handler($order, $address, 'shop42', false);
expect($legacyQuote['shippingDetails'][1]['shippingMethodId'], 'flat_rate:2;4', 'legacy tax in ID');
expect($legacyQuote['shippingDetails'][1]['isDefault'], 'Y', 'legacy default');
echo "Express, static, hosted and legacy shipping quotes passed.\n";
