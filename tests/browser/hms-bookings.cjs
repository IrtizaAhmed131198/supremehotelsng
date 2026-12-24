// Real rendered Bookings markup and production JS; every API request is mocked.
const assert = require('node:assert/strict'), fs = require('node:fs');
const setup = `
window.__bookingTest={requests:[],notices:[],confirm:true,mode:'ok',reloads:0};
window.LANG={sure:'Confirm'};
window.toastr={error:m=>__bookingTest.notices.push(m),success:m=>__bookingTest.notices.push(m)};
window.swal=()=>Promise.resolve(__bookingTest.confirm);
jQuery.fn.DataTable=function(){if(location.search.includes('broken'))throw Error('Simulated plugin failure');return {ajax:{reload:()=>__bookingTest.reloads++}}};
jQuery.ajax=function(options){
 const state=__bookingTest,d=jQuery.Deferred();state.requests.push({url:options.url,method:options.method||'GET',data:options.data});
 setTimeout(()=>{
  if(state.mode==='login')return d.resolve('<html><form id="login">Sign in</form></html>');
  if(state.mode!=='ok')return d.reject({status:Number(state.mode),responseJSON:{message:'Mock server failure'}});
  if(options.dataType==='html')d.resolve('<div class="modal-dialog"><div class="modal-content">Mock booking form</div></div>');
  else if(options.data?.ajax)d.resolve({html:'<html><body>Mock receipt<script>window.print=()=>{parent.__bookingTest.printed=true}<'+ '/script></body></html>'});
  else d.resolve({success:true,msg:'Booking updated'});
 },0);return d.promise();
};
`;
(async()=>{
 const target=await fetch('http://127.0.0.1:9358/json/new?about:blank',{method:'PUT'}).then(r=>r.json());
 const ws=new WebSocket(target.webSocketDebuggerUrl),pending=new Map();let sequence=0,loaded;
 await new Promise((resolve,reject)=>{ws.onopen=resolve;ws.onerror=reject});
 const send=(method,params={})=>new Promise((resolve,reject)=>{const id=++sequence;pending.set(id,{resolve,reject});ws.send(JSON.stringify({id,method,params}))});
 ws.onmessage=async event=>{
  const data=JSON.parse(event.data);
  if(data.id){const p=pending.get(data.id);pending.delete(data.id);data.error?p.reject(Error(data.error.message)):p.resolve(data.result);}
  if(data.method==='Page.loadEventFired')loaded?.();
  if(data.method==='Fetch.requestPaused'){
   const {requestId,request}=data.params;
   if(request.url.includes('/js/hms-bookings.js'))await send('Fetch.fulfillRequest',{requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:'application/javascript'}],body:Buffer.from(setup+fs.readFileSync('public/js/hms-bookings.js','utf8')).toString('base64')});
   else if(request.url.startsWith('http://127.0.0.1:9357/'))await send('Fetch.continueRequest',{requestId});
   else await send('Fetch.failRequest',{requestId,errorReason:'BlockedByClient'});
  }
 };
 const evaluate=async expression=>{const safe='(async()=>{const value=await eval('+JSON.stringify(expression)+');return value && value.jquery ? true : value;})()';const r=await send('Runtime.evaluate',{expression:safe,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)throw Error(JSON.stringify(r.exceptionDetails));return r.result.value};
 const tick=()=>evaluate('new Promise(resolve=>setTimeout(resolve,60))');
 let checks=0;
 try{
  await send('Page.enable');await send('Runtime.enable');await send('Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]});
  for(const broken of [false,true])for(const width of [1440,390]){
   await send('Emulation.setDeviceMetricsOverride',{width,height:900,deviceScaleFactor:1,mobile:width===390});
   const ready=new Promise(resolve=>{loaded=resolve});await send('Page.navigate',{url:'http://127.0.0.1:9357/bookings.html'+(broken?'?broken':'')});await ready;await tick();
   assert.equal(await evaluate('typeof __bookingTest'),'object');
   await evaluate(`document.body.insertAdjacentHTML('beforeend', '<div id="test-actions"><a class="btn-modal-checkIn" href="/mock/checkin">Check in</a><a class="btn-modal-change-room" href="/mock/change">Change room</a><a class="btn-extend-stay" href="/mock/extend">Extend</a><a class="js-generate-receipt" href="/mock/receipt">Receipt</a><button class="btn-delete-booking" data-url="/subdir/mock/delete">Delete</button><button class="btn-cancel-booking" data-url="/subdir/mock/cancel">Cancel</button><a class="btn-modal-extra" href="#normal-edit">Edit</a></div>')`);
   for(const [selector,modal] of [['.btn-modal-checkIn','.check_in_out'],['.btn-modal-change-room','.change_room_modal'],['.btn-extend-stay','.extend_stay_modal']]){
    await evaluate(`jQuery('${selector}').trigger('click');jQuery('${selector}').trigger('click')`);await tick();
    assert.equal(await evaluate(`jQuery('${modal} .modal-dialog').length`),1);await evaluate(`jQuery('${modal}').modal('hide')`);checks++;
   }
   assert.equal(await evaluate('__bookingTest.requests.length'),3,'Double clicks must share one request');
   for(const [selector,method,path] of [['.btn-delete-booking','DELETE','delete'],['.btn-cancel-booking','POST','cancel']]){
    await evaluate(`__bookingTest.confirm=false;jQuery('${selector}').trigger('click')`);await tick();
    const before=await evaluate('__bookingTest.requests.length');
    await evaluate(`__bookingTest.confirm=true;jQuery('${selector}').trigger('click')`);await tick();
    const request=await evaluate('__bookingTest.requests.at(-1)');assert.equal(request.method,method);assert.equal(request.url,'/subdir/mock/'+path);assert.ok(request.data._token);assert.equal(await evaluate('__bookingTest.requests.length'),before+1);checks++;
   }
   for(const status of [403,419,500]){
    await evaluate(`__bookingTest.mode='${status}';jQuery('.btn-extend-stay').trigger('click')`);await tick();
    assert.ok((await evaluate('__bookingTest.notices.at(-1)')).length);assert.equal(await evaluate("jQuery('.btn-extend-stay').attr('aria-busy')||null"),null);checks++;
   }
   await evaluate(`jQuery('.extend_stay_modal').empty();__bookingTest.mode='login';jQuery('.btn-extend-stay').trigger('click')`);await tick();
   assert.equal(await evaluate("jQuery('.extend_stay_modal #login').length"),0);checks++;
   await evaluate(`__bookingTest.mode='ok';jQuery('.js-generate-receipt').trigger('click')`);await tick();
   assert.equal(await evaluate('__bookingTest.printed'),true);checks++;
   assert.equal(await evaluate(`(()=>{const e=jQuery.Event('click');jQuery('.btn-modal-extra').trigger(e);return e.isDefaultPrevented()})()`),false);checks++;
   if(broken)assert.ok((await evaluate('__bookingTest.notices')).some(m=>m.includes('initialise')));
  }
  console.log(JSON.stringify({checks,layouts:4,api:'all mocked',tableFailure:'actions remain functional'}));
 }finally{ws.close();await fetch('http://127.0.0.1:9358/json/close/'+target.id)}
})().catch(error=>{console.error(error);process.exitCode=1});
