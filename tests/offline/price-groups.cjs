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
    const config = { create: 'Original create', edit: 'Original edit', permissions: { create: true, update: true },
        actions: ['<button class="activate_deactivate_spg" data-href="/selling-price-group/activate-deactivate/OFFLINE_ID">Activate</button>',
            '<button class="activate_deactivate_spg" data-href="/selling-price-group/activate-deactivate/OFFLINE_ID">Deactivate</button>'] };
    const context = { URL, URLSearchParams, Uint8Array, TextDecoder, atob, crypto: webcrypto, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: false }, OfflineConfig: { baseUrl: 'http://localhost/sub/' }, location: { href: 'http://localhost/sub/selling-price-group' },
        offlineApp: { networkState: 'offline', connected: false }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, addEventListener() {},
            getElementById: id => id === 'offline_price_group_markup' ? { textContent: JSON.stringify(config) } : null,
            createElement() { throw new Error('No new UI'); } },
        FormData: class { constructor(form) { this.form = form; } entries() { return this.form.entries[Symbol.iterator](); } },
        DOMParser: class { parseFromString(html) { return { body: { innerHTML: html }, querySelector: () => null }; } },
        toastr: { info: message => messages.push(message), error: message => messages.push(message) },
        jQuery: arg => typeof arg === 'function' ? undefined : { ajaxSuccess(work) { observer = work; } },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }), pending: async () => structuredClone(queue),
            list: async collection => [...stored.values()].filter(item => item.collection === collection),
            put: async (collection, key, data) => stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }),
            update: async (item, remove = false) => { const index = queue.findIndex(row => row.id === item.id); if (remove) queue.splice(index, 1); else queue[index] = structuredClone(item); } },
        syncManager: { register: (type, sender) => adapters.set(type, sender), enqueue: async (type, payload) => {
            const item = { id: webcrypto.randomUUID(), scope: 'owner', type, payload: structuredClone(payload), attempts: 0, status: 'pending' }; queue.push(item); return item.id;
        } }, fetch: async () => { requests++; throw new Error('Unexpected background API'); } };
    context.window = context; context.jQuery.ajaxTransport = (type, work) => { transport = work; };
    const sandbox = vm.createContext(context);
    for (const file of ['offline-dashboard-policy.js', 'offline-price-groups.js']) vm.runInContext(fs.readFileSync(path.join(root, file), 'utf8'), sandbox);
    const form = (id = null, name = 'Wholesale') => ({ id: 'selling_price_group_form', dataset: id ? { offlineEntity: String(id) } : {},
        action: 'http://localhost/sub/selling-price-group/' + (id || ''), entries: [['name', name], ['description', 'Bulk customers'], ...(id ? [['_method', 'PUT']] : [])] });
    const record = { id: 1, name: 'Wholesale', description: 'Bulk customers', is_active: true, version: 'a'.repeat(64) };
    return { context, api: context.offlinePriceGroups, queue, stored, adapters, config, form, record, requests: () => requests,
        transport: settings => transport(settings), observer: (...args) => observer(...args) };
}

test('offline create, edit, status change and delete operate on the same unsent draft without requests', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form);
    await s.api.save(s.form(form.dataset.offlineEntity, 'Trade')); await s.api.setStatus(form.dataset.offlineEntity);
    assert.equal(s.queue.length, 1); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].type, 'priceGroup.create');
    assert.equal(s.queue[0].payload.name, 'Trade'); assert.equal(s.queue[0].payload.is_active, false);
    assert.equal((await s.api.state()).records.size, 1);
    await s.api.remove(form.dataset.offlineEntity); assert.equal(s.queue.length, 0); assert.equal((await s.api.state()).records.size, 0); assert.equal(s.requests(), 0);
});
test('an existing group status and name edit merge without losing either change', async () => {
    const s = setup(); await s.context.offlineStore.put('price-group-records', '1', { record: s.record });
    const id = await s.api.setStatus('1'); assert.equal(s.queue[0].type, 'priceGroup.status');
    await s.api.save(s.form(1, 'Trade')); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].type, 'priceGroup.update');
    assert.equal(s.queue[0].payload.is_active, false); assert.equal(s.queue[0].payload.name, 'Trade');
    await s.api.setStatus('1'); assert.equal(s.queue[0].payload.is_active, true);
    assert.equal(s.queue.length, 1); assert.equal(s.requests(), 0);
});
test('existing deletion hides a row, and a server rejection restores the cached row', async () => {
    const s = setup(); await s.context.offlineStore.put('price-group-records', '1', { record: s.record });
    await s.api.save(s.form(1)); const id = await s.api.remove('1');
    assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].type, 'priceGroup.delete'); assert.equal((await s.api.state()).records.size, 0);
    s.queue[0].status = 'conflict'; s.queue[0].error = 'Permission changed';
    assert.equal((await s.api.state()).records.size, 1); await assert.rejects(s.api.remove('1'), /Permission changed/);
});
test('unknown outcomes cannot be edited, while confirmed validation errors retain a correctable operation', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form); s.queue[0].attempts = 1;
    await assert.rejects(s.api.save(s.form(form.dataset.offlineEntity)), /awaiting server confirmation/);
    await assert.rejects(s.api.remove(form.dataset.offlineEntity), /awaiting confirmation/);
    s.queue[0].errorCode = 'validation'; s.queue[0].status = 'conflict';
    await s.api.save(s.form(form.dataset.offlineEntity, 'Corrected')); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].status, 'pending');
});
test('required fields and action permissions remain enforced offline', async () => {
    const s = setup(); await assert.rejects(s.api.save(s.form(null, '')), /group name/);
    const form = s.form(); form.entries[1][1] = 'x'.repeat(5001); await assert.rejects(s.api.save(form), /Description/);
    s.config.permissions.create = false; await assert.rejects(s.api.save(s.form()), /permission/);
    await assert.rejects(s.api.setStatus('1'), /permission/); await assert.rejects(s.api.remove('1'), /permission/);
    assert.equal(s.queue.length, 0);
});
test('normal authorized table responses cache complete Unicode records without extra API calls', async () => {
    const s = setup(); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online';
    const record = { ...s.record, name: 'گروپ <trade>' }, raw = Buffer.from(JSON.stringify(record)).toString('base64');
    const settings = { url: '/selling-price-group', dataType: 'json' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [[record.name, '', '', raw]] });
    assert.equal((await s.api.state()).get('1').name, record.name);
    await s.observer({}, { getResponseHeader: () => 'other-account' }, settings, { data: [['Other', '', '', { ...s.record, id: 2 }]] });
    assert.equal((await s.api.state()).records.size, 1); assert.equal(s.requests(), 0);
});
test('offline table search and existing status action use locally saved data', async () => {
    const s = setup(); await s.context.offlineStore.put('price-group-records', '1', { record: s.record });
    await s.api.setStatus('1');
    const settings = { url: '/selling-price-group', dataType: 'json', data: 'draw=9&search[value]=bulk&length=10' };
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.draw, 9); assert.equal(result.recordsFiltered, 1); assert.match(result.data[0][2], />Activate</); assert.equal(s.requests(), 0);
});
test('sync accepts only matching operation and record confirmations', async () => {
    const s = setup(); await s.api.save(s.form()); const item = s.queue[0], owner = await s.context.offlineStore.identity();
    let result = { accepted: true, operationId: 'wrong', record: s.record };
    s.context.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => result });
    const send = s.adapters.get(item.type); assert.equal((await send(item, owner)).accepted, false); assert.equal(s.stored.size, 0);
    result.operationId = item.id; assert.equal((await send(item, owner)).accepted, true);
    assert.equal((await s.api.state()).get(item.payload.entityId).id, 1);
});
