const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

function setup() {
    const elements = Object.fromEntries(['offline-status', 'offline-status-label', 'offline-status-text', 'offline-workspace-retry'].map(id => [id, { dataset: {} }]));
    const stored = new Map();
    const context = {
        URL, AbortController, navigator: { onLine: true },
        OfflineConfig: { baseUrl: 'http://localhost/' },
        document: { baseURI: 'http://localhost/', getElementById: id => elements[id], addEventListener() {} },
        offlineStore: { identity: async () => ({ expiresAt: Date.now() + 60000 }), pending: async () => [],
            get: async (collection, key) => stored.get(key), open: () => new Promise(() => {}) },
        caches: { keys: async () => ['innfusion-shell-v1:/'], open: async () => ({ match: async () => ({}) }) },
        addEventListener() {}, setInterval() {}, setTimeout, clearTimeout
    };
    context.window = context;
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/offline-handler.js'), 'utf8'), context);
    return { app: context.offlineApp, stored, elements };
}

test('a cached offline start screen alone never claims offline pages are ready', async () => {
    const s = setup(); await s.app.render();
    assert.equal(s.app.ready, true);
    assert.equal(s.app.workspaceState, 'pending');
    assert.match(s.elements['offline-status-text'].textContent, /pages are not ready/);
});

test('saved incomplete data is limited; completion and matching revision are required for readiness', async () => {
    const s = setup(); s.app.connected = true; s.app.workspaceRevision = 'v1'; s.app.workspaceLogin = 'login';
    s.stored.set('templates', { data: { revision: 'v1', errors: {} } });
    s.stored.set('progress', { data: { revision: 'v1', login: 'login', complete: false } });
    await s.app.render(); assert.equal(s.app.workspaceState, 'partial');
    s.stored.get('progress').data.complete = true;
    await s.app.render(); assert.equal(s.app.workspaceState, 'ready');
    s.app.workspaceRevision = 'v2';
    await s.app.render(); assert.equal(s.app.workspaceState, 'partial');
});

test('preparation and failure remain visible in the minimized label and allow retry after failure', async () => {
    const s = setup(); s.app.workspacePreparing = true;
    await s.app.render();
    assert.equal(s.elements['offline-status-label'].textContent, 'Preparing offline access');
    assert.equal(s.elements['offline-workspace-retry'].hidden, true);
    s.app.workspacePreparing = false; s.app.workspaceError = 'request aborted';
    await s.app.render();
    assert.equal(s.elements['offline-status'].dataset.workspace, 'failed');
    assert.equal(s.elements['offline-status-label'].textContent, 'Offline setup needs attention');
    assert.equal(s.elements['offline-workspace-retry'].hidden, false);
    assert.match(s.elements['offline-status-text'].textContent, /Some pages may be unavailable/);
});

test('offline visits recover readiness from saved progress and template errors prevent a ready claim', async () => {
    const s = setup();
    s.stored.set('templates', { data: { revision: 'v1', errors: {} } });
    s.stored.set('progress', { data: { revision: 'v1', login: 'previous-login', complete: true } });
    await s.app.render(); assert.equal(s.app.workspaceState, 'ready');
    s.stored.get('templates').data.errors = { products: 'unavailable' };
    await s.app.render(); assert.equal(s.app.workspaceState, 'partial');
});
