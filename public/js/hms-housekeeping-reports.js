(function(){
    'use strict';
    const report=document.getElementById('report');if(!report)return;
    report.addEventListener('change',function(){
        const form=report.form;
        ['status','location_id','task_type'].forEach(name=>{if(form.elements[name])form.elements[name].value='';});
        if(form.elements.location_id)form.elements.location_id.disabled=report.value!=='supplies';
        if(form.elements.status)form.elements.status.disabled=true;
        form.requestSubmit();
    });
}());
