// Browser layout checks against generated, isolated SQLite fixtures. No hotel API writes.
const fs = require('node:fs'), assert = require('node:assert/strict');
(async () => {
    const target = await fetch('http://127.0.0.1:9358/json/new?about:blank', { method: 'PUT' }).then(r => r.json());
    const ws = new WebSocket(target.webSocketDebuggerUrl), pending = new Map(); let sequence = 0, loaded;
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    const send = (method, params = {}) => new Promise((resolve, reject) => { const id = ++sequence; pending.set(id, { resolve, reject }); ws.send(JSON.stringify({ id, method, params })); });
    ws.onmessage = event => { const data = JSON.parse(event.data); if (data.method === 'Page.loadEventFired') loaded?.(); if (data.id) { const p = pending.get(data.id); pending.delete(data.id); data.error ? p.reject(Error(data.error.message)) : p.resolve(data.result); } };
    const evaluate = async expression => { const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true }); if (r.exceptionDetails) throw Error(r.exceptionDetails.text); return r.result.value; };
    await send('Page.enable'); await send('Runtime.enable');
    const results = [];
    try {
        const pages = process.argv.includes('--photography')
            ? ['photo-index','photo-calendar','photo-create','photo-show','photo-settings-category','photo-settings-venue','photo-settings-rate','photo-settings-exemption','photo-approval','photo-paid','photo-receipt','photo-permit','photo-permits','photo-verify','photo-sessions','photo-amend','photo-incidents','photo-reports','photo-refund','photo-active','photo-exited'].flatMap(page=>[[page,1440,1100,false],[page,390,844,true]])
            : process.argv.includes('--housekeeping')
            ? ['reports','hk-settings'].flatMap(page=>[[page,1440,1100,false],[page,390,844,true]])
            : process.argv.includes('--pool')
            ? ['pool-index','pool-settings','pool-create','pool-show','pool-reception','pool-receipt','pool-safety','pool-reports'].flatMap(page => [[page,1440,1100,false],[page,390,844,true]])
            : [['reports',1440,1100,false], ['dashboard',1440,1100,false], ['mobile-room',390,844,true], ['labels',1200,1000,false]];
        for (const [page, width, height, mobile] of pages) {
            await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile });
            const ready = new Promise(resolve => { loaded = resolve; });
            await send('Page.navigate', { url: `http://127.0.0.1:9357/${page}.html` });
            let timer; try { await Promise.race([ready, new Promise((_,reject)=>{timer=setTimeout(()=>reject(Error('Fixture load timeout')),10000);})]); } finally { clearTimeout(timer); }
            await evaluate('document.fonts.ready.then(()=>true)');
            const layout = await evaluate('({width:innerWidth,documentWidth:document.documentElement.scrollWidth,buttonCount:document.querySelectorAll("button").length,heading:document.querySelector("h1")?.textContent})');
            if (layout.width !== width || layout.documentWidth > width + 1) {
                const overflow = await evaluate('Array.from(document.querySelectorAll("body *")).filter(e=>e.scrollWidth>e.clientWidth+5).slice(0,12).map(e=>({tag:e.tagName,class:e.className,width:e.getBoundingClientRect().width,client:e.clientWidth,scroll:e.scrollWidth,overflow:getComputedStyle(e).overflowX,text:e.textContent.trim().slice(0,70)}))');
                throw Error(`${page} overflows: ${JSON.stringify({layout,overflow})}`);
            }
            if (page === 'mobile-room') { assert.ok(await evaluate('Array.from(document.querySelectorAll("button")).some(b=>b.textContent.includes("Accept Task")&&b.getBoundingClientRect().height>=44)')); }
            if (page === 'labels') assert.ok(await evaluate('Array.from(document.images).some(i=>i.complete&&i.naturalWidth>0&&i.src.startsWith("data:image/png;base64,"))'));
            if(page==='reports' && process.argv.includes('--housekeeping'))assert.ok(await evaluate(`(()=>{
                const report=document.getElementById('report'),form=report.form;let called=0;const original=report.value,originalStatusDisabled=form.elements.status.disabled,originalLocationDisabled=form.elements.location_id.disabled;
                form.requestSubmit=()=>called++;
                report.value='supplies';report.dispatchEvent(new Event('change'));
                const supply=!form.elements.location_id.disabled && !form.elements.status.value && !form.elements.task_type.value;
                report.value='performance';report.dispatchEvent(new Event('change'));
                const valid=supply&&form.elements.location_id.disabled&&form.elements.status.disabled&&called===2;
                report.value=original;form.elements.status.disabled=originalStatusDisabled;form.elements.location_id.disabled=originalLocationDisabled;return valid;
            })()`),'Report switch failed to clear incompatible filters');
            if(page==='hk-settings')assert.ok(await evaluate('Array.from(document.querySelectorAll("form")).every(f=>f.querySelector("[name=reason][required]"))'));
            if(page==='pool-safety')assert.ok(await evaluate(`(()=>{
                const rows=document.getElementById('pool-checklist-rows'),before=rows.children.length;
                document.getElementById('pool-add-check').click();if(rows.children.length!==before+1)return false;
                rows.lastElementChild.querySelector('.pool-remove-check').click();
                const reading=document.querySelector('input[name="answers[item_0]"]');reading.value='5';
                return rows.children.length===before&&reading.checkValidity()&&!reading.hasAttribute('max');
            })()`),'Checklist add/remove or out-of-range reading capture failed');
            if (page === 'pool-create') {
                assert.ok(await evaluate(`(async()=>{
                    const form=document.getElementById('pool-booking'),save=document.getElementById('pool-save');
                    if(!save.disabled)return false;
                    window.fetch=async(url,config)=>({ok:true,json:async()=>String(url).includes('guests')
                        ? {contacts:[{id:1,name:'Browser fixture guest'}],stays:[]}
                        : {token:'a'.repeat(64),snapshot:{currency:{code:'NGN'},base:'250.0000',service:'12.5000',tax_amount:'26.2500',total:'288.7500'},available:{remaining:10}}});
                    document.getElementById('pool-find').click();await new Promise(r=>setTimeout(r,0));
                    const guest=document.getElementById('contact_id');guest.value='1';guest.dispatchEvent(new Event('change',{bubbles:true}));
                    document.getElementById('visitor_type').value='external';document.getElementById('visitor_type').dispatchEvent(new Event('change',{bubbles:true}));
                    form.elements.adults.value='2';form.elements.children.value='1';form.elements.source.value='Browser fixture';form.elements.policy_ack.checked=true;
                    document.getElementById('pool-quote').click();await new Promise(r=>setTimeout(r,0));
                    const quoted=!save.disabled&&document.getElementById('pool-result').textContent.includes('288.7500')&&form.elements.quote_token.value.length===64;
                    form.elements.children.value='2';form.elements.children.dispatchEvent(new Event('input',{bubbles:true}));
                    return quoted&&save.disabled&&!form.elements.quote_token.value;
                })()`), 'Pool quote/search flow or stale quote invalidation failed');
                if(mobile)assert.ok(await evaluate('document.getElementById("pool-quote").getBoundingClientRect().height>=44'));
            }
            if(page==='photo-create')assert.ok(await evaluate(`(async()=>{
                const form=document.getElementById('photo-booking'),save=document.getElementById('photo-save'),token=form.elements.quote_token;
                if(!save.disabled)return false;
                let resolveQuote;
                window.fetch=async(url,config)=>String(url).includes('guests')
                    ? {ok:true,json:async()=>({contacts:[{id:1,name:'Browser fixture guest'}],stays:[]})}
                    : new Promise(resolve=>{resolveQuote=()=>resolve({ok:true,json:async()=>({token:'a'.repeat(64),snapshot:{currency:{code:'NGN'},total:'150.1500',deposit:'50.0000',minutes:60,approval_required:false,lines:[{venue:{name:'Garden'},rate:{name:'Standard mobile'},base:'100',extras:'30',waiver:'0',service:'6.5',tax:'13.65',total:'150.1500'}]}})});});
                document.getElementById('photo-find').click();await new Promise(r=>setTimeout(r,0));
                form.elements.contact_id.value='1';form.elements.contact_id.dispatchEvent(new Event('change',{bubbles:true}));
                form.elements.category_id.selectedIndex=1;form.elements.activity.value='Family photographs';
                form.elements.starts_at.value='2026-12-21T10:00';form.elements.ends_at.value='2026-12-21T11:00';
                form.elements.people.value='2';form.elements.crew.value='1';form.elements.policy_ack.checked=true;
                form.querySelector('[name="venue_ids[]"]').checked=true;
                document.getElementById('photo-review').click();resolveQuote();await new Promise(r=>setTimeout(r,0));
                if(save.disabled || !token.value || !document.getElementById('photo-quote').textContent.includes('150.1500'))return false;
                form.elements.people.value='3';form.elements.people.dispatchEvent(new Event('input',{bubbles:true}));
                if(!save.disabled || token.value)return false;
                document.getElementById('photo-review').click();form.elements.people.value='4';form.elements.people.dispatchEvent(new Event('input',{bubbles:true}));
                resolveQuote();await new Promise(r=>setTimeout(r,0));
                return save.disabled&&!token.value&&document.getElementById('photo-feedback').textContent.includes('changed');
            })()`),'Photography quote flow, stale quote invalidation or in-flight edit handling failed');
            if(['photo-approval','photo-paid'].includes(page))assert.ok(await evaluate(`(()=>{
                const forms=Array.from(document.querySelectorAll('.photo-action form'));
                if(!forms.length || !forms.every(f=>f.method==='post' && f.querySelector('[name=operation_id]').value && f.querySelector('[name=version]').value && f.querySelector('[name=reason][required]')))return false;
                let submits=0;const f=forms[0];f.parentElement.open=true;f.addEventListener('submit',e=>{e.preventDefault();submits++;});
                f.querySelector('button').click();if(submits!==0)return false;
                f.elements.reason.value='Browser fixture only';f.querySelector('button').click();return submits===1;
            })()`),'Photography action forms must respond, require a reason and retain a retry key');
            if(['photo-permit','photo-receipt','photo-refund'].includes(page))assert.ok(await evaluate(`(()=>{let prints=0;window.print=()=>prints++;document.querySelector('.photo-print').click();return prints===1;})()`),'Print button did not invoke printing');
            if(page==='photo-amend')assert.ok(await evaluate(`(()=>{const f=document.querySelector('form');let calls=0;f.addEventListener('submit',e=>{e.preventDefault();calls++;});f.elements.ends_at.value='2026-12-21T12:00';f.querySelector('button').click();return calls===1&&f.elements.kind.value==='extend';})()`),'Amendment preview form did not respond');
            if(['photo-active','photo-exited'].includes(page))assert.ok(await evaluate(`(()=>{
                const action=${JSON.stringify(page==='photo-active'?'check_out':'collect')},hidden=Array.from(document.querySelectorAll('input[name=action]')).find(e=>e.value===action),f=hidden?.form;if(!f)return false;
                f.parentElement.open=true;let submits=0;f.addEventListener('submit',e=>{e.preventDefault();submits++;});f.elements.reason.value='Read-only browser fixture';
                if(action==='collect'){if(!f.elements.fee_id.value)return false;f.elements.amount.value='19.25';f.elements.method.value='cash';}
                f.querySelector('button').click();return submits===1;
            })()`),'Actual-exit or additional-charge collection button did not respond');
            const capture = await send('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(`storage/app/housekeeping-browser/${page}${(process.argv.includes('--pool')||process.argv.includes('--housekeeping')||process.argv.includes('--photography')) && mobile ? '-mobile' : ''}.png`, Buffer.from(capture.data,'base64'));
            results.push({ page, ...layout });
        }
        process.stdout.write(JSON.stringify(results,null,2)+'\n');
    } finally { await send('Page.close'); ws.close(); }
})().catch(error => { process.stderr.write(error.stack+'\n'); process.exitCode=1; });
