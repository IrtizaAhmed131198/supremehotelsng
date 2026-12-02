(function(){
    'use strict';
    const base=window.OfflineConfig?.baseUrl||new URL('./',document.baseURI).href,data=offlineStockAdjustmentsData;
    const page=()=>offlineDashboardPolicy.adjustmentRoute(location.href,base);
    const local=()=>!navigator.onLine||offlineApp.networkState==='offline'||(document.documentElement.dataset.offlineProductPage==='true'&&!offlineApp.connected);
    const cfg=async()=>(await offlineStore.get('workspace','templates'))?.data.stockAdjustments;
    const products=async()=>(await offlineStore.list('adjustment-products')).map(row=>row.data.record);
    const number=value=>window.__number_uf?__number_uf(value):Number(String(value??0).replace(/,/g,''));
    const notify=(message,error=false)=>window.toastr?.[error?'error':'success'](message);
    const lock=work=>{if(!navigator.locks)throw new Error('Safe offline saving requires browser locks.');return navigator.locks.request('innfusion-offline-sync',work);};
    const allowed=(config,id)=>config.allowedLocations==='all'||config.allowedLocations?.map(String).includes(String(id));
    async function save(form){
        const config=await cfg();if(!config?.permissions.create)throw new Error('Prepare an authorized stock adjustment form online first.');
        const values=offlinePos.parse(new URLSearchParams(new FormData(form)).toString());
        if(!values.location_id||!allowed(config,values.location_id))throw new Error('Select an assigned location.');
        if(!['normal','abnormal'].includes(values.adjustment_type))throw new Error('Select a valid adjustment type.');
        const lines=Object.values(values.products||{});if(!lines.length||lines.length>200)throw new Error('Add between 1 and 200 product lines.');
        const current=await data.state(),catalogue=await products(),needs=new Map(),display=[],pending=await offlineStore.pending();let total=0;
        const previous=form.dataset.offlineOperation&&current.operations.find(row=>row.id===form.dataset.offlineOperation);
        if(previous&&previous.attempts&&previous.errorCode!=='validation')throw new Error('This adjustment is awaiting server confirmation.');
        for(const line of lines){
            const product=catalogue.find(row=>String(row.variation_id)===String(line.variation_id)&&String(row.product_id)===String(line.product_id));
            if(!product?.locations?.[values.location_id])throw new Error('Prepare this product at the selected location online.');
            const quantity=number(line.quantity),price=number(line.unit_price);
            if(!Number.isFinite(quantity)||quantity<=0||quantity>999999999||!Number.isFinite(price)||price<0)throw new Error('Enter a valid positive quantity and non-negative price.');
            const baseUnit=Object.values(product.units||{}).find(unit=>Number(unit.multiplier)===1);
            if(baseUnit&&!Number(baseUnit.allow_decimal)&&!Number.isInteger(quantity))throw new Error('This unit requires a whole-number quantity.');
            needs.set(product.variation_id,(needs.get(product.variation_id)||0)+quantity);
            const reserved=pending.filter(row=>row.id!==previous?.id&&String(row.payload?.form?.location_id)===String(values.location_id)&&(row.type==='adjustment.create'||(row.type==='transfer.create'&&row.payload.form.status==='completed'))).reduce((sum,row)=>sum+Object.values(row.payload.form.products).filter(p=>String(p.variation_id)===String(line.variation_id)).reduce((n,p)=>n+number(p.quantity)*(row.type==='transfer.create'?Number(p.base_unit_multiplier||1):1),0),0);
            if(needs.get(product.variation_id)+reserved>Number(product.locations[values.location_id].stock)+0.000001)throw new Error('Downloaded stock is insufficient, including pending adjustments and transfers.');
            display.push({variation_id:product.variation_id,product_id:product.product_id,name:product.name+(product.type==='variable'?' - '+product.variation:'')+' ('+product.sub_sku+')',quantity,unit_price:price,subtotal:quantity*price});total+=quantity*price;
        }
        const recovered=number(values.total_amount_recovered||0);if(!Number.isFinite(recovered)||recovered<0||recovered>999999999)throw new Error('Enter a valid recovered amount.');
        values.final_total=total;delete values._token;
        const payload={entityId:previous?.payload.entityId||'local-'+crypto.randomUUID(),form:values,display:{lines:display,total_amount_recovered:recovered,location_name:form.querySelector('[name="location_id"] option:checked')?.textContent||''}};
        if(previous){previous.payload=payload;previous.status='pending';delete previous.error;delete previous.errorCode;await offlineStore.update(previous);return previous.id;}
        form.dataset.offlineOperation=await syncManager.enqueue('adjustment.create',payload,String(values.location_id));return form.dataset.offlineOperation;
    }
    async function remove(id){
        const config=await cfg(),current=await data.state(),record=current.get(id);
        if(!config?.permissions.delete)throw new Error('You do not have permission to delete stock adjustments.');
        if(!record||!allowed(config,record.location_id))throw new Error('This adjustment is unavailable at your assigned locations.');
        const previous=current.operations.find(row=>row.payload.entityId===String(id)||String(row.payload.targetId)===String(record.id));
        if(previous?.type==='adjustment.create'){if(previous.attempts&&previous.errorCode!=='validation')throw new Error('Confirm the previous save before deleting.');await offlineStore.update(previous,true);return;}
        if(previous)throw new Error('This adjustment already has a pending operation.');
        return syncManager.enqueue('adjustment.delete',{targetId:record.id,version:record.version},String(record.location_id));
    }
    function kind(settings){
        if(!page())return null;const app=new URL(base),url=new URL(settings.url.startsWith('/')&&!settings.url.startsWith(app.pathname)?settings.url.slice(1):settings.url,base);
        if(url.origin!==app.origin||!url.pathname.startsWith(app.pathname))return null;
        const path=url.pathname.slice(app.pathname.length),method=String(settings.type||settings.method||'GET').toUpperCase(),match=path.match(/^stock-adjustments\/(\d+|local-[a-f0-9-]+)$/);
        if(match&&['GET','DELETE'].includes(method))return[method==='DELETE'?'delete':'view',match[1]];
        if(path==='stock-adjustments'&&method==='GET')return['table'];if(path==='products/list'&&method==='GET')return['products'];if(path==='stock-adjustments/get_product_row'&&method==='POST')return['row'];return null;
    }
    async function read(type,settings){
        const config=await cfg();if(!config?.permissions.view)throw new Error('Prepare stock adjustment access online first.');const p=offlinePos.parameters(settings);
        if(type[0]==='delete'){await lock(()=>remove(type[1]));return{success:true,msg:'Stock adjustment deletion saved on this device.'};}
        const current=await data.state();
        if(type[0]==='view'){const record=current.get(type[1]);if(record&&!allowed(config,record.location_id))throw new Error('This location is not assigned.');return data.detail(record,config);}
        if(type[0]==='products'){
            const catalogue=await products();if(!catalogue.length)throw new Error('Adjustment products are not downloaded yet. Prepare this page online first.');const term=(p.get('term')||'').toLowerCase(),location=p.get('location_id');
            return catalogue.filter(row=>row.locations?.[location]&&allowed(config,location)&&[row.name,row.variation,row.sub_sku].some(value=>String(value||'').toLowerCase().includes(term))).slice(0,50).map(row=>({...row,name:data.escape(row.name),variation:data.escape(row.variation),sub_sku:data.escape(row.sub_sku),qty_available:row.locations[location].stock}));
        }
        if(type[0]==='row'){const product=(await products()).find(row=>String(row.variation_id)===p.get('variation_id')),row=product?.locations?.[p.get('location_id')]?.row;if(!row||!allowed(config,p.get('location_id')))throw new Error('This adjustment product row has not been prepared.');return row.replace(/987654321/g,()=>String(Number(p.get('row_index'))||0));}
        const rows=[...current.records.values()].filter(row=>allowed(config,row.location_id)),term=(p.get('search[value]')||'').toLowerCase();
        const filtered=rows.filter(row=>(!p.get('location_id')||String(row.location_id)===p.get('location_id'))&&(!p.get('start_date')||String(row.transaction_date).slice(0,10)>=p.get('start_date'))&&(!p.get('end_date')||String(row.transaction_date).slice(0,10)<=p.get('end_date'))&&(!term||[row.ref_no,row.location_name,row.additional_notes,config.types[row.adjustment_type]].some(value=>String(value||'').toLowerCase().includes(term))));
        filtered.sort((a,b)=>String(b.transaction_date).localeCompare(String(a.transaction_date)));const start=Number(p.get('start'))||0,length=Number(p.get('length'))||25;
        return{draw:Number(p.get('draw'))||1,recordsTotal:rows.length,recordsFiltered:filtered.length,data:filtered.slice(start,length<0?undefined:start+length).map(row=>{
            const url=data.escape(new URL('stock-adjustments/'+row.id,base).href),action='<button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary btn-modal" data-container=".view_modal" data-href="'+url+'"><i class="fa fa-eye"></i> View</button>'+(config.permissions.delete?' <button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-error delete_stock_adjustment" data-href="'+url+'"><i class="fa fa-trash"></i> Delete</button>':'');
            return{...row,action,transaction_date:data.escape(row.transaction_date),ref_no:data.escape(row.ref_no||'Pending sync'),location_name:data.escape(row.location_name),adjustment_type:data.escape((row.pending?'Pending sync · ':'')+(config.types[row.adjustment_type]||row.adjustment_type)),final_total:config.viewPrices?data.escape(row.final_total):'-',total_amount_recovered:config.viewPrices?data.escape(row.total_amount_recovered):'-',additional_notes:data.escape(row.additional_notes),added_by:data.escape(row.added_by||''),DT_RowId:String(row.id),DT_RowAttr:{'data-href':new URL('stock-adjustments/'+row.id,base).href}};
        })};
    }
    function submit(event){const form=event.target;if(form.id!=='stock_adjustment_form'||!page()||!local())return;event.preventDefault();event.stopImmediatePropagation();if(form.dataset.offlineSaving)return;form.dataset.offlineSaving='true';lock(()=>save(form)).then(()=>{window.onbeforeunload=null;notify('Stock adjustment saved on this device for synchronization.');location.assign(new URL('stock-adjustments',base).href);}).catch(error=>notify(error.message,true)).finally(()=>{delete form.dataset.offlineSaving;form.querySelectorAll('button').forEach(button=>button.removeAttribute('disabled'));});}
    document.addEventListener('submit',submit,true);
    if(window.jQuery){
        jQuery(document).on('submit','#stock_adjustment_form',submit);
        jQuery.ajaxTransport('+*',settings=>{const type=kind(settings);if(!type||(!local()&&!type[1]?.startsWith('local-')))return;let cancelled=false;return{send(headers,complete){read(type,settings).then(result=>{if(!cancelled)complete(200,'OK',typeof result==='string'?{text:result}:{json:result},'Content-Type: '+(typeof result==='string'?'text/html':'application/json'));}).catch(error=>{notify(error.message,true);if(!cancelled)complete(422,'Offline validation',{json:{success:false,msg:error.message}},'Content-Type: application/json');});},abort(){cancelled=true;}};});
        jQuery(async()=>{if(page()?.kind!=='view')return;try{jQuery('.view_modal').html(await read(['view',page().id],{url:location.href})).modal('show').one('hidden.bs.modal',()=>location.assign(new URL('stock-adjustments',base).href));}catch(error){notify(error.message,true);}});
    }
    async function send(item,owner){
        const payload=item.type==='adjustment.create'?{form:item.payload.form}:{targetId:item.payload.targetId,version:item.payload.version},controller=new AbortController(),timer=setTimeout(()=>controller.abort(),25000);let response,result;
        try{response=await fetch(new URL('offline/stock-adjustments/sync',base),{method:'POST',credentials:'same-origin',redirect:'error',cache:'no-store',signal:controller.signal,headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':offlineApp.csrfToken||'','X-Offline-User':owner.userId,'X-Offline-Business':owner.businessId},body:JSON.stringify({operationId:item.id,type:item.type,...payload})});result=response.headers.get('content-type')?.includes('application/json')?await response.json():{};}finally{clearTimeout(timer);}
        if((await offlineStore.identity()).scope!==owner.scope)throw new Error('The active account changed.');if(response.status===401){await offlineStore.lock();throw new Error('Sign in online again.');}
        if(!response.ok)return{accepted:false,conflict:[403,404,409,422].includes(response.status),errorCode:response.status===422?'validation':String(response.status),message:result.message||'Adjustment remains saved on this device.',errors:result.errors};
        if(!result.accepted||result.operationId!==item.id||!Number.isInteger(result.record?.id)||(item.type==='adjustment.delete'?result.record.id!==item.payload.targetId||!result.record.deleted:!/^[a-f0-9]{64}$/.test(result.record.version||'')))return{accepted:false,message:'A matching stock adjustment confirmation is required.'};
        await offlineStockTransfersData.applyStock(result,owner);
        if(result.record.deleted){await offlineStore.remove('adjustment-records',String(result.record.id),owner.scope);await offlineStore.put('adjustment-deletions',String(result.record.id),{id:result.record.id},'business',owner.scope);}else await offlineStore.put('adjustment-records',String(result.record.id),{record:result.record},'business',owner.scope);
        await offlineStore.put('adjustment-results',item.id,{...result,entityId:item.payload.entityId},'business',owner.scope);return result;
    }
    for(const type of ['adjustment.create','adjustment.delete'])syncManager.register(type,send);
    window.offlineStockAdjustments={save,remove,read,send,handlesForm:form=>Boolean(page()&&local()&&form.id==='stock_adjustment_form'),canRead:settings=>Boolean(kind(settings)&&(local()||kind(settings)[1]?.startsWith('local-')))};
})();
