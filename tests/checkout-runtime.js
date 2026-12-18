// Run with node tests/checkout-runtime.js. Exercise the real history listeners
// registered for both Blocks methods and the two Express flows. CDX 2026-12-18
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const listeners = new Map();
const markers = new Map();
let reloads = 0;
const location = {
    href: 'https://shop.example/checkout/', pathname: '/checkout/',
    reload() { reloads++; }
};
const window = {
    location,
    addEventListener(name, fn) {
        if (!listeners.has(name)) listeners.set(name, []);
        listeners.get(name).push(fn);
    }
};
function show(persisted) {
    for (const fn of listeners.get('pageshow')) fn({ persisted });
}
const sessionStorage = {
    getItem: key => markers.get(key),
    setItem: (key, value) => markers.set(key, value),
    removeItem: key => markers.delete(key)
};
const context = {
    window, location, sessionStorage, URL, document: { addEventListener() {} },
    VippsLocale: {}, wp: { i18n: {}, htmlEntities: { decodeEntities: x => x }, hooks: {}, element: { createElement() {} } },
    wc: { wcBlocksRegistry: { registerPaymentMethod() {}, registerExpressPaymentMethod() {} } }
};
for (const script of ['checkout-runtime', 'blocks-payment-controller']) {
    vm.runInNewContext(fs.readFileSync(__dirname + '/../shared/checkout/js/' + script + '.js', 'utf8'), context);
}
assert.equal(window.vippsParentRedirectUrl('/return?order=42&pw=0#ok'),
    'https://shop.example/return?order=42&pw=1#ok');

window.registerVippsWidgetPaymentMethod({});
window.registerVippsWidgetPaymentMethod({}, 'vipps_recurring');
const express = window.createVippsPaymentHandoff();
const recurring = window.createVippsPaymentHandoff({ storageKey: 'vippsRecurringExpressHandoff' });
assert.ok(!listeners.has('focus') && !listeners.has('visibilitychange'));

for (const key of ['vippsCheckoutPaymentHandoff', 'vipps_recurringCheckoutPaymentHandoff']) {
    markers.set(key, JSON.stringify({ createdAt: Date.now(), refreshedPaths: [] }));
    const before = reloads;
    show(true);
    show(true);
    assert.equal(reloads, before + 1, key);
    show(false);
    assert.equal(markers.size, 0, 'fresh page clears the marker');
}

window.performance = { getEntriesByType: () => [{ type: 'back_forward' }] };
express.mark();
show(false);
assert.equal(reloads, 3);
location.pathname = '/cart/';
show(false);
assert.equal(reloads, 4);
express.clear();
markers.set('vippsPaymentHandoff', JSON.stringify({ createdAt: Date.now() - 31 * 60000 }));
show(true);
assert.equal(markers.size, 0);
recurring.mark();
sessionStorage.setItem = () => { throw new Error('Storage full'); };
show(true);
assert.equal(reloads, 4, 'skip reload when the loop guard cannot be saved');
console.log('Checkout history and parent redirect checks passed.');
