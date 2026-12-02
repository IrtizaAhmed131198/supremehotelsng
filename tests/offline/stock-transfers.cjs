const {test}=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),{webcrypto}=require('node:crypto');
function setup(){
    const stored=new Map(),queue=[],adapters=new Map(),owner={scope:'one',userId:'11',businessId:'1'};
    const config={permissions:{view:true,create:true,delete:true},allowedLocations:[1,2],viewPrices:true,statuses:{pending:'Pending',final:'Completed'},detail:'<span data-offline-transfer="ref_no"></span><span data-offline-transfer="location_from"></span><tbody data-offline-transfer-lines></tbody>'};
    stored.set('workspace:templates',{data:{stockTransfers:config}});
    const c={URL,URLSearchParams,FormData:class{constructor(form){this.form=form;}*[Symbol.iterator](){yield* this.form.entries;}},structuredClone,AbortController,setTimeout,clearTimeout,crypto:webcrypto,
        location:new URL('http://localhost/sub/stock-transfers/create'),navigator:{onLine:false,locks:{request:async(name,work)=>work()}},OfflineConfig:{baseUrl:'http://localhost/sub/'},offlineApp:{connected:false,networkState:'offline'},
        document:{baseURI:'http://localhost/sub/',readyState:'loading',documentElement:{dataset:{}},getElementById:()=>null,addEventListener(){}},addEventListener(){},
        offlineStore:{identity:async()=>owner,get:async(col,key)=>structuredClone(stored.get(col+':'+key)),list:async col=>[...stored.entries()].filter(([key])=>key.startsWith(col+':')).map(([,row])=>structuredClone(row)),pending:async()=>structuredClone(queue),
            put:async(col,key,data)=>stored.set(col+':'+key,{data:structuredClone(data)}),remove:async(col,key)=>stored.delete(col+':'+key),update:async(item,remove)=>{const i=queue.findIndex(row=>row.id===item.id);if(remove)queue.splice(i,1);else queue[i]=structuredClone(item);}},
        syncManager:{register:(type,send)=>adapters.set(type,send),enqueue:async(type,payload)=>{const id=webcrypto.randomUUID();queue.push({id,type,payload:structuredClone(payload),attempts:0,status:'pending'});return id;}}};
    c.window=c;vm.createContext(c);for(const file of ['offline-dashboard-policy.js','offline-pos-data.js','offline-pos.js','offline-stock-transfers-data.js','offline-stock-transfers.js'])vm.runInContext(fs.readFileSync('public/js/'+file,'utf8'),c);
    const product={id:7,variation_id:7,product_id:4,name:'<Tea>',variation:'DUMMY',sub_sku:'T-7',units:{1:{name:'Pieces',multiplier:1,allow_decimal:0}},locations:{1:{stock:10,row:'<tr>987654321</tr>'}}};
    stored.set('transfer-products:7',{data:{record:product}});
    const form={id:'stock_transfer_form',dataset:{},entries:Object.entries({location_id:'1',transfer_location_id:'2',transaction_date:'03/12/2026 10:00',status:'completed',shipping_charges:'1','products[0][product_id]':'4','products[0][variation_id]':'7','products[0][product_unit_id]':'1','products[0][quantity]':'2','products[0][unit_price]':'5'}),querySelector:selector=>({textContent:selector.includes('transfer_location_id')?'To':'From'})};
    return{c,api:c.offlineStockTransfers,data:c.offlineStockTransfersData,stored,queue,owner,config,form,product};
}
test('transfer routes and native product lookup are scoped, source stock and row indexes are retained',async()=>{
    const s=setup();assert.equal(s.api.canRead({url:'/products/list?term=tea&location_id=1'}),true);assert.equal(s.api.canRead({url:'https://other/products/list'}),false);
    const rows=await s.api.read(['products'],{url:'/products/list?term=tea&location_id=1'});assert.equal(rows.length,1);assert.equal(rows[0].qty_available,10);assert.equal(rows[0].name,'&lt;Tea&gt;');
    assert.equal(await s.api.read(['row'],{url:'/stock-adjustments/get_product_row?variation_id=7&location_id=1&row_index=3'}),'<tr>3</tr>');
    await assert.rejects(s.api.read(['row'],{url:'/stock-adjustments/get_product_row?variation_id=7&location_id=2'}),/not prepared/);
});
test('offline create retains a viewable local transfer and cancels an unsent delete without server writes',async()=>{
    const s=setup();await s.api.save(s.form);assert.equal(s.queue.length,1);const local=s.queue[0].payload.entityId;
    const record=(await s.data.state()).get(local);assert.equal(record.final_total,11);assert.equal(record.lines.length,1);assert.match(s.data.detail(record,s.config),/&lt;Tea&gt;/);
    await s.api.save(s.form);assert.equal(s.queue.length,1);await s.api.remove(local);assert.equal(s.queue.length,0);
});
test('pending transfers reserve source stock and uncertain creates cannot be changed or cancelled',async()=>{
    const s=setup();await s.api.save(s.form);const next={...s.form,dataset:{},entries:s.form.entries.map(([key,value])=>[key,key.endsWith('[quantity]')?'9':value])};
    await assert.rejects(s.api.save(next),/insufficient/);s.queue[0].attempts=1;
    await assert.rejects(s.api.save(s.form),/awaiting server/);await assert.rejects(s.api.remove(s.queue[0].payload.entityId),/Confirm the previous/);
});
test('existing deletes use the downloaded version; rejection restores the record',async()=>{
    const s=setup();s.stored.set('transfer-records:8',{data:{record:{id:8,location_id:1,transfer_location_id:2,version:'a'.repeat(64)}}});
    await s.api.remove('8');assert.equal(s.queue[0].payload.version,'a'.repeat(64));assert.equal((await s.data.state()).get('8'),undefined);
    s.queue[0].status='conflict';assert.equal((await s.data.state()).get('8').id,8);
});
test('sync requires matching confirmation and preserves local view links after server creation',async()=>{
    const s=setup();await s.api.save(s.form);const item=s.queue[0],entity=item.payload.entityId;
    s.c.fetch=async()=>({ok:true,status:200,headers:{get:()=> 'application/json'},json:async()=>({accepted:true,operationId:'wrong',record:{id:9,version:'b'.repeat(64)}})});
    assert.equal((await s.api.send(item,s.owner)).accepted,false);assert.equal(s.stored.has('transfer-records:9'),false);
    s.c.fetch=async()=>({ok:true,status:200,headers:{get:()=> 'application/json'},json:async()=>({accepted:true,operationId:item.id,record:{id:9,location_id:1,transfer_location_id:2,version:'b'.repeat(64)}})});
    assert.equal((await s.api.send(item,s.owner)).accepted,true);s.queue.length=0;assert.equal((await s.data.state()).get(entity).id,9);
});
test('server-confirmed stock updates the transfer catalogue and an older retry cannot overwrite it',async()=>{
    const s=setup();await s.api.save(s.form);const item=s.queue[0];s.product.locations[1].row='';s.stored.set('transfer-products:7',{data:{record:s.product}});
    let confirmedAt=2000,quantity=8;
    s.c.fetch=async()=>({ok:true,status:200,headers:{get:()=> 'application/json'},json:async()=>({accepted:true,operationId:item.id,record:{id:9,version:'b'.repeat(64)},confirmedAt,stock:[{variation_id:7,location_id:1,qty_available:quantity}]})});
    await s.api.send(item,s.owner);assert.equal(s.stored.get('transfer-products:7').data.record.locations[1].stock,8);
    confirmedAt=1000;quantity=10;await s.api.send(item,s.owner);assert.equal(s.stored.get('transfer-products:7').data.record.locations[1].stock,8);
});
