const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto, generateKeyPairSync, privateDecrypt, createDecipheriv, constants } = require('node:crypto');
const root = path.join(__dirname, '../../public/js');

function setup(offline = true) {
    let transport, observer, requests = 0;
    const events = {}, records = new Map(), writes = [], queue = [], messages = [];
    const row = { username: 'staff', full_name: 'Staff Member', email: 'staff@example.com', role: 'Staff', referral_code: 'REF',
        offline_meta: { id: 20, version: 'a'.repeat(64) } };
    const context = { URL, URLSearchParams, TextEncoder, Uint8Array, crypto: webcrypto, btoa, atob, AbortController, setTimeout, clearTimeout,
        navigator: { onLine: !offline, locks: { request: async (name, work) => work() } },
        OfflineConfig: { baseUrl: 'http://localhost/sub/', userId: '11' }, offlineApp: { networkState: offline ? 'offline' : 'online', connected: !offline },
        document: { baseURI: 'http://localhost/sub/', documentElement: { dataset: {} },
            addEventListener(name, work) { (events[name] ||= []).push(work); }, getElementById: () => null,
            createElement() { throw new Error('No new UI is allowed'); } },
        addEventListener(name, work) { events[name] = work; }, toastr: { info: message => messages.push(message), error: message => messages.push(message) },
        jQuery(arg) { if (typeof arg === 'function') { arg(); return; } return { ajaxSuccess(work) { observer = work; } }; },
        offlineStore: { identity: async () => ({ scope: 'owner', userId: '11', businessId: '1' }),
            pending: async () => queue,
            list: async collection => collection === 'user-table' ? [{ data: { row } }] : [],
            get: async (collection, key) => records.get(collection + ':' + key),
            put: async (...args) => { writes.push(args); records.set(args[0] + ':' + args[1], { data: args[2] }); } },
        syncManager: { register() {}, enqueue: async (type, payload) => { queue.push({ id: 'op-1', type, payload, status: 'pending' }); return 'op-1'; } },
        fetch: async () => { requests++; throw new Error('No background API requests allowed'); } };
    context.window = context;
    context.jQuery.ajaxTransport = (type, work) => { transport = work; };
    const sandbox = vm.createContext(context);
    vm.runInContext(fs.readFileSync(path.join(root, 'offline-dashboard-policy.js'), 'utf8'), sandbox);
    vm.runInContext(fs.readFileSync(path.join(root, 'offline-users.js'), 'utf8'), sandbox);
    return { context, events, row, records, writes, queue, messages, requests: () => requests,
        transport: settings => transport(settings), observer: (...args) => observer(...args) };
}

test('passwords and the complete user form are encrypted with a server-only RSA private key', async () => {
    const state = setup();
    const { publicKey, privateKey } = generateKeyPairSync('rsa', { modulusLength: 2048,
        publicKeyEncoding: { type: 'spki', format: 'pem' }, privateKeyEncoding: { type: 'pkcs8', format: 'pem' } });
    const data = { first_name: 'Staff', password: 'offline-secret', service_staff_pin: '1234' };
    const result = await state.context.offlineUsers.encrypt(data, publicKey);
    assert.doesNotMatch(JSON.stringify(result), /offline-secret|1234|first_name/);
    const aes = privateDecrypt({ key: privateKey, padding: constants.RSA_PKCS1_OAEP_PADDING, oaepHash: 'sha1' }, Buffer.from(result.key, 'base64'));
    const body = Buffer.from(result.body, 'base64'), decipher = createDecipheriv('aes-256-gcm', aes, Buffer.from(result.iv, 'base64'));
    decipher.setAuthTag(body.subarray(-16));
    assert.deepEqual(JSON.parse(Buffer.concat([decipher.update(body.subarray(0, -16)), decipher.final()])), data);
    assert.equal(state.requests(), 0);
});

test('the original Users table searches saved rows and reflects pending and rejected deletions', async () => {
    const state = setup();
    const settings = { url: '/users', dataType: 'json', data: 'draw=4&search[value]=staff&start=0&length=10' };
    const read = () => new Promise(resolve => state.transport(settings).send({}, (status, message, result) => resolve(result.json)));
    assert.equal((await read()).draw, 4); assert.equal((await read()).recordsFiltered, 1);
    await state.context.offlineUsers.queueDelete(20); await state.context.offlineUsers.queueDelete(20);
    assert.equal(state.queue.length, 1); assert.equal((await read()).recordsTotal, 0);
    state.queue[0].status = 'conflict'; state.queue[0].error = 'Permission changed';
    assert.equal((await read()).recordsTotal, 1);
    await assert.rejects(state.context.offlineUsers.queueDelete(20), /Permission changed/);
    await assert.rejects(state.context.offlineUsers.queueDelete(11), /own signed-in/);
    assert.equal(state.requests(), 0);
});

test('Bonus uses only a previously opened original modal and explains its saved-data limit', async () => {
    const state = setup();
    const settings = { url: '/reports/staff-referral-bonus-details/20', dataType: 'html' };
    const read = () => new Promise(resolve => state.transport(settings).send({}, (status, message, result) => resolve({ status, result })));
    assert.equal((await read()).status, 503);
    state.records.set('user-reads:http://localhost/sub/reports/staff-referral-bonus-details/20', { data: { html: '<div>Original Bonus history</div>' } });
    const result = await read(); assert.equal(result.status, 200); assert.match(result.result.text, /Original Bonus history/);
    assert.match(state.messages.at(-1), /last saved Bonus history/); assert.equal(state.requests(), 0);
});

test('only normal responses for the current account are cached with no downloads scheduled', async () => {
    const state = setup(false), settings = { url: '/users', dataType: 'json' };
    await state.observer({}, { getResponseHeader: name => name === 'X-Offline-User' ? '11' : '1' }, settings, { data: [state.row] });
    assert.equal(state.writes.length, 1);
    await state.observer({}, { getResponseHeader: () => 'another-account' }, settings, { data: [state.row] });
    assert.equal(state.writes.length, 1); assert.equal(state.requests(), 0);
});

test('User form validation preserves required values and password confirmation before queueing', () => {
    const state = setup(); let entries = [];
    state.context.FormData = class { [Symbol.iterator]() { return entries[Symbol.iterator](); } };
    const form = { id: 'user_add_form', elements: { namedItem: () => ({ options: [{ value: '1' }] }) } };
    const parse = () => state.context.offlineUsers.formData(form);
    assert.throws(parse, /First name/);
    entries = Object.entries({ first_name: 'User', email: 'invalid', role: '1' }); assert.throws(parse, /valid email/);
    entries = Object.entries({ first_name: 'User', email: 'user@example.com', role: '1', allow_login: '1' }); assert.throws(parse, /Password is required/);
    entries.push(['password', 'secret'], ['confirm_password', 'different']); assert.throws(parse, /must match/);
    entries[entries.length - 1][1] = 'secret';
    entries.push(['bank_details[account_number]', '123'], ['location_permissions[]', 'location.1']);
    assert.equal(parse().bank_details.account_number, '123'); assert.equal(parse().location_permissions[0], 'location.1');
});

test('only explicitly supported user routes are cached; sign-in-as and credential checks stay online', () => {
    const state = setup(), policy = state.context.offlineDashboardPolicy;
    for (const route of ['users', 'users/create', 'users/20', 'users/20/edit']) assert.ok(policy.userRoute('http://localhost/sub/' + route, 'http://localhost/sub/'));
    for (const route of ['users/20/delete', 'users/20/sign-in', 'users/sign-in-as/20']) assert.equal(policy.userRoute('http://localhost/sub/' + route, 'http://localhost/sub/'), null);
    assert.equal(state.context.offlineUsers.canRead({ url: '/business/register/check-email', method: 'POST' }), false);
});

test('pending user errors do not appear on other modules and show once with a field name on Users', async () => {
    const state = setup();
    const message = 'This module field requires an online save.';
    state.queue.push({ id: 'failed-user', type: 'user.update', payload: { targetId: 20 }, status: 'conflict',
        error: message, errors: { essentials_pay_period: [message, message] } });
    for (const route of ['home', 'products', 'login', 'reports/staff-referral-bonus']) {
        state.context.location = { href: 'http://localhost/sub/' + route };
        await state.events['offline:changed']();
    }
    assert.equal(state.messages.length, 0);
    assert.equal(state.queue.length, 1);
    state.context.location = { href: 'http://localhost/sub/users' };
    await Promise.all([state.events['offline:changed'](), state.events['offline:changed']()]);
    await state.events['offline:changed']();
    assert.equal(state.messages.length, 1);
    assert.equal(state.messages[0], 'essentials_pay_period: ' + message);
    assert.equal(state.queue.length, 1); assert.equal(state.requests(), 0);
});
