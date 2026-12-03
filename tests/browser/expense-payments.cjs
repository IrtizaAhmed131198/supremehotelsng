// Native Chrome + worker + IndexedDB verification; production writes are blocked.
const fs=require('node:fs'),assert=require('node:assert/strict');
const base='http://localhost/supremehotelsng/public/',fixture=JSON.parse(fs.readFileSync('storage/app/offline-expenses-browser-fixture.json','utf8'));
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
        if(path==='expenses'&&!u.searchParams.has('draw')){body=fixture.bundle.pages['expenses'].replace(/\sdata-offline-product-page="true"/,'');type='text/html';}
        else if(path==='expenses'){body={draw:Number(u.searchParams.get('draw')||1),recordsTotal:0,recordsFiltered:0,data:[]};}
        else if(path==='offline/session')body={...fixture.session,verifiedAt:Date.now(),expiresAt:Date.now()+28800000};
        else if(path==='offline/workspace/templates')body=fixture.bundle;
        else if(path==='offline/workspace/state'){const p=JSON.parse(request.postData);body={modules:Object.fromEntries(Object.keys(p.cursors).map(key=>[key,{...fixture.batches[key],complete:true}]))};}
        else if(!['GET','HEAD'].includes(request.method)){status=422;body={message:'Production writes blocked by isolated transfer test'};}
        else{await send('Fetch.continueRequest',{requestId});return;}
        await send('Fetch.fulfillRequest',{requestId,responseCode:status,responseHeaders:[{name:'Content-Type',value:type},{name:'X-Offline-User',value:fixture.session.userId},{name:'X-Offline-Business',value:fixture.session.businessId}],body:Buffer.from(typeof body==='string'?body:JSON.stringify(body)).toString('base64')});
    };
    const evaluate=async expression=>{const r=await send('Runtime.evaluate',{expression,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(r.exceptionDetails.exception?.description||r.exceptionDetails.text);return r.result.value;};
    const until=async(expression,label)=>{const end=Date.now()+60000;while(Date.now()<end){try{if(await evaluate(`(async()=>Boolean(await (${expression})))()`))return;}catch{}await delay(150);}throw Error('Timed out: '+label+' '+JSON.stringify(await evaluate('({url:location.href,status:window.offlineApp?.workspaceStatus,error:window.offlineApp?.workspaceError,dates:window.jQuery?jQuery("#expense_date_range").val():null,rows:window.expense_table?.data().toArray()})'))+' '+errors.join('\n'));};
    async function offline(){for(const t of(await send('Target.getTargets')).targetInfos.filter(t=>t.type==='service_worker'&&t.url.startsWith(base))){const {sessionId}=await send('Target.attachToTarget',{targetId:t.targetId,flatten:true});await send('Network.enable',{},sessionId);await send('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0},sessionId);}await send('Network.emulateNetworkConditions',{offline:true,latency:0,downloadThroughput:0,uploadThroughput:0});}
    try{
        await send('Page.enable');await send('Runtime.enable');await send('Network.enable');await send('Network.setCacheDisabled',{cacheDisabled:true});await send('Storage.clearDataForOrigin',{origin:new URL(base).origin,storageTypes:'all'});
        await send('Fetch.enable',{patterns:[{urlPattern:base+'*'}]});await send('Page.navigate',{url:base+'expenses'});
        await until('window.offlineExpenses && navigator.serviceWorker.controller && (async()=> (await offlineStore.get("workspace","progress"))?.data.complete)()','prepared expense workspace');
        await send('Fetch.disable');await offline();await send('Page.navigate',{url:base+'expenses/create'});
        await until('window.offlineExpenses && document.getElementById("add_expense_form") && document.readyState==="complete"','offline create');
        await evaluate('jQuery("#location_id").val(jQuery("#location_id option").filter(function(){return this.value}).first().val()).trigger("change");jQuery("[name=final_total]").val("100");jQuery("[name=additional_notes]").val("Offline payment test");document.getElementById("add_expense_form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));true');
        const ready='location.pathname.endsWith("/expenses") && window.offlineExpenses && window.expense_table && document.readyState==="complete"';await until(ready,'create redirect');
        const entity=await evaluate('(async()=> (await offlineStore.pending()).find(r=>r.type==="expense.create").payload.entityId)()');
        await until(`document.querySelector('a.add_payment_modal[href$="/${entity}"]')`,'local Add Payment action');await evaluate(`jQuery('a.add_payment_modal[href$="/${entity}"]').trigger('click');true`);
        await until('document.querySelector(".payment_modal.in #transaction_payment_add_form")','native offline Add Payment modal');
        assert.equal(await evaluate('document.querySelector("#transaction_payment_add_form [name=transaction_id]").value'),entity);
        assert.equal(await evaluate('Number(__number_uf(document.querySelector("#transaction_payment_add_form [name=amount]").value))'),100);
        await evaluate('jQuery("#transaction_payment_add_form [name=amount]").val("25");jQuery("#transaction_payment_add_form [name=note]").val("Local payment note");document.getElementById("transaction_payment_add_form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));true');
        await until(ready+' && (async()=> Number((await offlineStore.pending()).find(r=>r.type==="expense.create")?.payload.display.amount_paid)===25)()','local payment saved and list redirect');
        await until(`document.querySelector('a.view_payment_modal[href$="/${entity}"]')`,'local View Payments action');await evaluate(`jQuery('a.view_payment_modal[href$="/${entity}"]').trigger('click');true`);await until('document.querySelector(".payment_modal.in [data-offline-expense-payments] tr")','offline pending payment View');assert.match(await evaluate('document.querySelector(".payment_modal").textContent'),/Local payment note/);
        await send('Page.navigate',{url:base+'payments/'+entity});await until('document.querySelector(".payment_modal.in [data-offline-expense-payments] tr") && document.readyState==="complete"','direct offline View Payments URL');assert.equal(await evaluate('Number(document.querySelector(".payment_modal [data-offline-expense=payment_due]").getAttribute("data-orig-value") || document.querySelector(".payment_modal [data-offline-expense=payment_due]").textContent.replace(/[^0-9.]/g,""))'),75);
        await evaluate('jQuery(".payment_modal").modal("hide");true');await until(ready,'View Payments close redirect');
        await send('Page.navigate',{url:base+'payments/add_payment/'+entity});await until('document.querySelector(".payment_modal.in #transaction_payment_add_form") && document.readyState==="complete"','direct offline Add Payment URL');assert.equal(await evaluate('Number(__number_uf(document.querySelector("#transaction_payment_add_form [name=amount]").value))'),75);await evaluate('jQuery(".payment_modal").modal("hide");true');await until(ready,'Add Payment close redirect');
        const existing=fixture.batches.expenses.entries.find(e=>Number(e.record.final_total)>Number(e.record.amount_paid||0))?.record;assert.ok(existing,'existing unpaid expense fixture');
        await until(`document.querySelector('a.add_payment_modal[href$="/${existing.id}"]')`,'existing Add Payment action');await evaluate(`jQuery('a.add_payment_modal[href$="/${existing.id}"]').trigger('click');true`);await until('document.querySelector(".payment_modal.in #transaction_payment_add_form")','existing payment modal');
        await evaluate('jQuery("#transaction_payment_add_form [name=amount]").val("10");jQuery("#transaction_payment_add_form [name=note]").val("Existing expense payment");document.getElementById("transaction_payment_add_form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));true');
        await until(ready+` && (async()=> (await offlineStore.pending()).some(r=>r.type==='expense.payment'&&r.payload.targetId===${existing.id}))()`,'existing versioned payment queue and redirect');
        await send('Page.reload');await until(ready,'offline reload persistence');await send('Page.navigate',{url:base+'payments/'+existing.id});await until('document.querySelector(".payment_modal.in [data-offline-expense-payments] tr") && document.readyState==="complete"','existing direct payment View after reload');assert.match(await evaluate('document.querySelector(".payment_modal").textContent'),/Existing expense payment/);assert.match(await evaluate('document.querySelector(".payment_modal").textContent'),/Pending sync/);
        assert.equal(errors.length,0,JSON.stringify(errors));console.log('Expense payments: native Add/View actions, local-create merge, existing versioned payment, balance, direct offline pages, close/save redirects and reload persistence passed. Production writes blocked.');
    }finally{await send('Page.close').catch(()=>{});ws.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});