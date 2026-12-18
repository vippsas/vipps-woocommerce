<?php
/**
 * Register the wallet and supply Express button markup for WooCommerce Blocks.
 * See payment/checkout/README.md. CDX 2026-12-18
 *
 * @package WooCommerce/Blocks
 * @since 3.0.0
 */

namespace Automattic\WooCommerce\Blocks\Payments\Integrations;

require_once __DIR__ . '/VippsStoreApiPaymentBridge.class.php';

final class Vipps extends AbstractPaymentMethodType {
	private $localized = 0;
	private static $store_api_payment_processor = null;
	protected $name = 'vipps';
	protected $payment_method_name = 'Vipps';
	protected $country = '';
	protected $brand_merged;
	public $vippsJSConfig = [];

	/**
	 * Load gateway settings and register the Store API bridge when Blocks initializes this integration.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_vipps_settings', [] );
		$this->payment_method_name = \WC_Gateway_Vipps::instance()->get_payment_method_name();
		$this->country = \WC_Gateway_Vipps::instance()->get_option('country');
		$this->brand_merged = \Vipps::$brand_merged;
		$this->register_store_api_payment_processor();
	}

	/**
	 * Register once at priority 10. Setting a result status here lets WooCommerce's
	 * legacy fallback at priority 999 skip calling process_payment a second time.
	 */
	protected function register_store_api_payment_processor() {
		if ( self::$store_api_payment_processor ) {
			return;
		}

		self::$store_api_payment_processor = $this;

		add_action(
			'woocommerce_rest_checkout_process_payment_with_context',
			array( $this, 'process_gutenberg_checkout_payment' ),
			10,
			2
		);
	}

	// Register this payment method IOK 2020-08-10
	/**
	 * Register the integration with the Blocks payment-method registry.
	 */
	public static function register() {
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $registry ) {
				$registry->register( new static() );
			}
		);
	}

	/**
	 * Expose the method to Blocks only when it is enabled in the gateway settings.
	 */
	public function is_active() {
		return filter_var( $this->get_setting( 'enabled', false ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Load the checkout component after shared gateway code; filemtime invalidates cached JavaScript.
	 */
	public function get_payment_method_script_handles() {
		// Will not use wp_set_script_translations yet, it seems to be not fully compatible with Loco Translate etc. Instead use
		// old-fashioned localize-script IOK 2020-08-11
		// wp_set_script_translations( 'wc-payment-method-vipps', 'woo-vipps' );
		// VippsLocale comes from the shared checkout configuration. CDX

		return [ \Vipps::register_blocks_payment_script() ];
	}

	/**
	 * Ask the Express frontend for the cart or checkout button through the Payment facade. CDX 2026-12-18
	 */
        public function get_express_checkout_button () {
            $context = 'checkout_gutenberg';
            if (is_cart()) {
                $context='cart_gutenberg';
            }

            ob_start();
            \Vipps::instance()->cart_express_checkout_button_html($context);
            $button = ob_get_clean();
            return $button;
        }

	/**
	 * Check cart support before exposing the merchant's express-checkout setting.
	 */
	public function show_express_checkout_button() {
		$gw = \Vipps::instance()->gateway();
		if ( ! $gw->cart_supports_express_checkout() ) return false;
		return $gw->show_express_checkout();
	}

	// Keep this callback on the integration so its existing hook identity stays intact. CDX
	public function process_gutenberg_checkout_payment( $context, $result ) {
		$bridge = new \VippsStoreApiPaymentBridge( $this->payment_method_name );
		$bridge->process( $context, $result );
	}

	/**
	 * Expose localized labels, branding and express eligibility as vipps_data for the JS component.
	 */
	public function get_payment_method_data() {
		$Vipps = \Vipps::instance();
		$payment_method = $this->brand_merged ? 'Vipps' : $this->payment_method_name;
		$brand = $payment_method === 'Vipps' ? 'vipps' : 'mobilepay';
		$blue = $this->brand_merged && \VippsBranding::uses_blue_branding($this->country);
		$logo = \VippsBrandImages::wallet_mark($payment_method, $blue);
		$language = $Vipps->resolve_html_button_language($Vipps->get_html_button_attrs_for_context()['language']);
		$this->vippsJSConfig['webcomponentLanguage'] = $language;

		$data = [
			'title'                 => $this->payment_method_name,
			'description'           => $this->get_setting( 'description' ),
			'iconsrc'               => apply_filters( 'woo_vipps_block_logo_url', $logo ),
			'brand'                 => apply_filters( 'woo_vipps_block_widget_brand', $brand ),
			'language'              => apply_filters( 'woo_vipps_block_widget_language', $language ),
			'show_express_checkout' => $this->show_express_checkout_button(),
			'country'               => $this->country,
			'expressbutton'         => $this->get_express_checkout_button(),
		];

		return $data;
	}
}
