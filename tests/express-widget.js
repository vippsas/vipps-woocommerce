// Run with node tests/express-widget.js. Exercise the real click and dialog
// handlers with a strict SDK stub that records every open, even a failed one. CDX 2026-12-18
const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

function element() {
    const handlers = {};
    return {
        dataset: {}, classList: { contains: () => false },
        addEventListener(name, fn) { handlers[name] = fn; },
        dispatchEvent(event) { return handlers[event.type]?.(event); },
        setAttribute() {}, removeAttribute() {},
        showModal() { this.open = true; },
        close() { this.open = false; this.dispatchEvent({ type: "close" }); }
    };
}

const dialog = element(), confirm = element(), cancel = element();
const document = {
    ...element(), body: element(), cookie: "",
    querySelectorAll: () => [],
    querySelector: () => ({ close() {}, showModal() {}, querySelector: element }),
    createElement: element
};
const requests = [], errors = [], urls = [], handlers = {};
let response, opens = 0;
const window = {
    vipps: {
        host: () => ({ start() {} }),
        trigger: resolve => ({
            on(name, fn) { handlers[name] = fn; return this; },
            async open() {
                opens++;
                const url = await resolve();
                if (!url) throw new Error("Missing URL");
                if (url === "invalid") {
                    const error = new Error("Invalid payment URL");
                    handlers.error(error);
                    throw error;
                }
                urls.push(url);
            }
        })
    },
    addEventListener() {}, setVippsPaymentBusy() {},
    createVippsMobilepayDialog: () => ({ dialog, confirm, cancel, form: element(), html: element() }),
    createVippsConfirmationValidation: () => ({ validate: () => true, clear() {} })
};
const wp = {
    hooks: { doAction() {}, applyFilters: (_, value) => value },
    apiFetch(request) { requests.push(request); return response; }
};
vm.runInNewContext(fs.readFileSync(__dirname + "/../payment/express/js/express-checkout.js", "utf8"), {
    window, document, wp, Event, CustomEvent: Event,
    FormData: class { entries() { return [["terms", "yes"]]; } },
    console: { warn() {}, error(...args) { errors.push(args); } }
});

function buy(cart = false) {
    const button = {
        dataset: { productId: "7" }, hasAttribute: () => false,
        classList: { contains: name => cart && name === "vipps-express-checkout" }
    };
    return document.dispatchEvent({ type: "click", target: { closest: () => button }, preventDefault() {} });
}

async function run() {
    response = { ok: 2, html: "Terms" };
    await buy();
    assert.equal(dialog.open, true);
    assert.equal(opens, 0, "confirmation must precede SDK launch");
    await buy();
    assert.equal(requests.length, 1, "keep the attempt locked during confirmation");
    response = { ok: 1, url: "https://pay.example/one" };
    await confirm.dispatchEvent({ type: "click" });
    assert.equal(requests[1].data.post.confirmed, 1);
    assert.equal(requests[1].data.post.terms, "yes");
    assert.deepEqual(urls, [response.url]);
    await buy(true);
    assert.equal(requests.length, 2, "cart checkout stays locked during Buy Now handoff");
    handlers.close();

    response = { ok: 2 };
    await buy(true);
    cancel.dispatchEvent({ type: "click" });
    assert.equal(opens, 1);
    assert.equal(errors.length, 0);
    assert.equal(document.body.dataset.vippsPurchaseActive, undefined);

    for (const failure of [{ ok: 0, msg: "Unavailable" }, { ok: 1 }, new Error("Offline")]) {
        response = failure instanceof Error ? Promise.reject(failure) : failure;
        const before = errors.length;
        await buy(true);
        assert.ok(errors.length > before);
        assert.equal(opens, 1);
        assert.equal(document.body.dataset.vippsPurchaseActive, undefined);
    }
    response = { ok: 1, url: "invalid" };
    const before = errors.length;
    await buy();
    assert.equal(opens, 2);
    assert.ok(errors.length > before, "SDK errors remain visible");
    assert.equal(document.body.dataset.vippsPurchaseActive, undefined);

    let resolveOld;
    response = new Promise(resolve => { resolveOld = resolve; });
    const old = buy();
    handlers.close();
    response = { ok: 1, url: "https://pay.example/two" };
    await buy(true);
    resolveOld({ ok: 1, url: "https://pay.example/old" });
    await old;
    await buy();
    assert.equal(opens, 3, "a stale reply cannot open the widget or unlock the current attempt");
    assert.equal(urls[1], response.url);
    console.log("Express confirmation, cancellation, errors and retry passed.");
}
run().catch(error => { console.error(error); process.exitCode = 1; });
