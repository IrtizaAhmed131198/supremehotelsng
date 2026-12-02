const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function setup() {
    const rows = new Map(), queue = [], adapters = new Map(), events = {}, owner = { scope: 'one', userId: '11', businessId: '1' };
    const c = { URL, URLSearchParams, AbortController, setTimeout, clearTimeout, structuredClone,
        location: new URL('http://localhost/sub/purchases/create'), navigator: { onLine: false },
        OfflineConfig: { baseUrl: 'http://localhost/sub/' }, offlineApp: { connected: false, networkState: 'offline' },
        document: { baseURI: 'http://localhost/sub/', readyState: 'loading', documentElement: { dataset: {}, outerHTML: '<html><form id="add_purchase_form"></form></html>' }, addEventListener(name, fn) { events[name] = fn; } },
        offlineStore: { get: async (col, key) => rows.get(col + ':' + key), list: async col => [...rows.entries()].filter(([key]) => key.startsWith(col + ':')).map(([, value]) => value), pending: async () => queue, update: async () => {}, identity: async () => owner, put: async (col, key, data) => rows.set(col + ':' + key, { data }) },
        syncManager: { register: (type, fn) => adapters.set(type, fn), enqueue: async (type, payload) => { queue.push({ id: 'new-operation', type, payload, attempts: 0 }); return 'new-operation'; } }, offlinePosData: { stripSecrets: value => value, escape: value => String(value).replaceAll('<', '&lt;').replaceAll('>', '&gt;') },
        offlinePos: { parameters: settings => new URLSearchParams(new URL(settings.url, 'http://localhost/sub/').search), parse: data => Object.fromEntries(new URLSearchParams(data)) }
    };
    c.window = c; vm.createContext(c);
    for (const file of ['offline-dashboard-policy.js', 'offline-purchases.js']) vm.runInContext(fs.readFileSync('public/js/' + file, 'utf8'), c);
    return { c, api: c.offlinePurchases, rows, queue, owner, adapters, events };
}
test('purchase adapter scopes native endpoints and registers an explicit write contract', () => {
    const s = setup(); assert.equal(s.adapters.has('purchase.create'), true);
    assert.equal(s.api.canRead({ url: '/purchases/get_products?term=tea' }), true);
    assert.equal(s.api.canRead({ url: 'https://other/purchases/get_products' }), false);
    s.c.location = new URL('http://localhost/sub/sells/create'); assert.equal(s.api.canRead({ url: '/purchases/get_products' }), false);
});
test('product search uses downloaded location data, escapes names and keeps variation identities', async () => {
    const s = setup();
    s.rows.set('purchase-products:7', { data: { record: { id: 7, product_id: 4, variation_id: 7, name: '<Tea>', variation: 'DUMMY', sub_sku: 'T-7', locations: { 1: { entry: '<tr>987654321</tr>', order: '<tr>Order 987654321</tr>' } } } } });
    let result = await s.api.read(['products'], { url: '/purchases/get_products?term=tea&location_id=1' });
    assert.equal(result.length, 1); assert.equal(result[0].variation_id, 7); assert.match(result[0].text, /&lt;Tea&gt;/);
    result = await s.api.read(['products'], { url: '/purchases/get_products?term=tea&location_id=2' }); assert.equal(result.length, 0);
    assert.equal(await s.api.read(['row'], { url: '/purchases/get_purchase_entry_row?variation_id=7&product_id=4&location_id=1&row_count=12' }), '<tr>12</tr>');
    assert.equal(await s.api.read(['row'], { url: '/purchases/get_purchase_entry_row?variation_id=7&product_id=4&location_id=1&row_count=13&is_purchase_order=true' }), '<tr>Order 13</tr>');
    await assert.rejects(s.api.read(['row'], { url: '/purchases/get_purchase_entry_row?variation_id=7&product_id=5&location_id=1' }), /not been prepared/);
});
test('only a matching server acceptance records the purchase result', async () => {
    const s = setup(), item = { id: 'operation', payload: { module: 'purchases', form: { final_total: '10' }, html: 'private local form' } };
    let posted;
    s.c.fetch = async (url, settings) => { posted = JSON.parse(settings.body); return { ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: 'wrong', record: { id: 5 } }) }; };
    assert.equal((await s.api.send(item, s.owner)).accepted, false);
    assert.equal(posted.html, undefined); assert.equal(posted.operationId, 'operation');
    s.c.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: 'operation', record: { id: 5 } }) });
    assert.equal((await s.api.send(item, s.owner)).accepted, true); assert.equal(s.rows.get('purchase-results:operation').data.record.id, 5);
});

test('offline create survives repeat saves while uncertain server outcomes cannot be overwritten', async () => {
    const s = setup(); s.events.DOMContentLoaded();
    s.rows.set('workspace:templates', { data: { purchases: { purchases: true }, purchasePaymentMethods: { 1: ['cash', 'bank_transfer'] }, settings: { allowedLocations: [1] } } });
    s.rows.set('purchase-suppliers:2', { data: { record: { id: 2 } } });
    s.rows.set('purchase-products:7', { data: { record: { id: 7, product_id: 4, locations: { 1: {} } } } });
    const values = { location_id: '1', contact_id: '2', transaction_date: '02/12/2026 10:00', _token: 'secret', purchases: [{ product_id: '4', variation_id: '7', quantity: '2' }], payment: [{ amount: '10.50', method: 'cash', account_id: '1', note: 'Paid at delivery' }] };
    s.c.offlinePos.parse = encoded => { assert.equal(new URLSearchParams(encoded).has('document'), false); return structuredClone(values); };
    s.c.FormData = class { constructor() { this.entries = [['location_id', '1'], ['document', '[object File]']]; } delete(name) { this.entries = this.entries.filter(([key]) => key !== name); } *[Symbol.iterator]() { yield* this.entries; } };
    const clone = { querySelectorAll: () => [], removeAttribute() {}, outerHTML: '<form id="add_purchase_form">Saved quantity</form>' };
    const form = { dataset: {}, querySelectorAll: selector => selector === 'input[type="file"]' ? [{ files: [], name: 'document' }] : [], cloneNode: () => clone };
    assert.equal(await s.api.save(form), 'new-operation'); assert.equal(s.queue.length, 1); assert.equal(s.queue[0].payload.form._token, undefined);
    assert.match(s.queue[0].payload.html, /Saved quantity/);
    assert.equal(s.queue[0].payload.form.payment[0].amount, '10.50');
    assert.equal(s.queue[0].payload.form.payment[0].account_id, '1');
    assert.equal(s.queue[0].payload.form.payment[0].paid_on, values.transaction_date);
    await s.api.save(form); assert.equal(s.queue.length, 1);
    s.queue[0].attempts = 1; await assert.rejects(s.api.save(form), /awaits server confirmation/);
    s.queue[0].errorCode = 'validation'; s.queue[0].status = 'conflict'; await s.api.save(form); assert.equal(s.queue[0].status, 'pending');
    values.payment[0].amount = '-1'; await assert.rejects(s.api.save(form), /valid payment amount/);
    values.payment[0].amount = '10'; values.payment[0].method = 'invented'; await assert.rejects(s.api.save(form), /available payment method/);
    values.payment[0].method = 'cash'; values.payment[0].card_security = '123'; await assert.rejects(s.api.save(form), /Card credentials/);
});

test('empty purchase preparation reports missing data rather than a false no-products result', async () => {
    const s = setup();
    await assert.rejects(s.api.read(['products'], { url: '/purchases/get_products?term=tea&location_id=1' }), /not downloaded yet/);
});

test('a purchase waits for its new inventory and sends confirmed identities without rewriting its saved form', async () => {
    const s = setup();
    s.rows.set('purchase-local-products:local-product', { data: { record: { id: 'local-product', pendingProduct: 'product-operation' } } });
    const item = { id: 'purchase-operation', payload: { module: 'purchases', form: { purchases: [{ product_id: 'local-product', variation_id: 'local-product', quantity: '2' }] } } };
    assert.equal((await s.api.send(item, s.owner)).errorCode, 'dependency');
    s.rows.set('catalogue-created:product-operation', { data: { type: 'product.create', record: { id: 42, variations: [{ id: 52 }] } } });
    let posted;
    s.c.fetch = async (url, settings) => { posted = JSON.parse(settings.body); return { ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: item.id, record: { id: 75 } }) }; };
    assert.equal((await s.api.send(item, s.owner)).accepted, true);
    assert.equal(posted.form.purchases[0].product_id, 42); assert.equal(posted.form.purchases[0].variation_id, 52);
    assert.equal(item.payload.form.purchases[0].product_id, 'local-product');
});
