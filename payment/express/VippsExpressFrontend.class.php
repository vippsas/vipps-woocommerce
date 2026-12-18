<?php

defined('ABSPATH') || exit;

/**
 * Show Express and Buy Now buttons and prepare their landing pages.
 *
 * Vipps registers the storefront hooks during startup. A button can come
 * from a cached page, so VippsExpress checks eligibility again when the
 * browser starts a purchase. Follow the request from js/express-checkout.js
 * to start_cart_checkout() or start_single_product_checkout().
 *
 * See [Storefront buttons and landing pages](README.md#storefront-buttons-and-landing-pages).
 * CDX 2026-12-18
 */
final class VippsExpressFrontend {
    private $vipps;

    public function __construct($vipps) {
        $this->vipps = $vipps;
    }

    public function register_redirect_filter() {
        // Used in 'compat mode' only to add products to the cart
        add_filter('woocommerce_add_to_cart_redirect', array($this,  'woocommerce_add_to_cart_redirect'), 10, 1);
    }

    public function register_shortcodes() {
        add_shortcode('woo_vipps_buy_now', array($this, 'buy_now_button_shortcode'));
        add_shortcode('woo_vipps_express_checkout_button', array($this, 'express_checkout_button_shortcode'));
    }

    public function register_template_hooks() {
        // Template integrations
        add_action( 'woocommerce_cart_actions', array($this, 'cart_express_checkout_button'));
        add_action( 'woocommerce_widget_shopping_cart_buttons', array($this, 'minicart_express_checkout_button'), 30);

        // Previously we added an express html banner to the action 'woocommerce_before_checkout_form.',
        // replaced by the new express buttons in manner more like Gutenberg. for grepping: "express legacy checkout". LP 2026-03-23
        add_action('woocommerce_checkout_before_customer_details', array($this, 'checkout_before_customer_details_express'), 5);

        add_action('woocommerce_after_add_to_cart_button', array($this, 'single_product_buy_now_button'));
        add_action('woocommerce_after_shop_loop_item', array($this, 'loop_single_product_buy_now_button'), 20);
    }

    public function register_script() {
        //  We are going to use the 'hooks' library introduced by WP 5.1, but we still support WP 4.7. So if this isn't enqueues
        //  (which it only is if Gutenberg is active) or not provided at all, add it now.
        $express_script = 'js/express-checkout.js';
        $express_version = filemtime(__DIR__ . '/' . $express_script);
        wp_register_script(
            VippsCheckoutAssets::EXPRESS_CHECKOUT_SCRIPT,
            plugins_url($express_script, __FILE__),
            ['jquery', 'wp-hooks', 'wp-api-fetch', VippsCheckoutAssets::register_checkout_runtime()],
            $express_version,
            true
        );
        // The Widget SDK registration uses this same version. CDX 2026-12-15
        return $express_version;
    }

    /**
     * Add attribution and cookie forwarding settings before VippsConfig is
     * published. VippsExpress also checks the allowlist on incoming requests.
     * CDX 2026-12-18
     */
    public function configure_script($gateway) {
        // Add late: if this value isn't 'yes' we wil not add order attribution to express orders. IOK 2026-09-10
        $this->vipps->vippsJSConfig['expressOrderAttribution'] = $gateway->get_option('vippsorderattribution');
        // Cache proxies can strip tracking cookies, so Express also sends them in JSON. To control this,
        // we supply a filter 'woo_vipps_express_cookie_allowlist' to control what cookies are sent like this. IOK 2026-12-11
        // Supply case-sensitive names or trailing-* prefixes, such as ['_ga', '_ga_*', 'sbjs_*']. Null keeps existing forwarding, [] forwards none.
        $allowlist = apply_filters('woo_vipps_express_cookie_allowlist', null);
        $this->vipps->vippsJSConfig['expressCookieAllowlist'] = $allowlist === null ? null : VippsExpress::compile_express_cookie_allowlist($allowlist);
    }

    public function enqueue_script($gateway) {
        if ($gateway->express_checkout_available()) {
            wp_enqueue_script(VippsCheckoutAssets::EXPRESS_CHECKOUT_SCRIPT);
        }
    }

    public function prepare_landing_page($action) {
        // Some validation is required for this action
        if ($action == 'do_express_checkout') {
            $this->vipps_express_checkout_consistency_check();
        }
        // These two actions require an extra script
        if (in_array($action, ['buy_product','do_express_checkout'])) {
            wp_enqueue_script('vipps-purchase', plugins_url('js/vipps-purchase.js',__FILE__), [VippsCheckoutAssets::EXPRESS_CHECKOUT_SCRIPT],
                    filemtime(dirname(__FILE__) . "/js/vipps-purchase.js"),
                    ['in_footer'=>true]
                    );
        }
    }

    // Show express button option on checkout form. LP 2026-03-23
    public function checkout_before_customer_details_express () {
        if (did_action('woo_vipps_checkout_before_customer_details_express')) return;
        do_action('woo_vipps_checkout_before_customer_details_express');
        $gw = $this->vipps->gateway();
        if (!$gw->show_express_checkout()) return;
        $this->express_checkout_section_html();
    }

    public function express_checkout_section_html() {
        $payment_method = $this->vipps->get_payment_method_name();
        $header_text = Vipps::ExpressCheckoutName();
        $header = "<legend class='express-header'>$header_text</legend>";
        $div_classes = "legacy-checkout express $payment_method";
        echo "<fieldset class='$div_classes'>$header";
        $this->checkout_express_checkout_button_html();
        echo '</fieldset>';
    }

    // Show the express button if reasonable to do so
    public function cart_express_checkout_button() {
        $gw = $this->vipps->gateway();

        if ($gw->show_express_checkout()){
            return $this->cart_express_checkout_button_html();
        }
    }

    public function minicart_express_checkout_button() {
        $gw = $this->vipps->gateway();

        if ($gw->show_express_checkout()){
            return $this->cart_express_checkout_button_html('minicart');
        }
    }

    public function cart_express_checkout_button_html($context= 'cart') {
        $button = apply_filters('woo_vipps_express_checkout_button', $this->vipps->get_html_button_for_context($context));
        $method = $this->vipps->get_payment_method_name();
        $title = sprintf(__('Buy now with %1$s!', 'woo-vipps'), $method);
        $url = "#";
        $sec = wp_create_nonce('express');
        $html = "<a href='#' class='vipps-express-checkout short " . esc_attr($method) . "' title='" . esc_attr($title) . "' data-sec='" . esc_attr($sec) . "'>$button</a>";
        $html = apply_filters('woo_vipps_cart_express_checkout_button', $html, $url);
        echo $html;
    }

    public function checkout_express_checkout_button_html() {
        $button = apply_filters('woo_vipps_express_checkout_button', $this->vipps->get_html_button_for_context('checkout'));
        $method = $this->vipps->get_payment_method_name();
        $title = sprintf(__('Buy now with %1$s!', 'woo-vipps'), $method);
        $url = "#";
        $sec = wp_create_nonce('express');
        $html = "<a href='#' class='vipps-express-checkout short " . esc_attr($method) . "' title='" . esc_attr($title) . "' data-sec='" . esc_attr($sec) . "'>$button</a>";
        $html = apply_filters('woo_vipps_cart_express_checkout_button', $html, $url);
        echo $html;
    }

    // A shortcode for a single buy now button. Express checkout must be active; but I don't check for this here, as this button may be
    // cached. Therefore stock, purchasability etc will be done later. IOK 2018-10-02
    public function buy_now_button_shortcode ($atts) {
        // The new web component button args. LP 2026-07-02
        $button_args = $this->vipps->get_html_button_default_attrs();
        unset($button_args['brand']);

        // Variant exists for the product variant. LP 2026-07-02
        if (isset($button_args['variant'])) $button_args['button_variant'] = $button_args['variant'];
        unset($button_args['variant']);

        $args = shortcode_atts(
            array(...$button_args,
                'id' => '','variant'=> '','sku' => '',
            ),
            $atts,
        );

        // Variant exists for the product variant. LP 2026-07-02
        $button_args = $args;
        if (isset($button_args['button_variant'])) $button_args['variant'] = $button_args['button_variant'];
        unset($button_args['button_variant']);
        unset($button_args['sku']);
        unset($button_args['id']);
        // NB: the language may be incorrect for the shortcode, see web component bug at https://developer.vippsmobilepay.com/docs/knowledge-base/buttons/
        // "Note also that there is a bug in the library, and it currently only renders one language per page."
        // it seems like get_html_button() runs once before this shortcode code (whic gets default attrs including language), so I think this is why language bug appears. LP 2026-07-02

        return "<div class='vipps_buy_now_wrapper noloop'>".  $this->get_buy_now_button($args['id'], $args['variant'], $args['sku'], false, '', 'shortcode', $button_args) . "</div>";
    }

    // The express checkout shortcode implementation. It does not need to check if we are to show the button, obviously, but needs to see if the cart works
    public function express_checkout_button_shortcode() {
        $gw = $this->vipps->gateway();
        if (!$gw->cart_supports_express_checkout()) return;
        ob_start();
        $this->cart_express_checkout_button_html('cart');
        return ob_get_clean();
    }

    // Code that will generate various versions of the 'buy now with Vipps' button IOK 2018-09-27
    // $context is slug describing where its to be used, like 'catalog', 'cart', 'product' etc. and will
    // be used unless $button_args_override is nonempty. See init_button_options() and get_html_button() LP 2026-06-26
    public function get_buy_now_button($product_id,$variation_id=null,$sku=null,$disabled=false, $classes='', $context='global', $button_args_override = []) {
        $disabled = $disabled ? 'disabled' : '';
        $data = array();

        // Support directly using the variant id as $product_id with no $variation_id. LP 2026-01-23
        if ($product_id && !$variation_id) {
            $product = wc_get_product($product_id);
            if ($product && is_a($product, 'WC_Product_Variation')) {
                $variation_id = $product_id;
                $product_id = $product->get_parent_id();
            }
        }

        if ($sku) $data['product_sku'] = $sku;
        if ($product_id) $data['product_id'] = $product_id;
        if ($variation_id) $data['variation_id'] = $variation_id;

        $buttoncode = "<a href='javascript:void(0)' $disabled ";
        foreach($data as $key=>$value) {
            $value = esc_attr($value);
            $buttoncode .= " data-$key='$value' ";
        }

        $payment_method = $this->vipps->get_payment_method_name();
        $title = sprintf(__('Buy now with %1$s', 'woo-vipps'), $payment_method);

        if (is_array($button_args_override) && $button_args_override) {
            $button_args = $button_args_override;
        } else {
            $button_args = $this->vipps->get_html_button_attrs_for_context($context);
        }
        $short = ($button_args['compact'] ?? 'false') === 'true';
        $button = $this->vipps->get_html_button($button_args);

        # Extra classes, if passed IOK 2019-02-26
        if (is_array($classes)) {
            $classes = join(" ", $classes);
        }
        if ($classes) $classes = " $classes";
        if ($short) $classes = "short $classes";

        $buttoncode .=  " class='single-product button vipps-buy-now $payment_method $disabled$classes' title='$title'>$button</a>";



        return apply_filters('woo_vipps_buy_now_button', $buttoncode, $product_id, $variation_id, $sku, $disabled);
    }

    // Display a 'buy now with express checkout' button on the product page IOK 2018-09-27
    public function single_product_buy_now_button () {
        $gw = $this->vipps->gateway();
        $enabled = 'yes' === $gw->get_option('express_singleproduct_enabled');
        if (!$enabled) return false;
        $how = $gw->get_option('singleproductexpress');
        if ($how == 'none') return;
        if (!$gw->express_checkout_available()) return;

        global $product;
        $prodid = $product->get_id();
        if (!$gw->product_supports_express_checkout($product)) return;

        // Vipps does not support 0,- products, so we need to check.
        // get_price() should normally return the lowest price for variable products, but that can fail,
        // so we dispatch on the type and use the *minimum* price instead, requiring that to be nonzero. IOK 2022-06-08
        $showit = true;
        if (is_a($product, 'WC_Product_Variable')) {
            $minprice = $product->get_variation_price('min', 0);
            if ($minprice > 0) $showit = true;
        } else {
            if ($product->get_price() <= 0)  $showit = false;
        }

        if ( $how=='some' && 'yes' != get_post_meta($prodid,  '_vipps_buy_now_button', true)) $showit = false;
        $showit = apply_filters('woo_vipps_show_single_product_buy_now', $showit, $product);
        if (!$showit) return;

        $classes = array();
        // $disabled="";
        if ($product->is_type('variable')) {
            // $disabled="disabled";
            $classes[] = 'variable-product';
        }

# If true, add a class that signals that the button should be added in 'compat mode', which is compatible with
# more plugins because it does not handle tha product add itself. IOK 2019-02-26
        $compat = ($gw->get_option('singleproductbuynowcompatmode') == 'yes');
        $compat = apply_filters('woo_vipps_single_product_compat_mode', $compat, $product);

        if ($compat) $classes[] ='compat-mode';
        $classes = apply_filters('woo_vipps_single_product_buy_now_classes', $classes, $product);

        $button = $this->get_buy_now_button(false,false,false, ($product->is_type('variable') ? 'disabled' : false), $classes, 'product');
        $code = "<div class='vipps_buy_now_wrapper noloop'>$button</div>";
        echo $code;
    }


    // True for products that are purchasable using Vipps Express Checkout
    public function loop_single_product_is_express_checkout_purchasable($product) {
        if (!$product) return false;
        if (!$product->is_purchasable() || !$product->is_in_stock() || !$product->supports( 'ajax_add_to_cart' )) return false;
        $gw = $this->vipps->gateway();

        if (!$gw->express_checkout_available()) return false;
        if (!$gw->product_supports_express_checkout($product)) return false;
        if ($gw->get_option('singleproductexpressarchives') != 'yes') return false;

        $how = $gw->get_option('singleproductexpress');
        if ($how == 'none') return false;
        $prodid = $product->get_id();

        $showit = true;
        if ($product->get_price() <= 0)  $showit = false;
        if ( $how=='some' && 'yes' != get_post_meta($prodid,  '_vipps_buy_now_button', true)) $showit = false;
        $showit = apply_filters('woo_vipps_show_single_product_buy_now', $showit, $product);
        $showit = apply_filters('woo_vipps_show_single_product_buy_now_in_loop', $showit, $product);
        return $showit;
    }

    // Print a "buy now with vipps" for products in the loop, like on a category page
    public function loop_single_product_buy_now_button() {
        global $product;

        if (!$this->loop_single_product_is_express_checkout_purchasable($product)) return;

        $sku = $product->get_sku();
        $button = $this->get_buy_now_button($product->get_id(),false,$sku, false, '', 'catalog');
        echo "<div class='vipps_buy_now_wrapper loop'>$button</div>";
    }

    /**
     * In compatibility mode, let Woo and product extensions add the item
     * through the normal product form, then send the shopper to Express
     * with the resulting cart.
     * CDX 2026-12-18
     */
    public function woocommerce_add_to_cart_redirect ($url) {
        if ( empty($_REQUEST['add-to-cart']) || ! is_numeric($_REQUEST['add-to-cart']) || empty($_REQUEST['vipps_compat_mode']) || !$_REQUEST['vipps_compat_mode']) {
            return $url;
        }
        $url = $this->vipps->express_checkout_url();
        // At this point, there is always a query argument here. IOK 2026-09-21
        $nonce = wp_create_nonce('express');
        $url = $url . "&sec=$nonce";

        return $url;
    }

    // This URL will when accessed add a product to the cart and go directly to the express  checkout page.
    // The argument passed must be a shareable link created for a given product - so this in effect acts as a landing page for
    // the buying thru Vipps Express Checkout of a single product linked to in for instance banners. IOK 2018-09-24
    public function vipps_buy_product() {
        do_action('woo_vipps_express_checkout_page');

        $session = WC()->session;
        $posted = $session->get('__vipps_buy_product');
        $session->set('__vipps_buy_product', false); // Reloads won't work but that's ok.


        if (!$posted) {
            // Find product/variation using an external shareable link
            if (array_key_exists('pr',$_REQUEST)) {
                global $wpdb;
                $externalkey = sanitize_text_field($_REQUEST['pr']);
                $search = '_vipps_shareable_link_'.esc_sql($externalkey);
                $existing =  $wpdb->get_row("SELECT post_id from {$wpdb->prefix}postmeta where meta_key='$search' limit 1",'ARRAY_A');
                if (!empty($existing)) {
                    $posted = get_post_meta($existing['post_id'], $search, true);
                }
            }
        }

        $productinfo = false;
        if (is_array($posted)) {
            $productinfo = $posted;
        } else {
            $productinfo = $posted ? @json_decode($posted,true) : false;
        }

        if (!$productinfo) {
            $title = __("Product is no longer available",'woo-vipps');
            $content =  __("The link you have followed is for a product that is no longer available at this location. Please return to the store and try again",'woo-vipps');
            return $this->vipps->special_page_html($title,$content);
        }

        // Pass the productinfo to the express checkout form
        $args = array();
        $args['product_id'] = esc_attr(intval($productinfo['product_id'] ?? 0));
        $args['variation_id'] = esc_attr(intval($productinfo['variation_id'] ?? 0));
        $args['sku'] = esc_attr(sanitize_text_field($productinfo['product_sku'] ?? ""));
        $args['quantity'] = esc_attr(max(1, intval($productinfo['quantity'] ?? 0)));

        $payment_method = $this->vipps->get_payment_method_name();
        $btitle = esc_attr(sprintf(__('Buy now with %1$s', 'woo-vipps'), $payment_method));
        $bclass = esc_attr($payment_method);

        $content = "<p id=waiting>" . __("Please wait while we are preparing your order", 'woo-vipps') . "...</p>";
        $content .= "<div class='vipps-qr-purchase' style='visibility:hidden'>";
        $content .= "<a href='javascript:void(0)' class='single-product button vipps-buy-now $bclass' data-vipps-autostart='true' data-vipps-purchase='single' data-product_id='{$args['product_id']}' data-variation_id='{$args['variation_id']}' data-product_sku='{$args['sku']}' data-quantity='{$args['quantity']}' title='{$btitle}';
      >";
        $content .= $this->vipps->get_html_button_for_context('global');
        $content .= "</a>";
        $content .= "</div>";

        return $content;
    }

    public function vipps_express_checkout_consistency_check() {
        // We need a nonce to get here, but we should only get here when we have a cart, so this will not be cached.
        // IOK 2018-05-28
        $ok = isset($_REQUEST['sec']) && wp_verify_nonce($_REQUEST['sec'],'express');

        $backurl = wp_validate_redirect(@$_SERVER['HTTP_REFERER']);
        if (!$backurl) $backurl = home_url();

        if (!$ok) {
            wc_add_notice(__('Link expired, please try again', 'woo-vipps'));
            wp_redirect($backurl);
            exit();
        }

        if ( WC()->cart->get_cart_contents_count() == 0 ) {
            wc_add_notice(__('Your shopping cart is empty','woo-vipps'),'error');
            wp_redirect($backurl);
            exit();
        }

       add_filter('woo_vipps_express_checkout_consistent', '__return_true');
    }

    //  This is a landing page for the express checkout of the normal cart - it is done like this because this could take time on slower hosts.
    // IOK 2026-09-09 - nowadays this is only used for compatibility mode. It will automatically start express checkout of the current cart when reached.
    public function vipps_express_checkout() {
        // Some checks are made in template_redirect, we check here if they are ok IOK 2026-09-21
        if (!apply_filters('woo_vipps_express_checkout_consistent', false)) {
             $content = __('Link expired, please try again', 'woo-vipps');
             return $content;
        }

        do_action('woo_vipps_express_checkout_page');

        $payment_method = $this->vipps->get_payment_method_name();
        $btitle = esc_attr(sprintf(__('Buy now with %1$s', 'woo-vipps'), $payment_method));
        $bclass = esc_attr($payment_method);
        $sec = esc_attr($_REQUEST['sec']);
        $content = "";
        $content .= "<p id=waiting>" . __("Please wait while we are preparing your order", 'woo-vipps') . "...</p>";
        $content .= '<div class="vipps-cart-purchase" style="visibility:hidden">"';
        $content .= "<a href='javascript:void(0)' class='vipps-express-checkout short $bclass' data-vipps-autostart='true' data-sec='$sec' title='$btitle'>";
        $content .= $this->vipps->get_html_button_for_context('global');
        $content .="</a>";
        $content .="</div>";

        return $content;
    }

    public function register_product_grid_hook() {
        // Ended buy-now product block support for allproducts block. LP 29.11.2024

        /* This is for the other product blocks - here we only have a single HTML filter unfortunately */
        add_filter('woocommerce_blocks_product_grid_item_html', [$this, 'product_grid_item_html'], 10, 3);
    }

    public function product_grid_item_html($html, $data, $product) {
        if (!$this->loop_single_product_is_express_checkout_purchasable($product)) return $html;
        $stripped = preg_replace("!</li>$!", "", $html);
        $pid = $product->get_id();
        $button = '<div class="wp-block-button wc-block-components-product-button wc-block-button-vipps">';
        $button .= $this->get_buy_now_button($pid,false, null, false, '', 'catalog');
        $button .= '</div>';
        return $stripped . $button . "</li>";
    }

    public function redirect_legacy_buy_product() {
        // Handle legacy vipps-buy-now urls that auto-start express checkout for  certain product - in QR codes etc IOK 2026-09-11
        // We redirect these to the new location.
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (( ($_GET['VippsSpecialPage'] ?? '') == 'vipps-buy-product') || ($path && preg_match("!/vipps-buy-product/?$!", $path)) ) {
            $url = $this->vipps::get_special_page_url();
            $_GET['action'] = 'buy_product';
            $q = build_query($_GET);
            wp_redirect($url . "?" . $q, 302);
            exit();
        }
    }

    // Rest route: returns wc products, but only those purchasable by VMP express checkout. LP 2026-01-22
    // Called by the buy-now express block. LP 2026-01-22
    public function rest_express_checkout_products($request) {
        // Redirect product fetch to WC rest api. LP 2026-01-23
        $wc_request = new WP_REST_Request('GET', '/wc/store/v1/products');
        $wc_request->set_query_params($request->get_query_params());
        $response = rest_do_request($wc_request);
        if ($response->is_error()) {
                return $response;
        }
        $products = $response->get_data();

        // Extract variant products out from the parent product, so we can support these. LP 2026-01-22
        foreach($products as &$product) {
            if (!(isset($product['variations']) && is_array($product['variations']) && $product['variations'])) continue;

            foreach($product['variations'] as $variation) {
                $v = wc_get_product($variation->id);
                if (!is_a($v, 'WC_Product')) continue;
                $products[] = [
                'is_variation' => true,
                'parent' => $product['id'],
                'id' => $v->get_id(),
                'sku' => $v->get_sku(),
                'type' => $v->get_type(),
                'slug' => $v->get_slug(),
                'name' => $v->get_name()
                ];
            }
        }

        // Filter only Express-purchaseable products, variant parents should also be removed here. LP 2026-01-22
        $filtered_products = array_filter($products, fn($p) => $this->loop_single_product_is_express_checkout_purchasable(wc_get_product($p['id'])));
        // Reindex array to fix output. LP 2026-01-22
        $filtered_products = array_values($filtered_products);
        $response->set_data($filtered_products);
        return $response;
    }
}
