// Native Chrome/IndexedDB/worker check. Dedicated profile only; all server writes are intercepted.
const fs=require('node:fs'),assert=require('node:assert/strict');
const base='http://localhost/supremehotelsng/public/',fixture=JSON.parse(fs.readFileSync('storage/app/offline-discounts-browser-fixture.json','utf8'));
const delay=ms=>new Promise(r=>setTimeout(r,ms));
(async()=>{
    const target=await fetch('http://127.0.0.1:9335/json/new?about:blank',{method:'PUT'}).then(r=>r.json());
    const ws=new WebSocket(target.webSocketDebuggerUrl),pending=new Map(),errors=[],mediaWarnings=[],server=new Map(fixture.batches.discount.entries.map(e=>[e.record.id,e.record])),ledger=new Map();let sequence=0;
    await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
    const send=(method,params={},sessionId)=>new Promise((resolve,reject)=>{const id=++sequence;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params,...(sessionId?{sessionId}:{})}));});
    const entry=r=>({id:String(r.id),key:String(r.id),record:r,version:r.version,stamp:r.version});
    const rows=()=>[...server.values()].map(r=>({row_select:'<input type="checkbox" class="row-select" value="'+r.id+'">',name:r.name,starts_at:r.form.starts_at,ends_at:r.form.ends_at,discount_amount:r.form.discount_amount,priority:r.priority,brand:r.brand||'',category:r.category||'',location:r.location||'',products:Object.values(r.variation_names||{}).join(', '),action:fixture.bundle.discounts.actions[Number(Boolean(r.is_active))].replaceAll('OFFLINE_ID',String(r.id)),offline_meta:Buffer.from(JSON.stringify(r)).toString('base64')}));
    ws.onmessage=async event=>{
        const m=JSON.parse(event.data);if(m.id){const p=pending.get(m.id);if(p){pending.delete(m.id);m.error?p.reject(Error(m.error.message)):p.resolve(m.result);}return;}
        if(m.method==='Runtime.exceptionThrown') { const description=m.params.exceptionDetails.exception?.description||m.params.exceptionDetails.text; if(/^NotAllowedError: play\(\) failed because the user didn't interact/.test(description))mediaWarnings.push(description);else errors.push(description); }
        if(m.method!=='Fetch.requestPaused')return;
        const {requestId,request}=m.params,u=new URL(request.url),path=u.pathname.slice(new URL(base).pathname.length);let body,type='application/json',status=200;
        try{
            if(path==='discount'&&!u.searchParams.has('draw')){body=fixture.bundle.pages.discount.replace(/\sdata-offline-product-page="true"/,'');type='text/html';}
            else if(path==='discount'){body={draw:Number(u.searchParams.get('draw')||1),recordsTotal:server.size,recordsFiltered:server.size,data:rows()};}
            else if(path==='offline/session')body={...fixture.session,verifiedAt:Date.now(),expiresAt:Date.now()+8*3600000};
            else if(path==='offline/workspace/templates')body=fixture.bundle;
            else if(path==='offline/workspace/state'){
                const p=JSON.parse(request.postData);body={modules:Object.fromEntries(Object.keys(p.cursors).map(key=>[key,key==='discount'?{entries:[...server.values()].map(entry),ids:[...server.keys()].map(String),next:server.size,complete:true,collection:'discount-records'}:fixture.batches[key]]))};
            }else if(path==='offline/discount/sync'){
                const p=JSON.parse(request.postData);if(ledger.has(p.operationId))body=ledger.get(p.operationId);
                else{
                    const id=p.targetId||900000001,old=server.get(id)||{},form=p.form||{...old.form,is_active:p.is_active};
                    const r=p.type==='discount.delete'?{id,deleted:true}:{...old,...form,id,form,is_active:form.is_active,version:require('crypto').createHash('sha256').update(JSON.stringify(p)).digest('hex'),variation_names:Object.fromEntries((form.variation_ids||[]).map(id=>[id,fixture.batches['discount/products'].entries.find(e=>String(e.record.id)===String(id))?.record.text||'Product']))};
                    if(r.deleted)server.delete(id);else server.set(id,r);body={accepted:true,operationId:p.operationId,record:r};ledger.set(p.operationId,body);
                }
            }else if(!['GET','HEAD'].includes(request.method)){body={message:'Blocked production write in browser check'};status=503;}
            else{await send('Fetch.continueRequest',{requestId});return;}
            await send('Fetch.fulfillRequest',{requestId,responseCode:status,responseHeaders:[{name:'Content-Type',value:type},{name:'X-Offline-User',value:fixture.session.userId},{name:'X-Offline-Business',value:fixture.session.businessId},{name:'Cache-Control',value:'no-store'}],body:Buffer.from(typeof body==='string'?body:JSON.stringify(body)).toString('base64')});
        }catch(e){errors.push(e.message);await send('Fetch.failRequest',{requestId,errorReason:'Failed'}).catch(()=>{});}
    };
    const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error((r.exceptionDetails.exception?.description||r.exceptionDetails.text)+' in '+expression.slice(0,250));return r.result.value;};
    async function until(expression,label){const end=Date.now()+55000;while(Date.now()<end){if(await evaluate(expression).catch(()=>false))return;await delay(150);}throw Error(label+': '+JSON.stringify(await evaluate('({url:location.href,ready:offlineApp?.workspaceStatus,error:offlineApp?.workspaceError,qa:window.__qa})'))+' '+errors.join('\n'));}
    async function network(offline){
        for(const t of(await send('Target.getTargets')).targetInfos.filter(t=>t.type==='service_worker'&&t.url.startsWith(base))){const {sessionId}=await send('Target.attachToTarget',{targetId:t.targetId,flatten:true});await send('Network.enable',{},sessionId);await send('Network.emulateNetworkConditions',{offline,latency:0,downloadThroughput:offline?0:-1,uploadThroughput:offline?0:-1},sessionId);}
        await send('Network.emulateNetworkConditions',{offline,latency:0,downloadThroughput:offline?0:-1,uploadThroughput:offline?0:-1});
    }
    async function openCreate(){await evaluate(`jQuery(${JSON.stringify('a.btn-modal[data-href$="/discount/create"]')}).trigger('click');true`);await until('document.querySelector(".discount_modal.in #discount_form")!==null && Boolean(jQuery("#variation_ids").data("select2"))','Native Add modal');}
    async function fill(name){
        await evaluate(`(()=>{const f=jQuery('#discount_form');f.find('[name=name]').val(${JSON.stringify(name)});f.find('[name=location_id]').val(f.find('[name=location_id] option').filter((i,o)=>Number(o.value)>0).first().val()).trigger('change');f.find('[name=priority]').val('2');f.find('[name=discount_type]').val('percentage').trigger('change');f.find('[name=discount_amount]').val('12.5');f.find('[name=starts_at]').val(moment('2026-12-01 09:00').format(moment_date_format+' '+moment_time_format));f.find('[name=ends_at]').val(moment('2026-12-31 22:00').format(moment_date_format+' '+moment_time_format));return true})()`);
    }
    try{
        const command=await send('Browser.getBrowserCommandLine'),expected=require('path').resolve('storage/app/offline-discounts-browser-check').replaceAll('\\','/').toLowerCase();
        assert.ok(command.arguments.some(a=>a.startsWith('--user-data-dir=')&&a.slice(16).replaceAll('\\','/').toLowerCase()===expected),'Refusing to clear an unverified browser profile');
        await send('Storage.clearDataForOrigin',{origin:new URL(base).origin,storageTypes:'all'});await send('Page.enable');await send('Runtime.enable');await send('Network.enable');
        await send('Page.addScriptToEvaluateOnNewDocument',{source:'document.addEventListener("DOMContentLoaded",()=>{window.__qa=[];if(window.jQuery)jQuery(document).ajaxComplete((e,x,s)=>{if(x.status>=400)window.__qa.push({url:s.url,status:x.status,msg:x.responseJSON?.msg||x.responseJSON?.message})})})'});
        await send('Fetch.enable',{patterns:[{urlPattern:base+'*'}]});await send('Page.navigate',{url:base+'discount'});
        await until('offlineApp?.workspaceStatus==="Offline pages and saved data ready." && navigator.serviceWorker.controller!==null','Online discount preparation');
        await send('Fetch.disable');await network(true);await evaluate('window.__reload=true');await send('Page.reload');
        await until('!window.__reload && !navigator.onLine && document.readyState==="complete" && window.offlineDiscounts && document.querySelector("#discounts_table")!==null','Offline discount refresh');
        await openCreate();await fill('Offline browser discount');
        const product=fixture.batches['discount/products'].entries[0].record;
        await evaluate(`jQuery('#variation_ids').select2('open');jQuery('.select2-container--open .select2-search__field').val(${JSON.stringify(product.sub_sku)}).trigger('input');true`);
        await until('document.querySelector(".select2-results__option[aria-selected]")!==null','Offline native product lookup');
        await evaluate('jQuery(".select2-results__option[aria-selected]").first().trigger("mouseup");jQuery("#variation_ids").select2("close");true');
        await until(`jQuery('#variation_ids').val()?.includes(${JSON.stringify(String(product.id))})`,'Native variation selection');
        await evaluate('jQuery("#discount_form").trigger("submit");true');await until('(async()=> (await offlineStore.pending()).some(r=>r.type==="discount.create"))()','Local create');
        const id=await evaluate('(async()=> (await offlineStore.pending()).find(r=>r.type==="discount.create").payload.entityId)()');
        await until('jQuery("#discounts_table").DataTable().data().toArray().some(r=>r.name.includes("Offline browser discount"))','Local table row');
        await evaluate('jQuery("#discounts_table .row-select").first().prop("checked",true);jQuery("#deactivate-selected").trigger("click");true');
        await until('document.querySelector(".swal-button--confirm")!==null','Existing bulk confirmation');await evaluate('jQuery(".swal-button--confirm").trigger("click");true');
        await until('(async()=> (await offlineStore.pending()).find(r=>r.type==="discount.create").payload.form.is_active===false)()','Bulk deactivate');
        await until('document.querySelector(".activate-discount")!==null','Native Reactivate action');await evaluate('jQuery(".activate-discount").first().trigger("click");true');
        await until('(async()=> (await offlineStore.pending()).find(r=>r.type==="discount.create").payload.form.is_active===true)()','Reactivate');
        await evaluate(`jQuery('button.btn-modal[data-href*=${JSON.stringify(id)}]').trigger('click');true`);await until('document.querySelector(".discount_modal.in #discount_form")!==null && Boolean(jQuery("#variation_ids").data("select2"))','Offline edit modal');
        assert.equal(await evaluate('jQuery("#variation_ids").val().length'),1);await evaluate('jQuery("#discount_form [name=name]").val("Offline browser edited");jQuery("#discount_form").trigger("submit");true');
        await until('(async()=> (await offlineStore.pending()).find(r=>r.type==="discount.create").payload.form.name==="Offline browser edited")()','Local edit');
        await evaluate('window.__reload=true');await send('Page.reload');await until('!window.__reload && document.readyState==="complete" && window.offlineDiscounts && jQuery("#discounts_table").DataTable().data().toArray().some(r=>r.name.includes("Offline browser edited"))','Edited discount survives refresh');
        console.log('Native list/refresh, Add, product Select2 search, Edit, bulk deactivate and Reactivate passed offline.');
        await send('Fetch.enable',{patterns:[{urlPattern:base+'*'}]});await network(false);
        await evaluate('window.dispatchEvent(new Event("online"));true');
        await until('(async()=> (await offlineStore.pending()).filter(r=>r.type.startsWith("discount.")).length===0)()','Reconnect create confirmation');assert.equal(server.size,fixture.batches.discount.entries.length+1);
        await send('Fetch.disable');await network(true);await evaluate('window.__reload=true');await send('Page.reload');
        await until(`!window.__reload && document.readyState==='complete' && window.offlineDiscounts && document.querySelector(${JSON.stringify('button.delete_discount_button[data-href$="/900000001"]')})!==null`,'Confirmed discount offline list');
        await evaluate(`jQuery(${JSON.stringify('button.delete_discount_button[data-href$="/900000001"]')}).trigger('click');true`);await until('document.querySelector(".swal-button--confirm")!==null','Native delete confirmation');await evaluate('jQuery(".swal-button--confirm").trigger("click");true');
        await until('(async()=> (await offlineStore.pending()).some(r=>r.type==="discount.delete" && r.payload.targetId===900000001))()','Local versioned delete');
        await send('Fetch.enable',{patterns:[{urlPattern:base+'*'}]});await network(false);await evaluate('window.dispatchEvent(new Event("online"));true');
        await until('(async()=> (await offlineStore.pending()).filter(r=>r.type.startsWith("discount.")).length===0)()','Reconnect delete confirmation');assert.equal(server.has(900000001),false);
        assert.equal(errors.length,0,JSON.stringify(errors));console.log('Scoped create/delete acknowledgements synchronized through the real queue. Zero functional runtime errors; '+mediaWarnings.length+' native audio autoplay warnings. Production writes intercepted.');
    }finally{await send('Page.close').catch(()=>{});ws.close();}
})().catch(e=>{console.error(e.message);process.exitCode=1;});
