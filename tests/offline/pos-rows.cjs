const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs'), vm = require('node:vm');
const source = fs.readFileSync('public/js/pos.js', 'utf8');
const code = source.slice(source.indexOf('function enqueue_pos_rows('), source.indexOf('// Product rows share the scoped offline database'));
function setup(offline = false) {
    const state = { rowCount: '0', location: '1', customer: '1', requests: [], appended: [], messages: [], failFirst: false };
    const buttons = [{ disabled: false, dataset: {} }, { disabled: true, dataset: {} }];
    function $(selector) {
        const node = { length: 0, find: () => node, append: value => { state.appended.push(value); return node; }, last: () => node,
            text: () => node, focus: () => node, select: () => node, animate: () => node, prop: () => 0, trigger: () => node, modal: () => node,
            val(value) {
                const key = ({ 'input#product_row_count': 'rowCount', 'input#location_id': 'location', 'select#customer_id': 'customer' })[selector];
                if (key) { if (value !== undefined) state[key] = value; return state[key]; }
                return selector === 'input#status' ? 'final' : '';
            }, each: () => node };
        return node;
    }
    $.param = data => new URLSearchParams(data).toString();
    $.ajax = settings => {
        assert.equal(settings.async, true);
        state.requests.push(structuredClone(settings.data));
        setTimeout(() => {
            if (state.failFirst && state.requests.length === 1) settings.error();
            else settings.success({ success: true, html_content: 'row:' + settings.data.product_row, enable_sr_no: '0' });
        }, 20);
    };
    const context = { $, URLSearchParams, Promise, Map, Date, setTimeout, clearTimeout, navigator: { onLine: !offline },
        OfflineConfig: { baseUrl: '/', businessId: '1', userId: '11' }, offlineApp: { authorized: true, expiresAt: Infinity },
        document: { querySelectorAll: selector => selector === '[data-pos-row-disabled]' ? buttons.filter(button => button.dataset.posRowDisabled) : buttons },
        toastr: { error: text => state.messages.push(text) }, pos_each_row() {}, pos_total_row() {}, __read_number: () => 0,
        __getUnitMultiplier: () => 1, round_row_to_iraqi_dinnar() {}, __currency_convert_recursively() {},
        idbPut: async () => {},
    };
    if (offline) context.offlinePos = { isLocal: () => true, productRow: async (url, data) => {
        state.requests.push(structuredClone(data)); await new Promise(resolve => setTimeout(resolve, 20));
        return { success: true, html_content: 'local:' + data.product_row, enable_sr_no: '0' };
    } };
    context.window = context; vm.runInNewContext(code, context);
    return { context, state, buttons };
}

test('rapid online barcode additions stay ordered, keep unique row indexes and allow the event loop to run', async () => {
    const s = setup();
    const first = s.context.pos_product_row(1), second = s.context.pos_product_row(2), third = s.context.pos_product_row(3);
    assert.equal(s.buttons[0].disabled, true); assert.equal(s.context.posRowsPending, 3);
    let responsive = false; setTimeout(() => { responsive = true; }, 0);
    await new Promise(resolve => setTimeout(resolve, 5)); assert.equal(responsive, true); assert.equal(s.state.appended.length, 0);
    await Promise.all([first, second, third]);
    assert.deepEqual(s.state.requests.map(row => String(row.product_row)), ['0', '1', '2']);
    assert.deepEqual(s.state.appended, ['row:0', 'row:1', 'row:2']); assert.equal(s.state.rowCount, 3);
    assert.equal(s.buttons[0].disabled, false); assert.equal(s.buttons[1].disabled, true); assert.equal(s.context.posRowsPending, 0);
});

test('offline additions also wait for the previous row and preserve scanned quantities', async () => {
    const s = setup(true);
    await Promise.all([s.context.pos_product_row(1, null, null, 2), s.context.pos_product_row(2, null, null, 3)]);
    assert.deepEqual(s.state.requests.map(row => [String(row.product_row), row.quantity]), [['0', 2], ['1', 3]]);
    assert.deepEqual(s.state.appended, ['local:0', 'local:1']);
});

test('a failed row releases checkout and does not stop the next scanned item', async () => {
    const s = setup(); s.state.failFirst = true;
    await Promise.all([s.context.pos_product_row(1), s.context.pos_product_row(2)]);
    assert.equal(s.state.messages.length, 1); assert.deepEqual(s.state.appended, ['row:0']); assert.equal(s.buttons[0].disabled, false);
});

test('a row from an old location or customer is not appended after the POS context changes', async () => {
    const s = setup(); const work = s.context.pos_product_row(1);
    await new Promise(resolve => setTimeout(resolve, 5)); s.state.location = '2'; await work;
    assert.deepEqual(s.state.appended, []); assert.match(s.state.messages[0], /Location or customer changed/);
});
