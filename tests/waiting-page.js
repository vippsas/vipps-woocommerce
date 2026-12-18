// Run with node tests/waiting-page.js. Run every scheduled redirect so a
// second timer cannot silently override the merchant's choice. CDX 2026-12-18
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync(__dirname + '/../payment/assets/js/check-order-status.js', 'utf8');

function redirects(orderStatus, customUrl) {
    const timers = [];
    const destinations = [];
    const links = {
        '#continueToOrderFailed': customUrl,
        '#continueToOrderFailedFallback': '/order-received'
    };
    const jQuery = selector => ({
        ready: fn => fn(), serialize: () => '', hide() {}, show() {},
        attr: () => links[selector]
    });
    jQuery.ajax = (_, options) => options.success({ status: 'failed', order_status: orderStatus });
    vm.runInNewContext(script, {
        jQuery, document: {}, VippsConfig: {},
        window: { location: { set href(url) { destinations.push(url); } } },
        setTimeout: fn => timers.push(fn)
    });
    timers.shift()(); // First status check.
    timers.forEach(fn => fn());
    return destinations;
}

assert.deepEqual(redirects('failed', '/merchant'), ['/merchant']);
assert.deepEqual(redirects('cancelled', '/merchant'), ['/merchant']);
assert.deepEqual(redirects('failed', ''), ['/order-received']);
assert.deepEqual(redirects('cancelled', ''), []);
console.log('Waiting-page redirect checks passed.');
