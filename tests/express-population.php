<?php

// Exercise both public entry points without loading a shop or creating real accounts. CDX 2026-12-15
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
define('WC_VERSION', '9.0');
class WC_Payment_Gateway {}
class VippsWooLogin {}
require ABSPATH . 'shared/shared.php';
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function WC() { return $GLOBALS['wc']; }
function is_user_logged_in() { return false; }
function get_userdata($id) { return (object) ['roles' => ['customer']]; }
function user_can($id, $capability) { return false; }
class WP_User {
    public $user_login = 'buyer';
    public function __construct(public $ID) {}
}
function wp_set_current_user($id, $login) { $GLOBALS['login_events'][] = ['user', $id]; }
function wp_set_auth_cookie($id) { $GLOBALS['login_events'][] = ['cookie', $id]; }
function email_exists($email) { return $GLOBALS['existing']; }
function get_user_by($key, $email) { return (object) ['ID' => 7]; }
function is_multisite() { return false; }
function wp_generate_password() { return 'fixture'; }
function wc_create_new_customer($email, $username, $password, $data) {
    expect([$email, $username], ['buyer@example.test', 'buyer'], 'new account fields');
    return 8;
}
function is_wp_error($result) { return false; }
function wp_update_user($data) {}
function wc_get_order($id) { return $GLOBALS['order']; }
function get_user_meta($id, $key, $single) { return $GLOBALS['profile'][$key] ?? ''; }
function update_user_meta($id, $key, $value) { $GLOBALS['profile'][$key] = $value; }
function apply_filters($name, $value, ...$args) {
    if ($name === 'woo_vipps_express_checkout_new_username') return 'buyer';
    return $value;
}
function do_action($name, ...$args) {
    if ($name === 'woo_vipps_express_checkout_new_customer') $GLOBALS['created'] = $args[0]->id;
    if ($name === 'woo_vipps_set_order_shipping_details') {
        expect($args[0]->get_meta('_vipps_shipping_set'), '', 'completion after hook');
        $GLOBALS['hooks']++;
    }
}
class FinalizationGateway extends WC_Gateway_Vipps {
    public function __construct() {}
    public function get_option($name, $default = '') { return $GLOBALS['settings'][$name] ?? 'no'; }
}
class FinalizationVipps extends Vipps {
    public function __construct() {}
    public function gateway() { return $GLOBALS['gateway']; }
}
class WC_Countries {
    public function get_base_country() { return 'NO'; }
}
class WC_Customer {
    public $locations = [];
    public function __construct(public $id) {}
    public function get_id() { return $this->id; }
    public function set_billing_email($value) {}
    public function set_email($value) {}
    public function set_billing_location(...$args) { $this->locations['billing'] = $args; }
    public function set_shipping_location(...$args) { $this->locations['shipping'] = $args; }
}
class WC_Order {
    public $id = 42;
    public $meta = ['_vipps_express_checkout' => true], $fields = [];
    public function get_id() { return $this->id; }
    public function get_payment_method() { return 'vipps'; }
    public function get_user_id() { return $this->fields['customer_id'] ?? 0; }
    public function get_total() { return 100; }
    public function get_items($type) { return []; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function delete_meta_data($key) { unset($this->meta[$key]); }
    public function save() {}
    public function save_meta_data() {}
    public function __call($name, $args) {
        $key = substr($name, 4);
        if (str_starts_with($name, 'set_')) $this->fields[$key] = $args[0];
        else return $this->fields[$key] ?? '';
    }
}

$wc = (object) ['customer' => new WC_Customer(0)];
$gateway = new FinalizationGateway();
$vipps = new FinalizationVipps();
$settings = ['checkout_phone_transformation' => 'strip_country_code', 'expresscreateuser' => 'yes'];
$hooks = 0;
expect(VippsExpress::is_order_populated(new WC_Order()), false, 'partial order starts unpopulated');
$order = new WC_Order();

// Cancellation can expose an email-only ePayment response without shipping details. CDX 2026-12-15
foreach ([['email' => 'buyer@example.test'], ['firstName' => 'A', 'lastName' => 'B']] as $contact) {
    $details = $gateway->ensure_userDetails(['userDetails' => $contact], $order);
    $details = $gateway->normalizeShippingDetails($details, $order);
    foreach (['firstName', 'lastName', 'email'] as $key) {
        expect($details['userDetails'][$key] ?? null, $contact[$key] ?? '', 'normalized user ' . $key);
        expect($details['shippingDetails']['address'][$key] ?? null, $contact[$key] ?? '', 'shipping fallback ' . $key);
    }
}

// Address-free Express supplies the same contact and subject in two formats. CDX 2026-12-18
$contact = ['firstName' => 'Buyer', 'lastName' => 'Test', 'email' => 'buyer@example.test', 'mobileNumber' => '4712345678'];
foreach ([['profile' => ['sub' => 'fixture']], ['sub' => 'fixture']] as $subject) {
    $details = $gateway->ensure_userDetails(['userDetails' => $contact] + $subject, $order);
    $details = $gateway->normalizeShippingDetails($details, $order);
    expect($details['userDetails']['sub'], 'fixture', 'Express poll and webhook subject');
    expect($details['shippingDetails']['address']['email'], $contact['email'], 'address-free contact');
    expect($details['shippingDetails']['address']['addressLine1'], '', 'no street without address scope');
}
$checkoutOrder = new WC_Order();
$checkoutOrder->update_meta_data('_vipps_checkout', true);
$details = $gateway->ensure_userDetails(['userDetails' => $contact, 'sub' => 'payer'], $checkoutOrder);
expect($details['userDetails']['sub'], '', 'hosted payer may differ from billing customer');

$billing = ['email' => 'buyer@example.test', 'firstName' => 'A', 'lastName' => 'B', 'phoneNumber' => '4746123456',
    'streetAddress' => 'Gate 1', 'postalCode' => '1430', 'city' => 'Ås', 'country' => 'NO'];
$hosted = $gateway->ensure_userDetails(['billingDetails' => $billing, 'shippingDetails' => ['firstName' => 'Recipient'] + $billing], $order);
$hosted = $gateway->normalizeShippingDetails($hosted, $order);
expect($hosted['userDetails']['firstName'], 'A', 'hosted billing contact');
expect($hosted['userDetails']['mobileNumber'], $billing['phoneNumber'], 'hosted phone alias');
expect($hosted['shippingDetails']['address']['firstName'], 'Recipient', 'preserve shipping recipient');
expect($hosted['shippingDetails']['address']['addressLine1'], 'Gate 1', 'hosted street alias');

$express = $gateway->ensure_userDetails([
    'userDetails' => ['firstName' => 'Buyer', 'mobileNumber' => '4712345678'],
    'profile' => ['sub' => 'fixture'],
    'shippingDetails' => ['shippingOptionId' => 'pickup:2', 'address' => ['addressLine1' => 'Gate 2', 'postCode' => '1430', 'country' => 'NO']],
], $order);
$express = $gateway->normalizeShippingDetails($express, $order);
expect($express['userDetails']['sub'], 'fixture', 'Express profile subject');
expect($express['shippingDetails']['address']['phoneNumber'], '4712345678', 'Express phone fallback');
expect($express['shippingDetails']['shippingMethodId'], 'pickup:2', 'Express method alias');
expect($express['shippingDetails']['address']['postalCode'], '1430', 'Express postcode alias');

$gateway->set_order_shipping_details($order, ['address' => ['streetAddress' => '']], $billing, $billing, ['customConsentProvided' => true], false);
expect($order->get_shipping_address_1(), 'Gate 1', 'empty shipping uses billing');
expect($order->get_billing_phone(), '46123456', 'strip country code once');
expect($wc->customer->locations['shipping'], ['NO', '', '1430', 'Ås'], 'VAT destination');
expect($order->get_meta('_vipps_custom_consent_provided'), 1, 'consent');
expect($order->get_user_id(), 0, 'assignment skipped');
expect($gateway->set_order_shipping_details($order, [], []), true, 'already finalized');
expect($hooks, 1, 'final hook once');
expect(VippsExpress::is_order_populated($order), true, 'address-only order populated');
$retry = clone $order;
$retry->delete_meta_data('_vipps_express_checkout');
expect(VippsExpress::is_order_populated($retry), true, 'populated order stays populated on retry');

// Compare line two with the first line after normalizing each API's address keys. CDX 2026-12-15
foreach (['addressLine1', 'streetAddress', 'street_address'] as $key) {
    $address = $gateway->canonicalize_vipps_address([$key => 'Gate 1', 'addressLine2' => 'Gate 1'], $billing);
    expect($address['addressLine2'], '', 'duplicate second line for ' . $key);
}
$delivery = ['addressLine1' => 'Gate 1', 'addressLine2' => 'Floor 2', 'country' => 'NO'];
$invoice = $billing + ['addressLine2' => 'Unit 3'];
$twoLines = new WC_Order();
$gateway->set_order_shipping_details($twoLines, ['address' => $delivery], $billing, $invoice, null, false);
expect($twoLines->get_shipping_address_2(), 'Floor 2', 'distinct shipping line');
expect($twoLines->get_billing_address_2(), 'Unit 3', 'distinct billing line');

$order->meta['_vipps_checkout'] = true;
expect($vipps->express_checkout_get_vipps_customer($order), null, 'hosted creation disabled independently');
$settings['checkoutcreateuser'] = 'yes';
$existing = true;
expect($vipps->express_checkout_get_vipps_customer($order)->id, 7, 'existing customer');
expect($order->get_user_id(), 7, 'existing customer assigned');
$order->set_customer_id(0);
unset($order->meta['_vipps_checkout']);
$existing = false;
expect($vipps->express_checkout_get_vipps_customer($order)->id, 8, 'new customer');
expect($order->get_user_id(), 8, 'new customer assigned');
expect($profile['shipping_city'], 'Ås', 'new customer address');
expect($created, 8, 'new customer hook');

// An empty normalized subject must not mark an account as connected. CDX 2026-12-18
(new ReflectionProperty(Vipps::class, 'instance'))->setValue(null, $vipps);
$existing = true;
foreach (['', 'fixture'] as $subject) {
    $profile = [];
    $order = new WC_Order();
    $gateway->set_order_shipping_details($order, ['address' => $delivery], $billing + ['sub' => $subject], $billing);
    expect($profile['_vipps_phone'], '46123456', 'phone stored independently of subject');
    expect($profile['_vipps_id'] ?? null, $subject ?: null, 'store only a nonempty subject');
    expect($profile['_vipps_just_connected'] ?? null, $subject ? 1 : null, 'connection requires a subject');
}
// Hosted Checkout accepts an editable email. Only a customer created for this
// order in the return request may be signed in automatically. CDX 2026-12-18
$login_events = [];
$existing = true;
$order = new WC_Order();
$order->meta['_vipps_checkout'] = true;
$order->set_billing_email('buyer@example.test');
$vipps->maybe_log_in_user($order);
expect($login_events, [], 'hosted email match cannot sign in an existing customer');
$order->set_customer_id(8);
$vipps->maybe_log_in_user($order);
expect($login_events, [], 'hosted assignment from an earlier request cannot authorize login');

$existing = false;
$order->set_customer_id(0);
$vipps->express_checkout_get_vipps_customer($order);
$other = clone $order;
$other->id = 43;
$vipps->maybe_log_in_user($other);
expect($login_events, [], 'new customer login is specific to one order');
$vipps->maybe_log_in_user(clone $order);
expect($login_events, [['user', 8], ['cookie', 8]], 'new hosted customer on return after order reload');
$login_events = [];
$vipps->maybe_log_in_user($order);
expect($login_events, [], 'hosted login cannot be reused');
$order->id = 44;
$order->set_customer_id(0);
$vipps->express_checkout_get_vipps_customer($order);
$order->set_customer_id(7);
$vipps->maybe_log_in_user($order);
expect($login_events, [], 'hosted login cannot follow a change of customer');
unset($order->meta['_vipps_checkout']);
$vipps->maybe_log_in_user($order);
expect($login_events, [['user', 7], ['cookie', 7]], 'ordinary Express login unchanged');
echo "Address fallback, VAT location, completion, customer assignment and login passed.\n";
