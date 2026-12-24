// Read-only local HTTP verification of the isolated presentation tenant.
const fs=require('node:fs');
(async()=>{
    const manifest=JSON.parse(fs.readFileSync('storage/app/hms-presentation-demo-manifest.json','utf8'));
    const {accounts}=JSON.parse(fs.readFileSync('storage/app/hms-presentation-demo-credentials.json','utf8'));
    const date=manifest.presentation_date, photoId=manifest.photo_bookings.at(-1).id;
    const base=process.argv.includes('--laragon') ? 'http://localhost/supremehotelsng/public' : 'http://127.0.0.1:9360';
    const tests={
        'demo.hotel.manager':[['/hms/dashboard',200],['/hms/room_status',200],['/hms/housekeeping/dashboard',200],['/hms/housekeeping/tasks',200],['/hms/housekeeping/inspections',200],['/hms/pool?date='+date,200],['/hms/pool/settings',200],['/hms/pool/reception?date='+date,200],['/hms/pool/safety',200],['/hms/pool/reports',200],['/hms/photography?date='+date,200],['/hms/photography/settings',200],['/hms/photography/bookings/'+photoId,200],['/hms/photography/permits',200],['/hms/photography/reports',200]],
        'demo.hotel.cleaner':[['/hms/housekeeping/my-tasks',200],['/hms/housekeeping/settings',403],['/hms/bookings',403]],
        'demo.hotel.cashier':[['/hms/pool?date='+date,200],['/hms/photography?date='+date,200],['/hms/photography/bookings/'+photoId,200],['/hms/photography/settings',403]],
        'demo.hotel.security':[['/hms/photography/verify',200],['/hms/photography/settings',403],['/hms/bookings',403],['/hms/pool',403]]
    };
    const results=[];
    for(const account of accounts){
        const jar=new Map();
        const request=async(path,opts={})=>{
            const response=await fetch(base+path,{...opts,redirect:'manual',headers:{...opts.headers,Cookie:[...jar].map(([k,v])=>k+'='+v).join('; ')}});
            for(const cookie of response.headers.getSetCookie()){
                const token=cookie.split(';')[0],index=token.indexOf('=');jar.set(token.slice(0,index),token.slice(index+1));
            }
            return response;
        };
        const login=await request('/login'),html=await login.text(),match=html.match(/name="_token"[^>]*value="([^"]+)"/);
        if(!match)throw Error('Login form unavailable: '+login.status);
        const loginResult=await request('/login',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({_token:match[1],username:account.username,password:account.password})});
        if(![302,303].includes(loginResult.status))throw Error('Login failed for '+account.username+': '+loginResult.status);
        for(const [path,expected] of tests[account.username]){
            const page=await request(path),body=await page.text();
            results.push({base,user:account.username,path,status:page.status,expected});
            if(page.status!==expected){fs.writeFileSync('storage/app/hms-demo-page-error.html',body);throw Error(account.username+' '+path+': expected '+expected+', got '+page.status);}
        }
    }
    fs.writeFileSync('storage/app/hms-presentation-demo-verification.json',JSON.stringify(results,null,2));
    console.log(JSON.stringify({checks:results.length,allPassed:true,scope:'New demo accounts; only read-only pages requested after login; no operational forms submitted'}));
})().catch(error=>{console.error(error.message);process.exitCode=1});
