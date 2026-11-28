const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const root = path.join(__dirname, '../../public/js');
function setup() {
    const queue = [], stored = new Map(), adapters = new Map(), warnings = []; let transport, observer, requests = 0;
    const config = { parents: [], create: 'Original Add form', edit: 'Original Edit form', locations: { 1: 'Main' }, single_location: [1],
        actions: '<button class="edit_category_button" data-href="/taxonomies/OFFLINE_ID/edit?type=product">Edit</button>', permissions: { create: true, update: true, delete: true } };
    const context = { URL, URLSearchParams, Uint8Array, TextDecoder, atob, crypto: webcrypto, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: false }, OfflineConfig: { baseUrl: 'http://localhost/sub/' }, location: { href: 'http://localhost/sub/taxonomies?type=product' },
        offlineApp: { networkState: 'offline', connected: false }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, addEventListener() {},
            getElementById: id => id === 'offline_category_markup' ? { textContent: JSON.stringify(config) } : null, createElement() { throw new Error('No extra UI'); } },
        FormData: class { constructor(form) { this.form = form; } entries() { return this.form.entries[Symbol.iterator](); } },
        DOMParser: class { parseFromString(html) { return { body: { innerHTML: html }, querySelector: () => null }; } },
        toastr: { info() {}, error() {}, warning: message => warnings.push(message) }, jQuery: arg => typeof arg === 'function' ? undefined : { ajaxSuccess(work) { observer = work; } },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }), pending: async () => structuredClone(queue),
            list: async collection => [...stored.values()].filter(item => item.collection === collection),
            put: async (collection, key, data) => stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }),
            update: async (item, remove = false) => { const index = queue.findIndex(row => row.id === item.id); if (remove) queue.splice(index, 1); else queue[index] = structuredClone(item); } },
        syncManager: { register: (type, sender) => adapters.set(type, sender), enqueue: async (type, payload) => {
            const item = { id: webcrypto.randomUUID(), scope: 'owner', type, payload: structuredClone(payload), attempts: 0, status: 'pending' }; queue.push(item); return item.id;
        } }, fetch: async () => { requests++; throw new Error('Unexpected background request'); } };
    context.window = context; context.jQuery.ajaxTransport = (type, work) => { transport = work; };
    const sandbox = vm.createContext(context); for (const file of ['offline-dashboard-policy.js', 'offline-categories.js']) vm.runInContext(fs.readFileSync(path.join(root, file), 'utf8'), sandbox);
    const form = (id = null, name = 'Food') => ({ id: id ? 'category_edit_form' : 'category_add_form', dataset: id ? { offlineEntity: String(id) } : {},
        action: 'http://localhost/sub/taxonomies/' + (id || ''), entries: [['name', name], ['short_code', 'F'], ['description', 'Food items'], ['business_location[]', '1'], ...(!id ? [['category_type', 'product']] : [])] });
    const record = { id: 1, name: 'Food', short_code: 'F', description: 'Food items', parent_id: 0, business_location: [1], icon: 'uploads/category_icons/existing.png', version: 'a'.repeat(64) };
    return { context, api: context.offlineCategories, queue, stored, adapters, config, warnings, form, record, requests: () => requests,
        transport: settings => transport(settings), observer: (...args) => observer(...args) };
}
test('selected images never enter the queue and warn only after a successful local save', async () => {
    const s = setup(), form = s.form(); form.entries.push(['icon', { size: 123, name: 'invalid-image.bin' }]);
    await s.api.save(form); assert.equal(s.queue.length, 1); assert.equal('icon' in s.queue[0].payload, false);
    assert.equal(s.warnings.length, 1); assert.match(s.warnings[0], /not been stored for synchronization/); assert.match(s.warnings[0], /Edit Category/);
    s.context.syncManager.enqueue = async () => { throw new Error('Storage unavailable'); };
    await assert.rejects(s.api.save(s.form(null, 'Other')), /Storage unavailable/); assert.equal(s.warnings.length, 1);
    const blank = s.form(null, ''); blank.entries.push(['icon', { size: 100 }]); await assert.rejects(s.api.save(blank), /category name/); assert.equal(s.warnings.length, 1);
    const brochure = s.form(); brochure.entries.push(['brochure', { size: 100 }]); await assert.rejects(s.api.save(brochure), /Other attachments/);
});
test('offline Add, Edit and Delete use one unsent local draft without requests', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form); await s.api.save(s.form(form.dataset.offlineEntity, 'Drinks'));
    assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].type, 'category.create'); assert.equal(s.queue[0].payload.name, 'Drinks');
    await s.api.remove(form.dataset.offlineEntity); assert.equal(s.queue.length, 0); assert.equal((await s.api.state()).records.size, 0); assert.equal(s.requests(), 0);
});
test('existing image remains visible in local records while offline edits never include it', async () => {
    const s = setup(); await s.context.offlineStore.put('category-records', '1', { record: s.record }); await s.api.save(s.form(1, 'Edited'));
    assert.equal((await s.api.state()).get('1').icon, s.record.icon); assert.equal('icon' in s.queue[0].payload, false);
    await s.api.remove('1'); assert.equal((await s.api.state()).records.size, 0); s.queue[0].status = 'conflict'; s.queue[0].error = 'Used by products';
    assert.equal((await s.api.state()).get('1').name, 'Food'); await assert.rejects(s.api.remove('1'), /Used by products/);
});
test('new parent dependencies resolve only after server confirmation and parents with children cannot be deleted', async () => {
    const s = setup(), parent = s.form(); await s.api.save(parent);
    const child = s.form(null, 'Tea'); child.entries.push(['add_as_sub_cat', '1'], ['parent_id', parent.dataset.offlineEntity]); await s.api.save(child);
    await assert.rejects(s.api.remove(parent.dataset.offlineEntity), /subcategories/);
    const item = s.queue[1], owner = await s.context.offlineStore.identity(), send = s.adapters.get('category.create');
    assert.equal((await send(item, owner)).errorCode, 'dependency'); assert.equal(s.requests(), 0);
    await s.context.offlineStore.put('category-results', s.queue[0].id, { entityId: parent.dataset.offlineEntity, record: s.record });
    let payload; s.context.fetch = async (url, options) => { payload = JSON.parse(options.body); return { ok: true, status: 200, headers: { get: () => 'application/json' },
        json: async () => ({ accepted: true, operationId: item.id, record: { ...s.record, id: 2, name: 'Tea', parent_id: 1 } }) }; };
    assert.equal((await send(item, owner)).accepted, true); assert.equal(payload.parent_id, 1);
});
test('required locations, category scope, permissions and pending outcomes are enforced', async () => {
    const s = setup(), invalid = s.form(); invalid.entries = invalid.entries.map(([key, value]) => [key, key === 'business_location[]' ? '99' : value]);
    await assert.rejects(s.api.save(invalid), /available business location/);
    const wrong = s.form(); wrong.entries.at(-1)[1] = 'contact'; await assert.rejects(s.api.save(wrong), /Only product/);
    const form = s.form(); await s.api.save(form); s.queue[0].attempts = 1; await assert.rejects(s.api.save(s.form(form.dataset.offlineEntity)), /awaiting server confirmation/);
    s.queue[0].status = 'conflict'; s.queue[0].errorCode = 'validation'; await s.api.save(s.form(form.dataset.offlineEntity, 'Corrected')); assert.equal(s.queue.length, 1);
    s.config.permissions.create = false; await assert.rejects(s.api.save(s.form()), /permission/);
});
test('normal authorized responses cache product categories and local search preserves original columns', async () => {
    const s = setup(); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online';
    const record = { ...s.record, name: 'چائے <tea>' }, raw = Buffer.from(JSON.stringify(record)).toString('base64'), settings = { url: '/taxonomies?type=product', dataType: 'json', data: 'draw=3&search[value]=tea' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [{ offline_meta: raw }] });
    assert.equal((await s.api.state()).get('1').name, record.name);
    await s.observer({}, { getResponseHeader: () => 'other-user' }, settings, { data: [{ offline_meta: { ...s.record, id: 2 } }] });
    s.context.navigator.onLine = false;
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.draw, 3); assert.equal(result.recordsFiltered, 1); assert.match(result.data[0].name, /&lt;tea&gt;/); assert.equal(result.data[0].location_name, 'Main'); assert.equal(s.requests(), 0);
});
test('other taxonomy types and other modules do not use the product Categories adapter', () => {
    const s = setup(); assert.equal(s.api.canRead({ url: '/taxonomies?type=contact', dataType: 'json' }), false);
    s.context.location.href = 'http://localhost/sub/taxonomies?type=contact'; assert.equal(s.api.canRead({ url: '/taxonomies?type=product', dataType: 'json' }), false);
});
