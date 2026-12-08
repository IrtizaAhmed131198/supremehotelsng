const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.join(__dirname, '../../public/');

function setup() {
    const events = {};
    const records = new Map();
    const cacheMaps = new Map();
    const state = { userId: '11', businessId: '1', scope: 'owner-1', locked: false, offline: false, status: 200, serverUser: '11' };
    const context = {
        URL, Response, AbortController, setTimeout, clearTimeout,
        location: new URL('http://localhost/sub/serviceworker.js'),
        addEventListener: (name, handler) => { events[name] = handler; },
        clients: { claim: async () => {} }, skipWaiting: async () => {},
        offlineStore: {
            async identity() { if (state.locked) throw new Error('Locked'); return { scope: state.scope, userId: state.userId, businessId: state.businessId }; },
            async put(collection, key, data, location, owner) {
                if (state.locked || state.scope !== owner) throw new Error('Changed account');
                records.set(JSON.stringify([owner, collection, key]), { data });
            },
            async get(collection, key) { if (state.locked) throw new Error('Locked');
                if (['product-deletions', 'user-deletions'].includes(collection) && state.deleted) return { data: { id: Number(key) } };
                return records.get(JSON.stringify([state.scope, collection, key])); },
            async list(collection) { if (state.locked) throw new Error('Locked'); return [...records.entries()].filter(([key]) => { const parts = JSON.parse(key); return parts[0] === state.scope && parts[1] === collection; }).map(([key, row]) => ({ ...row, key: JSON.parse(key)[2] })); },
            async pending() { if (state.locked) throw new Error('Locked'); return state.queue || []; },
            async lock() { state.locked = true; }
        },
        caches: {
            async open(name) {
                if (!cacheMaps.has(name)) cacheMaps.set(name, new Map());
                const cache = cacheMaps.get(name);
                return { match: async key => cache.get(typeof key === 'string' ? key : key.url)?.clone(),
                    put: async (key, response) => cache.set(typeof key === 'string' ? key : key.url, response.clone()), addAll: async () => {} };
            },
            keys: async () => [...cacheMaps.keys()], delete: async name => cacheMaps.delete(name)
        },
        fetch: async request => {
            if (state.offline) throw new Error('Disconnected');
            return new Response('<html><body>Original form and table<input name="_token" value="secret-token"><script src="js/vendor.js"></script></body></html>',
                { status: state.status, headers: { 'Content-Type': 'text/html', 'X-Offline-User': state.serverUser, 'X-Offline-Business': '1' } });
        }
    };
    context.self = context;
    const sandbox = vm.createContext(context);
    context.importScripts = url => { for (const file of ['offline-dashboard-policy.js', 'offline-workspace-render.js', 'offline-inventory-data.js', 'offline-pos-data.js', 'offline-stock-adjustments-data.js', 'offline-stock-transfers-data.js', 'offline-expenses-data.js', 'offline-sales-orders-data.js', 'offline-quotations-data.js']) if (url.endsWith(file)) vm.runInContext(fs.readFileSync(path.join(root, 'js', file), 'utf8'), sandbox); };
    vm.runInContext(fs.readFileSync(path.join(root, 'serviceworker.js'), 'utf8'), sandbox);
    async function navigate(route) {
        let response; const work = [];
        events.fetch({ request: { method: 'GET', mode: 'navigate', url: 'http://localhost/sub/' + route },
            respondWith: value => { response = value; }, waitUntil: value => { work.push(value); } });
        const result = response === undefined ? await context.fetch({ url: 'http://localhost/sub/' + route }) : await response;
        await Promise.all(work); return result;
    }
    return { state, navigate, records };
}

test('expenses open unvisited list/create/View/edit with pending changes and enforce scope and permission',async()=>{
    const s=setup(),bundle={expenses:{permissions:{view:true,create:true,update:true},allowedLocations:[1],categories:[],edit:'<html><form action="/expenses/987654321"><input name="final_total" value="0"></form></html>'},pages:{expenses:'<html>Expense list</html>','expenses/create':'<html>Expense create</html>'}};
    s.records.set(JSON.stringify(['owner-1','workspace','templates']),{data:bundle});s.records.set(JSON.stringify(['owner-1','expense-records','8']),{data:{record:{id:8,location_id:1,form:{final_total:'100'}}}});s.state.offline=true;
    assert.match(await(await s.navigate('expenses')).text(),/Expense list/);assert.match(await(await s.navigate('expenses/create')).text(),/Expense create/);assert.match(await(await s.navigate('expenses/8')).text(),/Expense list/);assert.match(await(await s.navigate('expenses/8/edit')).text(),/value="100"/);
    s.state.queue=[{type:'expense.update',payload:{targetId:8,form:{final_total:'125'},display:{location_id:1}}}];assert.match(await(await s.navigate('expenses/8/edit')).text(),/value="125"/);
    bundle.expenses.permissions.update=false;assert.equal((await s.navigate('expenses/8/edit')).status,403);bundle.expenses.allowedLocations=[2];assert.equal((await s.navigate('expenses/8')).status,403);bundle.expenses.allowedLocations=[1];
    s.state.queue=[{type:'expense.delete',payload:{targetId:8},status:'pending'}];assert.equal((await s.navigate('expenses/8')).status,404);s.state.scope='another';assert.equal((await s.navigate('expenses/create')).status,503);
});
test('expense payment URLs reopen scoped native pages offline and reject deleted or unauthorized records',async()=>{
    const s=setup(),bundle={expenses:{permissions:{view:true,payment:true},allowedLocations:[1]},pages:{expenses:'<html>Native expense payment host</html>'}};s.records.set(JSON.stringify(['owner-1','workspace','templates']),{data:bundle});s.records.set(JSON.stringify(['owner-1','expense-records','8']),{data:{record:{id:8,location_id:1}}});s.state.offline=true;
    assert.match(await(await s.navigate('payments/8')).text(),/Native expense payment host/);assert.match(await(await s.navigate('payments/add_payment/8')).text(),/Native expense payment host/);bundle.expenses.permissions.payment=false;assert.equal((await s.navigate('payments/add_payment/8')).status,403);bundle.expenses.allowedLocations=[2];assert.equal((await s.navigate('payments/8')).status,403);bundle.expenses.allowedLocations=[1];s.state.queue=[{type:'expense.delete',payload:{targetId:8},status:'pending'}];assert.equal((await s.navigate('payments/8')).status,404);s.state.scope='another';assert.equal((await s.navigate('payments/8')).status,503);
});

test('stock adjustments open unvisited list/create/view pages and enforce deletion and account/location access', async () => {
    const s=setup(),bundle={stockAdjustments:{permissions:{view:true,create:true},allowedLocations:[1]},pages:{'stock-adjustments':'<html>Native adjustment list</html>','stock-adjustments/create':'<html>Native adjustment create</html>'}};
    s.records.set(JSON.stringify(['owner-1','workspace','templates']),{data:bundle});s.records.set(JSON.stringify(['owner-1','adjustment-records','8']),{data:{record:{id:8,location_id:1}}});s.state.offline=true;
    assert.match(await(await s.navigate('stock-adjustments')).text(),/Native adjustment list/);assert.match(await(await s.navigate('stock-adjustments/create')).text(),/Native adjustment create/);assert.match(await(await s.navigate('stock-adjustments/8')).text(),/Native adjustment list/);
    bundle.stockAdjustments.allowedLocations=[2];assert.equal((await s.navigate('stock-adjustments/8')).status,403);bundle.stockAdjustments.allowedLocations=[1];
    s.state.queue=[{type:'adjustment.delete',payload:{targetId:8},status:'pending'}];assert.equal((await s.navigate('stock-adjustments/8')).status,404);s.state.scope='another';assert.equal((await s.navigate('stock-adjustments/create')).status,503);
});

test('stock transfers open unvisited list/create/view pages and enforce deletion and account/location access', async () => {
    const s=setup(), bundle={stockTransfers:{permissions:{view:true,create:true},allowedLocations:[1,2]},pages:{'stock-transfers':'<html>Native transfers list</html>','stock-transfers/create':'<html>Native transfer create</html>'}};
    s.records.set(JSON.stringify(['owner-1','workspace','templates']),{data:bundle});
    s.records.set(JSON.stringify(['owner-1','transfer-records','8']),{data:{record:{id:8,location_id:1,transfer_location_id:2}}});s.state.offline=true;
    assert.match(await(await s.navigate('stock-transfers')).text(),/Native transfers list/);assert.match(await(await s.navigate('stock-transfers/create')).text(),/Native transfer create/);
    assert.match(await(await s.navigate('stock-transfers/8')).text(),/Native transfers list/);
    bundle.stockTransfers.allowedLocations=[1];assert.equal((await s.navigate('stock-transfers/8')).status,403);bundle.stockTransfers.allowedLocations=[1,2];
    s.state.queue=[{type:'transfer.delete',payload:{targetId:8},status:'pending'}];assert.equal((await s.navigate('stock-transfers/8')).status,404);
    s.state.scope='another';assert.equal((await s.navigate('stock-transfers/create')).status,503);
});

test('purchase entries, orders and requisitions open unvisited native list and create pages offline', async () => {
    const s = setup(), bundle = { purchases: {}, pages: {} };
    for (const module of ['purchases', 'purchase-order', 'purchase-requisition']) {
        bundle.purchases[module] = true;
        bundle.pages[module] = '<html>Native list ' + module + '</html>';
        bundle.pages[module + '/create'] = '<html>Native form ' + module + '</html>';
    }
    s.records.set(JSON.stringify(['owner-1', 'workspace', 'templates']), { data: bundle }); s.state.offline = true;
    for (const module of Object.keys(bundle.purchases)) {
        assert.match(await (await s.navigate(module)).text(), new RegExp('Native list ' + module));
        assert.match(await (await s.navigate(module + '/create')).text(), new RegExp('Native form ' + module));
    }
    s.state.scope = 'another-account'; assert.equal((await s.navigate('purchases/create')).status, 503);
});

test('queued purchase forms reopen exact saved data even while the network is available', async () => {
    const s = setup(), bundle = { purchases: { purchases: true }, pages: { 'purchases/create': '<html>Empty form</html>' } };
    s.records.set(JSON.stringify(['owner-1', 'workspace', 'templates']), { data: bundle });
    s.state.queue = [{ id: 'saved-operation', type: 'purchase.create', payload: { module: 'purchases', html: '<html>Saved supplier and quantity</html>' } }];
    assert.match(await (await s.navigate('purchases/create?offline_purchase=saved-operation')).text(), /Saved supplier and quantity/);
    bundle.purchases.purchases = false;
    assert.equal((await s.navigate('purchases/create?offline_purchase=saved-operation')).status, 503);
});

test('POS opens prepared original pages and queued local edits without visiting each sale online', async () => {
    const s = setup(), html = '<html><body><form action="/pos" id="add_pos_sell_form"><input name="status" value="draft"><input name="payment[0][card_number]" value="private-pan">Original POS layout</form></body></html>';
    const bundle = { pages: { pos: '<html>Original sale list</html>', 'pos/create': html }, pos: { permissions: { view: true, create: true, update: true }, allowedLocations: [1] } };
    s.records.set(JSON.stringify(['owner-1', 'workspace', 'templates']), { data: bundle }); s.state.offline = true;
    assert.match(await (await s.navigate('pos')).text(), /Original sale list/);
    const id = 'local-12345678-1234-1234-1234-123456789abc'; s.state.queue = [{ id: 'queued', type: 'pos.create', payload: { entityId: id, form: { status: 'final', location_id: 1 }, display: {}, editHtml: html } }];
    let response = await s.navigate('pos/' + id + '/edit'); assert.equal(response.status, 200); const edit = await response.text();
    assert.match(edit, /id="edit_pos_sell_form"/); assert.match(edit, /Original POS layout/); assert.match(edit, /value="final"/); assert.doesNotMatch(edit, /private-pan/);
    bundle.pos.permissions.update = false; assert.equal((await s.navigate('pos/' + id + '/edit')).status, 403); bundle.pos.permissions.update = true;
    bundle.pos.allowedLocations = [2]; assert.equal((await s.navigate('pos/' + id + '/edit')).status, 403);
    s.state.scope = 'another-user'; assert.equal((await s.navigate('pos/' + id + '/edit')).status, 503);
});

test('quotation opens its exact prepared page and scoped online snapshot after offline refresh', async () => {
    const s = setup(), key = JSON.stringify(['owner-1', 'workspace', 'templates']);
    s.records.set(key, { data: { drafts: { allowed: true }, pages: { 'sells/create?status=draft': '<html>Draft only</html>', 'sells/create?status=quotation': '<html><form id="add_sell_form"><input name="status" value="quotation">Native quotation</form></html>' } } });
    s.state.offline = true;
    assert.match(await (await s.navigate('sells/create?status=quotation')).text(), /Native quotation/);
    assert.doesNotMatch(await (await s.navigate('sells/create?status=quotation')).text(), /Draft only/);
    s.records.delete(key); s.state.offline = false;
    await s.navigate('sells/create?status=quotation'); s.state.offline = true;
    const snapshot = await (await s.navigate('sells/create?status=quotation')).text();
    assert.match(snapshot, /Original form and table/); assert.doesNotMatch(snapshot, /secret-token/);
    s.state.scope = 'other-owner'; assert.equal((await s.navigate('sells/create?status=quotation')).status, 503);
    s.state.scope = 'owner-1'; s.state.locked = true; assert.equal((await s.navigate('sells/create?status=quotation')).status, 503);
});

test('quotation list and edit preserve native pages, pending edits and quotation permissions', async () => {
    const s=setup(), key=JSON.stringify(['owner-1','workspace','templates']);
    s.records.set(key,{data:{pages:{'sells/quotations':'<html>Native quotations list</html>'},quotations:{permissions:{view:true,update:true},allowedLocations:[20]}}});
    const html='<html><body><form id="edit_sell_form" action="/pos/18"><input name="status" value="quotation"><input name="sale_note" value=""></form><script type="application/json" id="offline_quotation_record">{"id":18}</script></body></html>';
    s.records.set(JSON.stringify(['owner-1','quotation-records','18']),{data:{record:{id:18,location_id:20,sub_status:'quotation',status:'draft',edit_html:html}}});
    s.state.offline=true;assert.match(await(await s.navigate('sells/quotations')).text(),/Native quotations list/);
    assert.match(await(await s.navigate('sells/18/edit')).text(),/offline_quotation_record/);
    s.state.queue=[{id:'q-update',type:'quotation.update',payload:{targetId:18,version:'a'.repeat(64),form:{status:'quotation',sale_note:'Pending note'},editHtml:html}}];
    let response=await s.navigate('sells/18/edit');assert.match(await response.text(),/Pending note/);
    s.records.get(key).data.quotations.permissions.update=false;assert.equal((await s.navigate('sells/18/edit')).status,403);
    s.state.scope='other';assert.equal((await s.navigate('sells/quotations')).status,503);
});

test('POS quotation edit retains its native form and cannot reopen after an offline delete', async () => {
    const s=setup(); s.state.offline=true;
    s.records.set(JSON.stringify(['owner-1','workspace','templates']),{data:{quotations:{permissions:{view:true,update:true},allowedLocations:[20]},pages:{}}});
    const html='<html><body><form id="edit_pos_sell_form" action="/pos/19"><input name="status" value="quotation"><input name="sale_note" value=""></form><script type="application/json" id="offline_pos_record">{"id":19}</script></body></html>';
    s.records.set(JSON.stringify(['owner-1','quotation-records','19']),{data:{record:{id:19,location_id:20,status:'draft',sub_status:'quotation',edit_html:html}}});
    let response=await s.navigate('pos/19/edit'), result=await response.text();
    assert.match(result,/edit_pos_sell_form/);assert.match(result,/offline_quotation_record/);assert.doesNotMatch(result,/id="offline_pos_record"/);
    s.state.queue=[{id:'pending-edit',type:'quotation.update',payload:{targetId:19,version:'a'.repeat(64),editHtml:html,form:{status:'quotation',sale_note:'Pending native POS edit'}}}];
    s.state.offline=false; response=await s.navigate('pos/19/edit'); assert.match(await response.text(),/Pending native POS edit/);
    s.state.queue=[{id:'pending-delete',type:'quotation.delete',payload:{targetId:19,version:'a'.repeat(64)}}]; s.state.offline=true;
    assert.equal((await s.navigate('pos/19/edit')).status,410);
});

test('Discounts opens its prepared native list and owned snapshot with account isolation', async () => {
    const s=setup(),key=JSON.stringify(['owner-1','workspace','templates']);
    s.records.set(key,{data:{pages:{discount:'<html>Original Discounts table and modal</html>'},discounts:{allowed:true}}});
    s.state.offline=true;assert.match(await(await s.navigate('discount')).text(),/Original Discounts table and modal/);
    s.records.delete(key);s.state.offline=false;await s.navigate('discount');s.state.offline=true;
    const html=await(await s.navigate('discount')).text();assert.match(html,/Original form and table/);assert.doesNotMatch(html,/secret-token/);
    s.state.scope='other-owner';assert.equal((await s.navigate('discount')).status,503);
    s.state.scope='owner-1';s.state.locked=true;assert.equal((await s.navigate('discount')).status,503);
});

test('previously opened product pages reopen with their original form/table and scripts', async () => {
    const state = setup();
    await state.navigate('products'); await state.navigate('products/create'); await state.navigate('products/42/edit');
    state.state.offline = true;
    for (const route of ['products', 'products/create', 'products/42/edit']) {
        const response = await state.navigate(route); const html = await response.text();
        assert.equal(response.headers.get('X-Offline-Products'), 'snapshot');
        assert.match(html, /Original form and table/); assert.match(html, /js\/vendor.js/);
        assert.doesNotMatch(html, /secret-token|offline-products-panel/);
    }
});

test('contact and customer-group lists reload original pages offline and keep customer/supplier snapshots separate', async () => {
    const s = setup(); for (const route of ['contacts?type=customer', 'contacts?type=supplier', 'customer-group']) await s.navigate(route);
    s.state.offline = true;
    for (const route of ['contacts?type=customer', 'contacts?type=supplier', 'customer-group']) {
        const response = await s.navigate(route); assert.equal(response.headers.get('X-Offline-Directory'), 'snapshot');
        const html = await response.text(); assert.match(html, /Original form and table/); assert.doesNotMatch(html, /secret-token/);
    }
    s.state.scope = 'different-user'; assert.equal((await s.navigate('contacts?type=customer')).status, 503);
});

test('a reusable bundle opens unvisited modules and renders any downloaded user edit without per-record pages', async () => {
    const s = setup();
    const bundle = { pages: { 'customer-group': '<html>Original group page</html>', 'users/__record__/edit': '<html><form action="/users/0"><input name="first_name" value=""><input id="offline_user_version" value=""></form></html>' }, settings: {} };
    s.records.set(JSON.stringify(['owner-1', 'workspace', 'templates']), { data: bundle });
    s.records.set(JSON.stringify(['owner-1', 'workspace-users', '31']), { data: { id: 31, version: 'a'.repeat(64), form: { first_name: 'Unvisited user' } } });
    s.state.offline = true;
    const response = await s.navigate('customer-group'); assert.equal(response.headers.get('X-Offline-Workspace'), 'template'); assert.match(await response.text(), /Original group page/);
    const html = await (await s.navigate('users/31/edit')).text(); assert.match(html, /Unvisited user/); assert.match(html, /users\/31/);
    assert.equal((await s.navigate('users/99/edit')).status, 503);
    s.state.scope = 'different-account'; assert.equal((await s.navigate('customer-group')).status, 503);
});

test('Inventory Requests uses reusable detail/review templates for downloaded and unsynchronized local requests', async () => {
    const s = setup(), html = '<html><h1>__IR_NUMBER__</h1><p>__IR_SOURCE__</p><tbody><!-- offline-inventory-lines:start --><!-- offline-inventory-lines:end --></tbody></html>';
    s.records.set(JSON.stringify(['owner-1', 'workspace', 'templates']), { data: { pages: { 'inventory-requests': '<html>Original list</html>', 'inventory-requests/__record__': html, 'inventory-requests/__record__/edit': html } } });
    const record = { id: 7, request_number: 'REQ-7', source_name: 'Source', destination_name: 'Destination', status: 'Pending Approval', version: 'a'.repeat(64), lines: [{ id: 8, variation_id: 1, name: 'Tea <pack>', quantity_requested: 4, available_qty: 10 }] };
    s.records.set(JSON.stringify(['owner-1', 'inventory-records', '7']), { data: { record } }); s.state.offline = true;
    assert.match(await (await s.navigate('inventory-requests/7')).text(), /Tea &lt;pack&gt;/);
    assert.match(await (await s.navigate('inventory-requests/7/edit')).text(), /approved_lines\[8\]/);
    const bundle = s.records.get(JSON.stringify(['owner-1', 'workspace', 'templates'])).data;
    bundle.permissions = { 'inventory_request.approve': false }; assert.equal((await s.navigate('inventory-requests/7/edit')).status, 403); bundle.permissions = {};
    const entityId = 'local-12345678-1234-1234-1234-123456789abc';
    s.state.queue = [{ id: 'operation', type: 'inventory.create', status: 'pending', payload: { entityId, form: { products: [{ product_id: 1, variation_id: 1, quantity: 4 }] }, display: { source_name: 'Source', lines: [{ name: 'Local tea', available_qty: 10 }] } } }];
    assert.match(await (await s.navigate('inventory-requests/' + entityId)).text(), /Local tea/);
    s.state.scope = 'different'; assert.equal((await s.navigate('inventory-requests/7')).status, 503);
});
test('unopened pages are not replaced with a custom offline screen/template', async () => {
    const state = setup(); await state.navigate('products'); state.state.offline = true;
    assert.equal((await state.navigate('products/create')).status, 503);
    assert.equal((await state.navigate('products/42/edit')).status, 503);
});

test('confirmed deletions prevent reopening old cached product edit pages', async () => {
    const state = setup(); await state.navigate('products/42/edit');
    state.state.deleted = true; state.state.offline = true;
    assert.equal((await state.navigate('products/42/edit')).status, 503);
});

test('previously opened Users list, Add, Edit and View pages reopen with their original markup', async () => {
    const state = setup();
    for (const route of ['users', 'users/create', 'users/20/edit', 'users/20']) await state.navigate(route);
    state.state.offline = true;
    for (const route of ['users', 'users/create', 'users/20/edit', 'users/20']) {
        const response = await state.navigate(route);
        assert.equal(response.headers.get('X-Offline-Users'), 'snapshot');
        const html = await response.text(); assert.match(html, /Original form and table/); assert.doesNotMatch(html, /secret-token/);
    }
    state.state.deleted = true;
    assert.equal((await state.navigate('users/20/edit')).status, 503);
    state.state.deleted = false; state.state.scope = 'other';
    assert.equal((await state.navigate('users')).status, 503);
});
test('logout, expiry and another account cannot retrieve a saved product page', async () => {
    const state = setup(); await state.navigate('products'); state.state.offline = true;
    state.state.scope = 'owner-2'; state.state.userId = '22';
    assert.equal((await state.navigate('products')).status, 503);
    state.state.scope = 'owner-1'; state.state.locked = true;
    assert.equal((await state.navigate('products')).status, 503);
});
test('a response for a different authenticated account is never bound to this device scope', async () => {
    const state = setup(); state.state.serverUser = '22'; await state.navigate('products'); state.state.offline = true;
    assert.equal((await state.navigate('products')).status, 503);
});
test('online authorization denial locks the offline product cache', async () => {
    const state = setup(); await state.navigate('products'); state.state.status = 403;
    assert.equal((await state.navigate('products')).status, 403); assert.equal(state.state.locked, true);
});

test('login uses the normal network response and never shows the dashboard offline fallback', async () => {
    const state = setup();
    assert.equal((await state.navigate('login')).status, 200);
    state.state.status = 500;
    const failed = await state.navigate('login');
    assert.equal(failed.status, 500); assert.doesNotMatch(await failed.text(), /You are offline/);
    state.state.offline = true;
    await assert.rejects(state.navigate('login'), /Disconnected/);
});

test('uncached supported pages preserve server errors instead of reporting a network outage', async () => {
    const state = setup(); state.state.status = 500;
    const response = await state.navigate('products');
    assert.equal(response.status, 500); assert.doesNotMatch(await response.text(), /You are offline/);
});

test('Variation Templates reopens its original page offline and blocks expired or other-account access', async () => {
    const state = setup(); await state.navigate('variation-templates'); state.state.offline = true;
    const response = await state.navigate('variation-templates');
    assert.equal(response.headers.get('X-Offline-Variations'), 'snapshot');
    assert.match(await response.text(), /Original form and table/);
    state.state.scope = 'other'; assert.equal((await state.navigate('variation-templates')).status, 503);
    state.state.scope = 'owner-1'; state.state.locked = true;
    assert.equal((await state.navigate('variation-templates')).status, 503);
});

test('Selling Price Group reopens its original page offline within the authorized account scope', async () => {
    const state = setup(); await state.navigate('selling-price-group'); state.state.offline = true;
    const response = await state.navigate('selling-price-group');
    assert.equal(response.headers.get('X-Offline-Price-Groups'), 'snapshot'); assert.match(await response.text(), /Original form and table/);
    state.state.scope = 'other'; assert.equal((await state.navigate('selling-price-group')).status, 503);
    state.state.scope = 'owner-1'; state.state.locked = true;
    assert.equal((await state.navigate('selling-price-group')).status, 503);
});

test('Units reopens its original page offline within the authorized account scope', async () => {
    const state = setup(); await state.navigate('units'); state.state.offline = true;
    const response = await state.navigate('units'); assert.equal(response.headers.get('X-Offline-Units'), 'snapshot');
    assert.match(await response.text(), /Original form and table/);
    state.state.scope = 'other'; assert.equal((await state.navigate('units')).status, 503);
    state.state.scope = 'owner-1'; state.state.locked = true; assert.equal((await state.navigate('units')).status, 503);
});

test('product Categories preserves its query scope and cached page authorization', async () => {
    const state = setup(); await state.navigate('taxonomies?type=product'); state.state.offline = true;
    const response = await state.navigate('taxonomies?type=product'); assert.equal(response.headers.get('X-Offline-Categories'), 'snapshot');
    assert.match(await response.text(), /Original form and table/);
    await assert.rejects(state.navigate('taxonomies?type=contact'), /Disconnected/);
    state.state.scope = 'other'; assert.equal((await state.navigate('taxonomies?type=product')).status, 503);
    state.state.scope = 'owner-1'; state.state.locked = true; assert.equal((await state.navigate('taxonomies?type=product')).status, 503);
});

test('departments reopen list and unvisited route forms offline from one scoped shell', async () => {
    const s = setup(); await s.navigate('taxonomies?type=hrm_department'); s.state.offline = true;
    for (const page of ['taxonomies', 'taxonomies/create', 'taxonomies/1/edit', 'taxonomies/local-a123/edit']) {
        const response = await s.navigate(page + '?type=hrm_department');
        assert.equal(response.status, 200); const html = await response.text();
        assert.match(html, /Original form and table/); assert.doesNotMatch(html, /secret-token/);
    }
    s.state.scope = 'other'; assert.equal((await s.navigate('taxonomies?type=hrm_department')).status, 503);
    s.state.scope = 'owner-1'; s.state.locked = true; assert.equal((await s.navigate('taxonomies/create?type=hrm_department')).status, 503);
});

test('designations reopen route forms offline and keep department shells and account scopes separate', async () => {
    const s = setup();
    await s.navigate('taxonomies?type=hrm_department');
    s.state.offline = true;
    assert.equal((await s.navigate('taxonomies?type=hrm_designation')).status, 503);
    s.state.offline = false; await s.navigate('taxonomies?type=hrm_designation'); s.state.offline = true;
    for (const page of ['taxonomies', 'taxonomies/create', 'taxonomies/1/edit', 'taxonomies/local-a123/edit']) {
        const response = await s.navigate(page + '?type=hrm_designation');
        assert.equal(response.status, 200); const html = await response.text();
        assert.match(html, /Original form and table/); assert.doesNotMatch(html, /secret-token/);
    }
    s.state.scope = 'other'; assert.equal((await s.navigate('taxonomies?type=hrm_designation')).status, 503);
    s.state.scope = 'owner-1'; s.state.locked = true; assert.equal((await s.navigate('taxonomies/create?type=hrm_designation')).status, 503);
});

test('HRM Sales Targets reopens its native snapshot ahead of generic HRM templates and enforces scope', async () => {
    const s = setup(); await s.navigate('hrm/sales-target');
    s.records.set(JSON.stringify(['owner-1', 'workspace', 'templates']), { data: { pages: { 'hrm/sales-target': '<html>Older generic page</html>' } } });
    s.state.offline = true;
    const response = await s.navigate('hrm/sales-target'); assert.equal(response.status, 200);
    const html = await response.text(); assert.match(html, /Original form and table/); assert.doesNotMatch(html, /secret-token|Older generic page/);
    s.state.scope = 'other'; assert.equal((await s.navigate('hrm/sales-target')).status, 503);
    s.state.scope = 'owner-1'; s.state.locked = true; assert.equal((await s.navigate('hrm/sales-target')).status, 503);
});

test('Brands reopens the original cached page only for an authorized active scope', async () => {
    const state = setup(); await state.navigate('brands'); state.state.offline = true;
    const response = await state.navigate('brands'); assert.equal(response.headers.get('X-Offline-Brands'), 'snapshot'); assert.match(await response.text(), /Original form and table/);
    state.state.scope = 'other'; assert.equal((await state.navigate('brands')).status, 503);
    state.state.scope = 'owner-1'; state.state.locked = true; assert.equal((await state.navigate('brands')).status, 503);
});

test('Warranties reopens the original cached page only for an authorized active scope', async () => {
    const state = setup(); await state.navigate('warranties'); state.state.offline = true;
    const response = await state.navigate('warranties'); assert.equal(response.headers.get('X-Offline-Warranties'), 'snapshot'); assert.match(await response.text(), /Original form and table/);
    state.state.scope = 'other'; assert.equal((await state.navigate('warranties')).status, 503);
    state.state.scope = 'owner-1'; state.state.locked = true; assert.equal((await state.navigate('warranties')).status, 503);
});
