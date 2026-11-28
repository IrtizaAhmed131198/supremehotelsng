const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const root = path.join(__dirname, '../../public/js');
function setup() {
    const queue = [], stored = new Map(), adapters = new Map(); let transport, observer, requests = 0;
    const config = { bases: [], create: 'Original Add form', edit: 'Original Edit form', labels: { yes: 'Yes', no: 'No' },
        actions: '<button class="edit_unit_button" data-href="/units/OFFLINE_ID/edit">Edit</button>', permissions: { create: true, update: true, delete: true } };
    const fields = {};
    const context = { URL, URLSearchParams, Uint8Array, TextDecoder, atob, crypto: webcrypto, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: false }, OfflineConfig: { baseUrl: 'http://localhost/sub/' }, location: { href: 'http://localhost/sub/units' },
        offlineApp: { networkState: 'offline', connected: false }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, addEventListener() {},
            getElementById: id => id === 'offline_unit_markup' ? { textContent: JSON.stringify(config) } : fields[id] || null,
            createElement() { throw new Error('No new UI controls allowed'); } },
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
    const sandbox = vm.createContext(context);
    for (const file of ['offline-dashboard-policy.js', 'offline-units.js']) vm.runInContext(fs.readFileSync(path.join(root, file), 'utf8'), sandbox);
    const form = (id = null, name = 'Piece') => ({ id: id ? 'unit_edit_form' : 'unit_add_form', dataset: id ? { offlineEntity: String(id) } : {},
        action: 'http://localhost/sub/units/' + (id || ''), entries: [['actual_name', name], ['short_name', 'pc'], ['allow_decimal', '0']] });
    const record = { id: 1, actual_name: 'Piece', short_name: 'pc', allow_decimal: false, base_unit_id: null, base_unit_multiplier: null, version: 'a'.repeat(64) };
    return { context, api: context.offlineUnits, queue, stored, adapters, config, fields, form, record, requests: () => requests,
        transport: settings => transport(settings), observer: (...args) => observer(...args) };
}
test('offline Add, Edit and Delete keep one unsent local draft without requests', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form);
    await s.api.save(s.form(form.dataset.offlineEntity, 'Pieces')); assert.equal(s.queue.length, 1);
    assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].type, 'unit.create'); assert.equal(s.queue[0].payload.actual_name, 'Pieces');
    await s.api.remove(form.dataset.offlineEntity); assert.equal(s.queue.length, 0); assert.equal((await s.api.state()).records.size, 0); assert.equal(s.requests(), 0);
});
test('base unit multipliers normalize localized numbers and dependent drafts protect their base', async () => {
    const s = setup(); s.config.bases = [s.record]; s.fields.__thousand = { value: '.' }; s.fields.__decimal = { value: ',' };
    const form = s.form(null, 'Box'); form.entries.push(['define_base_unit', '1'], ['base_unit_id', '1'], ['base_unit_multiplier', '1.234,5']);
    await s.api.save(form); assert.equal(s.queue[0].payload.base_unit_id, 1); assert.equal(s.queue[0].payload.base_unit_multiplier, 1234.5);
    await assert.rejects(s.api.remove('1'), /dependent units/);
    const self = s.form(1); self.entries.push(['define_base_unit', '1'], ['base_unit_id', '1'], ['base_unit_multiplier', '2']);
    await assert.rejects(s.api.save(self), /another available base unit/); assert.equal(s.requests(), 0);
});
test('new local base units can be referenced and resolve to a server ID only after base confirmation', async () => {
    const s = setup(), base = s.form(); await s.api.save(base);
    const child = s.form(null, 'Box'); child.entries.push(['define_base_unit', '1'], ['base_unit_id', base.dataset.offlineEntity], ['base_unit_multiplier', '12']);
    await s.api.save(child); const pending = s.queue[1], owner = await s.context.offlineStore.identity(), send = s.adapters.get('unit.create');
    const waiting = await send(pending, owner); assert.equal(waiting.accepted, false); assert.equal(waiting.errorCode, 'dependency'); assert.equal(s.requests(), 0);
    await s.context.offlineStore.put('unit-results', s.queue[0].id, { entityId: base.dataset.offlineEntity, record: s.record });
    let sent;
    s.context.fetch = async (url, options) => { sent = JSON.parse(options.body); return { ok: true, status: 200, headers: { get: () => 'application/json' },
        json: async () => ({ accepted: true, operationId: pending.id, record: { ...s.record, id: 2, actual_name: 'Box', base_unit_id: 1, base_unit_multiplier: 12 } }) }; };
    assert.equal((await send(pending, owner)).accepted, true); assert.equal(sent.base_unit_id, 1); assert.equal(sent.base_unit_multiplier, 12);
});
test('existing deletion hides its row and rejection restores it; unknown outcomes cannot be changed', async () => {
    const s = setup(); await s.context.offlineStore.put('unit-records', '1', { record: s.record });
    await s.api.save(s.form(1, 'Edited')); s.queue[0].attempts = 1;
    await assert.rejects(s.api.save(s.form(1)), /awaiting server confirmation/); await assert.rejects(s.api.remove('1'), /awaiting confirmation/);
    s.queue[0].errorCode = 'validation'; await s.api.remove('1'); assert.equal(s.queue[0].type, 'unit.delete'); assert.equal((await s.api.state()).records.size, 0);
    s.queue[0].status = 'conflict'; s.queue[0].error = 'Used by a product'; assert.equal((await s.api.state()).records.size, 1);
    await assert.rejects(s.api.remove('1'), /Used by a product/);
});
test('required names, decimal selection, positive multipliers and permissions are enforced', async () => {
    const s = setup(); await assert.rejects(s.api.save(s.form(null, '')), /unit name/);
    const noDecimal = s.form(); noDecimal.entries.pop(); await assert.rejects(s.api.save(noDecimal), /allows decimals/);
    s.config.bases = [s.record];
    const invalid = s.form(); invalid.entries.push(['define_base_unit', '1'], ['base_unit_id', '1'], ['base_unit_multiplier', '-1']); await assert.rejects(s.api.save(invalid), /positive/);
    s.config.permissions.create = false; await assert.rejects(s.api.save(s.form()), /permission/);
    assert.equal(s.queue.length, 0);
});
test('normal authorized table results cache complete Unicode records and preserve object columns offline', async () => {
    const s = setup(); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online';
    const record = { ...s.record, actual_name: 'یونٹ <piece>' }, raw = Buffer.from(JSON.stringify(record)).toString('base64'), settings = { url: '/units', dataType: 'json', data: 'draw=5&search[value]=piece' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [{ offline_meta: raw }] });
    assert.equal((await s.api.state()).get('1').actual_name, record.actual_name);
    await s.observer({}, { getResponseHeader: () => 'other-user' }, settings, { data: [{ offline_meta: { ...s.record, id: 2 } }] });
    s.context.navigator.onLine = false;
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.draw, 5); assert.equal(result.recordsFiltered, 1); assert.equal(result.data[0].allow_decimal, 'No');
    assert.match(result.data[0].actual_name, /&lt;piece&gt;/); assert.equal(s.requests(), 0);
});
test('Units adapters leave Quick Add in other modules on the existing workflow', () => {
    const s = setup(); assert.equal(s.api.canRead({ url: '/units/create?quick_add=1' }), false);
    s.context.location.href = 'http://localhost/sub/products/create'; assert.equal(s.api.canRead({ url: '/units', dataType: 'json' }), false);
});
