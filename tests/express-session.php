<?php

// Exercise the real order cookie and callback handler without a shopper browser. CDX 2026-12-14
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
define('WC_VERSION', '9.0');

class WC_Payment_Gateway {}
class WP_Error {}
function is_wp_error($value) { return $value instanceof WP_Error; }
class WC_Customer {
    public $billing = false, $shipping = false;
    public function __construct(public $id = 0) {}
    public function set_billing_address_to_base() { $this->billing = true; }
    public function set_shipping_address_to_base() { $this->shipping = true; }
}

class WC_Session_Handler {
    protected $_customer_id, $_session_expiration, $_session_expiring, $_has_cookie, $_data = [];
    public function init() { $this->init_session_cookie(); }
    public function init_session_cookie() {}
    public function get_session_cookie() { return ['shopper', time() + 3600, time() + 1800, 'hash']; }
    public function get_session_data() {
        $GLOBALS['session_reads'][] = $this->_customer_id;
        return $GLOBALS['sessions'][$this->_customer_id] ?? [];
    }
    public function generate_customer_id() { return 'fresh'; }
    public function set_session_expiration() { $this->_session_expiration = time() + 3600; }
    public function destroy_session() { throw new RuntimeException('Callback destroyed the shopper session'); }
    public function get($key, $default = null) { return $this->_data[$key] ?? $default; }
    public function set($key, $value) { $this->_data[$key] = $value; }
    public function save_data() { $GLOBALS['sessions']['shopper'] = $this->_data; }
}

function WC() { return $GLOBALS['woo']; }
function get_current_user_id() { return $GLOBALS['user_id']; }
function wc_get_order($id) { return $GLOBALS['orders'][$id]; }
function wc_get_product($id) { return (object) ['id' => $id]; }
function add_filter($name, $callback) { $GLOBALS['filters'][$name] = $callback; }
function remove_filter($name, $callback) {
    check($GLOBALS['filters'][$name] === $callback, 'same callback removed');
    unset($GLOBALS['filters'][$name]);
}
function apply_filters($name, $value, ...$args) {
    if ($name === 'woocommerce_get_cart_item_from_session') $value['extension_key'] = $args[1];
    return isset($GLOBALS['filters'][$name]) ? $GLOBALS['filters'][$name]($value) : $value;
}
function do_action($name, $cart) {
    if ($name === 'woocommerce_cart_loaded_from_session') $cart->loaded = true;
}
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';
$Vipps = Vipps::instance();
$gateway = (new ReflectionClass(WC_Gateway_Vipps::class))->newInstanceWithoutConstructor();
check(!class_exists('VippsCallbackSessionHandler', false), 'defer handler until session restoration');

foreach ([0, 17] as $shopper) {
    $user_id = $shopper;
    $orders[42] = new class {
        public $meta = [], $saved = [];
        public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
        public function save() { $this->saved = $this->meta; }
        public function get_meta($key) { return $this->saved[$key] ?? ''; }
        public function delete_meta_data($key) { unset($this->meta[$key]); }
        public function save_meta_data() { $this->saved = $this->meta; }
    };
    $woo = new class {
        public $session, $customer, $cart;
        public function initialize_session() {
            $class = apply_filters('woocommerce_session_handler', 'WC_Session_Handler');
            $this->session = new $class();
            $this->session->init();
        }
    };
    $woo->initialize_session();
    $woo->session->set('cart', ['item' => ['product_id' => 12, 'variation_id' => 34]]);
    $woo->session->set('applied_coupons', ['sale']);
    $woo->session->set('chosen_shipping_methods', ['pickup_location:2']);
    $gateway->save_session_in_order($orders[42]);

    // The callback has no logged-in user. Woo can reset the pickup choice while recalculating. CDX 2026-12-14
    $user_id = 0;
    $woo->session = null;
    $woo->cart = new class {
        public $loaded = false, $contents, $coupons;
        public function set_cart_contents($items) { $this->contents = $items; }
        public function set_applied_coupons($codes) { $this->coupons = $codes; }
        public function set_totals($totals) {}
        public function set_coupon_discount_totals($totals) {}
        public function set_coupon_discount_tax_totals($totals) {}
        public function set_removed_cart_contents($items) {}
        public function calculate_totals() {
            check($this->loaded, 'fire cart hook before recalculating');
            WC()->session->set('chosen_shipping_methods', []);
        }
    };
    $session = $Vipps->callback_restore_session(42);
    check($session === $woo->session && $session instanceof VippsCallbackSessionHandler, 'callback handler');
    check($filters['woocommerce_session_handler'] === ['Vipps', 'getCallbackSessionClass'], 'public filter identity');
    check($woo->customer->id === $shopper && $woo->customer->billing && $woo->customer->shipping, 'customer and base addresses');
    check($woo->cart->contents['item']['data']->id === 34 && $woo->cart->contents['item']['extension_key'] === 'item', 'variation and cart item filter');
    check($woo->cart->coupons === ['sale'], 'cart coupons');
    check($session->get('chosen_shipping_methods') === ['pickup_location:2'], 'preserve pickup');
    $order = $orders[42];
    // The order may disappear between session initialization and a later lookup. CDX 2026-12-18
    foreach ([false, new WP_Error()] as $failed_lookup) {
        $orders[42] = $failed_lookup;
        check($session->get_session_cookie() === false, 'unavailable order has no cookie');
        check($session->forget_session() === false, 'skip cleanup when the order cannot be loaded');
    }
    $Vipps->callback_destroy_session();
    check($Vipps->callbackorder === null && get_class($woo->session) === 'WC_Session_Handler', 'restore ordinary handler');

    // The browser can renew the session after the order saves its cookie. CDX 2026-12-18
    $orders[42] = $order;
    $order->update_meta_data('_vipps_sessiondata', json_encode(['shopper', time() - 60, time() - 120, 'hash']));
    $order->save_meta_data();
    $original = $sessions['shopper'];
    $session_reads = [];
    $Vipps->callbackorder = 42;
    $expired = new VippsCallbackSessionHandler();
    $expired->init();
    check(!isset($order->saved['_vipps_sessiondata']), 'remove the expired reference from the saved order');
    check($session_reads === ['fresh'], 'load only the fresh session');
    check(!$expired->has_session() && !$expired->get('cart'), 'no restored cookie or cart');
    check($sessions['shopper'] === $original, 'leave the shopper session unchanged');
    $Vipps->callbackorder = null;
}
echo "Guest and signed-in Express session recovery and cookie expiry passed.\n";
