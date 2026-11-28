const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
function setup() {
    const queue = [], stored = new Map(), adapters = new Map(), events = {}; let transport, customerObserver, requests = 0;
    const cfg = { permissions: { view: true, create: true, update: true, delete: true }, registerId: 1, allowedLocations: [1], decimal: '.', thousand: ',', groups: {}, payments: { 1: '<input name="payment[__POS_PAYMENT__][amount]">' }, recentRow: '<table><tr><td>__POS_INVOICE__</td><td>__POS_CUSTOMER__</td><td><a href="/pos/__POS_ID__/edit">Edit</a><a class="delete-sale" href="/pos/__POS_ID__">Delete</a></td></tr></table>' };
    const form = { querySelectorAll: () => [], cloneNode: () => ({ querySelectorAll: () => [], outerHTML: '<form id="add_pos_sell_form" action="/pos"><input name="status" value="final"><table>Original POS products</table></form>' }) };
    const context = { URL, URLSearchParams, AbortController, setTimeout, clearTimeout, structuredClone, crypto: webcrypto, Headers, TextDecoder, Uint8Array, atob,
        navigator: { onLine: false, locks: { request: async (name, work) => work() } }, OfflineConfig: { baseUrl: 'http://localhost/sub/', userId: '11', businessId: '1' },
        location: { href: 'http://localhost/sub/pos/create' }, offlineApp: { connected: false, networkState: 'offline', csrfToken: 'csrf' }, addEventListener: (name, callback) => { events[name] = callback; },
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} }, querySelector: () => null,
            getElementById: id => id === 'offline_pos_config' ? { textContent: JSON.stringify(cfg) } : id === 'add_pos_sell_form' ? form : null,
            createElement() { throw new Error('Do not introduce new UI'); } },
        jQuery: arg => arg === context.document ? { ajaxSuccess: work => { customerObserver = work; } } : undefined, toastr: { error() {}, success() {} },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }), list: async collection => [...stored.values()].filter(row => row.collection === collection),
            get: async (collection, key) => stored.get(collection + ':' + key), put: async (collection, key, data) => stored.set(collection + ':' + key, { collection, key, data: structuredClone(data) }),
            pending: async () => structuredClone(queue), update: async (item, remove = false) => { const index = queue.findIndex(row => row.id === item.id); if (remove) queue.splice(index, 1); else queue[index] = structuredClone(item); } },
        syncManager: { register: (type, send) => adapters.set(type, send), enqueue: async (type, payload) => { const item = { id: webcrypto.randomUUID(), type, payload: structuredClone(payload), createdAt: Date.now(), status: 'pending', attempts: 0 }; queue.push(item); return item.id; } },
        fetch: async () => { requests++; throw new Error('No background requests'); } };
    context.window = context; context.jQuery.ajaxTransport = (priority, factory) => { transport = factory; };
    const sandbox = vm.createContext(context); for (const file of ['offline-dashboard-policy.js', 'offline-workspace-render.js', 'offline-pos-data.js', 'offline-pos.js']) vm.runInContext(fs.readFileSync(path.join(__dirname, '../../public/js', file), 'utf8'), sandbox);
    function put(collection, key, record) { stored.set(collection + ':' + key, { collection, key, data: { record: structuredClone(record) } }); }
    put('pos-products', '1:1', { id: '1:1', product_id: 1, variation_id: 1, location_id: 1, name: 'Tea <pack>', sub_sku: 'TEA', variation: 'DUMMY', type: 'single', category_id: 3, enable_stock: 1, qty_available: 10, selling_price: 5, rows: { 0: { success: true, html_content: '<tr data-row_index="__POS_ROW__"><input class="pos_quantity" name="products[__POS_ROW__][quantity]" value="1"><input name="products[__POS_ROW__][unit_price]" value="5"></tr>' } }, suggestion: '<div class="product_box" data-variation_id="1">Original tile</div>' });
    put('pos-customers', '1', { id: 1, name: 'Customer <one>', text: 'Customer <one>', mobile: '123', customer_group_id: null });
    stored.set('workspace:templates', { collection: 'workspace', key: 'templates', data: { pos: cfg, pages: { 'pos/create': '<html><body><form id="add_pos_sell_form" action="/pos">Original POS form</form></body></html>' } } });
    function serialized(qty = 2) { return new URLSearchParams({ location_id: 1, contact_id: 1, status: 'final', discount_type: 'fixed', discount_amount: 0, final_total: qty * 5, 'products[0][product_id]': 1, 'products[0][variation_id]': 1, 'products[0][quantity]': qty, 'products[0][unit_price]': 5, 'products[0][unit_price_inc_tax]': 5, 'payment[0][method]': 'cash', 'payment[0][amount]': qty * 5 }).toString(); }
    function ajax(url, values = {}, method = 'GET') { return new Promise((resolve, reject) => { const serialized = typeof values === 'string' ? values : new URLSearchParams(values).toString(); const settings = { url: method === 'GET' && serialized ? url + (url.includes('?') ? '&' : '?') + serialized : url, data: method === 'GET' ? undefined : serialized, type: method }; const adapter = transport(settings); if (!adapter) return reject(new Error('No local transport')); adapter.send({}, (status, text, body) => status === 200 ? resolve(body.json ?? body.text) : reject(new Error(body.json?.msg || text))); }); }
    return { context, queue, stored, adapters, events, cfg, put, serialized, ajax, observeCustomers: (...args) => customerObserver(...args), requests: () => requests };
}
test('POS create/edit/delete reuse an unsent operation and retain the original form with no network requests', async () => {
    const s = setup(), pos = s.context.offlinePos;
    await pos.save(s.serialized()); assert.equal(s.queue.length, 1); assert.equal(s.queue[0].type, 'pos.create'); const operation = s.queue[0].id, id = s.queue[0].payload.entityId;
    assert.match(s.queue[0].payload.editHtml, /Original POS products/);
    await pos.save(s.serialized(3), id); assert.equal(s.queue.length, 1); assert.equal(s.queue[0].id, operation); assert.equal(s.queue[0].payload.form.final_total, '15');
    await pos.remove(id); assert.equal(s.queue.length, 0); assert.equal(s.requests(), 0);
});
test('offline stock validation includes other pending sales and does not mutate physical stock', async () => {
    const s = setup(); await s.context.offlinePos.save(s.serialized(6));
    await assert.rejects(s.context.offlinePos.save(s.serialized(5)), /Downloaded stock is insufficient/);
    assert.equal(s.stored.get('pos-products:1:1').data.record.qty_available, 10); assert.equal(s.queue.length, 1);
});
test('invalid quantities, missing customers, duplicate line indexes and unsafe field names are rejected', async () => {
    const s = setup(); await assert.rejects(s.context.offlinePos.save(s.serialized(0)), /positive/);
    await assert.rejects(s.context.offlinePos.save(s.serialized().replace('contact_id=1', 'contact_id=99')), /customer is not downloaded/);
    assert.throws(() => s.context.offlinePos.parse(s.serialized() + '&products[0][quantity]=7'), /Duplicate/);
    assert.throws(() => s.context.offlinePos.parse('__proto__[polluted]=yes'), /Invalid/); assert.equal({}.polluted, undefined);
});
test('card credentials and advance payments never enter IndexedDB', async () => {
    const s = setup(); await assert.rejects(s.context.offlinePos.save(s.serialized() + '&payment[0][card_security]=private'), /Card credentials/);
    await assert.rejects(s.context.offlinePos.save(s.serialized().replace('cash', 'advance')), /Advance-balance/); assert.equal(s.queue.length, 0);
    const html = s.context.offlinePosData.stripSecrets('<input name="payment[0][card_number]" value="private-pan"><input name="_token" value="csrf-secret">'); assert.doesNotMatch(html, /private-pan|csrf-secret/);
    assert.doesNotMatch(s.context.offlinePosData.stripSecrets('<input name="" id="card_number" value="private-pan"><input id="card_security" value="private-cvv">'), /private-pan|private-cvv/);
});
test('unknown outcomes cannot be edited or deleted while confirmed validation failures remain correctable', async () => {
    const s = setup(); await s.context.offlinePos.save(s.serialized()); const id = s.queue[0].payload.entityId; s.queue[0].attempts = 1;
    await assert.rejects(s.context.offlinePos.save(s.serialized(3), id), /awaiting server confirmation/); await assert.rejects(s.context.offlinePos.remove(id), /awaiting server confirmation/);
    s.queue[0].status = 'conflict'; s.queue[0].errorCode = 'validation'; await s.context.offlinePos.save(s.serialized(3), id); assert.equal(s.queue[0].status, 'pending');
});
test('original search, suggestions, payment rows and recent transactions read downloaded POS records', async () => {
    const s = setup(); const products = await s.ajax('/products/list', { location_id: 1, term: 'tea' }); assert.equal(products.length, 1); assert.equal(products[0].name, 'Tea &lt;pack&gt;');
    assert.equal((await s.ajax('/products/list', { location_id: 2, term: 'tea' })).length, 0);
    assert.match(await s.ajax('/sells/pos/get-product-suggestion', { location_id: 1, page: 1 }), /Original tile/);
    assert.match(await s.ajax('/sells/pos/get_payment_row', { row_index: 8, location_id: 1 }, 'POST'), /payment\[8\]/);
    await s.context.offlinePos.save(s.serialized()); const html = await s.ajax('/sells/pos/get-recent-transactions', { status: 'final' }); assert.match(html, /LOCAL-/); assert.match(html, /Customer &lt;one&gt;/); assert.match(html, /class="delete-sale"/);
    assert.equal(s.requests(), 0);
});
test('product rows receive fresh indexes and quantities and apply downloaded customer percentage pricing', async () => {
    const s = setup(); s.cfg.groups[3] = { amount: 10, price_calculation_type: 'percentage' }; s.stored.get('pos-customers:1').data.record.customer_group_id = 3;
    const row = await s.context.offlinePos.productRow('/sells/pos/get_product_row/1/1', { product_row: 4, quantity: 3, customer_id: 1 });
    assert.match(row.html_content, /products\[5\]\[quantity\]" value="3"/); assert.match(row.html_content, /unit_price\]" value="5.5"/); assert.doesNotMatch(row.html_content, /__POS_ROW__/);
    await assert.rejects(s.context.offlinePos.productRow('/sells/pos/get_product_row/1/2', {}), /not downloaded/);
});
test('POS list preserves existing action markup while filtering by location, customer and date offline', async () => {
    const s = setup(); s.context.location.href = 'http://localhost/sub/pos';
    s.put('pos-records', '7', { id: 7, version: 'a'.repeat(64), invoice_no: 'INV-7', location_id: 1, contact_id: 1, status: 'final', contact_name: 'Customer', transaction_date: '2026-11-25 09:00:00', final_total: 10, total_paid: 10, row: { action: '<div>Original dropdown</div>' } });
    let table = await s.ajax('/sells', { location_id: 1, customer_id: 1, start_date: '2026-11-25', end_date: '2026-11-25' }); assert.equal(table.data.length, 1); assert.equal(table.data[0].action, '<div>Original dropdown</div>');
    table = await s.ajax('/sells', { location_id: 2 }); assert.equal(table.data.length, 0);
});
test('a matching sync confirmation stores server identity and stock before removing the queued sale', async () => {
    const s = setup(); await s.context.offlinePos.save(s.serialized()); const item = s.queue[0], owner = await s.context.offlineStore.identity(); let sent;
    s.context.fetch = async (url, options) => { sent = JSON.parse(options.body); return { ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ accepted: true, operationId: item.id, record: { id: 7, invoice_no: 'INV-7', version: 'a'.repeat(64) }, stocks: [{ id: '1:1', quantity: 8 }], stockVerifiedAt: 100 }) }; };
    const result = await s.adapters.get('pos.create')(item, owner); assert.equal(result.accepted, true); assert.equal(sent.display, undefined); assert.equal(sent.editHtml, undefined);
    assert.equal(s.stored.get('pos-results:' + item.id).data.entityId, item.payload.entityId); assert.equal((await s.context.offlinePos.state()).records.size, 1); assert.equal(s.stored.get('pos-products:1:1').data.record.qty_available, 8);
});
test('unrelated acknowledgements and account changes never discard local POS entries', async () => {
    const s = setup(); await s.context.offlinePos.save(s.serialized()); const item = s.queue[0], owner = await s.context.offlineStore.identity();
    s.context.fetch = async () => ({ ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ accepted: true, operationId: 'other', record: { id: 7, version: 'a'.repeat(64) } }) });
    assert.equal((await s.adapters.get('pos.create')(item, owner)).accepted, false); assert.equal(s.queue.length, 1); assert.equal(s.stored.has('pos-results:' + item.id), false);
    s.context.offlineStore.identity = async () => ({ scope: 'different' }); await assert.rejects(s.adapters.get('pos.create')(item, owner), /account changed/);
});

test('real jQuery GET query strings drive customer search, product rows and category/brand pagination', async () => {
    const s = setup(); s.stored.get('pos-products:1:1').data.record.sub_category_id = 4;
    assert.equal((await s.ajax('/contacts/customers', { q: '123' })).length, 1);
    assert.equal((await s.ajax('/contacts/customers', { q: 'absent' })).length, 0);
    assert.match(await s.ajax('/sells/pos/get-product-suggestion', { location_id: 1, category_id: 4 }), /Original tile/);
    assert.match(await s.ajax('/sells/pos/get-product-suggestion', { location_id: 1, brand_id: 99 }), /no_products_found/);
    assert.match(await s.ajax('/sells/pos/get-product-suggestion', { location_id: 1, page: 2 }), /no_products_found/);
    const row = await s.ajax('/sells/pos/get_product_row/1/1', { product_row: 9, quantity: 2 });
    assert.match(row.html_content, /products\[10\]\[quantity\]" value="2"/); assert.equal(s.requests(), 0);
});

test('referral normalization, service selection and rewards use prepared POS references', async () => {
    const s = setup(); s.cfg.referrals = [{ id: 2, code: 'REF: 123', name: 'Staff <two>' }];
    assert.equal((await s.ajax('/sales/validate-referral-code', { code: '123' })).is_valid, true);
    assert.equal((await s.ajax('/sales/validate-referral-code', { code: 'ref-123' })).is_valid, true);
    assert.equal((await s.ajax('/sales/validate-referral-code', { code: '999' })).is_valid, false);
    s.cfg.services = { '1:3': { price_group_id: 2, modal_html: 'Original service form' } };
    assert.equal((await s.ajax('/sells/pos/get-types-of-service-details', { location_id: 1, types_of_service_id: 3 }, 'POST')).price_group_id, 2);
    await assert.rejects(s.ajax('/sells/pos/get-types-of-service-details', { location_id: 2, types_of_service_id: 3 }, 'POST'), /not downloaded/);
    s.stored.get('pos-customers:1').data.record.rewards = { points: 12 };
    assert.equal((await s.ajax('/sells/pos/get-reward-details', { customer_id: 1 }, 'POST')).points, 12); assert.equal(s.requests(), 0);
});

test('weighing barcode parsing uses the downloaded location SKU and encoded quantity', async () => {
    const s = setup(); s.cfg.scale = { label_prefix: '22', product_sku_length: 2, qty_length: 1, qty_length_decimal: 1 };
    s.stored.get('pos-products:1:1').data.record.sub_sku = '123';
    const row = await s.context.offlinePos.productRow('/sells/pos/get_product_row/null/1', { weighing_scale_barcode: '221230250', product_row: 0 });
    assert.match(row.html_content, /quantity\]" value="2.5"/);
    await assert.rejects(s.context.offlinePos.productRow('/sells/pos/get_product_row/null/1', { weighing_scale_barcode: '991230250' }), /prefix/);
});

test('draft, quotation, credit and suspended sale statuses remain available offline', async () => {
    const s = setup();
    await s.context.offlinePos.save(s.serialized(12).replace('status=final', 'status=draft')); // Drafts can exceed stock.
    await s.context.offlinePos.save(s.serialized().replace('status=final', 'status=quotation'));
    await s.context.offlinePos.save(s.serialized() + '&is_suspend=1');
    await s.context.offlinePos.save(s.serialized().replace('payment%5B0%5D%5Bamount%5D=10', 'payment%5B0%5D%5Bamount%5D=0') + '&is_credit_sale=1');
    assert.equal(s.queue.length, 4);
    assert.match(await s.ajax('/sells?suspended=1'), /LOCAL-/); assert.equal(s.requests(), 0);
});

test('expense saving and register closing wait for queued sales before server confirmation', async () => {
    const s = setup(); s.cfg.expenseCreate = true; s.cfg.registerLocation = 1;
    s.cfg.modals = { 'expense:1': '<form>Original expense form</form>', register: '<div class="modal-body">Saved register</div>', closeRegister: '<form>Original close form</form>' };
    assert.match(await s.ajax('/expenses/create', { location_id: 1 }), /Original expense/);
    assert.match(await s.ajax('/cash-register/register-details'), /Last downloaded/);
    await s.context.offlinePos.save(s.serialized());
    const expense = await s.ajax('/expenses', { location_id: 1, final_total: '5', transaction_date: '28/11/2026 09:00', 'payment[0][method]': 'cash', 'payment[0][amount]': '5' }, 'POST');
    assert.ok(expense.operationId);
    const closing = await s.ajax('/cash-register/close-register', { closing_amount: 100, total_card_slips: 0, total_cheques: 0 }, 'POST');
    const item = s.queue.find(row => row.id === closing.operationId), owner = await s.context.offlineStore.identity();
    assert.equal((await s.adapters.get('posRegister.close')(item, owner)).errorCode, 'dependency'); assert.equal(s.requests(), 0);
    await assert.rejects(s.context.offlinePos.save(s.serialized()), /closing or closed/);
    s.queue.splice(0, 2);
    s.context.fetch = async () => ({ ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ accepted: true, operationId: item.id, record: { id: 1, closed: true } }) });
    assert.equal((await s.adapters.get('posRegister.close')(item, owner)).accepted, true);
    assert.ok(s.stored.has('pos-register-results:' + item.id));
});

test('quick customer and product dependencies resolve without mutating the saved sale', async () => {
    const s = setup(), id = 'local-' + webcrypto.randomUUID();
    s.put('pos-customers', id, { id, name: 'Local Customer' });
    await s.context.offlinePos.save(s.serialized().replace('contact_id=1', 'contact_id=' + id));
    const item = s.queue[0], owner = await s.context.offlineStore.identity();
    assert.equal((await s.adapters.get('pos.create')(item, owner)).errorCode, 'dependency'); assert.equal(s.requests(), 0);
    s.stored.set('party-results:accepted', { collection: 'party-results', key: 'accepted', data: { entityId: id, record: { id: 9 } } });
    let sent;
    s.context.fetch = async (url, options) => { sent = JSON.parse(options.body); return { ok: true, status: 200, headers: new Headers({ 'content-type': 'application/json' }), json: async () => ({ accepted: true, operationId: item.id, record: { id: 7, version: 'a'.repeat(64) } }) }; };
    assert.equal((await s.adapters.get('pos.create')(item, owner)).accepted, true); assert.equal(sent.form.contact_id, 9); assert.equal(item.payload.form.contact_id, id);
    const productId = 'local-' + webcrypto.randomUUID(); item.payload.form.products[0].product_id = productId; item.payload.form.products[0].variation_id = productId;
    assert.equal((await s.adapters.get('pos.create')(item, owner)).errorCode, 'dependency');
    s.stored.set('catalogue-created:' + productId.slice(6), { data: { type: 'product.create', record: { id: 22, variations: [{ id: 33 }] } } });
    assert.equal((await s.adapters.get('pos.create')(item, owner)).accepted, true); assert.equal(sent.form.products[0].product_id, 22); assert.equal(sent.form.products[0].variation_id, 33);
});

test('incoming stock counts and acceptance reuse the inventory state without online requests', async () => {
    const s = setup(); let accepted;
    s.cfg.inventoryAccept = true;
    s.context.offlineInventoryRequests = { state: async () => ({ records: new Map([['7', { id: 7, destination_location_id: 1, status: 'Approved', request_number: 'REQ-7', source_name: 'Store', lines: [{ name: 'Tea', quantity_approved: 3 }] }]]) }), action: async (id, name) => { accepted = [id, name]; return 'saved'; } };
    assert.equal((await s.ajax('/inventory-requests/pending-count', { location_id: 1 })).count, 1);
    assert.equal((await s.ajax('/inventory-requests/pending-count', { location_id: 2 })).count, 0);
    assert.match((await s.ajax('/inventory-requests/pending-acceptance', { location_id: 1 })).data[0].action, /accept-pending-request/);
    assert.equal((await s.ajax('/inventory-requests/7/accept', {}, 'POST')).operationId, 'saved'); assert.deepEqual(accepted, ['7', 'accept']); assert.equal(s.requests(), 0);
});

test('zero-valued formatted rewards do not block checkout while redemption remains online', async () => {
    const s = setup();
    assert.equal((await s.context.offlinePos.save(s.serialized() + '&rp_redeemed=0&rp_redeemed_amount=0.00')).success, 1);
    await assert.rejects(s.context.offlinePos.save(s.serialized() + '&rp_redeemed_amount=1.00'), /Reward redemption/);
});

test('Walk-In customer embedded in POS can save before the customer batch downloads', async () => {
    const s = setup(); s.stored.delete('pos-customers:1');
    s.cfg.defaultCustomer = { id: 1, business_id: 1, name: 'Walk-In Customer', is_default: 1, type: 'customer', contact_status: 'active' };
    assert.equal((await s.context.offlinePos.save(s.serialized())).success, 1);
    assert.equal(s.queue[0].payload.display.contact_name, 'Walk-In Customer');
    assert.ok(s.stored.has('pos-customers:1')); assert.equal(s.requests(), 0);
});

test('previously prepared POS pages recover only their exact default customer ID', async () => {
    const s = setup(), original = s.context.document.getElementById; s.stored.delete('pos-customers:1');
    s.context.document.getElementById = id => ({ default_customer_id: { value: '1' }, default_customer_name: { value: 'Walk-In Customer' } })[id] || original(id);
    await assert.rejects(s.context.offlinePos.save(s.serialized().replace('contact_id=1', 'contact_id=99')), /customer is not downloaded/);
    assert.equal((await s.context.offlinePos.save(s.serialized())).success, 1); assert.equal(s.requests(), 0);
});

test('downloaded directory customers recover POS lookup but inactive, supplier and foreign records do not', async () => {
    const s = setup(); s.stored.delete('pos-customers:1');
    for (const record of [{ id: 1, business_id: 2, type: 'customer' }, { id: 1, business_id: 1, type: 'supplier' }, { id: 1, business_id: 1, type: 'customer', contact_status: 'inactive' }]) {
        s.put('party-records', '1', record); await assert.rejects(s.context.offlinePos.save(s.serialized()), /customer is not downloaded/);
    }
    s.put('party-records', '1', { id: 1, business_id: 1, type: 'both', contact_status: 'active', name: 'Saved Directory Customer' });
    assert.equal((await s.context.offlinePos.save(s.serialized())).success, 1); assert.equal(s.queue[0].payload.display.contact_name, 'Saved Directory Customer');
});

test('online customer lookup caches owned responses for subsequent offline checkout', async () => {
    const s = setup(), response = [{ id: 9, business_id: 1, name: 'Selected Online', text: 'Selected Online', type: 'customer', contact_status: 'active' }];
    const settings = { url: '/contacts/customers?q=Selected', type: 'GET' };
    await s.observeCustomers({}, { getResponseHeader: () => 'other' }, settings, response); assert.equal(s.stored.has('pos-customers:9'), false);
    await s.observeCustomers({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, response);
    assert.ok(s.stored.has('pos-customers:9'));
    assert.equal((await s.context.offlinePos.save(s.serialized().replace('contact_id=1', 'contact_id=9'))).success, 1); assert.equal(s.requests(), 0);
});

test('online-added product rows seed checkout even before the product download completes', async () => {
    const s = setup(); s.stored.delete('pos-products:1:1');
    const record = { id: '1:1', business_id: 1, product_id: 1, variation_id: 1, location_id: 1, name: 'Tea', enable_stock: 1, qty_available: 10 };
    await s.observeCustomers({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, { url: '/sells/pos/get_product_row/1/1?product_row=0', type: 'GET' }, { success: true, offline_meta: record });
    assert.ok(s.stored.has('pos-products:1:1'));
    assert.equal((await s.context.offlinePos.save(s.serialized())).success, 1); assert.equal(s.requests(), 0);
});

test('cart metadata recovers an exact location product and preserves stock checks', async () => {
    const s = setup(); s.stored.delete('pos-products:1:1');
    const record = { business_id: 1, product_id: 1, variation_id: 1, location_id: 1, name: 'Tea ☕', enable_stock: 1, qty_available: 3 };
    s.context.document.querySelectorAll = () => [{ getAttribute: () => Buffer.from(JSON.stringify(record)).toString('base64') }];
    await assert.rejects(s.context.offlinePos.save(s.serialized(4)), /stock is insufficient/);
    assert.equal((await s.context.offlinePos.save(s.serialized(2))).success, 1); assert.equal(s.requests(), 0);
});

test('cached product-row responses recover offline checkout without inventing stock or using another location', async () => {
    const s = setup(); s.stored.delete('pos-products:1:1');
    const record = { business_id: 1, product_id: 1, variation_id: 1, location_id: 2, enable_stock: 1, qty_available: 10 };
    s.stored.set('product_rows:cached', { collection: 'product_rows', key: 'cached', data: { success: true, offline_meta: record } });
    await assert.rejects(s.context.offlinePos.save(s.serialized()), /not prepared.*location 1/); assert.equal(s.queue.length, 0);
    record.location_id = 1; record.business_id = 2;
    await assert.rejects(s.context.offlinePos.save(s.serialized()), /not prepared/);
    record.business_id = 1;
    assert.equal((await s.context.offlinePos.save(s.serialized())).success, 1);
});

test('online row capture retains prepared templates and newer synchronized stock', async () => {
    const s = setup(), item = s.stored.get('pos-products:1:1').data.record;
    item.stockVerifiedAt = 200; item.qty_available = 8;
    await s.observeCustomers({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, { url: '/sells/pos/get_product_row/1/1', type: 'GET' }, { success: true, offline_meta: { ...item, business_id: 1, qty_available: 10, stockVerifiedAt: 100 } });
    const saved = s.stored.get('pos-products:1:1').data.record;
    assert.equal(saved.qty_available, 8); assert.equal(saved.stockVerifiedAt, 200); assert.ok(saved.rows[0]);
});

test('offline checkout rejects an explicitly disabled payment method before saving', async () => {
    const s = setup(); s.cfg.paymentMethods = { 1: ['cash'] };
    await assert.rejects(s.context.offlinePos.save(s.serialized().replace('cash', 'card')), /not enabled/); assert.equal(s.queue.length, 0);
    assert.equal((await s.context.offlinePos.save(s.serialized())).success, 1);
});

test('legacy payment validation failures retry the unchanged operation once after reconnect', async () => {
    const s = setup(); await s.context.offlinePos.save(s.serialized());
    const item = s.queue[0], payload = structuredClone(item.payload), id = item.id;
    Object.assign(item, { attempts: 1, status: 'conflict', errorCode: 'validation', error: 'The given data was invalid.', errors: { payment: ['Select an available payment method.'] } });
    s.cfg.paymentMethods = { 1: ['cash'] }; s.context.navigator.onLine = true; s.context.offlineApp.connected = true;
    let syncs = 0; s.context.syncManager.syncAll = async () => { syncs++; };
    await s.context.offlinePos.recoverPaymentFailures();
    assert.equal(s.queue[0].id, id); assert.equal(s.queue[0].status, 'pending'); assert.equal(s.queue[0].attempts, 1);
    assert.deepEqual(s.queue[0].payload, payload); assert.equal(syncs, 1);
    Object.assign(s.queue[0], { status: 'conflict', errorCode: 'validation', errors: { payment: ['Select an available payment method.'] } });
    await s.context.offlinePos.recoverPaymentFailures(); assert.equal(s.queue[0].status, 'conflict'); assert.equal(syncs, 1);
});

test('payment recovery never replays disabled methods, stock failures or unknown outcomes', async () => {
    const s = setup(); await s.context.offlinePos.save(s.serialized());
    s.cfg.paymentMethods = { 1: ['card'] }; s.context.navigator.onLine = true; s.context.offlineApp.connected = true;
    const item = s.queue[0]; Object.assign(item, { status: 'conflict', errorCode: 'validation', errors: { payment: ['Select an available payment method.'] } });
    await s.context.offlinePos.recoverPaymentFailures(); assert.equal(item.status, 'conflict');
    s.cfg.paymentMethods[1] = ['cash']; item.errors = { products: ['Insufficient stock.'] };
    await s.context.offlinePos.recoverPaymentFailures(); assert.equal(item.status, 'conflict');
    item.errorCode = '500'; item.errors = { payment: ['Select an available payment method.'] };
    await s.context.offlinePos.recoverPaymentFailures(); assert.equal(item.status, 'conflict'); assert.equal(s.requests(), 0);
});

test('unchanged queue errors persist a notification marker instead of repeating on every refresh', async () => {
    const s = setup(); await s.context.offlinePos.save(s.serialized());
    Object.assign(s.queue[0], { status: 'conflict', error: 'The given data was invalid.', errors: { payment: ['Select an available payment method.'] } });
    let notices = 0; s.context.toastr.error = () => { notices++; };
    await s.events['offline:changed'](); assert.equal(notices, 1);
    await s.events['offline:changed'](); assert.equal(notices, 1);
    assert.ok(s.stored.has('pos-notices:' + s.queue[0].id)); assert.equal(s.queue.length, 1);
    const refreshed = setup(); refreshed.queue.push(structuredClone(s.queue[0]));
    for (const [key, value] of s.stored) refreshed.stored.set(key, structuredClone(value));
    refreshed.context.toastr.error = () => { notices++; };
    await refreshed.events['offline:changed'](); assert.equal(notices, 1);
});

function existingEdit(s, status = 'final') {
    s.context.location.href = 'http://localhost/sub/pos/1552/edit';
    const html = '<html><body><form id="edit_pos_sell_form" action="/sub/pos/1552"><input id="default_customer_id" value="1"><input id="default_customer_name" value="Original Customer"><input name="products[0][product_id]" value="1"><input name="products[0][quantity]" value="4"><input name="payment[0][amount]" value="20"></form><script src="/sub/js/pos.js"></script></body></html>';
    const record = { id: 1552, business_id: 1, version: 'a'.repeat(64), invoice_no: 'INV-1552', location_id: 1, contact_id: 1, contact_name: 'Original Customer', created_by: 11, status,
        lines: [{ id: 10, product_id: 1, variation_id: 1, quantity: 4 }], payments: [{ id: 20, method: 'cash', amount: 20 }], edit_html: html };
    s.put('pos-records', '1552', record);
    s.stored.set('pos-pages:http://localhost/sub/pos/1552/edit', { collection: 'pos-pages', key: 'http://localhost/sub/pos/1552/edit', data: { html } });
    const get = s.context.document.getElementById, original = get('add_pos_sell_form');
    s.context.document.getElementById = id => id === 'edit_pos_sell_form' ? { ...original, id: 'edit_pos_sell_form', cloneNode: () => ({ querySelectorAll: () => [], outerHTML: html.match(/<form[\s\S]*?<\/form>/)[0] }) } : get(id);
    return { record, html };
}

test('existing sale 1552 queues an update with its original version, line and payment IDs', async () => {
    const s = setup(); existingEdit(s); s.stored.get('pos-products:1:1').data.record.qty_available = 0;
    const result = await s.ajax('/pos/1552', s.serialized(4) + '&products[0][transaction_sell_lines_id]=10&payment[0][payment_id]=20', 'PUT');
    assert.equal(result.success, 1); assert.equal(s.queue[0].type, 'pos.update');
    assert.equal(s.queue[0].payload.targetId, 1552); assert.equal(s.queue[0].payload.version, 'a'.repeat(64));
    assert.equal(s.queue[0].payload.form.products[0].transaction_sell_lines_id, '10'); assert.equal(s.queue[0].payload.form.payment[0].payment_id, '20');
    assert.match(s.queue[0].payload.editHtml, /id="edit_pos_sell_form"/); assert.match(s.queue[0].payload.editHtml, /js\/pos.js/); assert.equal(s.requests(), 0);
});

test('edit page seeds its own sale and selected customer without waiting for workspace batches', async () => {
    const s = setup(), { record } = existingEdit(s); s.stored.delete('pos-records:1552');
    record.contact_id = 9; record.customer = { id: 9, business_id: 1, name: 'Existing Customer', type: 'customer', contact_status: 'active' };
    const get = s.context.document.getElementById;
    s.context.document.getElementById = id => id === 'offline_pos_record' ? { textContent: JSON.stringify(record) } : get(id);
    await s.ajax('/pos/1552', s.serialized(3).replace('contact_id=1', 'contact_id=9'), 'POST');
    assert.equal(s.queue[0].payload.targetId, 1552); assert.equal(s.queue[0].payload.display.contact_name, 'Existing Customer'); assert.ok(s.stored.has('pos-customers:9'));
    await assert.rejects(s.context.offlinePos.save(s.serialized().replace('location_id=1', 'location_id=2'), '1552'), /keep its original location/);
});

test('pending edit reserves only its extra stock and repeated edits retain the confirmed stock baseline', async () => {
    const s = setup(); existingEdit(s); s.stored.get('pos-products:1:1').data.record.qty_available = 6;
    await s.context.offlinePos.save(s.serialized(5), '1552');
    await s.context.offlinePos.save(s.serialized(5)); // Six physical units: one added to existing sale, five to a new sale.
    await assert.rejects(s.context.offlinePos.save(s.serialized(6), '1552'), /stock is insufficient/);
    await s.context.offlinePos.save(s.serialized(5), '1552'); assert.equal(s.queue.length, 2);
    const draft = setup(); existingEdit(draft, 'draft'); draft.stored.get('pos-products:1:1').data.record.qty_available = 3;
    await draft.context.offlinePos.save(draft.serialized(2), '1552');
    await assert.rejects(draft.context.offlinePos.save(draft.serialized(4), '1552'), /stock is insufficient/);
});

test('confirmed edits rebase row/payment IDs and restore changed customer, quantities and payments', async () => {
    const s = setup(), { html } = existingEdit(s), api = s.context.offlinePosData;
    const form = api.confirmedForm({ contact_id: '9', products: { 0: { product_id: '1', variation_id: '1', quantity: '3', transaction_sell_lines_id: '10' } }, payment: { 0: { method: 'cash', amount: '15', payment_id: '20' } } },
        { lines: [{ id: 12, product_id: 1, variation_id: 1 }], payments: [{ id: 22, method: 'cash', amount: 15 }] });
    assert.equal(form.products[0].transaction_sell_lines_id, 12); assert.equal(form.payment[0].payment_id, 22);
    const rendered = api.edit({ id: 1552, contact_id: 9, contact_name: 'Changed Customer', edit_html: html, form }, 'http://localhost/sub/');
    assert.match(rendered, /id="default_customer_id" value="9"/); assert.match(rendered, /Changed Customer/);
    assert.match(rendered, /name="products\[0\]\[quantity\]" value="3"/); assert.match(rendered, /name="products\[0\]\[transaction_sell_lines_id\]" value="12"/);
    assert.match(rendered, /name="payment\[0\]\[payment_id\]" value="22"/); assert.match(rendered, /name="payment\[0\]\[amount\]" value="15"/);
});
