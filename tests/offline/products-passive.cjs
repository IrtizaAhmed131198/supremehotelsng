const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../../public/js/');

function setup(offline = true) {
    let transport; let observer; let requests = 0;
    const events = {};
    const writes = [];
    const row = { id: 1, product: 'Original row', sku: 'SKU-1', offline_meta: { location_id: 1, barcodes: ['CODE-1'] } };
    const context = {
        URL, URLSearchParams, navigator: { onLine: !offline },
        OfflineConfig: { baseUrl: 'http://localhost/sub/' }, offlineApp: { connected: !offline, networkState: offline ? 'offline' : 'online' },
        document: { documentElement: { dataset: {} }, addEventListener(name, handler) { (events[name] ||= []).push(handler); }, getElementById: () => null,
            createElement() { throw new Error('Offline logic must not add UI'); } },
        addEventListener() {},
        jQuery: argument => {
            if (typeof argument === 'function') { argument(); return; }
            return { ajaxSuccess(handler) { observer = handler; } };
        },
        offlineStore: {
            identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }),
            list: async collection => collection === 'product-table' ? [{ data: { row } }] : [], pending: async () => [], get: async () => undefined,
            put: async (...args) => writes.push(args)
        },
        fetch: async () => { requests++; throw new Error('Unexpected background API'); }
    };
    context.window = context;
    context.jQuery.ajaxTransport = (type, handler) => { transport = handler; };
    const sandbox = vm.createContext(context);
    vm.runInContext(fs.readFileSync(path.join(root, 'offline-products-data.js'), 'utf8'), sandbox);
    vm.runInContext(fs.readFileSync(path.join(root, 'offline-products.js'), 'utf8'), sandbox);
    return { context, row, writes, events, observer: (...args) => observer(...args), transport: settings => transport(settings), requests: () => requests };
}

test('offline deletion is queued once and hides the row until a server rejection restores it', async () => {
    const state = setup(); const queue = [];
    Object.assign(state.row.offline_meta, { version: 'a'.repeat(64), name: 'Original product' });
    state.context.offlineStore.pending = async () => queue;
    state.context.syncManager = { enqueue: async (type, payload, locationId) => {
        queue.push({ id: 'delete-1', type, payload, locationId, status: 'pending' }); return 'delete-1';
    } };
    await Promise.all([state.context.offlineProducts.queueDelete(1), state.context.offlineProducts.queueDelete(1)]);
    await state.context.offlineProducts.queueDelete(1);
    assert.equal(queue.length, 1); assert.equal(queue[0].type, 'product.delete');
    assert.equal(queue[0].payload.product_id, 1); assert.equal(queue[0].payload.version, 'a'.repeat(64));
    const settings = { url: '/products', type: 'GET', dataType: 'json' };
    const read = () => new Promise(resolve => state.transport(settings).send({}, (status, message, result) => resolve(result.json)));
    assert.equal((await read()).recordsTotal, 0);
    queue[0].status = 'conflict'; queue[0].error = 'Product has sales';
    assert.equal((await read()).recordsTotal, 1);
    await assert.rejects(state.context.offlineProducts.queueDelete(1), /has sales/);
    assert.equal(state.requests(), 0);
});

test('confirmed deleted products remain hidden in old cached lists', async () => {
    const state = setup(); const list = state.context.offlineStore.list;
    state.context.offlineStore.list = async collection => collection === 'product-deletions' ? [{ data: { id: 1 } }] : list(collection);
    const settings = { url: '/products', type: 'GET', dataType: 'json' };
    const result = await new Promise(resolve => state.transport(settings).send({}, (status, message, result) => resolve(result.json)));
    assert.equal(result.data.length, 0); assert.equal(state.requests(), 0);
});

test('deletion refuses unsaved snapshots and products with pending edits without making requests', async () => {
    const state = setup();
    state.context.syncManager = { enqueue: async () => { throw new Error('Must not enqueue'); } };
    await assert.rejects(state.context.offlineProducts.queueDelete(1), /list online once/);
    state.context.offlineStore.pending = async () => [{ id: 'edit-1', type: 'product.update', payload: { product_id: 1 } }];
    await assert.rejects(state.context.offlineProducts.queueDelete(1), /pending edits/);
    assert.equal(state.requests(), 0);
});

test('cancelling the existing delete confirmation creates no local operation', async () => {
    const state = setup(); let confirmed = 0; let queued = 0;
    state.context.swal = async () => { confirmed++; return false; };
    state.context.syncManager = { enqueue: async () => { queued++; } };
    const link = { href: 'http://localhost/sub/products/1' };
    const event = { target: { closest: selector => selector === 'a.delete-product' ? link : null },
        preventDefault() {}, stopImmediatePropagation() {} };
    state.events.click[0](event);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(confirmed, 1); assert.equal(queued, 0); assert.equal(state.requests(), 0);
});
test('the original table uses local data without added controls or background requests', async () => {
    const state = setup();
    const settings = { url: '/products', type: 'GET', dataType: 'json', data: 'draw=7&search[value]=code-1&start=0&length=25' };
    assert.equal(state.context.offlineProducts.canRead(settings), true);
    const response = await new Promise(resolve => state.transport(settings).send({}, (status, message, result) => resolve({ status, result })));
    assert.equal(response.status, 200); assert.equal(response.result.json.draw, 7);
    assert.equal(response.result.json.data[0].product, 'Original row'); assert.equal(state.requests(), 0);
});

test('image warning follows successful persistence and no file is queued or retained in the draft', async () => {
    const state = setup();
    const messages = [];
    const entries = [['name', 'Product'], ['unit_id', '2'], ['product_locations[]', '1'],
        ['image', { size: 123, name: 'photo.jpg' }]];
    const options = id => ({ options: [{ value: id, dataset: {}, textContent: id }] });
    const form = { id: 'quick_add_product_form', dataset: {}, elements: {
        namedItem: name => name === 'unit_id' ? options('2') : name === 'product_locations[]' ? options('1') : null
    } };
    state.context.FormData = class { entries() { return entries[Symbol.iterator](); } };
    state.context.toastr = { warning: message => {
        assert.equal(state.writes.length, 1);
        messages.push(message);
    } };
    state.context.syncManager = { enqueue: async (type, payload) => {
        assert.equal(type, 'product.create'); assert.equal('image' in payload, false); return 'operation-1';
    } };
    assert.equal(await state.context.offlineProducts.queueQuickForm(form), 'operation-1');
    assert.equal(messages.length, 1);
    assert.match(messages[0], /not been stored for synchronization/);
    assert.match(messages[0], /Edit Product/);
    assert.equal(state.writes[0][2].entries.some(([name]) => name === 'image'), false);
    state.context.offlineStore.pending = async () => [];
    state.context.syncManager.enqueue = async () => { throw new Error('Storage unavailable'); };
    await assert.rejects(state.context.offlineProducts.queueQuickForm(form), /Storage unavailable/);
    assert.equal(messages.length, 1);
    assert.equal(state.requests(), 0);
});

test('the existing Edit Product form queues an update once with its saved server version and no requests', async () => {
    const state = setup();
    const queue = [];
    const entries = [['name', 'Edited product'], ['sku', 'SKU-1'], ['unit_id', '2'], ['product_locations[]', '1'],
        ['single_dpp', '10'], ['single_dsp', '20'], ['_method', 'PUT'], ['single_variation_id', '17']];
    const fields = entries.map(([name, value]) => ({ name, value, defaultValue: name === 'name' ? 'Original product' : value,
        type: 'text', tagName: 'INPUT' }));
    for (const [name, value] of [['unit_id', '2'], ['product_locations[]', '1']]) {
        const field = fields.find(input => input.name === name);
        Object.assign(field, { tagName: 'SELECT', multiple: name.endsWith('[]'), options: [
            { value, defaultSelected: true, selected: true, dataset: {}, textContent: value }
        ] });
    }
    fields.push({ name: 'type', value: 'single', disabled: true });
    fields.namedItem = name => fields.find(input => input.name === name);
    const form = { id: 'product_add_form', dataset: {}, elements: fields };
    state.context.document.getElementById = name => name === 'product_id' ? { value: '42' }
        : name === 'offline_product_version' ? { value: 'a'.repeat(64) } : null;
    state.context.FormData = class { entries() { return entries[Symbol.iterator](); } };
    state.context.syncManager = { enqueue: async (type, payload, locationId) => {
        queue.push({ id: 'edit-1', type, payload, locationId }); return 'edit-1';
    } };
    state.context.offlineStore.pending = async () => queue;
    await state.context.offlineProducts.queueQuickForm(form);
    await state.context.offlineProducts.queueQuickForm(form);
    assert.equal(queue.length, 1); assert.equal(queue[0].type, 'product.update');
    assert.equal(queue[0].payload.product_id, 42); assert.equal(queue[0].payload.version, 'a'.repeat(64));
    assert.equal(queue[0].payload.name, 'Edited product'); assert.equal(state.requests(), 0);
    assert.equal(state.writes[0][2].productId, 42);
});
test('normal online table results are observed locally without downloading other records', async () => {
    const state = setup(false);
    await state.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' },
        { url: 'http://localhost/sub/products', type: 'GET', dataType: 'json' }, { data: [state.row] });
    assert.equal(state.writes.length, 1); assert.equal(state.writes[0][0], 'product-table'); assert.equal(state.requests(), 0);
});
test('unsupported actions and responses for another user are not handled as cached reads', async () => {
    const state = setup();
    assert.equal(state.context.offlineProducts.canRead({ url: '/products/1/edit', type: 'GET' }), false);
    assert.equal(state.context.offlineProducts.canRead({ url: '/products/save_quick_product', type: 'POST' }), false);
    const live = setup(false);
    await live.observer({}, { getResponseHeader: () => 'other-user' },
        { url: 'http://localhost/sub/products', type: 'GET', dataType: 'json' }, { data: [live.row] });
    assert.equal(live.writes.length, 0);
});
