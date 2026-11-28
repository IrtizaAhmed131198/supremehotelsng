const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const root = path.join(__dirname, '../../public/js');

function setup() {
    const queue = [], stored = new Map(), adapters = new Map(), messages = [];
    let transport, observer, requests = 0;
    const config = { create: '<div>Original create form</div>', edit: '<div>Original edit form</div>',
        actions: '<button data-href="http://localhost/sub/variation-templates/OFFLINE_ID/edit" class="edit_variation_button">Edit</button>',
        permissions: { create: true, update: true, delete: true } };
    const context = { URL, URLSearchParams, Uint8Array, TextDecoder, atob, crypto: webcrypto, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: false }, OfflineConfig: { baseUrl: 'http://localhost/sub/' }, location: { href: 'http://localhost/sub/variation-templates' },
        offlineApp: { networkState: 'offline', connected: false }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, addEventListener() {},
            getElementById: id => id === 'offline_variation_markup' ? { textContent: JSON.stringify(config) } : null,
            createElement() { throw new Error('Must preserve the existing UI'); } },
        FormData: class { constructor(form) { this.form = form; } entries() { return this.form.entries[Symbol.iterator](); } },
        DOMParser: class { parseFromString(html) { return { body: { innerHTML: html }, querySelector: () => null }; } },
        toastr: { info: message => messages.push(message), error: message => messages.push(message) },
        jQuery: arg => typeof arg === 'function' ? undefined : { ajaxSuccess(work) { observer = work; } },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }),
            pending: async () => structuredClone(queue),
            list: async collection => [...stored.values()].filter(item => item.collection === collection),
            put: async (collection, key, data) => stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }),
            update: async (item, remove = false) => { const index = queue.findIndex(row => row.id === item.id); if (remove) queue.splice(index, 1); else queue[index] = structuredClone(item); } },
        syncManager: { register: (type, sender) => adapters.set(type, sender), enqueue: async (type, payload) => {
            const item = { id: webcrypto.randomUUID(), scope: 'owner', type, payload: structuredClone(payload), attempts: 0, status: 'pending' }; queue.push(item); return item.id;
        } }, fetch: async () => { requests++; throw new Error('Unexpected background request'); } };
    context.window = context; context.jQuery.ajaxTransport = (type, work) => { transport = work; };
    const sandbox = vm.createContext(context);
    for (const file of ['offline-dashboard-policy.js', 'offline-variations.js']) vm.runInContext(fs.readFileSync(path.join(root, file), 'utf8'), sandbox);
    const api = context.offlineVariations;
    const create = (name = 'Size') => ({ id: 'variation_add_form', dataset: {}, entries: [['name', name], ['variation_values[]', 'Small'], ['variation_values[]', 'Large']] });
    const edit = id => ({ id: 'variation_edit_form', action: 'http://localhost/sub/variation-templates/' + id, dataset: { offlineEntity: String(id) },
        entries: [['name', 'Edited size'], ['edit_variation_values[11]', 'Mini'], ['edit_variation_values[12]', 'Large']] });
    const record = { id: 1, name: 'Size', version: 'a'.repeat(64), used: false, values: [{ id: 11, name: 'Small' }, { id: 12, name: 'Large' }] };
    return { context, api, queue, stored, config, adapters, create, edit, record, requests: () => requests,
        transport: settings => transport(settings), observer: (...args) => observer(...args) };
}

test('create, edit and delete a never-sent local template without making server requests', async () => {
    const s = setup(), form = s.create();
    const id = await s.api.save(form);
    let state = await s.api.state(); assert.equal(state.records.size, 1);
    const edit = s.edit(form.dataset.offlineEntity); edit.entries = [['name', 'Renamed'], ['edit_variation_values[local-value-0]', 'Mini'], ['edit_variation_values[local-value-1]', 'Large']];
    assert.equal(await s.api.save(edit), id); assert.equal(s.queue.length, 1); assert.equal(s.queue[0].type, 'variation.create');
    assert.equal(s.queue[0].payload.name, 'Renamed'); assert.equal(s.queue[0].payload.values[0].id, null);
    await s.api.remove(form.dataset.offlineEntity);
    assert.equal(s.queue.length, 0); assert.equal((await s.api.state()).records.size, 0); assert.equal(s.requests(), 0);
});

test('existing offline edits preserve IDs and a never-sent edit can become a deletion', async () => {
    const s = setup(); await s.context.offlineStore.put('variation-records', '1', { record: s.record });
    const id = await s.api.save(s.edit(1));
    assert.equal(s.queue[0].type, 'variation.update'); assert.equal(s.queue[0].payload.values[0].id, 11);
    assert.equal((await s.api.state()).get('1').name, 'Edited size');
    assert.equal(await s.api.remove('1'), id); assert.equal(s.queue[0].type, 'variation.delete');
    assert.equal((await s.api.state()).records.size, 0);
    s.queue[0].status = 'conflict'; s.queue[0].error = 'Used by products';
    assert.equal((await s.api.state()).get('1').name, 'Size'); assert.equal(s.requests(), 0);
});

test('attempted operations cannot change before confirmation; rejected validation can be corrected', async () => {
    const s = setup(); await s.context.offlineStore.put('variation-records', '1', { record: s.record });
    await s.api.save(s.edit(1)); s.queue[0].attempts = 1;
    await assert.rejects(s.api.save(s.edit(1)), /awaiting server confirmation/);
    await assert.rejects(s.api.remove('1'), /awaiting confirmation/);
    s.queue[0].status = 'conflict'; s.queue[0].errorCode = 'validation';
    const corrected = s.edit(1); corrected.entries[0][1] = 'Corrected';
    await s.api.save(corrected); assert.equal(s.queue.length, 1); assert.equal(s.queue[0].status, 'pending');
    assert.equal(s.queue[0].payload.name, 'Corrected');
});

test('a rejected new template remains visible so it can be corrected without losing the operation', async () => {
    const s = setup(), form = s.create(); await s.api.save(form);
    const id = s.queue[0].id; s.queue[0].attempts = 1; s.queue[0].status = 'conflict'; s.queue[0].errorCode = 'validation';
    assert.equal((await s.api.state()).records.size, 1);
    const edit = s.edit(form.dataset.offlineEntity); edit.entries = [['name', 'Corrected'], ['edit_variation_values[local-value-0]', 'Mini']];
    await s.api.save(edit); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].status, 'pending');
});

test('required values, distinct values, permissions and used-template protection remain enforced', async () => {
    const s = setup();
    await assert.rejects(s.api.save(s.create('')), /variation name/);
    const duplicate = s.create(); duplicate.entries[2][1] = 'small'; await assert.rejects(s.api.save(duplicate), /distinct/);
    s.config.permissions.create = false; await assert.rejects(s.api.save(s.create()), /permission/);
    await s.context.offlineStore.put('variation-records', '1', { record: { ...s.record, used: true } });
    await assert.rejects(s.api.remove('1'), /used by products/); assert.equal(s.queue.length, 0);
});

test('only normal table results for the active account are saved with a full version and Unicode names', async () => {
    const s = setup(); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online';
    const record = { ...s.record, name: 'سائز <size>' }, raw = Buffer.from(JSON.stringify(record)).toString('base64');
    const settings = { url: '/variation-templates', dataType: 'json' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [['Size', 'Small, Large', 'actions', raw]] });
    assert.equal((await s.api.state()).get('1').name, record.name);
    await s.observer({}, { getResponseHeader: () => 'another-user' }, settings, { data: [['Other', '', '', { ...s.record, id: 2 }]] });
    assert.equal((await s.api.state()).records.size, 1); assert.equal(s.requests(), 0);
});

test('the original offline table supports search, pagination and existing action markup', async () => {
    const s = setup(); await s.context.offlineStore.put('variation-records', '1', { record: s.record });
    const settings = { url: '/variation-templates', dataType: 'json', data: 'draw=8&search[value]=Small&start=0&length=10' };
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.draw, 8); assert.equal(result.recordsFiltered, 1); assert.equal(result.data[0][0], 'Size');
    assert.match(result.data[0][2], /variation-templates\/1\/edit/); assert.equal(s.requests(), 0);
});

test('sync persists an attempt before sending so an interrupted request cannot be edited as unsent', async () => {
    const order = [], item = { id: 'operation', type: 'variation.create', scope: 'owner', attempts: 0, status: 'pending' };
    const context = { navigator: { onLine: true, locks: { request: async (name, options, work) => work({}) } },
        offlineApp: { connected: true }, CustomEvent: class {}, dispatchEvent() {},
        offlineStore: { identity: async () => ({ scope: 'owner' }), pending: async () => [structuredClone(item)],
            update: async updated => { order.push('persist:' + updated.attempts); Object.assign(item, updated); } } };
    context.window = context; const sandbox = vm.createContext(context);
    vm.runInContext(fs.readFileSync(path.join(root, 'sync-manager.js'), 'utf8'), sandbox);
    context.syncManager.register('variation.create', async () => { order.push('send'); throw new Error('Lost response'); });
    await context.syncManager.syncAll();
    assert.deepEqual(order.slice(0, 2), ['persist:1', 'send']); assert.equal(item.attempts, 1); assert.equal(item.status, 'failed');
});

test('synchronization needs a matching confirmation and stores successful local-to-server mappings', async () => {
    const s = setup(); await s.api.save(s.create()); const item = s.queue[0];
    const owner = await s.context.offlineStore.identity();
    const send = s.adapters.get(item.type);
    let response = { accepted: true, operationId: 'different', record: s.record };
    s.context.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => response });
    assert.equal((await send(item, owner)).accepted, false);
    assert.equal(s.stored.size, 0);
    response.operationId = item.id; response.record = { id: 1, name: 'Incomplete' };
    assert.equal((await send(item, owner)).accepted, false);
    response.record = s.record;
    assert.equal((await send(item, owner)).accepted, true);
    assert.equal((await s.api.state()).get(item.payload.entityId).id, 1);
    assert.ok(s.stored.has('variation-results:' + item.id));
});
