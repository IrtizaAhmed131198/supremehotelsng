// Native UI and IndexedDB check. All writes go to this isolated loopback fixture server.
const fs = require('node:fs'), path = require('node:path'), http = require('node:http'), assert = require('node:assert/strict');
const fixture = JSON.parse(fs.readFileSync('storage/app/offline-hrm-sales-targets-browser-fixture.json', 'utf8'));
const base = 'http://localhost:9342/supremehotelsng/public/', prefix = new URL(base).pathname, original = 'http://localhost/supremehotelsng/public/';
const config = JSON.parse(fixture.html.match(/<script type="application\/json" id="offline_hrm_sales_targets">([\s\S]*?)<\/script>/)[1]);
let record = config.records[0], writes = 0, preview = '', lastPayload; assert.ok(record, 'Read-only fixture needs a login user');
const ledger = new Map();
const server = http.createServer(async (request, response) => {
    const url = new URL(request.url, base), resource = url.pathname.slice(prefix.length);
    response.setHeader('X-Offline-User', fixture.session.userId); response.setHeader('X-Offline-Business', fixture.session.businessId); response.setHeader('Cache-Control', 'no-store');
    const json = data => { response.setHeader('Content-Type', 'application/json'); response.end(JSON.stringify(data)); };
    const rebase = text => text.split(original).join(base).split(original.replaceAll('/', '\\/')).join(base.replaceAll('/', '\\/'));
    if (resource === 'offline/session') return json({ ...fixture.session, verifiedAt: Date.now(), expiresAt: Date.now() + 3600000 });
    if (resource === 'offline/hrm-sales-targets/sync' && request.method === 'POST') {
        let body = ''; for await (const chunk of request) body += chunk;
        const input = JSON.parse(body); lastPayload = input; writes++;
        if (ledger.has(input.operationId)) return json(ledger.get(input.operationId));
        record = { ...record, modal: preview, version: require('node:crypto').createHash('sha256').update(body).digest('hex') };
        const result = { accepted: true, operationId: input.operationId, record }; ledger.set(input.operationId, result); return json(result);
    }
    if (request.method !== 'GET') { response.statusCode = 503; return json({ message: 'Production writes are blocked in this check' }); }
    if (resource === 'hrm/sales-target' && url.searchParams.has('draw')) return json({ draw: Number(url.searchParams.get('draw')), recordsTotal: 1, recordsFiltered: 1, data: [{ full_name: record.full_name, action: rebase(record.action) }] });
    if (resource === 'hrm/sales-target') {
        const html = fixture.html.replace(/(<script type="application\/json" id="offline_hrm_sales_targets">)([\s\S]*?)(<\/script>)/, (_, before, raw, after) => before + JSON.stringify({ ...JSON.parse(raw), records: [record] }) + after);
        response.setHeader('Content-Type', 'text/html'); return response.end(rebase(html));
    }
    if (resource === 'hrm/set-sales-target/' + record.id) { response.setHeader('Content-Type', 'text/html'); return response.end(rebase(record.modal)); }
    const target = path.resolve('public', resource), root = path.resolve('public') + path.sep;
    if (!target.startsWith(root) || !fs.existsSync(target) || !fs.statSync(target).isFile()) { response.statusCode = 404; return response.end('Missing test resource'); }
    response.setHeader('Content-Type', ({ '.js': 'application/javascript', '.css': 'text/css', '.html': 'text/html', '.svg': 'image/svg+xml' })[path.extname(target)] || 'application/octet-stream'); fs.createReadStream(target).pipe(response);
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
        const m = JSON.parse(event.data);
        if (m.method === 'Page.loadEventFired') loaded?.();
        if (m.id) { const p = pending.get(m.id); if (p) { pending.delete(m.id); m.error ? p.reject(Error(m.error.message)) : p.resolve(m.result); } }
        if (m.method === 'Runtime.exceptionThrown') { const text = m.params.exceptionDetails.exception?.description || m.params.exceptionDetails.text; if (!text.startsWith('NotAllowedError: play()')) errors.push(text); }
    };
    const evaluate = async expression => {
        const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (r.exceptionDetails) throw Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text); return r.result.value;
    };
    async function until(expression, label) {
        const end = Date.now() + 20000;
        while (Date.now() < end) { if (await evaluate(expression).catch(() => false)) return; await delay(100); }
        throw Error(label + ': ' + JSON.stringify(await evaluate('({body:document.body.innerText.slice(-700),url:location.href})')) + '\n' + errors.join('\n'));
    }
    async function load(method, params = {}) {
        const complete = new Promise(resolve => { loaded = resolve; }); await send(method, params); await complete; loaded = null;
        await until('Boolean(window.offlineHrmSalesTargets) && Boolean(document.querySelector("#sales_target_table"))', 'Native sales target page');
    }
    async function network(offline) {
        for (const t of (await send('Target.getTargets')).targetInfos.filter(t => t.type === 'service_worker' && t.url.startsWith(base))) {
            const { sessionId } = await send('Target.attachToTarget', { targetId: t.targetId, flatten: true }); await send('Network.enable', {}, sessionId);
            await send('Network.emulateNetworkConditions', { offline, latency: 0, downloadThroughput: offline ? 0 : -1, uploadThroughput: offline ? 0 : -1 }, sessionId);
        }
        await send('Network.emulateNetworkConditions', { offline, latency: 0, downloadThroughput: offline ? 0 : -1, uploadThroughput: offline ? 0 : -1 });
    }
    async function modal() {
        await evaluate('jQuery("#sales_target_table .btn-modal").first().trigger("click"); true');
        await until('Boolean(document.querySelector("#set_sales_target_modal.in #target_table"))', 'Original Set Sales Target modal');
    }
    try {
        await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable');
        await send('Storage.clearDataForOrigin', { origin: new URL(base).origin, storageTypes: 'all' });
        await load('Page.navigate', { url: base + 'hrm/sales-target' });
        await until('offlineApp.connected && Boolean(document.querySelector("#sales_target_table .btn-modal"))', 'Online native table');
        await until('navigator.serviceWorker.controller !== null', 'Worker control'); await evaluate('offlineApp.check()');
        await until('offlineStore.get("hrm-sales-target-pages","shell").then(Boolean)', 'Prepared original page');
        await until('(async()=>{for(const name of await caches.keys()){const c=await caches.open(name);if(name.startsWith("innfusion-dashboard-assets-") && await c.match(document.querySelector("script[src*=vendor]").src))return true;}return false;})()', 'Native assets');
        await modal();
        assert.equal(await evaluate('document.querySelector("#set_sales_target_modal form").dataset.offlineSalesTarget || ""'), '', 'Online modal keeps the native submit flow');
        await evaluate('jQuery("#set_sales_target_modal").modal("hide"); true');
        await network(true); await load('Page.reload');
        await until('Boolean(document.querySelector("#sales_target_table .btn-modal"))', 'Original table after offline reload');
        await modal();
        await evaluate('document.querySelectorAll("#target_table tbody tr .remove_target").forEach(b=>b.click()); jQuery("#add_target").trigger("click"); true');
        await evaluate('const rows=document.querySelectorAll("#target_table tbody tr"); const a=rows[0].querySelectorAll("input"); a[0].value="1,000";a[1].value="2,000";a[2].value="5"; const b=rows[1].querySelectorAll("input");b[0].value="2,001";b[1].value="5,000";b[2].value="9";document.querySelector("#set_sales_target_modal form").requestSubmit();true');
        await until('offlineStore.pending().then(q=>q.some(x=>x.type==="hrm-sales-target.save"))', 'Local save'); assert.equal(writes, 0);
        await load('Page.reload'); await until('Boolean(document.querySelector("#sales_target_table .btn-modal"))', 'Offline listing reload'); await modal();
        assert.deepEqual(await evaluate('Array.from(document.querySelectorAll("#target_table tbody input")).map(n=>n.value)'), ['1,000', '2,000', '5', '2,001', '5,000', '9']);
        await evaluate('document.querySelectorAll("#target_table tbody tr")[1].querySelector(".remove_target").click(); document.querySelector("#target_table tbody input").value="500"; document.querySelector("#set_sales_target_modal form").requestSubmit(); true');
        await until('offlineStore.pending().then(q=>q.find(x=>x.type==="hrm-sales-target.save")?.payload.form.sales_amount_start[0]==="500")', 'Coalesced edit and range removal');
        assert.equal(await evaluate('offlineStore.pending().then(q=>q.filter(x=>x.type==="hrm-sales-target.save").length)'), 1);
        preview = await evaluate('offlineStore.pending().then(q=>q.find(x=>x.type==="hrm-sales-target.save").payload.preview)');
        await network(false); await evaluate('offlineApp.check()');
        await until('offlineStore.pending().then(q=>!q.some(x=>x.type==="hrm-sales-target.save"))', 'Confirmed reconnect sync');
        assert.equal(writes, 1); assert.equal(lastPayload.form.sales_amount_start[0], '500'); assert.equal(lastPayload.form.sales_amount_start.length, 1);
        assert.equal('preview' in lastPayload, false); assert.deepEqual(errors, []);
        console.log('PASS: original Sales Targets table/modal, offline reload, range add/edit/remove, one queued save and confirmed reconnect sync; online modal unchanged.');
    } finally { await send('Page.close').catch(() => {}); ws.close(); server.closeAllConnections(); server.close(); }
})().catch(error => { console.error(error.message); server.closeAllConnections(); server.close(); process.exitCode = 1; });
