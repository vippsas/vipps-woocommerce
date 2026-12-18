<?php

// Exercise both partial-order callers through the public gateway method. CDX 2026-12-14
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');

class WC_Payment_Gateway {}
class WC_Geolocation {
    public static function get_ip_address() { return '127.0.0.1'; }
}
class WC_Order {
    public $data = [], $meta = [];
    public $items = [];
    public function get_items() { return $this->items; }
    public function __call($name, $args) {
        if (!str_starts_with($name, 'set_')) throw new LogicException($name);
        $this->data[substr($name, 4)] = $args[0];
    }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function calculate_totals($taxes) { record_event('order_totals'); }
    public function save() {
        record_event('save');
        $saved = clone $this;
        if ($GLOBALS['save_failure'] === 'missing products') $saved->items = [];
        $GLOBALS['saved'] = $GLOBALS['save_failure'] === 'missing order' ? false : $saved;
        return 42;
    }
    public function get_data_store() { return $this; }
    public function release_held_coupons($order) { record_event('release_coupons'); }
}

require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

class PartialOrderGateway extends WC_Gateway_Vipps {
    public function __construct() {}
    public function get_option($key, $empty_value = null) {
        return $key === 'vippsorderattribution' ? $GLOBALS['attribution'] : $empty_value;
    }
}

function check($condition, $label) {
    if (!$condition) throw new RuntimeException($label);
}
function WC() { return $GLOBALS['woo']; }
function wc_get_order($id) {
    check($id === 42, 'reload the saved order');
    record_event('reload');
    return $GLOBALS['saved'];
}
function __($message, $domain) { return $message; }
function wc_maybe_define_constant($key, $value) { if (!defined($key)) define($key, $value); }
function get_current_user_id() { return $GLOBALS['customer']; }
function get_woocommerce_currency() { return 'NOK'; }
function get_option($key) { return 'yes'; }
function wc_get_user_agent() { return 'fixture'; }
function record_event($name) { $GLOBALS['events'][] = $name; }
function apply_filters($name, $value, ...$args) {
    record_event($name);
    if ($name === 'woo_vipps_express_checkout_created_via') {
        check($args[1] === $GLOBALS['mode'], 'preserve the original hosted Checkout argument');
        return 'custom-source';
    }
    return $value;
}
function remove_all_filters($name) { record_event('remove:' . $name); }
function do_action($name, ...$args) {
    record_event($name);
    if ($name === 'woocommerce_checkout_create_order' && $GLOBALS['fail']) throw $GLOBALS['fail'];
}

$gateway = new PartialOrderGateway();
(new ReflectionProperty(WC_Gateway_Vipps::class, 'instance'))->setValue(null, $gateway);
$woo = (object) [
    'cart' => new class {
        public function calculate_fees() { check(WOOCOMMERCE_CHECKOUT, 'checkout context'); record_event('fees'); }
        public function calculate_totals() { record_event('cart_totals'); }
        public function needs_shipping() { return $GLOBALS['shipping']; }
        public function get_cart_contents() { return ['product']; }
        public function get_cart_contents_count() { return count($this->get_cart_contents()); }
        public function get_cart_hash() { return 'cart-hash'; }
        public function get_discount_total() { return 10; }
        public function get_discount_tax() { return 2; }
        public function get_cart_contents_tax() { return 20; }
        public function get_fee_tax() { return 3; }
    },
    'checkout' => new class {
        public function __call($name, $args) {
            check($args[0] instanceof WC_Order && $args[1] === WC()->cart, 'pass the current cart and order');
            if ($name === 'create_order_line_items') $args[0]->items = $args[1]->get_cart_contents();
            record_event($name);
        }
    },
];

$fail = null;
$save_failure = null;
foreach ([[false, 0, true, 'yes'], ['ischeckout', 17, false, 'no']] as [$mode, $customer, $shipping, $attribution]) {
    $events = [];
    check($gateway->create_partial_order($mode) === 42, 'return saved order ID');
    check($saved->data['status'] === 'pending' && $saved->data['payment_method'] === $gateway, 'pending order and gateway');
    check($saved->data['customer_id'] === $customer && $saved->data['created_via'] === 'custom-source', 'customer and source');
    check($saved->data['payment_method_title'] === ($mode ? Vipps::CheckoutName() : Vipps::CompanyName() . ' ' . Vipps::ExpressCheckoutName()), 'title');
    check($saved->data['cart_tax'] === 23 && $saved->data['discount_total'] === 10 && $saved->data['discount_tax'] === 2, 'tax and discounts');
    check($saved->meta['_vipps_express_checkout'] === 1 && $saved->meta['_vipps_needs_shipping'] === $shipping, 'partial order flags');
    check(($saved->meta['_vipps_api'] ?? null) === ($mode ? 'epayment' : null), 'hosted API marker');
    $expected = [
        'woo_vipps_express_checkout_before_calculate_totals', 'fees', 'cart_totals',
        'woo_vipps_before_create_express_checkout_order', 'woo_vipps_create_express_checkout_cart_contents',
        'woo_vipps_express_checkout_created_via', 'woocommerce_checkout_customer_id',
        'create_order_line_items', 'create_order_fee_lines', 'create_order_tax_lines', 'create_order_coupon_lines',
        'woo_vipps_before_calculate_totals_partial_order', 'order_totals', 'woocommerce_checkout_create_order',
        'save', 'reload', 'woo_vipps_express_checkout_order_created', 'woocommerce_checkout_update_order_meta',
    ];
    if ($attribution === 'no') $expected[] = 'remove:woocommerce_order_save_attribution_data';
    $expected[] = 'woocommerce_checkout_order_created';
    check($events === $expected, 'checkout hooks and order save sequence');

    foreach (['missing order', 'missing products'] as $save_failure) {
        $events = [];
        try {
            $gateway->create_partial_order($mode);
            throw new LogicException('expected failure for ' . $save_failure);
        } catch (Exception $e) {
            check($e->getMessage() === 'Order items could not be saved. Please try again.', $save_failure);
            check(array_slice($events, -4) === ['save', 'reload', 'release_coupons', 'woocommerce_checkout_order_exception'], 'stop before order-created hooks');
        }
    }
    $save_failure = null;
}

$events = [];
$mode = false;
$fail = new RuntimeException('extension failed');
try {
    $gateway->create_partial_order();
    throw new LogicException('expected checkout exception');
} catch (RuntimeException $e) {
    check($e === $fail, 'propagate original exception');
    check(array_slice($events, -2) === ['release_coupons', 'woocommerce_checkout_order_exception'], 'coupon cleanup before exception hook');
}
echo "Express and hosted partial orders, checkout hooks and coupon cleanup passed.\n";
