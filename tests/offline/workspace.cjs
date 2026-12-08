const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.join(__dirname, '../../public/js');
function setup(withJQuery = false) {
    const stored = new Map(), requests = [], events = {}; const owner = { scope: 'owner', userId: '11', businessId: '1' };
    const module = { path: 'brands', collection: 'brand-records', params: {}, meta: 3 };
    const bundle = { revision: 'rev', pages: { brands: '<html>Original UI</html>' }, modules: [module], errors: {} };
    const context = { URL, URLSearchParams, AbortController, setTimeout, clearTimeout, Uint8Array, TextDecoder, atob,
        OfflineConfig: { baseUrl: 'http://localhost/sub/' }, navigator: { onLine: true, serviceWorker: { ready: Promise.resolve({}) }, locks: { request: async (name, opts, work) => (work || opts)({}) } },
        document: { baseURI: 'http://localhost/sub/', readyState: 'loading', addEventListener() {} }, addEventListener: (event, work) => { events[event] = work; },
        DOMParser: class { parseFromString() { return { querySelectorAll: () => [] }; } }, caches: { open: async () => ({}) },
        offlineApp: { connected: true, workspaceRevision: 'rev', csrfToken: 'csrf', render: async () => {} },
        offlineStore: { identity: async () => owner, get: async (collection, key) => stored.get(collection + ':' + key),
            list: async collection => [...stored.values()].filter(row => row.collection === collection), pending: async () => [],
            put: async (collection, key, data, location, scope) => { assert.equal(scope, owner.scope); stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }); },
            remove: async (collection, key, scope) => { assert.equal(scope, owner.scope); stored.delete(collection + ':' + key); } },
        fetch: async (url, options) => { requests.push({ url, options }); const result = url.endsWith('/templates') ? bundle : { modules: { brands: { entries: [], ids: [], next: 0, complete: true } } };
            return { ok: true, headers: { get: () => 'application/json' }, json: async () => structuredClone(result) }; } };
    let transport;
    if (withJQuery) context.jQuery = { ajaxTransport: (priority, factory) => { transport = factory; } };
    context.window = context; vm.runInContext(fs.readFileSync(path.join(root, 'offline-workspace-render.js'), 'utf8'), vm.createContext(context));
    vm.runInContext(fs.readFileSync(path.join(root, 'offline-workspace.js'), 'utf8'), vm.createContext(context));
    return { context, stored, requests, bundle, module, owner, events, api: context.offlineWorkspace, transport: settings => transport(settings) };
}
test('stock adjustment pages prepare adjustment products before unrelated POS batches', async () => {
    const s=setup(),nativeTimeout=s.context.setTimeout;
    s.context.offlineDashboardPolicy={adjustmentRoute:()=>({kind:'create'})};s.context.setTimeout=(work,delay)=>delay<=7000?(queueMicrotask(work),0):nativeTimeout(work,delay);
    s.bundle.modules=[{path:'pos/products',collection:'pos-products',params:{}},{path:'stock-adjustments/products',collection:'adjustment-products',params:{}}];s.stored.set('workspace:templates',{data:s.bundle});
    s.context.fetch=async(url,options)=>{s.requests.push({url,options});return{ok:true,headers:{get:()=> 'application/json'},json:async()=>({modules:Object.fromEntries(Object.keys(JSON.parse(options.body).cursors).map(path=>[path,{entries:[],ids:[],next:0,complete:true}]))})};};
    await s.api.start();assert.deepEqual(Object.keys(JSON.parse(s.requests[0].options.body).cursors),['stock-adjustments/products']);
});

test('expense pages prepare expense records before unrelated POS batches',async()=>{
    const s=setup(),nativeTimeout=s.context.setTimeout;s.context.offlineDashboardPolicy={expenseRoute:()=>({kind:'create'})};s.context.setTimeout=(work,delay)=>delay<=7000?(queueMicrotask(work),0):nativeTimeout(work,delay);
    s.bundle.modules=[{path:'pos/products',collection:'pos-products',params:{}},{path:'expenses',collection:'expense-records',params:{}}];s.stored.set('workspace:templates',{data:s.bundle});
    s.context.fetch=async(url,options)=>{s.requests.push({url,options});return{ok:true,headers:{get:()=> 'application/json'},json:async()=>({modules:Object.fromEntries(Object.keys(JSON.parse(options.body).cursors).map(path=>[path,{entries:[],ids:[],next:0,complete:true}]))})};};await s.api.start();assert.deepEqual(Object.keys(JSON.parse(s.requests[0].options.body).cursors),['expenses']);
});

test('stock transfer pages prepare transfer products before unrelated POS batches', async () => {
    const s=setup(),nativeTimeout=s.context.setTimeout;
    s.context.offlineDashboardPolicy={transferRoute:()=>({kind:'create'})};s.context.setTimeout=(work,delay)=>delay<=7000?(queueMicrotask(work),0):nativeTimeout(work,delay);
    s.bundle.modules=[{path:'pos/products',collection:'pos-products',params:{}},{path:'stock-transfers/products',collection:'transfer-products',params:{}}];s.stored.set('workspace:templates',{data:s.bundle});
    s.context.fetch=async(url,options)=>{s.requests.push({url,options});return{ok:true,headers:{get:()=> 'application/json'},json:async()=>({modules:Object.fromEntries(Object.keys(JSON.parse(options.body).cursors).map(path=>[path,{entries:[],ids:[],next:0,complete:true}]))})};};
    await s.api.start();assert.deepEqual(Object.keys(JSON.parse(s.requests[0].options.body).cursors),['stock-transfers/products']);
});

test('purchase pages prepare their product catalogue before unrelated POS batches', async () => {
    const s = setup(), nativeTimeout = s.context.setTimeout;
    s.context.offlineDashboardPolicy = { purchaseRoute: () => ({ module: 'purchases', kind: 'create' }) };
    s.context.setTimeout = (work, delay) => delay <= 7000 ? (queueMicrotask(work), 0) : nativeTimeout(work, delay);
    s.bundle.modules = [
        { path: 'pos/products', collection: 'pos-products', params: {} },
        { path: 'purchase-data/products', collection: 'purchase-products', params: {} },
    ];
    s.stored.set('workspace:templates', { data: s.bundle });
    s.context.fetch = async (url, options) => {
        s.requests.push({ url, options });
        return { ok: true, headers: { get: () => 'application/json' }, json: async () => ({ modules: Object.fromEntries(Object.keys(JSON.parse(options.body).cursors).map(path => [path, { entries: [], ids: [], next: 0, complete: true }])) }) };
    };
    await s.api.start();
    assert.deepEqual(Object.keys(JSON.parse(s.requests[0].options.body).cursors), ['purchase-data/products']);
    assert.deepEqual(Object.keys(JSON.parse(s.requests[1].options.body).cursors), ['pos/products']);
});

test('one reusable template request plus one data batch; ordinary online navigation sends no further workspace requests', async () => {
    const s = setup(); await s.api.start(); assert.equal(s.requests.length, 2); assert.equal(s.requests[0].options.method, 'GET'); assert.equal(s.requests[1].options.method, 'POST');
    await s.api.start(); assert.equal(s.requests.length, 2); assert.match(s.context.offlineApp.workspaceStatus, /ready/);
    s.events.online(); await s.api.start(); assert.equal(s.requests.length, 3); assert.ok(s.requests[2].url.endsWith('/state'));
});
test('a new login reconciles missed data while reusing the downloaded templates', async () => {
    const s = setup(); s.context.offlineApp.workspaceLogin = 'login-one'; await s.api.start(); s.context.offlineApp.workspaceLogin = 'login-two'; await s.api.start();
    assert.equal(s.requests.filter(item => item.url.endsWith('/templates')).length, 1); assert.equal(s.requests.filter(item => item.url.endsWith('/state')).length, 2);
});
test('initial downloads yield after four batches and automatically resume saved cursors', async () => {
    const s = setup(), timers = []; const original = s.context.fetch, nativeTimeout = s.context.setTimeout;
    s.context.setTimeout = (work, delay) => delay === 1500 ? (timers.push(work), 0) : nativeTimeout(work, delay);
    s.context.fetch = async (url, options) => {
        if (url.endsWith('/templates')) return original(url, options);
        s.requests.push({ url, options }); const start = JSON.parse(options.body).cursors.brands;
        return { ok: true, headers: { get: () => 'application/json' }, json: async () => ({ modules: { brands: { entries: [], ids: [], next: start + 100, complete: start >= 500 } } }) };
    };
    await s.api.start(); assert.equal(s.requests.length, 5); assert.equal(s.stored.get('workspace:progress').data.cursors.brands, 400);
    assert.equal(timers.length, 1); await timers.shift()(); assert.equal(s.requests.length, 7); assert.equal(s.stored.get('workspace:progress').data.complete, true); assert.equal(timers.length, 0);
});
test('changed rows save into existing CRUD collections and stamps are sent for incremental comparisons', async () => {
    const s = setup(), entry = { id: '8', key: '8', version: 'a'.repeat(64), stamp: 'b'.repeat(64), record: { id: 8, name: 'Brand', version: 'a'.repeat(64) }, row: [] };
    await s.api.persist(s.module, entry, s.owner); await s.api.start(); const request = s.requests.find(item => item.url.endsWith('/state'));
    assert.equal(JSON.parse(request.options.body).known.brands['8'], entry.stamp); assert.equal(s.stored.has('brand-records:8'), false); // absent server ID is reconciled only after the complete scan
});
test('failed downloads do not retry in a loop, overwrite the outbox, or mark preparation complete', async () => {
    const s = setup(); s.context.fetch = async (url, options) => { s.requests.push({ url, options }); return { ok: false, status: 503, headers: { get: () => 'application/json' } }; };
    await s.api.start(); assert.equal(s.requests.length, 1);
    // Request pacing metadata is saved even when the download fails; no partial bundle is committed.
    assert.equal(s.stored.has('workspace:templates'), false); assert.equal(s.stored.has('workspace:progress'), false);
    assert.equal(s.context.offlineApp.workspacePreparing, false); assert.match(s.context.offlineApp.workspaceError, /503/);
    assert.match(s.context.offlineApp.workspaceStatus, /paused/);
    s.context.navigator.onLine = false; await s.api.start(); assert.equal(s.requests.length, 1);
});

test('workspace network downloads do not hold the sale-save synchronization lock', async () => {
    const s = setup(), originalFetch = s.context.fetch;
    let syncLocked = false, downloads = 0;
    s.context.navigator.locks.request = async (name, options, work) => {
        const callback = work || options;
        if (name === 'innfusion-offline-sync') syncLocked = true;
        try { return await callback({}); } finally { if (name === 'innfusion-offline-sync') syncLocked = false; }
    };
    s.stored.set('workspace:templates', { data: s.bundle });
    s.context.fetch = async (...args) => { downloads++; assert.equal(syncLocked, false); return originalFetch(...args); };
    await s.api.start(); assert.equal(downloads, 1); assert.equal(s.stored.get('workspace:progress').data.complete, true);
});
test('prepared contacts retain separate customer and supplier cells for both-type contacts', async () => {
    const s = setup(), entry = { id: '1', key: '1', version: 'a'.repeat(64), stamp: 'b'.repeat(64), record: { id: 1, type: 'both' } };
    for (const type of ['supplier', 'customer']) await s.api.persist({ collection: 'party-records', path: 'contacts?type=' + type, params: { type } }, { ...entry, row: { name: type } }, s.owner);
    const record = s.stored.get('party-records:1').data.record; assert.equal(record._rows.supplier.name, 'supplier'); assert.equal(record._rows.customer.name, 'customer');
});
const renderer = () => { const ctx = { URL }; vm.runInContext(fs.readFileSync(path.join(root, 'offline-workspace-render.js'), 'utf8'), vm.createContext(ctx)); return ctx.offlineWorkspaceRender; };
test('one original edit template renders different records safely without record-specific requests', () => {
    const api = renderer(), template = '<form action="/users/0"><input id="offline_user_version" value="old"><input name="first_name" value=""><textarea name="current_address"></textarea><select name="role"><option value="1">Admin</option><option value="2">Staff</option></select><input type="checkbox" name="allow_login" value="1" checked="checked"><input type="password" name="password" value="never"></form><script>user_id: 0</script>';
    const html = api.edit(template, 'users', { id: 31, version: 'a'.repeat(64), form: { first_name: '"><script>alert(1)</script>', current_address: '</textarea>bad', role: 2, allow_login: 0 } }, { base: 'http://localhost/sub/' });
    assert.match(html, /action="http:\/\/localhost\/sub\/users\/31"/); assert.match(html, /&lt;script&gt;/); assert.match(html, /&lt;\/textarea&gt;/); assert.doesNotMatch(html, /value="never"|checked=/);
    assert.match(html, /value="2" selected="selected"/); assert.match(html, /user_id: 31/); assert.match(html, new RegExp('value="' + 'a'.repeat(64) + '"'));
});
test('product templates use actual version, variation and location while keeping baseline form values', () => {
    const api = renderer(), template = '<form action="/products/0"><input id="product_id" value="0"><input id="offline_product_version" value=""><input name="single_dpp" value="0"><input name="single_variation_id" value="0"><select name="product_locations[]" multiple><option value="1">Main</option><option value="2">Other</option></select></form>';
    const html = api.edit(template, 'products', { id: 9, version: 'b'.repeat(64), form: { type: 'single', product_locations: [2], variations: [{ id: 77, default_purchase_price: 12.5 }] } }, { base: 'http://localhost/sub/', decimal: ',' });
    assert.match(html, /value="12,5"/); assert.match(html, /name="single_variation_id" value="77"/); assert.match(html, /value="2" selected="selected"/);
    assert.throws(() => api.edit(template, 'products', { id: 9, version: 'b'.repeat(64), form: { type: 'variable' } }), /online variation/);
});
test('reusable user edit preserves assigned contacts, dates and visibility without storing passwords or PINs', () => {
    const api = renderer(), template = '<form action="/users/0"><select name="selected_contact_ids[]" multiple></select><input name="dob" value=""><div class="selected_contacts_div hide"></div><input type="password" name="service_staff_pin" value=""></form>';
    const html = api.edit(template, 'users', { id: 20, version: 'a'.repeat(64), form: { contact_options: { 7: 'Contact <7>' }, selected_contact_ids: [7], selected_contacts: 1, dob: '1990-03-21' } }, { base: 'http://localhost/sub/', dateFormat: 'd/m/Y' });
    assert.match(html, /value="7" selected="selected"/); assert.match(html, /Contact &lt;7&gt;/); assert.match(html, /value="21\/03\/1990"/); assert.doesNotMatch(html, /selected_contacts_div hide/);
});
test('category and related-unit dropdowns use downloaded references with no network requests', async () => {
    const s = setup(true); s.context.document.getElementById = id => id === 'product_add_form' ? {} : null; s.context.navigator.onLine = false;
    await s.context.offlineStore.put('workspace-options', 'products', { sub_category_id: { 2: 'Child <2>', 3: 'Other' }, _categoryParents: { 2: 1, 3: 9 }, 'sub_unit_ids[]': { 1: 'Piece', 4: 'Box' }, _unitParents: { 1: null, 4: 1 } }, 'business', s.owner.scope);
    const response = await new Promise(resolve => s.transport({ url: '/products/get_sub_categories?cat_id=1', type: 'GET' }).send({}, (status, message, data) => resolve(data.json)));
    assert.match(response.html, /Child &lt;2&gt;/); assert.doesNotMatch(response.html, /Other/); assert.equal(s.requests.length, 0);
    assert.equal(s.api.canRead({ url: '/products/get_sub_units', type: 'GET' }), true); assert.equal(s.api.canRead({ url: '/products/get_sub_units', type: 'POST' }), false);
});
