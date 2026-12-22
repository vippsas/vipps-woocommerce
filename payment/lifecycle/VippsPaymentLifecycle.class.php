<?php

defined('ABSPATH') || exit;

    /**
     * Manage one-time Vipps payment attempts from initiation until WooCommerce
     * has handled the outcome. One Woo order can have several attempts, each
     * with its own Vipps reference. Decide whether to resume an existing payment,
     * recover an authorization or start a new attempt.
     *
     * Normally the shopper returns and we poll Vipps. A delayed callback worker
     * and a periodic job provide two successive failsafes. Express and hosted
     * Checkout may need to populate a partial order before Woo can complete payment.
     *
     * See payment/lifecycle/README.md for the flow and debugging guide.
     * See payment/operations/README.md for capture, refunds and release of funds.
     * CDX 2026-12-17
     */
final class VippsPaymentLifecycle {

    /**
     * Start or resume payment for a Woo order. Return the redirect to the caller
     * or an empty array when payment cannot proceed. A successful redirect can
     * lead back to the store if Vipps already authorized an earlier attempt.
     *
     * Hold the order lock across the lookup and creation request so a second
     * click can reuse the first result. IOK 2018-04-20, CDX 2026-12-17
     */
    public static function process_payment(WC_Gateway_Vipps $gateway, $order_id) {
        global $woocommerce, $Vipps;
        if (!$order_id) return [];

        do_action('woo_vipps_before_process_payment',$order_id);

        // Allow a second click up to five seconds to see the first result. CDX 2026-12-17
        $lock = $gateway::lockOrder($order_id, 10, 5000);
        if (!$lock) {
            $msg = sprintf(__('Cannot get order lock in process_payment for order %1$d after 5 seconds. Please contact the developers', 'woo-vipps'), $order_id);
            $gateway->log($msg, 'error');
            wc_add_notice( __('Unable to start payment right now. Please try again shortly.', 'woo-vipps'), 'error');
            return [];
        }
        try {
            $phone = '';
            if (isset($_POST['vippsphone'])) {
                $phone = trim(sanitize_text_field($_POST['vippsphone']));
            }
            if (!$phone && isset($_POST['billing_phone'])) {
                $phone = trim(sanitize_text_field($_POST['billing_phone']));
            }

            // Express may have the phone number only on the Woo customer. CDX 2026-12-17
            // thanks to sOndre @ github for reporting , https://github.com/vippsas/vipps-woocommerce/issues/22
            if (!$phone && WC()->customer) {
                $phone = WC()->customer->get_billing_phone();
            }

            // The phone number became optional in API v2. CDX 2026-12-17
            if (false && !$phone) {
                wc_add_notice(sprintf(__('You need to enter your phone number to pay with %1$s','woo-vipps'), $gateway->get_payment_method_name()) ,'error');
                return [];
            }

            $content = null;
            $order = wc_get_order($order_id);

            // Check again under the lock. Another request may already have finished. IOK 2022-04-21, CDX 2026-12-17
            if (! $order->has_status(['pending', 'failed'])) {
                $gateway->log(sprintf(__("Trying to start order %1\$s with status %2\$s - only 'pending' and 'failed' are allowed, so this will fail", 'woo-vipps'), $order_id, $order->get_status()));
                wc_add_notice(sprintf(__('This order cannot be paid with %1$s - please try another payment method or try again later', 'woo-vipps'), $gateway->get_payment_method_name()), 'error');
                return [];
            }

            // Do this under the order lock, before reusing a URL, changing the
            // order or asking Vipps to create another payment. CDX 2026-12-16
            if (self::payment_prevents_restart($order)) {
                $gateway->log("Refusing to restart payment for previously paid or completed order " . $order_id, 'warning');
                wc_add_notice(__('Payment cannot be restarted for this order. Please contact the store.', 'woo-vipps'), 'error');
                return [];
            }

            $attempt_result = self::resolve_existing_attempt($gateway, $order, $order_id, $Vipps);
            if ($attempt_result !== null) {
                return $attempt_result;
            }

            // Only a new attempt needs the currently selected merchant. CDX 2026-12-15
            $msn = $gateway->api->get_start_msn($order);

            // Do a quick check for correct setup first - this is the most critical point IOK 2018-05-11
            try {
                $at = $gateway->api->get_access_token($msn);
            } catch (Exception $e) {
                $gateway->log(sprintf(__('Could not get access token when initiating %1$s payment for order id:','woo-vipps'), $gateway->get_payment_method_name()) . $order_id .":\n" . $e->getMessage(), 'error');
                wc_add_notice(sprintf(__('Unfortunately, the %1$s payment method is currently unavailable. Please choose another method.','woo-vipps'), $gateway->get_payment_method_name()),'error');
                return [];
            }

            // Save the session for shipping quotes on partial orders. Hosted Checkout saves it at session start. CDX 2026-12-15
            if ($order->get_meta('_vipps_express_checkout') && !VippsExpress::is_order_populated($order)) {
                $gateway->save_session_in_order($order);
            }
            $returnurl= $Vipps->payment_return_url();

            try {
                if ($order->get_status() == 'failed') {
                    $order->set_status('pending', __('Setting order status to pending to start payment', 'woo-vipps'));
                }

                $content = self::initiate_payment_attempt($gateway, $order, $msn, $phone, $returnurl);
                $url = $content['url'];
                $vippstamp = time();

                // Ensure we only check the status by ajax of our own orders. IOK 2018-05-03
                $sessionorders= WC()->session->get('_vipps_session_orders');
                $sessionorders[$order_id] = 1;
                WC()->session->set('_vipps_session_orders',$sessionorders);

                // Store the "session URL" for restarts of the order in the same session context. IOK 2022-11-02
                $order->update_meta_data('_vipps_init_timestamp',$vippstamp);
                $order->update_meta_data('_vipps_orderurl', $url);

                $order->update_meta_data('_vipps_status', 'CREATED');
                $order->delete_meta_data('_vipps_attempt_finalized');
                $order->delete_meta_data('_vipps_recovery_session');

                $name = $gateway->get_payment_method_name();
                $order->add_order_note(sprintf(__('%1$s payment initiated','woo-vipps'), $name));
                $order->add_order_note(sprintf(__('Awaiting %1$s payment confirmation','woo-vipps'),$name));

                $order->save();
                do_action('woo_vipps_before_redirect_to_vipps',$order_id);

                // Return the URL to Woo. The checkout integration handles navigation. CDX 2026-12-17
                return array('result'=>'success','redirect'=>$url);

            } catch (TemporaryVippsApiException $e) {
                $gateway->log(sprintf(__('Could not initiate %1$s payment','woo-vipps'), $gateway->get_payment_method_name()) . ' ' . $e->getMessage(), 'error');
                wc_add_notice(sprintf(__('Unfortunately, the %1$s payment method is temporarily unavailable. Please wait or choose another method.','woo-vipps'), $gateway->get_payment_method_name()),'error');
                return [];
            } catch (VippsAPIDuplicateOrderId $e) {
                // Try re-getting the order -- if timestamp is fresh and we have a session URL just return it. This would mean some kind of doubleclick that
                // defeated the idempotency check. IOK 2026-11-13
                $order = wc_get_order($order_id);
                $oldurl = $order->get_meta('_vipps_orderurl');
                $previous = intval($order->get_meta('_vipps_init_timestamp'));
                $recent = ($previous > (time() - 10));
                if ($recent && $oldurl) {
                    $order->add_order_note(sprintf(__('%1$s payment restarted','woo-vipps'), $gateway->get_payment_method_name()));
                    return array('result'=>'success','redirect'=>$oldurl);
                }
                // If not, we have actual duplicate order ids, which is bad and should be logged especially. IOK 2026-11-13
                do_action('woo_vipps_duplicate_order_id', $order);
                $gateway->log(sprintf(__("Duplicate Order ID! Please report this to support@wp-hosting.no together with as much info about the order as possible. Express: %1\$s Status: %2\$s User agent: %3\$s", 'woo-vipps'), $order->get_meta('_vipps_express_checkout'), $order->get_status(), $order->get_customer_user_agent()), 'error');
                $order->update_status('cancelled', __('Cannot restart order with same order ID: Must cancel', 'woo-vipps'));
                $gateway->log(sprintf(__('Could not initiate %1$s payment','woo-vipps'), $gateway->get_payment_method_name()) . ' ' . $e->getMessage(), 'error');
                wc_add_notice(sprintf(__('Unfortunately, the %1$s payment method is currently unavailable. Please choose another method.','woo-vipps'), $gateway->get_payment_method_name()),'error');
                return [];
            } catch (Exception $e) {
                $gateway->log(sprintf(__('Could not initiate %1$s payment','woo-vipps'), $gateway->get_payment_method_name()) . ' ' . $e->getMessage(), 'error');
                wc_add_notice(sprintf(__('Unfortunately, the %1$s payment method is currently unavailable. Please choose another method.','woo-vipps'), $gateway->get_payment_method_name()),'error');
                return [];
            }
        } catch (VippsAPIConfigurationException $e) {
            // Keep the original attempt intact on missing credentials or an environment change. CDX 2026-12-15
            $gateway->log($e->getMessage(), 'error');
            wc_add_notice(__('Unable to start payment right now. Please try again shortly.', 'woo-vipps'), 'error');
            return [];
        } finally {
            $gateway::unlockOrder($lock);
        }
    }

    /**
     * Keep the reference, payment URL and both authentication tokens together.
     * A new reference can be recovered by polling after a timeout, so its tokens
     * must already be saved. A failed POST for the same reference must leave
     * the existing payment's tokens usable. CDX 2026-12-22
     */
    private static function initiate_payment_attempt($gateway, $order, $msn, $phone, $returnurl) {
        $order_id = $order->get_id();
        $authtoken = $gateway->generate_authtoken();

        // IOK 2019-11-19 We have to do this because even though we actually store the order ID in the
        // session, we can a) be redirected to another browser than the one with
        // the session, and b) some plugins wipe the session for guest purchases.
        // So we might need to restore (enough of the) session to get to the thank you page, even if the session is gone
        // or in another castle.
        // IOK 2023-01-23 store the limited session in the order instead and separated it from the authtoken
        // IOK 2026-12-02 Now replaces the _vipps_pending_order entirely
        $limited_session = $gateway->generate_authtoken();
        $returnurl = add_query_arg('ls',$limited_session,$returnurl);
        $returnurl = add_query_arg('id', $order_id, $returnurl);

        $previous_reference = $order->get_meta('_vipps_orderid');
        $attempt = self::prepare_payment_attempt($gateway, $order, $msn);
        $attempt['phone'] = $phone;
        $attempt['return_url'] = $returnurl;
        $attempt['callback_token'] = $authtoken;

        $new_reference = $previous_reference !== $attempt['reference'];
        if ($new_reference) {
            // Each payment reference has its own receipt. CDX 2026-12-22
            $order->delete_meta_data('_vipps_receipt_sent');
            $order->delete_meta_data('_vipps_orderurl');
            $order->delete_meta_data('_vipps_recovery_session');
            self::set_attempt_tokens($order, $authtoken, $limited_session);

            // A callback for the previous reference tells us nothing about delivery
            // for this attempt. Keep the receipt time if we reuse the reference. CDX 2026-12-17
            $order->delete_meta_data('_vipps_callback_received_at');
            $order->delete_meta_data('_vipps_periodic_check_started');
        }
        $order->save();

        // Vipps receipts cannot be replaced. When the customer chooses shipping
        // in the app, wait until payment_complete_at_shutdown() can include the
        // selected shipping line and its tax in the receipt. CDX 2026-12-22
        $awaiting_shipping = $order->get_meta('_vipps_express_checkout') && $order->get_meta('_vipps_needs_shipping');
        $attempt['include_receipt'] = !$awaiting_shipping && $gateway->should_send_receipt($order);
        $content = $gateway->api->epayment_initiate_payment($order, $attempt);
        if ($content['receipt_sent']) {
            $order->update_meta_data('_vipps_receipt_sent', true);
        }
        if (!$new_reference) {
            // process_payment saves these with the returned URL. CDX 2026-12-22
            self::set_attempt_tokens($order, $authtoken, $limited_session);
        }
        return $content;
    }

    private static function set_attempt_tokens($order, $authtoken, $limited_session) {
        $order->update_meta_data('_vipps_authtoken', wp_hash_password($authtoken));
        $order->update_meta_data('_vipps_limited_session', wp_hash_password($limited_session));
    }

    /**
     * Build the ePayment identity for a start already approved under the order
     * lock. Stage order changes for the caller to save with the attempt tokens.
     * Fixed shipping options travel with this request only. CDX 2026-12-22
     */
    private static function prepare_payment_attempt($gateway, $order, $msn): array {
        if (!$msn || !$gateway->api->get_key($msn)) {
            throw new VippsAPIConfigurationException(__('The Vipps gateway is not correctly configured.','woo-vipps'));
        }
        $static_shipping = $order->get_meta('_vipps_static_shipping');

        // Make sure to clean up old metas, since we now support restarting order payment with Vipps retry sesssions,
        // so these may be set and cause conflicts. LP 2026-03-11
        if (VippsExpress::is_order_populated($order)) {
            $order->delete_meta_data('_vipps_checkout_session');
            $order->delete_meta_data('_vipps_express_checkout'); // note: This is also set for Checkout. LP 2026-03-12
            $order->delete_meta_data('_vipps_init_timestamp');
            $order->delete_meta_data('_vipps_callback_timestamp');
            $order->delete_meta_data('_vipps_capture_timestamp');
            $order->delete_meta_data('_vipps_refund_timestamp');
            $order->delete_meta_data('_vipps_cancel_timestamp');
        }

        // We will use this to retrieve the orders in the callback, since the prefix can change in the admin interface. IOK 2018-05-03
        // Pad orderid with 0 to the left so the entire vipps-orderid/reference is at least 8 chars long. IOK 2022-04-06
        $orderid = $order->get_id();
        $prefix = $gateway->get_orderprefix();
        $woovippsid = $prefix . $orderid;
        $len = strlen($woovippsid);
        if ($len < 8) { # max is 50 so that would probably not be an issue
            $padwith =  8  - strlen($prefix);
            $paddedid = str_pad("".$orderid, $padwith, "0", STR_PAD_LEFT);
            $woovippsid = $prefix . $paddedid;
        }
        $vippsorderid =  apply_filters('woo_vipps_orderid', $woovippsid, $prefix, $order);

        // The requestid is actually for replaying the request, but I get 402 if I retry with the same Orderid.
        // Still, if we want to handle transient error conditions, then that needs to be extended here (timeouts, etc)
        // Update: replaced requestid with new idempotency key, moved this into epayment_initiate_payment. LP 2026-03-13
        // The lifecycle now chooses the key together with the reference. CDX 2026-12-22
        // Retry sessions: add retry index to reference and idempotency key. Note: reusing idempotency key even
        // with a different reference will result in fail. We also dont want to regenerate the order key (which is used as idempotency key by default)
        // since that may have unwanted effects (e.g. links in session/emails may stop working). LP 2026-03-13
        // https://developer.vippsmobilepay.com/docs/knowledge-base/orderid/#handling-multiple-payment-attempts-for-the-same-order
        $idempotency_key = $order->get_order_key();
        $retrycount = intval($order->get_meta('_vipps_retry_count'));
        if ($retrycount) {
            $vippsorderid .= "-$retrycount";
            $idempotency_key .= "-$retrycount";
        }

        $order->update_meta_data('_vipps_api', 'epayment');
        $order->update_meta_data('_vipps_prefix',$prefix);
        $order->update_meta_data('_vipps_orderid', $vippsorderid);
        $order->update_meta_data('_vipps_msn', (string) $msn);
        $order->set_transaction_id($vippsorderid); // The Vipps order id is probably the clossest we are getting to a transaction ID IOK 2019-03-04
        $order->delete_meta_data('_vipps_static_shipping'); // Don't need this any more

        return [
            'msn' => $msn,
            'reference' => $vippsorderid,
            'idempotency_key' => $idempotency_key,
            'static_shipping' => $static_shipping,
        ];
    }

    /**
     * Decide what a repeated process_payment() call should do under the lock.
     * Return a redirect for reuse or recovery, [] to stop, or null to let the
     * caller create a payment. Only an approved retry advances the retry count.
     * A failed lookup leaves the existing attempt intact. CDX 2026-12-17
     */
    private static function resolve_existing_attempt(WC_Gateway_Vipps $gateway, $order, $order_id, $vipps): ?array {
        // The shopper may simply have used Back. Check the stored payment before
        // reusing its URL. A replacement session needs a new reference even though
        // the Woo order stays the same. LP 2026-03-12, CDX 2026-12-17
        if ($order->get_meta('_vipps_init_timestamp')) {
            $oldurl = $order->get_meta('_vipps_orderurl');

            // Poll status at VMP here to verify session is still open. LP 2026-02-27
            $status = null;
            try {
                $details = $gateway->get_payment_details($order);
                $status = $details['status'] ?? null;
            } catch (VippsAPIConfigurationException $e) {
                throw $e;
            } catch (Exception $e) {
                /* translators: company name, order id */
                $gateway->log(sprintf(__('Retry-branch: error getting payment details from %1$s for order id %2$s:','woo-vipps'), $gateway->get_payment_method_name(), $order->get_id()) . "\n" . $e->getMessage(), 'error');
            }

            // A failed lookup or unfamiliar state leaves the original attempt
            // unresolved. Keep its reference and let the shopper try again. CDX 2026-12-17
            $vipps_status = $gateway->interpret_vipps_order_status($status);
            if ($vipps_status === 'unknown') {
                $gateway->log("Cannot restart order $order_id with payment status " . json_encode($status), 'warning');
                wc_add_notice(__('Unable to start payment right now. Please try again shortly.', 'woo-vipps'), 'error');
                return [];
            }

            if (in_array($vipps_status, ['authorized', 'complete'], true)) {
                // Keep the original return link valid during recovery. CDX 2026-12-17
                $limited_session = $gateway->generate_authtoken();
                $order->update_meta_data('_vipps_recovery_session', wp_hash_password($limited_session));
                if ($order->has_status('failed')) {
                    $order->set_status('pending');
                }
                $order->save();

                $returnurl = add_query_arg(['ls' => $limited_session, 'id' => $order_id], $vipps->payment_return_url());
                return ['result' => 'success', 'redirect' => $returnurl, 'vippsMerchantReturnUrl' => $returnurl];
            }

            // Recovery above does not start a charge. Check before reusing a URL or changing the retry count. CDX 2026-12-15
            $gateway->api->get_start_msn($order);

            // A retry POST may have timed out after Vipps created the payment.
            // Prefer the URL from the poll of this reference. Hosted Checkout
            // uses its own session and has no ePayment landing URL. CDX 2026-12-22
            if ($status === 'CREATED' && !$order->get_meta('_vipps_checkout_session')
                && !empty($details['redirectUrl']) && is_string($details['redirectUrl'])
                && ($details['reference'] ?? '') === $order->get_meta('_vipps_orderid')) {
                $oldurl = $details['redirectUrl'];
            }

            // Do we have an active session we can redirect to? LP 2026-02-27
            if ($vipps_status === 'initiated' && $oldurl) {
                $order->add_order_note(sprintf(__('%1$s payment restarted','woo-vipps'), $gateway->get_payment_method_name()));
                return array('result'=>'success','redirect'=>$oldurl);
            }

            // If not, then we need to create a new retry session with incrementing index. LP 2026-03-12
            $retry_count = intval($order->get_meta('_vipps_retry_count')) + 1;
            if (apply_filters('woo_vipps_enable_payment_retry', true, $order, $vipps_status, $retry_count)) {
                /* translators: number of attempts, order id. */
                $gateway->log(sprintf(__('Order %2$d session could not be restored, creating a new retry session (retry #%1$d).', 'woo-vipps'), $retry_count, $order_id), 'info');
                $order->update_meta_data('_vipps_retry_count', $retry_count);
                $order->save_meta_data();
            } else {
                // If restarting is disabled, then we have to cancel the order. LP 2026-03-12
                /* translators: order id. */
                $gateway->log(sprintf(__('Order %1$d session could not be restored, and payment retry is disabled. Cancelling the order!', 'woo-vipps'), $order_id), 'info');
                $order->update_status('cancelled', sprintf(__('Cannot restart order at %1$s', 'woo-vipps'), Vipps::CompanyName()));
                return [];
            }
        }

        return null;
    }

    /**
     * Does the order history rule out another payment, even in Pending or Failed?
     *
     * Woo retains the paid and completed dates when a merchant reopens an order.
     * Older orders can also have a recorded capture without a completion flag.
     * A finalized attempt alone can be a genuine failure. Leave authorization
     * awaiting Woo processing to resolve_existing_attempt(). CDX 2026-12-16
     */
    public static function payment_prevents_restart(WC_Order $order): bool {
        return VippsOperations::has_finished_capturing($order)
            || (int) $order->get_meta('_vipps_captured') > 0
            || (bool) $order->get_meta('_vipps_capture_timestamp')
            || (bool) $order->get_date_paid('edit')
            || (bool) $order->get_date_completed('edit');
    }

    /**
     * Can a failed payment leave this order available for pay-for-order?
     * Partial orders need their customer and any shipping details first.
     * The caller also checks the retry policy. LP 2026-03-18, CDX 2026-12-17
     */
    public static function order_is_vipps_retryable($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || self::payment_prevents_restart($order)) return false;
        $api = $order->get_meta('_vipps_api');
        $nonexpress_epayment = 'epayment' === $api && !$order->get_meta('_vipps_express_checkout');
        $order_populated = VippsExpress::is_order_populated($order);

        // Express and hosted Checkout orders must be populated before retry. LP 2026-03-18
        return $nonexpress_epayment || $order_populated;
    }

    // Read the order only. The legacy check below can also poll and change the order. CDX 2026-12-14
    public static function get_payment_status(WC_Gateway_Vipps $gateway, $order) {
        return $order ? $gateway->interpret_vipps_order_status($order->get_meta('_vipps_status')) : 'cancelled';
    }

    /**
     * Hosted Checkout still uses this legacy check. A pending order with a
     * known outcome can trigger a poll and a Woo status change. For a read-only
     * check use get_payment_status(). Review removal with hosted Checkout.
     * CDX 2026-12-17
     */
    public static function check_payment_status(WC_Gateway_Vipps $gateway, $order) {
        $status = self::get_payment_status($gateway, $order);
        // This can happen if the vipps status is set from the back end for instance. IOK 2020-08-14
        if (!$order || $order->get_status() != 'pending' || in_array($status, ['initiated', 'unknown'], true)) return $status;
        $gateway->poll_and_check_order_status($order, true);
        return self::get_payment_status($gateway, wc_get_order($order->get_id()));
    }

    /**
     * Poll Vipps on the shopper's return or a waiting-page check. Return the
     * Woo order status so the controller can decide whether to keep waiting.
     *
     * Reload under the lock. An authorization already saved on a pending order
     * may still need population or Woo completion. A busy lock or failed lookup
     * leaves the order for a later check. CDX 2026-12-17
     */
    public static function poll_and_check_order_status(WC_Gateway_Vipps $gateway, $order, $allow_retry = true) {
        global $Vipps;
        $orderid = $order->get_id();

        $lock = $gateway::lockOrder($order);
        if (!$lock) {
           $msg = sprintf(__("Order %d is locked when checking order status at %s - the return url or template_redirect may be called repeatedly. This is likely an error", 'woo-vipps'), $orderid, Vipps::CompanyName());
           $gateway->log($msg);
           return $order->get_status();
        }

        try { // unlock order at end
            $order = self::reload_order($orderid);
            if (!$order) return 'cancelled';
            $oldstatus = $order->get_status();
            if ($oldstatus != 'pending') return $oldstatus;
            $oldvippsstatus = $gateway->interpret_vipps_order_status($order->get_meta('_vipps_status'));

            try {
                $paymentdetails = $gateway->get_payment_details($order);
                $newvippsstatus = $paymentdetails['status'] ?? null;
                $vippsstatus = $gateway->interpret_vipps_order_status($newvippsstatus);

                if ($vippsstatus === 'unknown') {
                    $gateway->log("Unrecognized payment status for order $orderid: " . json_encode($newvippsstatus), 'warning');
                    return $oldstatus;
                }
                $ready = in_array($vippsstatus, ['authorized', 'complete']);

                // Shipping can be interrupted after the provider status is saved. Only resume actual
                // authorizations and sales, since even REFUNDED maps to 'authorized'. CDX 2026-12-14
                if ($vippsstatus == $oldvippsstatus) {
                    if (!in_array($newvippsstatus, ['AUTHORIZED', 'SALE'], true) || $order->get_meta('_vipps_attempt_finalized')) {
                        return $oldstatus;
                    }
                }

                $gateway->log(sprintf(__("%1\$s poll: Handling order: ", 'woo-vipps'), Vipps::CompanyName()) . " " .  $orderid, 'debug');

                // Failsafe for rare bug when using Klarna Checkout with Vipps as an external payment method
                // IOK 2024-01-09 ensure this is called only when order is complete/authorized
                if ($ready) {
                    $gateway->reset_erroneous_payment_method($order);
                }

                $order->update_meta_data('_vipps_status',$newvippsstatus);
                if ($paymentdetails['captureGuaranteedUntil'] ?? 0) {
                    $order->update_meta_data('_vipps_capture_guaranteed_until', strtotime($paymentdetails['captureGuaranteedUntil']));
                }

                // A synthetic CANCEL supplies only the status. Keep the saved transaction details. CDX 2026-12-17
                if (!empty($paymentdetails['paymentDetails'])) {
                    // checkout has a string, epayment has an array with upper case "type" and apparently, cardBin IOK 2025-08-12
                    $paymentMethod = $paymentdetails['paymentMethod'] ?? "epayment";
                    $details = $paymentdetails['paymentDetails'];
                    if (isset($details['paymentMethod'])) {
                        $paymentMethod = $details['paymentMethod'];
                    }
                    if (!is_string($paymentMethod)) {
                        $paymentMethod = $paymentMethod['type'] ?? "epayment";
                    }
                    $transaction = array();
                    $transaction['timeStamp'] = date('Y-m-d H:i:s', time());
                    $transaction['amount'] = $details['amount']['value'];
                    $transaction['currency'] = $details['amount']['currency'];
                    $transaction['status'] = $details['state'];
                    $transaction['paymentmethod'] = $paymentMethod;
                    $gateway->order_set_transaction_metadata($order, $transaction);
                }
                if ($vippsstatus === 'authorized') {
                    // Save the balances from this poll, including zero amounts. The refund
                    // panel needs them to rule out a manual refund before capture.
                    // update_vipps_payment_details() also saves the order. CDX 2026-12-17
                    $order = $gateway->update_vipps_payment_details($order, $paymentdetails);
                } else {
                    $order->save();
                }

            } catch (Exception $e) {
                $gateway->log(sprintf(__("Error getting payment details from %1\$s for order_id:",'woo-vipps'), $gateway->get_payment_method_name()) . $orderid . "\n" . $e->getMessage(), 'error');
                clean_post_cache($order->get_id());

                return $oldstatus;
            }

            // Populate the partial order before Woo sends confirmation to the customer. CDX 2026-12-17
            if (($vippsstatus == 'authorized' || $vippsstatus=='complete') && $order->get_meta('_vipps_express_checkout')) {

                do_action('woo_vipps_express_checkout_get_order_status', $paymentdetails);
                $order_populated = VippsExpress::is_order_populated($order);

                if ($order_populated) {
                    // An earlier request already populated this order. CDX 2026-12-17
                } elseif ($paymentdetails['shippingDetails'] ?? "") {
                    $billing = isset($paymentdetails['billingDetails']) ? $paymentdetails['billingDetails'] : false;
                    $gateway->set_order_shipping_details($order,$paymentdetails['shippingDetails'], $paymentdetails['userDetails'], $billing, $paymentdetails);
                    if (!VippsExpress::is_order_populated($order)) {
                        clean_post_cache($orderid);
                        return $oldstatus;
                    }
                } else {
                    // Give both hosted Checkout and Express 90 minutes from payment initiation
                    // to supply a missing address. Express normally resolves much sooner.
                    // This grace period is independent of Woo's stock hold. CDX 2026-12-17
                    if (!$order->has_shipping_address() && !$order->has_billing_address()) {
                        $gateway->log(sprintf(__("No shipping details from %1\$s for express checkout for order id:",'woo-vipps'), $gateway->get_payment_method_name()) . ' ' . $orderid, 'error');
                        $sessiontimeout = time() - (60*90);
                        $then = intval($order->get_meta('_vipps_init_timestamp'));
                        if ($then < $sessiontimeout)  {
                            $gateway->log(sprintf(__("Order %2\$d has no address info and any %1\$s session is dead - have to cancel.", 'woo-vipps'), Vipps::CheckoutName(), $order->get_id()));
                            $order->update_status('cancelled', sprintf(__('Could not get address info for order from %1$s', 'woo-vipps'), Vipps::CompanyName()));
                            self::save_attempt_outcome($order);
                        } else {
                            // A later poll may still supply the address. CDX 2026-12-17
                            $gateway->log(sprintf(__("No address information for order %2\$d, but there still might be an active %1\$s session for it, so do not cancel it.", 'woo-vipps'), Vipps::CheckoutName(), $order->get_id()));
                        }
                    }
                    clean_post_cache($order->get_id());
                    return $order->get_status();
                }
            }

            // Apply the payment outcome to the pending WooCommerce order. CDX 2026-12-14
            switch ($vippsstatus) {
                case 'authorized':
                    $gateway->payment_complete($order);
                    break;
                case 'complete':
                    $msg = sprintf(__('Payment captured directly at %1$s', 'woo-vipps'), $gateway->get_payment_method_name());
                    $msg = $msg . __(" - order does not need processing", 'woo-vipps');
                    $order->add_order_note($msg);
                    $order = $gateway->update_vipps_payment_details($order, $paymentdetails);
                    $order->payment_complete();
                    break;
                case 'cancelled':
                    $order_is_retryable = $allow_retry && Vipps::order_is_vipps_retryable($order->get_id());
                    $status_on_fail = $gateway->get_option('status_on_fail');
                    $cancel_on_fail = apply_filters('woo_vipps_cancel_failed_orders', false, $order, $vippsstatus);
                    if ($cancel_on_fail || !$order_is_retryable) {
                        $status_on_fail = 'cancelled';
                    }
                    if (!in_array($status_on_fail, ['cancelled', 'failed'])) {
                        /* translators: order status name. Cancelled is woocommerce status name */
                        $gateway->log(__('Unsupported status for payment failure of \'%1$s\', falling back to cancelled.', 'woo-vipps'), 'warning');
                        $status_on_fail = 'cancelled';
                    }

                    /* translators: company name */
                    $order->update_status($status_on_fail, sprintf(__('Order failed or rejected at %1$s.', 'woo-vipps'), Vipps::CompanyName()));
                    break;
            }

            self::save_attempt_outcome($order);
            clean_post_cache($order->get_id());
            $newstatus = $order->get_status();
            return $newstatus;
        } finally {
            $gateway::unlockOrder($lock);
        }
    }

    // Orders created before MSN persistence still rely on the keyset and reference checks. CDX 2026-12-15
    public static function matches_payment_merchant($order, $merchant) {
        $saved = (string) $order->get_meta('_vipps_msn');
        return $saved === '' || $saved === (string) $merchant;
    }

    /**
     * Record an ePayment event or hosted Checkout callback after the HTTP
     * controller has verified it. Check the merchant and payment reference
     * before saving the payload and notifying extensions.
     *
     * True means Action Scheduler accepted the job. Woo may still be pending.
     * The return poll gets the first chance to handle payment so the shopper
     * need not wait for the worker. LP 2026-03-27, CDX 2026-12-17
     */
    public static function handle_callback(WC_Gateway_Vipps $gateway, $result, $order, $ischeckout=false, $iswebhook=false) {

        $vippsorderid = $result['orderId'];
        $merchant = $result['merchantSerialNumber'] ?? '';

        $keyset = $gateway->get_keyset();
        if (!$order) {
            $gateway->log(sprintf(__("%1\$s callback for unknown order",'woo-vipps'), $gateway->get_payment_method_name()), 'warning');
            return false;
        }
        if (!isset($keyset[$merchant]) || !self::matches_payment_merchant($order, $merchant)) {
            $gateway->log(sprintf(__("%1\$s callback with wrong merchantSerialNumber - might be forged",'woo-vipps'), $gateway->get_payment_method_name()) . " " . $order->get_id(), 'warning');
            return false;
        }
        $order_id = $order->get_id();
        if ($vippsorderid != $order->get_meta('_vipps_orderid')) {
            $gateway->log(sprintf(__('Wrong %1$s Orderid - possibly an attempt to fake a callback ', 'woo-vipps'), Vipps::CompanyName()), 'warning');
            clean_post_cache($order_id);
            exit();
        }

        // Note any errors in the callback early
        $errorInfo = $result['errorInfo'] ?? '';
        if ($errorInfo) {
            /* translators: payment method name, order id */
            $gateway->log(sprintf(__('Message in callback from %1$s for order %2$s: ','woo-vipps'), $gateway->get_payment_method_name(), $order_id), $errorInfo['errorMessage'], 'error');
            /* translators: payment method name, message */
            $order->add_order_note(sprintf(__('Message from %1$s: %2$s','woo-vipps'), $gateway->get_payment_method_name(), $errorInfo['errorMessage']));
        }


        // Record receipt before scheduling. A later poll may finish the order
        // before the worker runs. LP 2026-03-30, CDX 2026-12-17
        $order->update_meta_data('_vipps_callback_received_at', time());
        // Store the callback data in the order. We'll do a cleanup of this when the scheduled job runs. IOK 2026-04-21
        $order->update_meta_data('_vipps_callback_data', $result);
        $order->save_meta_data();

        $transaction = []; // No longer provided. IOK 2026-05-06
        do_action('woo_vipps_callback_received', $order, $result, $transaction);

        $action_args = [
            'order_id' => $order->get_id(),
            'is_checkout' => $ischeckout,
            'is_webhook' => $iswebhook,
            'payment_reference' => $vippsorderid,
            'payment_msn' => (string) $merchant,
        ];
        // Give the return poll a minute before the worker can run. CDX 2026-12-17
        $scheduled_at = time() + 60;
        $action_id = as_schedule_single_action($scheduled_at, 'woo_vipps_action_process_callback', $action_args, 'woo-vipps', false);
        if ($action_id) {
            /* translators: order id, scheduled time */
            $gateway->log(sprintf(__('Callback action scheduled at %2$s for order %1$s', 'woo-vipps'), $order->get_id(), $scheduled_at), 'info');
        } else {
            // The action scheduler error is not returned, only sent to error_log (https://github.com/woocommerce/action-scheduler/blob/25c982c3d0f8134389d5b5884082403c4806322f/classes/ActionScheduler_ActionFactory.php#L268). LP 2026-04-23
            /* translators: order id */
            $gateway->log(sprintf(__('Failed to schedule callback process action for order %1$s, check the php error log', 'woo-vipps'), $order->get_id()), 'error');
           /* We will not delete the callback data here, to facilitate debugging. But return false to indicate that callback handling will fail. */
           /* NB: The order will still be processed with the periodic job, at a later stage. IOK 2026-05-06 */
            return false;
        }

        return true;
    }

    /**
     * Apply a saved callback if the shopper did not return or the poll left
     * the order pending. A stale job must never process or clear a newer
     * attempt's payload. A matching job can discard it once Woo has moved on.
     *
     * For a pending order, build payment details for the same handler the
     * periodic poll uses. Keep the payload if that handler reports failure.
     * LP 2026-03-31, CDX 2026-12-17
     */
    public static function action_process_callback(WC_Gateway_Vipps $gateway, $order_id, $is_checkout, $is_webhook, $payment_reference = null, $payment_msn = null) {
        /* translators: order id */
        $gateway->log(sprintf(__('Callback process action running for order %1$s.', 'woo-vipps'), $order_id));

        $order = wc_get_order($order_id);
        if (!is_a($order, 'WC_Order')) {
            /* translators: order id */
            $gateway->log(sprintf(__('Callback process action failed, could not find order %1$s','woo-vipps'), $order_id), 'error');
            return false;
        }

        // A queued callback must still belong to the current attempt and the saved payload. CDX 2026-12-11
        $data = $order->get_meta('_vipps_callback_data');
        $reference = (string) $payment_reference;
        if ($reference === '' || $reference !== (string) $order->get_meta('_vipps_orderid')
            || !is_array($data) || $reference !== (string) ($data['orderId'] ?? '')
            || ($payment_msn !== null && (string) $payment_msn !== (string) ($data['merchantSerialNumber'] ?? ''))
            || !self::matches_payment_merchant($order, $data['merchantSerialNumber'] ?? '')) {
            return false;
        }

        $oldstatus = $order->get_status();
        if ($oldstatus != 'pending') {
            // Woo has already handled the order. Discard this matching payload. IOK 2018-05-30, CDX 2026-12-17
            $order->delete_meta_data('_vipps_callback_data');
            $order->save_meta_data();
            clean_post_cache($order->get_id());
            /* translators: order id */
            $gateway->log(sprintf(__('Callback process action aborted since %1$s is not pending.','woo-vipps'), $order_id), 'info');
            return false;
        }
        // Hosted Checkout supplies partial paymentDetails. ePayment sends the
        // event name and amount at the top level. IOK 2025-08-13, CDX 2026-12-17
        $details = [];
        if (isset($data['paymentDetails'])) {
            $details = $data['paymentDetails'];
            $data['state'] = $data['sessionState'] == 'PaymentSuccessful' ? 'AUTHORIZED' : ($data['sessionState'] == 'PaymentTerminated' ? 'TERMINATED' : 'CREATED');
            $details['state']  = $data['state'];
            $details['paymentMethod'] = $data['paymentMethod'];
        } else {
            $details = [];
            $data['state'] = $data['name'];  // The name of the callback - which should be AUTHORIZED, TERMINATED etc
            $details['state']  = $data['name'];
            $details['amount'] = $data['amount']; // currency, value
            $details['paymentMethod'] = 'epayment';
        }

        // Build the aggregate that normalizePaymentDetails() uses to produce the
        // legacy transactionSummary. We wanted one format across APIs, including
        // eCom, which supplied neither an aggregate nor a currency. The zeroes here
        // are placeholders. Only a payment lookup can tell us what has since been
        // captured, refunded or cancelled. CDX 2026-12-17
        $currency = $details['amount']['currency'];
        $nothing  = [ 'currency' => $currency, 'value' => 0];
        $aggregate = ['authorizedAmount' => $nothing, 'cancelledAmount' => $nothing, 'capturedAmount' => $nothing, 'refundedAmount' => $nothing];
        if ($details['state'] == 'AUTHORIZED') {
            $aggregate['authorizedAmount'] = $details['amount'];
        }
        $details['aggregate'] = $aggregate;
        $data['paymentDetails'] = $details;
        $data['_vipps_reconstructed_aggregate'] = true;

        // Do the actual work with a function shared with the periodic job.
        $ok = $gateway->set_order_status_by_payment_details($order, $data, true); // The shopper may still be waiting, so allow retry as on return. CDX 2026-12-14

        if ($ok) {
            /* translators: payment method name */
            $order->add_order_note(sprintf(__('%1$s callback processed','woo-vipps'), $gateway->get_payment_method_name()));
            // Only the worker clears the payload. A periodic poll can finish the order
            // while leaving the callback available. IOK 2026-04-22, IOK 2026-11-24, CDX 2026-12-17
            $order->delete_meta_data('_vipps_callback_data');
            $order->save_meta_data();
        } else {
            $msg = sprintf(__('%1$s callback processessing resulted in errors','woo-vipps'), $gateway->get_payment_method_name());
            $gateway->log($order->get_id() . ":" . $msg);
            $order->add_order_note($msg);
        }
    }

    /**
     * Find pending wallet and card orders that may have missed both the
     * shopper's return and a usable callback. Allow eight minutes from
     * initiation for the other paths to finish. Only scan orders created
     * in the last seven days. IOK 2021-06-21, CDX 2026-12-17
     */
    public static function cron_check_for_missing_callbacks(Vipps $vipps) {
        $eightminutesago = time() - (60*8);
        $sevendaysago = time() - (60*60*24*7);

        // This is compatible with both HPOS and old style order management. IOK 2026-05-27
        $pending_app = wc_get_orders( array('limit'=>-1, 'status'=>'pending', 'payment_method' => 'vipps', 'date_created' => '>' . $sevendaysago ));
        $pending_cards = wc_get_orders( array('limit'=>-1, 'status'=>'pending', 'payment_method' => 'vipps_card', 'date_created' => '>' . $sevendaysago ));
        $pending = array_merge($pending_app, $pending_cards);

        if (empty($pending)) return;
        foreach ($pending as $o) {
            $then = $o->get_meta('_vipps_init_timestamp');
            if (! $then) continue; # Race condition! We may not have set the timestamp yet. IOK 2022-03-24
            if (!$o->get_meta('_vipps_orderid')) continue; # ditto
            if ($then > $eightminutesago) continue;

            $finalized = $o->get_meta('_vipps_attempt_finalized');
            if ($finalized) {
                $vipps->log(sprintf(__("Order %2\$d is 'pending' but it was marked as finalized at %3\$s  - this means that the order has been erroneously set to 'pending' after completion or cancellation. Will not process further, please check status of order at %1\$s and set to correct status in WooCommerce", 'woo-vipps'), $vipps->get_payment_method_name(), $o->get_id(), date('Y-m-d H:i:s', $finalized)), 'debug');
                continue;
            }
            $vipps->check_status_of_pending_order($o, false); // The periodic failsafe cancels failed payments. CDX 2026-12-14
        }
    }

    // Poll Vipps and apply the result to a pending Woo order. We used to restore the
    // customer's session here, but one cron run can handle several Express orders
    // and we could only restore one session reliably per request. Each partial order
    // that needs population gets its own REST request instead. CDX 2026-12-17
    public static function check_status_of_pending_order(Vipps $vipps, $order, $allow_retry=true) {
        $gw = $vipps->gateway();

        $order_status = null;
        try {
            // Record callback delivery as it stood at the first periodic check, even
            // if the lookup fails. Later checks still poll and log. CDX 2026-12-17
            if (!$order->get_meta('_vipps_periodic_check_started')) {
                if ($order->get_meta('_vipps_callback_received_at')) {
                    /* translators: payment method name */
                    $message = __('Periodic payment check started. Callback received from %1$s, but the order is still pending.', 'woo-vipps');
                } else {
                    /* translators: payment method name */
                    $message = __('Periodic payment check started. No callback received from %1$s.', 'woo-vipps');
                }
                if ($order->add_order_note(sprintf($message, $vipps->get_payment_method_name()))) {
                    $order->update_meta_data('_vipps_periodic_check_started', time());
                    $order->save_meta_data();
                }
            }

            // Poll status and correct woo status. LP 2026-05-19
            $order_data = $gw->get_payment_details($order);

            // If we already know the order failed, we don't need to process the order further below. LP 2026-05-19
            // The gateway can return CANCEL without transaction details after HTTP 402 or 404. CDX 2026-12-17
            if ('CANCEL' === ($order_data['state'] ?? "")) {
                /* translators: company name */
                $order->update_status('cancelled', sprintf(__('Payment cancelled at %1$s.', 'woo-vipps'), Vipps::CompanyName()));
                self::save_attempt_outcome($order);
                return;
            }

            $gw->set_order_status_by_payment_details($order, $order_data, $allow_retry);
            $order = wc_get_order($order->get_id()); // refresh order if changed. LP 2026-05-13
            $order_status = $order->get_status();

            $vipps->log(sprintf(__("For order %2\$d order status at %1\$s is %3\$s", 'woo-vipps'), $vipps->get_payment_method_name(), $order->get_id(), $order_status), 'debug');
        } catch (Exception $e) {
            $vipps->log(sprintf(__("Error getting order status at %1\$s for order %2\$d", 'woo-vipps'), $vipps->get_payment_method_name(), $order->get_id()), 'error');
            $vipps->log($e->getMessage() . "\n" . $order->get_id(), 'error');
        }
        return $order_status;
    }

    /**
     * Apply the outcome supplied by the delayed worker or periodic poll.
     * Populate partial orders in a synchronous REST request before completing
     * payment. The worker uses the return value to decide whether to discard
     * the callback payload.
     *
     * False leaves recovery open for an unknown outcome, incomplete population
     * or a terminal result Woo has yet to apply. A known in-progress state
     * returns true without finalizing the attempt. IOK 2026-05-06, CDX 2026-12-17
     */
    public static function set_order_status_by_payment_details(WC_Gateway_Vipps $gateway, $order, $data, $allow_retry=true) {
        // Only this handler needs to know how the balances were obtained. Keep
        // the normalized data passed to integrations unchanged. CDX 2026-12-17
        $reconstructed = !empty($data['_vipps_reconstructed_aggregate']);
        unset($data['_vipps_reconstructed_aggregate']);
        $data = self::normalizePaymentDetails($gateway, $data);
        $details = $data['paymentDetails'];
        $order_id = $order->get_id();

        $vippsstatus = $data['status']; // Will exist now, because of the normalization IOK 2025-08-13
        $newstatus = $gateway->interpret_vipps_order_status($vippsstatus);

        if ($newstatus === 'unknown') {
            // Keep the callback payload for diagnosis and leave recovery open. CDX 2026-12-17
            $gateway->log("Unrecognized payment status for order $order_id: " . json_encode($vippsstatus), 'warning');
            return false;
        }

        // Extract order metadata from either Checkout or Epayment - set below IOK 2025-08-13
        $transaction = array();
        $stamp = ($data['timestamp'] ?? false) ? strtotime($data['timestamp']) : time();
        $transaction['timeStamp'] = date('Y-m-d H:i:s', $stamp);
        $transaction['amount'] = $details['amount']['value'];
        $transaction['currency'] = $details['amount']['currency'];
        $transaction['status'] = ($data['state'] ?? $details['state']);
        $transaction['paymentmethod'] = $details['paymentMethod'] ?? "";
        $gateway->order_set_transaction_metadata($order, $transaction);

        // An open payment needs no Woo transition yet. LP 2026-08-31, CDX 2026-12-17
        if (!in_array($newstatus, ['authorized', 'complete', 'cancelled'])) {
            return true;
        }

        // Only a successful payment requires population. IOK 2025-09-19, CDX 2026-12-17
        $ready = in_array($newstatus, ['authorized', 'complete']);

        if ($ready) {
            // Failsafe for rare bug when using Klarna Checkout with Vipps as an external payment method
            // IOK 2024-01-09 ensure this is called only when order is complete/authorized
            $gateway->reset_erroneous_payment_method($order);
        }

        $is_express_or_checkout = $order->get_meta('_vipps_express_checkout');

        // Restore the customer session in a separate request. Wait for that request
        // so we can check population before completing payment and sending email.
        // LP 2026-03-30, IOK 2026-05-06, CDX 2026-12-17
        $order_populated = VippsExpress::is_order_populated($order);

        if ($ready && $is_express_or_checkout && !$order_populated) {
            $order->save(); // Keep the transaction meta set above, the order is reloaded after the request
            $token = $order->get_meta('_vipps_authtoken');
            $args = [
                'body' => [
                    'order_id' => $order_id,
                    'vipps_order_data' => $data,
                ],
                'headers' => [
                    'X-WooVipps-Token' => $token,
                ],
            ];
            $url = Vipps::get_rest_url('v1', '/order-set-shipping');
            $response = wp_remote_post($url, $args);
            if (is_wp_error($response)) {
                /* translators: order id, error message */
                $error_msg = $response->get_error_message();
                $gateway->log(sprintf(__('Process callback action failed to finalize shipping through http rest endpoint for order %1$s: %2$s', 'woo-vipps'), $order->get_id(), $error_msg), 'error');
            } else if (200 != ($response['response']['code'] ?? -1)) {
                /* translators: order id */
                $response_msg = print_r($response['body'] ?? ['Missing response body'], true);
                $gateway->log(sprintf(__('Process callback action failed to finalize shipping through http rest endpoint for order %1$s: %2$s', 'woo-vipps'), $order->get_id(), $response_msg), 'error');
            }

            // Reload even after a timeout. The endpoint may have saved the address
            // while this copy still lacks the email Woo needs for confirmation. CDX 2026-12-17
            $order = self::reload_order($order_id) ?: $order;
        }

        // Test is done here instead of checking error on the call above; that may time out with the order still in a valid state. IOK 2026-11-24
        if ($ready && $is_express_or_checkout) {
            // If population is incomplete, leave the attempt unfinalized so the periodic job
            // can try again. This avoids a separate retry schedule and backoff. CDX 2026-12-17
            $order_populated = VippsExpress::is_order_populated($order);
            if (!$order_populated) {
                return false;
            }
        }

        // This must happen *after* populating the partial order, as above. IOK 2026-05-06
        // Here we test the provider values directly. The return poll uses interpreted statuses. CDX 2026-12-17
        if ($vippsstatus == 'AUTHORIZED') {
            if (self::should_save_authorization_balances($order, $details, $reconstructed)) {
                $order = $gateway->update_vipps_payment_details($order, $data);
            }
            $gateway->payment_complete($order);
        } else if ($vippsstatus == 'SALE') {
          // Direct capture needs special handling because most of the meta values we use are missing IOK 2019-02-26
          // Retained for compatibility after the old direct capture flow disappeared. IOK 2025-08-13, CDX 2026-12-17
          // Still supported for finnish direct bank transfer. IOK 2026-04-22
          $order->add_order_note(sprintf(__('Payment captured directly at %1$s', 'woo-vipps'), $gateway->get_payment_method_name()));
          $order = $gateway->update_vipps_payment_details($order); // Refresh stale callback data before Woo completion hooks run. CDX 2026-12-14
          $order->payment_complete();
        } else {
            // Match the return poll by passing the interpreted status to the filter. CDX 2026-12-14
            $order_is_retryable = $allow_retry && Vipps::order_is_vipps_retryable($order->get_id());
            $status_on_fail = $gateway->get_option('status_on_fail');
            $cancel_on_fail = apply_filters('woo_vipps_cancel_failed_orders', false, $order, $newstatus);
            if ($cancel_on_fail || !$order_is_retryable) {
                $status_on_fail = 'cancelled';
            }
            if (!in_array($status_on_fail, ['cancelled', 'failed'])) {
                /* translators: %1 = order status parameter. 'cancelled' is woocommerce order status name */
                $gateway->log(__('Unsupported status for payment failure of \'%1$s\', falling back to cancelled.', 'woo-vipps'), 'warning');
                $status_on_fail = 'cancelled';
            }

            /* translators: company name */
            $order->update_status($status_on_fail, sprintf(__('Callback: Payment cancelled at %1$s.', 'woo-vipps'), Vipps::CompanyName()));
        }

        $finalized = self::save_attempt_outcome($order);
        clean_post_cache($order_id);
        return $finalized;
    }

    /**
     * Can we use these balances for the refund panel before Woo completes payment?
     * A poll supplies current amounts. A delayed authorization callback can only
     * initialize a new snapshot. Its zeroes must never erase amounts already
     * recorded for this payment. CDX 2026-12-17
     */
    private static function should_save_authorization_balances($order, $details, $reconstructed): bool {
        if (($details['paymentMethod'] ?? '') === 'BankTransfer') return false;
        if ($reconstructed) {
            foreach (['_vipps_captured', '_vipps_refunded', '_vipps_cancelled'] as $key) {
                if ($order->get_meta($key) !== '') return false;
            }
        }

        // The compatibility summary substitutes zero for missing values. Check
        // the aggregate itself before treating a poll as a fresh snapshot. CDX 2026-12-17
        $aggregate = $details['transactionAggregate'] ?? $details['aggregate'] ?? [];
        return isset($aggregate['authorizedAmount']['value'], $aggregate['capturedAmount']['value'],
            $aggregate['refundedAmount']['value'], $aggregate['cancelledAmount']['value']);
    }

    /**
     * Save the order and report whether Woo handled this payment attempt.
     * A failed or cancelled order also counts. If Woo left the order pending,
     * the periodic job must still be able to recover it. CDX 2026-12-17
     */
    private static function save_attempt_outcome($order): bool {
        // The periodic job skips marked attempts if someone later moves the order back
        // to pending. Starting a new attempt clears the marker. IOK 2026-11-24, CDX 2026-12-17
        $finalized = $order->get_status() !== 'pending';
        if ($finalized) {
            $order->update_meta_data('_vipps_attempt_finalized', time());
        }
        $order->save();
        return $finalized;
    }

    /**
     * Record the time, amount, currency and provider status for the order screen.
     * The caller saves the order. Capture, refund and release balances come from
     * the payment aggregate separately. IOK 2025-08-13, CDX 2026-12-17
     */
    public static function order_set_transaction_metadata($order, $transaction) {
        // Set Vipps metadata as early as possible
        $vippsstamp = strtotime($transaction['timeStamp']);
        $vippsamount = $transaction['amount'] ?? '';
        $vippscurrency= $transaction['currency'] ?? '';
        $vippsstatus = $transaction['status'];

        // The order screen shows this transaction time as “Vipps response”.
        // The key dates from when callbacks were our primary source of payment
        // results. A poll can now set it without any callback. CDX 2026-12-17
        $order->update_meta_data('_vipps_callback_timestamp',$vippsstamp);
        $order->update_meta_data('_vipps_amount',$vippsamount);
        $order->update_meta_data('_vipps_currency',$vippscurrency);
        $order->update_meta_data('_vipps_status',$vippsstatus);

        // Checkout only, modify payment method name if neccessary
        if ($transaction['paymentmethod'] == 'Card') {
               if ($order->get_meta('_vipps_checkout')) {
                    $order->set_payment_method_title(sprintf(__('Credit Card / %1$s', 'woo-vipps'), Vipps::CheckoutName()));
               }
        }
        // Checkout only, banktransfers are handled specially so note that
        if ($transaction['paymentmethod'] == 'BankTransfer') {
                $order->set_payment_method_title(sprintf(__('Bank Transfer/ %1$s', 'woo-vipps'), Vipps::CheckoutName()));
                $order->update_meta_data('_vipps_api', 'banktransfer');
        }
    }

    /**
     * Translate a provider state or saved order value into the outcome used by
     * the gateway and its filters. The Vipps APIs have changed somewhat over
     * the years. Older orders can still contain the earlier spellings.
     * An unfamiliar state tells us nothing about whether a payment is open,
     * successful or safe to replace. CDX 2026-12-17
     */
    public static function interpret_vipps_order_status($status) {
        return match ($status) {
            'CREATED' => 'initiated',
            'AUTHORIZED' => 'authorized',
            'ABORTED', 'EXPIRED', 'TERMINATED' => 'cancelled',

            // Hosted Checkout can create a session before a payment exists.
            // Older ePayment attempts also used INITIATE. CDX 2026-12-17
            'INITIATE' => 'initiated',
            'CANCEL' => 'cancelled',
            'SALE' => 'complete', // Immediate capture, including Finnish bank transfers. CDX 2026-12-17

            // Historical aliases. A captured or refunded payment was previously
            // authorized (IOK 2025-08-12). Use the balances for amounts. CDX 2026-12-17
            'REGISTER', 'REGISTERED' => 'initiated',
            'RESERVE', 'RESERVED', 'AUTHORISED', 'CAPTURED', 'REFUNDED' => 'authorized',
            'CANCELLED', 'VOID', 'AUTOREVERSAL', 'AUTOCANCEL', 'AUTO_CANCEL',
            'RESERVE_FAILED', 'FAILED', 'REJECTED' => 'cancelled',
            default => 'unknown',
        };
    }

    /**
     * Give payment lookups and reconstructed callbacks the fields expected by
     * the lifecycle and by existing integrations. Keep orderId alongside reference,
     * status alongside state, and derive transactionSummary from either aggregate
     * spelling. Missing amounts default to zero for compatibility. Verify the
     * original balances before using them for financial operations.
     *
     * Hosted Finnish bank transfers have no ePayment state or aggregate. A
     * successful transfer supplies the amount for both authorization and capture.
     * IOK 2024-01-09, CDX 2026-12-17
     */
    public static function normalizePaymentDetails(WC_Gateway_Vipps $gateway, $result) {
        // the 'reference' used to be an 'orderId', keep for compatibility.
        $result['orderId']  = $result['reference'];
        if (isset($result['sessionState']) && $result['sessionState'] == 'PaymentSuccessful' && $result['paymentMethod'] == 'BankTransfer') {
            $details = $result['paymentDetails'];
            $details['state'] = 'SALE'; // Payment is actually complete at this point
            $aggregate=[];
            $aggregate['capturedAmount'] = $details['amount'];
            $aggregate['authorizedAmount'] = $details['amount'];
            $aggregate['refundedAmount'] = ['value'=>0, 'currency'=>$details['amount']['currency']];
            $aggregate['cancelledAmount'] = ['value'=>0, 'currency'=>$details['amount']['currency']];
            $details['aggregate'] = $aggregate;
            $result['paymentDetails'] = $details;
        }

        // Sometimes we get the state at top level, sometimes in paymentDetails.
        $state = $result['state'] ?? false;

        // A closed session may have a state but no payment details to summarize. IOK 2023-12-13, CDX 2026-12-17
        if (isset($result['paymentDetails'])) {
            $details = $result['paymentDetails'];
            $state = $state ?: ($details['state'] ?? null);
            $result['state'] = $state;
            $details['state'] = $state;

            # IOK 2022-01-19 for this, the docs and experience does not agree, so check both
            $aggregate =  (isset($details['transactionAggregate']))  ? $details['transactionAggregate'] : $details['aggregate'];

            // if 'AUTHORISED' and directCapture is set and true, set to SALE which will set the order to complete
            // Older merchant agreements allowed direct capture. Keep the old flag
            // separate from the bank transfer case above. IOK 2025-08-12, CDX 2026-12-17
            if (($result['state'] == 'AUTHORISED' || $result['state'] == "AUTHORIZED") && isset($result['directCapture']) && $result['directCapture']) {
                $result['state'] = "SALE";
            }

            # the transactionSummary used to contain the information now present in 'aggregate', so map it back for compatibility.
            $transactionSummary = array();
            // The legacy summary stores minor units only. Woo supplies the order currency. IOK 2024-03-22, CDX 2026-12-17
            $transactionSummary['capturedAmount'] = isset($aggregate['capturedAmount']) ?   $aggregate['capturedAmount']['value'] : 0;
            $transactionSummary['refundedAmount'] = isset($aggregate['refundedAmount']) ? $aggregate['refundedAmount']['value'] : 0;
            $transactionSummary['cancelledAmount'] =isset($aggregate['cancelledAmount']) ? $aggregate['cancelledAmount']['value'] : 0;
            $transactionSummary['authorizedAmount'] =isset($aggregate['authorizedAmount']) ? $aggregate['authorizedAmount']['value'] : 0;
            $transactionSummary['remainingAmountToCapture'] = $transactionSummary['authorizedAmount'] - $transactionSummary['cancelledAmount'] - $transactionSummary['capturedAmount'];
            $transactionSummary['remainingAmountToRefund'] = $transactionSummary['capturedAmount'] -  $transactionSummary['refundedAmount'];
            // now also reducing remainingAmmountToCancel with cancelledAmount PMB 2024-11-21
            $transactionSummary['remainingAmountToCancel'] = $transactionSummary['authorizedAmount'] -  $transactionSummary['capturedAmount'] - $transactionSummary['cancelledAmount'];

            $result['transactionSummary'] = $transactionSummary;
        }
        // After this, the result will contain a 'state' which used to be a 'status' - map back for compatibility.
        // The reason for the method is that in ecom v2 we needed to calculate this from the transaction history. IOK 2025-08-12
        $result['status'] = $gateway->get_payment_status_from_payment_details($result);

        // No longer used; was used in later versions of ecom to deduce order status. Added for typewise compatibility.
        $result['transactionLogHistory'] = array();
        // The corresponding epayment log. Filled on-demand by debugging code.
        $result['epaymentLog'] = null;

        return $result;
    }

    // A request may have read the order before another shipping writer released the lock. CDX 2026-12-14
    public static function reload_order($order_id) {
        clean_post_cache($order_id);
        if (class_exists('Automattic\WooCommerce\Caches\OrderCache')) {
            wc_get_container()->get('Automattic\WooCommerce\Caches\OrderCache')->remove($order_id);
        }
        return wc_get_order($order_id);
    }

    /**
     * Acquire a short lease for one Woo order. Return the lock for unlockOrder()
     * or false when acquisition fails. The lease lasts seconds. The optional
     * wait for a competing request is in milliseconds.
     *
     * Concurrent pay-for-order requests can both reach process_payment(). Using
     * the site's options table avoids server-wide MySQL locks. The lease can
     * expire during a slow request. IOK 2026-11-20, CDX 2026-12-17
     */
    public static function lockOrder($order, $seconds=30, $wait_for_milliseconds=0) {
        $seconds = max(1, (int) ceil($seconds));
        // First, allow users to override using whatever lock they have available. IOK 2026-11-20
        if (has_filter('woo_vipps_lock_order')) {
            // Should return a lock object that woo_vipps_unlock_order can handle IOK 2026-11-20
            return apply_filters('woo_vipps_lock_order', $order, $seconds, $wait_for_milliseconds);
        }

        global $wpdb;
        $orderid = $order instanceof WC_Order ? $order->get_id() : absint($order);
        $lockid = '_vipps_order_lock_' . $orderid;

        // Remove stale leases if possible,
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value <= %d", $lockid, time()));

        // wait for the lock and return it, or fail
        $start = microtime(true);
        $until = $start + max(0, $wait_for_milliseconds) / 1000;
        while (true) {
            $now = time();
            $expire = $now+$seconds;
            $stm = $wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", $lockid, $expire);
            $success = $wpdb->query($stm);
            if ($success === false) {
                return false; // Database error
            }
            if (1 === $success) { // One row changed
                $lock =[$wpdb->insert_id, $expire];
                add_action('shutdown', function () use ($lock) { WC_Gateway_Vipps::unlockOrder($lock); });
                return $lock;
            }
            if (!$wait_for_milliseconds || microtime(true) > $until) { // Time's up
                return false;
            }
            usleep(10000); // Twiddle thumbs for 10ms
        }
        return false;
    }

    // A diagnostic snapshot only. Call lockOrder() to acquire the lease. CDX 2026-12-17
    public static function isLocked($order) {
        global $wpdb;
        $orderid = $order instanceof WC_Order ? $order->get_id() : absint($order);
        $lockid = '_vipps_order_lock_' . $orderid;
        $dblock =  $wpdb->get_row($wpdb->prepare("SELECT option_id, option_value FROM {$wpdb->options} WHERE option_name = %s AND option_value > %d", $lockid, time()), ARRAY_N);
        $locked = $dblock ? [(int) $dblock[0], (int) $dblock[1]] : false;
        return apply_filters('woo_vipps_order_locked', $locked, $order);
    }

    // Release by row ID so a late shutdown cannot delete a newer lease for the order. CDX 2026-12-17
    public static function unlockOrder($lock) {
        if (has_action('woo_vipps_unlock_order')) {
            return do_action('woo_vipps_unlock_order', $lock);
        }
        global $wpdb;
        list($lockid, $expire) = $lock;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_id=%d", $lockid));
    }

    /**
     * Decide whether Woo may cancel an unpaid order when its stock hold expires.
     * The shop sets the stock hold independently of the Vipps session lifetime.
     * Ask Vipps because the shopper may still be paying or Woo may still be
     * waiting for us to process a successful payment. CDX 2026-12-17
     */
    public static function cancel_unpaid_order(Vipps $vipps, $cancel, $order) {
        if (!$cancel || !Vipps::is_vipps_order($order)) return $cancel;
        if (!in_array($order->get_status(), ['pending', 'failed'], true)) return $cancel;

        $hosted = $order->get_meta('_vipps_checkout_session');
        try {
            $gateway = $vipps->gateway();
            if ($hosted) {
                // The order can outlive the shop's Checkout configuration. CDX 2026-12-17
                require_once __DIR__ . '/../vipps_checkout/VippsCheckout.class.php';
                return VippsCheckout::can_cancel_unpaid_order($gateway->api, $order);
            }

            // Keep in mind, checkout will fall through to here if the checkout session initialization failed. LP 2026-04-29
            $result = $gateway->api->epayment_get_payment($order);
        } catch (Exception $e) {
            // Treat HTTP 402 and 404 as a missing payment. IOK 2026-04-29, CDX 2026-12-17
            if ($e instanceof VippsAPIException && in_array((int) $e->responsecode, [402, 404], true)) return true;

            // Other lookup errors leave the outcome unknown. Block cancellation. CDX 2026-12-17
            $vipps->log(($hosted ? "Checkout: " : "") . sprintf(__("Cannot get status of %1\$d at %2\$s in woocommerce_cancel_unpaid_order, not allowing deletion: %3\$s", 'woo-vipps'), $order->get_id(), Vipps::CompanyName(), $e->getMessage()));
            return false;
        }

        // Allow cancellation if Vipps reports a cancelled payment. IOK 2025-10-07
        // A missing state leaves the payment unresolved. Keep the order pending
        // so the periodic job can check it again. CDX 2026-12-17
        return $gateway->interpret_vipps_order_status($result['state'] ?? null) === 'cancelled';
    }
}
