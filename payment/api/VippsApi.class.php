<?php
/*
   This is the VippsApi  class, a delegate in WC_Payment_Gateway that handles the actual communication with Vipps.
   The parameters are fetched from the containing class. IOK 2018-05-11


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
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}
require_once(dirname(__FILE__) . "/VippsAPIException.class.php");

/**
 * Translate Payment's Woo orders and prepared attempts into Vipps requests.
 * Each gateway supplies its settings and credentials. The client selects the
 * endpoint for the merchant serial number (MSN) and interprets HTTP replies.
 *
 * Start in payment/api/README.md for caller responsibilities and errors.
 * VippsPaymentLifecycle owns ePayment attempts. VippsOperations decides
 * which funds to capture, refund or release. Hosted Checkout still prepares
 * its own session here, before a payment necessarily exists. CDX 2026-12-22
 */
class VippsApi {
    public $gateway;

    public function __construct($gateway) {
        $this->gateway = $gateway;
    }

    // Require a configured test account before using the current merchant.
    // Operations with an explicit order MSN bypass this selection. CDX 2026-12-22
    public function get_merchant_serial() {
        $msn = $this->gateway->get_merchant_serial();
        if (!$msn && $this->gateway->is_test_mode()) {
            throw new VippsAPIConfigurationException(
                __('Test mode requires a separate test MSN and complete test API keys.', 'woo-vipps')
            );
        }
        return $msn;
    }
    public function get_clientid($msn="") {
        return $this->gateway->get_clientid($msn);
    }
    public function get_secret($msn="") {
        return $this->gateway->get_secret($msn);
    }
    public function get_key($msn="") {
        return $this->gateway->get_key($msn); 
    }

    private function require_payment_merchant($msn, $order) {
        $keys = $this->gateway->get_keyset();
        if (!$msn || !isset($keys[$msn]['testmode'])) {
            throw new VippsAPIConfigurationException(sprintf(
                __('No credentials configured for MSN %1$s on order %2$d.', 'woo-vipps'), $msn, $order->get_id()
            ));
        }
        return $keys[$msn];
    }

    // An existing payment belongs to the merchant that started it. For orders
    // predating MSN storage, prefer a supplied merchant over today's setting.
    // Never persist that guess. CDX 2026-12-15, clarified CDX 2026-12-22
    public function get_payment_msn($order, $fallback = '') {
        $msn = (string) $order->get_meta('_vipps_msn');
        if ($msn === '') return $fallback ?: $this->get_merchant_serial();
        $this->require_payment_merchant($msn, $order);
        return $msn;
    }

    // A new attempt can change merchants, but must stay in the original environment. CDX 2026-12-15
    public function get_start_msn($order) {
        $selected = $this->get_merchant_serial();
        $previous = (string) $order->get_meta('_vipps_msn');
        if ($previous === '') return $selected;

        $from = $this->require_payment_merchant($previous, $order);
        $to = $this->require_payment_merchant($selected, $order);
        if ((bool) $from['testmode'] !== (bool) $to['testmode']) {
            throw new VippsAPIConfigurationException(sprintf(
                __('Cannot restart payment for order %1$d across test and live environments (MSN %2$s to %3$s).', 'woo-vipps'),
                $order->get_id(), $previous, $selected
            ));
        }
        return $selected;
    }

    // Orderprefix is the same for all MSN (currently)
    public function get_orderprefix() {
        return $this->gateway->get_orderprefix();
    }

    public function get_option($optionname) {
        return $this->gateway->get_option($optionname);
    }
    public function log($what,$type='info') {
        return $this->gateway->log($what,$type);
    }

    /**
     * Build authenticated headers for one merchant. The token request itself
     * uses client credentials. Hosted Checkout also adds those credentials
     * to its session requests. Returns null if required values are missing.
     * Token lookup can throw before that check. CDX 2026-12-22
     */
    public function get_headers($msn="") {
        if (!$msn) $msn =$this->get_merchant_serial();
        $date = gmdate('c');
        $ip = $_SERVER['SERVER_ADDR'] ?? $_SERVER['LOCAL_ADDR'] ?? '127.0.0.1' ;
        $at = $this->get_access_token($msn);
        $subkey = $this->get_key($msn);

        if (!$msn || !$at || !$subkey) {
           return null;
        }

        $headers = array();
        $headers['Authorization'] = 'Bearer ' . $at;
        $headers['X-TimeStamp'] = $date;
        $headers['X-Source-Address'] = $ip;
        $headers['Ocp-Apim-Subscription-Key'] = $subkey;
        $headers['Merchant-Serial-Number'] = $msn;

        $headers['Vipps-System-Name'] = 'woocommerce';
        $headers['Vipps-System-Version'] = get_bloginfo( 'version' ) . "/" . WC_VERSION;
        $headers['Vipps-System-Plugin-Name'] = 'woo-vipps';
        $headers['Vipps-System-Plugin-Version'] = WOO_VIPPS_VERSION;
        return $headers;
    }

    // List all webhooks registered for the given MSN IOK 2023-12-19
    // will return false on error and empty when no webhooks. Use the "raw" version to get 
    // the errors. 2025-01-31
    public function get_webhooks($msn="") {
        try {
            return $this->get_webhooks_raw($msn);
            return $res;
        } catch (Exception $e) {
            $this->log(sprintf(__("Could not get webhooks for merchant serial number %1\$s: ", 'woo-vipps'), $msn) . $e->getMessage(), 'error');
            return false;
        }
    }

    // version of get webhooks that re-throws errors so you can detect configuration problems easier
    // IOK 2025-01-31
    public function get_webhooks_raw($msn="") {
        $command = "webhooks/v1/webhooks";
        if (!$msn) $msn = $this->get_merchant_serial(); 
        $headers = $this->get_headers($msn);
        $args = [];
        $res = $this->http_call($msn,$command,$args,'GET',$headers,'json');
        return $res;
    }


    // Try to register a webhook for the site and the MSN passed
    public function register_webhook($msn, $callback, $events=null) {
        $command = "webhooks/v1/webhooks";
        if (!$msn) $msn = $this->get_merchant_serial();
        $headers = $this->get_headers($msn);
        // We want the authorized event, and all the "no longer relevant" events. IOK 2023-12-19
        // Aborted, expired and terminated all close the current attempt without
        // authorization. A shopper may still retry the Woo order. CDX 2026-12-22
        if (!$events) {
             $events = ['epayments.payment.authorized.v1', 'epayments.payment.aborted.v1', 'epayments.payment.expired.v1', 'epayments.payment.terminated.v1'];
        }
        $args = ['url'=>$callback, 'events'=>$events];
        try {
            $res = $this->http_call($msn,$command,$args,'POST',$headers,'json');
            return $res;
        } catch (Exception $e) {
            $this->log(sprintf(__("Could not register webhooks for merchant serial number %1\$s callback %2\$s: ", 'woo-vipps'), $msn, $callback) . $e->getMessage(), 'error');
            return false;
        }
    }
    // Delete a webhook with the given id
    public function delete_webhook($msn, $id) {
        $command = "webhooks/v1/webhooks/" . $id;
        if (!$msn) $msn = $this->get_merchant_serial();
        $headers = $this->get_headers($msn);
        $args = [];
        try {
            $res = $this->http_call($msn,$command,$args,'DELETE',$headers,'json');
            return $res;
        } catch (Exception $e) {
            $this->log(sprintf(__("Could not delete webhook for merchant serial number %1\$s id %2\$s: ", 'woo-vipps'), $msn, $id) . $e->getMessage(), 'error');
            return false;
        }
    }

    // Get an app access token if necessary. IOK 2018-04-18
    // IOK 2023-12-19 changed this so the system could use several MSNs in the future.
    /**
     * Reuse this MSN's unexpired token unless the caller forces a refresh.
     * The transient expires halfway through the provider lifetime. An empty
     * successful response returns null. Request failures throw. CDX 2026-12-22
     */
    public function get_access_token($msn="",$force=0) {
        if (!$msn) $msn = $this->get_merchant_serial();
        $transientname = '_vipps_app_token' . '_' . sanitize_title($msn);
        // First, get a stored token if it exists
        $stored = get_transient($transientname);
        if (!$force && $stored && $stored['expires_on'] > time()) {
            return $stored['access_token'];
        }
        // Otherwise, get it from vipps - this might throw errors 
        $fresh = $this->get_access_token_from_vipps($msn);
        if (!$fresh) return null;

        $at = $fresh['access_token'];
        $expire = $fresh['expires_in']/2;
        set_transient($transientname,$fresh,$expire);
        return $at;
    }

    // Fetch an access token if possible from the Vipps Api IOK 2018-04-18
    private function get_access_token_from_vipps($msn="") { 
        $clientid=$this->get_clientid($msn);
        $secret=$this->get_secret($msn);
        $subkey  = $this->get_key($msn);

        $command = 'accessToken/get';
        try {
            $args = array('client_id'=>$clientid,'client_secret'=>$secret,'Ocp-Apim-Subscription-Key'=>$subkey);
            $result = $this->http_call($msn,$command,array(),'POST',$args,'url');
            return $result;
        } catch (TemporaryVippsAPIException $e) {
            $this->log(__("Could not get Vipps access token",'woo-vipps') .' '. $e->getMessage(), 'error');
            throw $e;
        } catch (Exception $e) {
            $this->log(__("Could not get Vipps access token",'woo-vipps') .' '. $e->getMessage(). "\n" . $e->getMessage(), 'error');
            throw new VippsAPIConfigurationException($e->getMessage());
        }
    }

    # Order Management API functions
    // Use the current merchant for new uploads. For an existing payment,
    // add_image_for_merchant() can target its recorded MSN. CDX 2026-12-22
    public function add_image ($image, $is_bytes=false){
        return $this->add_image_for_merchant($this->get_merchant_serial(), $image, $is_bytes);
    }

    public function add_image_for_merchant($msn, $image, $is_bytes=false) {
        $command = 'order-management/v1/images/';
        $bytes = $image;


        if (!$is_bytes){
            if ($image && is_readable($image)) {
                $bytes = file_get_contents($image);
                if (!$bytes) {
                    $this->log(__("Could not read image file: ",'woo-vipps') .' '. $image, 'error');
                    return false;
                }
                
                // Check image dimensions
                $imageinfo = getimagesize($image);
                if ($imageinfo && $imageinfo[1] < 167) {
                    $this->log(__("Image height too small - minimum height requirement is 167px", 'woo-vipps'), 'error');
                    return false;
                }
            }
        }

        $headers = $this->get_headers($msn);

        // Identical bytes produce the same 128-character image ID. A duplicate
        // upload can therefore return the ID we already know. CDX 2026-12-22
        $imageid = hash('sha512',$bytes); // Yields 128 hex chars
        $base64 = base64_encode($bytes);
        $args = ['imageId'=>$imageid,'src'=>$base64,'type'=>'base64'];

        try {
            $res = $this->http_call($msn,$command,$args,'POST',$headers,'json'); 
            return $res['imageId'];
        } catch (Exception $e) {
            if ($this->is_duplicate_error($e)) return $imageid;
            
            if ($this->is_image_size_error($e)) {
                $this->log(__("Image rejected by Vipps - minimum height requirement is 167px", 'woo-vipps'), 'error');
                return false;
            }

            $this->log(__("Could not send image to Vipps: ", 'woo-vipps') . $e->getMessage(), 'error');
            return false;
        }
    }

    private function is_duplicate_error($e) {
        if (!is_a($e, 'VippsApiException')) return false;
        return ($e->responsecode == 409) || 
               ($e->responsecode == 400 && preg_match("!duplicate!i", $e->getMessage()));
    }

    private function is_image_size_error($e) {
        if (!is_a($e, 'VippsApiException')) return false;
        return $e->responsecode == 400 && 
               (strpos($e->getMessage(), 'height') !== false || 
                strpos($e->getMessage(), 'size') !== false);
    }

    // Shared by add_receipt and epayment_initiate_payment. IOK 2023-12-13
    // Include at initiation for ordinary payments and Express without shipping. CDX 2026-12-22
    /**
     * Build the receipt from the Woo order lines in minor units. Products show
     * the pre-discount unit price and the discount for the whole line. Fees
     * have no unit breakdown. Each shipping method gets its own shipping line
     * with quantity one. See payment/api/README.md for timing. CDX 2026-12-22
     */
    public function get_receipt_data($order) {
        $receiptdata =  [];
        try {
            $orderlines = [];
            $bottomline = ['currency' => $order->get_currency()];

            // 'receipt.bottomLine.giftCardAmount' is deprecated in epayment: https://developer.vippsmobilepay.com/api/epayment/#tag/CreatePayments 
            // and same for 'bottomLine.giftCardAmount' in order management api: https://developer.vippsmobilepay.com/api/order-management/#tag/Orderlines/operation/post-receipt-v2
            // LP 2025-07-10
            $giftcardamount = apply_filters('woo_vipps_order_giftcard_amount', 0, $order);
            $tipamount = apply_filters('woo_vipps_order_tip_amount', 0, $order);
            $bottomline['tipAmount'] = round($tipamount*100);
            $bottomline['paymentSources'] = ['giftCard' => round($giftcardamount*100)];

            // 'receipt.bottomLine.terminalId' is deprecated in epayment: https://developer.vippsmobilepay.com/api/epayment/#tag/CreatePayments/operation/createPayment
            // and same for 'bottomLine.terminalId' in order management api: https://developer.vippsmobilepay.com/api/order-management/#tag/Orderlines/operation/post-receipt-v2
            // ----> use 'posId' instead. 
            // LP 2025-07-10 
            $bottomline['posId'] = apply_filters('woo_vipps_order_terminalid', 'woocommerce', $order);
            $bottomline['receiptNumber'] = strval($order->get_id());

            foreach ($order->get_items() as $key => $order_item) {
                $orderline = [];
                $prodid = $order_item->get_product_id(); // sku can be tricky
                $totalNoTax = $order_item->get_total() ?: "0";
                $tax = $order_item->get_total_tax() ?: "0";
                $total = $tax+$totalNoTax;
                $subtotalNoTax = $order_item->get_subtotal() ?: "0";
                $subtotalTax = $order_item->get_subtotal_tax() ?: "0";
                $subtotal = $subtotalNoTax + $subtotalTax;
                $quantity = $order_item->get_quantity();
                $unitprice = $subtotal/$quantity;
                // Must do this to avoid rounding errors, since we get floats instead of money here :(
                $discount = round(100*$subtotal) - round(100*$total);
                if ($discount < 0) $discount = 0;
                $product = wc_get_product($prodid);
                $url = home_url("/");
                if ($product) {
                    $url = get_permalink($prodid);
                }
                $taxpercentageraw = 0;
                if ($subtotalNoTax > 0) {
                    $taxpercentageraw = (($subtotal - $subtotalNoTax) / $subtotalNoTax)*100;
                }
                $taxrate = abs(round(100*$taxpercentageraw));
                $orderline['name'] = strip_tags($order_item->get_name());
                $orderline['id'] = strval($prodid);
                $orderline['totalAmount'] = round($total*100);
                $orderline['totalAmountExcludingTax'] = round($totalNoTax*100);
                $orderline['totalTaxAmount'] = round($tax*100);

                $orderline['taxRate'] = $taxrate;
                $orderline['unitInfo'] = [
                    'unitPrice' => round($unitprice*100),
                    'quantity' => strval($quantity),
                    'quantityUnit' => 'PCS',
                ];
                $orderline['discount'] = $discount;
                $orderline['productUrl'] = $url;
                $orderline['isShipping'] = false;
                $orderlines[] = $orderline;
            }

            foreach($order->get_items('fee') as $key=>$order_item) {
                $orderline = [];
                $totalNoTax = $order_item->get_total() ?: "0";
                $tax = $order_item->get_total_tax() ?: "0";
                $total = $tax+$totalNoTax;
                $taxpercentageraw = 0;
                if ($totalNoTax > 0) { 
                    $taxpercentageraw = (($total - $totalNoTax) / $totalNoTax)*100;
                }
                $taxrate = abs(round(100*$taxpercentageraw));
                $orderline['name'] = strip_tags($order_item->get_name());
                $orderline['id'] = substr(sanitize_title($orderline['name']), 0, 254);
                $orderline['totalAmount'] = round($total*100);
                $orderline['totalAmountExcludingTax'] = round($totalNoTax*100);
                $orderline['totalTaxAmount'] = round($tax*100);
                $orderline['discount'] = 0;

                $orderline['taxRate'] = $taxrate;
                $orderlines[] = $orderline;
            }


            // Handle shipping
            foreach( $order->get_items( 'shipping' ) as $item_id => $order_item ){
                $orderline = [];
                $orderline['name'] = strip_tags($order_item->get_name());
                $orderline['id'] = strval($order_item->get_method_id());
                if (method_exists($order_item, 'get_instance_id')) {
                    $orderline['id'] .= ":" . strval($order_item->get_instance_id());
                }

                $totalNoTax = $order_item->get_total() ?: "0";
                $tax = $order_item->get_total_tax() ?: "0";
                $total = $tax+$totalNoTax;
                $taxpercentageraw = 0;
                if ($totalNoTax > 0) {
                    $taxpercentageraw = (($total - $totalNoTax) / $totalNoTax)*100;
                }
                $taxrate = abs(round($taxpercentageraw * 100));

                $orderline['totalAmount'] = round($total*100);
                $orderline['totalAmountExcludingTax'] = round($totalNoTax*100);
                $orderline['totalTaxAmount'] = round($tax*100);
                $orderline['taxRate'] = $taxrate;

                $orderline['unitInfo'] = [
                    'unitPrice' => round($total*100),
                    'quantity' => '1',
                    'quantityUnit' => 'PCS',
                ];
                $orderline['discount'] = 0;
                $orderline['isShipping'] = true;
                $orderlines[] = $orderline;
            }

            $receiptdata['orderLines'] = $orderlines;
            $receiptdata['bottomLine'] = $bottomline;

        } catch (Exception $e) {
            $this->log(sprintf(__('Cannot create receipt for order %1$d: %2$s', 'woo-vipps'), $order->get_id(), $e->getMessage()), 'error');
        }
        return $receiptdata;
    }

    /**
     * Send the order lines after payment if initiation did not include them.
     * True also covers an existing submission. It says nothing about whether
     * the app displayed the receipt. See payment/api/README.md. CDX 2026-12-22
     */
    public function add_receipt ($order) {
        if ($order->get_meta('_vipps_receipt_sent')) {
            return true;
        }
        $vippsid = $order->get_meta('_vipps_orderid');
        if (!$vippsid) {
            $this->log(sprintf(__("Cannot add receipt for order %1\$d: No vipps id present", 'woo-vipps'), $order->get_id()), 'error');
            return false;
        }
        // Currently ecom or recurring - we are only doing ecom for now IOK 2022-06-20
        // please note that 'ecom' applies to both ecom and epayment. IOK 2023-12-13
        $paymenttype = apply_filters('woo_vipps_receipt_type', 'ecom', $order);
        $command = 'order-management/v2/' . $paymenttype . '/receipts/' . $vippsid;
        $msn = $this->get_payment_msn($order);
        $headers = $this->get_headers($msn);

        $receiptdata = $this->get_receipt_data($order);
        if (empty($receiptdata)) {
            $this->log(__("Could not send receipt to Vipps: ", 'woo-vipps') . $order->get_id(), 'error');
            return false;
        }
        try {
            $res = $this->http_call($msn,$command,$receiptdata,'POST',$headers,'json'); 
            $order->update_meta_data('_vipps_receipt_sent', true);
            $order->save();
            $this->log(sprintf(__("Receipt for order %1\$d sent to Vipps ", 'woo-vipps'), $order->get_id()), 'info');
            return true;
        } catch (Exception $e) {
            $this->log(__("Could not send receipt to Vipps: ", 'woo-vipps') . $e->getMessage(), 'error');
            return false;
        }


    }

    // Note that paymenttype 'ecom' applies to both ecom and epayment. IOK 2023-12-13
    public function add_category($order, $link, $imageid, $categorytype="GENERAL", $paymenttype="ecom") {
        $vippsid = $order->get_meta('_vipps_orderid');
        if (!$vippsid) {
           $this->log(sprintf(__("Cannot add category for order %1\$d: No vipps id present", 'woo-vipps'), $order->get_id()), 'error');
           return false;
        }

        $msn = $this->get_payment_msn($order);
        $headers = $this->get_headers($msn);

        // Currently ecom or recurring - we are only doing ecom for now IOK 2022-06-20
        // Note that 'ecom' applies to both ecom and epayment. IOK 2023-12-13
        $paymenttype = apply_filters('woo_vipps_receipt_type', 'ecom', $order);
        $command = "order-management/v2/$paymenttype/categories/$vippsid";

       $args = ['category'=>$categorytype, 'orderDetailsUrl' => $link ];
       if ($imageid) {
           $args['imageId'] = $imageid;
       }
       try {
            $res = $this->http_call($msn,$command,$args,'PUT',$headers,'json'); 
            return true;
        } catch (Exception $e) {
            $this->log(sprintf(__("Could not add category %1\$s to Vipps: ", 'woo-vipps'), $categorytype) . $e->getMessage(), 'error');
            return false;
        }
    }

    // Note that paymenttype 'ecom' applies to both ecom and epayment. IOK 2023-12-13
    public function get_receipt($order, $paymenttype = "ecom") {
        $vippsid = $order->get_meta('_vipps_orderid');
        if (!$vippsid) {
           $this->log(sprintf(__("Cannot add category for order %1\$d: No vipps id present", 'woo-vipps'), $order->get_id()), 'error');
           return false;
        }
        $msn = $this->get_payment_msn($order);
        $headers = $this->get_headers($msn);

        // Currently ecom or recurring - we are only doing ecom for now IOK 2022-06-20
        // Note that 'ecom' applies to both ecom and epayment. IOK 2023-12-13
        $paymenttype = apply_filters('woo_vipps_receipt_type', 'ecom', $order);
        $command = "order-management/v2/$paymenttype/$vippsid";
       try {
            $res = $this->http_call($msn,$command,[],'GET',$headers);
            return $res;
        } catch (Exception $e) {
            $this->log(sprintf(__("Could not get receipt data for order %1\$s from Vipps: ", 'woo-vipps'), $order->get_id()) . $e->getMessage(), 'error');
            return false;
        }

    }
    # End Order Management API functions

    // Initiate payment via the epayment API; Express Checkout will still use Ecomm/v2 IOK 2023-12-13
    // Express moved to ePayment with logistics support. IOK 2025-06-19
    // Express without shipping requests contact details via profile.scope
    // and omits shipping altogether. CDX 2026-12-22
    /**
     * Send a wallet, card or Express payment prepared by VippsPaymentLifecycle.
     * The order supplies the amount, currency and receipt. The attempt supplies
     * the merchant, reference, idempotency key, return URL, callback token,
     * phone and any fixed shipping options. See payment/api/README.md. CDX 2026-12-22
     */
    public function epayment_initiate_payment($order, array $attempt) {
        $command = 'epayment/v1/payments';
        $msn = $attempt['msn'];
        $headers = $msn ? $this->get_headers($msn) : null;
        if (!$headers) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
        }
        $headers['Idempotency-Key'] = $attempt['idempotency_key'];
        $vippsorderid = $attempt['reference'];
        $phone = $attempt['phone'];
        $authtoken = $attempt['callback_token'];
        $static_shipping = $attempt['static_shipping'];
        $orderid = $order->get_id();
        $gateway = $order->get_payment_method();
        $express = $order->get_meta('_vipps_express_checkout');
        $needs_shipping = $order->get_meta('_vipps_needs_shipping');

        // Make it easier to find express checkout orders in Vipps' backend IOK 2025-10-29
        if ($express) {
           $headers['Vipps-System-Plugin-Name'] = 'woo-vipps-express';
        }
        // And credit card payments the same IOK 2026-05-27
        if ($gateway == 'vipps_card') {
            $headers['Vipps-System-Plugin-Name'] = 'woo-vipps-card';  
        }

        $data = [];
        $data['reference'] = $vippsorderid;

        // WEB_REDIRECT is the normal flow; requires a returnUrl. PUSH_MESSAGE requires a valid customer (phone number)
        // NATIVE_REDIRECT is for automatic app switch between a native app and the Vipps MobilePay app.
        // QR returns a QR code that can be scanned to complete the payment. IOK 2023-12-13
        $data['userFlow'] = apply_filters('woo_vipps_payment_user_flow', 'WEB_REDIRECT', $orderid);

        $data['paymentMethod'] = ['type' => 'WALLET']; // This is the Vipps MobilePay app. CARD is credit card, must then use userFlow WEB_REDIRECT

        if ($gateway == 'vipps_card') {
           $data['paymentMethod'] = ['type' => 'CARD'];
           $data['userFlow'] = 'WEB_REDIRECT';
        }

        $data['amount'] = ['currency' => $order->get_currency(), 'value' => round(wc_format_decimal($order->get_total(),'') * 100)]; 
        $data['returnUrl'] = $attempt['return_url'];

        // Allow filters to use CUSTOMER_PRESENT if using in store situation with the user physically present IOK 2023-12-13
        // Presence describes the payment even when no customer is identified. CDX 2026-12-22
        $data['customerInteraction'] = apply_filters('woo_vipps_customerInteraction', 'CUSTOMER_NOT_PRESENT', $orderid);
        if ($phone) {
            $phonenr = Vipps::normalizePhoneNumber($phone, $order->get_billing_country());
            $customer = $phonenr ? ['phoneNumber' => $phonenr] : [];
            $customer = apply_filters('woo_vipps_payment_customer_data', $customer, $orderid);
            if (!empty($customer)) {
                $data['customer'] = $customer;
            }
        }

        // We will not normally ask for user info, but if this is an express checkout order, we do want name, email, phone and maybe address.
        // A filter will allow advanced users to add scope for their own usage.
        // When scope has been added, it is possible to get a 'sub' value from the payment details, which for several weeks
        // can be used to retrieve user information from the user info API. IOK 2023-03-10
        // IOK 2023-03-10 'scope' determines for what data we ask the customer.
        // possible values, name, address, email, phoneNumber, birthDate, nin and accountNumbers (last ones are of course restricted)
        // we need name, email and maybe address for the new express. LP 2025-05-26
        $scope = array();
        if ($express) {
            // Older shops can still have useExplicitCheckoutFlow enabled.
            // Like expresscheckout_always_address, it requests an address
            // even for an order that needs no delivery. CDX 2026-12-22
            $explicit_option = ($this->gateway->get_option('useExplicitCheckoutFlow') == "yes");
            // Merchant may always need the address, so if so chosen, ask for it
            $always_address = ($this->gateway->get_option('expresscheckout_always_address') == "yes");
            $ask_for_address = apply_filters('woo_vipps_express_checkout_ask_for_address', ($needs_shipping || $always_address || $explicit_option), $order);

            if ($ask_for_address) {
                $scope = ["name", "email", "phoneNumber", "address"]; 
            } else {
                $scope = ["name", "email", "phoneNumber"]; 
            }
            $scope = apply_filters('woo_vipps_express_checkout_scope', $scope, $order);
        }

        $scope = apply_filters('woo_vipps_payment_scope', $scope, $orderid);
        if (!empty($scope)) {
            $data['profile'] = [];
            $data['profile']['scope'] = join(" ", $scope);
        }

        // minimumUserAge: Integer [0..100] or null. LP 2025-05-26
        $minage = apply_filters('woo_vipps_payment_minimum_user_age', null);
        $minageint = intval($minage);
        // intval defaults to 0 when it fails to convert to int, so make sure this case will default to null, by is_numeric. LP 2025-05-26
        if (is_numeric($minage) && $minageint >= 0 && $minageint <= 100) { 
            $minage = $minageint;
        } else {
            $minage = null;
        }
        $data['minimumUserAge'] = $minage; 


        // A QR for this payment is separate from the reusable merchant
        // redirects managed by the QR admin screen. CDX 2026-12-22
        if ($data['userFlow'] == 'QR') {
            // Formats are IMAGE/SVG+XML, TEXT/TARGETURL, IMAGE/PNG
            $data['qrFormat'] = ['format' => apply_filters('woo_vipps_payment_qr_format', 'IMAGE/SVG+XML', $orderid),
                                 'size' => apply_filters('woo_vipps_payment_qr_size', 1024, $orderid)];
        }


        $shop_identification = apply_filters('woo_vipps_transaction_text_shop_id', home_url());
        $transactionText =  __('Confirm your order from','woo-vipps') . ' ' . $shop_identification;
        $data['paymentDescription'] = apply_filters('woo_vipps_transaction_text', $transactionText, $order);
        // The limit for the transaction text is 100. Ensure we don't go over. Thanks to Marco1970 on wp.org for reporting this. IOK 2019-10-17
        $length = strlen($data['paymentDescription']);
        if ($length>99) {
          $this->log(__('The transaction text is too long! We are using a shorter transaction text to allow the transaction text to go through, but please check the \'woo_vipps_transaction_text_shop_id\' filter so that you can use a shorter name for your store', 'woo-vipps'));
          $data['paymentDescription'] = substr($data['paymentDescription'],0,90); // Add some slack if this happens. IOK 2019-10-17
        }

        // Epayment can send the receipt already in the initiate call, so lets do it. IOK 2023-12-23
        if ($attempt['include_receipt']) {
            $receiptdata = $this->get_receipt_data($order);
            if (!empty($receiptdata)) {
                $data['receipt'] = $receiptdata;
            }
        }

        // The 'shipping' setting is to be set if and only if we are using Express Checkout *and* the order does in fact 
        // need shipping. IOK 2025-06-09
        if ($express && $needs_shipping) {
            if ($static_shipping) {
                $data['shipping']['fixedOptions'] = $static_shipping; 
            } else { // dynamic shipping options for express. LP 2025-05-26
                $shippingcallback = $this->gateway->shipping_details_callback_url($authtoken, $orderid);
                $shippingoptions = ['callbackUrl' => $shippingcallback, 'callbackAuthorizationToken' => $authtoken];
                $data['shipping']['dynamicOptions'] = $shippingoptions;
            }
            // Express asks for a shipping destination. Woo can sell to more
            // countries than it ships to. Keep a JSON list after filters remove entries. CDX 2026-12-22
            $countries = array_keys((new WC_Countries())->get_shipping_countries());
            $allowed_countries = apply_filters('woo_vipps_checkout_countries', $countries, $orderid);
            if (is_array($allowed_countries)) {
                $data['shipping']['allowedCountries'] = array_values($allowed_countries);
            }
        }

        if ($data['receipt'] ?? false) {
            // Please note: If expiresAt is added, a receipt must also be added.
            // expiresAt controls how long the customer can approve the request.
            // It does not extend the capture deadline after authorization. CDX 2026-12-22
            // format is RFC 3339 so yyyy-mm-ddTH:i:sZ gmt. 
            // These are for payments that can wait for fullfillment for quite a while, not very well suited for normal Woo stores where stock is
            // an issue. IOK 2023-12-13
            $expiresAt = apply_filters('woo_vipps_payment_expires_at', false, $orderid);
            if ($expiresAt !== false) {
                if (is_string($expiresAt)) {
                    $expiresAt = gmdate('Y-m-d\TH:i:s\Z', strtotime($expiresAt));
                } elseif (is_int($expiresAt) && $expiresAt > time()) {
                    $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $expiresAt);
                } else {
                    $expiresAt = false;
                }
            }
            if ($expiresAt) $data['expiresAt'] = $expiresAt;
        }

        $custom_metadata = apply_filters('woo_vipps_payment_metadata', [], $orderid);
        $data['metadata'] = $this->payment_metadata($orderid, $custom_metadata);

        // terms of sale (+privacy) for express. LP 2026-10-20
        if ($express && 'app' == $this->gateway->get_option('expresscheckout_termscheckbox')) {
                // Terms
                $terms_post_id = wc_terms_and_conditions_page_id();
                $terms_url = $terms_post_id ? get_permalink($terms_post_id) : null;
                if ($terms_url) {
                    $terms_url = apply_filters('woo_vipps_express_terms_app_url', $terms_url, $orderid, $express);
                    $data['merchantLegalLinks'] = [];
                    $data['merchantLegalLinks']['termsOfSaleUrl'] = $terms_url;
                } else {
                    $this->gateway->log(__('The option to show terms and conditions in the customer\'s app is enabled, but there is no terms page published. Set it in WooCommerce advanced settings.', 'woo-vipps'), 'warning');
                }

                // Privacy policy
                $privacy_in_app = apply_filters('woo_vipps_express_show_privacy_in_app', true, $orderid);
                if ($privacy_in_app) {
                    $privacy_url = get_privacy_policy_url();
                    $privacy_url = apply_filters('woo_vipps_express_privacy_app_url', $privacy_url, $orderid, $express);
                    if ($privacy_url) {
                        if (!isset($data['merchantLegalLinks'])) {
                            $data['merchantLegalLinks'] = [];
                        }
                        $data['merchantLegalLinks']['privacyPolicyUrl'] = $privacy_url;
                    } else {
                        $this->gateway->log(__('The option to show privacy policy in the customer\'s app is enabled, but there is no privacy page published. Set it in WordPress privacy settings.', 'woo-vipps'), 'warning');
                    }
                }
        }

        $this->log(sprintf("Initiating %s epayment session for $vippsorderid" . ($express ? ' (express)' : ''), Vipps::CompanyName()), 'debug');
        $data = apply_filters('woo_vipps_epayment_initiate_payment_data', $data);

        // The QR and push flows need no browser redirect. Callers must allow
        // the legacy url field to be false when redirectUrl is absent. CDX 2026-12-22
        $res = $this->http_call($msn,$command,$data,'POST',$headers,'json');

        // Report what the final payload included only after the POST succeeds.
        // The lifecycle saves this with the payment URL. CDX 2026-12-22
        $res['receipt_sent'] = !empty($data['receipt']);

        // Backwards compatibility: Previous API returned this as an URL. We also get a 'reference' back, the Vipps Order Id
        $res['url'] = $res['redirectUrl'] ?? false;
        return $res;
    }


    /**
     * Reserve one of the five ePayment metadata fields for the Woo order ID.
     * Keep the first four valid custom fields in filter order. CDX 2026-12-22
     */
    private function payment_metadata($orderid, $fields) {
        // Store the original orderid as metadata, so we can retrieve it if neccessary IOK 2023-12-21
        $metadata = ['orderid' => $orderid];
        if (!is_array($fields)) return $metadata;

        foreach ($fields as $key => $value) {
            if ($key === 'orderid' || !is_scalar($value)) continue;
            if (strlen($key) > 100 || strlen((string) $value) > 500) {
                $this->log(sprintf(__('Could not add key %1$s to payment metadata of order %2$s - key or value is too long (100, 500 respectively)', 'woo-vipps'), $key, $orderid));
                continue;
            }
            if (count($metadata) >= 5) {
                $this->log(sprintf(__('Could not add all keys to the payment metadata of order %1$s - only 5 items are allowed', 'woo-vipps'), $orderid));
                break;
            }
            $metadata[$key] = $value;
        }
        return $metadata;
    }

    // This is Checkout IOK 2021-06-19
    // Updated for V3 2023-01-09
    /**
     * Create a hosted Checkout session for a partial order. Save its reference,
     * MSN and Woo transaction ID before the request so callbacks can find it.
     * The optional summary also sets the receipt marker before the final filter
     * and POST. Neither write confirms that a session exists. CDX 2026-12-22
     */
    public function initiate_checkout($customerinfo,$order,$returnurl,$authtoken,$idempotency_key=null) {
        $command = 'checkout/v3/session';
        $static_shipping = $order->get_meta('_vipps_static_shipping');
        $needs_shipping = $order->get_meta('_vipps_needs_shipping');

        $msn = $this->get_start_msn($order);
        $subkey = $this->get_key($msn);
        $clientid = $this->get_clientid($msn);
        $secret = $this->get_secret($msn);
        $prefix = $this->get_orderprefix();
        // Don't go on with the order, but don't tell the customer too much. IOK 2018-04-24
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        
        if (!$idempotency_key) $idempotency_key = $order->get_order_key();

        // We will use this to retrieve the orders in the callback, since the prefix can change in the admin interface. IOK 2018-05-03
        // Pad orderid with 0 to the left so the entire vipps-orderid/reference is at least 8 chars long. IOk 2022-04-06
        $orderid = $order->get_id();
        $woovippsid = $prefix . $orderid;
        $len = strlen($woovippsid);
        if ($len < 8) { # max is 50 so that would probably not be an issue
            $padwith =  8  - strlen($prefix);
            $paddedid = str_pad("".$orderid, $padwith, "0", STR_PAD_LEFT);
            $woovippsid = $prefix . $paddedid;
        }
        $vippsorderid =  apply_filters('woo_vipps_orderid', $woovippsid, $prefix, $order);


        $order->update_meta_data('_vipps_prefix',$prefix);
        $order->update_meta_data('_vipps_orderid', $vippsorderid);
        $order->update_meta_data('_vipps_msn', (string) $msn);
        $order->set_transaction_id($vippsorderid); // The Vipps order id is probably the clossest we are getting to a transaction ID IOK 2019-03-04
#        $order->delete_meta_data('_vipps_static_shipping'); // Don't need this any more
        $order->save();

        $headers = $this->get_headers($msn);
        // Required for Checkout
        $headers['client_id'] = $clientid;
        $headers['client_secret'] = $secret;

        $headers['Idempotency-Key'] = $idempotency_key;

        // Object to send.
        $data = array();
        $data['reference'] = $vippsorderid;

        // The string returned is a prefix ending with callback=, for v3 we need to send a complete URL
        // so we just add the callback type here.
        $callback = $this->gateway->payment_callback_url($authtoken,$orderid) . "checkout";
        $fallback = $returnurl;

        $transaction = array();
        $currency = $order->get_currency();
        // Ignore refOrderId - for child-transactions 
        $transaction['reference'] = $vippsorderid;
        $transaction['amount'] = array('value' => round(wc_format_decimal($order->get_total(),'') * 100), 'currency' => $currency);
        $shop_identification = apply_filters('woo_vipps_transaction_text_shop_id', home_url());
        $transactionText =  __('Confirm your order from','woo-vipps') . ' ' . $shop_identification;
        $transaction['paymentDescription'] = apply_filters('woo_vipps_transaction_text', $transactionText, $order);

        // The limit for the transaction text is 100. Ensure we don't go over. Thanks to Marco1970 on wp.org for reporting this. IOK 2019-10-17
        $length = strlen($transaction['paymentDescription']);
        if ($length>99) {
          $this->log(__('The transaction text is too long! We are using a shorter transaction text to allow the transaction text to go through, but please check the \'woo_vipps_transaction_text_shop_id\' filter so that you can use a shorter name for your store', 'woo-vipps'));
          $transaction['paymentDescription'] = substr($transaction['paymentDescription'],0,90); // Add some slack if this happens. IOK 2019-10-17
        }


        // Hosted Checkout follows the eCom v2 convention of passing the
        // reference in the callback URL. VippsExpressShipping reads it from
        // the callback query parameter. Express sends it in JSON. CDX 2026-12-22
        $shippingcallback = $this->gateway->shipping_details_callback_url($authtoken, $orderid);
        $shippingcallback .= "/v3/checkout/" . $vippsorderid . "/shippingDetails";
        $gw = $this->gateway;
        if ($needs_shipping) {
            $logistics = array();
            if ($static_shipping) {
                $logistics['fixedOptions'] = $static_shipping["shippingDetails"]; 
                unset($logistics['dynamicOptionsCallback']);
            } else {
                $logistics['dynamicOptionsCallback'] = $shippingcallback;
            }

            // Add integration data if present
            $integrations = array();
            if ($gw->get_option('vcs_porterbuddy') == 'yes') {
               $porterbuddy = array();
               $porterbuddy['publicToken'] = $gw->get_option('vcs_porterbuddy_publicToken');
               $porterbuddy['apiKey'] = $gw->get_option('vcs_porterbuddy_apiKey');
               $origin = array();
               $origin['name'] = get_bloginfo('name');
               $origin['phoneNumber'] =  $gw->get_option('vcs_porterbuddy_phoneNumber');
               $origin['email'] = get_option('admin_email');
               $address = array();
               $address['streetAddress'] = join(", ", [WC()->countries->get_base_address(), WC()->countries->get_base_address_2()]);
               $address['postalCode'] = WC()->countries->get_base_postcode();
               $address['city'] = WC()->countries->get_base_city();
               $address['country'] = WC()->countries->get_base_country();
               $origin['address'] = $address;
               $porterbuddy['origin'] = apply_filters('woo_vipps_porterbuddy_origin', $origin);
               $integrations['porterbuddy'] = $porterbuddy;
            }

            if ($gw->get_option('vcs_helthjem') == 'yes') {
               $helthjem = array();
               $helthjem['username'] = $gw->get_option('vcs_helthjem_username');
               $helthjem['password'] = $gw->get_option('vcs_helthjem_password');
               $helthjem['shopId'] = $gw->get_option('vcs_helthjem_shopId');
               $integrations['helthjem'] = $helthjem;
            }
            if (!empty($integrations))  {
                // 'logistics.integrations' deprecated in Checkout: https://developer.vippsmobilepay.com/api/checkout/#tag/Session/paths/~1checkout~1v3~1session/post. LP 2025-07-10
               $logistics['integrations'] = $integrations; 
            }
            $data['logistics'] = $logistics;
        }

        // IOK 2025-03-26 currenlty only legal value
        $data['type'] = "PAYMENT";

        if (!empty($customerinfo)) {
            $data['prefillCustomer'] = $customerinfo;
        }

        // A missing Woo helper stops setup. A missing terms page only logs
        // a warning and leaves its URL out of the request. CDX 2026-12-22
        if (! function_exists("wc_terms_and_conditions_page_id")) {
            $msg = sprintf(__('You need a newer version of WooCommerce to use %1$s!', 'woo-vipps'), Vipps::CheckoutName());
            $this->log($msg, 'error');;
            throw new Exception($msg);
        }
        $termsAndConditionsUrl = get_permalink(wc_terms_and_conditions_page_id());
        $data['merchantInfo'] = array('callbackAuthorizationToken'=>$authtoken, 'callbackUrl'=>$callback, 'returnUrl'=>$fallback);
        if (!empty($termsAndConditionsUrl)) {
            $data['merchantInfo']['termsAndConditionsUrl'] = $termsAndConditionsUrl; 
        } else {
            $this->log(sprintf(__('Your site does not have a Terms and Conditions page defined - starting %1$s anyway, but this should be defined', 'woo-vipps'), Vipps::CheckoutName()));
        }

        // From v3: Certain data moved to a 'configuration' field
        $configuration = [];
        $configuration['elements'] = "Full";
        $configuration['customerInteraction'] = apply_filters('woo_vipps_checkout_customerInteraction', 'CUSTOMER_NOT_PRESENT', $orderid);
        $configuration['userFlow'] = "WEB_REDIRECT"; // Change to NATIVE_REDIRECT for apps in below filter
        // Hosted Checkout can request consent to share email and the OpenID
        // subject identifier (sub) for login integrations. CDX 2026-12-22
        $configuration['requireUserInfo'] = (bool) apply_filters('woo_vipps_checkout_requireUserInfo', $gw->get_option('requireUserInfo_checkout') == 'yes' , $orderid);


        // IOK 2023-12-22 and we can add an order summary, so do so by default
        $summarize = apply_filters('woo_vipps_checkout_show_order_summary', true, $order);
        if ($summarize) {
            $ordersummary = $this->checkout_order_summary($order);
            if (!empty($ordersummary)) {
                $transaction['orderSummary'] = $ordersummary;
                $configuration['showOrderSummary'] = true;

                // Currently, for checkout, *this counts as a receipt*, even though it lacks shipping.
                // (As of 2025-03-20, not a bug, but it may be one when modifying the order )
                $order->update_meta_data('_vipps_receipt_sent', true);
                $order->save();

            }
        }
 
        // ISO-3166 Alpha 2 country list
        $countries = array_keys((new WC_Countries())->get_allowed_countries());
        $allowed_countries = apply_filters('woo_vipps_checkout_countries', $countries, $orderid);
        if ($allowed_countries) {
            $configuration['countries'] = ['supported' => $allowed_countries ];
        } else {
       
        }

        // External payment methods IOK 2024-05-13 
        // Should return a map from other_method => ['gw'=>'gateway key or any or empty string]
        $other_payment_methods = apply_filters('woo_vipps_checkout_external_payment_methods', VippsCheckout::instance()->external_payment_methods(), $order);
        if (!empty($other_payment_methods)) {
            $others = [];
            $cb = wp_create_nonce('vipps_gw_' . $orderid);
            foreach ($other_payment_methods as $methodkey => $methoddata) {
                $chooseanother = ['action'=>'vipps_gw', 'o'=>$orderid];
                $chooseanother['cb'] = $cb;
                $chooseanother['gw'] = ($methoddata['gw'] ?? "");
                $others[] = ['paymentMethod' => $methodkey, 'redirectUrl'=> add_query_arg($chooseanother,admin_url("admin-post.php")) ];
            }
            if (!empty($others)) {
                $configuration['externalPaymentMethods'] =  $others;
            }
        }

        // Custom consent checkbox, for integration with Mailchimp etc . 
        $customconsenttext = apply_filters('woo_vipps_checkout_consent_query', "");
        $customconsentrequired = apply_filters('woo_vipps_checkout_consent_required', false);
        if ($customconsenttext) {
            $customconsent = [];
            $customconsent['text'] = $customconsenttext;
            $customconsent['required'] = $customconsentrequired;
            $configuration['customConsent']  = $customconsent;
        }

        if (!$needs_shipping) {
            $nocontacts = (bool) ($this->gateway->get_option('noContactFields') == 'yes');
            $noaddress = (bool) ($this->gateway->get_option('noAddressFields') == 'yes');
            if ($noaddress) {
                $configuration['elements'] = "PaymentAndContactInfo";
            }
//          AddressFields cannot be enabled while ContactFields is disabled
            if ($noaddress && $nocontacts) {
                $configuration['elements'] = "PaymentOnly";
            }
        }
        $data['configuration'] = $configuration;
        $data['transaction'] = $transaction;

        $data = apply_filters('woo_vipps_initiate_checkout_data', $data);

        $this->log("Initiating Checkout session for $vippsorderid", 'debug');
        $res = $this->http_call($msn,$command,$data,'POST',$headers,'json'); 
        return $res;
    }

    /**
     * Keep the hosted Checkout v3 summary format for session creation and
     * updates. Checkout still uses terminalId and accepts giftCardAmount.
     * See refactor/docs/checkout.yaml, OrderBottomLine. CDX 2026-12-22
     */
    private function checkout_order_summary($order) {
        $summary = $this->get_receipt_data($order);
        if (!$summary) return [];

        $bottomline = $summary['bottomLine'];
        $bottomline['giftCardAmount'] = $bottomline['paymentSources']['giftCard'];
        $bottomline['terminalId'] = $bottomline['posId'];
        unset($bottomline['paymentSources'], $bottomline['posId']);

        // This summary previews an order the shopper can still change.
        // Leave the receipt number out of the preview. CDX 2026-12-22
        unset($bottomline['receiptNumber']);
        $summary['orderBottomLine'] = $bottomline;
        unset($summary['bottomLine']);
        return $summary;
    }

    // If an order materially changes, we need to call this to change the sum total and order description at Vipps. IOK 2025-04-11
    public function checkout_modify_session($order, $updated_shipping=null) {
        $command = 'checkout/v3/session';
        $msn = $this->get_payment_msn($order);
        $subkey = $this->get_key($msn);
        $clientid = $this->get_clientid($msn);
        $secret = $this->get_secret($msn);

        $orderid = $order->get_id();
        $vippsorderid = $order->get_meta('_vipps_orderid');
        $reference = $vippsorderid;

        $headers = $this->get_headers($msn);
        // Required for Checkout
        $headers['client_id'] = $clientid;
        $headers['client_secret'] = $secret;

        // Transaction: amount,  description, orderSummary for modify.
        $transaction = array();
        $currency = $order->get_currency();

        $total = round(wc_format_decimal($order->get_total(),'') * 100);
        if ($total < 100)  $total = 100; // Vipps requires all orders to be at least this large IOK 2025-05-14

        $transaction['amount'] = array('value' => $total, 'currency' => $currency);
        $shop_identification = apply_filters('woo_vipps_transaction_text_shop_id', home_url());
        $transactionText =  __('Confirm your order from','woo-vipps') . ' ' . $shop_identification;
        $transaction['paymentDescription'] = apply_filters('woo_vipps_transaction_text', $transactionText, $order);
        $summarize = apply_filters('woo_vipps_checkout_show_order_summary', true, $order);
        if ($summarize) {
            $ordersummary = $this->checkout_order_summary($order);
            if (!empty($ordersummary)) {
                $transaction['orderSummary'] = $ordersummary;
            }
        }
        $data = ['transaction'=>$transaction];
        // Probably mostly because free shipping has been added or removed using coupons. IOK 2025-09-12
        if ($updated_shipping) {
           $data['logisticOptions'] = $updated_shipping;
        }
        $res = $this->http_call($msn,$command . "/" . urlencode($reference),$data,'PATCH',$headers,'json'); 
        return $res;
    }
    public function checkout_expire_session($order) {
        $msn = $this->get_payment_msn($order);
        $clientid = $this->get_clientid($msn);
        $secret = $this->get_secret($msn);
        $vippsorderid = $order->get_meta('_vipps_orderid');
        $reference = $vippsorderid;
        $command = "checkout/v3/session/$reference/expire";

        $headers = $this->get_headers($msn);
        // Required for Checkout
        $headers['client_id'] = $clientid;
        $headers['client_secret'] = $secret;

        $res = $this->http_call($msn, $command, [], 'POST', $headers, 'json'); 
        return $res;
    }

    /**
     * Read the hosted session. Return EXPIRED for SessionExpired or HTTP 404.
     * ERROR means the lookup failed and the session state is unknown.
     * Merchant and token lookup happen before the try block and can throw.
     * CDX 2026-12-22
     */
    public function checkout_get_session_info($order) {
        $command = 'checkout/v3/session';
        $vippsid = $order->get_meta('_vipps_orderid');
        $command .= "/" . $vippsid;

        $msn = $this->get_payment_msn($order);
        $headers = $this->get_headers($msn);
        $clientid = $this->get_clientid($msn);
        $secret = $this->get_secret($msn);

        $headers = $this->get_headers($msn);
        // Required for checkout
        $headers['client_id'] = $clientid;
        $headers['client_secret'] = $secret;
        $data = [];

        $res = "ERROR";
        try {
            $res = $this->http_call($msn,$command,$data,'GET',$headers,'json'); 
            if (($res['sessionState'] ?? "") == 'SessionExpired') {
                return 'EXPIRED';
            }
        } catch (VippsAPIException $e) {
            if ($e->responsecode == 404) {
                return 'EXPIRED';
            } else {
                $this->log(sprintf(__("Error polling status - error message %1\$s", 'woo-vipps'), $e->getMessage()));
                return 'ERROR';
            }
        } catch (Exception $e) {
            $this->log(sprintf(__("Error polling status - error message %1\$s", 'woo-vipps'), $e->getMessage()));
            return 'ERROR';
        }
        return $res;
    }


    // Cancel a reserved but not captured payment IOK 2018-05-07
    // Once capture is finished, release the entire unused reservation.
    // No amount is sent. Money already captured requires a refund.
    // See payment/operations/README.md. CDX 2026-12-22
    public function epayment_cancel_payment($order,$requestid=1) {
        $orderid = $order->get_meta('_vipps_orderid');
        $command = 'epayment/v1/payments/'.$orderid.'/cancel';
        $msn = $this->get_payment_msn($order);
        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }

        $headers = $this->get_headers($msn);
        $headers['Idempotency-Key'] = $requestid;

        // The only current allowed argument is "cancelTransactionOnly" which will, if true, only cancel
        // non-authorized transactions. We don't need that, but we have to send *something* or we get type errors. IOK 2024-11-25
        $data = array('cancelTransactionOnly' => false); 
     
        $res = $this->http_call($msn,$command,$data,'POST',$headers,'json'); 
        return $res;
    }

    // Capture (a part of) reserved but not captured payment IOK 2018-05-07
    // The caller supplies minor units. A successful response can precede
    // settlement and carries no updated balances. See the gateway's
    // capture_payment() for the local accounting update. CDX 2026-12-22
    public function epayment_capture_payment($order, $amount, $requestid=1) {
        $orderid = $order->get_meta('_vipps_orderid');
        $command = 'epayment/v1/payments/'.$orderid.'/capture';
        $msn = $this->get_payment_msn($order);
        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }

        $headers = $this->get_headers($msn);
        $headers['Idempotency-Key'] = $requestid;
        
        $modificationAmount = round($amount);
        $modificationCurrency = $order->get_currency();

        $data = array();
        $data['modificationAmount'] =  array('value'=>$modificationAmount, 'currency'=>$modificationCurrency);

        $res = $this->http_call($msn,$command,$data,'POST',$headers,'json'); 
        return $res;
    }

    // Refund (a part of) captured payment IOK 2018-05-07
    /**
     * Refund a positive number of minor units against the captured payment.
     * Reject old calls that specify major units. PHP would silently ignore a
     * fourth argument if we simply removed $cents. CDX 2026-12-22
     */
    public function epayment_refund_payment($order, $requestid, $amount, $cents = true) {
        if (!$cents || !is_int($amount) || $amount <= 0) {
            throw new InvalidArgumentException('Expected a positive integer refund amount in minor units.');
        }
        $orderid = $order->get_meta('_vipps_orderid');
        $command = 'epayment/v1/payments/'.$orderid.'/refund';
        $msn = $this->get_payment_msn($order);
        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }

        $headers = $this->get_headers($msn);
        $headers['Idempotency-Key'] = $requestid;
        $data = ['modificationAmount' => ['value' => $amount, 'currency' => $order->get_currency()]];
        return $this->http_call($msn, $command, $data, 'POST', $headers, 'json');
    }

    /**
     * Fetch the current payment snapshot. A Woo order supplies its reference
     * and recorded MSN. A webhook can supply the reference and verified MSN
     * directly before the Woo order has been located. CDX 2026-12-22
     */
    public function epayment_get_payment ($order, $msn='') {
        if (is_a($order, 'WC_Order')) {
            $msn = $this->get_payment_msn($order, $msn);
            $orderid = $order->get_meta('_vipps_orderid');
        } else {
            $orderid = $order;
        }
        $command = 'epayment/v1/payments/'.$orderid;

        if (!$msn) {
            $msn = $this->get_merchant_serial();
        }

        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        $headers = $this->get_headers($msn);

        $data = array();

        $res = $this->http_call($msn,$command,$data,'GET',$headers);
        return $res;
    }

    // Fetch the event history for diagnostics. Use epayment_get_payment()
    // for the current state and aggregate amounts. CDX 2026-12-22
    public function epayment_get_payment_log ($order) {
        $orderid = $order->get_meta('_vipps_orderid');
        $command = 'epayment/v1/payments/'.$orderid . "/events";

        $msn = $this->get_payment_msn($order);
        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        $headers = $this->get_headers($msn);

        $data = array();

        $res = $this->http_call($msn,$command,$data,'GET',$headers);
        return $res;
    }

    /**
     * Look up a subject identifier (sub) using the current merchant account.
     * Originally Express orders without shipping used profile scope to get
     * a sub and needed this separate lookup for contact details. IOK noted
     * on 2026-08-18 that the lookup was no longer necessary.
     *
     * Express now reads userDetails from ePayment. Keep this entry point for
     * integrations that need UserInfo directly. Its address fields differ
     * from ePayment and hosted Checkout. CDX 2026-12-22
     */
    public function get_userinfo($sub) {
        $command = "vipps-userinfo-api/userinfo" . "/" . $sub;
        $msn = $this->get_merchant_serial();
        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        $headers = $this->get_headers($msn);
        
        $data = array();
        
        $res = $this->http_call($msn,$command,$data,'GET',$headers);
        return $res;
    }


    // Merchant redirects (introduced 2022-04-13) have a stable ID. Look up
    // the destination by ID before changing it. The Accept header selects
    // the target URL or an image representation. CDX 2026-12-22
    public function get_merchant_redirect_qr_entry ($id,$accept="text/targetUrl") {
        return $this->call_qr_merchant_redirect("GET", $id, null, $accept);
    }
    public function get_all_merchant_redirect_qr () {
        return $this->call_qr_merchant_redirect("GET", "", null, "text/targetUrl");
    }
    public function create_merchant_redirect_qr ($id,$url){
        $action = "POST";
        return $this->call_qr_merchant_redirect($action, $id, $url);
    }
    public function update_merchant_redirect_qr ($id, $url) {
        $action = "PUT";
        return $this->call_qr_merchant_redirect($action, $id, $url);
    }
    public function delete_merchant_redirect_qr ($id) {
        $action = "DELETE";
        return $this->call_qr_merchant_redirect($action, $id);
    }
    private function call_qr_merchant_redirect($action, $id, $url=null, $accept='image/svg+xml') {
        $command = 'qr/v1/merchant-redirect/';
        if ($action != "POST") $command .= $id;
        $msn = $this->get_merchant_serial();
        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        $headers = $this->get_headers($msn);
        $headers['Accept'] = $accept;

        $data = array();
        if ($id)  $data['id']  = $id;
        if ($url) $data['redirectUrl'] = $url;

        $res = $this->http_call($msn,$command,$data,$action,$headers, 'json');

        return $res;
    }

    // Download the QR image using the provider URL returned after creation
    // or update. The original integration allowed one hour to fetch it, so
    // the admin controller downloads it immediately. CDX 2026-12-22
    public function get_merchant_redirect_qr ($url, $accept = "image/svg+xml") {
        $msn= $this->get_merchant_serial();
        $subkey = $this->get_key($msn);
        if (!$subkey) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        if (!$msn) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
            $this->log(__('The Vipps gateway is not correctly configured.','woo-vipps'),'error');
        }
        $headers = $this->get_headers($msn);
        $headers['Accept'] = $accept;

        $res = $this->http_call($msn, $url,[],'GET',$headers);
        return $res;
    }

    /**
     * Send one request via WordPress. Resolve relative paths against this
     * MSN's API server. The QR image download supplies an absolute URL.
     * A transport error leaves the outcome unknown. The workflow that knows
     * the reference and request ID decides how to recover. CDX 2026-12-22
     */
    private function http_call($msn,$command,$data,$verb='GET',$headers=null,$encoding='url'){
        $url = "";
        if (preg_match("/^http/i", $command)) {
            $url = $command;
        } else {
            $server=$this->gateway->apiurl($msn);
            $url = $server . "/" . $command; 
        }

        if (!$headers) $headers=array();
        $date = gmdate('c');
        $data_encoded = '';
        if ($encoding == 'url' || $verb == 'GET') {
            $data_encoded = http_build_query($data);
        } else {
            $data_encoded = json_encode($data, JSON_THROW_ON_ERROR);
        }
        $data_len = strlen ($data_encoded);
        $http_response_header = null;

        $headers['Connection'] = 'close';
        if ($verb=='POST' || $verb == 'PATCH' || $verb == 'PUT') {
            $headers['Content-length'] = $data_len;
            if ($encoding == 'url') {
                $headers['Content-type'] = 'application/x-www-form-urlencoded';
            } else {
                $headers['Content-type'] = 'application/json';
            }
        }
        $args = array();
        $args['method'] = $verb;
        $args['headers'] = $headers;
        if ($verb == 'POST' || $verb == 'PATCH' || $verb == 'PUT') {
            $args['body'] = $data_encoded;
        }
        if ($verb == 'GET' && $data_encoded) {
            $url .= "?$data_encoded";
        }

        $return = wp_remote_request($url,$args);
        if (is_wp_error($return)) {
            // WordPress received no usable HTTP response. Keep its diagnostic
            // (for example, a timeout caused by an outbound firewall rule).
            // We cannot tell whether Vipps processed the request. CDX 2026-12-22
            throw new TemporaryVippsAPIException("MSN $msn " . $return->get_error_message());
        }

        $content = null;
        $response = wp_remote_retrieve_response_code($return);
        $message =  wp_remote_retrieve_response_message($return);

        $headers = wp_remote_retrieve_headers($return);
        $headers['status'] = "$response $message";
        $contenttext = wp_remote_retrieve_body($return);

        if ($contenttext) {
            $content = @json_decode($contenttext,true);
            // Assume we always get json, except for when we don't. IOK 2022-04-22.
            // The QR controller reads raw SVG from message. Plain text errors
            // use the same wrapper for the exception message. CDX 2026-12-22
            if (!$content && !empty($contenttext) && !preg_match("!json!i", $headers['content-type'])){
                $content = array('message' => $contenttext);
            }
        }

        // Parse the result, converting it to exceptions if neccessary. IOK 2018-05-11
        return $this->handle_http_response($msn, $response,$headers,$content);
    }

    // Convert HTTP failures to exceptions. IOK 2018-05-11
    // An absent HTTP status is a failure. A successful request can have
    // an empty body, in which case the caller receives null. CDX 2026-12-22
    private function handle_http_response ($msn, $response, $headers, $content) {
        // A missing status gives no evidence that the request succeeded
        // or failed at Vipps. IOK 2018-04-24, clarified CDX 2026-12-22
        if (!$response) {
            $msg = __('No response from Vipps', 'woo-vipps');
            throw new TemporaryVippsAPIException($msg);
        }

        // Good result!
        if ($response < 300) {
            return $content; 
        }

        // Now errorhandling. Default to use just the error header IOK 2018-05-11
        $msg = "MSN $msn " .  $headers['status'] . " ";

        // Sometimes we get one type of error, sometimes another, depending on which layer explodes. IOK 2018-04-24
        if ($content) {
            // A JSON string decodes to a PHP string. CDX 2026-12-22
            if (is_string($content)) {
                $msg .= " " . $content;
            // From initiate payment, at least some times. IOK 2018-06-18
            } elseif (isset($content['message'])) {
                $msg .= " " . $content['message'];
            // From the receipt api
            } elseif (isset($content['detail'])) {
                $msg .= (isset($content['title'])) ?  (" " . $content['title']) : "";
                $msg .= ": " .  $content['detail'];
                if (isset($content['extraDetails'])) {
                  $msg .= "Extra details: " . print_r($content['extraDetails'], true);
                }
            } elseif (isset($content['errors'])) {
                $msg .= print_r($content['errors'], true);
            } elseif (isset($content['error'])) {
                // This seems to be only for the Access Token, which is a separate application IOK 2018-05-11
                $msg .= $content['error'];
            } elseif (isset($content['ResponseInfo'])) {
                // This seems to be an error in the API layer. The error is in this elements' ResponseMessage
                $msg .= $response  . ' ' .  $content['ResponseInfo']['ResponseMessage'];
            } elseif (isset($content['errorInfo'])) {
                $msg .= $response  . ' ' .  $content['errorInfo']['errorMessage'];
            } elseif (isset($content['type'])) {
                // The epayment API, version 1
                $msg .= $content['title'];
                if (isset($content['detail'])) $msg .= " - " . $content['detail'];
                if (isset($content['extraDetails'])) $msg .= " - " . print_r($content['extraDetails'], true);
            } else {
                // Collect messages from list-shaped error responses. CDX 2026-12-22
                $msg .= '';
                if (is_array($content)) {
                    foreach($content as $entry) {
                        if (is_string($entry)) {
                            // Since August 2023 some error lists contain plain messages
                            // instead of objects with an errorMessage field. CDX 2026-12-22
                            $msg .= $entry . "\n";
                        } elseif (is_array($entry)) {
                            $msg .= $response  . ' ' .   @$entry['errorMessage'] . "\n";
                        } else {
                            $msg = $response . " " .  print_r($content, true);
                        }
                    }
                } else {
                    // For other scalar bodies this fallback repeats the status message. CDX 2026-12-22
                    $msg .=  print_r($msg, true);
                }
            }
        }

        // Treat 502 as temporary, historically associated with a busy Vipps
        // service (IOK 2018-05-11). A 409 means a conflict in the operation
        // being attempted, which can also be an image upload. CDX 2026-12-22
        if (intval($response) == 502) {
            $exception = new TemporaryVippsAPIException($msg);
        } else if (intval($response) == 409) {
            $exception = new VippsAPIDuplicateOrderId($msg);
        } else {
            $exception = new VippsApiException($msg);
        }

        $exception->responsecode = intval($response);
        throw $exception;
    }

}
