const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm');
const {webcrypto}=require('node:crypto');
function setup(){
    const queue=[],stored=new Map(),adapters=new Map();let observer,transport;
    const owner={scope:'owner',userId:'11',businessId:'1'};
    const cfg={allowed:true,allowedLocations:[1],thousand:',',decimal:'.',create:'Native create',edit:'Native edit',actions:{0:'<button class="activate-discount" data-href="discount/activate/OFFLINE_ID">Activate</button>',1:'<button data-href="discount/OFFLINE_ID/edit">Edit</button>'}};
    const form={id:'discount_form',dataset:{},querySelector:()=>({textContent:'Reference'}),querySelectorAll:()=>[]};
    const c={URL,URLSearchParams,AbortController,TextDecoder,Uint8Array,atob,setTimeout,clearTimeout,crypto:webcrypto,navigator:{onLine:false,locks:{request:async(name,work)=>work()}},
        OfflineConfig:{baseUrl:'http://localhost/sub/'},location:{href:'http://localhost/sub/discount'},offlineApp:{networkState:'offline',connected:false},
        document:{baseURI:'http://localhost/sub/',documentElement:{dataset:{}},getElementById:id=>id==='offline_discount_markup'?{textContent:JSON.stringify(cfg)}:id==='discount_form'?form:null,addEventListener(){},querySelectorAll:()=>[]},addEventListener(){},
        jQuery:()=>({on(){},ajaxSuccess:fn=>{observer=fn;}}),
        offlineStore:{identity:async()=>owner,get:async(col,key)=>structuredClone(stored.get(col+':'+key)),list:async col=>[...stored.values()].filter(row=>row.collection===col),pending:async()=>structuredClone(queue),
            put:async(col,key,data)=>stored.set(col+':'+key,{collection:col,key,data:structuredClone(data)}),remove:async(col,key)=>stored.delete(col+':'+key),update:async(row,remove)=>{const i=queue.findIndex(x=>x.id===row.id);if(remove)queue.splice(i,1);else queue[i]=structuredClone(row);}},
        syncManager:{register:(name,fn)=>adapters.set(name,fn),enqueue:async(type,payload)=>{const id=webcrypto.randomUUID();queue.push({id,type,payload:structuredClone(payload),scope:owner.scope,attempts:0});return id;}},
        fetch:async()=>{throw Error('Unexpected network request');}};
    c.window=c;c.jQuery.ajaxTransport=(priority,fn)=>{transport=fn;};vm.createContext(c);
    for(const file of ['offline-dashboard-policy.js','offline-workspace-render.js','offline-discounts.js'])vm.runInContext(fs.readFileSync('public/js/'+file,'utf8'),c);
    const values={name:'Promo',location_id:'1',brand_id:'',category_id:'',priority:'2',discount_type:'percentage',discount_amount:'12.5',starts_at:'01/12/2026 09:00',ends_at:'31/12/2026 22:00',spg:'',is_active:'1','variation_ids[]':'1'};
    stored.set('discount-products:1',{collection:'discount-products',data:{record:{id:1,variation_id:1,product_id:1,text:'Tea (SKU-1)',sub_sku:'SKU-1'}}});
    const settings=(fields={})=>({url:'http://localhost/sub/discount',type:'POST',data:new URLSearchParams({...values,...fields}).toString()});
    const record={id:8,name:'Existing',location_id:1,is_active:1,priority:2,discount_type:'percentage',discount_amount:12.5,version:'a'.repeat(64),form:{...values,variation_ids:['1'],is_active:true,applicable_in_cg:false},variation_names:{1:'Tea (SKU-1)'}};
    return{c,api:c.offlineDiscounts,cfg,form,owner,queue,stored,adapters,settings,record,observe:(...args)=>observer(...args),transport:s=>transport(s)};
}
test('discount page policy and native endpoints are scoped to the current application',()=>{
    const s=setup();assert.equal(s.c.offlineDashboardPolicy.moduleRoute(s.c.location.href,s.c.OfflineConfig.baseUrl),true);
    assert.equal(s.api.canRead({url:'/discount/create'}),true);assert.equal(s.api.canRead({url:'/purchases/get_products?term=tea'}),true);
    assert.equal(s.api.canRead({url:'https://other/discount/create'}),false);s.c.location.href='http://localhost/sub/products';assert.equal(s.api.canRead({url:'/discount/create'}),false);
});
test('native create/edit/delete merge a local discount without sending requests',async()=>{
    const s=setup();await s.api.save(s.settings());const id=s.form.dataset.offlineEntity,operation=s.queue[0].id;
    await s.api.save(s.settings({name:'Edited'}),id);assert.equal(s.queue.length,1);assert.equal(s.queue[0].id,operation);assert.equal(s.queue[0].type,'discount.create');
    assert.equal((await s.api.state()).get(id).name,'Edited');await s.api.enqueue(id,'discount.delete',{});assert.equal(s.queue.length,0);assert.equal((await s.api.state()).records.size,0);
});
test('uncertain saves cannot be rewritten and validation failures remain editable',async()=>{
    const s=setup();await s.api.save(s.settings());s.queue[0].attempts=1;
    await assert.rejects(s.api.save(s.settings({name:'Later'})),/awaiting server confirmation/);s.queue[0].errorCode='validation';await s.api.save(s.settings({name:'Corrected'}));assert.equal(s.queue[0].payload.form.name,'Corrected');
});
test('native table/search reflects pending activation, amount, product labels and pagination',async()=>{
    const s=setup();await s.api.save(s.settings({name:'<img src=x onerror=bad>'}));await s.api.deactivate([s.form.dataset.offlineEntity]);
    const table=await s.api.read(['table'],{url:'http://localhost/sub/discount?draw=4&search[value]=Tea&length=1'});
    assert.equal(table.draw,4);assert.equal(table.recordsFiltered,1);assert.match(table.data[0].action,/activate-discount/);assert.doesNotMatch(table.data[0].name,/<img/);assert.match(table.data[0].discount_amount,/%/);
    assert.equal((await s.api.read(['products'],{url:'/purchases/get_products?term=sku-1'}))[0].variation_id,1);
});
test('existing records queue versioned status and delete actions, and failed deletes restore the row',async()=>{
    const s=setup();await s.c.offlineStore.put('discount-records','8',{record:s.record});await s.api.deactivate(['8']);assert.equal(s.queue[0].type,'discount.status');assert.equal(s.queue[0].payload.is_active,false);
    await s.api.enqueue('8','discount.delete',{});assert.equal(s.queue.length,1);assert.equal(s.queue[0].type,'discount.delete');assert.equal((await s.api.state()).records.size,0);
    s.queue[0].status='conflict';assert.equal((await s.api.state()).records.size,1);
});
test('invalid amounts, locations, priority and unprepared products cannot enter the queue',async()=>{
    const s=setup();for(const fields of [{discount_amount:'abc'},{discount_amount:'101'},{priority:'-1'},{location_id:'2'},{'variation_ids[]':'999'},{ends_at:''}])await assert.rejects(s.api.save(s.settings(fields)));
    assert.equal(s.queue.length,0);s.cfg.allowed=false;await assert.rejects(s.api.read(['table'],{url:'/discount'}),/Prepare Discounts/);
});
test('only matching confirmations persist results and an acknowledged create becomes an update',async()=>{
    const s=setup();await s.api.save(s.settings());const item=s.queue[0];
    s.c.fetch=async()=>({ok:true,status:200,headers:{get:()=> 'application/json'},json:async()=>s.response});
    s.response={accepted:true,operationId:'wrong',record:s.record};assert.equal((await s.api.send(item,s.owner)).accepted,false);assert.equal(s.stored.has('discount-results:'+item.id),false);
    s.response.operationId=item.id;assert.equal((await s.api.send(item,s.owner)).accepted,true);s.queue.length=0;
    await s.api.save(s.settings({name:'Edit after confirmation'}));assert.equal(s.queue[0].type,'discount.update');assert.equal(s.queue[0].payload.targetId,8);
});
test('delete confirmation removes cached records only for the matching target and active account',async()=>{
    const s=setup();await s.c.offlineStore.put('discount-records','8',{record:s.record});await s.api.enqueue('8','discount.delete',{});const item=s.queue[0];
    s.c.fetch=async()=>({ok:true,status:200,headers:{get:()=> 'application/json'},json:async()=>s.response});s.response={accepted:true,operationId:item.id,record:{id:9,deleted:true}};
    assert.equal((await s.api.send(item,s.owner)).accepted,false);assert.ok(s.stored.has('discount-records:8'));s.response.record.id=8;
    assert.equal((await s.api.send(item,s.owner)).accepted,true);assert.equal(s.stored.has('discount-records:8'),false);assert.ok(s.stored.has('discount-deletions:8'));
    await assert.rejects(s.api.send(item,{...s.owner,scope:'other'}),/account changed/);
});
test('online variation lookup caches actual variation IDs rather than native result counters',async()=>{
    const s=setup();s.c.navigator.onLine=true;s.c.offlineApp.networkState='online';s.c.offlineApp.connected=true;
    await s.observe({}, {getResponseHeader:name=>name==='X-Offline-User'?'11':'1'}, {url:'/purchases/get_products?term=tea'}, [{id:1,variation_id:52,product_id:52,text:'Water'}]);
    assert.equal(s.stored.get('discount-products:52').data.record.id,52);
});

test('rate limiting persists a cooldown and stops further requests until the retry window',async()=>{
    const s=setup();await s.api.save(s.settings());let requests=0;
    s.c.setTimeout=()=>0;s.c.clearTimeout=()=>{};
    s.c.fetch=async()=>{requests++;return{ok:false,status:429,headers:{get:name=>name==='Retry-After'?'90':'application/json'},json:async()=>({message:'Too many requests'})};};
    await assert.rejects(s.api.send(s.queue[0],s.owner),/request limit/);assert.equal(requests,1);
    assert.ok(s.stored.get('discount-sync:cooldown').data.until>=Date.now()+89000);
    await assert.rejects(s.api.send(s.queue[0],s.owner),/request limit/);assert.equal(requests,1);assert.equal(s.queue.length,1);
});

test('native encoded metadata preserves Unicode and special characters without HTML corruption',async()=>{
    const s=setup();s.c.navigator.onLine=true;s.c.offlineApp.networkState='online';s.c.offlineApp.connected=true;
    const record={...s.record,name:'Café & <promo>',form:{...s.record.form,name:'Café & <promo>'}};
    await s.observe({}, {getResponseHeader:name=>name==='X-Offline-User'?'11':'1'}, {url:'/discount?draw=1',dataType:'json'}, {data:[{offline_meta:Buffer.from(JSON.stringify(record)).toString('base64')}]});
    assert.equal(s.stored.get('discount-records:8').data.record.form.name,record.name);
});

test('fixed discount amounts sort numerically with formatted thousands',async()=>{
    const s=setup();await s.c.offlineStore.put('discount-records','8',{record:{...s.record,name:'Higher',form:{...s.record.form,discount_amount:'1,250.50'}}});
    await s.c.offlineStore.put('discount-records','9',{record:{...s.record,id:9,name:'Lower',form:{...s.record.form,discount_amount:'900.00'}}});
    const result=await s.api.read(['table'],{url:'/discount?draw=1&order[0][column]=4&order[0][dir]=asc'});assert.equal(result.data[0].name,'Lower');
});
