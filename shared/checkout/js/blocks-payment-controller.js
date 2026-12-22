/**
 * Register one wallet or Recurring method in Woo's Checkout Block. Each call
 * lets the button and checkout event subscriber share one submission flag.
 * The SDK host is common to the page. Express buttons have separate handlers.
 * See shared/checkout/README.md and payment/checkout/README.md. CDX 2026-12-18
 */
window.registerVippsWidgetPaymentMethod = function (settings, method = 'vipps', filters = {}) {

// Imports
const { __ } = wp.i18n;
const { decodeEntities }  = wp.htmlEntities;
const { registerPaymentMethod }  = wc.wcBlocksRegistry;
const { registerExpressPaymentMethod }  = wc.wcBlocksRegistry;
const { applyFilters } = wp.hooks;
const { createElement, useEffect, useRef, useState } = wp.element;

// Recurring maps selected filter names. Unmapped filters run under the wallet names. CDX 2026-12-18

// Data
const expressMethod = method === 'vipps' ? 'vippsexpress' : `${method}_express`;
const filterName = (name) => filters[name] || name;
const defaultLabel = VippsLocale['Vipps'];
const label = decodeEntities(settings.title) || defaultLabel;
const iconsrc = settings.iconsrc || settings.logo;
const checkoutHandoff = window.createVippsPaymentHandoff({
        storageKey: `${method}CheckoutPaymentHandoff`
});

let submitting = false;
let setVippsCheckoutBusy = () => {};

/**
 * Report recoverable integration problems without logging routine checkout traffic.
 */
function warnVippsCheckout(message, data) {
        if (data === undefined) {
                console.warn('[Vipps Checkout Block]', message);
                return;
        }

        console.warn('[Vipps Checkout Block]', message, data);
}

/**
 * Report failures that prevent the SDK or Store API handoff from completing.
 */
function errorVippsCheckout(message, data) {
        if (data === undefined) {
                console.error('[Vipps Checkout Block]', message);
                return;
        }

        console.error('[Vipps Checkout Block]', message, data);
}

/**
 * Use the gateway localization dictionary, with a readable fallback for missing keys.
 */
function translate(key, fallback) {
        return VippsLocale?.[key] || fallback;
}

/**
 * Use the configured brand/title in customer-facing errors.
 */
function getPaymentMethodName() {
        return decodeEntities(settings.title || defaultLabel || '');
}

/**
 * Prefix fallback errors with the configured payment method name.
 */
function getPaymentMethodMessage(message) {
        return `${getPaymentMethodName()} ${message}`.trim();
}

/**
 * Accept object details and Store API key/value arrays from different response paths.
 */
function normalizeVippsCheckoutPaymentDetails(details) {
        if (!Array.isArray(details)) {
                return details || {};
        }

        return details.reduce((normalized, item) => {
                if (Array.isArray(item) && item.length >= 2) {
                        normalized[item[0]] = item[1];
                        return normalized;
                }

                if (item && typeof item === 'object') {
                        const key = item.key || item.name;

                        if (key) {
                                normalized[key] = item.value;
                        }
                }

                return normalized;
        }, {});
}

/**
 * Current Blocks events expose processingResponse.paymentDetails. Retain older
 * paymentResult shapes and raw Store API shapes for compatibility.
 */
function getVippsCheckoutPaymentDetails(data) {
        const rawDetails = data?.processingResponse?.paymentDetails ||
                data?.processingResponse?.payment_details ||
                data?.paymentResult?.paymentDetails ||
                data?.paymentResult?.payment_details ||
                data?.payment_result?.payment_details ||
                data?.payment_result?.paymentDetails ||
                {};
        const details = normalizeVippsCheckoutPaymentDetails(rawDetails);

        return details;
}

/**
 * Prefer widget-specific payment details; use the normal gateway redirect as a
 * fallback when checkout was processed through the legacy Store API adapter.
 * Recurring returns its agreement URL as a gateway redirect. The one-time
 * wallet bridge only processes the vipps method. CDX 2026-12-18
 */
function getVippsCheckoutPaymentUrl(data, details) {
        const paymentUrl = details.vippsPaymentUrl ||
                details.vipps_payment_url ||
                details.paymentUrl ||
                details.payment_url ||
                data?.redirectUrl ||
                data?.redirect_url ||
                '';

        return paymentUrl;
}

/**
 * Woo mounts the button and Content separately. Share the submission flag
 * within this method so only the button that submitted checkout can claim
 * the resulting URL. Release the spinner before opening payment. CDX 2026-12-18
 */
function setSubmitting(busy) {
        submitting = busy;
        window.setVippsPaymentBusy(busy, `${method}-checkout-block`);
        setVippsCheckoutBusy(busy);
}

/**
 * Open payment only after Woo supplies the URL. The success observer returns
 * an empty redirect without awaiting this function. Woo then considers checkout
 * complete even while payment is pending, so closing the dialog without a
 * redirect must reload checkout to enable another try. CDX 2026-12-22
 */
async function openPayment(paymentUrl) {
        checkoutHandoff.mark();
        if (!window.vipps?.trigger) {
                warnVippsCheckout('Widget SDK unavailable; falling back to full-page redirect.');
                window.location.assign(paymentUrl);
                return;
        }

        // The SDK can emit close after success or cancel, and reject open()
        // after reporting an error. Handle only the first outcome. CDX 2026-12-18
        let finished = false;
        function finish(outcome, redirectUrl, error) {
                if (finished) {
                        return;
                }
                finished = true;

                if (redirectUrl) {
                        if (outcome === 'success') {
                                window.showVippsSuccessRedirectOverlay('checkout-block-redirect');
                        }
                        window.location.assign(window.vippsParentRedirectUrl(redirectUrl));
                        return;
                }

                checkoutHandoff.clear();
                if (outcome === 'error') {
                        errorVippsCheckout('Could not open the payment widget.', error);
                } else if (outcome !== 'success') {
                        window.location.reload();
                }
        }

        try {
                window.ensureVippsWidgetHostStarted();
                await window.vipps.trigger(() => paymentUrl)
                        .on('success', (_close, url) => finish('success', url))
                        .on('cancel', (_close, url) => finish('cancel', url))
                        .on('close', () => finish('close'))
                        .on('error', error => finish('error', null, error))
                        .open();
        } catch (error) {
                finish('error', null, error);
        }
}

/**
 * Render the description and subscribe to Blocks checkout events. Payment setup
 * supplies request metadata. Only the submitting method handles checkout success.
 * Woo follows a merchant return URL directly. For a new payment, openPayment()
 * takes over navigation. Keep the observers on Content even if the description
 * is empty, since Woo mounts the submit button separately. CDX 2026-12-22
 */
const Content = (props) => {
	const { eventRegistration, emitResponse } = props;
	const { onPaymentSetup, onCheckoutSuccess, onCheckoutFail } = eventRegistration || {};
	const propsRef = useRef(props);
	const emitResponseRef = useRef(emitResponse);

	propsRef.current = props;
	emitResponseRef.current = emitResponse;

	// Blocks recreates eventRegistration during rendering. Depend on its stable
	// functions so subscription updates do not trigger a resubscription loop.
	useEffect(() => {
                // SUCCESS here means payment data is ready, not that payment has been collected.
                const unsubscribePaymentSetup = onPaymentSetup
                        ? onPaymentSetup(() => {

                        if (
                                propsRef.current.activePaymentMethod &&
                                propsRef.current.activePaymentMethod !== method
                        ) {
                                return true;
			}

			const response = {
				type: emitResponseRef.current.responseTypes.SUCCESS,
				meta: {
					paymentMethodData: {
						payment_method: method,
                                                vipps_checkout_widget: '1'
                                        }
                                }
                        };

                        return response;
                })
                        : () => {};

                const unsubscribeCheckoutSuccess = onCheckoutSuccess
                        ? onCheckoutSuccess((data) => {
                                if (!submitting) {
                                        return true;
                                }

                                setSubmitting(false);
                                const details = getVippsCheckoutPaymentDetails(data);
                                const returnUrl = details.vippsMerchantReturnUrl;
                                if (returnUrl) {
                                        checkoutHandoff.clear();
                                        return { type: emitResponseRef.current.responseTypes.SUCCESS, redirectUrl: returnUrl };
                                }

                                const paymentUrl = getVippsCheckoutPaymentUrl(data, details);
                                if (!paymentUrl) {
                                        return {
                                                type: emitResponseRef.current.responseTypes.ERROR,
                                                message: translate('missingPaymentUrl', getPaymentMethodMessage('did not return a payment URL.')),
                                                retry: true
                                        };
                                }

                                // Do not wait for the dialog to close before Woo completes checkout. CDX 2026-12-18
                                openPayment(paymentUrl);
                                return {
                                        type: emitResponseRef.current.responseTypes.SUCCESS,
                                        // WooCommerce completes checkout after this callback. An explicit
                                        // empty redirect clears its stored URL; the widget owns navigation.
                                        // SET_COMPLETE checks typeof redirectUrl === 'string', so omitting
                                        // this field (or returning true) would retain the gateway redirect.
                                        // See payment/checkout/README.md for the WooCommerce source references. CDX 2026-12-18
                                        redirectUrl: ''
                                };
                        })
                        : () => {};

                const unsubscribeCheckoutFail = onCheckoutFail
                        ? onCheckoutFail(() => {
                                if (submitting) {
                                        setSubmitting(false);
                                }
                                return true;
                        })
                        : () => {};

			return () => {
			unsubscribePaymentSetup();
			unsubscribeCheckoutSuccess();
			unsubscribeCheckoutFail();
		};
	}, [onPaymentSetup, onCheckoutSuccess, onCheckoutFail]);

        var content = createElement(
		'div',
		null,
		decodeEntities(settings.description || '')
	);
       return applyFilters(filterName('woo_vipps_checkout_description'), content, settings);
};

/**
 * Render the configured method name and logo through WooCommerce styling and plugin filters.
 */
const Label = props => {
        const { PaymentMethodLabel } = props.components;
        let textlabel = createElement( 'span', null, decodeEntities(settings.title || ''));
        let icon = createElement('img', { style: {display: 'inline-block'}, alt: decodeEntities(settings.title || ''), title: decodeEntities(settings.title || ''), className: 'vipps-payment-logo', src:iconsrc});
        let label =  createElement(PaymentMethodLabel, { text: textlabel, icon: icon });
        return applyFilters(filterName('woo_vipps_checkout_label'), label, settings);
};

/**
 * Render the server-generated Express button markup. The gateway's Express
 * script handles clicks and session creation separately from Blocks submission. CDX
 */
const ExpressCheckoutButton = props => {
        const ref = useRef(null);

        useEffect(() => {
                const root = ref.current;
                const li = root?.closest(`#express-payment-method-${expressMethod}`);
                const button = root?.querySelector('vipps-mobilepay-button');
                const compact = button?.getAttribute('compact');

                if (!li || !button || compact !== 'false' || typeof ResizeObserver !== 'function') {
                        return;
                }

                const observer = new ResizeObserver(([entry]) => {
                        const width = entry.contentRect.width;
                        const nextCompact = String(width < 250);
                        const previousCompact = button.getAttribute('compact');
                        if (previousCompact !== nextCompact) { button.setAttribute('compact', nextCompact); }
                });

                observer.observe(li);

                return () => { observer.disconnect(); };
        }, []);

        const expressbutton = createElement('div', { ref, dangerouslySetInnerHTML: { __html: settings.expressbutton }, className: 'vipps-express-container' });
        return applyFilters(filterName('woo_vipps_checkout_block_express_button'), expressbutton, settings);
};

/**
 * Validate and submit the order. Content opens payment only when Woo
 * supplies a payment URL for this submission. CDX 2026-12-18
 */
const VippsCheckoutPlaceOrderButton = (props) => {
        const {
                validate,
                onSubmit,
                disabled,
                waitingForProcessing,
                waitingForRedirect,
                isEditor,
                isPreview
        } = props;
        const [busy, setBusy] = useState(false);
        useEffect(() => {
                setVippsCheckoutBusy = setBusy;
                return () => {
                        if (setVippsCheckoutBusy === setBusy) {
                                setVippsCheckoutBusy = () => {};
                                window.setVippsPaymentBusy(false, `${method}-checkout-block`);
                        }
                };
        }, []);

        if (isEditor || isPreview) {
                return createElement('button', {
                        type: 'button',
                        disabled: true
                }, decodeEntities(settings.title || defaultLabel));
        }

        const isDisabled = disabled || waitingForProcessing || waitingForRedirect || busy || submitting;

        const handleClick = async (event) => {

                event.preventDefault();

                if (isDisabled || submitting) {
                        return;
                }

                const validationResult = validate
                        ? await validate()
                        : { hasError: false };

                // Another click can finish validation first. CDX 2026-12-18
                if (validationResult?.hasError || submitting) {
                        return;
                }
                if (!onSubmit) {
                        warnVippsCheckout('No onSubmit prop available on Vipps checkout button.');
                        return;
                }

                setSubmitting(true);
                try {
                        await onSubmit();
                } catch (error) {
                        setSubmitting(false);
                        errorVippsCheckout('Could not submit checkout.', error);
                }
        };

        const buttonProps = {
                type: 'button',
                brand: settings.brand || 'vipps',
                language: settings.language || 'no',
                verb: 'continue',
                variant: 'primary',
                branded: 'true',
                country: settings.country || 'NO',
                rounded: 'true',
                stretched: 'true',
                className: `vipps-checkout-widget-button${busy ? ' loading' : ''}`,
                disabled: isDisabled ? true : undefined,
                'aria-disabled': isDisabled ? 'true' : 'false',
                'aria-busy': busy ? 'true' : 'false',
                onClick: handleClick
        };

	return createElement('vipps-mobilepay-button', buttonProps);
};

/**
 * Combine the server cart/settings eligibility with the existing express visibility filter.
 */
const canMakeExpressPayment = (args) => {
 var candoit = settings.show_express_checkout;
 return applyFilters(filterName('woo_vipps_checkout_block_show_express_checkout'), candoit, settings);
};

/**
 * Preserve the plugin visibility filter; server-side availability is supplied by the PHP integration.
 */
const canMakePayment = (args) => {
 var candoit = true;
 return applyFilters(filterName('woo_vipps_checkout_block_show_vipps'), candoit, settings);
};

/**
 * Register the normal method with its own submit button. The Express entry
 * displays markup for a separate purchase flow. CDX 2026-12-18
 */
const VippsPaymentMethod = {
      name: method,
      label: createElement(Label, null),
      content: createElement(Content, null),
      edit: createElement(Content, null),
      placeOrderButton: VippsCheckoutPlaceOrderButton,
      icons: null,
      canMakePayment: canMakePayment,
      ...(settings.supports ? { supports: { features: settings.supports } } : {}),
      ariaLabel: label
};
const VippsExpressPaymentMethod = {
      name: expressMethod,
      content: createElement(ExpressCheckoutButton, null),
      edit: createElement(ExpressCheckoutButton, null),
      paymentMethodId: method,
      canMakePayment: canMakeExpressPayment,
};

registerPaymentMethod(VippsPaymentMethod);
if (method === 'vipps' || settings.expressbutton) registerExpressPaymentMethod(VippsExpressPaymentMethod);


};
