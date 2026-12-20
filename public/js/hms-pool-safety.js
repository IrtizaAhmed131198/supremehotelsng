(function(){
    'use strict';
    const rows=document.getElementById('pool-checklist-rows'),template=document.getElementById('pool-checklist-row'),add=document.getElementById('pool-add-check');
    if(!rows||!template||!add)return;
    let next=rows.children.length;
    add.addEventListener('click',function(){if(rows.children.length>=30)return;rows.insertAdjacentHTML('beforeend',template.innerHTML.replaceAll('__INDEX__',String(next++)));});
    rows.addEventListener('click',function(event){if(event.target.closest('.pool-remove-check')&&rows.children.length>1)event.target.closest('tr').remove();});
}());
