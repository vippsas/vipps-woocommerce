<?php

// Exercise the storefront through the public facade and its registered shortcodes. CDX 2026-12-15
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function add_shortcode($name, $callback) { $GLOBALS['shortcodes'][$name] = $callback; }
function __($text, $domain) { return $text; }
function esc_attr($text) { return $text; }
function wp_create_nonce($action) { return "nonce-$action"; }
function apply_filters($name, $value, ...$args) {
    if ($name === 'woo_vipps_cart_express_checkout_button') return $value . $args[0];
    if ($name === 'woo_vipps_express_checkout_consistent') return !empty($GLOBALS['consistent']);
    return $value;
}
function shortcode_atts($defaults, $atts) { return array_merge($defaults, array_intersect_key($atts, $defaults)); }
function did_action($name) { return !empty($GLOBALS['actions'][$name]); }
function do_action($name) { $GLOBALS['actions'][$name] = true; }

class FrontendVipps extends Vipps {
    public $enabled = true;
    public function __construct() {}
    public function gateway() { return $this; }
    public function show_express_checkout() { return $this->enabled; }
    public function cart_supports_express_checkout() { return $this->enabled; }
    public function express_checkout_available() { return $this->enabled; }
    public function product_supports_express_checkout($product) { return true; }
    public function get_option($key) { return $key === 'singleproductexpressarchives' ? 'yes' : 'all'; }
    public function get_html_button_attrs_for_context($context = 'global') { return ['variant'=>$context]; }
    public function express_checkout_url() { return '/special?action=do_express_checkout'; }
    public function get_payment_method_name() { return 'Vipps'; }
    public function get_html_button_for_context($context = 'global') { return "button-$context"; }
    public function get_html_button_default_attrs() { return ['variant'=>'primary']; }
    public function get_html_button($attrs = []) { return "button-" . $attrs['variant']; }
}

$vipps = new FrontendVipps();
$vipps->add_shortcodes();
$cart = $shortcodes['woo_vipps_express_checkout_button']();
expect($cart, "<a href='#' class='vipps-express-checkout short Vipps' title='Buy now with Vipps!' data-sec='nonce-express'>button-cart</a>#", 'cart shortcode');
ob_start();
$vipps->minicart_express_checkout_button();
expect(ob_get_clean(), str_replace('button-cart', 'button-minicart', $cart), 'mini cart');
ob_start();
$vipps->checkout_before_customer_details_express();
$vipps->checkout_before_customer_details_express();
expect(substr_count(ob_get_clean(), 'button-checkout'), 1, 'checkout renders once');
$buy = $shortcodes['woo_vipps_buy_now'](['id'=>12, 'variant'=>34, 'button_variant'=>'secondary']);
foreach (["data-product_id='12'", "data-variation_id='34'", 'button-secondary'] as $part) {
    expect(strpos($buy, $part) !== false, true, $part);
}
$vipps->enabled = false;
expect($shortcodes['woo_vipps_express_checkout_button'](), null, 'unsupported cart');
$_REQUEST = ['add-to-cart'=>12];
expect($vipps->woocommerce_add_to_cart_redirect('/cart'), '/cart', 'normal add to cart');
$_REQUEST['vipps_compat_mode'] = 1;
expect($vipps->woocommerce_add_to_cart_redirect('/cart'), '/special?action=do_express_checkout&sec=nonce-express', 'compatibility redirect');
expect($vipps->vipps_express_checkout(), 'Link expired, please try again', 'unvalidated landing page');
$consistent = true;
$_REQUEST['sec'] = 'nonce-express';
expect(strpos($vipps->vipps_express_checkout(), 'data-vipps-autostart') !== false, true, 'cart landing page');

function add_action($name, $callback, $priority = 10) { $GLOBALS['hooks'][$name] = [$callback, $priority]; }
function add_filter($name, $callback, $priority = 10) { add_action($name, $callback, $priority); }
function plugins_url($path, $file) { return dirname($file) . '/' . $path; }
function wp_register_script($name, $url, $deps, $version, $args) { $GLOBALS['scripts'][$name] = [$url, $deps, $version, $args]; }
function wp_enqueue_script($name, ...$args) { $GLOBALS['enqueued'][$name] = $args; }

$frontend = $shortcodes['woo_vipps_buy_now'][0];
expect(get_class($frontend), VippsExpressFrontend::class, 'shortcode owner');
$frontend->register_template_hooks();
$frontend->register_redirect_filter();
foreach ([
    'woocommerce_cart_actions'=>10,
    'woocommerce_widget_shopping_cart_buttons'=>30,
    'woocommerce_checkout_before_customer_details'=>5,
    'woocommerce_after_add_to_cart_button'=>10,
    'woocommerce_after_shop_loop_item'=>20,
    'woocommerce_add_to_cart_redirect'=>10,
] as $hook=>$priority) {
    [$callback, $actual] = $hooks[$hook];
    expect($actual, $priority, $hook);
    expect($callback[0] === $frontend && is_callable($callback), true, $hook);
}

$dir = ABSPATH . 'payment/express/js/';
$version = $frontend->register_script();
expect($version, filemtime($dir . 'express-checkout.js'), 'SDK version');
expect($scripts['vipps-express-checkout'], [$dir . 'express-checkout.js', ['jquery','wp-hooks','wp-api-fetch','vipps-checkout-runtime'], $version, true], 'Express script');
$vipps->pre_special_page_actions('buy_product');
expect($enqueued['vipps-purchase'], [$dir . 'vipps-purchase.js', ['vipps-express-checkout'], filemtime($dir . 'vipps-purchase.js'), ['in_footer'=>true]], 'landing page script');
$vipps->woocommerce_loaded();
$grid = $hooks['woocommerce_blocks_product_grid_item_html'][0];
class WC_Product {
    public function is_purchasable() { return true; }
    public function is_in_stock() { return true; }
    public function supports($feature) { return $feature === 'ajax_add_to_cart'; }
    public function get_price() { return 100; }
    public function get_id() { return 42; }
}
function wc_get_product($id) { return $id === 42 ? new WC_Product() : false; }
$product = wc_get_product(42);
expect($grid('<li>Item</li>', [], $product), '<li>Item</li>', 'disabled product grid');
$vipps->enabled = true;
$html = $grid('<li>Item</li>', [], $product);
expect(strpos($html, 'button-catalog</a></div></li>') !== false, true, 'grid catalog button');

class WC_Order {
    public $method = 'carrier';
    public function get_payment_method() { return 'vipps'; }
    public function get_shipping_methods() { return [$this]; }
    public function get_method_id() { return $this->method; }
    public function get_meta($key) { return $key === 'pickup_location' ? 'A & B' : ''; }
}
function esc_html($value) { return htmlspecialchars($value); }
$display = $hooks['woocommerce_order_shipping_to_display'][0];
$order = new WC_Order();
expect($display('Shipping', $order, ''), 'Shipping<br><strong>Pickup location:</strong>A &amp; B', 'carrier pickup');
$order->method = 'pickup_location';
expect($display('Shipping', $order, ''), 'Shipping', 'Woo renders its own pickup details');
echo "Express frontend checks passed\n";
