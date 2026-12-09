/* Shared loading UI for express checkout and the Checkout Block. */
(() => {
    const busyOwners = new Set();

    /** Reuse the existing overlay markup and CSS, including gateway branding. */
    function ensureSpinner() {
        let overlay = document.querySelector(".vippsoverlay");
        if (overlay) {
            return overlay;
        }
        const country = String(window.VippsConfig?.country || "NO");
        const flavour = (country == "FI" || country == "DK") ? "blue" : "orange";

        const spinner = document.createElement("div");
        spinner.id = "floatingCirclesG";
        spinner.className = `vippsspinner ${flavour}`.trim();

        for (let i = 1; i <= 8; i += 1) {
            const circle = document.createElement("div");
            circle.className = "f_circleG";
            circle.id = `frotateG_${String(i).padStart(2, "0")}`;
            spinner.append(circle);
        }

        overlay = document.createElement("div");
        overlay.className = "vippsoverlay";
        overlay.append(spinner);
        document.body.append(overlay);
        return overlay;
    }

    /**
     * CSS shows the overlay while body.processing is present. Track each flow
     * separately so clearing one flow cannot hide another flow's loading UI.
     */
    window.setVippsPaymentBusy = (busy, owner) => {
        if (busy) {
            ensureSpinner();
            busyOwners.add(owner);
        } else {
            busyOwners.delete(owner);
        }
        document.body.classList.toggle("processing", busyOwners.size > 0);
    };

    /** Keep the completed-payment page covered while its return URL loads. */
    window.showVippsSuccessRedirectOverlay = (owner) => {
        window.setVippsPaymentBusy(true, owner);
        const overlay = ensureSpinner();
        overlay.style.position = "fixed";
        overlay.style.inset = "0";
        overlay.style.zIndex = "2147483647";
        overlay.style.pointerEvents = "auto";
        overlay.style.background = "rgba(255, 255, 255, 0.88)";
        overlay.classList.add("vipps-redirecting");

        let status = overlay.querySelector(".vipps-redirect-status");
        if (!status) {
            status = document.createElement("p");
            status.className = "vipps-redirect-status";
            status.setAttribute("role", "status");
            status.setAttribute("aria-live", "polite");
            overlay.insertBefore(status, overlay.querySelector(".vippsspinner"));
        }
        status.textContent = window.VippsLocale?.paymentSuccessfulRedirecting ||
            "Payment successful. Redirecting…";
    };
})();
(() => {
    /**
     * Share one desktop widget host between express checkout and the Blocks method.
     * Leave the flag unset when the SDK is unavailable so a later caller can retry.
     * Starting a host does not suppress WooCommerce's own checkout redirect.
     */
    function ensureVippsWidgetHostStarted() {
        if (window.__vippsWidgetHostStarted) {
            return;
        }

        if (!window.vipps?.host) {
            return;
        }

        window.vipps.host().start();
        window.__vippsWidgetHostStarted = true;
    }

    /**
     * Keep pointer interaction with the SDK backdrop inside the modal. The SDK
     * suppresses the final click, but focus normally changes on pointerdown or
     * mousedown; that would make the merchant window appear to have been revisited.
     */
    function preventVippsBackdropFocus(event) {
        const target = event.target;
        if (
            target instanceof HTMLDialogElement &&
            target.id === "vipps-trigger-dialog" &&
            target.open
        ) {
            event.preventDefault();
        }
    }

    document.addEventListener("pointerdown", preventVippsBackdropFocus, true);
    document.addEventListener("mousedown", preventVippsBackdropFocus, true);
    document.addEventListener("contextmenu", preventVippsBackdropFocus, true);

    window.ensureVippsWidgetHostStarted = ensureVippsWidgetHostStarted;
})();

/* Shared purchase confirmation UI. No payment adapter or Checkout class is required. */
(() => {
    /** Build the reusable WooCommerce confirmation dialog before any checkout starts. */
    function createVippsMobilepayDialog() {
        const actionDialog = document.createElement("dialog");
        const actionForm = document.createElement("form");
        const actionHtml = document.createElement("div");
        const actionMessage = document.createElement("div");
        const dialogActions = document.createElement("div");
        const actionCancel = document.createElement("button");
        const actionConfirm = document.createElement("vipps-mobilepay-button");

        actionDialog.className = "vipps-mobilepay-dialog";
        actionDialog.id = "action-required-dialog";
        actionForm.id = "vippsdata";
        actionForm.className = "woocommerce-checkout";
        actionForm.method = "dialog";
        actionHtml.id = "action-required-html";
        actionMessage.id = "action-required-message";
        actionMessage.className = "vipps-form-message";
        actionMessage.setAttribute("role", "alert");
        actionMessage.setAttribute("aria-live", "polite");
        actionMessage.hidden = true;
        dialogActions.className = "dialog-actions";

        actionCancel.id = "action-required-cancel";
        actionCancel.type = "button";
        actionCancel.className = "dialog-close";
        actionCancel.setAttribute("aria-label", window.VippsLocale?.cancel || "Cancel");
        actionCancel.title = window.VippsLocale?.cancel || "Cancel";
        actionCancel.textContent = "×";

        actionConfirm.id = "action-required-confirm";
        actionConfirm.setAttribute("brand", window.VippsConfig?.paymentMethodSlug ?? 'vipps');
        actionConfirm.setAttribute("language", window.VippsConfig?.webcomponentLanguage);
        actionConfirm.setAttribute("country", window.VippsConfig?.country);
        actionConfirm.setAttribute("verb", "continue");
        actionConfirm.setAttribute("variant", "primary");
        actionConfirm.setAttribute("type", "button");
        actionConfirm.setAttribute("branded", "true");
        actionConfirm.setAttribute("rounded", "true");

        dialogActions.append(actionConfirm);
        actionForm.append(actionHtml, actionMessage, dialogActions);
        actionDialog.append(actionCancel, actionForm);
        document.body.append(actionDialog);

        return {
            dialog: actionDialog,
            form: actionForm,
            html: actionHtml,
            message: actionMessage,
            cancel: actionCancel,
            confirm: actionConfirm
        };
    }

    window.createVippsMobilepayDialog = createVippsMobilepayDialog;
})();
(() => {
    /** Keep form validation separate from the purchase attempt that uses it. */
    function createVippsConfirmationValidation(dialogUi, options = {}) {
        const translate = options.translate || ((key, fallback) => window.VippsLocale?.[key] || fallback);
        return { validate, clear: clearDialogValidation, setMessage: setDialogValidationMessage };

        /** Combine browser, terms, and integration validation before resubmitting. */
        function validate() {
            clearDialogValidation();

            let validation = validateTermsAndConditions(dialogUi.form);

            if (!dialogUi.form.checkValidity()) {
                dialogUi.form.reportValidity();
                validation = false;
                setDialogValidationMessage(translate(
                    "correctHighlightedFields",
                    "Please correct the highlighted fields."
                ));
            }

            if (typeof options.validate === "function") {
                validation = options.validate(validation, dialogUi.form);
            }

            if (!validation && !dialogUi.message.textContent) {
                setDialogValidationMessage(translate(
                    "checkFormBeforeContinuing",
                    "Please check the form before continuing."
                ));
            }

            if (validation) {
                clearDialogValidation();
            }

            return Boolean(validation);
        }

        /** Require acceptance when WooCommerce included a terms checkbox. */
        function validateTermsAndConditions(form) {
            const termsBoxes = Array.from(
                form.querySelectorAll('.input-checkbox[name="terms"], input[name="terms"]')
            );

            if (termsBoxes.length === 0) {
                return true;
            }

            const accepted = termsBoxes.some((termsBox) => termsBox.checked);
            termsBoxes.forEach((termsBox) => {
                const container = termsBox.closest(".validate-required");

                if (container) {
                    container.classList.toggle("woocommerce-invalid", !accepted);
                    container.classList.toggle(
                        "woocommerce-invalid-required-field",
                        !accepted
                    );
                }
            });

            if (!accepted) {
                setDialogValidationMessage(translate(
                    "termsAndConditionsError",
                    "Please accept the terms and conditions."
                ));
            }

            return accepted;
        }

        /** Remove previous validation feedback before another confirmation attempt. */
        function clearDialogValidation() {
            dialogUi.message.textContent = "";
            dialogUi.message.hidden = true;

            dialogUi.form
                .querySelectorAll(".woocommerce-invalid, .woocommerce-invalid-required-field")
                .forEach((element) => {
                    element.classList.remove(
                        "woocommerce-invalid",
                        "woocommerce-invalid-required-field"
                    );
                });
        }

        /** Show a single accessible explanation for invalid confirmation input. */
        function setDialogValidationMessage(message) {
            dialogUi.message.textContent = message;
            dialogUi.message.hidden = false;
        }
    }

    window.createVippsConfirmationValidation = createVippsConfirmationValidation;
})();

/*
 * Keeps payment-handoff detection independent from the checkout implementation.
 * The factory is exposed only because this page is currently using classic
 * script tags rather than JavaScript modules.
 */
(() => {
    /** Track a payment handoff so a page revisited after an app switch is refreshed. */
    function createVippsPaymentHandoff(options = {}) {
        const storageKey = options.storageKey || "vippsPaymentHandoff";
        const maxAgeMs = options.maxAgeMs || 30 * 60 * 1000;
        const disabledSelector = options.disabledSelector ||
            "[data-checkout-button], [data-cart-button]";
        const disabledButtonStates = new Map();

        /** Read only a valid, recent marker; stale or malformed state is discarded. */
        function get() {
            try {
                const raw = sessionStorage.getItem(storageKey);
                if (!raw) {
                    return null;
                }

                const handoff = JSON.parse(raw);

                if (!handoff.createdAt || Date.now() - handoff.createdAt >= maxAgeMs) {
                    clear();
                    return null;
                }

                return handoff;
            } catch {
                clear();
                return null;
            }
        }

        /** Record that an order has a payment URL and may outlive this page view. */
        function mark(result = {}) {
            try {
                sessionStorage.setItem(storageKey, JSON.stringify({
                    createdAt: Date.now(),
                    path: location.pathname,
                    paymentReference: result.paymentReference || result.reference || null,
                    refreshedPaths: []
                }));
            } catch {
                // Storage is optional; the payment URL must still reach the SDK.
            }
        }

        /** Remove the marker when the local attempt ends, including after cancellation. */
        function clear() {
            try {
                sessionStorage.removeItem(storageKey);
            } catch {
                // There is no persisted handoff to clear when storage is blocked.
            }
        }

        /** Prevent competing cart or checkout actions while payment is active. */
        function activate() {
            if (document.documentElement.classList.contains("payment-handoff-active")) {
                return;
            }

            document.documentElement.classList.add("payment-handoff-active");
            document.querySelectorAll(disabledSelector).forEach((button) => {
                disabledButtonStates.set(button, {
                    disabled: "disabled" in button ? button.disabled : undefined,
                    disabledAttribute: button.getAttribute("disabled"),
                    ariaDisabled: button.getAttribute("aria-disabled")
                });

                if ("disabled" in button) {
                    button.disabled = true;
                }

                button.setAttribute("disabled", "");
                button.setAttribute("aria-disabled", "true");
            });
        }

        /** Restore exactly the button states that existed before the handoff. */
        function deactivate() {
            if (!document.documentElement.classList.contains("payment-handoff-active")) {
                return;
            }

            document.documentElement.classList.remove("payment-handoff-active");
            disabledButtonStates.forEach((state, button) => {
                if (state.disabled !== undefined) {
                    button.disabled = state.disabled;
                }

                if (state.disabledAttribute === null) {
                    button.removeAttribute("disabled");
                } else {
                    button.setAttribute("disabled", state.disabledAttribute);
                }

                if (state.ariaDisabled === null) {
                    button.removeAttribute("aria-disabled");
                } else {
                    button.setAttribute("aria-disabled", state.ariaDisabled);
                }
            });
            disabledButtonStates.clear();
        }

        /** Refresh a revisited page once per path to obtain current order state. */
        function reloadOnceForStalePage() {
            const handoff = get();

            if (!handoff) {
                return;
            }

            const refreshedPaths = Array.isArray(handoff.refreshedPaths)
                ? handoff.refreshedPaths
                : [];

            if (refreshedPaths.includes(location.pathname)) {
                return;
            }

            try {
                sessionStorage.setItem(storageKey, JSON.stringify({
                    ...handoff,
                    refreshedPaths: [...refreshedPaths, location.pathname]
                }));
            } catch {
                // Reload only when the marker can prevent a reload loop.
                return;
            }

            location.reload();
        }

        /** Identify back navigation and bfcache restores that can show stale HTML. */
        function wasHistoryRestore(event) {
            const navigation = performance.getEntriesByType("navigation")[0];
            return event.persisted || navigation?.type === "back_forward";
        }

        /** Refresh restored pages; discard a marker on an ordinary fresh load. */
        function handlePageshow(event) {
            const handoff = get();

            if (!handoff) {
                return;
            }

            if (wasHistoryRestore(event)) {
                reloadOnceForStalePage();
                return;
            }

            clear();
        }

        window.addEventListener("pageshow", handlePageshow);

        return {
            mark,
            get,
            clear,
            activate,
            deactivate,
            reloadOnceForStalePage
        };
    }

    window.createVippsPaymentHandoff = createVippsPaymentHandoff;
})();
