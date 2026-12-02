// Isolated Chrome test: read-only fixtures; every server write is intercepted.
const fs = require('node:fs'), assert = require('node:assert/strict');
const base = 'http://localhost/supremehotelsng/public/';
const fixture = JSON.parse(fs.readFileSync('storage/app/offline-purchases-browser-fixture.json', 'utf8'));
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
(async () => {
    const target = await fetch('http://127.0.0.1:9336/json/new?about:blank', { method: 'PUT' }).then(r => r.json());
    const ws = new WebSocket(target.webSocketDebuggerUrl), pending = new Map(), errors = []; let seq = 0;
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    const send = (method, params = {}) => new Promise((resolve, reject) => { const id = ++seq; pending.set(id, { resolve, reject }); ws.send(JSON.stringify({ id, method, params })); });
    ws.onmessage = async event => {
        const message = JSON.parse(event.data);
        if (message.id) { const task = pending.get(message.id); if (task) { pending.delete(message.id); message.error ? task.reject(Error(message.error.message)) : task.resolve(message.result); } return; }
        if (message.method === 'Runtime.exceptionThrown') errors.push(message.params.exceptionDetails.exception?.description || message.params.exceptionDetails.text);
        if (message.method === 'Runtime.consoleAPICalled' && ['error', 'warning'].includes(message.params.type)) console.error('Browser console:', message.params.args.map(arg => arg.value || arg.description).join(' '));
        if (message.method !== 'Fetch.requestPaused') return;
        const { requestId, request } = message.params, url = new URL(request.url), path = url.pathname.slice(new URL(base).pathname.length);
        let body, type = 'application/json', status = 200;
        if (path === 'purchases/create') { body = fixture.pages[path].replace(/\sdata-offline-product-page="true"/, ''); type = 'text/html'; }
        else if (path === 'offline/session') body = { userId: '1', businessId: '1', verifiedAt: Date.now(), expiresAt: Date.now() + 28800000, csrfToken: '', workspaceRevision: null };
        else if (path.startsWith('offline/workspace/')) { body = {}; status = 503; }
        else if (!['GET', 'HEAD'].includes(request.method)) { body = { success: false, message: 'Production writes blocked by browser check' }; status = 422; }
        else { await send('Fetch.continueRequest', { requestId }); return; }
        await send('Fetch.fulfillRequest', { requestId, responseCode: status, responseHeaders: [{ name: 'Content-Type', value: type }, { name: 'X-Offline-User', value: '1' }, { name: 'X-Offline-Business', value: '1' }], body: Buffer.from(typeof body === 'string' ? body : JSON.stringify(body)).toString('base64') });
    };
    const evaluate = async expression => {
        const result = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (result.exceptionDetails) throw Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
        return result.result.value;
    };
    const until = async (expression, label) => { for (let i = 0; i < 300; i++) { try { if (await evaluate(`(async()=>Boolean(await (${expression})))()`)) return; } catch {} await delay(100); } throw Error('Timed out: ' + label); };
    try {
        await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable'); await send('Network.setCacheDisabled', { cacheDisabled: true }); await send('Network.setBypassServiceWorker', { bypass: true });
        await send('Storage.clearDataForOrigin', { origin: new URL(base).origin, storageTypes: 'indexeddb,local_storage' });
        await send('Fetch.enable', { patterns: [{ urlPattern: base + '*' }] }); await send('Page.navigate', { url: base + 'purchases/create' });
        await until('document.readyState === "complete" && window.offlinePurchases && window.jQuery && jQuery("#search_product").data("ui-autocomplete")', 'native purchase form');
        await until('(async()=>{try{return !!(await offlineStore.identity())}catch{return false}})()', 'verified isolated session');
        const product = fixture.batches['purchase-data/products'].entries.find(entry => Object.keys(entry.record.locations).length).record;
        const location = Object.keys(product.locations)[0];
        await evaluate(`(async()=>{ await offlineStore.identity(); for (const [path,batch] of Object.entries(${JSON.stringify(fixture.batches)})) for(const item of batch.entries) await offlineStore.put(batch.collection,item.id,{record:item.record},'business'); await offlineStore.put('workspace','templates',{pages:${JSON.stringify(fixture.pages)},purchases:{purchases:true},purchaseQuickRows:${JSON.stringify(fixture.quickRows)},settings:{allowedLocations:'all'}}); jQuery('#location_id').val(${JSON.stringify(location)}).trigger('change'); })()`);
        await send('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: 0, uploadThroughput: 0 });
        await evaluate('offlineApp.connected=false;offlineApp.networkState="offline";true');
        console.log('Location:', await evaluate('jQuery("#location_id").val()'));
        await evaluate(`jQuery('#search_product').autocomplete('search',${JSON.stringify(product.name)});true`);
        await until('document.querySelectorAll("#purchase_entry_table tbody .hidden_variation_id").length>0 || document.querySelectorAll(".ui-autocomplete li").length>0', 'offline search results or added row');
        if (!await evaluate('document.querySelectorAll("#purchase_entry_table tbody .hidden_variation_id").length>0')) {
            await evaluate('jQuery(".ui-autocomplete li").first().trigger("click");true');
        }
        await until('document.querySelectorAll("#purchase_entry_table tbody .hidden_variation_id").length>0', 'native product addition');
        console.log('Offline native product search and purchase row addition passed.');
        // Open twice: the second modal must read its own selected unit, not the removed first form.
        for (let i = 0; i < 2; i++) {
            await evaluate(`new Promise((resolve,reject)=>jQuery.ajax({url:base_path+'/products/quick_add',dataType:'html',success:html=>{jQuery('.quick_add_product_modal').html(html).modal('show');resolve(true)},error:()=>reject(Error('quick form unavailable'))}))`);
            await until('document.querySelector("#quick_add_product_form select[name=unit_id]") && jQuery("#quick_add_product_form select[name=unit_id]").data("select2")', 'quick form units');
            const result = await evaluate(`(async()=>{const form=document.querySelector('#quick_add_product_form');jQuery(form).find('[name=name]').val('Browser inventory '+${i});jQuery(form).find('[name=unit_id]').val('1').trigger('change');jQuery(form).find('[name="product_locations[]"]').val([${JSON.stringify(location)}]).trigger('change');jQuery(form).find('[name=single_dpp],[name=single_dsp]').val('10');jQuery(form).find('[name=single_dpp_inc_tax],[name=single_dsp_inc_tax]').val('10');jQuery('#submit_quick_product').trigger('click');return true;})()`);
            await until(`(async()=> (await offlineStore.pending()).filter(item=>item.type==='product.create').length === ${i + 1})()`, 'inventory create with selected unit');
            await evaluate('jQuery(".quick_add_product_modal").modal("hide");true'); await delay(600);
        }
        console.log('Repeated Add New Inventory modal saves preserve the selected unit.');
        await until('document.querySelectorAll("#purchase_entry_table tbody input.hidden_variation_id[value^=local-]").length === 2', 'new offline inventory added to purchase');
        const localSearch = await evaluate(`offlinePurchases.read(['products'],{url:base_path+'/purchases/get_products?term=Browser%20inventory&location_id='+jQuery('#location_id').val()})`);
        assert.equal(localSearch.length, 2); assert.ok(localSearch.every(row => row.product_id.startsWith('local-')));
        const supplier = fixture.batches['purchase-data/suppliers'].entries[0].record;
        await evaluate(`jQuery('#supplier_id').append(new Option(${JSON.stringify(supplier.name)},${JSON.stringify(String(supplier.id))},true,true)).trigger('change');jQuery('#status').val('received').trigger('change');true`);
        await evaluate(`jQuery('[name="payment[0][method]"]').val('cash').trigger('change');jQuery('[name="payment[0][amount]"]').val('10.50').trigger('change');true`);
        await evaluate(`offlinePurchases.save(document.getElementById('add_purchase_form'))`);
        assert.equal(await evaluate('(async()=> (await offlineStore.pending()).filter(item=>item.type==="purchase.create").length)()'), 1);
        assert.equal(await evaluate('(async()=>{const item=(await offlineStore.pending()).find(item=>item.type==="purchase.create");return item.payload.form.payment[0].amount})()'), '10.50');
        assert.equal(await evaluate('(async()=>{const item=(await offlineStore.pending()).find(item=>item.type==="purchase.create");const doc=new DOMParser().parseFromString(item.payload.html,"text/html");return doc.querySelector(\'[name="payment[0][amount]"]\').value})()'), '10.50');
        const dependency = await evaluate('(async()=>{const item=(await offlineStore.pending()).find(item=>item.type==="purchase.create");return offlinePurchases.send(item,await offlineStore.identity())})()');
        assert.equal(dependency.errorCode, 'dependency');
        console.log('New inventory is searchable, adds native purchase rows, and purchase waits for inventory sync.');
        console.log('Nonzero purchase payment survives offline save and the saved native form snapshot.');
        const functional = errors.filter(error => !/^NotAllowedError: play\(\)/.test(error)); assert.equal(functional.length, 0, JSON.stringify(functional));
    } catch (error) { console.error('Browser state:', await evaluate('JSON.stringify({url:location.href,ready:document.readyState,jquery:!!window.jQuery,adapter:!!window.offlinePurchases,search:!!document.getElementById("search_product"),dataKeys:window.jQuery && Object.keys(jQuery("#search_product").data() || {}),purchaseFunction:typeof get_purchase_entry_row,text:document.body.innerText.slice(0,200)})').catch(() => 'unavailable')); console.error('Browser exceptions:', errors); throw error;
    } finally { await send('Page.close').catch(() => {}); ws.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
