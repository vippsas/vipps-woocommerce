<?php

// Check merchant selection and webhook maintenance without contacting Vipps. CDX 2026-12-15
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', dirname(__DIR__) . '/');
define('DAY_IN_SECONDS', 86400);
define('VIPPS_TEST_MODE', in_array('--forced-test', $argv, true));
class WC_Payment_Gateway {}
require ABSPATH . 'payment/Vipps.class.php';
require ABSPATH . 'payment/gateways/WC_Gateway_Vipps.class.php';

function expect($actual, $expected, $label) {
    if ($actual !== $expected) throw new RuntimeException($label . ' got ' . var_export($actual, true));
}
function __($text, $domain) { return $text; }
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['cache'][$key] = $value; }
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function update_option($key, $value, $autoload) { $GLOBALS['options'][$key] = $value; }

function sanitize_title($value) { return (string) $value; }

class KeysetGateway extends WC_Gateway_Vipps {
    public $settings = [
        'country'=>'NO', 'testmode'=>'no',
        'merchantSerialNumber'=>'101', 'clientId'=>'live', 'secret'=>'live-secret', 'Ocp_Apim_Key_eCommerce'=>'live-key',
        'merchantSerialNumber_test'=>'202', 'clientId_test'=>'test', 'secret_test'=>'test-secret', 'Ocp_Apim_Key_eCommerce_test'=>'test-key',
    ];
    public $errors = [];
    public function __construct() {
        $this->apiurl = 'live';
        $this->testapiurl = 'test';
    }
    public function get_option($key) { return $this->settings[$key] ?? ''; }
    public function webhook_callback_url() { return 'shop'; }
    public function log($what, $type='info') { $this->errors[] = $what; }
}

// Also run with --forced-test to exercise VIPPS_TEST_MODE with the UI setting off.
// Keep a warm keyset and token cache to catch accidental use of old keys. CDX 2026-12-22
function check_incomplete_test_settings() {
    $gateway = new KeysetGateway();
    if (!VIPPS_TEST_MODE) $gateway->settings['testmode'] = 'yes';
    $client = $gateway->api = new VippsApi($gateway);
    $gateway->get_keyset();
    $order = new class {
        public $msn = '';
        public function get_meta($key) { return $this->msn; }
        public function get_id() { return 42; }
    };
    expect($client->get_start_msn($order), '202', 'complete test account');
    $valid = $gateway->settings;
    foreach ([['merchantSerialNumber_test',''], ['clientId_test',''], ['secret_test',''],
              ['Ocp_Apim_Key_eCommerce_test',''], ['merchantSerialNumber_test','101']] as [$key, $value]) {
        $gateway->settings = $valid;
        $gateway->settings[$key] = $value;
        expect($gateway->apiurl(), 'test', 'default endpoint stays in test mode');
        foreach (['', '101'] as $previous) {
            $order->msn = $previous;
            try {
                $client->get_start_msn($order);
                throw new RuntimeException("accepted invalid test settings: $key");
            } catch (VippsAPIConfigurationException $e) {
                expect(str_contains($e->getMessage(), 'test'), true, 'diagnostic identifies test configuration');
            }
        }
        [$ok, $message] = $gateway->check_connection();
        expect($ok, false, 'invalid test configuration');
        expect(str_contains($message, 'test MSN'), true, 'explain missing test credentials to the merchant');
        expect($client->get_payment_msn($order), '101', 'existing live payment keeps its merchant');
        expect($gateway->apiurl('101'), 'live', 'explicit live endpoint remains available');
    }
    echo "Incomplete test merchant checks passed.\n";
}
if (VIPPS_TEST_MODE) {
    check_incomplete_test_settings();
    exit;
}

$gateway = new KeysetGateway();
unset($gateway->settings['secret_test']);
expect(array_keys($gateway->get_keyset()), [101], 'incomplete test credentials excluded');
// This live-only transient also represents the cache from the previous version. CDX 2026-12-15
$gateway = new KeysetGateway();
expect(array_keys($gateway->get_keyset()), [101,202], 'recover missing test merchant');
expect($gateway->get_merchant_serial(), '101', 'live selected');
expect($gateway->apiurl('202'), 'test', 'test endpoint in live mode');
expect($gateway->get_key('202'), 'test-key', 'test credentials in live mode');
$gateway = new KeysetGateway();
$gateway->settings['testmode'] = 'yes';
expect($gateway->get_merchant_serial(), '202', 'test selected');
expect($gateway->apiurl('101'), 'live', 'live endpoint in test mode');
expect($gateway->get_secret('101'), 'live-secret', 'live credentials in test mode');

$gateway->api = new class {
    public $remote = [], $deleted = [], $registered = [];
    public function get_webhooks($msn) { return $this->remote[$msn]; }
    public function delete_webhook($msn, $id) { $this->deleted[] = [$msn, $id]; }
    public function register_webhook($msn, $url) {
        $this->registered[] = $msn;
        if ($msn === 101) throw new Exception('unavailable');
        return ['id'=>'new', 'secret'=>'test-hook'];
    }
};
$live = ['id'=>'live', 'url'=>'shop', 'secret'=>'live-hook'];
$test = ['id'=>'test', 'url'=>'shop', 'secret'=>'test-hook'];
$options['_woo_vipps_webhooks'] = [101=>['live'=>$live], 202=>['test'=>$test]];
$gateway->api->remote = [
    101=>['webhooks'=>[$live, ['id'=>'duplicate', 'url'=>'shop']]],
    202=>['webhooks'=>[$test, ['id'=>'other', 'url'=>'another shop']]],
];
$gateway->initialize_webhooks();
expect($gateway->api->deleted, [[101,'duplicate']], 'delete only within originating merchant');
$gateway->api->remote = [101=>['webhooks'=>[$live]], 202=>false];
$gateway->initialize_webhooks();
expect($gateway->api->registered, [], 'failed fetch does not trigger registration');
expect($gateway->get_local_webhook(202), $test, 'retain local secret after fetch failure');
$gateway->api->remote = [101=>['webhooks'=>[]], 202=>['webhooks'=>[]]];
$gateway->initialize_webhooks();
expect($gateway->api->registered, [101,202], 'registration continues after merchant error');
expect(count($gateway->errors), 1, 'registration error logged');
expect($gateway->get_local_webhook(202)['id'], 'new', 'successful registration saved');
expect($gateway->get_local_webhook(101), $live, 'failed registration retains existing secret');
echo "Payment keysets and independent webhook maintenance passed.\n";

// Hosted Checkout can resume from the saved iframe without going through process_payment(). CDX 2026-12-15
require ABSPATH . 'payment/vipps_checkout/VippsCheckout.class.php';
class WC_Session {
    public function get($key) { return $key === 'vipps_checkout_current_pending' ? 42 : null; }
}
function WC() { return (object) ['session'=>new WC_Session()]; }
function wc_get_order($id) { return $GLOBALS['pending']; }
class HostedResume extends VippsCheckout {
    public function gateway() { return $GLOBALS['gateway']; }
    public function log($what, $type='info') { $this->gateway()->log($what, $type); }
    public $timeout = false;
    public function get_vipps_checkout_status($order) {
        if ($this->timeout) throw new TemporaryVippsAPIException('Token request timed out');
        return ['sessionState'=>'SessionCreated'];
    }
    public function resume() { return $this->vipps_checkout_current_pending_session(); }
}
class WC_Order {
    public $paid = null;
    public $completed = null;
    public function get_date_paid($context) { return $this->paid; }
    public function get_date_completed($context) { return $this->completed; }
    public $method = 'vipps';
    public function get_payment_method() { return $this->method; }
    public $meta = ['_vipps_msn'=>'101', '_vipps_checkout_session'=>['token'=>'live-session']];
    public function get_id() { return 42; }
    public function get_status() { return 'pending'; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
}
$pending = new WC_Order();
$gateway->api = new VippsApi($gateway);
$hosted = new HostedResume();
$result = $hosted->resume();
expect(isset($result['error']), true, 'refuse hosted restart across environments');
expect($result['session'], false, 'withhold live iframe token');
$gateway->settings['testmode'] = 'no';
expect($hosted->resume()['session']['token'], 'live-session', 'same-environment hosted resume');
$hosted->timeout = true;
expect(isset($hosted->resume()['error']), true, 'token timeout stops hosted resume');
$hosted->timeout = false;
expect($hosted->resume()['session']['token'], 'live-session', 'retry after timeout retains hosted session');
$pending->completed = new DateTime();
expect($hosted->resume()['session'], false, 'reopened order cannot reuse hosted iframe');
$pending->completed = null;
echo "Hosted Checkout resume checks passed.\n";

// The label follows the payment even after a mode switch. CDX 2026-12-15
function esc_html__($text, $domain) { return htmlspecialchars($text); }
class AdminOrderVipps extends Vipps {
    public function __construct() {}
    public function gateway() { return $GLOBALS['gateway']; }
}
$admin = new AdminOrderVipps();
$pending->meta['_vipps_msn'] = '202';
ob_start();
$admin->admin_test_order_badge($pending);
$badge = ob_get_clean();
expect(trim(strip_tags($badge)), 'Vipps test order', 'test order in live mode');
ob_start();
$pending->method = 'cod';
$admin->admin_test_order_badge($pending);
$pending->method = 'vipps';
$gateway->settings['testmode'] = 'yes';
foreach (['101', '999', ''] as $msn) {
    $pending->meta['_vipps_msn'] = $msn;
    $admin->admin_test_order_badge($pending);
}
expect(ob_get_clean(), '', 'no unrelated, live or inferred test badges');
echo "Test payment admin labels passed.\n";

// Omitted and empty MSNs must follow the active merchant even when both tokens
// and an old unscoped cache entry exist. CDX 2026-12-22
$gateway = new KeysetGateway();
$client = new VippsApi($gateway);
foreach (['101', '202', ''] as $msn) {
    $cache['_vipps_app_token_' . $msn] = ['access_token'=>'token-'.$msn, 'expires_on'=>time()+600];
}
expect($client->get_access_token(), 'token-101', 'default live token');
expect($gateway->apiurl(''), 'live', 'default live endpoint');
$gateway->settings['testmode'] = 'yes';
expect($client->get_access_token(''), 'token-202', 'empty MSN uses test token');
expect($client->get_access_token(), 'token-202', 'default token after mode switch');
expect($gateway->apiurl(), 'test', 'default endpoint after mode switch');
expect($client->get_access_token('101'), 'token-101', 'explicit live token in test mode');
$gateway->settings['merchantSerialNumber_test'] = '';
expect($gateway->apiurl(), 'test', 'missing test MSN keeps default test endpoint');
try {
    $client->get_access_token();
    throw new RuntimeException('expected missing test credentials');
} catch (VippsAPIConfigurationException $e) {
    expect($gateway->apiurl('101'), 'live', 'explicit live endpoint remains available');
}
echo "Default token and endpoint selection passed.\n";

check_incomplete_test_settings();
