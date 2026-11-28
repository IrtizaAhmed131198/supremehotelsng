const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const root = path.join(__dirname, '../../public/js');
function setup() {
    const queue = [], stored = new Map(), adapters = new Map(); let transport, observer, requests = 0;
    const config = { create: 'Original Add form', edit: 'Original Edit form', duration_labels: { days: 'Days', months: 'Months', years: 'Years' },
        actions: '<button class="edit_warranty_button" data-href="/warranties/OFFLINE_ID/edit">Edit</button>', permissions: { create: true, update: true, delete: true } };
    const context = { URL, URLSearchParams, Uint8Array, TextDecoder, atob, crypto: webcrypto, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: false }, OfflineConfig: { baseUrl: 'http://localhost/sub/' }, location: { href: 'http://localhost/sub/warranties' }, offlineApp: { networkState: 'offline', connected: false }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, addEventListener() {},
            getElementById: id => id === 'offline_warranty_markup' ? { textContent: JSON.stringify(config) } : null, createElement() { throw new Error('No extra UI'); } },
        FormData: class { constructor(form) { this.form = form; } entries() { return this.form.entries[Symbol.iterator](); } },
        DOMParser: class { parseFromString(html) { return { body: { innerHTML: html }, querySelector: () => null }; } },
        toastr: { info() {}, error() {} }, jQuery: arg => typeof arg === 'function' ? undefined : { ajaxSuccess(work) { observer = work; } },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }), pending: async () => structuredClone(queue),
            list: async collection => [...stored.values()].filter(item => item.collection === collection),
            put: async (collection, key, data) => stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }),
            update: async (item, remove = false) => { const index = queue.findIndex(row => row.id === item.id); if (remove) queue.splice(index, 1); else queue[index] = structuredClone(item); } },
        syncManager: { register: (type, sender) => adapters.set(type, sender), enqueue: async (type, payload) => {
            const item = { id: webcrypto.randomUUID(), scope: 'owner', type, payload: structuredClone(payload), attempts: 0, status: 'pending' }; queue.push(item); return item.id;
        } }, fetch: async () => { requests++; throw new Error('Unexpected background request'); } };
    context.window = context; context.jQuery.ajaxTransport = (type, work) => { transport = work; };
    const sandbox = vm.createContext(context); for (const file of ['offline-dashboard-policy.js', 'offline-warranties.js']) vm.runInContext(fs.readFileSync(path.join(root, file), 'utf8'), sandbox);
    const form = (id = null, name = 'Standard') => ({ id: 'warranty_form', dataset: id ? { offlineEntity: String(id) } : {},
        action: 'http://localhost/sub/warranties/' + (id || ''), entries: [['name', name], ['description', 'Description'], ['duration', '12'], ['duration_type', 'months'], ...(id ? [['_method', 'PUT']] : [])] });
    const record = { id: 1, name: 'Standard', description: 'Description', duration: 12, duration_type: 'months', version: 'a'.repeat(64) };
    return { context, api: context.offlineWarranties, queue, stored, adapters, config, form, record, requests: () => requests, transport: settings => transport(settings), observer: (...args) => observer(...args) };
}
test('offline Add, Edit and Delete preserve one unsent local operation without requests', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form); await s.api.save(s.form(form.dataset.offlineEntity, 'Edited'));
    assert.equal(s.queue.length, 1); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].type, 'warranty.create'); assert.equal(s.queue[0].payload.name, 'Edited');
    await s.api.remove(form.dataset.offlineEntity); assert.equal(s.queue.length, 0); assert.equal((await s.api.state()).records.size, 0); assert.equal(s.requests(), 0);
});
test('existing warranty edits retain the target and duration; rejected deletion restores the original row', async () => {
    const s = setup(); await s.context.offlineStore.put('warranty-records', '1', { record: s.record });
    const form = s.form(1); form.entries[2][1] = '2'; form.entries[3][1] = 'years'; await s.api.save(form);
    assert.equal(s.queue[0].payload.targetId, 1); assert.equal(s.queue[0].payload.duration, 2); assert.equal(s.queue[0].payload.duration_type, 'years');
    await s.api.remove('1'); assert.equal((await s.api.state()).records.size, 0);
    s.queue[0].status = 'conflict'; s.queue[0].error = 'Permission changed'; assert.equal((await s.api.state()).get('1').name, 'Standard');
    await assert.rejects(s.api.remove('1'), /Permission changed/);
});
test('unknown outcomes cannot be changed and validation-rejected drafts remain correctable', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form); s.queue[0].attempts = 1;
    await assert.rejects(s.api.save(s.form(form.dataset.offlineEntity)), /awaiting server confirmation/); await assert.rejects(s.api.remove(form.dataset.offlineEntity), /awaiting confirmation/);
    s.queue[0].status = 'conflict'; s.queue[0].errorCode = 'validation'; await s.api.save(s.form(form.dataset.offlineEntity, 'Corrected'));
    assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].status, 'pending');
});
test('name, positive whole-number duration and duration type are validated before saving', async () => {
    const s = setup(); await assert.rejects(s.api.save(s.form(null, '')), /warranty name/);
    const long = s.form(); long.entries[1][1] = 'x'.repeat(5001); await assert.rejects(s.api.save(long), /Description/);
    for (const value of ['0', '-1', '1.5', '']) { const invalid = s.form(); invalid.entries[2][1] = value; await assert.rejects(s.api.save(invalid), /whole-number duration/); }
    const invalid = s.form(); invalid.entries[3][1] = 'weeks'; await assert.rejects(s.api.save(invalid), /days, months or years/);
    assert.equal(s.queue.length, 0);
});
test('normal authorized table reads are cached and offline search preserves the existing columns and escaped text', async () => {
    const s = setup(); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online';
    const record = { ...s.record, name: 'Ø¨Ø±Ø§Ù†Úˆ <warranty>' }, raw = Buffer.from(JSON.stringify(record)).toString('base64'), settings = { url: '/warranties', dataType: 'json', data: 'draw=6&search[value]=warranty' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [{ offline_meta: raw }] });
    await s.observer({}, { getResponseHeader: () => 'other-user' }, settings, { data: [{ offline_meta: { ...s.record, id: 2 } }] });
    s.context.navigator.onLine = false; const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.draw, 6); assert.equal(result.recordsFiltered, 1); assert.match(result.data[0].name, /&lt;warranty&gt;/); assert.match(result.data[0].action, /warranties\/1\/edit/); assert.equal(result.data[0].duration, '12 Months'); assert.equal(s.requests(), 0);
});
test('sync requires the matching operation confirmation before storing the server mapping', async () => {
    const s = setup(); await s.api.save(s.form()); const item = s.queue[0], owner = await s.context.offlineStore.identity(), send = s.adapters.get(item.type);
    let result = { accepted: true, operationId: 'wrong', record: s.record };
    s.context.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => result });
    assert.equal((await send(item, owner)).accepted, false); assert.equal(s.stored.size, 0); result.operationId = item.id;
    assert.equal((await send(item, owner)).accepted, true); assert.equal((await s.api.state()).get(item.payload.entityId).id, 1);
});
test('Warranties adapter leaves other modules and their Quick Add workflow unchanged', () => {
    const s = setup(); assert.equal(s.api.canRead({ url: '/warranties/create?quick_add=1' }), false);
    s.context.location.href = 'http://localhost/sub/products/create'; assert.equal(s.api.canRead({ url: '/warranties', dataType: 'json' }), false);
});
