<?php
/**
 * Register card payment for WooCommerce Blocks. Woo follows the gateway redirect.
 * See payment/checkout/README.md. CDX 2026-12-18
 *
 * @package WooCommerce/Blocks
 * @since 3.0.0
 */


namespace Automattic\WooCommerce\Blocks\Payments\Integrations;

final class VippsCard extends AbstractPaymentMethodType {
        private $localized=0;
	protected $name = 'vipps_card';
        protected $payment_method_name = "";
        protected $description = "";

	/** Read card gateway settings and labels for the Blocks registration. */
	public function initialize() {
                $gw = \WC_Gateway_VippsCard::instance();
		$this->settings = get_option( 'woocommerce_vipps_card_settings', [] );
                $this->payment_method_name =  $gw->get_title();
                $this->description =  $gw->get_option('description');
	}

        // Register this payment method IOK 2020-08-10
        /** Register the card integration separately from the Vipps widget method. */
        public static function register() {
            add_action( 'woocommerce_blocks_payment_method_type_registration', 
                        function ($registry) {
                            $registry->register(new static());
            });
        }

	/** Only offer the method when the card gateway is enabled. */
	public function is_active() {
		return filter_var( $this->get_setting( 'enabled', false ), FILTER_VALIDATE_BOOLEAN );
	}
	/** Load the card presentation component after shared gateway code, with cache invalidation. */
	public function get_payment_method_script_handles() {

                $version = filemtime(dirname(__FILE__) . "/js/wc-payment-method-vipps-card.js");
                $path = plugins_url('js/wc-payment-method-vipps-card.js', __FILE__);
                $handle = 'wc-payment-method-vipps-card';
                $dependencies = ['wp-hooks', 'wp-i18n', 'wp-html-entities', 'wp-element', \VippsCheckoutAssets::register_checkout_config()];

                wp_register_script($handle, $path, $dependencies,$version,true);


                // Will not use wp_set_script_translations yet, it seems to be not fully compatible with Loco Translate etc. Instead use
                // old-fashioned localize-script IOK 2020-08-11
                // wp_set_script_translations( 'wc-payment-method-vipps', 'woo-vipps' );
                // VippsLocale comes from the shared checkout configuration. CDX

		return [ 'wc-payment-method-vipps-card' ];
	}

	/**
	 * Supply vipps_card_data to the JS component. Payment processing stays with
	 * WooCommerce's legacy gateway adapter; this class does not take over redirects.
	 */
	public function get_payment_method_data() {
                $logo = \VippsBrandImages::card_mark();

		return [
			'title'                    => $this->payment_method_name,
			'description'              => $this->description,
                        'iconsrc'                  => apply_filters('woo_vipps_card_block_logo_url', $logo)
		];
	}
}
