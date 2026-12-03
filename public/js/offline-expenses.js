(function(){
    'use strict';
    const base=window.OfflineConfig?.baseUrl||new URL('./',document.baseURI).href,data=offlineExpensesData;
    const page=()=>offlineDashboardPolicy.expenseRoute(location.href,base)||offlineDashboardPolicy.expensePaymentRoute(location.href,base),local=()=>!navigator.onLine||offlineApp.networkState==='offline'||(document.documentElement.dataset.offlineProductPage==='true'&&!offlineApp.connected);
    const bundle=async()=>(await offlineStore.get('workspace','templates'))?.data;
    const notify=(text,error=false)=>window.toastr?.[error?'error':'success'](text);
    const lock=work=>{if(!navigator.locks)throw new Error('Safe offline saving requires browser locks.');return navigator.locks.request('innfusion-offline-sync',work);};
    const number=value=>window.__number_uf?__number_uf(value):Number(String(value??0).replace(/,/g,''));
    const allowed=(config,id)=>config.allowedLocations==='all'||config.allowedLocations?.map(String).includes(String(id));
    const dateValue=value=>{if(window.moment){const date=moment(value,[moment.ISO_8601,(window.moment_date_format||'DD/MM/YYYY')+' '+(window.moment_time_format||'HH:mm'),window.moment_date_format||'DD/MM/YYYY'],true);if(date.isValid())return date.format('YYYY-MM-DD HH:mm:ss');}return String(value||'');};
    async function seed(){const node=document.getElementById('offline_expense_record');if(!node)return;try{const record=JSON.parse(node.textContent);if(!(await offlineStore.pending()).some(row=>row.type.startsWith('expense.')&&String(row.payload.targetId)===String(record.id)))await offlineStore.put('expense-records',String(record.id),{record},'business');}catch{}}
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',seed,{once:true});else seed();
    async function save(form){
        const templates=await bundle(),config=templates?.expenses;if(!config)throw new Error('Prepare expense forms online first.');
        await seed();const current=await data.state(),id=page()?.id,record=id?current.get(id):null;
        if(id&&!record)throw new Error('This expense is unavailable.');
        const previous=current.operations.find(row=>row.id===form.dataset.offlineOperation||(id&&(row.payload.entityId===String(id)||String(row.payload.targetId)===String(record?.id))));
        if(previous?.type==='expense.payment')throw new Error('Synchronize the saved expense payments before editing this expense.');
        const creating=!record||String(record.id).startsWith('local-');if(!config.permissions[creating?'create':'update'])throw new Error('Your expense permission does not allow this save.');
        if(previous&&(previous.type==='expense.delete'||(previous.attempts&&previous.errorCode!=='validation')))throw new Error('The previous expense action is awaiting confirmation.');
        const fields=new FormData(form);for(const input of form.querySelectorAll('input[type="file"]')){if(input.files?.length)throw new Error('Upload documents while connected. Your expense form has been retained.');fields.delete(input.name);}
        let values=offlinePos.parse(new URLSearchParams(fields).toString());
        if(creating&&previous)values={...previous.payload.form,...values,is_recurring:values.is_recurring||0};
        const total=number(values.final_total);if(!Number.isFinite(total)||total<=0||total>999999999)throw new Error('Enter a positive expense amount.');
        if(!values.location_id||!allowed(config,values.location_id))throw new Error('Select an assigned location.');
        if(values.expense_sub_category_id&&!(config.categories||[]).some(row=>String(row.id)===String(values.expense_sub_category_id)&&String(row.parent_id)===String(values.expense_category_id)))throw new Error('Select a subcategory of the selected expense category.');
        let paid=creating?0:Number(record.amount_paid||0);const payments=[];
        for(const payment of Object.values(values.payment||{})){
            const amount=number(payment.amount);if(!Number.isFinite(amount)||amount<0)throw new Error('Enter valid payment amounts.');
            for(const field of ['card_number','card_security','card_month','card_year','card_holder_name'])if(payment[field])throw new Error('Card credentials cannot be stored offline.');
            if(payment.payment_id||Number(payment.is_return||0))throw new Error('Existing expense payments are managed separately.');
            if(amount>0){if(!creating)throw new Error('Existing expense payments are managed separately.');if(payment.method==='advance'||!config.methods?.[values.location_id]?.includes(payment.method))throw new Error('Select an available payment method.');paid+=amount;payments.push({amount,method:payment.method,paid_on:payment.paid_on||values.transaction_date});if(!payment.paid_on)payment.paid_on=values.transaction_date;}
        }
        if(paid>total+0.0001)throw new Error('Expense payments cannot exceed the expense amount.');
        if(!creating&&paid>0&&(String(values.location_id)!==String(record.location_id)||String(values.contact_id||'')!==String(record.contact_id||'')))throw new Error('Keep the original location and payee of a paid expense.');
        if(values.is_recurring&&values.is_recurring!=='0'&&(Number(values.recur_interval||0)<=0||!values.recur_interval_type))throw new Error('Complete the recurring expense interval.');
        delete values._token;
        const display={location_name:form.querySelector('[name="location_id"] option:checked')?.textContent||record?.location_name||'',category:form.querySelector('[name="expense_category_id"] option:checked')?.textContent||'',sub_category:form.querySelector('[name="expense_sub_category_id"] option:checked')?.textContent||'',
            expense_for_name:config.users?.[values.expense_for]||'',contact_name:config.contacts?.[values.contact_id]||'',tax:form.querySelector('[name="tax_id"] option:checked')?.textContent||'',final_total:total,amount_paid:paid,payment_status:'Pending sync',payments:creating?payments:record.payments,type:creating?(String(values.is_refund)==='1'?'expense_refund':'expense'):record.type};
        const payload={entityId:previous?.payload.entityId||'local-'+crypto.randomUUID(),targetId:creating?null:record.id,version:previous?.payload.version||record?.version||null,form:values,display};
        if(previous){previous.payload=payload;previous.status='pending';delete previous.error;delete previous.errorCode;delete previous.errors;await offlineStore.update(previous);return previous.id;}
        form.dataset.offlineOperation=await syncManager.enqueue(creating?'expense.create':'expense.update',payload,String(values.location_id));return form.dataset.offlineOperation;
    }
    async function savePayment(form){
        if(form.dataset.offlinePaymentSaved)return form.dataset.offlinePaymentSaved;
        const config=(await bundle())?.expenses;if(!config?.permissions.payment)throw new Error('You do not have permission to add expense payments.');
        const fields=new FormData(form);for(const input of form.querySelectorAll('input[type="file"]')){if(input.files?.length)throw new Error('Upload payment documents while connected. Your payment remains in this form.');fields.delete(input.name);}
        const values=offlinePos.parse(new URLSearchParams(fields).toString()),current=await data.state(),record=current.get(values.transaction_id);if(!record||!allowed(config,record.location_id))throw new Error('This expense is unavailable.');
        const previous=current.operations.find(row=>row.payload.entityId===String(record.id)||String(row.payload.targetId)===String(record.id));
        if(previous&&(previous.attempts&&previous.errorCode!=='validation'))throw new Error('Confirm the previous expense action before adding another payment.');
        if(previous&&!['expense.create','expense.payment'].includes(previous.type))throw new Error('Synchronize the saved expense changes before adding a payment.');
        const amount=number(values.amount),remaining=Number(record.final_total)-Number(record.amount_paid||0);if(!Number.isFinite(amount)||amount<=0||amount>remaining+0.0001)throw new Error('Enter a positive payment within the remaining expense balance.');
        if(values.method==='advance'||!config.methods?.[record.location_id]?.includes(values.method))throw new Error('Select an available payment method.');
        for(const field of ['card_number','card_security','card_month','card_year','card_holder_name'])if(values[field])throw new Error('Card credentials cannot be stored offline.');
        if(!values.paid_on)throw new Error('Select the payment date.');
        const payment=Object.fromEntries(Object.entries(values).filter(([key])=>['amount','method','account_id','paid_on','note','card_type','card_transaction_number','bank_account_number','cheque_number','denominations'].includes(key)||/^transaction_no_[1-7]$/.test(key))),display={amount,method:values.method,paid_on:values.paid_on,note:values.note||'',pending:true};
        if(previous?.type==='expense.create'){
            if(!config.permissions.create)throw new Error('Your create permission does not allow changing this unsent expense.');const payments=Object.values(previous.payload.form.payment||{}).filter(p=>number(p.amount)>0);if(payments.length>=30)throw new Error('Synchronize the saved payments first.');payments.push(payment);previous.payload.form.payment=payments;previous.payload.display.payments=[...(previous.payload.display.payments||[]),display];previous.payload.display.amount_paid=Number(record.amount_paid||0)+amount;
        }else if(previous){if(previous.payload.form.payment.length>=30)throw new Error('Synchronize the saved payments first.');previous.payload.form.payment.push(payment);previous.payload.payments.push(display);
        }else {form.dataset.offlinePaymentSaved=await syncManager.enqueue('expense.payment',{targetId:record.id,version:record.version,form:{payment:[payment]},payments:[display]},String(record.location_id));return form.dataset.offlinePaymentSaved;}
        previous.status='pending';delete previous.error;delete previous.errorCode;delete previous.errors;await offlineStore.update(previous);form.dataset.offlinePaymentSaved=previous.id;return previous.id;
    }
    async function remove(id){
        const config=(await bundle())?.expenses,current=await data.state(),record=current.get(id);if(!config?.permissions.delete)throw new Error('You do not have permission to delete expenses.');if(!record||!allowed(config,record.location_id))throw new Error('This expense is unavailable.');
        const previous=current.operations.find(row=>row.payload.entityId===String(id)||String(row.payload.targetId)===String(record.id));if(previous&&(previous.attempts&&previous.errorCode!=='validation'))throw new Error('Confirm the previous expense action before deleting.');
        if(previous?.type==='expense.create'){await offlineStore.update(previous,true);return;}
        if(previous){if(previous.type==='expense.delete')throw new Error('This expense already has a pending deletion.');previous.type='expense.delete';previous.payload={targetId:record.id,version:previous.payload.version};previous.status='pending';delete previous.error;delete previous.errorCode;await offlineStore.update(previous);return;}
        return syncManager.enqueue('expense.delete',{targetId:record.id,version:record.version},String(record.location_id));
    }
    function kind(settings){
        if(!page())return null;const app=new URL(base),url=new URL(settings.url.startsWith('/')&&!settings.url.startsWith(app.pathname)?settings.url.slice(1):settings.url,base);if(url.origin!==app.origin||!url.pathname.startsWith(app.pathname))return null;
        const path=url.pathname.slice(app.pathname.length),method=String(settings.type||settings.method||'GET').toUpperCase(),match=path.match(/^expenses\/(\d+|local-[a-f0-9-]+)$/);
        const payment=offlineDashboardPolicy.expensePaymentRoute(url.href,base);if(payment&&method==='GET')return[payment.kind,payment.id];
        if(match&&['GET','DELETE'].includes(method))return[method==='DELETE'?'delete':'view',match[1]];if(path==='expenses'&&method==='GET')return['table'];if(path==='get-expense-sub-categories')return['categories'];return null;
    }
    async function read(type,settings){
        const config=(await bundle())?.expenses;if(!config?.permissions.view)throw new Error('Prepare expense access online first.');const p=offlinePos.parameters(settings);
        if(type[0]==='delete'){await lock(()=>remove(type[1]));return{success:true,msg:'Expense deletion saved on this device.'};}
        const current=await data.state();if(type[0]==='view'){const record=current.get(type[1]);if(record&&!allowed(config,record.location_id))throw new Error('This location is not assigned.');return data.detail(record,config);}
        if(['payments','addPayment'].includes(type[0])){const record=current.get(type[1]);if(!record||!allowed(config,record.location_id))throw new Error('This expense is unavailable.');return type[0]==='payments'?data.detail(record,{...config,detail:config.paymentView}):{status:'due',view:data.payment(record,config)};}
        if(type[0]==='categories')return'<option value="">Please select</option>'+(config.categories||[]).filter(row=>String(row.parent_id)===p.get('cat_id')).map(row=>'<option value="'+Number(row.id)+'">'+data.escape(row.name)+'</option>').join('');
        const rows=[...current.records.values()].filter(row=>allowed(config,row.location_id)),term=(p.get('search[value]')||'').toLowerCase();
        const filtered=rows.filter(row=>['location_id','contact_id','expense_category_id','expense_sub_category_id','expense_for','payment_status'].every(key=>!p.get(key)||String(row[key]??'')===p.get(key))).filter(row=>{const date=dateValue(row.transaction_date).slice(0,10);return(!p.get('start_date')||date>=p.get('start_date'))&&(!p.get('end_date')||date<=p.get('end_date'));}).filter(row=>!term||[row.ref_no,row.category,row.contact_name,row.additional_notes,row.location_name].some(value=>String(value||'').toLowerCase().includes(term)));
        filtered.sort((a,b)=>dateValue(b.transaction_date).localeCompare(dateValue(a.transaction_date)));const start=Number(p.get('start'))||0,length=Number(p.get('length'))||25;
        return{draw:Number(p.get('draw'))||1,recordsTotal:rows.length,recordsFiltered:filtered.length,data:filtered.slice(start,length<0?undefined:start+length).map(row=>{
            const url=new URL('expenses/'+row.id,base).href,escape=data.escape;let action='<div class="btn-group"><button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline dropdown-toggle" data-toggle="dropdown">Actions <span class="caret"></span></button><ul class="dropdown-menu"><li><a class="btn-modal" data-container=".view_modal" href="'+escape(url)+'" data-href="'+escape(url)+'">View</a></li>';
            if(config.permissions.update||(row.pending&&String(row.id).startsWith('local-')&&config.permissions.create))action+='<li><a href="'+escape(url+'/edit')+'">Edit</a></li>';if(config.permissions.delete)action+='<li><a href="#" class="delete_expense" data-href="'+escape(url)+'">Delete</a></li>';
            if(config.permissions.payment&&Number(row.final_total)-Number(row.amount_paid||0)>0)action+='<li><a class="add_payment_modal" href="'+escape(new URL('payments/add_payment/'+row.id,base).href)+'">Add Payment</a></li>';
            action+='<li><a class="view_payment_modal" href="'+escape(new URL('payments/'+row.id,base).href)+'">View Payments</a></li></ul></div>';
            const sign=row.type==='expense_refund'?-1:1,currency=(value,css)=>'<span class="display_currency '+css+'" data-currency_symbol="true" data-orig-value="'+escape(value)+'">'+escape(value)+'</span>',status=row.pending?'Pending sync':row.payment_status;
            return{...row,action,transaction_date:escape(row.transaction_date),ref_no:escape(row.ref_no||'Pending sync'),location_name:escape(row.location_name),category:escape(row.category),sub_category:escape(row.sub_category),expense_for:escape(row.expense_for_name),contact_name:escape(row.contact_name),tax:escape(row.tax),additional_notes:escape(row.additional_notes),added_by:escape(row.added_by),payment_status:'<span class="payment-status" data-orig-value="'+escape(status)+'" data-status-name="'+escape(status)+'">'+escape(status)+'</span>',payment_due:currency(sign*(Number(row.final_total)-Number(row.amount_paid||0)),'payment_due'),final_total:currency(sign*Number(row.final_total),'final-total'),recur_details:row.is_recurring?'Recurring':'',DT_RowId:String(row.id)};
        })};
    }
    function submit(event){const form=event.target;if(!['add_expense_form','transaction_payment_add_form'].includes(form.id)||!page()||(!local()&&!page().id?.startsWith('local-')))return;event.preventDefault();event.stopImmediatePropagation();if(form.dataset.offlineSaving)return;form.dataset.offlineSaving='true';lock(()=>form.id==='transaction_payment_add_form'?savePayment(form):save(form)).then(()=>{window.onbeforeunload=null;notify('Expense saved on this device for synchronization.');location.assign(new URL('expenses',base).href);}).catch(error=>notify(error.message,true)).finally(()=>{delete form.dataset.offlineSaving;form.querySelectorAll('button').forEach(button=>button.removeAttribute('disabled'));});}
    document.addEventListener('submit',submit,true);
    if(window.jQuery){jQuery(document).on('submit','#add_expense_form',submit);jQuery.ajaxTransport('+*',settings=>{const type=kind(settings);if(!type||(!local()&&!type[1]?.startsWith('local-')))return;let cancelled=false;return{send(headers,complete){read(type,settings).then(result=>{if(!cancelled)complete(200,'OK',typeof result==='string'?{text:result}:{json:result},'Content-Type: '+(typeof result==='string'?'text/html':'application/json'));}).catch(error=>{notify(error.message,true);if(!cancelled)complete(422,'Offline validation',{json:{success:false,msg:error.message}},'Content-Type: application/json');});},abort(){cancelled=true;}};});
        jQuery(async()=>{const current=page();if(!['view','payments','addPayment'].includes(current?.kind))return;try{const result=await read([current.kind,current.id],{url:location.href}),modal=jQuery(current.kind==='view'?'.view_modal':'.payment_modal');modal.html(current.kind==='addPayment'?result.view:result).modal('show').one('hidden.bs.modal',()=>location.assign(new URL('expenses',base).href));window.__currency_convert_recursively?.(modal);if(current.kind==='addPayment'){modal.find('#paid_on').datetimepicker({format:moment_date_format+' '+moment_time_format,ignoreReadonly:true});modal.find('form').validate();window.set_default_payment_account?.();}}catch(error){notify(error.message,true);}});
    }
    async function send(item,owner){
        const payload=item.type==='expense.delete'?{targetId:item.payload.targetId,version:item.payload.version}:{form:item.payload.form,...(item.type!=='expense.create'?{targetId:item.payload.targetId,version:item.payload.version}:{})},controller=new AbortController(),timer=setTimeout(()=>controller.abort(),25000);let response,result;
        try{response=await fetch(new URL('offline/expenses/sync',base),{method:'POST',credentials:'same-origin',redirect:'error',cache:'no-store',signal:controller.signal,headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':offlineApp.csrfToken||'','X-Offline-User':owner.userId,'X-Offline-Business':owner.businessId},body:JSON.stringify({operationId:item.id,type:item.type,...payload})});result=response.headers.get('content-type')?.includes('application/json')?await response.json():{};}finally{clearTimeout(timer);}
        if((await offlineStore.identity()).scope!==owner.scope)throw new Error('The active account changed.');if(response.status===401){await offlineStore.lock();throw new Error('Sign in online again.');}
        if(!response.ok)return{accepted:false,conflict:[403,404,409,422].includes(response.status),errorCode:response.status===422?'validation':String(response.status),message:result.message||'Expense remains saved on this device.',errors:result.errors};
        if(!result.accepted||result.operationId!==item.id||!Number.isInteger(result.record?.id)||(item.payload.targetId&&result.record.id!==item.payload.targetId)||(item.type==='expense.delete'?!result.record.deleted:!/^[a-f0-9]{64}$/.test(result.record.version||'')))return{accepted:false,message:'A matching expense confirmation is required.'};
        if(result.record.deleted){await offlineStore.remove('expense-records',String(result.record.id),owner.scope);await offlineStore.put('expense-deletions',String(result.record.id),{id:result.record.id},'business',owner.scope);}else await offlineStore.put('expense-records',String(result.record.id),{record:result.record},'business',owner.scope);
        await offlineStore.put('expense-results',item.id,{...result,entityId:item.payload.entityId},'business',owner.scope);return result;
    }
    for(const type of ['expense.create','expense.update','expense.delete','expense.payment'])syncManager.register(type,send);
    window.offlineExpenses={save,savePayment,remove,read,send,handlesForm:form=>Boolean(page()&&(local()||page().id?.startsWith('local-'))&&['add_expense_form','transaction_payment_add_form'].includes(form.id)),canRead:settings=>Boolean(kind(settings)&&(local()||kind(settings)[1]?.startsWith('local-')))};
})();
