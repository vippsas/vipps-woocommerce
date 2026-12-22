<?php
/*
   Delegate class for talking to Vipps MobilePay, encapsulating all the low-level behaviour and mapping error codes to exceptions

This file is part of the plugin Pay with Vipps and MobilePay for WooCommerce
Copyright (c) 2019 WP-Hosting AS

MIT License

Copyright (c) 2019 WP-Hosting AS

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.

 */
if ( ! defined('ABSPATH') ) {
    exit; // Exit if accessed directly
}
require_once dirname(__DIR__) . '/api/VippsApi.class.php';
require_once dirname(__DIR__) . '/express/VippsExpress.class.php';
require_once dirname(__DIR__) . '/lifecycle/VippsPaymentLifecycle.class.php';
require_once dirname(__DIR__) . '/operations/VippsOperations.class.php';

class WC_Gateway_Vipps extends WC_Payment_Gateway {
    public $form_fields = null;
    public $dev_form_fields = null;
    public $id = 'vipps';
    public $icon = ''; 
    public $has_fields = true;
    public $method_title = 'Vipps MobilePay';
    public $title = 'Vipps MobilePay';
    public $method_description = "";
    public $apiurl = null;
    public $testapiurl = null;
    public $api = null;
    public $supports = null;
    public $express_checkout_supported_product_types;

    public $captured_statuses;

    private ?VippsOperations $operations = null;
    private array $failed_status_refunds = [];

    private static $instance = null;  // This class uses the singleton pattern to make actions easier to handle

    protected $keyset = null; // This will contain all api keys etc for  the gateway, keyed on the merchant serial number.

    // Just to avoid calculating these alot
    private $page_templates = null;
    private $page_list = null;



    // This returns the singleton instance of this class
    public static function instance() {
            if (null === self::$instance) {
                self::$instance = new self();
            }
            return self::$instance;
    } 

    public function add_image_upload_setting_widget () {
        add_action('admin_enqueue_scripts', function ($suff) {
            if ($suff  == 'woocommerce_page_wc-settings' && (($_REQUEST['section'] ?? false) == 'vipps')) {
               if (!did_action('wp_enqueue_media')) {
		wp_enqueue_media();
	       }
            } 
        });
    }         

    
    // Generates html for the woo_vipps_image settings widget type
    public function generate_woo_vipps_image_html  ($key, $field) {
        $field_key = $this->get_field_key( $key );
        $defaults  = array(
                'title'             => '',
                'disabled'          => false,
                'class'             => '',
                'css'               => '',
                'placeholder'       => '',
                'type'              => 'woo_vipps_image',
                'desc_tip'          => false,
                'description'       => '',
                'custom_attributes' => array(),
                );
        $data = wp_parse_args( $field, $defaults );

        $imgid = intval($this->get_option($key));
        $image = $imgid ?  wp_get_attachment_image_src($imgid) : "";

        ob_start();
        ?>
            <tr valign="top">
            <th scope="row" class="titledesc">
            <label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo $this->get_tooltip_html( $data ); // WPCS: XSS ok. ?></label>
        </th>
            <td class="forminp">
            <fieldset>
            <legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span></legend>
<?php if ($image): ?>
         <a href="#" class="woo-vipps-image-upload"><img style="max-width: 360px; max-height: 360px" src="<?php echo $image[0]; ?>" /><span style="display:none" class='uploadtext'><?php _e('Upload image', 'woo-vipps'); ?></span></a>
         <a href="#" class="woo-vipps-image-remove"><?php _e('Remove image', 'woo-vipps');?></a>
<?php else: ?>
         <a href="#" class="woo-vipps-image-upload"><img style="display:none; max-width:360px; max-height: 360px"/><span class='uploadtext'><?php _e('Upload image', 'woo-vipps'); ?></span></a>
         <a href="#" class="woo-vipps-image-remove" style="display:none;"><?php _e('Remove image', 'woo-vipps');?></a>
<?php endif; ?>
            <input type="hidden" class="woo-vipps-image-input <?php echo esc_attr( $data['class'] ); ?>" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" value="<?php echo esc_attr($imgid); ?>" <?php echo $this->get_custom_attribute_html( $data ); // WPCS: XSS ok. ?> />
        <?php echo $this->get_description_html( $data ); // WPCS: XSS ok. ?>
        </fieldset>
            </td>
            </tr>
            <?php

            return ob_get_clean();
    }

    // Various setting migrations. LP 2026-11-05
    private function maybe_migrate_settings() {
        $this->migrate_keyset_with_country_detection();
        $current = get_option('woocommerce_vipps_settings', array());
        $new = null;

        // Previously, certain settings were guarded by a "developermode" setting. We are removing
        // that, but if it was off, we must turn off testmode too. IOK 2026-11-05
        if (isset($current['developermode'])) {
           $previous = $current['developermode'];
           $new = $new ?: $current;
           // Turn off testmode if devmode was off.
           if ('no' === $previous) {
               $new['testmode'] = 'no';
           }
           unset($new['developermode']);
           $this->log(__("Migrating developermode settings", 'woo-vipps'));
        }

        // Migrate removed alternative 'none' for option 'singleproductexpress' to the new option 'express_singleproduct_enabled'.
        // 'singleproductexpress' now specifies which products that support express generally, and 'express_singleproduct_enabled'
        // is whether to show Express button on single product page/context specifically. LP 2026-09-29
        if ('none' === ($current['singleproductexpress'] ?? null)) {
            $new = $new ?: $current;
            $new['singleproductexpress'] = 'all';
            if (!isset($new['singleproductexpressarchives'])) {
                $new['singleproductexpressarchives'] = 'no';
            }
            if (!isset($new['express_singleproduct_enabled'])) {
                $new['express_singleproduct_enabled'] = 'no';
            }
           $this->log(__("Migrating single product express settings", 'woo-vipps'));
        }
    
        if ($new) {
           update_option('woocommerce_vipps_settings', $new);
        }

    }

    // Migrates the keysets to include the country setting if it's missing
    // This is an initial migration step to ensure the country setting is explicitly set.
    // We do this because we no longer want to automatically guess payment method name. NT-2024-10-15
    private function migrate_keyset_with_country_detection() {
        $settings = get_option('woocommerce_vipps_settings', array());
        if ($settings['country'] ?? false) return; // Already set, do nothing IOK 2024-10-17

        // Now we are only wanting to do this with people who have already configured the plugin. These will have at least this value set:
        if ($settings['payment_method_name'] ?? false) {
            // This assumes that EUR == FI which will be correct for all users reaching this branch IOK 2024-10-17
            $detected_country = Vipps::country_from_currency(get_woocommerce_currency());
            // If we can't detect the country, there's nothing to migrate. "this cannot happen" etc. 
            if (!$detected_country) return;

            $settings['country'] = $detected_country;
            update_option('woocommerce_vipps_settings', $settings);
            delete_transient('_vipps_keyset');
            return;
        }
    }

    public function __construct() {
        $this->testapiurl = 'https://apitest.vipps.no';
        $this->apiurl = 'https://api.vipps.no';

        $this->maybe_migrate_settings();
        $this->init_form_fields();
        $this->init_settings();

        if (Vipps::$brand_merged) {
            $this->method_description = __('Offer Vipps as a payment method', 'woo-vipps');
            $this->method_title = 'Vipps';
            $this->title = 'Vipps';
        } else {
            $this->method_description = __('Offer Vipps MobilePay as a payment method', 'woo-vipps');
            $this->method_title = 'Vipps MobilePay';
            $this->title = 'Vipps MobilePay';
        } 
        $this->icon = VippsBrandImages::company_logo(Vipps::$brand_merged, Vipps::$brand_merged ? $this->get_option('country') : '');

        $this->api = new VippsApi($this);

        $this->supports = array('products','refunds');

        // we need to disallow certain types of refunds; mostly manual refunds done before capture. IOK 2026-02-24
        add_action( 'woocommerce_create_refund', array($this, 'woocommerce_create_refund'), 10, 2);
        add_action('woocommerce_order_item_add_action_buttons', [$this, 'show_manual_refund_restriction']);
        add_action('woocommerce_refund_created', [$this, 'note_manual_refund'], 10, 2);

        // We can't guarantee any particular product type being supported, so we must enumerate those we are certain about
        // IOK 2020-04-21 Add support for WooCommerce Product Bundles
        $supported_types= array('simple','variable','variation','bundle', 'yith_bundle', 'gift-card');
        $this->express_checkout_supported_product_types = apply_filters('woo_vipps_express_checkout_supported_product_types',  $supported_types);

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options') );
        add_action('admin_init', array($this, 'add_image_upload_setting_widget'));

        // Shops can add custom capture statuses or remove Processing to use it
        // for reservations (IOK 2018-10-05 and 2018-12-05). We now exclude the
        // configured reservation status automatically. By default this removes
        // Processing and leaves Completed as the capture trigger. CDX 2026-12-17
        $resultstatus = $this->get_option('result_status');
        $captured_statuses = apply_filters('woo_vipps_captured_statuses', array('processing', 'completed'));
        $captured_statuses = array_diff($captured_statuses, array($resultstatus));

        $this->captured_statuses = $captured_statuses;

        $non_completed_captured_statuses = array_diff($captured_statuses, array('completed'));

        // Capture on entry to each remaining status, regardless of the previous one. CDX 2026-12-17
        foreach($captured_statuses as $capstatus) {
           add_action('woocommerce_order_status_' . $capstatus, array($this, 'maybe_capture_payment'));
        }
        // We will refund money on cancelled orders, but only if they are *relatively new*. This is to 
        // avoid accidents and issues where old orders are *somehow* cancelled even though they are complete. IOK 2024-08-12
        // A merchant accidentally cancelled an old, high-value completed order.
        // The age limit protects against an unintended automatic refund in that situation. CDX 2026-12-16
        add_action('woocommerce_order_status_cancelled', array($this, 'maybe_cancel_order'));
        $this->register_refunded_status_hooks();

        // Possibly delete orders that never went anywhere
        add_action('woocommerce_order_status_pending_to_cancelled', array($this, 'maybe_delete_order'), 99999, 1);

        // Disable emails for cancelled express orders that never went anywhere IOK 2026-09-09
        add_filter('woocommerce_email_enabled_cancelled_order', [VippsExpress::class, 'cancelled_order_email_enabled'], 10, 2);

        // Handle orders when authorized
        add_action('woocommerce_payment_complete', array($this, 'order_payment_complete'), 10, 1);

        // when an order is complete, we need to check if there is reserved amount that is not captured
        // if so, we need to cancel this amount PMB 2024-11-21
        // nb: note very late priority - we must have captured before, please
        // Also for orders that have been partially or completely refunded, or need to be set to cancelled IOK 2026-01-26
        $this->register_reservation_release_hooks();

        // New handling for callbacks in the action scheduler. LP 2026-03-27
        add_action('woo_vipps_action_process_callback', [$this, 'action_process_callback'], 10, 5);

        // Endpoint for setting shipping data for express checkout orders. LP 2026-03-30
        add_action('rest_api_init', function() {
                   register_rest_route(Vipps::get_rest_namespace('v1'), '/order-set-shipping', [
                        'methods' => 'POST',
                        'callback' => [$this, 'rest_order_set_shipping'],
                        'permission_callback' => function($request) {
                            // Note: permission callbacks run twice, on purpose. LP 2026-04-01
                            // https://github.com/WP-API/WP-API/issues/2400
                            $input_token = $request->get_header('X-WooVipps-Token');

                            $order_id = $request->get_param('order_id');

                            $order = wc_get_order($order_id);
                            if (!is_a($order, 'WC_Order')) {
                                return new WP_Error('order_not_found', __('Order not found', 'woo-vipps'), ['status' => 404, 'order_id' => $order_id]);
                            }

                            // a small bit of security
                            $auth_token = $order->get_meta('_vipps_authtoken');
                            if (!$input_token || !$auth_token || !hash_equals($input_token, $auth_token)) {
                                /* translators: endpoint path, order id */
                                $this->log(sprintf(__('Wrong authtoken for rest endpoint %1$s for order %2$s', 'woo-vipps'), '/order-set-shipping', $order_id), 'warning');
                                return false;
                            }
                            return true;

                        },
                        'args' => [
                            'order_id' => [
                                'required' => true,
                                'validate_callback' => fn($param, $request, $key) => is_numeric($param),
                                'sanitize_callback' => fn($param, $request, $key) => intval($param),
                            ],
                            /* Data from Vipps callback or api poll. LP 2026-03-30 */
                            'vipps_order_data' => [
                                'required' => true,
                                'validate_callback' => fn($param, $request, $key) => is_array($param),
                                'sanitize_callback' => fn($param, $request, $key) => map_deep($param, 'sanitize_text_field'),
                            ],
                        ],
                   ]);
        });
    }

    // Run the release check after capture and refund handlers have finished. CDX 2026-12-16
    protected function register_reservation_release_hooks() {
        foreach ($this->operations()->get_release_statuses() as $status) {
            add_action('woocommerce_order_status_' . $status, [$this, 'maybe_cancel_reserved_amount'], 99, 1);
        }
    }

    // this function is called after an order is changed to complete/refunded/cancelled. It checks if there is reserved money that is not captured
    // if there still is money reserved, then this amount is cancelled  PMB 2024-11-21
    // Ensure we've updated the vipps status before calling this. IOK 2026-01-28
    // These are the default statuses. woo_vipps_release_statuses can change when
    // we check for release. The same payment safeguards still apply. CDX 2026-12-16
    public function maybe_cancel_reserved_amount ($orderid) {
        $order = wc_get_order($orderid);
        if (!$order) return;
        if (! Vipps::is_vipps_order($order)) return false;

        try {
            if (!$this->operations()->should_release_reservation($order, $this)) return false;
            $ok = $this->cancel_payment($order);
        } catch (Exception $e) {
            $ok = false;
            // if this happens, we just log it - we may not have an active admin
            $msg = sprintf(__('Was not able to cancel remaining amount for the order %1$s: %2$s','woo-vipps'), $orderid, $e->getMessage());
            $order->add_order_note($msg);
            $this->log($msg,'error');
        }

        // we just return true from this function for now PMB 2024-11-21
        // return false if we couldn't cancel reserved. IOK 2024-11-22
        return $ok;
    }


    public function get_icon () {
        $payment_method = $this->get_payment_method_name();
        $src = VippsBrandImages::wallet_mark($payment_method);
        return '<img src="' . esc_attr($src) . '" alt="' . $payment_method . '">';
    }


    // True iff this gateway is currently in test mode. IOK 2019-08-30
    public function is_test_mode() {
       if (VIPPS_TEST_MODE) return true;
       if ($this->get_option('testmode') == 'yes') return true;
       return false;
    }
    // These abstraction gets the correct client id and so forth based on whether or not test mode is on
    // "test mode" is now per MSN, so we accept that as an argument IOK 2023-12-19
    public function apiurl ($msn="") {
       if (!$msn) $msn = $this->get_merchant_serial();
       $keyset = $this->get_keyset();
       $entry  = $keyset ? ($keyset[$msn] ?? null) : null;
       if (!$entry) {
           $testmode = $this->is_test_mode();
       } else {
           $testmode = $entry['testmode'];
       }
       if ($testmode) return $this->testapiurl;
       return $this->apiurl;
    }

    // This returns the *current* merchant serial number. There may be more than one, for instance if the test mode is on.
    // IOK 2023-12-19
    public function get_merchant_serial() {
        $live = $this->get_option('merchantSerialNumber');
        if (!$this->is_test_mode()) return $live;

        // A forced test mode can bypass the settings screen. Never fall back to
        // live credentials, even if a previous test keyset is cached. Return an
        // empty MSN so the settings screen can still load. CDX 2026-12-22
        $test = $this->get_option('merchantSerialNumber_test');
        if (!$test || (string) $test === (string) $live ||
            !$this->get_option('clientId_test') || !$this->get_option('secret_test') ||
            !$this->get_option('Ocp_Apim_Key_eCommerce_test')) {
            return '';
        }
        return !empty($this->get_keyset()[$test]['testmode']) ? $test : '';
    }

    // Returns a table of all the keydata of this instance, keyed on MSN. IOK 2023-12-19
    public function get_keyset() {
        if ($this->keyset) return $this->keyset;
        $stored = get_transient('_vipps_keyset');
        $test = $this->get_option('merchantSerialNumber_test');
        // Older caches may omit the test merchant while live mode is selected. CDX 2026-12-15
        if ($stored && (!$test || isset($stored[$test]))) return $stored;

        $keyset = [];
        $main = $this->get_option('merchantSerialNumber');
        if ($main) {
            $data = ['client_id'=>$clientid=$this->get_option('clientId'), 
                'client_secret' => $this->get_option('secret'), 
                'sub_key'=>$this->get_option('Ocp_Apim_Key_eCommerce'),
                'country' => $this->get_option('country'),
                'gw' => 'vipps'
            ];
            if (! in_array(false, array_map('boolval', array_values($data)))) {
                $data['testmode'] = 0; // Must add after 
                $keyset[$main] = $data;
            }
        }

        // Keep both configured merchants available for webhooks and existing payments. CDX 2026-12-15
        if ($test && !isset($keyset[$test])) {
            $data = [
                'client_id'=>$clientid=$this->get_option('clientId_test'),
                'client_secret' => $this->get_option('secret_test'), 
                'sub_key'=>$this->get_option('Ocp_Apim_Key_eCommerce_test'),
                'country' => $this->get_option('country'),
                'gw' => 'vipps'
            ]; 

            if (! in_array(false, array_map('boolval', array_values($data)))) {
                $data['testmode'] = 1;
                $keyset[$test] = $data;
            }
        }

        $this->keyset = $keyset;
        // Incomplete test credentials can leave the rebuilt keyset unchanged. CDX 2026-12-15
        if ($stored !== $keyset) set_transient('_vipps_keyset', $keyset, DAY_IN_SECONDS);
        return $keyset;
    }

    // Get and show any keysets from the Vipps Recurring plugin too IOK 2024-11-29
    private function get_recurring_keysets () {
        $res = [];
        $settings = get_option( 'woocommerce_vipps_recurring_settings' );
        if (empty($settings)) return $res;

        $country = $this->get_option('country');

        $client_id     =  $settings["client_id"] ?? "";
        $client_secret =  $settings["secret_key"] ?? "";
        $subscription_key =  $settings["subscription_key"] ?? "";
        $merchant_serial_number =  $settings["merchant_serial_number"] ?? "";
        if ($merchant_serial_number && $client_id && $client_secret && $subscription_key ) {
           $res[$merchant_serial_number] = ['client_id' => $client_id, 'client_secret' => $client_secret, 'sub_key' => $subscription_key, 'country' => $country, 'testmode' => 0, 'gw'=>'vipps_recurring'];
        }

        $client_id     =  $settings["test_client_id"] ?? "";
        $client_secret =  $settings["test_secret_key"] ?? "";
        $subscription_key =  $settings["test_subscription_key"] ?? "";
        $merchant_serial_number =  $settings["test_merchant_serial_number"] ?? "";
        if ($merchant_serial_number && $client_id && $client_secret && $subscription_key ) {
           $res[$merchant_serial_number] = ['client_id' => $client_id, 'client_secret' => $client_secret, 'sub_key' => $subscription_key, 'country' => $country, 'testmode' => 1, 'gw'=>'vipps_recurring'];
        }
        return $res;
    }

    // Return all webhooks for our MSNs
    public function get_webhooks_from_vipps () {
        $keys = $this->get_keyset();
        $hooks = [];
        foreach($keys as $msn=>$data) {
            try {
                $hooks[$msn] = $this->api->get_webhooks($msn);
            } catch (Exception $e) {
                $this->log(sprintf(__('Could not get webhooks for Merchant Serial Number  %1$s: %2$s', 'woo-vipps'), $msn, $e->getMessage()), 'error');
                $hooks[$msn] = false;
            }
        }
        return $hooks;
    }


    // The rest of the settings gets the correct client id, secret, sub key and order prefix based on the MSN.
    public function get_clientid($msn="") {
        if (!$msn) $msn = $this->get_merchant_serial();
        $keyset = $this->get_keyset();
        if (!isset($keyset[$msn])) return false;
        return $keyset[$msn]['client_id'];
    }
    public function get_secret($msn="") {
        if (!$msn) $msn = $this->get_merchant_serial();
        $keyset = $this->get_keyset();
        if (!isset($keyset[$msn])) return false;
        return $keyset[$msn]['client_secret'];
    }
    public function get_key($msn="") {
        if (!$msn) $msn = $this->get_merchant_serial();
        $keyset = $this->get_keyset();
        if (!isset($keyset[$msn])) return false;
        return $keyset[$msn]['sub_key'];
    }
    public function get_country($msn="") {
        if (!$msn) $msn = $this->get_merchant_serial();
        $keyset = $this->get_keyset();
        if (!isset($keyset[$msn])) return false;
        return $keyset[$msn]['country'];
    }

    public function get_orderprefix() {
        $prefix = $this->get_option('orderprefix');
        return $prefix;
    }

    // We did shenanigans here earlier, we don't have to do that anymore. IOK 2022-12-09
    public function get_return_url($order=null) {
        $url = parent::get_return_url($order); 
        return $url;
    }


    public function maybe_delete_order ($orderid) {
        return VippsExpress::maybe_delete_order($this, $orderid);
    }


    // Return the status to use after return from Vipps for orders that are not both "virtual" and "downloadable".
    // These orders are *not* complete, and payment is *not* captured, which is why the default status is 'on-hold'.
    // If you use custom order statuses, or if you don't capture on 'processing' - see filter 'woo_vipps_captured_statuses' -
    // you can instead use 'processing' here - which is much nicer. 
    // If you do so, remember to capture *before* shipping is done on the order - if you send the package and then do 'complete', 
    // the capture may fail. IOK 2018-12-05
    //
    // IOK As of 2023-12-22, the default is now 'processing', since this is more in line with what other gateways are using,
    // what other integrations and plugins expect, the most popular choice by users; and because of the fact that "on-hold" is
    // normally used to indicate "a problem with the order". Not being able to capture a reserved order has to my knowledge at this
    // point only happened once, in 2018, with a completely different api and backend.
    public function after_vipps_order_status($order=null) {
      // Revert to on-hold if the user tries to set a payment status that is a 'captured' status IOK 2024-01-25
      $defaultstatus = 'on-hold';

      $chosen = $this->get_option('result_status');
      $newstatus = apply_filters('woo_vipps_after_vipps_order_status', $chosen, $order);

      if (in_array($newstatus, $this->captured_statuses)){
             $this->log(sprintf(__("Cannot use %1\$s as status for non-autocapturable orders: payment is captured on this status. See the woo_vipps_captured_statuses-filter.",'woo-vipps'), $newstatus),'debug');
             return  $defaultstatus;
      }
      return $newstatus;
    }

    // Create callback urls' using WC's callback API in a way that works with Vipps callbacks and both pretty and not so pretty urls.
    private function make_callback_urls($forwhat,$token='', $reference=0) {
        // Passing the token as GET arguments, as the Authorize header is stripped. IOK 2018-06-13
        // This applies to Ecom, Checkout and Express Checkout callbacks.  For epayment, we instead need to use 
        // the webhook api, which is altogether different. IOK 2023-12-19
        $url = home_url("/", 'https');
        $queryargs = [];
        if ($token) $queryargs['tk']=$token;
        if ($reference) $queryargs['id']=$reference;

        // HTTPS required. IOK 2018-05-18
        // If the user for some reason hasn't enabled pretty links, fall back to ancient version. IOK 2018-04-24
        if ( !get_option('permalink_structure')) {
            $queryargs['wc-api'] = $forwhat;
        } else {
            $url = trailingslashit(home_url("wc-api/$forwhat", 'https'));
        }
        // And we need to add an empty "callback" query arg as the very last arg to receive the actual callback.
        // We can't use add_query_arg for that, as an empty argument will remove the equals-sign.
        $callbackurl = add_query_arg($queryargs, $url) . "&callback=";
        return  $callbackurl;
    }

    // Webhook callbacks do not pass GET arguments at all, but do provide an X-Vipps-Authorization header for verification. IOK 2023-12-19
    public function webhook_callback_url () {
        $url = home_url("/", 'https');
        $queryargs = ['callback'=>'webhook'];
        $forwhat = 'wc_gateway_vipps'; // Same callback as for epayment, checkout, express checkout
        // HTTPS required. IOK 2018-05-18
        // If the user for some reason hasn't enabled pretty links, fall back to ancient version. IOK 2018-04-24
        if ( !get_option('permalink_structure')) {
            $queryargs['wc-api'] = $forwhat;
        } else {
            $url = trailingslashit(home_url("wc-api/$forwhat", 'https'));
        }
        $callbackurl = add_query_arg($queryargs, $url);
        return  $callbackurl;
    }


    // The main payment callback
    public function payment_callback_url ($token='', $reference=0) {
        return $this->make_callback_urls('wc_gateway_vipps',$token, $reference);
    }
    public function shipping_details_callback_url($token='',$reference=0) {
        return $this->make_callback_urls('vipps_shipping_details',$token,$reference);
    }

    // Allow user to select the template to be used for the special Vipps pages. IOK 2020-02-17
    public function get_theme_page_templates() {
        if (!$this->page_templates) {
            $choices = array('' => __('Use default template', 'woo-vipps'));
            foreach(wp_get_theme()->get_page_templates() as $filename=>$name) {
                $choices[$filename]=$name;
            }
            $this->page_templates = $choices;
        }
        return $this->page_templates;
     }

    public function product_supports_express_checkout($product) {
        return VippsExpress::product_supports_express_checkout($this, $product);
    }

    public function product_supports_checkout($product) {
        return VippsExpress::product_supports_checkout($this, $product);
    }

    public function cart_supports_checkout($cart=null) {
        return VippsExpress::cart_supports_checkout($this, $cart);
    }

    public function cart_supports_express_checkout($cart=null) {
        return VippsExpress::cart_supports_express_checkout($this, $cart);
    }

    public function show_express_checkout() {
        return VippsExpress::show_express_checkout($this);
    }

    public function show_login_with_vipps() {
        return false;
    }

    // Woo checks the balance at priority 10 even when our gateway refund failed.
    // Limit the manual refund guard to this order and this status change. CDX 2026-12-16
    protected function register_refunded_status_hooks() {
        // Add a full refund if neccessary *before* woocommerce does, on priority 10 IOK 2026-01-28
        add_action('woocommerce_order_status_refunded', array($this, 'maybe_refund_order'), 9, 1);
        add_action('woocommerce_order_status_refunded', function ($order_id) {
            unset($this->failed_status_refunds[$order_id]);
        }, 11);
    }

    /**
     * Refund the outstanding Woo balance when the order becomes Refunded.
     * A failure must prevent both Woo's automatic manual refund and the later
     * release of reserved funds. See payment/operations/refunds.md. CDX 2026-12-16
     */
    public function maybe_refund_order($order_id) {
        $order = wc_get_order($order_id);
        if (! Vipps::is_vipps_order($order)) return false;
        try {
            $order = $this->update_vipps_payment_details($order); 
        } catch (Exception $e) {
            //Do nothing with this for now
            $this->log(__("Error getting payment details before doing refund: ", 'woo-vipps') . $e->getMessage(), 'warning');
        }
        $payment = VippsPaymentLifecycle::get_payment_status($this, $order);
        if ($payment == 'initiated' || $payment == 'cancelled') {
            return true; // Can't refund these
        }

        // This will create + process a refund for the captured amount (if any). IOK 2026-01-26
        // We always run this since woo will create a manual refund on this status change: we want the refund to be through our gw instead. LP 2026-06-10
        // If we cannot identify the payment state, skip the refund and block Woo's manual fallback. CDX 2026-12-17
        if ($payment === 'unknown') {
            $order->add_order_note(__('Unknown payment status','woo-vipps'));
            $result = false;
        } else {
            $result = $this->wc_order_fully_refunded($order_id);
        }
        if ($result === false) {
            if (doing_action('woocommerce_order_status_refunded')) {
                $this->failed_status_refunds[$order_id] = true;
            }
            $this->operations()->block_release($order);
            return false;
        }

        // After a successful full refund we have finished capturing, even if we
        // never collected anything. The order is ready for cancellation of any
        // remaining reservation. CDX 2026-12-16
        // We used to cancel here and after a complete capture. Both paths now leave
        // cancellation to a single entry point, maybe_cancel_reserved_amount().
        // An existing full Woo refund needs no further request. CDX 2026-12-16
        $this->operations()->finish_capturing($order);
        $order->save();
    }
   
    /**
     * When the merchant cancels an order, refund any money already collected
     * before allowing the remaining reservation to be released. Old orders with
     * captured funds need merchant review. An order with only a reservation
     * needs no Woo refund. CDX 2026-12-16
     */
    public function maybe_cancel_order($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || !Vipps::is_vipps_order($order)) return false;

        $payment = VippsPaymentLifecycle::get_payment_status($this, $order);
        $sale = $order->get_meta('_vipps_status') === 'SALE';
        try {
            if ($payment === 'authorized' && $order->get_meta('_vipps_api') !== 'banktransfer') {
                // The merchant may have captured in the portal. Verify that before
                // deciding whether cancellation also requires a refund. CDX 2026-12-16
                $this->operations()->refresh_accounting($order, $this);
            } else {
                // Unfinished payments can still require the Checkout session.
                // Bank transfers have no ePayment balances. CDX 2026-12-16
                $order = $this->update_vipps_payment_details($order);
            }
        } catch (Exception $e) {
            $msg = __("Error getting payment details before doing cancel: ", 'woo-vipps') . $e->getMessage();
            $this->log($msg, 'warning');
            $order->add_order_note($msg);
            $this->operations()->block_release($order);
            $order->save();
            return false;
        }

        $payment = VippsPaymentLifecycle::get_payment_status($this, $order);
        if ($payment === 'initiated' || $payment === 'cancelled') {
            return true; // Can't cancel these
        }

        if ($payment === 'unknown') {
            $order->add_order_note(__('Unknown payment status','woo-vipps'));
            $this->operations()->block_release($order);
            return false;
        }

        $needs_refund = $sale || $payment === 'complete' || (int) $order->get_meta('_vipps_captured') > 0;
        if ($needs_refund) {
            $days_threshold = apply_filters('woo_vipps_cancel_refund_days_threshold', 30);
            $age = time() - $order->get_date_created()->getTimestamp();
            if ($age > $days_threshold * DAY_IN_SECONDS) {
                $note = sprintf(__('Order with captured funds older than %d days cancelled - because the order is this old, it will not be automatically refunded at Vipps. Manual refund may be required.', 'woo-vipps'), $days_threshold);
                $order->add_order_note($note);
                // An earlier capture may have enabled release. Leave this old
                // payment untouched until the merchant reviews it. CDX 2026-12-16
                $this->operations()->block_release($order);
                $order->save();
                $this->adminerr(__('Order', 'woo-vipps') . " " . $order->get_id() . ": " . $note);
                Vipps::instance()->store_admin_notices();
                return false;
            }
        }

        // Refund the outstanding Woo balance before releasing the reservation.
        // If Woo has already recorded a full refund, the helper returns without
        // sending another request. Only false signals failure. CDX 2026-12-17
        if ($needs_refund && $this->wc_order_fully_refunded($order_id) === false) {
            $this->operations()->block_release($order);
            return false;
        }
        $this->operations()->finish_capturing($order);
        $order->save();
    }

    // IOK 2024-09-01 In general, we can refund most Vipps Mobilepay orders through the api,
    // however, this is not the case for the Bank Transfer method available through Checkout. 
    public function can_refund_order( $order ) {
        $method = $order->get_meta('_vipps_api');
        switch ($method) {
            case 'banktransfer':
                return false;
                break;
            case 'epayment':
                return true;
                break;
                // Default is true; but the above are exhaustive IOK 2026-08-18
            default:
                return true;
                break;
        }
    }

    // This is ran in woocommerce_order_status_refunded *before* woos own  wc_order_fully_refunded (priority 9)
    // so that we can create a through-the-gateway refund for this if neccessary. That way, *our* logic for refunds occur
    // instead of the normal woo logic. IOK 2026-04-16
    /**
     * Ask Woo to refund the outstanding order balance through this gateway.
     * Returns true on success, null when already refunded and false on failure.
     * See payment/operations/refunds.md for the status hooks. CDX 2026-12-16
     */
    public function wc_order_fully_refunded ($orderid) {
        $order = wc_get_order($orderid);
        if (! Vipps::is_vipps_order($order)) return false;

        // First check to see if we actually need to refund anything now IOK 2026-02-16
        $max_refund = wc_format_decimal( $order->get_total() - $order->get_total_refunded() );
        // Rounding earlier refunds can leave the string '-0', which PHP treats as true. CDX 2026-12-16
        if ( (float) $max_refund <= 0 ) {
            return;
        }

        // process_refund() refreshes the balances when Woo submits the gateway refund. CDX 2026-12-16
        $data = [];
        $data['amount'] = $max_refund;
        $data['reason'] = __( 'Order fully refunded.', 'woocommerce' );
        $data['order_id'] = $orderid;
        $data['refund_payment'] = true; // This should call our "process_refund" instead of adding a manual refund
      
        // IOK 2026-04-17 Should be all remaining un-refunded line items
        $line_items = apply_filters('woo_vipps_order_fully_refunded_line_items', $this->get_remaining_refundable_line_items($order), $order);
        $data['line_items'] = $line_items;
       
        wc_switch_to_site_locale();
        try {
            $the_refund = wc_create_refund($data);
        } finally {
            wc_restore_locale();
        }
        if (is_wp_error($the_refund)) {
            $msg = $the_refund->get_error_message();
            $order->add_order_note(sprintf(__("Error when refunding payment through %1\$s:", 'woo-vipps'), $this->get_payment_method_name()) . ' ' . $msg);
            $order->save();
            $this->adminerr($msg);
            return false;
        }
        return true;
    }


    // IOK 2026-04-16 Build wc_create_refund() line_items for all remaining refundable order items - used to provide line-item info for the refund to be processed when
    // "fully refunded" is done.
    //  [ $item_id => ['qty'          => 1, 'refund_total' => '100.00', 'refund_tax'   => [ 1 => '25.00' ], *   ], ... ]
    //  Includes line items, fees and shipping. For fees/shipping, qty is set to 0.
    private function get_remaining_refundable_line_items( WC_Order $order ) {
        $items = $order->get_items( array( 'line_item', 'fee', 'shipping' ));

        $new_refund_line_items = [];
        foreach($items as $item_id => $item) {
            $new_refund_line = [];

            // Calculate remaining tax for this line item; by tax id. The shape is [ [total] => [tax_id => value_for_this_tax_id] ].
            // We want the tax id and the value.
            $tax_data = wc_tax_enabled() ? $item->get_taxes() : false;
            $remaining_tax = [];
            if ($tax_data) {
                foreach($tax_data['total'] as $tax_id => $value) {
                    if ('' === $value) continue; // don't add empty string as tax value, fatal crash. LP 2026-06-08
                    $remaining_tax[$tax_id] = $value;
                }
            }
            // We can then subtract the tax already refunded for each of these items.
            foreach($remaining_tax as $tax_id => $current) {
                $refunded = $order->get_tax_refunded_for_item($item_id, $tax_id,  $item->get_type());
                $remaining = wc_format_decimal($current-$refunded);
                if ($remaining > 0) {
                    $remaining_tax[$tax_id] = wc_format_decimal($current-$refunded);
                } else {
                    unset($remaining_tax[$tax_id]);
                }
            }

            // Then the quantity
            $qty = (int) $item->get_quantity();
            $refunded_quantity = abs((int) $order->get_qty_refunded_for_item($item_id, $item->get_type())); // Documented to be positive since 3.0, seems to be actually negative. 
            $remaining_quantity = $qty-$refunded_quantity;

            $total = $item->get_total();
            $refunded_total =  $order->get_total_refunded_for_item($item_id, $item->get_type()); // A positive value
            $remaining_total = wc_format_decimal($total-$refunded_total);


            if ($remaining_quantity>0 || !empty($remaining_tax) || $remaining_total > 0) {
                $new_refund_line['qty'] = max(0,$remaining_quantity);
                $new_refund_line['refund_tax'] = $remaining_tax;
                $new_refund_line['refund_total']  = $remaining_total;
                $new_refund_line_items[$item_id]  = $new_refund_line;
            }

        }

        return $new_refund_line_items;

    }

    
    // This is for orders that are 'reserved' at Vipps but could actually be captured at once because
    // they don't require payment. So we try to capture. IOK 2020-09-22
    // do NOT call this unless the order is 'reserved' at Vipps!
    protected function maybe_complete_payment($order) {
        if (! Vipps::is_vipps_order($order)) return false;
        if ($order->needs_processing()) return false; // No auto-capture for orders needing processing
        // IOK 2018-10-03 when implementing partial capture, this must be modified.
        $captured = intval($order->get_meta('_vipps_captured')); 
        $vippsstatus = $order->get_meta('_vipps_status');
        if ($captured || $vippsstatus == 'SALE') { 
          return true;
        }
        $ok = 0;
        try {
            $ok = $this->capture_payment($order);
            if ($ok) {
                $order->add_order_note(sprintf(__('Payment automatically captured at %1$s for order not needing processing','woo_vipps'), $this->get_payment_method_name()));
            }
        } catch (Exception $e) {
            $order->add_order_note(sprintf(__('Order does not need processing, but payment could not be captured at %1$s:','woo_vipps'), $this->get_payment_method_name()) . ' ' . $e->getMessage());
        }
        if (!$ok) return false;
        $order->save();
        return true;
    }

    private function manual_refund_restriction() {
        return __('Manual refunds are unavailable until capture is finished. Use the gateway refund button instead.', 'woo-vipps');
    }

    /**
     * Hide the manual button and explain why in Woo's refund panel. Woo renders
     * this hook again when it replaces the order items via AJAX. Use only local
     * balances here and let the submission check recover older orders. CDX 2026-12-16
     */
    public function show_manual_refund_restriction($order) {
        if (!Vipps::is_vipps_order($order) || !$this->can_refund_order($order)) return;
        try {
            $accounting = $this->operations()->get_accounting($order);
            if ($this->operations()->can_refund_manually($order, $accounting)) return;
        } catch (VippsAccountingException $e) {
            return;
        }

        // Woo provides no action inside .refund-actions. Quote the translated
        // text as a CSS string and keep it inside the refund panel. CDX 2026-12-16
        $message = wp_json_encode($this->manual_refund_restriction(), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
        echo '<style>
            #woocommerce-order-items .refund-actions button.do-manual-refund { display: none !important; }
            #woocommerce-order-items .refund-actions::before { content: ' . $message . '; display: block; margin-bottom: 1em; }
        </style>';
    }

    // Reject manual refunds before Woo saves them if capture is unfinished.
    // A manual refund would leave us unable to tell how much to collect later.
    // Gateway refunds can reduce future capture in process_refund(). CDX 2026-12-16
    public function woocommerce_create_refund ($refund, $args) {
        $order_id = intval($args['order_id'] ?? 0);
        $order = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) return;
        if (! Vipps::is_vipps_order($order)) return;
        // This is for manual refunds only IOK 2026-02-24
        if (!($args['refund_payment'] ?? false)) {
            // Woo's wc_order_fully_refunded() would otherwise replace the failed gateway
            // refund with an amount-only manual refund before the merchant can retry. CDX 2026-12-16
            if (isset($this->failed_status_refunds[$order_id]) && empty($args['line_items'])) {
                throw new Exception(sprintf(__('Could not refund %1$s payment','woo-vipps'), $this->get_payment_method_name()));
            }
            // Historical Checkout bank transfers were captured immediately and
            // have no ePayment lookup. Keep the original capture check. CDX 2026-12-16
            if ($order->get_meta('_vipps_api') === 'banktransfer') {
                if ((int) $order->get_meta('_vipps_captured') > 0) return;
                throw new Exception(__('Could not verify the payment for a manual refund.', 'woo-vipps'));
            }

            try {
                $accounting = $this->operations()->refresh_accounting($order, $this);
                // This would be *per order line* in the fulfilment branch. IOK 2026-02-24 FIXME
                $allowed = $this->operations()->can_refund_manually($order, $accounting);
            } catch (Exception $e) {
                $this->log(__("Error getting payment details before doing refund: ", 'woo-vipps') . $e->getMessage(), 'warning');
                throw new Exception(__('Could not verify the payment for a manual refund.', 'woo-vipps'));
            }
            if (!$allowed) {
                throw new Exception($this->manual_refund_restriction());
            }
        }
    }

    /**
     * Add manual refunds to the order log. This helps explain why Woo's refund
     * total can exceed the amount returned through Vipps.
     * Wait until Woo has saved a new refund so rejected requests and edits do
     * not appear as additional manual refunds in the order history. CDX 2026-12-16
     */
    public function note_manual_refund($refund_id, $args) {
        if (!empty($args['refund_payment']) || !empty($args['refund_id'])) return;

        $order = wc_get_order($args['order_id']);
        if (!$order || !Vipps::is_vipps_order($order)) return;

        $order->add_order_note(sprintf(
            /* translators: 1: refund amount, 2: order currency. */
            __('%1$s %2$s refunded manually', 'woo-vipps'),
            number_format_i18n($args['amount'], wc_get_price_decimals()), $order->get_currency()
        ));
    }

    // This is the Woocommerce refund api called by the "Refund" actions. IOK 2018-05-11
    /**
     * Honour the refund Woo has just recorded. Before capture, reduce what we
     * will collect. After capture, return the requested amount through Vipps.
     * Woo supplies the amount in major units and removes its provisional record
     * if we report an error. See payment/operations/refunds.md. CDX 2026-12-16
     */
    public function process_refund($orderid,$amount=null,$reason='') {
        $order = wc_get_order($orderid);

        $currency = $order->get_currency();
        if ($order->get_meta('_vipps_api') === 'banktransfer') {
            return new WP_Error('Vipps', sprintf(__("Cannot refund bank transfer order %1\$d", 'woo-vipps'), $orderid));
        }

        // IOK 2019-10-03 it is now possible to do capture via other tools than Woo, so we must now first check to see if
        // the order is capturable by getting full payment details.
        // The merchant may also have refunded in the portal. A failed lookup must
        // stop us from acting on the old balances. CDX 2026-12-16
        try {
            $accounting = $this->operations()->refresh_accounting($order, $this);
        } catch (Exception $e) {
            $this->log(__("Error getting payment details before doing refund: ", 'woo-vipps') . $e->getMessage(), 'warning');
            return new WP_Error('Vipps', sprintf(__('Could not refund %1$s payment','woo-vipps'), Vipps::CompanyName()));
        }

        if (!$accounting->has_capture() && $order->get_meta('_vipps_api') !== 'epayment') {
            return new WP_Error('Vipps', sprintf(__("Cannot refund through %1\$s - the payment has not been captured yet.", 'woo-vipps'), $this->get_payment_method_name()));
        }

        // Direct callers can omit the amount. Historically this withheld nothing
        // before capture and requested the order total after capture. CDX 2026-12-16
        $amount = $amount ?? ($accounting->has_capture() ? $order->get_total() : 0);
        try {
            $amounts = $this->operations()->get_refund_amounts($order, $accounting, $amount);
        } catch (VippsAccountingException $e) {
            $this->log($e->getMessage(), 'warning');
            return new WP_Error('Vipps', sprintf(__("Cannot refund through %1\$s - the refund amount is too large.", 'woo-vipps'), $this->get_payment_method_name()));
        }

        if ($amounts['noncapturable'] > 0) {
            $msg = sprintf(__('The money for order %1$d has not been captured, only reserved. %2$s %3$s of the reserved funds will be released when the order is set to complete.', 'woo-vipps'), $orderid, $amount, $currency);
            $this->log($msg, 'info');
            $uncapturable = $amounts['noncapturable'] + intval($order->get_meta('_vipps_noncapturable'));
            $order->update_meta_data('_vipps_noncapturable', $uncapturable);
            $order->add_order_note($msg);
            $order->save();
            return true;
        }

        // Specialcase zero, because refund_payment() treats this as the entire order total. IOK 2021-09-14, clarified CDX 2026-12-22
        if ($amounts['refund'] === 0) {
            $order->add_order_note($amount . ' ' . $currency . ' ' . sprintf(__(" refunded through %1\$s:",'woo-vipps'), Vipps::CompanyName()) . ' ' . $reason);
            return true;
        }

        try {
            $ok = $this->refund_payment($order, $amounts['refund'], true);
        } catch (TemporaryVippsApiException $e) {
            $this->log(sprintf(__('Could not refund %1$s payment for order id:', 'woo-vipps'), $this->get_payment_method_name()) . ' ' . $orderid . "\n" .$e->getMessage(),'error');
            return new WP_Error('Vipps',sprintf(__('%1$s is temporarily unavailable.','woo-vipps'), Vipps::CompanyName()) . ' ' . $e->getMessage());
        } catch (Exception $e) {
            $msg = sprintf(__('Could not refund %1$s payment','woo-vipps'), Vipps::CompanyName()) . ' ' . $e->getMessage();
            $order->add_order_note($msg);
            $this->log($msg,'error');
            return new WP_Error('Vipps',$msg);
        }

        if ($ok) {
            $order->add_order_note($amount . ' ' . $currency . ' ' . sprintf(__(" refunded through %1\$s:",'woo-vipps'), Vipps::CompanyName()) . ' ' . $reason);
        } 
        return $ok;
    }

    // Detect default payment method based on country code NT-2024-10-15
    public function detect_default_payment_method_from_country($country_code) {
        return VippsBranding::default_payment_method($country_code, Vipps::$brand_merged);
    }

    // Returns true iff this is a store where Vipps will allow external payment methods.
    // Currently this is only Finland, and only Klarna is supported. We need to call this like so because
    // most of woocommerce will not be initialized when we need this info. IOK 2024-05-28
    public function allow_external_payments_in_checkout() {
        $store_location=  wc_get_base_location();
        $store_country = $store_location['country'] ?? '';
        $finland = (get_woocommerce_currency() == "EUR" && $store_country == "FI");
        $norway = (get_woocommerce_currency() == "NOK" && $store_country == "NO");
        $sweden = (get_woocommerce_currency() == "SEK" && $store_country == "SE");
        return apply_filters('woo_vipps_allow_external_payment_methods', ($finland || $norway || $sweden));
    }

    public function init_form_fields() { 
        global $Vipps;

        // Used for defaults in the admin interface; however this functions is called a loot more often than that.
        $page_templates = $this->get_theme_page_templates();

        $orderprefix = $Vipps->generate_order_prefix();

        // Default handling based on other parameters and earlier values.
        $expresscreateuserdefault = "no";
        $vippscreateuserdefault = "no";

        // Express checkout uses verified email addresses,so we'll create users if the Login plugin is installed and WooCommerce is set to allow user registration.
        if (class_exists('VippsWooLogin')) {
           $woodefault = 'yes' === get_option('woocommerce_enable_signup_and_login_from_checkout');
           if ($woodefault) {
               $expresscreateuserdefault = "yes";
         //      $vippscreateuserdefault = "yes"; // However, for Checkout the email address is freetext so we'll treat the default a bit different.
           }
        }

        // This is used for new options,to set reasonable defaults based on older settings. We can't use WC_Settings->get_option for this unfortunately.
        $current = get_option('woocommerce_vipps_settings');
        // New defaults based on old defaults
        $default_static_shipping_for_checkout = 'no';
        $default_ask_address_for_express = 'no';
        $default_status_on_fail = 'failed';
        $default_express_show_in_checkout = 'yes';
        $default_express_singleproduct_enabled = 'yes';
        if ($current) {
            $default_static_shipping_for_checkout = (isset($current['enablestaticshipping'])) ? $current['enablestaticshipping'] : 'no';
            $default_ask_address_for_express = (isset($current['useExplicitCheckoutFlow']) && $current['useExplicitCheckoutFlow'] == "yes") ? "yes" : "no";
            // The old default used the same value as for Express Checkout. IOK 2023-07-27
            $vippscreateuserdefault = isset($current['expresscreateuser']) ? $current['expresscreateuser'] : $vippscreateuserdefault;

            // For existing installs: set failed payments order status to cancelled to keep same default behaviour.
            // New installs will be set to failed instead of cancelled. LP 2026-03-26
            $default_status_on_fail = 'cancelled';

            // New setting 'express_show_in_checkout', previously 'cartexpress' affected both cart and checkout.
            // Therefore, set new one equal to 'cartexpress' IF it isn't set yet, so that the functionality stays the same for users. LP 2026-07-02
            if (!isset($current['express_show_in_checkout']) && isset($current['cartexpress'])) {
                $default_express_show_in_checkout = $current['cartexpress'];
            }
        }

        // Get the already-set country code. For existing sites, this will guess the country based on the currency; for new sites, use 
        // the woo base country. IOK 2024-10-17 (previously used the currency here too).
        $countries = new WC_Countries(); // Can't use WC()->countries here - too early IOK 2024-10-17
        $country_code = $current['country'] ?? $countries->get_base_country();

        // Same issue as above: We need the default payment method name before it is set to be able to provide defaults IOK 2023-12-01
        // IOK FIXME after brand merge, no longer relevant.
        $payment_method_name = $current['payment_method_name'] ?? $this->detect_default_payment_method_from_country($country_code);

        $checkoutfields = array(
                'checkout_options' => array(
                    'title' => "Checkout", // Vipps::CheckoutName(), // Don't translate this, but save some space IOK 2024-12-06
                    'type'  => 'title',
                    'class' => 'tab',
                    'description' => sprintf(__("%1\$s is a service from %2\$s which replaces the usual WooCommerce checkout page with a custom, simplified checkout screen providing payment with %2\$s, card, and some external payment methods.<br>Additionally, your customers will get the option of providing their address information using their %2\$s app directly.", 'woo-vipps'), Vipps::CheckoutName(), Vipps::CompanyName()),
                    ),


                'vipps_checkout_enabled' => array(
                    'title'       => sprintf(__('Enable %s', 'woo-vipps'), Vipps::CheckoutName()),
                    'label' => '',
                    'type'        => 'checkbox',
                    'description' => sprintf(__('This will <strong>replace</strong> the standard Woo checkout screen with %1$s, providing easy with %2$s, card, and external payment methods - no need to manually type in addresses!', 'woo-vipps'), Vipps::CheckoutName(), Vipps::CompanyName()),
                    'default'     => 'no',
                    ),

                'checkoutcreateuser' => array (
                        'title'       => __('Create new customers for guest checkouts', 'woo-vipps'),
                        'label'       => __('Create new customers for guest checkouts', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Create and log in new customers during %s.', 'woo-vipps'), 'Checkout'),
                        'default'     => $vippscreateuserdefault,
                        ),

                'enablestaticshipping_checkout' => array(
                        'title'       => __('Static shipping', 'woo-vipps'),
                        'label'       => __('Static shipping', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Speed up %s by precalculating shipping options in advance. Should only be used if your shipping options do not depend on the customer\'s address.', 'woo-vipps'), 'Checkout'),
                        'default'     => $default_static_shipping_for_checkout
                        ),

                'requireUserInfo_checkout' => array(
                        'title'       => __('Ask customer to share information', 'woo-vipps'),
                        'label'       => __('Ask customer to share information', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Ask for the customer\'s consent to share information with the store. This will allow better integration between %s but will add another step to first-time buyers.', 'woo-vipps'), Vipps::LoginName()),
                        'default'     => 'no'
                        ),

                'noAddressFields' => array(
                        'title'       => __('Don\'t require address fields', 'woo-vipps'),
                        'label'       => __('Don\'t require address fields', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Hides the address fields in %1$s, which speeds up the %2$s process if your products <b>don\'t</b> require shipping (e.g virtual products)<br>NB: If you have plugins that require shipping information, then this is not going to work very well.','woo-vipps'), Vipps::CheckoutName(), 'Checkout'),
                        'default'     => 'no'
                        ),
                'noContactFields' => array(
                        'title'       => __('Don\'t require contact fields', 'woo-vipps'),
                        'label'       => __('Don\'t require contact fields', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Only works with \'%3$s\' (see the above option).<br><br>Hides the contact fields in %1$s, which speeds up the %2$s process if you <b>don\'t</b> care about customer/contact information. These will instead be filled with a placeholder.<br>NB: If you have plugins that require contact information, then this is not going to work very well.','woo-vipps'), Vipps::CheckoutName(), 'Checkout', __('Don\'t require address fields', 'woo-vipps')),
                        'default'     => 'no'
                        ),
        );

        $vipps_checkout_shipping_fields = array(

                'checkout_shipping' => array(
                    'title' => __('Shipping Methods', 'woo-vipps'),
                    'type'  => 'title',
                    'description' => sprintf(__('Provide external shipping methods in %s.', 'woo-vipps'), 'Checkout'),
                    ),

                'vcs_posten' => array(
                        'title'       => __('Posten Norge', 'woo-vipps'),
                        'class'       => 'vcs_posten vcs_main',
                        'custom_attributes' => array('data-vcs-show'=>'.vcs_depend.vcs_posten'),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => '',
                        'default'     => 'yes'
                    ),

                'vcs_posti' => array(
                        'title'       => __('Posti', 'woo-vipps'),
                        'class'       => 'vcs_posti vcs_main',
                        'custom_attributes' => array('data-vcs-show'=>'.vcs_depend.vcs_posti'),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => '',
                        'default'     => 'yes'
                    ),

                'vcs_postnord' => array(
                        'title'       => __('PostNord', 'woo-vipps'),
                        'class'       => 'vcs_postnord vcs_main',
                        'custom_attributes' => array('data-vcs-show'=>'.vcs_depend.vcs_postnord'),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => '',
                        'default'     => 'yes'
                    ),

                'vcs_porterbuddy' => array(
                        'title'       => __('Porterbuddy', 'woo-vipps'),
                        'class'       => 'vcs_porterbuddy vcs_main',
                        'custom_attributes' => array('data-vcs-show'=>'.vcs_depend.vcs_porterbuddy'),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => '',
                        'default'     => 'no'
                    ),

                'vcs_porterbuddy_publicToken' => array(
                        'title' => __('Porterbuddy public token', 'woo-vipps'),
                        'class' => 'vippspw vcs_porterbuddy vcs_depend',
                        'type'        => 'password',
                        'description' => __('The public key provided to you by Porterbuddy','woo-vipps'),
                        'default'     => '',
                        ),
                'vcs_porterbuddy_apiKey' => array(
                        'title' => __('Porterbuddy API key', 'woo-vipps'),
                        'class' => 'vippspw vcs_porterbuddy vcs_depend',
                        'type'        => 'password',
                        'description' => __('The API key provided to you by Porterbuddy','woo-vipps'),
                        'default'     => '',
                        ),
                'vcs_porterbuddy_phoneNumber' => array(
                        'title' => __('Porterbuddy Phone Number', 'woo-vipps'),
                        'class' => 'vcs_porterbuddy vcs_depend',
                        'type'        => 'text',
                        'description' => __('Your phone number where Porterbuddy may send you important messages. Format must be MSISDN (including country code). Example: "4791234567"','woo-vipps'),
                        'default'     => '',
                        ),

                // Vipps checkout *shipping options* - extra shipping options that only work with Checkout
                'vcs_helthjem' => array(
                        'title'       => __('Helthjem', 'woo-vipps'),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'class' => 'vcs_helthjem vcs_main',
                        'custom_attributes' => array('data-vcs-show'=>'.vcs_depend.vcs_helthjem'),
                        'description' => '',
                        'default'     => 'no'
                    ),

                'vcs_helthjem_shopId' => array(
                        'title' => __('Helthjem Shop Id', 'woo-vipps'),
                        'class' => 'vcs_helthjem vcs_depend',
                        'type'        => 'number',
                        'custom_attributes' => array('pattern'=>'[0-9]'),
                        'description' => __('The ShopId provided to you by Helthjem','woo-vipps'),
                        'default'     => '',
                        ),

                'vcs_helthjem_username' => array(
                        'title' => __('Helthjem Username', 'woo-vipps'),
                        'class' => 'vcs_helthjem vcs_depend',
                        'type'        => 'text',
                        'description' => __('The Username provided to you by Helthjem','woo-vipps'),
                        'default'     => '',
                        ),
                'vcs_helthjem_password' => array(
                        'title' => __('Helthjem Password', 'woo-vipps'),
                        'class' => 'vippspw vcs_helthjem vcs_depend',
                        'type'        => 'password',
                        'description' => __('Password provided to you by Helthjem','woo-vipps'),
                        'default'     => '',
                        ),

                );

       /* Support for *certain* external payment methods in Checkout. IOK 2024-05-27  */
       $externals = [];
       $external_payment_fields = [];
       $allow_external_payments = $this->allow_external_payments_in_checkout();
       if ($allow_external_payments) {
           if (in_array('KCO_Gateway', Vipps::$installed_gateways) || in_array('WC_Gateway_Klarna_Payments', Vipps::$installed_gateways)) {
               $externals['checkout_external_payments_klarna'] = array(
                       'title' => __('Klarna', 'woo-vipps'),
                       'label'       => __('Klarna', 'woo-vipps'),
                       'type'        => 'checkbox',
                       'class' => 'external_payments klarna',
                       'description' => '',
                       'default'     => 'no',
                       );
           }
           if (!empty($externals)) {
               $external_payment_fields = [
                   'checkout_external_payment_title' => array(
                           'title' => sprintf(__('External Payment Methods', 'woo-vipps'), Vipps::CheckoutName()),
                           'type'  => 'title',
                           'description' => sprintf(__('Allow external payment methods in %s. Selecting one of these returns payment control to WooCommerce.', 'woo-vipps'), 'Checkout')
                   ),
               ];
               foreach($externals as $k => $def)   $external_payment_fields[$k] = $def;
           }
       }

       $vipps_checkout_widgets_fields = [
           'checkout_widgets' => [
               'title' => __('Widgets', 'woo-vipps'),
               'type'  => 'title',
               'description' => sprintf(__('Widgets are elements shown above the %1$s frame with extra functionality.', 'woo-vipps'), 'Checkout'),
           ],
           'checkout_widget_ordernotes' => [
               'title'       => __('Order notes', 'woo-vipps'),
               'label'       => '',
               'type'        => 'checkbox',
               'description' => __('Allows the customer to add a customer note with their order.', 'woo-vipps'),
               'default'     => 'yes'
           ],
       ];
/* This seems to have broken some sites with OOM during plugin activation. 2025-05-27 */
//       if (wc_coupons_enabled()) {
           $vipps_checkout_widgets_fields['checkout_widget_coupon'] = [
               'title'       => __('Coupon code', 'woo-vipps'),
               'label'       => '',
               'type'        => 'checkbox',
               'description' => __('Allows the customer to activate coupon codes.', 'woo-vipps'),
               'default'     => 'yes'
           ];
//       }

        $mainfields = array(
            'main_options'             => array(
                'title' => __('Main options', 'woo-vipps'),
                'type'  => 'title',
                'class' => 'tab',
            ),
            'enabled' => array(
                'title'       => sprintf(__('Enable %1$s', 'woo-vipps'), Vipps::CompanyName()),
                'label' => '',
                'description' => '',
                'type'        => 'checkbox',
                'default'     => 'no',
            ),
            'skip_wizard' => array(
                'title'       => __('Skip wizard and set up manually', 'woo-vipps'),
                'label' => '',
                'description' => '',
                'type'        => 'checkbox',
                'default'     => 'no',
            ),
            'country' => array(
                'title' => __('Country', 'woo-vipps'),
                'label' => '',
                'type' => 'select',
                'options' => Vipps::country_options(),
                'description' => __('The country of your merchant serial number. This will determine the appropriate payment method below.', 'woo-vipps'),
                'default' => $country_code,
            ),

            'payment_method_name' => array(
                'title'       => __('Payment method', 'woo-vipps'),
                'label'       => __('Choose which payment method should be displayed to customers at checkout', 'woo-vipps'),
                'type'        => 'select',
                'options' => array(
                    'Vipps' => __('Vipps','woo-vipps'),
                    'MobilePay' => __('MobilePay', 'woo-vipps'),
                ), 
                'description' => __('Choose which payment method should be displayed to customers at checkout', 'woo-vipps'),
                'default'     => $payment_method_name,
            ),

            'orderprefix' => array(
                'title' => __('Order ID prefix', 'woo-vipps'),
                'label'       => __('Order ID prefix', 'woo-vipps'),
                'type'        => 'string',
                'description' => __('An alphanumeric textstring to use as a prefix on orders from your shop, to avoid duplicate order-ids','woo-vipps'),
                'default'     => $orderprefix
            ),

            'result_status' => array(
                'title'       => __('Order status on payment reservation', 'woo-vipps'),
                'label'       => __('Choose default order status for reserved (not captured) orders', 'woo-vipps'),
                'type'        => 'select',
                'options' => array(
                    /* translators: woocommerce order status name */
                    'processing' => __('Processing', 'woo-vipps'),
                    /* translators: woocommerce order status name */
                    'on-hold' => __('On hold','woo-vipps'),
                ), 
                /* translators: placeholders are options for this setting */
                'description' => __('The order status when the customer\'s payment is reserved (these are <b>not yet captured</b>).', 'woo-vipps'),
                'default'     => 'processing',
            ),

            'status_on_fail' => array(
                'title'       => sprintf(__('Order status on failed payment (for restartable orders)', 'woo-vipps'), Vipps::CompanyName()),
                'label'       => __('Choose default order status for failed payments', 'woo-vipps'),
                'type'        => 'select',
                'options' => array(
                    /* translators: woocommerce order status name */
                    'failed' => __('Failed', 'woo-vipps'),
                    /* translators: woocommerce order status name */
                    'cancelled' => __('Cancelled','woo-vipps'),
                ), 
                /* translators: the first placeholder is company name, the rest are woocommerce order statuses */
                'description' => sprintf(__('The order status when payment fails, this will only affect orders that truly can be restarted at %1$s.', 'woo-vipps'), Vipps::CompanyName()),
                'default'     => $default_status_on_fail,
            ),

            'description' => array(
                'title' => __('Checkout description', 'woo-vipps'),
                'type' => 'textarea',
                'description' => __('The payment method description the customer sees during checkout', 'woo-vipps'),
                'default' => __("Pay safely and easily. No fees, no matter the amount.", 'woo-vipps'),
            ),

            'vippsdefault' => array(
                'title'       => __('Default payment method', 'woo-vipps'),
                'label'       => '',
                'type'        => 'checkbox',
                'description' => sprintf(__('Use %1$s as the default payment method on the checkout page', 'woo-vipps'), $payment_method_name),
                'default'     => 'yes',
            ),

            'checkout_phone_transformation' => array(
                'title'       => sprintf(__('Phone number transformation for %1$s and %2$s', 'woo-vipps'), 'Checkout', Vipps::ExpressCheckoutName()),
                'label'       => sprintf(__('Choose a transformation to apply to phone numbers for %1$s and %2$s', 'woo-vipps'), 'Checkout', Vipps::ExpressCheckoutName()),
                'type'        => 'select',
                'options' => array(
                    'none' => __('None', 'woo-vipps'),
                    'ensure_plus' => __('Prepend \'+\'','woo-vipps'),
                    'strip_country_code' => __('Strip country code','woo-vipps'),
                ), 
                'description' => sprintf(__('Phone numbers from %1$s or %2$s are in the format 47xxxxxx without plus-sign in front. If you prefer, or if it is neccessary for your integrations, you can transform these numbers either by adding the plus sign or by stripping the country-code (45, 46, 47, 358).<br>NB: stripping country codes is at the moment only supported for Norwegian, Danish, Finnish and Swedish numbers.<br>Remember to explicitly test your use case before committing to any transformation on your live store.', 'woo-vipps'), 'Checkout', Vipps::ExpressCheckoutName()),
                'default'     => 'none',
            ),
        );

        $keysfields = [
            'keys_options'             => array(
                    'title' => __('API keys', 'woo-vipps'),
                    'type'  => 'title',
                    'class' => 'tab',
                    ),

            'merchantSerialNumber' => array(
                    'title' => __('Merchant Serial Number', 'woo-vipps'),
                    'label'       => __('Merchant Serial Number', 'woo-vipps'),
                    'type'        => 'number',
                    'description' => __('Your "Merchant Serial Number" from the Developer tab on https://portal.vippsmobilepay.com','woo-vipps'),
                    'default'     => '',
                    ),
            'clientId' => array(
                    'title' => __('Client Id', 'woo-vipps'),
                    'class' => 'vippspw',
                    'label'       => __('Client Id', 'woo-vipps'),
                    'type'        => 'password',
                    'description' => __('Find your account under the "Developer" tab on https://portal.vippsmobilepay.com/ and choose "Show keys". Copy the value of "client_id"','woo-vipps'),
                    'default'     => '',
                    ),
            'secret' => array(
                    'title' => __('Client Secret', 'woo-vipps'),
                    'label'       => __('Client Secret', 'woo-vipps'),
                    'class' => 'vippspw',
                    'type'        => 'password',
                    'description' => __('Find your account under the "Developer" tab on https://portal.vippsmobilepay.com/ and choose "show keys". Copy the value of "client_secret"','woo-vipps'),
                    'default'     => '',
                    ),
            'Ocp_Apim_Key_eCommerce' => array(
                    'title' => __('Subscription Key', 'woo-vipps'),
                    'label'       => __('Subscription Key', 'woo-vipps'),
                    'class' => 'vippspw',
                    'type'        => 'password',
                    'description' => __('Find your account under the "Developer" tab on https://portal.vippsmobilepay.com/ and choose "show keys". Copy the value of "Ocp-Apim-Subscription-Key"','woo-vipps'),
                    'default'     => '',
                    ),

            'merchantSerialNumber_test' => array(
                    'title' => __('Test merchant Serial Number', 'woo-vipps'),
                    'label'       => __('Merchant Serial Number', 'woo-vipps'),
                    'type'        => 'number',
                    'description' => __('Your "Merchant Serial Number" from the Developer tab on https://portal.vippsmobilepay.com','woo-vipps'),
                    'default'     => '',
                    ),
            'clientId_test' => array(
                    'title' => __('Test client Id', 'woo-vipps'),
                    'class' => 'vippspw',
                    'label'       => __('Client Id', 'woo-vipps'),
                    'type'        => 'password',
                    'description' => __('Find your account under the "Developer" tab on https://portal.vippsmobilepay.com/ and choose "Show keys". Copy the value of "client_id"','woo-vipps'),
                    'default'     => '',
                    ),
            'secret_test' => array(
                    'title' => __('Test client Secret', 'woo-vipps'),
                    'label'       => __('Client Secret', 'woo-vipps'),
                    'class' => 'vippspw',
                    'type'        => 'password',
                    'description' => __('Find your account under the "Developer" tab on https://portal.vippsmobilepay.com/ and choose "show keys". Copy the value of "client_secret"','woo-vipps'),
                    'default'     => '',
                    ),
            'Ocp_Apim_Key_eCommerce_test' => array(
                    'title' => __('Test subscription Key', 'woo-vipps'),
                    'label'       => __('Subscription Key', 'woo-vipps'),
                    'class' => 'vippspw',
                    'type'        => 'password',
                    'description' => __('Find your account under the "Developer" tab on https://portal.vippsmobilepay.com/ and choose "show keys". Copy the value of "Ocp-Apim-Subscription-Key"','woo-vipps'),
                    'default'     => '',
                    ),

        ];

         $expressfields = array(
                'express_options' => array(
                        'title' => Vipps::ExpressCheckoutName(),
                        'type'  => 'title',
                        'class' => 'tab',
                        'description' => sprintf(__("%s is your shortcut to faster and seamless payments. Designed for businesses and customers, it eliminates the hassle of traditional checkout processes, enabling frictionless transactions in seconds.", 'woo-vipps'), Vipps::ExpressCheckoutName())
                        ),

                // New master toggle for express. See the specific overrides 'cartexpress', 'express_show_in_checkout', 'singleproductexpress' below. LP 2026-09-28
                'express_enabled' => [
                        'title'       => sprintf(__('Enable %s', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => '',
                        'default'     => 'yes',
                ],

                'cartexpress' => array(
                        'title'       => sprintf(__('Cart', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => '',
                        'default'     => 'yes',
                        ),

                'express_show_in_checkout' => array(
                        'title'       => sprintf(__('Checkout', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => '',
                        'default'     => $default_express_show_in_checkout,
                        ),

                'singleproductexpressarchives' => array(
                        'title'       => sprintf(__('Catalog pages', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Only shown for %s supported products', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'default'     => 'yes',
                        ),

                // New: Whether to show express on single product pages. LP 2026-09-28
                'express_singleproduct_enabled' => [
                        'title'       => sprintf(__('Product pages', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'label'       => '',
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Only shown for %s supported products', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'default'     => $default_express_singleproduct_enabled,
                ],
                // Changed option: Which products to support for Express (as long as they are purchasable by Express too). LP 2026-09-28
                'singleproductexpress' => array(
                        'title'       => __('Supported products', 'woo-vipps'),
                        'label'       => '',
                        'type'        => 'select',
                        'options' => array(
                            'some' => __('Selected products', 'woo-vipps'),
                            'all' => __('All products','woo-vipps')
                            ), 
                        /* translators: %s is an option for this setting */
                        'description' => sprintf(__('If you choose %s, enable it individually in product edit.', 'woo-vipps'), __('Selected products', 'woo-vipps')),
                        'default'     => 'all',
                        ),

                // Was previously a checkbox, now that we also support terms in app its a dropdown. LP 2026-10-30
                'expresscheckout_termscheckbox' => array(
                        'title'       => __('Require terms and conditions confirmation', 'woo-vipps'),
                        'label'       => '',
                        'description' => __('Ask the user to confirm that they have read and accepted the stores terms and conditons before proceeding', 'woo-vipps'),
                        'type'        => 'select',
                        'options' => array(
                            'no' => __('No','woo-vipps'),
                            'yes' => __('In the store', 'woo-vipps'),
                            'app' => __('In the app','woo-vipps'),
                            ), 
                        'default'     => 'no',
                ),

                'expresscheckout_always_address' => array(
                        'title'       => __('Always ask for address', 'woo-vipps'),
                        'label'       => __('Always ask for address', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => __('Always ask customers for their address even when the order only contains products that don\'t require shipping (e.g "virtual" products)', 'woo-vipps'),
                        'default'     => $default_ask_address_for_express,
                ),
                'enablestaticshipping' => array(
                        'title'       => __('Static shipping', 'woo-vipps'),
                        'label'       => __('Static shipping', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Speed up %s by precalculating shipping options in advance. Should only be used if your shipping options do not depend on the customer\'s address.', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'default'     => 'no',
                        ),

                'expresscreateuser' => array (
                        'title'       => __('Create new customers for guest checkouts', 'woo-vipps'),
                        'label'       => __('Create new customers for guest checkouts', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Create and log in new customers during %1$s checkout.', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'default'     => $expresscreateuserdefault,
                        ),
                'singleproductbuynowcompatmode' => array(
                        'title'       => __('Compatibility mode', 'woo-vipps'),
                        'label'       => __('Compatibility mode', 'woo-vipps'),
                        'type'        => 'checkbox',
                        /* translators: this is a description for the %s setting */
                        'description' => sprintf(__('Use an alternative %s flow for better compatibility with complex product types and plugins.', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'default'     => 'no',
                        ),
                'deletefailedexpressorders' => array(
                        'title'       => __('Delete failed orders', 'woo-vipps'),
                        'label'       => __('Delete failed orders', 'woo-vipps'),
                        'type'        => 'checkbox',
                        'description' => sprintf(__('Automatically delete cancelled %s orders that contain no customer or order information. Make sure to test if other plugins needs these orders intact.', 'woo-vipps'), Vipps::ExpressCheckoutName(), strtolower($mainfields['main_options']['title'])),
                        'default'     => 'no',
                        )
        );
        // New shipping in express checkout is available, but merchant has overridden the old shipping callback. Ask what to do! IOK 2020-02-12
       if (has_action('woo_vipps_shipping_methods')) {
            $shippingoptions = array(
                    'newshippingcallback' => array(
                        'title'       => sprintf(__('Use old-style shipping callback for %s', 'woo-vipps'), Vipps::ExpressCheckoutName()),
                        'label'       => __('Use your current shipping filters', 'woo-vipps'),
                        'type'        => 'select',
                        'options' => array(
                            'none' => __('Select one','woo-vipps'),
                            'old' => __('Keep using old shipping callback with my custom filter', 'woo-vipps'),
                            'new' => __('Use new shipping callback','woo-vipps')
                            ),
                        'description' => sprintf(__('Since version 1.4 this plugin uses a new method of providing shipping methods to %1$s when using %2$s. The new method supports metadata in the shipping options, which is neccessary for integration with Bring, Postnord etc. However, the new method is not compatible with the old <code>\'woo_vipps_shipping_methods\'</code> filter, which your site has overridden in a theme or plugin. If you want to, you can continue using this filter and the old method. If you want to disable your filters and use the new method, you can choose this here. ', 'woo-vipps'), Vipps::CompanyName(), Vipps::ExpressCheckoutName()),
                        'default'     => 'none',
                        )
                    );
              $expressfields = array_merge(array_slice($expressfields ,0,1), $shippingoptions, array_slice($expressfields,1));
       }

       $advancedfields = array(
               'advanced_options' => array(
                   'title' => __('Advanced', 'woo-vipps'),
                   'type'  => 'title',
                    'class' => 'tab',
                   'description' => __("If you have issues with your theme, you might find a setting here that will help. Normally you do not need to change these.", 'woo-vipps')
                   ),

                 'vippsorderattribution' => array(
                     'title'       => sprintf(__( 'Support %s API for %s and %s', 'woo-vipps'), 'WooCommerces Order Attribution', 'Checkout', Vipps::ExpressCheckoutName()),
                     'label'       => '',
                     'type'        => 'checkbox',
                     'default'=> 'no',
                     'description' => sprintf(__('Turn this on to add support for Woos Order Attribution API for %s and %s. Some stores have reported problems when using this API together with %s, so be sure to test this if you turn it on.', 'woo-vipps'), 'Checkout', Vipps::ExpressCheckoutName(), Vipps::CompanyName()),
),

                 'vippsspecialpagetemplate' => array(
                     'title'       => sprintf(__('Legacy: Override page template used for the special %1$s page', 'woo-vipps'), Vipps::CompanyName()),
                     'label'       => sprintf(__('Use specific template for %1$s', 'woo-vipps'), Vipps::CompanyName()),
                     'type'        => 'select',
                     'options' =>  $page_templates,
                     'description' => sprintf(__('Use this template from your theme or child-theme for the special %1$s page.<br>Legacy: This is not necessary anymore - you should instead choose a template by editing the page like any other page.','woo-vipps'), Vipps::CompanyName()),
                     'default' => ''),

                 // Deprecated, not shown anymore: TODO: remove this option in future. LP 2026-09-01
                 'vippsspecialpageid' =>  array(
                     'title' => sprintf(__('Use a real page ID for the special %1$s pages - neccessary for some themes', 'woo-vipps'), Vipps::CompanyName()),
                     'label' => __('Use a real page ID', 'woo-vipps'),
                     'type'  => 'select',
                     'options' => [],
                     'description' => sprintf(__('Some very few themes do not work with the simulated pages used by this plugin, and needs a real page ID for this. Choose a blank page for this; the content will be replaced, but the template and other metadata will be present. You only need to use this if the plugin seems to break on the special %1$s pages.', 'woo-vipps'), Vipps::CompanyName()),
                     'default' => ''
                 ),

                'sendreceipts' => array(
                     'title' => __("Send receipt to app", 'woo-vipps'),
                     'label' => __("Send receipt to app", 'woo-vipps'),
                      'type'        => 'checkbox',
                      'description' => sprintf(__("Sends a receipt to the customer's %1\$s app, specifying the order items, shipping etc.", 'woo-vipps'), Vipps::CompanyName()),
                      'default' => 'yes'
                ),

                'receiptimage' => array (
                        'title'       => sprintf(__('Store image', 'woo-vipps'), Vipps::CompanyName()),
                        'label'       => sprintf(__('Store image', 'woo-vipps'), Vipps::CompanyName()),
                        'type'        => 'woo_vipps_image',
                        'description' => sprintf(__('If set, this image will be used to profile your store in the %1$s app, on certain places like link to the order confirmation.', 'woo-vipps'), Vipps::CompanyName()),
                        'default'     => 0,
                        ),

                'delete_settings_on_deactivation' => array (
                            'title'       => __('Delete plugin settings on deactivation', 'woo-vipps'),
                            'label'       => __('Delete plugin settings on deactivation', 'woo-vipps'),
                            'type'        => 'checkbox',
                            'description' => __('If set, all plugin settings will be deleted upon plugin deactivation. Warning: there is no recovery after deletion.', 'woo-vipps'),
                            'default'     => 'no',
                            ),

            'testmode' => array(
                'title' => __('Test mode', 'woo-vipps'),
                'label' => __('Test mode', 'woo-vipps'),
                'type'  => 'checkbox',
                'description' => sprintf(__('Use the %1$s test environment instead of live production environment. No real transactions will be performed.<br><br>You will need to fill out your test environment keys in the <a href="#%2$s">%2$s</a> tab and install a separate app on your phone for the, see <a href="%3$s" target="_blank">%1$s docs</a> for more info.<br>The constant VIPPS_TEST_MODE in your wp-config file will override this option. ', 'woo-vipps'), Vipps::CompanyName(), __('API keys', 'woo-vipps'), 'https://developer.vippsmobilepay.com/docs/knowledge-base/test-environment/'),
                'default'     => VIPPS_TEST_MODE ? 'yes' : 'no',
                ),
       );

       // Add all the standard fields
       foreach($mainfields as $key=>$field) {
          $this->form_fields[$key] = $field;
       }
       foreach($keysfields as $key=>$field) {
          $this->form_fields[$key] = $field;
       }
       foreach($expressfields as $key=>$field) {
          $this->form_fields[$key] = $field;
       }
       foreach($checkoutfields as $key=>$field) {
               $this->form_fields[$key] = $field;
       }


       foreach($external_payment_fields as $key=>$field) {
               $this->form_fields[$key] = $field;
       }

       foreach($vipps_checkout_widgets_fields as $key=>$field) {
               $this->form_fields[$key] = $field;
       }

       foreach($vipps_checkout_shipping_fields as $key=>$field) {
               $this->form_fields[$key] = $field;
       }
       foreach($advancedfields as $key=>$field) {
          $this->form_fields[$key] = $field;
       }
    }


    // IOK 2018-04-18 utilities for the 'admin notices' interface.
    private function adminwarn($what) {
        add_action('vipps_admin_notices',function() use ($what) {
                echo "<div class='notice notice-warning is-dismissible'><p>$what</p></div>";
                });
    }
    private function adminerr($what) {
        add_action('vipps_admin_notices',function() use ($what) {
                echo "<div class='notice notice-error is-dismissible'><p>$what</p></div>";
                });
    }
    private function adminnotify($what) {
        add_action('vipps_admin_notices',function() use ($what) {
                echo "<div class='notice notice-info is-dismissible'><p>$what</p></div>";
                });
    }

    // Only be available if current currency is NOK IOK 2018-09-19
    // Only be available if current currency is supported NT 2023-12-04
    public function is_available() {
        // This is split into two functions to avoid triggering infinite recursion in filters that override this value below. IOK 2021-10-30
        $ok = $this->standard_is_available();
        $ok = apply_filters('woo_vipps_is_available', $ok, $this);
        return $ok; 
    }

    // True if the alternative Checkout screen is both available and activated. Returns the page id of the checkout
    // page for convenience. IOK 2021-10-01
    public function vipps_checkout_available () {

        if ($this->get_option('vipps_checkout_enabled') != 'yes') return false;
        if (!$this->standard_is_available()) return false;

        $checkoutid = wc_get_page_id('vipps_checkout');
        if (!$checkoutid) return false;
      
        // Page doesn't exist anymore 
        if (! get_post_status($checkoutid)) {
             delete_option('woocommerce_vipps_checkout_page_id');
             return false;
        }

        // Restrictions on cart are similar to express checkout, but not exactly the same. IOK 2024-01-11
        if (!$this->cart_supports_checkout()) return false;

        // Filter to false if you want to use the standard checkout for whatever reason
        return apply_filters('woo_vipps_checkout_available', $checkoutid, $this);
    }

    // Get supported currencies for payment method NT 2023-12-04
    public function get_supported_currencies($payment_method) {
        if (Vipps::$brand_merged) {
            // IOK 2026-11-27  or should we use country here? The MSN governs what is accepted, but it isn't a very likely error anyway. FIXME?
            return ['NOK', 'SEK', 'DKK', 'EUR'];
        }
        switch ($payment_method) {
            case 'Vipps': return array('NOK', 'SEK');
            case 'MobilePay': return array('DKK', 'EUR');
            default: return array();
        }
    }
    
    // Check if payment method supports currency. NT 2023-12-04
    public function payment_method_supports_currency($payment_method, $currency) {
        $ok = in_array($currency, $this->get_supported_currencies($payment_method));
        return $ok;
    }

    //  Basic unfiltered version of "can I use vipps" ? IOK 2021-10-01
    protected function standard_is_available () {
        if (!$this->can_be_activated()) return false;
        if (!parent::is_available()) return false;
        if (!$this->payment_method_supports_currency($this->get_payment_method_name(), get_woocommerce_currency())) return false;
        return true;
    }

    public function express_checkout_available() {
        return VippsExpress::express_checkout_available($this);
    }

    public function process_payment ($order_id) {
        return VippsPaymentLifecycle::process_payment($this, $order_id);
    }


    // Card has its own constructor, so initialize on first use for either gateway. CDX 2026-12-16
    private function operations(): VippsOperations {
        return $this->operations ??= new VippsOperations();
    }

    // This tries to capture a Vipps payment, and resets the status to 'on-hold' if it fails.  IOK 2018-05-07
    public function maybe_capture_payment($orderid) {
        $order = wc_get_order($orderid);
        if (! Vipps::is_vipps_order($order)) return false;
        $ok = 0;

        // A merchant can reopen a completed order to edit it. Changing its total
        // or status must never collect more on a finished payment. CDX 2026-12-16
        if (VippsOperations::has_finished_capturing($order)) return true;

        # Shortcut orders that have been directly captured
        $vippsstatus = $order->get_meta('_vipps_status');
        if ($vippsstatus == 'SALE' || $order->get_meta('_vipps_api') === 'banktransfer') {
            return true;
        }

        $remaining = intval($order->get_meta('_vipps_capture_remaining'));

        // Somehow the order status in payment_complete has been set to the 'after order status' or 'complete' by a filter. If so, do not capture.
        // Capture will be done *before* payment_complete if appropriate IOK 2020-09-22
        if (did_action('woocommerce_pre_payment_complete')) {
            if (!$order->needs_processing()) return; // This is fine, we've captured.
            if ($remaining>0) {
                // Not everything has been captured, but we have reached a capturable status. Complain, do not capture. IOK 2020-09-22
                $this->log(sprintf(__("Filters are setting the payment_complete order status to '%1\$s' - will not capture", 'woo-vipps'), $order->get_status()),'debug');
                $order->add_order_note(sprintf(__('Payment complete set status to "%1$s" - will not capture payments automatically','woo-vipps'), $order->get_status()));
                return false;
            }
        }

        // IOK 2019-10-03 it is now possible to do capture via other tools than Woo, so we must now first check to see if
        // the order is capturable by getting full payment details.
        // If the lookup fails, leave the reservation untouched and use the normal failure path. CDX 2026-12-16
        try {
            $this->operations()->refresh_accounting($order, $this);
            $ok = $this->capture_payment($order);
        } catch (Exception $e) {
            $this->log(__("Error getting payment details before doing capture: ", 'woo-vipps') . $e->getMessage(), 'warning');
        }
        if (!$ok) {
            $this->operations()->block_release($order);
            $msg = sprintf(__("Could not capture %1\$s payment for this order!", 'woo-vipps'), $this->get_payment_method_name());
            $order->add_order_note($msg);
            $order->save();
            if (apply_filters('woo_vipps_on_hold_on_failed_capture', true, $order)) {
                $msg = sprintf(__("Could not capture %1\$s payment - status set to", 'woo-vipps'), $this->get_payment_method_name()) . ' ' . __('on-hold','woocommerce');
                $order->set_status('on-hold',$msg);
                $order->save();
                global $Vipps;
                $this->adminerr($msg);
                $Vipps->store_admin_notices();
                return false;
            } 
        }
    }


    // Capture (possibly partially) the order. Only full capture really supported by plugin at this point. IOK 2018-05-07
    // Except that we *do* note that money "refunded" through vipps before capture should be "uncapturable". IOK 2024-11-25
    /**
     * Collect the outstanding eligible balance and record that we have finished
     * capturing. A repeat call succeeds without collecting any more money.
     * Status changes refresh balances before calling this method. Direct callers
     * use the saved balances if consistent. CDX 2026-12-16
     */
    public function capture_payment($order) {
        $pm = $order->get_payment_method();
        if (! Vipps::is_vipps_order($pm)) { 
            $this->log(sprintf(__('Trying to capture payment on order not made by %1$s:','woo-vipps'), $this->get_payment_method_name()). ' ' . $order->get_id(), 'error');
            $this->adminerr(sprintf(__('Cannot capture payment on orders not made by %1$s','woo-vipps'), $this->get_payment_method_name()));
            return false;
        }

        // Direct calls and automatic capture bypass the Woo status handler. CDX 2026-12-16
        if (VippsOperations::has_finished_capturing($order)) return true;

        // This is an error - we should not ever get to the 'capture' branch if we are a banktransfer payment.
        // IOK 2024-01-09
        // Checkout bank transfers are captured immediately outside ePayment. CDX 2026-12-16
        if ($order->get_meta('_vipps_api') === 'banktransfer') {
            return $order->get_meta('_vipps_status') === 'SALE' || intval($order->get_meta('_vipps_captured')) > 0;
        }

        try {
            $operations = $this->operations();
            // Ensure 'SALE' direct captured orders work
            // Direct callers can encounter an older SALE without a recorded capture. CDX 2026-12-16
            if ($order->get_meta('_vipps_status') === 'SALE' && !$order->get_meta('_vipps_captured')) {
                $accounting = $operations->refresh_accounting($order, $this);
            } else {
                $accounting = $operations->get_or_refresh_accounting($order, $this);
            }
            // Partial capture can happen if the order is edited IOK 2017-12-19
            $amount = $operations->get_capture_amount($order, $accounting);
        } catch (Exception $e) {
            $msg = sprintf(__('Could not capture %1$s payment for order_id:','woo-vipps'), $this->get_payment_method_name()) . ' ' . $order->get_id();
            $this->log($msg . ' ' . $e->getMessage(), 'error');
            $this->adminerr($msg);
            $order->add_order_note($msg);
            return false;
        }

        // Nothing remains to collect. Earlier captures, refunds withheld before
        // capture, or both can account for the entire order. CDX 2026-12-17
        if ($amount === 0) {
            $operations->finish_capturing($order);
            $order->save();
            $order->add_order_note(__('Payment already captured','woo-vipps'));
            return true;
        }

        // Each time we succeed, we'll increase the 'capture' transaction id so we don't just capture the same amount again and again. IOK 2018-05-07
        // (but on failre, we don't increase it - and also, we don't really support partial capture yet.) IOK 2018-05-07
        $requestidnr = intval($order->get_meta('_vipps_capture_transid'));
        // IOK 2023-03-13 keep track of failed captures; because some stores automate capturing without paying attention to the result.
        //  some reservations are for only 7 days (or 30 days or 180 days) so some orders will be uncapturable. This will be reset by the
        //  'Show full transaction details' metabox.
        $failures = intval($order->get_meta('_vipps_capture_failures'));
        $failurelimit = 10;
        try {

            // Suspend further attempts until the merchant requests full transaction
            // details. Temporary API errors below do not count towards the limit. CDX 2026-12-17
            if ($failures >= $failurelimit) {
                throw new Exception(sprintf(__("More than %1\$d API exceptions trying to capture order - this order cannot be captured.", 'woo-vipps'), $failures));
            }

            $requestid = $requestidnr . ":" . $order->get_order_key();
            // Now the only other api is 'epayment' IOK 2026-08-18
            $this->api->epayment_capture_payment($order, $amount, $requestid);
        } catch (TemporaryVippsApiException $e) {
            $this->log(sprintf(__('Could not capture %1$s payment for order id:', 'woo-vipps'), $this->get_payment_method_name()) . ' ' . $order->get_id() . "\n" .$e->getMessage(),'error');
            $this->adminerr(sprintf(__('%1$s is temporarily unavailable.','woo-vipps'), $this->get_payment_method_name()) . "\n" . $e->getMessage());
            return false;
        } catch (Exception $e) {
            // Keep track of API failures up to a point. IOK 2024-03-13
            if ($failures < $failurelimit) { 
                $order->update_meta_data('_vipps_capture_failures', $failures + 1);
                $order->save();
            }

            $msg = sprintf(__('Could not capture %1$s payment for order_id:','woo-vipps'), $this->get_payment_method_name()) . ' ' . $order->get_id() . "\n" . $e->getMessage();
            $this->log($msg,'error');
            $this->adminerr($msg);
            return false;
        }

        $currency = $order->get_currency();

        // Previously, we got this from the transactionInfo field of the Vipps data - this is no longer provided. IOK 2025-08-12
        //  We simply have to keep track: There is no way of knowing what the correct values are here yet, as we only get these values async, after
        // the fact.
        // The ePayment capture response has no updated balances and an immediate lookup may still
        // show the old amounts. We use dead reckoning here. Add the capture amount to the captured and refundable
        // balances and subtract it from the remaining reservation. CDX 2026-12-16
        $captured = intval($order->get_meta('_vipps_captured')) + $amount;
        $order->update_meta_data('_vipps_captured', $captured);
        $order->update_meta_data('_vipps_capture_remaining', $accounting->get_remaining_reserved_amount() - $amount);
        $order->update_meta_data('_vipps_refund_remaining', $accounting->get_remaining_refundable_amount() + $amount);
        $order->update_meta_data('_vipps_capture_timestamp', time());
        $order->add_order_note(sprintf(__('%1$s Payment captured:','woo-vipps'), $this->get_payment_method_name()) . ' ' .  sprintf("%0.2f",$captured/100) . ' ' . $currency);


        // Signal other hooked actions that this one actually did something. IOK 2025-02-04
        // This method captures the entire eligible remainder. Future line captures
        // must leave capture open while other lines are still due. CDX 2026-12-16
        $operations->finish_capturing($order);
        // Advance the request ID only after success. CDX 2026-12-16
        $order->update_meta_data('_vipps_capture_transid', $requestidnr+1);
        $order->save();

        return true;
    }


    // Originally used to cancel an entirely uncaptured reservation (IOK 2018-05-07).
    // We now also release the surplus after a reduced capture. CDX 2026-12-17
    /**
     * Release the entire unused reservation. This leaves captured money alone.
     * Automatic callers first check release eligibility. Direct callers are
     * explicitly asking to release the balance. CDX 2026-12-16
     */
    public function cancel_payment($order) {
        $pm = $order->get_payment_method();
        if (! Vipps::is_vipps_order($pm)) {
            $this->log(sprintf(__('Trying to cancel payment on order not made by %1$s:','woo-vipps'), $this->get_payment_method_name()). ' ' .$order->get_id(), 'error');
            $this->adminerr(sprintf(__('Cannot cancel payment on orders not made by %1$s','woo-vipps'), $this->get_payment_method_name()));
            return false;
        }
        try {
            return $this->operations()->release_reservation($order, $this);
        } catch (TemporaryVippsApiException $e) {
            $this->log(sprintf(__('Could not cancel %1$s payment for order_id:', 'woo-vipps'), $this->get_payment_method_name()) . ' ' . $order->get_id() . "\n" .$e->getMessage(),'error');
            $this->adminerr(sprintf(__('%1$s is temporarily unavailable.','woo-vipps'), $this->get_payment_method_name()) . ' ' . $e->getMessage());
            return false;
        } catch (Exception $e) {
            $msg = sprintf(__('Could not cancel %1$s payment for order id:','woo-vipps'), $this->get_payment_method_name()) . $order->get_id() . "\n" . $e->getMessage();
            $this->log($msg,'error');
            $this->adminerr($msg);
            return false;
        }
    }

    // Refund (possibly partially) the captured order. IOK 2018-05-07
    // The caller must handle the errors.
    /**
     * Send a refund of captured money to Vipps and update the local balances.
     * Amounts are in major units unless $cents is true. A zero amount means
     * the order total in this legacy API, so process_refund() handles zero
     * without calling this method. CDX 2026-12-16
     */
    public function refund_payment($order,$amount=0,$cents=false) {
        $pm = $order->get_payment_method();
        if (! Vipps::is_vipps_order($pm)) {
            $msg = sprintf(__('Trying to refund payment on order not made by %1$s:','woo-vipps'), $this->get_payment_method_name()) . ' ' . $order->get_id();
            $this->log($msg,'error');
            throw new VippsAPIException($msg);
        }


        // If we haven't captured anything, we can't refund IOK 2017-05-07
        $captured = intval($order->get_meta('_vipps_captured'));
        if (!$captured) {
            $msg = sprintf(__('Trying to refund payment on %1$s payment not captured:','woo-vipps'), $this->get_payment_method_name()). ' ' .$order->get_id();
            $this->log($msg,'error');
            throw new VippsAPIException($msg);
        }

        // Each time we succeed, we'll increase the 'refund' transaction id so we don't just refund the same amount again and again. IOK 2018-05-07
        // (but on failre, we don't increase it.) IOK 2018-05-07
        $requestidnr = intval($order->get_meta('_vipps_refund_transid'));
        $requestid = $requestidnr . ":" . $order->get_order_key();

        $api = $order->get_meta('_vipps_api');
        if ($api == 'banktransfer') {
            $msg = sprintf(__("Cannot refund bank transfer order %1\$d", 'woo-vipps'), $order->get_id());
            $this->log($msg, 'error');
            throw new Exception($msg);
        }

        // The legacy default always refers to the Woo total in major units,
        // even when the caller normally supplies øre. Resolve it before the
        // request so the local balances use exactly what we send. CDX 2026-12-22
        if (!$amount) {
            $amount = wc_format_decimal($order->get_total(), '');
            $cents = false;
        }
        $minor_units = (int) round($cents ? $amount : $amount * 100);
        $this->api->epayment_refund_payment($order, $requestid, $minor_units);

        $currency = $order->get_currency();

        // Previously, we got updated transaction info in a transactionInfo field. this is no longer provided,
        // so we have to do dead reckoning. IOK 2025-08-12
        //  We simply have to keep track: There is no way of knowing what the correct values are here yet, as we only get these values async, after
        // the fact. 
        $refunded = intval($order->get_meta('_vipps_refunded')) + $minor_units;
        $remaining = $captured - $refunded; 

        $order->update_meta_data('_vipps_refunded', $refunded);
        $order->update_meta_data('_vipps_refund_remaining', $remaining);
        $order->update_meta_data('_vipps_refund_timestamp', time());
        $order->add_order_note(sprintf(__('%1$s Payment Refunded:','woo-vipps'), $this->get_payment_method_name()) . ' ' .  sprintf("%0.2f",$refunded/100) . ' ' . $currency );

        // Since we succeeded, the next time we'll start a new transaction.
        $order->update_meta_data('_vipps_refund_transid', $requestidnr+1);
        $order->save();
        return true;
    }

    // Generate a one-time password for certain callbacks, with some backwards compatibility for PHP 5.6
    public function generate_authtoken($length=32) {
        $token="";
        if (function_exists('random_bytes')) {
            $token = bin2hex(random_bytes($length));
        } elseif  (function_exists('openssl_random_pseudo_bytes')) {
            $token = bin2hex(openssl_random_pseudo_bytes($length));
        } elseif (function_exists('mcrypt_create_iv')) {
            // These aren't "secure" but they are probably ok for this purpose. IOK 2018-05-18
            $indirect = 'mcrypt_create_iv'; // grep-based 7.2 compatibility checkers need to be worked around IOK 2018-10-24
            $token = bin2hex($indirect($length));
        } else {
            // Final fallback
            $token = bin2hex(md5(microtime() . ":" . mt_rand()));
        }

        return $token;
    }

    public function interpret_vipps_order_status($status) {
        return VippsPaymentLifecycle::interpret_vipps_order_status($status);
    }

    // Only hosted Vipps Checkout still uses this implicit poll. Remove it with Checkout after checking external callers. CDX 2026-12-14
    public function check_payment_status($order) {
        return VippsPaymentLifecycle::check_payment_status($this, $order);
    }

    // Called by poll_and_check_order_status and handle_callback to handle the situation where
    // the payment method has been set to something else *after* Vipps has gotten the order.
    // This happens very rarely for people who use Vipps as an external payment method in Klarna, so
    // we only do it for orders that match this. IOK 2023-02-03
    public function reset_erroneous_payment_method($order) {
        // This is only called by methods that are Vipps-specific, but still lets be careful not to touch other orders

        // New 2026-01-05: we now check all other payment methods that aren't vipps, and reset it back to vipps.
        // The issue was using Klarna Payments and pressing 'back' in the browser, then completing the payment in vipps checkout
        // the order still had the payment method klarna_payments, since we previously only checked 'kco' = klarna/kustom checkout. LP 2026-01-05
        if (! Vipps::is_vipps_order($order) && $order->get_meta("_vipps_orderid")) {
            $order->set_payment_method('vipps');
            $express = $order->get_meta('_vipps_express_checkout');
            $checkout = $order->get_meta('_vipps_checkout');
            $order->set_payment_method_title('Vipps');
            if ($express) $order->set_payment_method_title(Vipps::CompanyName() . ' ' . Vipps::ExpressCheckoutName());
            if ($checkout) $order->set_payment_method_title(Vipps::CheckoutName());
            // paypal gw resets payment gateway on order save because it has this meta, so delete it before save. LP 2026-06-23
            $order->delete_meta_data('_ppcp_paypal_order_id');
            $order->save();

            $msg = sprintf(__("Payment method reset to %1\$s - it had been set to another payment method while completing the order for %2\$d", 'woo-vipps'), $this->get_payment_method_name(), $order->get_id());
            $this->log($msg, 'debug');
            $order->add_order_note($msg);
        }
    }

    public function poll_and_check_order_status($order, $allow_retry = true) {
        return VippsPaymentLifecycle::poll_and_check_order_status($this, $order, $allow_retry);
    }


    public static function lockOrder($order, $seconds=30, $wait_for_milliseconds=0) {
        return VippsPaymentLifecycle::lockOrder($order, $seconds, $wait_for_milliseconds);
    }
    public static function isLocked ($order) {
        return VippsPaymentLifecycle::isLocked($order);
    }
    public static function unlockOrder($lock) {
        return VippsPaymentLifecycle::unlockOrder($lock);
    }

    // IOK 2020-01-20 Previously was just a debugging tool, then was used to update postmeta values. Now is used as the main source of info
    // about the order from Vipps; the previous side-effecting is now done by update_vipps_payment_details.
    // IOK 2021-11-24 Because of this, we need to handle 402 and 404 errors differently here now - these *are* results, meaning there is
    // no payment details because the order doesn't exist.
    // IOK 2022-01-19 And now, with the epayment API in use by checkout, we also need to use the poll api because the epayment API does not return user- and shipping data. We do get an order status though.
    // IOK 2025-08-12 And now, with epayment used for Express Checkout also, there *is* user- and shipping-data when using Express Checkout, so we can simplify. We still need to transform the data 
    //   so old hooks and filters can get the input they expect.
    public function get_payment_details($order) {
        $result = array();
        $checkout_session = $order->get_meta('_vipps_checkout_session');
        $express = $order->get_meta('_vipps_express_checkout');

        // IOK 2025-08-12: Three cases; either this is Checkout, in which case we need to get user/shipping-data from the checkout session,
        // or it is Express Checkout or normal payment, in which cases we just retrieve the payment from the epayment API - possibly containing user data
        if ($checkout_session) {
            try {
                $result = $this->api->checkout_get_session_info($order);

                if ($result == 'EXPIRED') {
                    $result = array('status'=>'CANCEL', 'state'=>'CANCEL'); 
                    return $result;
                }

                // For checkout, we are really handling *session states* which we map to *order states*, but sometimes 
                // these indicate a failed order.
                // 'state' can be missing for Checkout, first case is if this is because the session is invalid.
                // The sesssion states are # "SessionCreated" "PaymentInitiated" "SessionExpired" "PaymentSuccessful" "PaymentTerminated"
                if (isset($result['sessionState']) && ($result['sessionState'] == 'SessionTerminated' || $result['sessionState'] == 'SessionExpired')) {
                    $result['state'] = 'CANCEL';
                    $result['status'] = 'CANCEL';
                    $order->add_order_note(sprintf(__('%1$s Order with no order status, so session was never completed; setting status to cancelled', 'woo-vipps'), Vipps::CheckoutName()));
                    return $result;
                }

                // IOK 2023-12-14 at some point, apparently SessionStarted became SessionCreated
                if (isset($result['sessionState']) && ($result['sessionState'] == 'SessionStarted' || $result['sessionState'] == 'SessionCreated')) {
                    // We have no order info, only the session data (this is a checkout order). Therefore, assume it has been started at least.
                    $result['status'] = "INITIATE";
                    $result['state'] = "INITIATE";
                    $created = $order->get_date_created();
                    $timestamp = 0;
                    $now = time();
                    try {
                        $timestamp = $created->getTimestamp();
                    } catch (Exception $e) {
                        // PHP 8 gives ValueError for certain older versions of WooCommerce here. 
                        $timestamp = intval($created->format('U'));
                    }
                    $passed = $now - $timestamp;
                    $minutes = ($passed / 60);

                    // Give up after 120 minutes. Actually, 60 minutes is probably enough: We expire live sessions after 50 mins.
                    if ($minutes > 120) {
                        $this->log(sprintf(__('Checkout order older than 120 minutes with no order status - cancelled as abandoned: %1$s', 'woo-vipps'), $order->get_id()), 'debug');
                        $order->add_order_note(sprintf(__('%1$s Order with no order status, so session was never completed; setting status to cancelled', 'woo-vipps'), Vipps::CheckoutName()));
                        $result['status'] = 'CANCEL';
                        $result['state'] = 'CANCEL';
                    }
                    return $result;
                }


            } catch (VippsAPIException $e) {
                $resp = intval($e->responsecode);
                if ($resp == 402 || $resp == 404) {
                    $result = array('status'=>'CANCEL', 'state'=>'CANCEL'); 
                    return $result;
                } else {
                    throw $e;
                }
            }
        } else {
            try {
                $result = $this->api->epayment_get_payment($order);
            } catch (VippsAPIException $e) {
                $resp = intval($e->responsecode);
                if ($resp == 402 || $resp == 404) {
                    $result = array('status'=>'CANCEL', 'state'=>'CANCEL');
                    return $result;
                } else {
                    $this->log(sprintf(__("Could not get order status from %1\$s using epayment api: ", 'woo-vipps'), Vipps::CompanyName()) . $e->getMessage(), "error");
                    throw $e;
                }
            }
        }

        if (!$result || $result == "ERROR") {
            $this->log(sprintf(__("Could not get payment results for order %1\$s", 'woo-vipps'), $order->get_id()));
            wp_die(sprintf(__("Could not get payment results for order %1\$s - you may have the wrong MSN for the order. Please check logs for more information", 'woo-vipps'), $order->get_id()));
        }

        // We now have a result which maybe  will contain user and shipping data, which we will need to normalize because it is slightly different in the different
        // APIs, and we have provided filters/hooks that receive this information. IOK 2025-08-12
        // If we now have epayment data, we want to translate this to the ecom 'view' for now. Later, we will do the opposite.
        // We now only need to map Checkout and epayment to the same format, but we will try to keep the normalized result compatible with 
        // ecom, in case consumers have created filters/hooks. IOK 2025-08-12

        // if Checkout, the result will have a sessionState, reference etc, userInfo, shippingDetails, billingDetails and the payment details in a paymentDetails member.
        // if not, the result will *be* a paymentDetails field, but with user*Details* and shippingDetails added. No billingDetails.
        // The end result should have state/status (not neccessarily present with Checkout), userDetails, paymentDetails, shippingDetails and billingDetails, and a transactionSummary.
        // Because that's what the code depending on this has been expecting. IOK 2025-08-12
        if (!$checkout_session) {
            // This should be an ecom result, so move all data (for simplicitys sake) into paymentDetails
            $result['paymentDetails'] = $result;
        } 
        // Ensure we get payment details with state + aggregate, which we do not if the payment method is bank transfer for checkout. IOK 2024-01-09
        // Also add keys and transform for backwards compatibility.
        $result = VippsPaymentLifecycle::normalizePaymentDetails($this, $result);
        $newstatus = $this->interpret_vipps_order_status($result['status']);
        $ready = false;
        if (in_array($newstatus, ['authorized', 'complete'])) {
            $ready = true;
        }

        if ($ready && ($express || $checkout_session)) {
            // For Checkout version 3 there are no more userDetails, so we will add it, including defaults for anonymous purchases IOK 2023-01-10
            // This will also normalize userDetails, adding 'sub' where possible and fields for backwards compatibility. 2025-08-12
            $result = $this->ensure_userDetails($result, $order);

            // After, we need to normalize shipping details or even add them if e.g. using Checkout without address or contact info IOK 2025-08-13
            // Epayment Express Checkout is of course also significantly different from both the old Express and from Checkout in the formatting here. IOK 2025-08-12
            $result = $this->normalizeShippingDetails($result, $order);
        }

        return $result;
    }

    public function normalizeShippingDetails($result, $order) {
        return VippsExpress::normalizeShippingDetails($result, $order);
    }

    public function ensure_userDetails($vippsdata, $order) {
        return VippsExpress::ensure_userDetails($vippsdata, $order);
    }

    // Update the order with Vipps payment details, either passed or called using the API.
    public function update_vipps_payment_details ($order, $details = null) {
        if (!$details) {
            try {
                $details = $this->get_payment_details($order);
            } catch (Exception $e) {
                // We'll try but if we fail, that's too bad. IOK 2026-03-18. No recovery is really possible here.
                $this->log(sprintf(__("Could not get payment results for order %1\$s", 'woo-vipps'), $order->get_id()));
                $this->log($e->getMessage());
            }
        }

       if ($details) {
           if (isset($details['transactionSummary'])) {
               $transactionSummary= $details['transactionSummary'];
               $order->update_meta_data('_vipps_status',$details['status']);
               $order->update_meta_data('_vipps_captured',$transactionSummary['capturedAmount']);
               $order->update_meta_data('_vipps_refunded',$transactionSummary['refundedAmount']);
               $order->update_meta_data('_vipps_capture_remaining',$transactionSummary['remainingAmountToCapture']);
               $order->update_meta_data('_vipps_refund_remaining',$transactionSummary['remainingAmountToRefund']);
               if (isset($details['transactionSummary']['cancelledAmount'])) {
                   $order->update_meta_data('_vipps_cancelled',$transactionSummary['cancelledAmount']);
               }
           }
           // This is the epayment API - IOK 2022-01-20
           if (isset($details['paymentDetails'])) {
               $d = $details['paymentDetails'];
               if (isset($d['amount'])) {
                   $order->update_meta_data('_vipps_amount', $d['amount']['value']);
               }
               $aggregate =  (isset($d['transactionAggregate']))  ? $d['transactionAggregate'] : $d['aggregate'];
               if ($aggregate) {
                   // capturedAmount, refundedAmount, authorizedAmount, cancelledAmount
                   if (isset($aggregate['authorizedAmount'])) {
                       $order->update_meta_data('_vipps_amount', $aggregate['authorizedAmount']['value']);
                   }
               }
           }
           // Modify payment method name if neccessary
           if (isset($details['paymentMethod']) && $details['paymentMethod'] == 'Card') {
               if ($order->get_meta('_vipps_checkout')) {
                    $order->set_payment_method_title(sprintf(__('Credit Card / %1$s', 'woo-vipps'), Vipps::CheckoutName()));
               }
           }
           if (isset($details['paymentMethod']) && $details['paymentMethod'] == 'BankTransfer') {
               if ($order->get_meta('_vipps_checkout')) {
                    $order->set_payment_method_title(sprintf(__('Bank Transfer/ %1$s', 'woo-vipps'), Vipps::CheckoutName()));
                    $order->update_meta_data('_vipps_api', 'banktransfer');
               }
           }
           $order->save();
       }
       return $order;
    }

    // IOK 2021-01-20 from March 2021 the order_status interface is removed; so we now need to interpret the payment history to find
    // out the order status.
    // IOK 2022-01-19 With the epayment API on the other hand, the payment status is back as 'state'.
    // IOK 2025-08-12 Except for certain payment methods in Checkout. So.
    // IOK 2025-08-12 Removing the ecom support now, so all code will use 'state', as normalized by normalizePaymentDetails
    public function get_payment_status_from_payment_details($details) {
           return $details['state'] ?? null;
    }

    // Get the order status as defined by Vipps; if you have the payment details already, pass them. Will modify the order. IOK 2021-01-20
    public function get_vipps_order_status($order, $statusdata=null) {
        $vippsorderid = $order->get_meta('_vipps_orderid');
        if (!$vippsorderid) {
                $msg = sprintf(__('Could not get %1$s order status - it has no %1$s Order Id. Must cancel.','woo-vipps'), $this->get_payment_method_name());
                $this->log($msg,'error');
                return 'CANCEL'; 
        }
        if (!$statusdata) {
            try { 
                $statusdata = $this->get_payment_details($order);
            } catch (TemporaryVippsApiException $e) {
                $this->log(sprintf(__('Could not get %1$s order status for order id:', 'woo-vipps'), Vipps::CompanyName()) . ' ' . $order->get_id() . "\n" .$e->getMessage(),'error');
                return null;
            } catch (VippsAPIException $e) {
                $msg = sprintf(__('Could not get %1$s order status','woo-vipps'), $this->get_payment_method_name()) . ' ' . $e->getMessage();
                $this->log($msg,'error');
                if (intval($e->responsecode) == 402 || intval($e->responsecode) == 404) {
                    $this->log(sprintf(__('Order does not exist at %1$s - cancelling','woo-vipps'), $this->get_payment_method_name()) . ' ' . $order->get_id(), 'warning');
                    return 'CANCEL'; 
                }
            } catch (Exception $e) {
                $msg = sprintf(__('Could not get %1$s order status for order id:','woo-vipps'), $this->get_payment_method_name()) . ' ' . $order->get_id() . "\n" . $e->getMessage();
                $this->log($msg,'error');
                return null;
            }
        }
        if (!$statusdata) return null;

        $vippsstatus = isset($statusdata['status']) ? $statusdata['status'] : "";

        if (!$vippsstatus) {
            $this->log("Unknown Vipps Status: " . print_r($statusdata, true), 'debug');
        }
        return $vippsstatus;
    }

    public function canonicalize_vipps_address($address, $user) {
        return VippsExpress::canonicalize_vipps_address($this, $address, $user);
    }

    public function set_order_shipping_details($order,$shipping, $user, $billing=false, $alldata=null, $assigncustomer=true) {
        return VippsExpress::populate_partial_order($this, $order, $shipping, $user, $billing, $alldata, $assigncustomer);
    }

    public function order_set_transaction_metadata($order, $transaction) {
        return VippsPaymentLifecycle::order_set_transaction_metadata($order, $transaction);
    }

    public function handle_callback($result, $order, $ischeckout=false, $iswebhook=false) {
        return VippsPaymentLifecycle::handle_callback($this, $result, $order, $ischeckout, $iswebhook);
    }

    public function action_process_callback($order_id, $is_checkout, $is_webhook, $payment_reference = null, $payment_msn = null) {
        return VippsPaymentLifecycle::action_process_callback($this, $order_id, $is_checkout, $is_webhook, $payment_reference, $payment_msn);
    }


    public function set_order_status_by_payment_details($order, $data, $allow_retry=true) {
        return VippsPaymentLifecycle::set_order_status_by_payment_details($this, $order, $data, $allow_retry);
    }

    public function rest_order_set_shipping($request) {
        return VippsExpress::rest_order_set_shipping($this, $request);
    }


    // Do the 'payment_complete' logic for non-SALE orders IOK 2020-09-22
    public function payment_complete($order,$transactionid='') {
            // Orders not needing processing can be autocaptured, so try to do so now.
            $autocapture = $this->maybe_complete_payment($order);
            if (!$autocapture) {
               add_filter('woocommerce_payment_complete_order_status', 
                    function ($status, $orderid, $order) {
                       return $this->after_vipps_order_status($order);
                    }, 99, 3);
               $order->add_order_note(sprintf(__('Payment authorized at %1$s', 'woo-vipps'), $this->get_payment_method_name()));
            }
            $order->payment_complete();
    }

    /**
     * Check the merchant's receipt preference for this order. The filter can
     * run at payment initiation and again after payment. CDX 2026-12-22
     */
    public function should_send_receipt($order) {
        return apply_filters('woo_vipps_send_receipt', $this->get_option('sendreceipts') == 'yes', $order);
    }

    // Hook run by Woo after order is complete (authorized or sale). We'll add receipt info etc here.
    public function order_payment_complete ($orderid) {
        $order = wc_get_order($orderid);
        if (!is_a($order, 'WC_Order')) return false;
        if (! Vipps::is_vipps_order($order)) return false;

        $do_order_management = apply_filters('woo_vipps_order_management_on_payment_complete', true, $orderid);
        if (!$do_order_management) return;

        // We do the actual order management call in a separate request which we call non-blocking to avoid it locking
        // up the users' session on return from the store. This won't work if your Wordpress doesn't support non-blocking calls,
        // so in this case, allow the user to set a longer timeout (5 seconds should be plenty.) IOK 2022-07-01
        // Yes, it will block until timeout even if non-blocking is set. IOK 2022-07-01
        $timeout = apply_filters('woo_vipps_asynch_timeout', 0.5);
        $data = [ 'action'=> 'woo_vipps_order_management','orderid'=>$orderid, 'orderkey' => $order->get_order_key() ];
        $args = array( "method" => "POST", "body"=>$data, "timeout"=>$timeout,  "blocking" => false);
        $url = admin_url('admin-post.php');
        $asynch = wp_remote_request($url,$args);
        if (is_wp_error($asynch))  {
            $this->log(__("Error calling the Order Management API: %1\$s ", 'woo-vipps'), $asynch->get_error_message());
        }
    }

    // The below actions *may* be long-running, and we can't be sure
    // they will happen at callback-time. Some user may be affected, even if using wp-cron.
    // We therefore set them up to be run at shutdown, as soon as payment complete is done
    public function payment_complete_at_shutdown ($orderid, $orderkey) {
        // Ensure consistent environment here
        global $Vipps;
        if (!$Vipps) $Vipps = Vipps::instance();
        $order = wc_get_order($orderid);
        if (!is_a($order, 'WC_Order')) {
            return false;
        }
        if (! Vipps::is_vipps_order($order)) return false;
        if ($order->get_order_key() != wc_clean($orderkey)) {
            return false;
        }
        try {
 
            if ($this->should_send_receipt($order)) {
                $this->api->add_receipt($order);
                $this->order_add_vipps_categories($order);
            }
            do_action('woo_vipps_payment_complete_at_shutdown', $order, $this);
        } catch (Exception $e) {
            // This is/should be non-critical so just log it.
            $this->log(sprintf(__("Could not do all payment-complete actions on %1\$s order %2\$d: %3\$s ", 'woo-vipps'), Vipps::CompanyName(), $orderid,  $e->getMessage()), "error");
        }
    }

    // This is run on payment complete. Per default will it only add a link to the order confirmation page, but 
    // the hook added should be used if selling tickets, bookings etc to add these to the Vipps app receipt; with images if desired (eg. QR images).
    public function order_add_vipps_categories ($order) {
        if (!is_a($order, 'WC_Order')) return;
        
        $none = ['link'=>null, 'image'=>null, 'imagesize'=>null];
        $orderconfirmation = ['link' => $this->get_return_url($order), 'image' => null, 'imagesize'=>null];

        $receipt_image = $this->get_option('receiptimage');
        if ($receipt_image) {
            $orderconfirmation['image'] = intval($receipt_image);
            $orderconfirmation['imagesize'] = 'full';
        }

        // Do these in this order, in case we get terminated at some point during processing
        $default = ['TICKET'=>$none,'ORDER_CONFIRMATION' => $orderconfirmation, 'RECEIPT' => $none,"BOOKING" => $none, "DELIVERY" => $none, "GENERAL" => $none];
        $categories = apply_filters('woo_vipps_add_order_categories', $default, $order, $this);

        foreach ($categories as $category=>$data) {
            if ($data['link']) {
                $this->order_add_vipps_category($category, $order, $data['link'], $data['image'], $data['imagesize']);
            }
            // Let people handle this in other ways if not using filter above IOK 2022-07-01
            do_action('woo_vipps_add_order_category', $category, $order, $this);
            
        }
    }

    // Use the Order Management API to add a link with a category name and an optional image, which is viewable in the order.
    public function order_add_vipps_category($categoryname, $order, $link, $image=null, $imagesize='medium') {
        $imageid = null;
        if ($image) {
            $msn = $this->api->get_payment_msn($order);
            $imageid = (string) $msn === (string) $this->get_merchant_serial()
                ? $this->add_vipps_image($image, $imagesize)
                : $this->upload_vipps_image($image, $imagesize, $msn);
        }
        return $this->api->add_category($order, $link, $imageid, $categoryname);
    }

    // Use the Order Management API to upload an image that can be attached to the order.
    public function add_vipps_image ($imagespec, $size = 'medium')  {
        return $this->upload_vipps_image($imagespec, $size);
    }

    private function upload_vipps_image($imagespec, $size, $msn = null) {
        // Imagespec is an attachmend id (of an image) or a filename (to an image), and a size if using an attachment id.
        $filename = null;
        $imageid = 0;
        $imagefile = "";
        $mime = "";
        $accepted_types = ["image/jpeg", "image/png", "image/jpg"]; // Only accepted types at Vipps
        $vippsid = null;
        $uploads = wp_get_upload_dir();

        if (is_numeric($imagespec)) {
           // Don't send same image twice if we have an id
           $stored = get_post_meta($imagespec, '_vipps_imageid', true);
           // The attachment cache has no merchant key. Bypass it for another MSN. CDX 2026-12-15
           if ($msn === null && $stored && !$this->is_test_mode()) {
               return $stored;
           }
           $imageid = intval($imagespec);
           $imagefile = get_attached_file($imageid);
           $mime = get_post_mime_type($imageid);
        }

        if (!is_file($imagefile) || !in_array($mime, $accepted_types)) {
           $this->log(sprintf(__('%1$s is not an image that can be uploaded to %2$s', 'woo-vipps'), $imagefile, Vipps::CompanyName()), 'error');
           $this->log(sprintf(__('File type was %1$s; supported types are %2$s', 'woo-vipps'), $mime, join(", ", $accepted_types)), 'error');
           return null;
        }

        if ($imageid) {
            $intermediate = image_get_intermediate_size($imageid, $size);
            if ($intermediate && isset($intermediate['path'])) {
                $imagefile = join(DIRECTORY_SEPARATOR, [$uploads['basedir'] , $intermediate['path']]);
            }
        }

        if ($imagefile) {
            // Check image dimensions before uploading
            $dimensions = getimagesize($imagefile);
            if ($dimensions && $dimensions[1] < 167) { // [1] is height
                $this->log(sprintf(__('Image %1$s is too small - height %2$dpx (minimum 167px required)', 'woo-vipps'), 
                    $imagefile, $dimensions[1]), 'error');
                return null;
            }

            $vippsid = $msn === null ? $this->api->add_image($imagefile) : $this->api->add_image_for_merchant($msn, $imagefile);
            if ($msn === null && $vippsid) {
                update_post_meta($imageid, '_vipps_imageid', $vippsid);
            }
        }
        return $vippsid;
    }

    public function create_partial_order($ischeckout=false) {
        return VippsExpress::create_partial_order($this, $ischeckout);
    }

    // The order attribution subsystem of Woo requires extra work for our partial orders. IOK 2024-01-09
    // The attribution data is added to the order forms with prefixes (after 'order note') and we need to strip the prefix.
    public function get_order_attribution_data($input_data) {
        $prefix = (string) apply_filters( 'wc_order_attribution_tracking_field_prefix', 'wc_order_attribution_');
        $prefix = trim( $prefix, '_' ) . "_";
        $len = strlen($prefix);
        $params = [];
        foreach($input_data as $key=>$val) {
            $found = strpos($key, $prefix);
            if ($found === 0) {
                $paramkey = substr($key, $len);
                $params[$paramkey] = $val;
            }
        }
        return $params;
    }
             
    public function save_session_in_order($order) {
        VippsExpress::save_session_in_order($order);
    }

    // Using this internally to allow the 'enable' button or not. Checks SSL in addition to currency,
    // is valid_for_use can in principle run on a http version of the page; we only need to have https accessible for callbacks,
    // but if so, admin should definitely be HTTPS so we just check that. IOK 2018-06-06
    public function can_be_activated () {
        if (!is_ssl() && !preg_match("!^https!i",home_url())) return false;
        return true;
    }

    // Used by the ajax thing that 'sets activated' - checks that it can be activated and that all keys are present. IOK 2018-06-06
    function needs_setup() {
        if (!$this->can_be_activated()) return true;
        $required = array('merchantSerialNumber','clientId', 'secret',  'Ocp_Apim_Key_eCommerce'); 
        foreach ($required as $key) {
            if (!$this->get_option($key)) return true;
        }
        return false;
    }

   // Not present in WooCommerce until 3.4.0. Should be deleted when required versions are incremented. IOK 2018-10-26
    public function update_option( $key, $value = '') {
                if ( empty( $this->settings ) ) {
                        $this->init_settings();
                }
                $this->settings[ $key ] = $value;
                return update_option( $this->get_option_key(), apply_filters('woocommerce_settings_api_sanitized_fields_' . $this->id, $this->settings ), 'yes');
    }


    public function admin_options() {
        $currency = get_woocommerce_currency(); 
        $payment_method = $this->get_payment_method_name();
        
        if (!$this->can_be_activated()) {
            $this->update_option('enabled', 'no');
        }

        if ($payment_method != "Vipps"): ?> 
        <style>
          #woocommerce_vipps_express_options, #woocommerce_vipps_express_options-table  {
           display: none;
          }
        </style>
        <?php endif; ?>

            <h2 id='vipps-settings-page'><?php echo __(Vipps::CompanyName(),'woo-vipps'); ?> <img style="float:right;max-height:40px;margin-top:-15px" alt="<?php _e($this->title,'woo-vipps'); ?>" src="<?php echo $this->icon; ?>"></h2>
            <?php $this->display_errors(); ?>

            <?php 

            
        if (!$this->payment_method_supports_currency($payment_method, $currency)):
            ?> 
                <div class="inline error">
                <p><strong><?php echo sprintf(__('%1$s does not support your currency.', 'woo-vipps'), $payment_method); ?></strong>
                <br>
                <?php echo sprintf(__('%1$s supported currencies: %2$s', 'woo-vipps'), $payment_method, implode(", ", $this->get_supported_currencies($payment_method))); ?>                
                </p>
                </div>
        <?php endif; ?>

        <?php if (!is_ssl() &&  !preg_match("!^https!i",home_url())): ?>
                <div class="inline error">
                <p><strong><?php _e('Gateway disabled', 'woocommerce'); ?></strong>:
                <?php echo sprintf(__('%1$s requires that your site uses HTTPS.', 'woo-vipps'), $payment_method); ?>
                </p>
                </div>
        <?php endif; ?>
    
        <?php // We will only show the Checkout options if the user has activated the feature (thus creating the pages involved etc). IOK 2021-10-01
        $vipps_checkout_activated = get_option('woo_vipps_checkout_activated', false);
        ?>
 
        <?php /* We will *not* allow vipps checkout to be activated at this point, since the product is no longer sold. IOK 2026-04-30 */ ?>
        <?php if (!$vipps_checkout_activated): ?>
          
        <?php endif; ?>
                <table class="form-table">
                <?php $this->generate_settings_html(); ?>
                </table> <?php
    }

    // Validate/mangle input fields 
    function validate_text_field ($key, $value) {
        if ($key != 'orderprefix') return parent::validate_text_field($key,$value);
        $value = preg_replace('![^a-zA-Z0-9]!','',$value);
        return $value;
    }
    function validate_checkbox_field($key,$value) {
        if ($key == 'testmode' && VIPPS_TEST_MODE) {
              return "yes";    
        } else if ($key == 'enabled') { 
              if ($value && $this->can_be_activated()) return 'yes';
              return "no";
        }
        return parent::validate_checkbox_field($key,$value);
    }

    function process_admin_options () {
        // Handle options updates
        $saved = parent::process_admin_options();
        // We may have changed the number of form fields at this point if dev mode was changed 
        // from off to on,so re-initialize the form fields here. IOK 2019-09-03
        $this->init_form_fields();

        // Reinitialize keysets in case user added/changed these
        $this->keyset = null;
        delete_transient('_vipps_keyset');
        $keyset = $this->get_keyset();

        // IOK FIXME check if we are called using ajax for this; and if so add the notifications to a list of notifications 
        // instead of doing the adminerr/adminnotify thing. IOK 2024-01-03

        list($ok,$msg)  = $this->check_connection();
        if ($ok) {
                $this->adminnotify(sprintf(__("Connection to %1\$s is OK", 'woo-vipps'), Vipps::CompanyName()));
        } else {
                $this->adminerr(sprintf(__("Could not connect to %1\$s", 'woo-vipps'), Vipps::CompanyName()) . ": $msg");
        }

        if ($ok) {
            $this->check_webhooks();
            // Try to ensure we have webhooks defined for the epayment-api IOK 2023-12-19
            $hooks = $this->initialize_webhooks();
        }

        // If enabling this, ensure the page in question exists
        if ($this->get_option('vipps_checkout_enabled') == 'yes') {
            update_option('woo_vipps_checkout_activated', true, true); // This must be true here, but still, make sure
            Vipps::instance()->maybe_create_vipps_pages();
        }

        // Ensure special page has the necessary shortcode. LP 2026-09-01
        $special_page = get_post(Vipps::get_special_page_id());
        if ($special_page && !has_shortcode($special_page->post_content, 'vipps_special_page')) {
            $new_content = $special_page->post_content . "\n\n<!-- wp:shortcode -->[vipps_special_page]<!-- /wp:shortcode -->";
            wp_update_post([
                    'ID'           => Vipps::get_special_page_id(),
                    'post_content' => $new_content,
            ]);
        } else if (!Vipps::get_special_page_id()) {
            // We shouldn't really get here, the page should be ensured to exist in init. LP 2026-09-03
            /* translators: %s is current method name */
            $this->log(sprintf(__('Missing special page in %s, attempting to fix', 'woo-vipps'), 'process_admin_options'), 'warning');
            Vipps::instance()->ensure_special_page_exists();
        }

        return $saved;
    }

    // Check our stored webhooks for consistency, which means the callback URLs should point to *this* site. If they don't,
    // delete all the ones pointing wrong. If this returns false, you should reinitialize the webhooks. IOK 2023-12-20
    public function check_webhooks () {
        $local_hooks = get_option('_woo_vipps_webhooks');
        if (!$local_hooks) return false;

        $callback = $this->webhook_callback_url();
        $callback_compare = strtok($callback, '?');
        $problems = false;

        // We are going to re-initialize our webhooks after this, but just to ensure we're not keeping any 'stale' hooks,
        // we'll update the local hooks too. IOK 2025-02-13
        $change = false;
        $msns = array_keys($local_hooks);
        foreach($msns as $msn) {
           $hooks = $local_hooks[$msn];
           $ids = array_keys($hooks);
           foreach ($ids as $id) {
               $hook = $hooks[$id];
               $noargs = strtok($hook['url'], '?');
               if ($noargs == $callback_compare) continue; // This hook is good, probably, unless somebody has deleted it
               try {
                   $this->log(sprintf(__("For msn %s we have a webhook %s %s which is pointed the wrong way (%s) for this website", 'woo-vipps'), $msn, $hook['id'], $hook['url'], $callback_compare));
                   $this->api->delete_webhook($msn, $hook['id']); // This isn't - it's pointed the wrong way, which means we have changed name of the site or something
               } catch (Exception $e) {
                   $this->log(sprintf(__("Could not delete webhook for this site with url '%2\$s' : %1\$s", 'woo-vipps'), $e->getMessage(), $noargs), 'error');
               }
               unset($hooks[$id]);
               $change = true;
               $problems = true;
           }
           
           if ($change) {
               if (empty($hooks)) { 
                 unset($local_hooks[$msn]);
               } else {
                 $local_hooks[$msn] = $hooks;
               }
           }
        }

        if ($change) {
           update_option('_woo_vipps_webhooks', $local_hooks, true);
        }

        if ($problems) return false;
        return true;
    }

    // Returns the local webhooks for the given msn. If the url has changed, it will return nothing. IOK 2023-12-19
    public function get_local_webhook($msn) {
        $local_hooks = get_option('_woo_vipps_webhooks');
        $hooks = $local_hooks[$msn] ?? [];
        $callback = $this->webhook_callback_url();
        $callback_compare = strtok($callback, '?');

        foreach ($hooks as $id=>$hook) {
            $noargs = strtok($hook['url'], '?');
            if ($noargs == $callback_compare) {
                return $hook;
            } else {
                // May want to log this somehow
            }
        }
        return null;
    }


    //  This is to be used in deactivate/uninstall - it deletes all webhooks for all MSNs for this instance
    // Unfortunatetly, we can't delete other msn's webhooks or webhooks pointing to other URLs. IOK 2023-12-20
    public function delete_all_webhooks() {
        delete_option('_woo_vipps_webhooks');
        $callback = $this->webhook_callback_url();
        $comparandum = strtok($callback, '?');
        $all_hooks = $this->get_webhooks_from_vipps();
        foreach($all_hooks as $msn => $data) {
            $hooks = $data['webhooks'] ?? [];
            foreach ($hooks as $hook) {
                $id = $hook['id'];
                $url = $hook['url'];
                $noargs = strtok($url, '?');
                if ($noargs != $comparandum) continue; // Some other shops hook, we will ignore it
                $ok = $this->api->delete_webhook($msn,$id);
            }
        }
    }

    // This will initalize the webhooks for this instance, for all MSNs that are configured.
    // Hooks that point to us that we *do not* know the secret for, have to be deleted.
    public function initialize_webhooks() {
       // IOK 2023-12-20 for the epayment api, we need to re-initialize webhooks at this point. 
       try {
           return $this->initialize_webhooks_internal();
       } catch (Exception $e) {
            $this->log(sprintf(__("Could not initialize webhooks for this site: %1\$s", 'woo-vipps'), $e->getMessage()), 'error');
           return [];
       }
    }

    private function initialize_webhooks_internal () {
        $local_hooks = get_option('_woo_vipps_webhooks');
        $all_hooks = $this->get_webhooks_from_vipps();
        $ourselves = $this->webhook_callback_url();
        $keysets = $this->get_keyset();
	
	// Ignore any extra arguments
        $comparandum = strtok($ourselves, '?');

        $change = false;

        foreach ($all_hooks as $msn => $data) {
            // A failed lookup tells us nothing about existing subscriptions. CDX 2026-12-15
            if ($data === false) continue;
            $gotit = false;
            $locals = $local_hooks[$msn] ?? [];
            $delenda = [];

            foreach ($data['webhooks'] ?? [] as $hook) {
                $id = $hook['id'];
                if (strtok($hook['url'], '?') != $comparandum) continue; // Some other shop's hook.
                $local = $locals[$id] ?? false;

                // Keep one subscription for this site whose secret we know. CDX 2026-12-15
                if (!$gotit && isset($local['secret'])) {
                    $gotit = $local;
                    continue;
                }
                $delenda[] = $id;
            }

            try {
                foreach ($delenda as $wrong) {
                    $change = true;
                    $this->api->delete_webhook($msn, $wrong);
                }

                if ($gotit) {
                    $local_hooks[$msn] = [$gotit['id'] => $gotit];
                } elseif (($keysets[$msn]['gw'] ?? 'vipps') == 'vipps') {
                    // Only register webhooks for the payment gateway. IOK 2024-12-03
                    $change = true;
                    $result = $this->api->register_webhook($msn, $ourselves);
                    if ($result) {
                        $local_hooks[$msn] = [$result['id'] => ['id'=>$result['id'], 'url' => $ourselves, 'secret' => $result['secret']]];
                    }
                }
            } catch (Exception $e) {
                $this->log(sprintf(__("Could not initialize webhooks for this site: %1\$s", 'woo-vipps'), "MSN $msn: " . $e->getMessage()), 'error');
            }
        }
        update_option('_woo_vipps_webhooks', $local_hooks, true);


        if ($change) $all_hooks = $this->get_webhooks_from_vipps();

        return $all_hooks;
    }


    // Checks connection of the 'main' MSN IOK 2023-12-19
    public function check_connection ($msn = null) {
        if (!$msn) {
            $msn = $this->get_merchant_serial();
            if (!$msn && $this->is_test_mode()) {
                return [false, __('Test mode requires a separate test MSN and complete test API keys.', 'woo-vipps')];
            }
        }
        $at = $this->get_key($msn);
        $s = $this->get_secret($msn);
        $c = $this->get_clientid($msn);
        if ($at && $s && $c) {



            try {
                // First, test the client id / client secret which will give us an access token
                $token = $this->api->get_access_token($msn,'force');
                if ($token) {
                    // Then, call the webhooks api to check if the msn/sub key is ok
                    try {
                        $this->api->get_webhooks_raw($msn);
                        update_option('woo-vipps-configured', 1, true);
                        return array(true,'');
                    } catch (Exception $e) {
                        $msg = $e->getMessage();
                        if ($msg == "403 Forbidden") {
                            $msg= __("MSN or subscription key (or both) seem to be wrong: ", 'woo-vipps') . $msg;
                        }
                        update_option('woo-vipps-configured', 0, true);
                        return array(false, $msg);
                    }
                }

            } catch (Exception $e) {
                // A token request without a response tells us nothing about the keys. CDX 2026-12-22
                $msg = $e instanceof TemporaryVippsAPIException
                    ? $e->getMessage()
                    : __("Your client key or secret is wrong.", 'woo-vipps');
                update_option('woo-vipps-configured', 0, true);
                return array(false, $msg);
            }
        }
        return array(false, __('missing API keys', 'woo-vipps')); // No configuration
    } 

    public function log ($what,$type='info') {
        $logger = function_exists('wc_get_logger') ? wc_get_logger() : false;
        if ($logger) {
            $context = array('source'=>'woo-vipps');
            $logger->log($type,$what,$context);
        } else {
            error_log("woo-vipps ($type): $what");
        }
    }

    // Ensure chosen name gets used in the checkout page IOK 2018-09-12
    public function get_title() {
     return apply_filters('woo_vipps_payment_method_title', $this->get_payment_method_name());
    }

    public function get_payment_method_name() {
        // After 2027-01-12 we'll only use the name 'Vipps';
        if (Vipps::$brand_merged) return 'Vipps';
        return $this->get_option('payment_method_name');
    }

    public function payment_fields() {
        // Use Billing Phone if it is required, otherwise ask for a phone IOK 2018-04-24
        // For v2 of the api, just let Vipps ask for then umber
        // IOK 2019-09-12 removed dead code only used for v1 of api
        // This just prints a description of the payment method.
    print $this->get_option('description');
        return;
    }
    public function validate_fields() {
        return true;
    }


}
