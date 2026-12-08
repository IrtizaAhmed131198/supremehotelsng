// Real IndexedDB migration/session test. Uses a dedicated Chrome debug profile on port 9341.
const fs = require('node:fs'), http = require('node:http'), assert = require('node:assert/strict');
const base = 'http://localhost:9344/test/';
const server = http.createServer((request, response) => {
    response.setHeader('Cache-Control', 'no-store');
    if (request.url === '/test/offline-store.js') { response.setHeader('Content-Type', 'application/javascript'); return response.end(fs.readFileSync('public/js/offline-store.js')); }
    response.setHeader('Content-Type', 'text/html'); response.end('<html><body>Isolated offline storage test<script>window.OfflineConfig={baseUrl:' + JSON.stringify(base) + ',userId:"11",businessId:"1"};</script></body></html>');
});
(async () => {
    await new Promise(resolve => server.listen(9344, resolve));
    const target = await fetch('http://127.0.0.1:9341/json/new?about:blank', { method: 'PUT' }).then(r => r.json());
    const ws = new WebSocket(target.webSocketDebuggerUrl), pending = new Map(); let sequence = 0;
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    ws.onmessage = event => { const m = JSON.parse(event.data), p = pending.get(m.id); if (p) { pending.delete(m.id); m.error ? p.reject(Error(m.error.message)) : p.resolve(m.result); } };
    const send = (method, params = {}) => new Promise((resolve, reject) => { const id = ++sequence; pending.set(id, { resolve, reject }); ws.send(JSON.stringify({ id, method, params })); });
    const evaluate = async expression => {
        const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (r.exceptionDetails) throw Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text); return r.result.value;
    };
    try {
        await send('Storage.clearDataForOrigin', { origin: new URL(base).origin, storageTypes: 'all' });
        await send('Page.navigate', { url: base });
        for (let attempt = 0; attempt < 100; attempt++) { if (await evaluate('Boolean(window.OfflineConfig)').catch(() => false)) break; await new Promise(resolve => setTimeout(resolve, 50)); }
        const originalCount = await evaluate(`(async()=>{
            const scope=JSON.stringify(['1','11']), db=await new Promise((resolve,reject)=>{
                const r=indexedDB.open('innfusion-offline:/test/',1);
                r.onupgradeneeded=()=>{r.result.createObjectStore('meta',{keyPath:'id'});const s=r.result.createObjectStore('records',{keyPath:'id'});s.createIndex('scope','scope');const q=r.result.createObjectStore('queue',{keyPath:'id'});q.createIndex('scope','scope');};
                r.onsuccess=()=>resolve(r.result);r.onerror=()=>reject(r.error);
            });
            await new Promise((resolve,reject)=>{const tx=db.transaction(['meta','records','queue'],'readwrite');tx.oncomplete=resolve;tx.onerror=()=>reject(tx.error);
                tx.objectStore('meta').put({id:'active',scope,userId:'11',businessId:'1',expiresAt:Date.now()+3600000,verifiedAt:Date.now(),locked:false});
                const s=tx.objectStore('records');
                for(let i=0;i<200;i++)s.put({id:'page-'+i,scope,collection:'product-pages',locationId:'business',data:{html:'x'.repeat(20000)}});
                s.put({id:'product',scope,collection:'pos-products',locationId:'business',key:'1',data:{record:{id:1,name:'Tea'}}});
                s.put({id:'other-location',scope,collection:'pos-products',locationId:'2',key:'2',data:{record:{id:2,name:'Other location'}}});
                s.put({id:'foreign',scope:JSON.stringify(['2','22']),collection:'pos-products',locationId:'business',key:'3',data:{record:{id:3,name:'Foreign'}}});
                tx.objectStore('queue').put({id:'saved-sale',scope,locationId:'business',type:'pos.create',status:'pending',createdAt:Date.now(),payload:{form:{final_total:'10'}}});
            });
            const count=await new Promise(resolve=>{const r=db.transaction('records').objectStore('records').index('scope').getAll(scope);r.onsuccess=()=>resolve(r.result.length);});db.close();
            await new Promise((resolve,reject)=>{const script=document.createElement('script');script.src='offline-store.js';script.onload=resolve;script.onerror=reject;document.body.append(script);});
            return count;
        })()`);
        assert.equal(originalCount, 202);
        const migrated = await evaluate(`(async()=>{
            const db=await offlineStore.open();const reads=[];const getAll=IDBIndex.prototype.getAll;
            IDBIndex.prototype.getAll=function(...args){reads.push({store:this.objectStore.name,index:this.name});return getAll.apply(this,args);};
            const products=await offlineStore.list('pos-products'),other=await offlineStore.list('pos-products','2'),queue=await offlineStore.pending();
            return {version:db.version,products:products.map(x=>x.data.record.name),other:other.map(x=>x.data.record.name),queue:queue.map(x=>x.id),reads};
        })()`);
        assert.equal(migrated.version, 2); assert.deepEqual(migrated.products, ['Tea']); assert.deepEqual(migrated.other, ['Other location']); assert.deepEqual(migrated.queue, ['saved-sale']);
        assert.ok(migrated.reads.filter(x => x.store === 'records').every(x => x.index === 'scopeCollectionLocation'));
        const access = await evaluate(`(async()=>{
            const realNow=Date.now;let offset=0;Date.now=()=>realNow()+offset;
            const session=()=>({userId:'11',businessId:'1',expiresAt:null,persistentAccess:true,verifiedAt:Date.now()});
            await offlineStore.establish(session());offset=90*86400000;
            const persistent=await offlineStore.identity();await offlineStore.put('pos-products','new',{record:{id:9,name:'Saved after idle'}});
            const count=(await offlineStore.list('pos-products')).length;
            await offlineStore.lock();let locked=false;try{await offlineStore.identity();}catch(e){locked=true;}
            await offlineStore.establish(session());let foreign=false;try{await offlineStore.establish({...session(),businessId:'2'});}catch(e){foreign=true;}
            let unsigned=false;try{await offlineStore.establish({...session(),persistentAccess:false});}catch(e){unsigned=true;}
            await offlineStore.establish({...session(),persistentAccess:false,expiresAt:Date.now()+3600000});offset+=7200000;
            let expired=false;try{await offlineStore.identity();}catch(e){expired=true;}
            await offlineStore.establish(session());const queue=(await offlineStore.pending()).length;Date.now=realNow;
            return{persistent:persistent.persistentAccess,count,locked,foreign,unsigned,expired,queue};
        })()`);
        assert.deepEqual(access, { persistent: true, count: 2, locked: true, foreign: true, unsigned: true, expired: true, queue: 1 });
        console.log('PASS: v1→v2 migration preserves sales; indexed lookup reads 1 product instead of 202 account records; 90 idle days do not expire access; logout, account isolation and explicit finite expiry still work.');
    } finally { await send('Page.close').catch(() => {}); ws.close(); server.closeAllConnections(); server.close(); }
})().catch(error => { console.error(error.message); server.closeAllConnections(); server.close(); process.exitCode = 1; });
