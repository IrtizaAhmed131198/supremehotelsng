const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');

function setup() {
    const records = new Map(), queue = [], adapters = new Map(), transports = [];
    const owner = { scope: 'owner', userId: '11', businessId: '1' };
    const cfg = { permissions: { view: true, update: true, delete: true }, registerId: 1, allowedLocations: [1], actions: { shipping: true, payments: true, return: true, invoice: true, notification: true } };
    let requests = 0;
    const context = { URL, URLSearchParams, AbortController, setTimeout, clearTimeout, structuredClone, Headers, TextDecoder, Uint8Array, atob, crypto: webcrypto,
        OfflineConfig: { baseUrl: 'http://localhost/sub/', userId: '11' }, location: { href: 'http://localhost/sub/pos' },
        navigator: { onLine: false, locks: { request: async (name, work) => work() } }, offlineApp: { connected: false, networkState: 'offline' }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, getElementById: id => id === 'offline_pos_config' ? { textContent: JSON.stringify(cfg) } : null },
        toastr: { error() {}, info() {} }, jQuery: () => undefined,
        offlineStore: { identity: async () => owner, get: async (collection, key) => structuredClone(records.get(collection + ':' + key)), list: async collection => structuredClone([...records.values()].filter(row => row.collection === collection)),
            put: async (collection, key, data) => records.set(collection + ':' + key, { collection, key, data: structuredClone(data) }), pending: async () => structuredClone(queue),
            update: async item => { const index = queue.findIndex(row => row.id === item.id); queue[index] = structuredClone(item); } },
        syncManager: { register: (type, send) => adapters.set(type, send), enqueue: async (type, payload, locationId) => { const id = webcrypto.randomUUID(); queue.push({ id, type, payload: structuredClone(payload), scope: owner.scope, locationId, attempts: 0, status: 'pending' }); return id; } },
        fetch: async () => { requests++; throw new Error('Unexpected online request'); } };
    context.window = context; context.jQuery.ajaxTransport = (priority, factory) => transports.unshift(factory);
    for (const file of ['offline-dashboard-policy.js', 'offline-workspace-render.js', 'offline-pos-data.js', 'offline-pos.js', 'offline-pos-actions.js']) vm.runInContext(fs.readFileSync(path.join(__dirname, '../../public/js', file), 'utf8'), vm.createContext(context));
    const sale = { id: 7, business_id: 1, location_id: 1, created_by: 11, status: 'final', version: 'a'.repeat(64), return_version: 'r'.repeat(64), invoice_no: 'INV-7',
        lines: [{ id: 10, product_id: 1, variation_id: 1, quantity: 4, base_unit_multiplier: 1 }], row: { action: 'Original action dropdown' }, detail_html: '<div>Original sale details</div>',
        action_views: { shipping: '<form id="edit_shipping_form"><input name="shipping_address" value="Old"></form>', payments: '<div>Original payment modal</div>', 'payment:20': '<div>Original payment details</div>',
            invoice: '<input id="invoice_url" value="http://localhost/sub/invoice/existing-token">', notification: '<form id="send_notification_form">Original notification modal</form>',
            return: '<html><form id="sell_return_form"><input name="products[0][quantity]" value="0"></form></html>' } };
    function put(collection, key, data) { records.set(collection + ':' + key, { collection, key, data: structuredClone(data) }); }
    put('pos-records', '7', { record: sale }); put('workspace', 'templates', { pos: cfg });
    async function ajax(url, values = {}, method = 'GET') {
        const serialized = typeof values === 'string' ? values : new URLSearchParams(values).toString();
        const settings = { url: method === 'GET' && serialized ? url + '?' + serialized : url, data: method === 'GET' ? undefined : serialized, type: method };
        const transport = transports.map(factory => factory(settings)).find(Boolean); if (!transport) throw new Error('No offline transport');
        return new Promise((resolve, reject) => transport.send({}, (status, text, body) => status === 200 ? resolve(body.json ?? body.text) : reject(new Error(body.json?.msg || text))));
    }
    return { context, records, queue, cfg, sale, put, ajax, adapters, owner, requests: () => requests };
}

test('existing view, shipping, payment, invoice and notification modals use their prepared native markup', async () => {
    const s = setup();
    for (const [url, expected] of [['/sells/7', 'Original sale details'], ['/sells/edit-shipping/7', 'edit_shipping_form'], ['/payments/7', 'Original payment modal'], ['/payments/view-payment/20', 'Original payment details'],
        ['/sells/invoice-url/7', 'existing-token'], ['/notification/get-template/7/new_sale', 'Original notification modal']]) assert.match(await s.ajax(url), new RegExp(expected));
    assert.equal(s.queue.length, 0); assert.equal(s.requests(), 0);
});

test('shipping updates reuse an unsent operation and restore the original form with local values', async () => {
    const s = setup(); const first = await s.ajax('/sells/update-shipping/7', { _method: 'PUT', shipping_address: 'New address', shipping_status: 'packed' }, 'POST');
    await s.ajax('/sells/update-shipping/7', { shipping_address: 'Updated address', shipping_status: 'shipped' }, 'PUT');
    assert.equal(s.queue.length, 1); assert.equal(s.queue[0].id, first.operationId); assert.equal(s.queue[0].type, 'posShipping.update');
    assert.match(await s.ajax('/sells/edit-shipping/7'), /Updated address/);
    assert.equal((await s.context.offlinePosData.state()).get(7).shipping_status, 'shipped'); assert.equal(s.requests(), 0);
});

test('return navigation restores the native return form and refuses foreign or excessive quantities', async () => {
    const s = setup(); s.context.location.href = 'http://localhost/sub/sell-return/add/7';
    const form = { transaction_id: 7, transaction_date: '28/11/2026 09:00', discount_type: 'fixed', discount_amount: 0, 'products[0][sell_line_id]': 10, 'products[0][quantity]': 2, 'products[0][unit_price_inc_tax]': 5 };
    await assert.rejects(s.ajax('/sell-return', { ...form, 'products[0][quantity]': 5 }, 'POST'), /sold quantity/);
    await assert.rejects(s.ajax('/sell-return', { ...form, 'products[0][sell_line_id]': 99 }, 'POST'), /original sale line/);
    await s.ajax('/sell-return', form, 'POST');
    const record = (await s.context.offlinePosData.state()).get(7);
    assert.equal(s.queue[0].type, 'posReturn.create'); assert.match(s.context.offlinePosData.returnPage(record), /value="2"/);
    assert.equal(s.context.offlineDashboardPolicy.posRoute(s.context.location.href, 'http://localhost/sub/').kind, 'return'); assert.equal(s.requests(), 0);
});

test('invoice URL preparation queues one stable token without inventing an active server link', async () => {
    const s = setup(); s.sale.action_views.invoice = '<input id="invoice_url" value="http://localhost/sub/invoice/__OFFLINE_INVOICE_TOKEN__">'; s.put('pos-records', '7', { record: s.sale });
    const first = await s.ajax('/sells/invoice-url/7'), second = await s.ajax('/sells/invoice-url/7');
    assert.equal(first, second); assert.equal(s.queue.length, 1); assert.equal(s.queue[0].type, 'posInvoice.prepare'); assert.match(first, new RegExp(s.queue[0].payload.form.token)); assert.equal(s.requests(), 0);
});

test('email/SMS notifications are queued and unknown delivery outcomes cannot be resent', async () => {
    const s = setup(), form = { transaction_id: 7, template_for: 'new_sale', 'notification_type[]': 'email', to_email: 'customer@example.test', subject: 'Sale', email_body: 'Saved offline' };
    const first = await s.ajax('/notification/send', form, 'POST'); assert.match(first.msg, /after reconnection/); assert.equal(s.queue[0].type, 'posNotification.send');
    s.queue[0].attempts = 1;
    await assert.rejects(s.ajax('/notification/send', form, 'POST'), /awaiting confirmation/); assert.equal(s.queue.length, 1);
    await assert.rejects(s.ajax('/notification/send', { ...form, 'notification_type[]': 'whatsapp' }, 'POST'), /WhatsApp while connected/); assert.equal(s.requests(), 0);
});

test('dependent sale actions wait for confirmation and use the confirmed sale version', async () => {
    const s = setup(); const shipping = await s.ajax('/sells/update-shipping/7', { shipping_status: 'packed' }, 'PUT');
    await s.context.offlinePosActions.save('posNotification.send', 7, { notification_type: ['sms'], mobile_number: '123', sms_body: 'Saved' });
    const item = s.queue[1], sender = s.adapters.get(item.type);
    assert.equal((await sender(item, s.owner)).errorCode, 'dependency'); assert.equal(s.requests(), 0);
    s.put('pos-action-results', shipping.operationId, { record: { id: 7, version: 'b'.repeat(64), return_version: 'r'.repeat(64) } }); let sent;
    s.context.fetch = async (url, options) => { sent = JSON.parse(options.body); return { ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ accepted: true, operationId: item.id, record: { id: 7, version: 'c'.repeat(64), action_views: s.sale.action_views } }) }; };
    assert.equal((await sender(item, s.owner)).accepted, true); assert.equal(sent.version, 'b'.repeat(64)); assert.equal(sent.dependsOn, undefined);
    assert.equal(s.records.get('pos-records:7').data.record.row.action, 'Original action dropdown'); assert.ok(s.records.has('pos-action-results:' + item.id));
});

test('action reads and writes preserve account permissions and assigned location scope', async () => {
    const s = setup(); s.cfg.actions.shipping = false;
    await assert.rejects(s.ajax('/sells/edit-shipping/7'), /permission/); await assert.rejects(s.ajax('/sells/update-shipping/7', {}, 'PUT'), /permission/);
    s.cfg.allowedLocations = [2]; await assert.rejects(s.ajax('/payments/7'), /not assigned/); assert.equal(s.queue.length, 0);
});

test('existing Delete action keeps its original endpoint and waits for queued shipping confirmation', async () => {
    const s = setup(); const shipping = await s.ajax('/sells/update-shipping/7', { shipping_status: 'packed' }, 'PUT');
    assert.equal((await s.ajax('/pos/7', {}, 'DELETE')).success, true);
    const deletion = s.queue.find(item => item.type === 'pos.delete'); assert.equal(deletion.payload.dependsOn, shipping.operationId);
    assert.equal((await s.context.offlinePosData.state()).records.has('7'), false);
    assert.equal((await s.adapters.get('pos.delete')(deletion, s.owner)).errorCode, 'dependency');
    s.put('pos-action-results', shipping.operationId, { record: { id: 7, version: 'b'.repeat(64) } }); let sent;
    s.context.fetch = async (url, options) => { sent = JSON.parse(options.body); return { ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ accepted: true, operationId: deletion.id, record: { id: 7, deleted: true } }) }; };
    assert.equal((await s.adapters.get('pos.delete')(deletion, s.owner)).accepted, true); assert.equal(sent.version, 'b'.repeat(64)); assert.equal(sent.dependsOn, undefined);
});

test('missing action snapshots and mismatched server acknowledgements keep local actions saved', async () => {
    const s = setup(); delete s.sale.action_views.payments; s.put('pos-records', '7', { record: s.sale });
    await assert.rejects(s.ajax('/payments/7'), /not been prepared/); assert.equal(s.queue.length, 0);
    await s.ajax('/sells/update-shipping/7', { shipping_status: 'packed' }, 'PUT'); const item = s.queue[0];
    s.context.fetch = async () => ({ ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ accepted: true, operationId: 'different', record: { id: 7, version: 'b'.repeat(64) } }) });
    assert.equal((await s.adapters.get(item.type)(item, s.owner)).accepted, false); assert.equal(s.records.has('pos-action-results:' + item.id), false); assert.equal(s.queue.length, 1);
});
