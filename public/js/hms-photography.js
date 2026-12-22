(() => {
    'use strict';
    const form=document.getElementById('photo-booking'); if(!form)return;
    const token=document.getElementById('quote_token'), save=document.getElementById('photo-save'), review=document.getElementById('photo-review');
    const feedback=document.getElementById('photo-feedback'), quote=document.getElementById('photo-quote');
    const contact=form.elements.contact_id, stay=form.elements.stay_id, visitor=form.elements.visitor_type;
    let revision=0, guestRevision=0, busy=false, submitting=false;
    const clear=()=>{revision++;token.value='';save.disabled=true;quote.hidden=true;};
    const message=text=>{feedback.textContent=text;};
    const json=async(url,options={})=>{
        const r=await fetch(url,{credentials:'same-origin',headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},...options});
        let result;try{result=await r.json();}catch{throw Error('Unable to load the response. Reload and try again.');}
        if(!r.ok)throw Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'Request failed.');
        return result;
    };
    const options=(select,items,label)=>{select.replaceChildren(new Option(label,''));items.forEach(item=>select.add(new Option(item.name || item.ref_no,item.id)));};
    const resetStay=()=>{options(stay,[],'No stay selected');stay.disabled=visitor.value!=='in_house';stay.required=!stay.disabled;};
    form.addEventListener('input',clear);form.addEventListener('change',clear);
    visitor.addEventListener('change',()=>{resetStay();loadStays();});
    async function loadStays(){
        const current=++guestRevision;resetStay();if(!contact.value || visitor.value!=='in_house')return;
        try{const url=new URL(form.dataset.guests,location.href);url.searchParams.set('contact_id',contact.value);const result=await json(url);
            if(current===guestRevision)options(stay,result.stays,'Select active checked-in stay');
        }catch(e){if(current===guestRevision)message(e.message);}
    }
    contact.addEventListener('change',loadStays);
    let searchRevision=0;
    document.getElementById('photo-find').addEventListener('click',async()=>{
        const current=++searchRevision;clear();guestRevision++;resetStay();contact.replaceChildren(new Option('Searching…',''));
        try{const url=new URL(form.dataset.guests,location.href);url.searchParams.set('q',document.getElementById('guest_search').value);const result=await json(url);
            if(current===searchRevision){options(contact,result.contacts,'Select customer');message(result.contacts.length ? 'Choose the customer from the results.' : 'No accessible customers found.');}
        }catch(e){if(current===searchRevision){options(contact,[],'Search and select customer');message(e.message);}}
    });
    review.addEventListener('click',async()=>{
        if(busy || submitting || !form.reportValidity())return;
        if(!form.querySelector('[name="venue_ids[]"]:checked')){message('Select at least one venue.');return;}
        clear();const current=revision;busy=true;review.disabled=true;message('Checking price and venue availability…');
        try{
            const result=await json(form.dataset.quote,{method:'POST',body:new FormData(form)});
            if(current!==revision){message('Booking details changed. Review the quote again.');return;}
            const s=result.snapshot;quote.replaceChildren();
            const heading=document.createElement('h3');heading.textContent=`Quoted total: ${s.currency.code} ${s.total}`;quote.append(heading);
            const summary=document.createElement('p');summary.textContent=`${s.minutes} minutes · Deposit within total: ${s.deposit} · ${s.approval_required ? 'Approval required' : 'Reservation'} · Payment pending`;quote.append(summary);
            for(const line of s.lines){const p=document.createElement('p');p.textContent=`${line.venue.name}: ${line.rate.name} · Base ${line.base} + extras ${line.extras} − guest waiver ${line.waiver} + service ${line.service} + tax ${line.tax} = ${line.total}`;quote.append(p);}
            token.value=result.token;save.disabled=false;quote.hidden=false;message('Quote ready. Review the charges before saving.');
        }catch(e){if(current===revision)message(e.message);}finally{busy=false;review.disabled=false;}
    });
    form.addEventListener('submit',event=>{
        if(submitting || !token.value){event.preventDefault();if(!submitting)message('Review the quote before saving.');return;}
        submitting=true;save.disabled=true;review.disabled=true;
    });
    resetStay();
})();
