(function(root){
    'use strict';
    const escape=value=>String(value??'').replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    async function state(){
        const records=new Map((await offlineStore.list('adjustment-records')).map(row=>[String(row.data.record.id),row.data.record]));
        for(const row of await offlineStore.list('adjustment-deletions'))records.delete(String(row.data.id));
        const operations=(await offlineStore.pending()).filter(row=>row.type.startsWith('adjustment.'));
        for(const item of operations){
            if(item.type==='adjustment.create')records.set(item.payload.entityId,{...item.payload.form,...item.payload.display,id:item.payload.entityId,pending:true});
            else if(item.status!=='conflict')records.delete(String(item.payload.targetId));
        }
        const aliases=new Map((await offlineStore.list('adjustment-results')).filter(row=>row.data.entityId&&!row.data.record?.deleted).map(row=>[row.data.entityId,String(row.data.record.id)]));
        return{records,operations,get:id=>records.get(String(id))||records.get(aliases.get(String(id)))};
    }
    function detail(record,config){
        if(!record)throw new Error('This stock adjustment is unavailable or deleted on this device.');
        if(record.detail_html&&!record.pending)return record.detail_html;
        if(!config.detail)throw new Error('Prepare stock adjustment views online first.');
        const values={...record,ref_no:record.ref_no||'Pending sync',adjustment_label:(record.pending?'Pending sync · ':'')+(config.types?.[record.adjustment_type]||record.adjustment_type)};
        let html=config.detail.replace(/<(span|strong|p)\b([^>]*data-offline-adjustment=["']([^"']+)["'][^>]*)>[\s\S]*?<\/\1>/gi,(tag,name,attrs,field)=>Object.hasOwn(values,field)?'<'+name+attrs+'>'+escape(values[field])+'</'+name+'>':tag);
        const priceClass=config.viewPrices?'':' class="show_price_with_permission no-print"';
        const lines=(record.lines||[]).map(line=>'<tr><td>'+escape(line.name)+'</td><td>'+escape(line.quantity)+'</td><td'+priceClass+'><span class="display_currency">'+escape(line.unit_price)+'</span></td><td'+priceClass+'><span class="display_currency">'+escape(line.subtotal)+'</span></td></tr>').join('');
        return html.replace(/(<tbody\b[^>]*data-offline-adjustment-lines[^>]*>)[\s\S]*?<\/tbody>/i,(match,open)=>open+lines+'</tbody>');
    }
    root.offlineStockAdjustmentsData={state,detail,escape};
})(globalThis);
