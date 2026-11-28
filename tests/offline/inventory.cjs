const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
function setup() {
    const queue = [], stored = new Map(), adapters = new Map(); let transport, observer, requests = 0;
    const config = { permissions: { view: true, create: true, update: true, delete: true, approve: true, accept: true }, locations: { 1: 'Source', 2: 'Destination' }, allowedLocations: [1, 2], requester: 'Actor' };
    const context = { URL, URLSearchParams, AbortController, setTimeout, clearTimeout, structuredClone, Uint8Array, TextDecoder, atob, crypto: webcrypto,
        navigator: { onLine: false, locks: { request: async (name, work) => work() } }, OfflineConfig: { baseUrl: 'http://localhost/sub/', userId: '11', businessId: '1' },
        location: { href: 'http://localhost/sub/inventory-requests', assign() {} }, offlineApp: { connected: false, networkState: 'offline', csrfToken: 'csrf' }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, addEventListener() {},
            getElementById: id => id === 'offline_inventory_config' ? { textContent: JSON.stringify(config) } : id === 'inventory_request_form' ? {} : null, createElement() { throw new Error('No extra UI'); } },
        FormData: class { constructor(form) { this.form = form; } entries() { return this.form.entries[Symbol.iterator](); } },
        jQuery: arg => typeof arg === 'function' ? undefined : { ajaxSuccess(work) { observer = work; } }, toastr: { info() {}, error() {} },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }), list: async collection => [...stored.values()].filter(row => row.collection === collection),
            get: async (collection, key) => stored.get(collection + ':' + key), put: async (collection, key, data) => stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }),
            pending: async () => structuredClone(queue), update: async (item, remove = false) => { const index = queue.findIndex(row => row.id === item.id); if (remove) queue.splice(index, 1); else queue[index] = structuredClone(item); } },
        syncManager: { register: (type, send) => adapters.set(type, send), enqueue: async (type, payload) => { const item = { id: webcrypto.randomUUID(), scope: 'owner', type, payload: structuredClone(payload), createdAt: Date.now(), status: 'pending', attempts: 0 }; queue.push(item); return item.id; } },
        fetch: async () => { requests++; throw new Error('Unexpected background request'); } };
    context.window = context; context.jQuery.ajaxTransport = (priority, factory) => { transport = factory; };
    const sandbox = vm.createContext(context); for (const file of ['offline-dashboard-policy.js', 'offline-workspace-render.js', 'offline-inventory-data.js', 'offline-inventory.js']) vm.runInContext(fs.readFileSync(path.join(__dirname, '../../public/js', file), 'utf8'), sandbox);
    const product = { id: 1, product_id: 1, variation_id: 1, name: 'Tea <pack>', sku: 'TEA', category_id: 4, locations: [1], stock: { 1: 10 }, version: 'c'.repeat(64) };
    stored.set('inventory-products:1', { collection: 'inventory-products', key: '1', data: { record: product } });
    const record = { id: 1, version: 'a'.repeat(64), request_number: 'REQ-1', source_location_id: 1, destination_location_id: 2, source_name: 'Source', destination_name: 'Destination', requester_name: 'Actor', requested_by: 11,
        status: 'Pending Approval', created_at: '2026-11-25 09:00:00', lines: [{ id: 9, product_id: 1, variation_id: 1, name: 'Tea <pack>', category_id: 4, quantity_requested: 4, quantity_approved: 0, quantity_received: 0, available_qty: 10 }] };
    const form = (qty = 4, entity = null) => ({ id: 'inventory_request_form', dataset: entity ? { offlineEntity: String(entity) } : {}, entries: [['source_location_id', '1'], ['destination_location_id', '2'], ['notes', 'Kitchen'], ['products[0][product_id]', '1'], ['products[0][variation_id]', '1'], ['products[0][quantity]', String(qty)]] });
    const review = (id = 9, qty = 4) => ({ entries: [['status', 'Approved'], ['approved_lines[' + id + ']', String(qty)]] });
    return { context, queue, stored, adapters, config, form, review, record, product, api: context.offlineInventoryRequests, requests: () => requests, transport: settings => transport(settings), observer: (...args) => observer(...args) };
}
test('local Create/Edit/Delete reuse one unsent UUID and make no network requests', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form); await s.api.save(s.form(2, form.dataset.offlineEntity));
    assert.equal(s.queue.length, 1); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].payload.form.products[0].quantity, 2); assert.equal((await s.api.state()).get(form.dataset.offlineEntity).source_name, 'Source');
    await s.api.remove(form.dataset.offlineEntity); assert.equal(s.queue.length, 0); assert.equal(s.requests(), 0);
});
test('required locations, owned downloaded variations, quantities and duplicate form indexes are validated locally', async () => {
    const s = setup(); for (const qty of [0, -1, 'bad']) await assert.rejects(s.api.save(s.form(qty)), /positive quantity/);
    const same = s.form(); same.entries[1][1] = '1'; await assert.rejects(s.api.save(same), /different source/);
    const duplicate = s.form(); duplicate.entries.push(['products[0][quantity]', '2']); await assert.rejects(s.api.save(duplicate), /Duplicate product-row/);
    const foreign = s.form(); foreign.entries[4][1] = '2'; await assert.rejects(s.api.save(foreign), /not downloaded/); assert.equal(s.queue.length, 0);
});
test('review queues line quantities by variation, enforces rejection reason and leaves physical stock unchanged', async () => {
    const s = setup(); await s.context.offlineStore.put('inventory-records', '1', { record: s.record });
    await assert.rejects(s.api.action('1', 'approve', s.review(9, 5)), /no more than/);
    await assert.rejects(s.api.action('1', 'approve', { entries: [['status', 'Rejected'], ['rejection_reason', '']] }), /rejection reason/);
    await s.api.action('1', 'approve', s.review(9, 2)); assert.equal(s.queue[0].payload.form.approved_lines['1'], 2); assert.equal((await s.api.state()).get('1').status, 'Partially Approved');
    assert.equal(s.product.stock[1], 10); assert.equal(s.requests(), 0);
});
test('offline Create then Approve then Accept form a dependency chain; acceptance stays pending until server confirmation', async () => {
    const s = setup(), form = s.form(); const create = await s.api.save(form), entity = form.dataset.offlineEntity;
    const approve = await s.api.action(entity, 'approve', s.review('local-line-1', 4)); await s.api.action(entity, 'accept');
    assert.equal(s.queue[1].payload.dependsOn, create); assert.equal(s.queue[2].payload.dependsOn, approve);
    const record = (await s.api.state()).get(entity); assert.equal(record.status, 'Approved'); assert.equal(record.pending_accept, true); assert.equal(s.requests(), 0);
});
test('unknown server outcomes cannot be changed or discarded; confirmed validation failures remain editable', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form); s.queue[0].attempts = 1;
    await assert.rejects(s.api.save(s.form(2, form.dataset.offlineEntity)), /awaiting server confirmation/); await assert.rejects(s.api.remove(form.dataset.offlineEntity), /awaiting confirmation/);
    s.queue[0].errorCode = 'validation'; s.queue[0].status = 'conflict'; await s.api.save(s.form(2, form.dataset.offlineEntity)); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].status, 'pending');
});
test('synchronization waits for dependency confirmation and binds target/version to its immutable result', async () => {
    const s = setup(), form = s.form(); await s.api.save(form); await s.api.action(form.dataset.offlineEntity, 'approve', s.review('local-line-1'));
    const item = s.queue[1], owner = await s.context.offlineStore.identity(), send = s.adapters.get(item.type);
    assert.equal((await send(item, owner)).errorCode, 'dependency'); assert.equal(s.requests(), 0);
    await s.context.offlineStore.put('inventory-results', s.queue[0].id, { entityId: form.dataset.offlineEntity, record: s.record });
    let input; s.context.fetch = async (url, options) => { input = JSON.parse(options.body); return { ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: item.id, record: { ...s.record, status: 'Approved', version: 'b'.repeat(64) } }) }; };
    assert.equal((await send(item, owner)).accepted, true); assert.equal(input.targetId, 1); assert.equal(input.version, s.record.version); assert.equal(input.form.approved_lines['1'], 4);
    assert.equal(Object.hasOwn(input, 'entityId'), false); assert.equal(Object.hasOwn(input, 'display'), false); assert.equal(Object.hasOwn(input, 'dependsOn'), false);
});
test('an unrelated confirmation cannot remove a saved operation or create a local-to-server mapping', async () => {
    const s = setup(), form = s.form(); await s.api.save(form); const item = s.queue[0];
    s.context.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: 'wrong', record: s.record }) });
    assert.equal((await s.adapters.get(item.type)(item, await s.context.offlineStore.identity())).accepted, false); assert.equal((await s.context.offlineStore.list('inventory-results')).length, 0); assert.equal(s.queue.length, 1);
});
test('normal authenticated reads cache metadata; offline list searches and date/location/product filters use original columns', async () => {
    const s = setup(); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online'; const settings = { url: '/inventory-requests', dataType: 'json', data: 'draw=4&search[value]=Tea&source_location_id=1&product_id=1&start_date=2026-11-25&end_date=2026-11-25' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [{ offline_meta: Buffer.from(JSON.stringify(s.record)).toString('base64') }] });
    s.context.navigator.onLine = false;
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, data) => resolve(data.json)));
    assert.equal(result.draw, 4); assert.equal(result.recordsFiltered, 1); assert.match(result.data[0].products, /Tea &lt;pack&gt;/); assert.match(result.data[0].action, /Approve \/ Reject/); assert.doesNotMatch(result.data[0].action, /delete/i); assert.equal(s.requests(), 0);
});
test('offline product autocomplete searches saved source-location variations only, leaving other pages unchanged', async () => {
    const s = setup(); s.context.location.href = 'http://localhost/sub/inventory-requests/create'; const settings = { url: '/purchases/get_products', dataType: 'json', data: 'location_id=1&term=Tea' };
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, data) => resolve(data.json)));
    assert.equal(result.length, 1); assert.equal(result[0].variation_id, 1); assert.match(result[0].text, /&lt;pack&gt;/);
    s.context.location.href = 'http://localhost/sub/purchases/create'; assert.equal(s.api.canRead(settings), false); assert.equal(s.requests(), 0);
});
test('one original review/detail template renders any downloaded record with escaped data and the existing form controls', () => {
    const s = setup(), html = '<html><h1>__IR_NUMBER__</h1><span>__IR_SOURCE__</span><form action="/inventory-requests/0/approve"><input id="offline_inventory_version" value=""><tbody><!-- offline-inventory-lines:start --><!-- offline-inventory-lines:end --></tbody></form></html>';
    const result = s.context.offlineInventoryData.render(html, 'edit', { ...s.record, request_number: '<script>bad</script>' }, { base: 'http://localhost/sub/' });
    assert.match(result, /&lt;script&gt;/); assert.match(result, /name="approved_lines\[9\]"/); assert.match(result, /inventory-requests\/1\/approve/); assert.match(result, /Tea &lt;pack&gt;/); assert.match(result, /max="10"/); assert.doesNotMatch(result, /__IR_/);
});
