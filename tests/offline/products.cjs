const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const context = vm.createContext({ URL, URLSearchParams });
for (const file of ['offline-products-data.js', 'offline-dashboard-policy.js']) {
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../../public/js/', file), 'utf8'), context);
}
const products = context.offlineProductsData;
const policy = context.offlineDashboardPolicy;
const refs = { locations: [{ id: 1 }], units: [{ id: 2 }], taxes: [{ id: 3, amount: 10 }] };
const quick = extra => Object.entries({ name: 'Product', unit_id: '2', 'product_locations[]': '1', type: 'single', ...extra });

test('existing DataTables search, location filter, sorting and paging use saved server rows', () => {
    const rows = [
        { row: { id: 1, product: 'Tea', sku: 'T1', offline_meta: { location_id: 1, barcodes: ['BAR-42'] } } },
        { row: { id: 2, product: 'Coffee', sku: 'C1', offline_meta: { location_id: 2, barcodes: [] } } }
    ];
    let result = products.table(rows, new URLSearchParams('draw=3&start=0&length=25&search[value]=bar-42'));
    assert.equal(result.draw, 3); assert.equal(result.data[0].id, 1); assert.equal(result.recordsFiltered, 1);
    result = products.table(rows, new URLSearchParams('location_id=2'));
    assert.equal(result.data[0].id, 2);
    result = products.table(rows, new URLSearchParams('start=1&length=1'));
    assert.equal(result.data.length, 1); assert.equal(result.recordsTotal, 2);
    assert.equal(products.table(rows, new URLSearchParams('search[value]=missing')).recordsFiltered, 0);
});

test('legacy quick forms preserve prices, tax, stock preference and supported descriptions', () => {
    const result = products.quickPayload(quick({ sku: 'ABC', tax: '3', tax_type: 'exclusive', single_dsp: '200',
        single_dpp: '100', enable_stock: '1', product_description: 'Description', barcode_type: 'C128' }), refs);
    assert.equal(result.location, '1');
    assert.equal(result.payload.selling_price, 220);
    assert.equal(result.payload.purchase_price, 110);
    assert.equal(result.payload.tax_type, 'exclusive');
    assert.equal(result.payload.description, 'Description');
    assert.equal(result.payload.enable_stock, true);
});

test('localized price inputs and existing inclusive fields are normalized once', () => {
    const result = products.quickPayload(quick({ single_dsp_inc_tax: '1.234,50' }), refs, { thousand: '.', decimal: ',' });
    assert.equal(result.payload.selling_price, 1234.5);
});

test('selected product images are skipped explicitly without entering the synchronization payload', () => {
    const file = { size: 123, name: 'photo.jpg', type: 'image/jpeg' };
    const result = products.quickPayload([...quick(), ['image', file], ['variation_images[]', file],
        ['variation_images[]', { size: 10, name: 'invalid-image.bin' }]], refs);
    assert.equal(result.skippedImages, 3);
    assert.equal(result.payload.name, 'Product');
    assert.equal('image' in result.payload, false);
    assert.equal('variation_images[]' in result.payload, false);
    assert.equal(products.quickPayload([...quick(), ['image', { size: 0 }]], refs).skippedImages, 0);
    assert.throws(() => products.quickPayload([...quick(), ['product_brochure', file]], refs), /Attachments/);
});

test('skipping an image does not bypass required product values or invalid prices', () => {
    const image = ['image', { size: 123 }];
    for (const [extra, message] of [[{ name: '' }, /name is required/], [{ unit_id: '' }, /base unit/],
        [{ 'product_locations[]': '' }, /exactly one/], [{ single_dsp: '-1' }, /non-negative/]]) {
        assert.throws(() => products.quickPayload([...quick(extra), image], refs), message);
    }
});

test('advanced fields, foreign definitions and multiple locations are refused without silently dropping data', () => {
    assert.throws(() => products.quickPayload(quick({ 'product_racks[1][rack]': 'A' }), refs), /additional fields/);
    assert.equal(products.quickPayload(quick({ warranty_id: '7', product_custom_field1: 'Kept' }), refs).payload.extras.warranty_id, '7');
    assert.throws(() => products.quickPayload(quick({ type: 'variable' }), refs), /Variable/);
    assert.throws(() => products.quickPayload(quick({ unit_id: '99' }), refs), /base unit/);
    assert.throws(() => products.quickPayload([...quick(), ['product_locations[]', '2']], refs), /exactly one/);
    assert.throws(() => products.quickPayload(quick({ tax: '99' }), refs), /tax definition/);
});

test('offline product navigation allows list, creation, edits and numeric details, and excludes deletes', () => {
    const base = 'http://localhost/sub/';
    assert.equal(policy.productRoute(base + 'products', base).kind, 'list');
    assert.equal(policy.productRoute(base + 'products/create', base).kind, 'create');
    assert.equal(policy.productRoute(base + 'products/view/42', base).id, '42');
    assert.equal(policy.productRoute(base + 'products/42', base).kind, 'detail');
    assert.equal(policy.productRoute(base + 'products/42/edit', base).kind, 'edit');
    for (const url of [base + 'products/delete/42', 'http://localhost/other/products', 'https://other.example/sub/products']) {
        assert.equal(policy.productRoute(url, base), null);
    }
});

test('offline edits retain target and version, skip images, and protect location and advanced workflows', () => {
    const original = quick({ sku: 'SKU', 'product_racks_update[1][rack]': 'A' });
    const entries = [...quick({ sku: 'SKU', name: 'Edited', 'product_racks_update[1][rack]': 'A' }),
        ['_method', 'PUT'], ['single_variation_id', '10'], ['image', { size: 100 }]];
    const result = products.editPayload(entries, original, refs, {}, 42, 'a'.repeat(64), 'single');
    assert.equal(result.payload.product_id, 42); assert.equal(result.payload.version, 'a'.repeat(64));
    assert.equal(result.payload.name, 'Edited'); assert.equal(result.skippedImages, 1);
    assert.equal('single_variation_id' in result.payload, false);
    assert.throws(() => products.editPayload(entries, original, refs, {}, 42, '', 'single'), /online once/);
    assert.throws(() => products.editPayload(entries, original, refs, {}, 42, 'a'.repeat(64), 'variable'), /edited online/);
    const changed = entries.map(([key, value]) => [key, key.startsWith('product_racks') ? 'B' : value]);
    assert.throws(() => products.editPayload(changed, original, refs, {}, 42, 'a'.repeat(64), 'single'), /racks/);
    assert.throws(() => products.editPayload([...entries, ['product_locations[]', '2']], original, refs, {}, 42, 'a'.repeat(64), 'single'), /locations/);
});
