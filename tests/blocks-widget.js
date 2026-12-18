// Run with node tests/blocks-widget.js. Drive the registered button and Woo
// observers separately, as Blocks does in the browser. CDX 2026-12-18
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const methods = {};
const urls = [], navigation = [], errors = [];
let listeners, busy, submits = 0;
const window = {
    location: { assign: url => navigation.push(url), reload: () => navigation.push('reload') },
    createVippsPaymentHandoff: () => ({ mark() {}, clear() {} }),
    setVippsPaymentBusy: value => { busy = value; },
    showVippsSuccessRedirectOverlay() {}, ensureVippsWidgetHostStarted() {},
    vippsParentRedirectUrl: url => url + '?pw=1',
    vipps: {
        trigger(resolve) {
            listeners = {};
            return {
                on(name, callback) { listeners[name] = callback; return this; },
                open() { urls.push(resolve()); }
            };
        }
    }
};
const wp = {
    hooks: { applyFilters: (_, value) => value }, i18n: {}, htmlEntities: { decodeEntities: x => x },
    element: {
        createElement: (type, props) => ({ type, props }), useEffect: fn => fn(),
        useRef: current => ({ current }), useState: value => [value, () => {}]
    }
};
const wc = { wcBlocksRegistry: {
    registerPaymentMethod: method => { methods[method.name] = method; },
    registerExpressPaymentMethod() {}
} };
vm.runInNewContext(fs.readFileSync(__dirname + '/../shared/checkout/js/blocks-payment-controller.js', 'utf8'),
    { window, wc, wp, VippsLocale: {}, console: { warn() {}, error: (...args) => errors.push(args) } });

function mount(name) {
    window.registerVippsWidgetPaymentMethod({}, name);
    const method = methods[name];
    const events = {};
    method.content.type({
        eventRegistration: {
            onCheckoutSuccess(fn) { events.success = fn; },
            onCheckoutFail(fn) { events.fail = fn; }
        },
        emitResponse: { responseTypes: { SUCCESS: 'ok', ERROR: 'error' } }
    });
    events.click = (props = {}) => method.placeOrderButton({
        onSubmit() { submits++; }, ...props
    }).props.onClick({ preventDefault() {} });
    return events;
}

async function run() {
    const wallet = mount('vipps'), recurring = mount('vipps_recurring');
    const url = 'https://pay.example/order';
    const data = { processingResponse: { paymentDetails: { vippsPaymentUrl: url } } };
    await wallet.click({ validate: () => ({ hasError: true }) });
    await wallet.click({ onSubmit: undefined });
    assert.equal(submits, 0);
    await Promise.all([wallet.click(), wallet.click()]);
    assert.equal(submits, 1);
    assert.equal(busy, true);
    assert.equal(recurring.success(data), true);
    wallet.fail();
    assert.equal(busy, false);
    await wallet.click();
    assert.equal(wallet.success({}).retry, true);
    await wallet.click();
    const recovered = wallet.success({ payment_result: { payment_details: [
        { key: 'vippsMerchantReturnUrl', value: '/return' }, { key: 'vippsPaymentUrl', value: url }
    ] } });
    assert.equal(recovered.redirectUrl, '/return');
    await wallet.click();
    assert.deepEqual(urls, [], 'only a successful submission with a new URL opens payment');
    assert.equal(wallet.success(data).redirectUrl, '');
    assert.equal(busy, false);
    assert.equal(wallet.success(data), true);
    assert.deepEqual(urls, [url]);
    listeners.cancel(null, null);
    listeners.close();
    assert.deepEqual(navigation, ['reload']);

    await recurring.click();
    assert.equal(recurring.success({ redirectUrl: '/agreement' }).redirectUrl, '');
    assert.deepEqual(urls, [url, '/agreement']);
    listeners.success(null, '/return');
    listeners.close();
    assert.deepEqual(navigation, ['reload', '/return?pw=1']);

    window.vipps = undefined;
    await wallet.click();
    assert.equal(wallet.success(data).redirectUrl, '');
    assert.equal(navigation.at(-1), url);
    assert.deepEqual(errors, []);
    console.log('Blocks wallet and Recurring widget checks passed.');
}
run().catch(error => { console.error(error); process.exitCode = 1; });
