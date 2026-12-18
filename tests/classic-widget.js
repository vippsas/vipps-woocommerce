// Run with node tests/classic-widget.js. Woo needs an immediate false from
// each submit handler, even though the gateway response arrives later. CDX 2026-12-18
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../shared/checkout/js/classic-checkout-controller.js', 'utf8');
const payment = 'https://pay.example/start';
const store = 'https://shop.example/return';
const settle = () => new Promise(resolve => setImmediate(resolve));

function checkout(orderPay, method) {
    const state = { posts: [], opens: 0, urls: [], redirects: [], errors: [], terms: true };
    const events = {};
    const input = { disabled: false };
    const form = {
        length: 1, first() { return this; }, data() {}, val: () => method,
        on(name, fn) { events[name] = fn; return this; },
        find(name) {
            if (name === '[name="terms"]:checked' && !state.terms) return { length: 0 };
            return this;
        },
        each(fn) { fn.call(input); },
        prop(key, value) {
            if (key === 'outerHTML') return this.content;
            input.disabled = value;
            return this;
        },
        text(value) { this.content = value; return this; },
        prepend() { state.errors.push(this.content); },
        serializeArray: () => [{ name: 'payment_method', value: method }]
    };
    for (const name of ['attr','removeAttr','addClass','removeClass','toggleClass','remove','closest','append','trigger']) {
        form[name] = () => form;
    }
    const $ = () => form;
    $.param = fields => new URLSearchParams(fields.map(({name, value}) => [name, value])).toString();
    $.scroll_to_notices = () => {};
    $.ajax = request => {
        state.posts.push(request);
        return state.reply;
    };
    const window = {
        wc_checkout_params: { checkout_url: '/checkout' },
        VippsOrderPayConfig: { endpoint: '/checkout/42', orderId: 42, billingAddress: {}, shippingAddress: {} },
        addEventListener() {}, ensureVippsWidgetHostStarted() {}, setVippsPaymentBusy() {},
        showVippsSuccessRedirectOverlay() {},
        location: { href: store, assign: url => state.redirects.push(url), reload: () => state.redirects.push('reload') },
        vipps: {
            host() {},
            trigger(resolve) {
                const listeners = {};
                state.listeners = listeners;
                return {
                    on(name, fn) { listeners[name] = fn; return this; },
                    close() { listeners.close(); },
                    async open() {
                        state.opens++;
                        const url = await resolve();
                        if (!url || state.sdkFailure) {
                            listeners.error();
                            throw new Error('SDK rejected URL');
                        }
                        state.urls.push(url);
                    }
                };
            }
        }
    };
    const document = { body: { classList: { contains: () => orderPay } }, querySelector: () => null };
    vm.runInNewContext(source, { window, document, URL });
    window.initializeVippsClassicCheckout($, ['vipps', 'vipps_recurring']);
    const submit = events[orderPay ? 'submit.vippsOrderPay' : 'checkout_place_order_' + method + '.vippsClassic'];
    state.submit = () => assert.equal(submit({ preventDefault() {}, stopImmediatePropagation() {} },
        { submit_error: message => state.errors.push(message) }), false);
    state.input = input;
    return state;
}

async function check(orderPay, method) {
    const page = checkout(orderPay, method);
    const success = orderPay
        ? { payment_result: { payment_details: [{ key: 'vippsPaymentUrl', value: payment }] } }
        : { result: 'success', redirect: payment };
    if (orderPay) {
        page.terms = false;
        page.submit();
        assert.equal(page.posts.length, 0);
        page.terms = true;
    }
    page.reply = orderPay ? Promise.reject({ responseJSON: { message: 'Invalid order' } })
        : Promise.resolve({ result: 'failure', messages: 'Accept the terms' });
    page.submit();
    await settle();
    assert.equal(page.opens, 0, 'Woo validation must finish before SDK launch');
    assert.equal(page.errors.at(-1), orderPay ? 'Invalid order' : 'Accept the terms');
    assert.equal(page.input.disabled, false);

    let reply;
    page.reply = new Promise(resolve => { reply = resolve; });
    page.submit();
    page.submit();
    assert.equal(page.posts.length, 2, 'one retry, no duplicate submission');
    assert.equal(page.posts[1].url, orderPay ? '/checkout/42' : '/checkout');
    assert.equal(page.opens, 0);
    reply(success);
    await settle();
    assert.deepEqual(page.urls, [payment]);
    assert.equal(page.opens, 1);
    page.listeners.close();
    assert.deepEqual(page.redirects, [orderPay ? store : 'reload']);

    const recovered = checkout(orderPay, method);
    recovered.reply = Promise.resolve(orderPay
        ? { payment_result: { payment_details: { vippsMerchantReturnUrl: store } } }
        : { result: 'success', vippsMerchantReturnUrl: store, redirect: store });
    recovered.submit();
    await settle();
    assert.deepEqual(recovered.redirects, [store]);
    assert.equal(recovered.opens, 0);

    const fallback = checkout(orderPay, method);
    fallback.sdkFailure = true;
    fallback.reply = Promise.resolve(success);
    fallback.submit();
    await settle();
    assert.deepEqual(fallback.redirects, [payment]);
    assert.equal(fallback.posts.length, 1);
}

async function run() {
    for (const method of ['vipps', 'vipps_recurring']) {
        await check(false, method);
        await check(true, method);
    }
    for (const failure of ['timeout', 'missing URL']) {
        const page = checkout(false, 'vipps');
        page.reply = failure === 'timeout' ? Promise.reject(new Error('Timeout')) : Promise.resolve({ result: 'success' });
        page.submit();
        await settle();
        page.submit();
        assert.equal(page.posts.length, 1);
        assert.equal(page.opens, 0);
        assert.equal(page.input.disabled, true);
    }
    console.log('Classic checkout and pay-for-order widget checks passed.');
}
run().catch(error => { console.error(error); process.exitCode = 1; });
