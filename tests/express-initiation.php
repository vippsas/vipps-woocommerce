<?php

// Exercise the public Express REST callbacks up to the Woo payment boundary. CDX 2026-12-15
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
class WC_Payment_Gateway {}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function WC() { return $GLOBALS['wc']; }
function wc_nocache_headers() {}
function check_ajax_referer($action, $key) { expect([$action, $key], ['express', 'sec'], 'cart nonce'); }
function __($value, $domain) { return $value; }
function is_wp_error($value) { return false; }
function sanitize_text_field($value) { return $value; }
function sanitize_title($value) { return $value; }
function wp_unslash($value) { return $value; }
function wc_get_order($id) { return $GLOBALS['order']; }
function wc_get_product($id) {
    return new class($id) {
        public function __construct(private $id) {}
        public function get_id() { return $this->id; }
        public function get_parent_id() { return $this->id === 8 ? 7 : 0; }
        public function get_type() { return $this->id === 7 ? 'variable' : 'variation'; }
        public function is_purchasable() { return true; }
        public function is_in_stock() { return true; }
    };
}
function apply_filters($hook, $value, ...$args) {
    if ($hook === 'woo_vipps_restore_cart_on_express_checkout_failure') return $GLOBALS['restore_failure'] ?? $value;
    return $hook === 'woo_vipps_express_cookie_allowlist' ? ['exact', 'track_*'] : $value;
}
function add_action($hook, $callback, $priority = 10, $accepted = 1) {
    $GLOBALS['actions'][$hook][] = [$callback, $accepted];
}
function do_action($hook, ...$args) {
    $GLOBALS['events'][] = $hook;
    foreach ($GLOBALS['actions'][$hook] ?? [] as [$callback, $accepted]) {
        $callback(...array_slice($args, 0, $accepted));
    }
}
class WP_REST_Response {
    public $status;
    public function __construct(public $data) {}
    public function set_status($status) { $this->status = $status; }
}
class ExpressStart extends Vipps {
    public $fail = false;
    public function __construct() {}
    public function gateway() { return $this; }
    public function express_checkout_available() { return true; }
    public function cart_supports_express_checkout() { return true; }
    public function product_supports_express_checkout($product) { return true; }
    public function express_order_needs_confirmation($args, $productinfo, $current_hash) {
        expect($args['cookies'], ['exact'=>'posted', 'track_id'=>'123'], 'allowed cookies');
        return ['ok'=>2];
    }
    public function create_partial_order() { $GLOBALS['events'][] = 'create'; return 42; }
    public function maybe_add_static_shipping($gw, $orderid, $ischeckout=false) { $GLOBALS['events'][] = 'shipping'; }
    public function get_payment_method_name() { return 'Vipps'; }
    public function process_payment($orderid) {
        $GLOBALS['events'][] = 'payment';
        return $this->fail ? ['result'=>'failure'] : ['result'=>'success', 'redirect'=>'payment-url'];
    }
}
$vipps = new ExpressStart();
$order = new class {
    public $meta = [];
    public function get_id() { return 42; }
    public function get_status() { return 'failed'; }
    public function get_meta($key) { return $this->meta[$key] ?? ""; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function save() {}
};
$request = new class {
    public $args = ['cookies'=>['exact'=>'posted', 'track_id'=>'123', 'ignore'=>'no']];
    public function get_json_params() { return $this->args; }
};
$wc = (object) [
    'session' => new class {
        public $data = [];
        public function has_session() { return true; }
        public function set($key, $value) { $this->data[$key] = $value; }
        public function get($key) { return $this->data[$key] ?? null; }
        public function save_data() {}
    },
    'cart' => new class {
        public $items = [['product_id'=>1,'quantity'=>1,'variation_id'=>0,'variation'=>[], 'custom'=>'saved']];
        public function get_cart() { return $this->items; }
        public function get_cart_contents() { return $this->items; }
        public function check_cart_item_validity() { return true; }
        public function check_cart_item_stock() { return true; }
        public function empty_cart() { $this->items = []; }
        public function add_to_cart(...$args) { $this->items[] = $args; }
    },
];
$original = $wc->cart->items;
$events = [];
$_COOKIE = ['exact'=>'header'];
// Both confirmation requests should accept an omitted post field without warnings. CDX 2026-12-18
set_error_handler(static function ($level, $message) { throw new RuntimeException($message); }, E_WARNING);
expect($vipps->rest_do_express_checkout($request)['ok'], 2, 'cart confirmation');
expect($_COOKIE, ['exact'=>'header', 'track_id'=>'123'], 'existing cookie wins');
$request->args += ['product_id'=>7, 'variation_id'=>8, 'quantity'=>2];
expect($vipps->rest_do_single_product_express_checkout($request)->data['ok'], 2, 'product confirmation');
restore_error_handler();
$cartHook = 'woo_vipps_before_start_cart_express_checkout';
$productHook = 'woo_vipps_before_start_single_product_express_checkout';
expect($events, [$cartHook, $productHook], 'prepare each route before confirmation');
expect($wc->cart->items, $original, 'confirmation preserves cart');

$request->args['post'] = ['attribute_size'=>'L', 'confirmed'=>1];
$vipps->fail = true;
expect($vipps->rest_do_express_checkout($request)['ok'], 0, 'payment failure');
expect($wc->session->get('woo_vipps_last_express'), null, 'failed payment not recorded');
$vipps->fail = false;
$events = [];
$sequence = ['create','woo_vipps_ajax_do_express_checkout','shipping','payment'];
expect($vipps->rest_do_express_checkout($request)['url'], 'payment-url', 'cart redirect');
expect($events, array_merge([$cartHook], $sequence), 'cart hook order');
expect($wc->cart->items, $original, 'cart purchase uses original cart');
expect(explode(':', $wc->session->get('woo_vipps_last_express'))[0], $vipps->create_order_hash(), 'cart hash');
$events = [];
$response = $vipps->rest_do_single_product_express_checkout($request);
expect([$response->status, $response->data['url']], [200, 'payment-url'], 'product redirect');
expect($events, array_merge([$productHook], $sequence, ['woo_vipps_cart_saved']), 'product hook order');
expect($wc->cart->items, [[7, 2, 8, ['attribute_size'=>'L']]], 'variation in temporary cart');
expect($order->meta['_vipps_single_product_express'], true, 'product marker');
expect($wc->session->get('_vipps_carts')[42], base64_encode(serialize($original)), 'original cart snapshot');
$woocommerce = $wc;
$temporary = $wc->cart->items;
$snapshots = $wc->session->get('_vipps_carts');
$vipps->maybe_restore_cart(42);
expect($wc->cart->items, [[1, 1, 0, [], ['custom'=>'saved']]], 'original cart restored with metadata');
expect($wc->session->get('_vipps_carts'), [], 'consume saved cart');
expect(array_slice($events, -2), ['woo_vipps_restoring_cart', 'woo_vipps_cart_restored'], 'restore hooks');

// A failed direct return redirects to Woo for retry. Check the cart before
// the redirect ends the request, including a later return for the same order. CDX 2026-12-18
class ExpressReturnGateway extends WC_Gateway_Vipps {
    public function __construct() {}
    public function interpret_vipps_order_status($status) { return 'failed'; }
    public function get_return_url($order=null) { return 'retry-page'; }
}
class ExpressReturn extends Vipps {
    public function __construct() {}
    public function gateway() { return new ExpressReturnGateway(); }
}
class ExpressRedirect extends Exception {}
function wp_redirect($url) { throw new ExpressRedirect($url); }
function clean_post_cache($id) {}
function wp_check_password($token, $hash) { return $token === 'return' && $hash === 'saved'; }
// Incomplete return URLs should reach the normal error page without PHP warnings. CDX 2026-12-18
class UnknownReturnOrder extends Exception {}
function wp_die($message) { throw new UnknownReturnOrder($message); }
set_error_handler(static function ($level, $message) {
    if (error_reporting() & $level) throw new RuntimeException($message);
}, E_WARNING);
try {
    foreach ([[], ['id' => 42], ['ls' => 'return']] as $params) {
        $_GET = $params;
        try {
            (new ReflectionMethod(Vipps::class, 'handle_payment_poll_and_redirect'))->invoke(new ExpressReturn());
            throw new RuntimeException('expected missing return parameters to stop order processing');
        } catch (UnknownReturnOrder $error) {
            expect($error->getMessage(), 'Unknown order', 'incomplete return URL');
        }
    }
} finally {
    $_GET = [];
    restore_error_handler();
}

function failed_return() {
    $_GET = ['id' => 42, 'ls' => 'return'];
    try {
        (new ReflectionMethod(Vipps::class, 'handle_payment_poll_and_redirect'))->invoke(new ExpressReturn());
        throw new RuntimeException('missing failed order redirect');
    } catch (ExpressRedirect $redirect) {
        expect($redirect->getMessage(), 'retry-page', 'preserve failed order redirect');
    } finally {
        $_GET = [];
    }
}
$order->meta['_vipps_limited_session'] = 'saved';
$wc->session->set('_vipps_carts', $snapshots);
$wc->cart->items = $temporary;
$restore_failure = false;
failed_return();
expect($wc->cart->items, $temporary, 'honour failure restoration filter');
expect($wc->session->get('_vipps_carts'), $snapshots, 'keep snapshot when restoration is disabled');
$restore_failure = true;
failed_return();
expect($wc->cart->items, [[1, 1, 0, [], ['custom'=>'saved']]], 'failed direct return restores original cart');
expect($wc->session->get('_vipps_carts'), [], 'failed return consumes snapshot');
$wc->cart->add_to_cart(3, 1);
$afterRetry = $wc->cart->items;
failed_return();
expect($wc->cart->items, $afterRetry, 'repeat return preserves restored cart and later additions');
$wc->session->set('_vipps_carts', [43 => $snapshots[42]]);
failed_return();
expect($wc->cart->items, $afterRetry, 'another order snapshot cannot clear this cart');
$wc->session->set('_vipps_carts', [42 => base64_encode(serialize([]))]);
$wc->cart->items = $temporary;
failed_return();
expect($wc->cart->items, [], 'restore an originally empty cart');

// Buy Now can be a guest's first request with a Woo session. CDX 2026-12-15
class WC_Session {}
class WC_Session_Handler extends WC_Session {
    public function init() {}
    public function get_session_cookie() { return false; }
    public function set_customer_session_cookie($set) {
        $GLOBALS['cookie_filter']([], 'guest_session', 'new');
    }
}
class WC_Cart {
    public function get_cart_from_session() {
        expect($_COOKIE['guest_session'], 'new', 'cookie before cart load');
        $GLOBALS['events'][] = 'restore cart';
    }
    public function get_cart() { return []; }
    public function check_cart_item_validity() { return true; }
    public function check_cart_item_stock() { return true; }
}
function add_filter($hook, $callback, $priority, $args) {
    expect($hook, 'woocommerce_set_cookie_options', 'temporary cookie hook');
    $GLOBALS['cookie_filter'] = $callback;
}
function remove_filter($hook, $callback, $priority) {
    expect($GLOBALS['cookie_filter'], $callback, 'remove same callback');
    unset($GLOBALS['cookie_filter']);
}
$wc = new class {
    public $session = null, $cart = null, $customer = true;
    public function frontend_includes() {}
};
require_once ABSPATH . 'payment/compatibility/VippsCompatibility.class.php';
class snap_pixel_functions {
    public function snap_pixel_code_add_to_cart() {}
}
function remove_action($hook, $callback, $priority) {
    foreach ($GLOBALS['wp_filter'][$hook][$priority] as $key=>$entry) {
        if ($entry['function'] === $callback) unset($GLOBALS['wp_filter'][$hook][$priority][$key]);
    }
}
$pixel = ['function'=>[new snap_pixel_functions(), 'snap_pixel_code_add_to_cart']];
$other = ['function'=>[$vipps, 'gateway']];
$wp_filter['woocommerce_add_to_cart'] = new ArrayObject([10=>[$other, $pixel], 20=>[$pixel]]);
function YITH_Name_Your_Price_Frontend() { $GLOBALS['events'][] = 'YITH pricing'; }
$events = [];
VippsCompatibility::initialize_late();
expect(isset($actions['woocommerce_add_to_cart']), false, 'no global add-to-cart listener');
expect($wp_filter['woocommerce_add_to_cart'][10], [$other, $pixel], 'ordinary requests keep tracking');
unset($request->args['post']['confirmed']);
expect($vipps->rest_do_single_product_express_checkout($request)->data['ok'], 2, 'fresh session confirmation');
expect(isset($GLOBALS['cookie_filter']), false, 'cookie filter removed');
expect($events, [$productHook, 'restore cart'], 'Buy Now skips cart pricing initialization');
expect($wp_filter['woocommerce_add_to_cart'][10], [$other], 'Buy Now removes only Snap Pixel');
expect($wp_filter['woocommerce_add_to_cart'][20], [$pixel], 'other priorities untouched');
$wp_filter['woocommerce_add_to_cart'][10] = [$other, $pixel];
$events = [];
$wc->cart = null;
expect($vipps->rest_do_express_checkout($request)['ok'], 2, 'cart confirmation after restoration');
expect($events, [$cartHook, 'YITH pricing', 'restore cart'], 'YITH filters before cart restoration');
expect($wp_filter['woocommerce_add_to_cart'][10], [$other, $pixel], 'cart Express keeps tracking');
echo "Express cart and single-product initiation passed.\n";
