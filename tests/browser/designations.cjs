// Run the read-only PHP fixture first, then Chrome with debugging port 9341 and an isolated profile.
// The loopback server below serves native markup/assets and keeps ALL writes in memory.
const fs = require('node:fs'), path = require('node:path'), http = require('node:http'), assert = require('node:assert/strict');
const fixture = JSON.parse(fs.readFileSync('storage/app/offline-designations-browser-fixture.json', 'utf8'));
const base = 'http://localhost:9342/supremehotelsng/public/', prefix = new URL(base).pathname;
const original = 'http://localhost/supremehotelsng/public/';
const records = new Map([[710001, { id: 710001, name: 'Browser Reception', short_code: 'REC', description: 'Original', business_location: [], version: 'a'.repeat(64) }]]);
const ledger = new Map(); let nextId = 710002, writes = 0;
const server = http.createServer(async (request, response) => {
    const url = new URL(request.url, base), resource = url.pathname.slice(prefix.length);
    response.setHeader('X-Offline-User', fixture.session.userId); response.setHeader('X-Offline-Business', fixture.session.businessId);
    response.setHeader('Cache-Control', 'no-store');
    const json = value => { response.setHeader('Content-Type', 'application/json'); response.end(JSON.stringify(value)); };
    if (resource === 'offline/session') return json({ ...fixture.session, verifiedAt: Date.now(), expiresAt: Date.now() + 3600000 });
    if (resource === 'offline/designations/sync' && request.method === 'POST') {
        let raw = ''; for await (const chunk of request) raw += chunk;
        const input = JSON.parse(raw); writes++;
        if (ledger.has(input.operationId)) return json(ledger.get(input.operationId));
        const id = input.targetId || nextId++, old = records.get(id) || {};
        const record = input.type === 'designation.delete' ? { id, deleted: true } : { ...old, ...input, id, version: require('node:crypto').createHash('sha256').update(raw).digest('hex') };
        if (record.deleted) records.delete(id); else records.set(id, record);
        const result = { accepted: true, operationId: input.operationId, record }; ledger.set(input.operationId, result); return json(result);
    }
    if (request.method !== 'GET') { response.statusCode = 503; return json({ message: 'Blocked in browser test' }); }
    if (/^taxonomies(?:\/create|\/[^/]+\/edit)?$/.test(resource)) {
        let html = fixture.html.split(original).join(base).split(original.replaceAll('/', '\\/')).join(base.replaceAll('/', '\\/'));
        html = html.replace(/(<script type="application\/json" id="designation_data">)([\s\S]*?)(<\/script>)/, (_, before, raw, after) => {
            const data = JSON.parse(raw); data.records = [...records.values()]; return before + JSON.stringify(data) + after;
        });
        response.setHeader('Content-Type', 'text/html'); return response.end(html);
    }
    const target = path.resolve('public', resource), root = path.resolve('public') + path.sep;
    if (!target.startsWith(root) || !fs.existsSync(target) || !fs.statSync(target).isFile()) { response.statusCode = 404; return response.end('Missing fixture resource'); }
    const mime = { '.js': 'application/javascript', '.css': 'text/css', '.html': 'text/html', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2' };
    response.setHeader('Content-Type', mime[path.extname(target)] || 'application/octet-stream'); fs.createReadStream(target).pipe(response);
});
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
(async () => {
    await new Promise(resolve => server.listen(9342, resolve));
    const target = await fetch('http://127.0.0.1:9341/json/new?about:blank', { method: 'PUT' }).then(r => r.json());
    const ws = new WebSocket(target.webSocketDebuggerUrl), pending = new Map(), errors = []; let sequence = 0, loaded;
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
        const id = ++sequence; pending.set(id, { resolve, reject }); ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
    });
    ws.onmessage = event => {
        const message = JSON.parse(event.data);
        if (message.method === 'Page.loadEventFired') loaded?.();
        if (message.id) { const p = pending.get(message.id); if (p) { pending.delete(message.id); message.error ? p.reject(Error(message.error.message)) : p.resolve(message.result); } }
        if (message.method === 'Runtime.exceptionThrown') {
            const text = message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text;
            if (!text.startsWith('NotAllowedError: play()')) errors.push(text);
        }
    };
    const evaluate = async expression => {
        const result = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (result.exceptionDetails) throw Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        return result.result.value;
    };
    async function until(expression, label) {
        const end = Date.now() + 20000;
        while (Date.now() < end) { if (await evaluate(expression).catch(() => false)) return; await delay(100); }
        throw Error(label + ': ' + JSON.stringify(await evaluate('({url:location.href,status:document.querySelector("#designation_status")?.textContent,body:document.body.innerText.slice(-500)})')) + '\n' + errors.join('\n'));
    }
    async function load(method, params = {}) {
        const complete = new Promise(resolve => { loaded = resolve; });
        await send(method, params); await complete; loaded = null;
        await until('Boolean(document.querySelector("#designation_workspace")) && Boolean(window.offlineDesignations)', 'Designation page');
    }
    async function navigate(resource) { await load('Page.navigate', { url: base + resource + '?type=hrm_designation' }); }
    async function network(offline) {
        for (const info of (await send('Target.getTargets')).targetInfos.filter(info => info.type === 'service_worker' && info.url.startsWith(base))) {
            const { sessionId } = await send('Target.attachToTarget', { targetId: info.targetId, flatten: true });
            await send('Network.enable', {}, sessionId); await send('Network.emulateNetworkConditions', { offline, latency: 0, downloadThroughput: offline ? 0 : -1, uploadThroughput: offline ? 0 : -1 }, sessionId);
        }
        await send('Network.emulateNetworkConditions', { offline, latency: 0, downloadThroughput: offline ? 0 : -1, uploadThroughput: offline ? 0 : -1 });
    }
    try {
        await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable');
        await send('Storage.clearDataForOrigin', { origin: new URL(base).origin, storageTypes: 'all' });
        await navigate('taxonomies');
        await until('!document.querySelector("#designation_list").hidden && offlineApp.connected', 'Online list');
        await until('navigator.serviceWorker.controller !== null', 'Worker control');
        await evaluate('offlineApp.check()');
        await until('offlineStore.get("designation-pages","shell").then(Boolean)', 'Prepared designation shell');
        await until('(async()=>{for(const name of await caches.keys()){const c=await caches.open(name);if(name.startsWith("innfusion-dashboard-assets-") && await c.match(document.querySelector("script[src*=vendor]").src))return true;}return false;})()', 'Cached native assets');
        await network(true);
        await navigate('taxonomies/create'); await until('!document.querySelector("#designation_form_box").hidden', 'Unvisited offline Add route');
        await evaluate('document.querySelector("#designation_name").value="Offline New Designation"; document.querySelector("#designation_form").requestSubmit(); true');
        await until('location.pathname.endsWith("/taxonomies") && document.querySelector("#designation_table")?.innerText.includes("Offline New Designation")', 'Saved offline create');
        const localId = await evaluate('offlineStore.pending().then(q=>q.find(x=>x.type==="designation.create").payload.entityId)');
        await navigate('taxonomies/' + localId + '/edit'); await until('document.querySelector("#designation_name")?.value==="Offline New Designation"', 'Local edit route');
        await load('Page.reload'); await until('document.querySelector("#designation_name")?.value==="Offline New Designation"', 'Offline edit reload');
        await evaluate('document.querySelector("#designation_name").value="Offline Edited Designation"; document.querySelector("#designation_form").requestSubmit(); true');
        await until('location.pathname.endsWith("/taxonomies") && document.querySelector("#designation_table")?.innerText.includes("Offline Edited Designation")', 'Edited offline draft');
        await navigate('taxonomies/710001/edit'); await until('document.querySelector("#designation_name")?.value==="Browser Reception"', 'Existing offline edit');
        await evaluate('document.querySelector("#designation_name").value="Updated Existing Designation"; document.querySelector("#designation_form").requestSubmit(); true');
        await until('location.pathname.endsWith("/taxonomies") && document.querySelector("#designation_table")?.innerText.includes("Updated Existing Designation")', 'Saved existing update');
        await load('Page.reload'); await until('document.querySelector("#designation_table")?.innerText.includes("Offline Edited Designation") && document.querySelector("#designation_table")?.innerText.includes("Updated Existing Designation")', 'Offline list reload');
        assert.equal(writes, 0);
        await network(false); await evaluate('offlineApp.check()');
        await until('offlineStore.pending().then(q=>!q.some(x=>x.type.startsWith("designation.")))', 'Reconnect sync');
        assert.equal(records.size, 2); assert.equal(records.get(710001).name, 'Updated Existing Designation');
        const added = [...records.values()].find(record => record.name === 'Offline Edited Designation'); assert.ok(added);
        await network(true);
        await evaluate('window.swal=async()=>true; [...document.querySelectorAll(".designation_delete")].find(button=>button.dataset.id==="710001").click(); true');
        await until('offlineStore.pending().then(q=>q.some(x=>x.type==="designation.delete"))', 'Offline delete');
        await load('Page.reload'); await until('document.querySelector("#designation_table") && !document.querySelector("#designation_table").innerText.includes("Updated Existing Designation")', 'Deletion survives reload');
        await network(false); await evaluate('offlineApp.check()');
        await until('offlineStore.pending().then(q=>q.length===0)', 'Delete sync');
        assert.equal(records.size, 1); assert.ok(records.has(added.id)); assert.equal(writes, 3); assert.deepEqual(errors, []);
        console.log('PASS: native designation routes, offline Add/Edit/Delete, reloads and reconnect sync; 3 isolated in-memory writes.');
    } finally { await send('Page.close').catch(() => {}); ws.close(); server.closeAllConnections(); server.close(); }
})().catch(error => { console.error(error.message); server.closeAllConnections(); server.close(); process.exitCode = 1; });
