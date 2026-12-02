// Native Chrome + worker + IndexedDB verification; production writes are blocked.
const fs=require('node:fs'),assert=require('node:assert/strict');
const base='http://localhost/supremehotelsng/public/',fixture=JSON.parse(fs.readFileSync('storage/app/offline-transfers-browser-fixture.json','utf8'));
const delay=ms=>new Promise(resolve=>setTimeout(resolve,ms));
(async()=>{
    const target=await fetch('http://127.0.0.1:9336/json/new?about:blank',{method:'PUT'}).then(r=>r.json());
    const ws=new WebSocket(target.webSocketDebuggerUrl),pending=new Map(),errors=[];let seq=0;
    await new Promise((resolve,reject)=>{ws.onopen=resolve;ws.onerror=reject;});
    const send=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const id=++seq;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}));});
    ws.onmessage=async event=>{
        const m=JSON.parse(event.data);if(m.id){const task=pending.get(m.id);if(task){pending.delete(m.id);m.error?task.reject(Error(m.error.message)):task.resolve(m.result);}return;}
        if(m.method==='Runtime.exceptionThrown'){const error=m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text;if(!/^NotAllowedError: play\(\)/.test(error))errors.push(error);}
        if(m.method!=='Fetch.requestPaused')return;
        const {requestId,request}=m.params,u=new URL(request.url),path=u.pathname.slice(new URL(base).pathname.length);let body,type='application/json',status=200;
        if(path==='stock-transfers'&&!u.searchParams.has('draw')){body=fixture.bundle.pages['stock-transfers'].replace(/\sdata-offline-product-page="true"/,'');type='text/html';}
        else if(path==='stock-transfers'){body={draw:Number(u.searchParams.get('draw')||1),recordsTotal:0,recordsFiltered:0,data:[]};}
        else if(path==='offline/session')body={...fixture.session,verifiedAt:Date.now(),expiresAt:Date.now()+28800000};
        else if(path==='offline/workspace/templates')body=fixture.bundle;
        else if(path==='offline/workspace/state'){const p=JSON.parse(request.postData);body={modules:Object.fromEntries(Object.keys(p.cursors).map(key=>[key,{...fixture.batches[key],complete:true}]))};}
        else if(!['GET','HEAD'].includes(request.method)){status=422;body={message:'Production writes blocked by isolated transfer test'};}
        else{await send('Fetch.continueRequest',{requestId});return;}
        await send('Fetch.fulfillRequest',{requestId,responseCode:status,responseHeaders:[{name:'Content-Type',value:type},{name:'X-Offline-User',value:fixture.session.userId},{name:'X-Offline-Business',value:fixture.session.businessId}],body:Buffer.from(typeof body==='string'?body:JSON.stringify(body)).toString('base64')});
    };
    const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
    const until=async(expression,label)=>{const end=Date.now()+60000;while(Date.now()<end){try{if(await evaluate(`(async()=>Boolean(await (${expression})))()`))return;}catch{}await delay(150);}throw Error('Timed out: '+label+' '+JSON.stringify(await evaluate('({url:location.href,status:window.offlineApp?.workspaceStatus,error:window.offlineApp?.workspaceError})'))+' '+errors.join('\n'));};
    async function offline(){for(const t of(await send('Target.getTargets')).targetInfos.filter(t=>t.type==='service_worker'&&t.url.startsWith(base))){const {sessionId}=await send('Target.attachToTarget',{targetId:t.targetId,flatten:true});await send('Network.enable',{},sessionId);await send('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0},sessionId);}await send('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0});}
    try{
        await send('Page.enable');await send('Runtime.enable');await send('Network.enable');await send('Network.setCacheDisabled',{cacheDisabled:true});await send('Storage.clearDataForOrigin',{origin:new URL(base).origin,storageTypes:'all'});
        await send('Fetch.enable',{patterns:[{urlPattern:base+'*'}]});await send('Page.navigate',{url:base+'stock-transfers'});
        await until('window.offlineWorkspace && window.offlineStockTransfers && navigator.serviceWorker.controller && (async()=> (await offlineStore.get("workspace","progress"))?.data.complete)()','prepared transfer workspace');
        const pick=fixture.batches['stock-transfers/products'].entries.flatMap(e=>Object.entries(e.record.locations).filter(([,r])=>r.stock>=1&&r.row).map(([location])=>({record:e.record,location})))[0];assert.ok(pick,'prepared source stock');
        await send('Fetch.disable');await offline();
        await send('Page.navigate',{url:base+'stock-transfers/create'});
        await until('location.pathname.endsWith("/stock-transfers/create") && document.getElementById("stock_transfer_form") && window.offlineStockTransfers && document.readyState==="complete"','unvisited create page offline');
        const destination=await evaluate(`jQuery('#transfer_location_id option').toArray().map(o=>o.value).find(id=>id&&id!==${JSON.stringify(pick.location)})`);assert.ok(destination);
        await evaluate(`jQuery('#location_id').val(${JSON.stringify(pick.location)}).trigger('change');jQuery('#transfer_location_id').val(${JSON.stringify(destination)}).trigger('change');jQuery('#status').val('completed').trigger('change');jQuery('#search_product_for_srock_adjustment').autocomplete('search',${JSON.stringify(pick.record.sub_sku)});true`);
        await until('document.querySelector("#stock_adjustment_product_table .product_row") || document.querySelector(".ui-autocomplete li")','offline product search');
        if(!await evaluate('document.querySelector("#stock_adjustment_product_table .product_row")!==null'))await evaluate('jQuery(".ui-autocomplete li").first().trigger("click");true');
        await until('document.querySelector("#stock_adjustment_product_table .product_row")','native transfer row');
        await evaluate('jQuery("#save_stock_transfer").trigger("click");true');
        await until('location.pathname.endsWith("/stock-transfers") && document.getElementById("stock_transfer_table") && (async()=> (await offlineStore.pending()).some(row=>row.type==="transfer.create"))()','offline save redirect to native list');
        const entity=await evaluate('(async()=> (await offlineStore.pending()).find(row=>row.type==="transfer.create").payload.entityId)()');
        await until(`jQuery('#stock_transfer_table').DataTable().data().toArray().some(row=>row.id===${JSON.stringify(entity)})`,'pending transfer in list');
        await evaluate(`jQuery('button.btn-modal[data-href$="/${entity}"]').trigger('click');true`);
        await until('document.querySelector(".view_modal.in [data-offline-transfer-lines] td")','pending native View modal');
        assert.match(await evaluate('document.querySelector(".view_modal").textContent'),/Pending sync/);
        await evaluate('jQuery(".view_modal").modal("hide");true');await delay(300);
        await send('Page.navigate',{url:base+'stock-transfers/'+entity});
        await until('document.querySelector(".view_modal.in [data-offline-transfer-lines] td")','direct offline View URL');
        await evaluate('jQuery(".view_modal").modal("hide");true');
        await until('location.pathname.endsWith("/stock-transfers") && window.stock_transfer_table','View close redirect');
        await until(`document.querySelector('button.delete_stock_transfer[data-href$="/${entity}"]')`,'native Delete button');
        await evaluate(`jQuery('button.delete_stock_transfer[data-href$="/${entity}"]').trigger('click');true`);await until('document.querySelector(".swal-button--confirm")','native delete confirmation');await evaluate('jQuery(".swal-button--confirm").trigger("click");true');
        await until('(async()=> !(await offlineStore.pending()).some(row=>row.type==="transfer.create"))()','cancel unsent transfer');
        const existing=fixture.batches['stock-transfers'].entries[0]?.record;
        if(existing){await evaluate(`jQuery('button.delete_stock_transfer[data-href$="/${existing.id}"]').trigger('click');true`);await until('document.querySelector(".swal-button--confirm")','existing transfer delete confirmation');await evaluate('jQuery(".swal-button--confirm").trigger("click");true');await until(`(async()=> (await offlineStore.pending()).some(row=>row.type==='transfer.delete'&&row.payload.targetId===${existing.id}))()`,'versioned existing delete queue');}
        assert.equal(errors.length,0,JSON.stringify(errors));console.log('Offline native list → unvisited create → product search/add → save redirect → list/View/direct View → delete passed. Existing transfer deletion queued. No production stock writes.');
    }finally{await send('Page.close').catch(()=>{});ws.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
