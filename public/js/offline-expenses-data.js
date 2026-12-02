(function(root){
    'use strict';
    const escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    async function state(){
        const records=new Map((await offlineStore.list('expense-records')).map(row=>[String(row.data.record.id),row.data.record]));
        for(const row of await offlineStore.list('expense-deletions'))records.delete(String(row.data.id));
        const results=await offlineStore.list('expense-results'),confirmed=new Set(results.filter(row=>row.data.accepted).map(row=>row.data.operationId));
        const operations=(await offlineStore.pending()).filter(row=>row.type.startsWith('expense.')&&!confirmed.has(row.id));
        for(const row of operations){const id=row.type==='expense.create'?row.payload.entityId:String(row.payload.targetId);if(row.type==='expense.delete'){if(row.status!=='conflict')records.delete(id);}else if(row.type==='expense.payment'){
            const record=records.get(id);if(record){const payments=row.payload.payments||[];records.set(id,{...record,amount_paid:Number(record.amount_paid||0)+payments.reduce((sum,p)=>sum+Number(p.amount),0),payments:[...(record.payments||[]),...payments.map(p=>({...p,pending:true}))],pending:true,pending_payment:true});}
        }else records.set(id,{...records.get(id),...row.payload.form,...row.payload.display,id:row.type==='expense.create'?id:row.payload.targetId,form:row.payload.form,pending:true});}
        const aliases=new Map(results.filter(row=>row.data.entityId&&!row.data.record?.deleted).map(row=>[row.data.entityId,String(row.data.record.id)]));
        return{records,operations,get:id=>records.get(String(id))||records.get(aliases.get(String(id)))};
    }
    function detail(record,config){
        if(!record)throw new Error('This expense is unavailable or deleted on this device.');
        const values={...record,ref_no:record.ref_no||'Pending sync',payment_status:record.pending?'Pending sync':record.payment_status,payment_due:Number(record.final_total)-Number(record.amount_paid||0),type_label:record.type==='expense_refund'?'Expense refund':'Expense'};
        const html=config.detail.replace(/<span\b([^>]*data-offline-expense=["']([^"']+)["'][^>]*)>[\s\S]*?<\/span>/gi,(tag,attrs,field)=>'<span'+attrs+'>'+escape(values[field]??'')+'</span>');
        const rows=(record.payments||[]).map(row=>'<tr><td>'+escape(config.paymentLabels?.[row.method]||row.method)+(row.pending?'<br><small>Pending sync</small>':'')+(row.payment_ref_no?'<br><small>'+escape(row.payment_ref_no)+'</small>':'')+(row.note?'<br>'+escape(row.note):'')+'</td><td><span class="display_currency" data-currency_symbol="true">'+escape(row.amount)+'</span></td><td>'+escape(row.paid_on||'')+'</td></tr>').join('');
        return html.replace(/(<tbody\b[^>]*data-offline-expense-payments[^>]*>)[\s\S]*?<\/tbody>/i,(match,open)=>open+rows+'</tbody>');
    }
    function edit(record,config,bundle,base){
        if(!record)throw new Error('This expense is not downloaded.');
        let html=config.edit||(record.pending?bundle.pages['expenses/create']:null);if(!html)throw new Error('Prepare the expense edit form online first.');
        const values={...record.form,is_recurring:record.form.is_recurring||0};
        const categories=Object.fromEntries((config.categories||[]).filter(row=>String(row.parent_id)===String(values.expense_category_id)).map(row=>[row.id,row.name]));
        html=offlineWorkspaceRender.options(html,{expense_sub_category_id:categories});
        html=offlineWorkspaceRender.fill(html,values);
        return html.replace(/987654321/g,()=>escape(record.id));
    }
    function payment(record,config){
        if(!record)throw new Error('This expense is unavailable.');if(!config.permissions.payment||!config.payment)throw new Error('Prepare expense payment access online first.');
        const remaining=Number(record.final_total)-Number(record.amount_paid||0);if(remaining<=0)throw new Error('This expense is already paid.');
        const methods=Object.fromEntries((config.methods?.[record.location_id]||[]).map(key=>[key,config.paymentLabels?.[key]||key]));if(!Object.keys(methods).length)throw new Error('No payment methods are prepared for this location.');
        const amount=root.__number_f?root.__number_f(remaining):String(remaining),paid_on=root.moment?root.moment().format((root.moment_date_format||'DD/MM/YYYY')+' '+(root.moment_time_format||'HH:mm')):record.form?.transaction_date||record.transaction_date;
        let html=offlineWorkspaceRender.options(config.payment,{method:methods});html=offlineWorkspaceRender.fill(html,{transaction_id:record.id,amount,paid_on,method:methods.cash?'cash':Object.keys(methods)[0]});
        html=detail({...record,payments:[]},{...config,detail:html});
        const defaults=config.paymentDefaults?.[record.location_id];if(defaults)html=html.replace(/(<form\b[^>]*>)/i,(match)=>match+'<input type="hidden" id="default_payment_accounts" value="'+escape(typeof defaults==='string'?defaults:JSON.stringify(defaults))+'">');
        return html;
    }
    root.offlineExpensesData={state,detail,edit,payment,escape};
})(globalThis);
