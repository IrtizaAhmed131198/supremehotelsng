const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
function setup(module = 'party', kind = 'customer') {
    const queue = [], stored = new Map(), adapters = new Map(), listeners = {}; let transport, observer, requests = 0;
    const config = { module, kind: module === 'customerGroup' ? 'group' : kind, table: module === 'party' ? 'contact_table' : 'customer_groups_table',
        create: 'Original Add form', edit: 'Original Edit form', groups: { 1: 'Retail' }, price_groups: { 1: 'Trade' }, actions: '<a href="/contacts/OFFLINE_ID/edit">Edit</a>', permissions: { create: true, update: true, delete: true } };
    const context = { URL, URLSearchParams, Uint8Array, TextDecoder, atob, structuredClone, crypto: webcrypto, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: false }, OfflineConfig: { baseUrl: 'http://localhost/sub/' }, location: { href: 'http://localhost/sub/' + (module === 'party' ? 'contacts?type=' + kind : 'customer-group') }, offlineApp: { networkState: 'offline', connected: false }, addEventListener() {},
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, addEventListener: (name, callback) => { listeners[name] = callback; },
            getElementById: id => id === 'offline_directory_markup' ? { textContent: JSON.stringify(config) } : null, createElement() { throw new Error('No new UI'); } },
        FormData: class { constructor(form) { this.form = form; } entries() { return this.form.entries[Symbol.iterator](); } get(name) { return this.form.entries.find(item => item[0] === name)?.[1]; } },
        DOMParser: class { parseFromString(html) { return { body: { innerHTML: html }, querySelector: () => null }; } },
        toastr: { info() {}, error() {} }, jQuery: arg => typeof arg === 'function' ? undefined : { ajaxSuccess(work) { observer = work; } },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }), pending: async () => structuredClone(queue),
            list: async collection => [...stored.values()].filter(item => item.collection === collection),
            get: async (collection, key) => stored.get(collection + ':' + key),
            put: async (collection, key, data) => stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }),
            update: async (item, remove = false) => { const index = queue.findIndex(row => row.id === item.id); if (remove) queue.splice(index, 1); else queue[index] = structuredClone(item); } },
        syncManager: { register: (type, sender) => adapters.set(type, sender), enqueue: async (type, payload) => { const item = { id: webcrypto.randomUUID(), scope: 'owner', type, payload: structuredClone(payload), attempts: 0, status: 'pending' }; queue.push(item); return item.id; } },
        fetch: async () => { requests++; throw new Error('Unexpected background request'); } };
    context.window = context; context.jQuery.ajaxTransport = (type, work) => { transport = work; };
    const sandbox = vm.createContext(context); for (const file of ['offline-dashboard-policy.js', 'offline-directory.js']) vm.runInContext(fs.readFileSync(path.join(__dirname, '../../public/js', file), 'utf8'), sandbox);
    const form = (id = null, name = 'Ali') => ({ id: module === 'party' ? (id ? 'contact_edit_form' : 'contact_add_form') : (id ? 'customer_group_edit_form' : 'customer_group_add_form'), dataset: id ? { offlineEntity: String(id) } : {},
        action: 'http://localhost/sub/' + (module === 'party' ? 'contacts/' : 'customer-group/') + (id || ''), querySelector: () => null,
        entries: [...(module === 'party' ? [['first_name', name], ['type', kind], ['contact_type_radio', 'individual'], ['mobile', '03001234567'], ['opening_balance', '1,234.56']] : [['name', name], ['amount', '5'], ['price_calculation_type', 'percentage']]), ...(id ? [['_method', 'PUT']] : [])] });
    const record = module === 'party' ? { id: 1, type: kind, first_name: 'Ali', name: 'Ali', opening_balance: 100, mobile: '03001234567', contact_status: 'active', assigned_to_users: [11], version: 'a'.repeat(64) } : { id: 1, name: 'Retail', amount: 5, price_calculation_type: 'percentage', version: 'a'.repeat(64) };
    return { context, api: context.offlineDirectory, queue, stored, adapters, config, form, record, listeners, requests: () => requests, transport: settings => transport(settings), observer: (...args) => observer(...args) };
}
for (const [module, kind] of [['party', 'customer'], ['party', 'supplier'], ['customerGroup', 'group']]) {
    test(module + ' ' + kind + ': original form Add/Edit/Delete mutate one unsent draft without requests', async () => {
        const s = setup(module, kind), form = s.form(); const id = await s.api.save(form); await s.api.save(s.form(form.dataset.offlineEntity, 'Edited'));
        assert.equal(s.queue.length, 1); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].type, module + '.create');
        assert.equal(s.queue[0].payload.form[module === 'party' ? 'first_name' : 'name'], 'Edited'); await s.api.remove(form.dataset.offlineEntity); assert.equal(s.queue.length, 0); assert.equal(s.requests(), 0);
    });
    test(module + ' ' + kind + ': server edit/delete keep version; rejected deletion restores original row', async () => {
        const s = setup(module, kind); await s.context.offlineStore.put(module + '-records', '1', { record: s.record }); await s.api.save(s.form(1, 'Edit'));
        assert.equal(s.queue[0].payload.targetId, 1); assert.equal(s.queue[0].payload.version, s.record.version); await s.api.remove('1'); assert.equal((await s.api.state()).records.size, 0);
        s.queue[0].status = 'conflict'; s.queue[0].error = 'Permission changed'; assert.equal((await s.api.state()).get('1').name, s.record.name); await assert.rejects(s.api.remove('1'), /Permission changed/);
    });
}
test('required contact values and group values are checked locally, no remote validation or background reads', async () => {
    const s = setup(); for (const index of [0, 1, 2, 3]) { const form = s.form(); form.entries[index][1] = ''; await assert.rejects(s.api.save(form)); }
    const invalid = s.form(); invalid.entries.push(['credit_limit', '-1']); await assert.rejects(s.api.save(invalid), /Credit limit/);
    const g = setup('customerGroup'); await assert.rejects(g.api.save(g.form(null, '')), /customer group name/); assert.equal(s.requests() + g.requests(), 0);
});
test('localized balances, nested shipping fields, export checkbox and assigned users survive serialization', async () => {
    const s = setup(), form = s.form(); form.entries.push(['assigned_to_users[]', '11'], ['shipping_custom_field_details[shipping_custom_field_1]', 'Gate'], ['credit_limit', '2,000.50']);
    await s.api.save(form); const data = s.queue[0].payload.form; assert.equal(data.opening_balance, 1234.56); assert.equal(data.credit_limit, 2000.5); assert.deepEqual(data.assigned_to_users, [11]); assert.equal(data.shipping_custom_field_details.shipping_custom_field_1, 'Gate'); assert.equal(data.is_export, 0);
});
test('unknown server outcomes cannot be changed, confirmed validation failures are correctable', async () => {
    const s = setup(), form = s.form(); const id = await s.api.save(form); s.queue[0].attempts = 1;
    await assert.rejects(s.api.save(s.form(form.dataset.offlineEntity)), /awaiting confirmation/); await assert.rejects(s.api.remove(form.dataset.offlineEntity), /awaiting confirmation/);
    s.queue[0].errorCode = 'validation'; s.queue[0].status = 'conflict'; await s.api.save(s.form(form.dataset.offlineEntity, 'Corrected')); assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].status, 'pending');
});
test('normal authorized contacts table reads are saved; offline list keeps original actions and supports search/status/group filters', async () => {
    const s = setup(), settings = { url: '/contacts', dataType: 'json', data: 'draw=5&type=customer&search[value]=Ali&contact_status=active&customer_group_id=1' };
    s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online'; const record = { ...s.record, customer_group_id: 1 };
    const row = { action: '<a>Original full menu</a>', offline_meta: Buffer.from(JSON.stringify(record)).toString('base64'), due: '<span data-orig-value="120">120</span>' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [row] });
    await s.observer({}, { getResponseHeader: () => 'foreign' }, settings, { data: [{ offline_meta: { ...record, id: 2 } }] }); s.context.navigator.onLine = false;
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.draw, 5); assert.equal(result.recordsFiltered, 1); assert.equal(result.data[0].action, row.action); assert.equal(result.data[0].customer_group, 'Retail'); assert.equal(result.data[0].due, row.due); assert.equal(s.requests(), 0);
});
test('customer-group numeric DataTables columns and UTF-8 metadata retain original shape', async () => {
    const s = setup('customerGroup'); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online'; const record = { ...s.record, name: 'Trade <test>' }, settings = { url: '/customer-group', dataType: 'json', data: 'draw=1' };
    await s.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [['Trade', '5', '--', '<button>Edit</button>', Buffer.from(JSON.stringify(record)).toString('base64')]] }); s.context.navigator.onLine = false;
    const result = await new Promise(resolve => s.transport(settings).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.data[0][0], 'Trade &lt;test&gt;'); assert.equal(result.data[0][1], '5');
});
test('contact/group dependencies resolve to confirmed server IDs and require matching operation confirmation', async () => {
    const s = setup(), form = s.form(); form.entries.push(['customer_group_id', 'local-group']); await s.api.save(form); const item = s.queue[0], owner = await s.context.offlineStore.identity(), send = s.adapters.get(item.type);
    assert.equal((await send(item, owner)).errorCode, 'dependency'); assert.equal(s.requests(), 0);
    await s.context.offlineStore.put('customerGroup-results', 'group-operation', { entityId: 'local-group', record: { id: 8 } });
    let confirmation = 'wrong', body; s.context.fetch = async (target, options) => { body = JSON.parse(options.body); return { ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: confirmation, record: s.record }) }; };
    assert.equal((await send(item, owner)).accepted, false); assert.equal(body.form.customer_group_id, 8); confirmation = item.id; assert.equal((await send(item, owner)).accepted, true); assert.equal((await s.api.state()).get(item.payload.entityId).id, 1);
    assert.equal(item.payload.form.customer_group_id, 'local-group');
});
test('default-contact deletion, other pages, leads and quick-add stay protected', async () => {
    const s = setup(); await s.context.offlineStore.put('party-records', '1', { record: { ...s.record, is_default: true } }); await assert.rejects(s.api.remove('1'), /default contact/);
    assert.equal(s.api.canRead({ url: '/contacts/create?quick_add=1' }), false); s.context.location.href = 'http://localhost/sub/contacts?type=lead'; assert.equal(s.api.canRead({ url: '/contacts', dataType: 'json' }), false);
    s.context.location.href = 'http://localhost/sub/products'; assert.equal(s.api.canRead({ url: '/customer-group', dataType: 'json' }), false);
});
test('saved customer and supplier rows remain separate, with both contacts visible in either list', async () => {
    const s = setup(); for (const record of [{ ...s.record }, { ...s.record, id: 2, type: 'supplier' }, { ...s.record, id: 3, type: 'both' }]) await s.context.offlineStore.put('party-records', String(record.id), { record });
    const result = await new Promise(resolve => s.transport({ url: '/contacts', dataType: 'json' }).send({}, (status, message, response) => resolve(response.json)));
    assert.equal(result.recordsTotal, 2); assert.deepEqual(Array.from(result.data, row => row.offline_meta.id), [1, 3]);
});

test('a both-type contact preserves distinct supplier/customer financial snapshots and original cell formatting', async () => {
    const s = setup(); s.context.navigator.onLine = true; s.context.offlineApp.networkState = 'online';
    const record = { ...s.record, type: 'both' }, headers = { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' };
    for (const [kind, due] of [['supplier', '900'], ['customer', '120']]) {
        const row = { name: '<b>Ali</b>', created_at: '24/11/2026', due: '<span data-orig-value="' + due + '">' + due + '</span>', opening_balance: '<span>Original currency</span>', offline_meta: Buffer.from(JSON.stringify(record)).toString('base64') };
        await s.observer({}, headers, { url: '/contacts', dataType: 'json', data: 'draw=1&type=' + kind }, { data: [row] });
    }
    s.context.navigator.onLine = false; const current = (await s.api.state()).get('1'); const row = s.api.tableRow(current, s.config);
    assert.match(row.due, /120/); assert.equal(row.name, '<b>Ali</b>'); assert.equal(row.created_at, '24/11/2026'); assert.equal(row.opening_balance, '<span>Original currency</span>');
    assert.match(s.api.tableRow(current, { ...s.config, kind: 'supplier' }).due, /900/);
});
