/* global jQuery */
/* Wallet button presentation for the shared classic checkout controller. CDX */
jQuery(($) => {
    'use strict';
    const boundSubmitButtons = new WeakSet();

    /** Keep the native WooCommerce submit control as the non-Vipps fallback. */
    function updateVippsButton($form) {
        const isVipps = $form.find('input[name="payment_method"]:checked').val() === 'vipps';
        const $vippsButton = $form.find('#vipps-classic-checkout-submit').first();
        const $normalButton = $form.find('#place_order').first();
        if (!$vippsButton.length || !$normalButton.length) return;
        $vippsButton.toggleClass('hidden', !isVipps)
            .prop('disabled', !isVipps)
            .attr('aria-hidden', isVipps ? 'false' : 'true')
            .attr('tabindex', isVipps ? '0' : '-1');
        $normalButton.toggleClass('hidden', isVipps)
            .attr('aria-hidden', isVipps ? 'true' : 'false');
    }

    function bindVippsButton($form) {
        const refresh = () => {
            updateVippsButton($form);
            const button = $form.find('#vipps-classic-checkout-submit').first()[0];
            if (!button || boundSubmitButtons.has(button)) return;

            // A click inside the nested web component may not activate the
            // outer native submit button in every browser. Capture that click
            // and use one explicit form submission instead of its default action.
            button.addEventListener('click', (event) => {
                if (button.disabled) return;
                event.preventDefault();
                const form = button.form || $form[0];
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(button.form === form ? button : undefined);
                } else {
                    $form.trigger('submit');
                }
            }, true);
            boundSubmitButtons.add(button);
        };
        $form.on('change.vippsButtons', 'input[name="payment_method"]', refresh);
        $(document.body).on('payment_method_selected.vippsButtons updated_checkout.vippsButtons', refresh);
        refresh();
    }

    const methods = window.VippsClassicCheckoutMethods || ['vipps'];
    window.initializeVippsClassicCheckout($, methods, bindVippsButton);
});
