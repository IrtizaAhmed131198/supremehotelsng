const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
function setup(shared = { queue: [], stored: new Map(), clock: 1 }) {
    const adapters = new Map(), owner = { scope: 'owner', userId: '11', businessId: '1' };
    const context = { URL, URLSearchParams, crypto: webcrypto, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: false }, OfflineConfig: { baseUrl: 'http://localhost/sub/' },
        location: new URL('http://localhost/sub/taxonomies/create?type=hrm_designation'),
        offlineApp: { connected: false }, addEventListener() {},
        document: { readyState: 'loading', baseURI: 'http://localhost/sub/', addEventListener() {}, getElementById: () => null },
        FormData: class { constructor(form) { this.values = new Map(form.entries); this.entries = form.entries; } get(key) { return this.values.get(key); } getAll(key) { return this.entries.filter(([name]) => name === key).map(([, value]) => value); } },
        offlineStore: { identity: async () => owner,
            get: async (collection, key) => shared.stored.get(collection + ':' + key),
            list: async collection => [...shared.stored.values()].filter(item => item.collection === collection),
            pending: async () => structuredClone(shared.queue),
            put: async (collection, key, data) => shared.stored.set(collection + ':' + key, { collection, key, data: structuredClone(data), updatedAt: shared.clock++ }),
            update: async (item, remove) => { const i = shared.queue.findIndex(row => row.id === item.id); if (remove) shared.queue.splice(i, 1); else shared.queue[i] = structuredClone(item); },
        },
        syncManager: { register: (type, send) => adapters.set(type, send), enqueue: async (type, payload) => {
            const item = { id: webcrypto.randomUUID(), scope: owner.scope, type, payload: structuredClone(payload), attempts: 0, status: 'pending' };
            shared.queue.push(item); return item.id;
        } }, fetch: async () => { throw Error('Unexpected network request'); },
    };
    context.window = context;
    const sandbox = vm.createContext(context);
    for (const file of ['offline-dashboard-policy.js', 'offline-designations.js']) vm.runInContext(fs.readFileSync(path.join(__dirname, '../../public/js', file), 'utf8'), sandbox);
    const form = (name = 'Reception') => ({ dataset: {}, entries: [['name', name], ['short_code', 'REC'], ['description', 'Front desk'], ['business_location[]', '1']] });
    return { shared, context, owner, adapters, api: context.offlineDesignations, form };
}
async function seed(s) { await s.context.offlineStore.put('designation-data', 'snapshot', { records: [{ id: 1, name: 'Reception', version: 'a'.repeat(64), business_location: [1], icon: 'uploads/category_icons/existing.png' }], locations: { 1: 'Main' } }); }

test('offline Add survives reload, edits its unsent create, and deletes without a server request', async () => {
    const s = setup(); await seed(s); const form = s.form(); await s.api.save(form);
    const id = form.dataset.entityId; assert.match(id, /^local-/); assert.equal(s.shared.queue.length, 1);
    const reloaded = setup(s.shared); reloaded.context.location = new URL('http://localhost/sub/taxonomies/' + id + '/edit?type=hrm_designation');
    assert.equal((await reloaded.api.state()).get(id).name, 'Reception');
    await reloaded.api.save(reloaded.form('Housekeeping'));
    assert.equal(s.shared.queue.length, 1); assert.equal(s.shared.queue[0].type, 'designation.create');
    assert.equal((await reloaded.api.state()).get(id).name, 'Housekeeping');
    await reloaded.api.remove(id); assert.equal(s.shared.queue.length, 0); assert.equal((await reloaded.api.state()).get(id), undefined);
});

test('existing edit and delete preserve version across reload and reject changes to an attempted request', async () => {
    const s = setup(); await seed(s); s.context.location = new URL('http://localhost/sub/taxonomies/1/edit?type=hrm_designation');
    await s.api.save(s.form('Updated')); assert.equal((await s.api.state()).get(1).icon, 'uploads/category_icons/existing.png');
    const reload = setup(s.shared); await reload.api.remove('1');
    assert.equal(s.shared.queue.length, 1); assert.equal(s.shared.queue[0].type, 'designation.delete'); assert.equal(s.shared.queue[0].payload.version, 'a'.repeat(64));
    assert.equal((await reload.api.state()).get(1), undefined);
    s.shared.queue[0].attempts = 1; s.shared.queue[0].status = 'conflict'; s.shared.queue[0].error = 'Changed on server';
    assert.equal((await reload.api.state()).get(1).name, 'Reception'); await assert.rejects(reload.api.remove('1'), /Changed on server/);
});

test('confirmed aliases survive reload, apply edits and deletion receipts, and do not override newer snapshots', async () => {
    const s = setup(); await seed(s); const form = s.form(); await s.api.save(form); const item = s.shared.queue[0];
    const confirmed = { id: 9, name: 'Saved', version: 'b'.repeat(64), business_location: [] };
    s.context.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: item.id, record: confirmed }) });
    assert.equal((await s.adapters.get(item.type)(item, s.owner)).accepted, true);
    s.shared.queue.length = 0;
    const reload = setup(s.shared); assert.equal((await reload.api.state()).get(form.dataset.entityId).id, 9);
    await reload.api.remove('9'); assert.equal((await reload.api.state()).get(9), undefined);
    const deletion = s.shared.queue[0];
    reload.context.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: deletion.id, record: { id: 9, deleted: true } }) });
    await reload.adapters.get(deletion.type)(deletion, reload.owner); s.shared.queue.length = 0;
    assert.equal((await setup(s.shared).api.state()).get(9), undefined);
    await s.context.offlineStore.put('designation-data', 'snapshot', { records: [{ id: 1, name: 'Latest' }], locations: {} });
    assert.equal((await s.api.state()).get(1).name, 'Latest'); assert.equal((await s.api.state()).records.size, 1);
});

test('invalid fields and offline images retain the form without queueing incomplete data', async () => {
    const s = setup(); await seed(s); await assert.rejects(s.api.save(s.form('')), /designation name/);
    const form = s.form(); form.entries.push(['icon', { size: 123 }]); await assert.rejects(s.api.save(form), /Images need a connection/);
    const other = s.form(); other.entries.push(['business_location[]', '99']); await assert.rejects(s.api.save(other), /available business location/);
    assert.equal(s.shared.queue.length, 0);
});

test('server conflicts and mismatched confirmations never drop pending writes', async () => {
    const s = setup(); await seed(s); await s.api.save(s.form()); const item = s.shared.queue[0], send = s.adapters.get(item.type);
    s.context.fetch = async () => ({ ok: false, status: 409, headers: { get: () => 'application/json' }, json: async () => ({ message: 'Changed on server' }) });
    const result = await send(item, s.owner); assert.equal(result.conflict, true); assert.equal(result.errorCode, '409');
    s.context.fetch = async () => ({ ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({ accepted: true, operationId: 'wrong', record: { id: 9, version: 'b'.repeat(64) } }) });
    assert.equal((await send(item, s.owner)).accepted, false); assert.equal((await s.context.offlineStore.list('designation-results')).length, 0);
    await assert.rejects(send(item, { ...s.owner, scope: 'other' }), /account changed/);
});
