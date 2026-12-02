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
        await until('window.offlineWorkspace && window.offlineExpenses && navigator.serviceWorker.controller && (async()=> (await offlineStore.get("workspace","progress"))?.data.complete)()','prepared expense workspace');
        await send('Fetch.disable');await offline();await send('Page.navigate',{url:base+'expenses/create'});
        await until('location.pathname.endsWith("/expenses/create") && window.offlineExpenses && document.getElementById("add_expense_form") && document.readyState==="complete"','unvisited offline create');
        const cat=fixture.bundle.expenses.categories.find(r=>!Number(r.parent_id));
        await evaluate(`jQuery('#location_id').val(jQuery('#location_id option').filter(function(){return this.value}).first().val()).trigger('change');jQuery('#expense_category_id').val('${cat.id}').trigger('change');jQuery('[name=final_total]').val('100').trigger('change');jQuery('[name=additional_notes]').val('Offline browser expense');true`);
        await evaluate('document.getElementById("add_expense_form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));true');
        await until('location.pathname.endsWith("/expenses") && window.expense_table && window.offlineExpenses && document.readyState==="complete" && (async()=> (await offlineStore.pending()).some(row=>row.type==="expense.create"))()','create save redirect');
        const entity=await evaluate('(async()=> (await offlineStore.pending()).find(row=>row.type==="expense.create").payload.entityId)()');
        await until(`expense_table.data().toArray().some(row=>row.id===${JSON.stringify(entity)})`,'local expense list');
        await evaluate(`jQuery('a.btn-modal[data-href$="/${entity}"]').trigger('click');true`);
        await until('document.querySelector(".view_modal.in [data-offline-expense=ref_no]")','native View');
        assert.match(await evaluate('document.querySelector(".view_modal").textContent'),/Offline browser expense/);
        await send('Page.navigate',{url:base+'expenses/'+entity+'/edit'});
        await until('window.offlineExpenses && document.getElementById("add_expense_form") && document.readyState==="complete"','offline local edit');
        assert.equal(await evaluate('jQuery("[name=final_total]").val()'),'100');
        await evaluate('jQuery("[name=final_total]").val("125");jQuery("[name=additional_notes]").val("Offline edited");document.getElementById("add_expense_form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));true');
        await until('location.pathname.endsWith("/expenses") && window.expense_table && window.offlineExpenses && document.readyState==="complete" && (async()=> (await offlineStore.pending()).find(row=>row.type==="expense.create")?.payload.form.final_total==="125")()','local edit merges create and redirects');
        await send('Page.navigate',{url:base+'expenses/'+entity});await until('document.querySelector(".view_modal.in [data-offline-expense=additional_notes]")','direct View');assert.match(await evaluate('document.querySelector(".view_modal").textContent'),/Offline edited/);
        await evaluate('jQuery(".view_modal").modal("hide");true');await until('location.pathname.endsWith("/expenses") && window.expense_table && window.offlineExpenses && document.readyState==="complete"','View close redirect');
        await evaluate(`(async()=>{await offlineExpenses.remove('${entity}');expense_table.ajax.reload();})()`);
        await until('(async()=> !(await offlineStore.pending()).some(row=>row.type==="expense.create"))()','unsent create cancellation');
        const existing=fixture.batches.expenses.entries[0]?.record;
        if(existing){
            await send('Page.navigate',{url:base+'expenses/'+existing.id+'/edit'});await until('window.offlineExpenses && document.getElementById("add_expense_form") && document.readyState==="complete"','existing expense edit');
            await evaluate('jQuery("[name=additional_notes]").val("Versioned offline edit");document.getElementById("add_expense_form").dispatchEvent(new Event("submit",{bubbles:true,cancelable:true}));true');
            await until(`location.pathname.endsWith('/expenses') && window.expense_table && (async()=> (await offlineStore.pending()).some(row=>row.type==='expense.update'&&row.payload.targetId===${existing.id}))()`,'versioned update and redirect');
            await until(`document.querySelector('a.delete_expense[data-href$="/${existing.id}"]')`,'native delete action');await evaluate(`jQuery('a.delete_expense[data-href$="/${existing.id}"]').trigger('click');true`);await until('document.querySelector(".swal-button--confirm")','delete confirmation');await evaluate('jQuery(".swal-button--confirm").trigger("click");true');
            await until(`(async()=> (await offlineStore.pending()).some(row=>row.type==='expense.delete'&&row.payload.targetId===${existing.id}))()`,'versioned delete merges update');
            await send('Page.reload');await until('window.expense_table && document.readyState==="complete"','offline list reload');assert.equal(await evaluate(`expense_table.data().toArray().some(row=>row.id===${existing.id})`),false);
        }
        assert.equal(errors.length,0,JSON.stringify(errors));console.log('Expenses: offline unvisited create, lookups, save redirect, list/View/direct View, local and existing edit, native delete, reload persistence passed. Production writes blocked.');
    }finally{await send('Page.close').catch(()=>{});ws.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});