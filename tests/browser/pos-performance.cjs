// Native POS page with read-only fixture data; no sale is submitted to production.
const fs=require('node:fs'),path=require('node:path'),http=require('node:http'),assert=require('node:assert/strict');
const fixture=JSON.parse(fs.readFileSync('storage/app/offline-pos-browser-fixture.json','utf8'));
const base='http://localhost:9342/supremehotelsng/public/',prefix=new URL(base).pathname,original='http://localhost/supremehotelsng/public/';
const product=fixture.batches['pos/products'].entries.map(e=>e.record).find(r=>Number(r.location_id)===Number(fixture.bundle.pos.registerLocation)&&(!r.enable_stock||r.qty_available>=4));
assert.ok(product,'A fixture product with available stock is required');const requested=[];
const rebase=text=>text.split(original.slice(0,-1)).join(base.slice(0,-1)).split(original.slice(0,-1).replaceAll('/','\\/')).join(base.slice(0,-1).replaceAll('/','\\/'));
const server=http.createServer(async(req,res)=>{
    const url=new URL(req.url,base),resource=url.pathname.slice(prefix.length);res.setHeader('Cache-Control','no-store');res.setHeader('X-Offline-User',fixture.session.userId);res.setHeader('X-Offline-Business',fixture.session.businessId);
    const json=value=>{res.setHeader('Content-Type','application/json');res.end(rebase(JSON.stringify(value)));};
    if(resource==='offline/session')return json({...fixture.session,verifiedAt:Date.now(),expiresAt:null,persistentAccess:true});
    if(resource==='offline/workspace/templates')return json(fixture.bundle);
    if(resource==='offline/workspace/state'){
        let body='';for await(const chunk of req)body+=chunk;const input=JSON.parse(body);
        return json({modules:Object.fromEntries(Object.keys(input.cursors).map(key=>[key,fixture.batches[key]||{entries:[],ids:[],next:0,complete:true}]))});
    }
    if(req.method!=='GET'){res.statusCode=503;return json({message:'Writes are blocked by the isolated test server'});}
    if(resource==='pos/create'){res.setHeader('Content-Type','text/html');return res.end(rebase(fixture.bundle.pages['pos/create'].replace(/\sdata-offline-product-page="true"/,'')));}
    if(resource.startsWith('sells/pos/get_product_row/')){
        const row=Number(url.searchParams.get('product_row'));requested.push(row);
        const template=product.rows[0]||product.rows[''];
        const html=template.html_content.replaceAll('__POS_ROW__',String(row+1)).replace(/<input\b[^>]*\bclass=["'][^"']*\bpos_quantity\b[^"']*["'][^>]*>/gi,tag=>tag.replace(/\bvalue=["'][^"']*["']/, 'value="'+(url.searchParams.get('quantity')||'1')+'"'));
        return setTimeout(()=>json({...template,html_content:html}),150);
    }
    if(resource==='sells/pos/get-product-suggestion'){res.setHeader('Content-Type','text/html');return res.end(product.suggestion||'');}
    if(resource.startsWith('sells/pos/get-featured-products/')){res.setHeader('Content-Type','text/html');return res.end(product.featured||'');}
    if(resource==='contacts/customers')return json([]);
    const target=path.resolve('public',resource),root=path.resolve('public')+path.sep;
    if(!target.startsWith(root)||!fs.existsSync(target)||!fs.statSync(target).isFile()){res.statusCode=404;return res.end('Unavailable test resource');}
    res.setHeader('Content-Type',({'.js':'application/javascript','.css':'text/css','.html':'text/html','.svg':'image/svg+xml'})[path.extname(target)]||'application/octet-stream');fs.createReadStream(target).pipe(res);
});
const delay=ms=>new Promise(r=>setTimeout(r,ms));
(async()=>{
    await new Promise(r=>server.listen(9342,r));const target=await fetch('http://127.0.0.1:9341/json/new?about:blank',{method:'PUT'}).then(r=>r.json());
    const ws=new WebSocket(target.webSocketDebuggerUrl),pending=new Map(),errors=[];let seq=0,loaded;
    await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
    const send=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const id=++seq;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}));});
    ws.onmessage=event=>{const m=JSON.parse(event.data);if(m.method==='Page.loadEventFired')loaded?.();if(m.id){const p=pending.get(m.id);if(p){pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}}if(m.method==='Runtime.exceptionThrown'){const text=m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text;if(!text.startsWith('NotAllowedError: play()'))errors.push(text);}};
    const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
    async function until(expression,label){const end=Date.now()+25000;while(Date.now()<end){if(await evaluate(expression).catch(()=>false))return;await delay(100);}throw Error(label+': '+JSON.stringify(await evaluate('({url:location.href,body:document.body.innerText.slice(-700)})'))+'\n'+errors.join('\n'));}
    async function load(method,params={}){const ready=new Promise(r=>{loaded=r;});await send(method,params);await ready;loaded=null;await until('Boolean(window.pos_product_row)&&Boolean(document.querySelector("#pos_table"))','Native POS');}
    async function network(offline){for(const t of(await send('Target.getTargets')).targetInfos.filter(t=>t.type==='service_worker'&&t.url.startsWith(base))){const{sessionId}=await send('Target.attachToTarget',{targetId:t.targetId,flatten:true});await send('Network.enable',{},sessionId);await send('Network.emulateNetworkConditions',{offline,latency:0,downloadThroughput:offline?0:-1,uploadThroughput:offline?0:-1},sessionId);}await send('Network.emulateNetworkConditions',{offline,latency:0,downloadThroughput:offline?0:-1,uploadThroughput:offline?0:-1});}
    try{
        await send('Page.enable');await send('Runtime.enable');await send('Network.enable');await send('Storage.clearDataForOrigin',{origin:new URL(base).origin,storageTypes:'all'});
        await load('Page.navigate',{url:base+'pos/create'});await until('offlineApp.connected && Boolean(window.offlinePos)','Verified online POS');
        // Only the selected, real fixture product/customer are needed for this test's offline actions.
        await evaluate(`(async()=>{await offlineStore.put('workspace','templates',${JSON.stringify(fixture.bundle)});await offlineStore.put('pos-products',${JSON.stringify(String(product.id))},{record:${JSON.stringify(product)}});for(const entry of ${JSON.stringify(fixture.batches['pos/customers'].entries)})await offlineStore.put('pos-customers',entry.id,{record:entry.record});})()`);
        const result=await evaluate(`(async()=>{jQuery('#item_addition_method').val('0');let ticks=0;const timer=setInterval(()=>ticks++,10);const before=document.querySelectorAll('#pos_table tbody tr').length;const work=[pos_product_row(${JSON.stringify(product.variation_id)}),pos_product_row(${JSON.stringify(product.variation_id)}),pos_product_row(${JSON.stringify(product.variation_id)})];const guarded=[...document.querySelectorAll('.pos-form-actions button')].every(b=>b.disabled);await Promise.all(work);clearInterval(timer);return{ticks,guarded,added:document.querySelectorAll('#pos_table tbody tr').length-before,indexes:[...document.querySelectorAll('#pos_table input[name$="[variation_id]"]')].map(n=>n.name),total:__read_number(jQuery('#final_total_input'))};})()`);
        assert.equal(result.added,3,JSON.stringify({result,requested,errors,detail:await evaluate('({location:jQuery("#location_id").val(),customer:jQuery("#customer_id").val(),messages:[...document.querySelectorAll(".toast-message")].map(n=>n.textContent)})')}));assert.equal(new Set(result.indexes).size,result.indexes.length);assert.ok(result.ticks>=5);assert.equal(result.guarded,true);assert.deepEqual(requested,[0,1,2]);assert.ok(result.total>0,JSON.stringify(await evaluate('({totals:[...document.querySelectorAll("#final_total_input")].map(n=>n.value),lines:[...document.querySelectorAll("#pos_table .pos_line_total")].map(n=>n.value),qty:[...document.querySelectorAll("#pos_table .pos_quantity")].map(n=>n.value),prices:[...document.querySelectorAll("#pos_table .pos_unit_price")].map(n=>n.value),text:[...document.querySelectorAll("#total_payable")].map(n=>n.innerText)})')));
        await network(true);
        const local=await evaluate(`(async()=>{const before=document.querySelectorAll('#pos_table tbody tr').length;await pos_product_row(${JSON.stringify(product.variation_id)});return{added:document.querySelectorAll('#pos_table tbody tr').length-before,pending:window.posRowsPending};})()`);
        assert.equal(local.added,1);assert.equal(local.pending,0);assert.deepEqual(requested,[0,1,2]);assert.deepEqual(errors,[]);
        console.log('PASS: native POS adds 3 online barcode rows in order while the browser stays responsive; checkout waits for products; an offline row adds without a network request.');
    }finally{await send('Page.close').catch(()=>{});ws.close();server.closeAllConnections();server.close();}
})().catch(e=>{console.error(e.message);server.closeAllConnections();server.close();process.exitCode=1;});
