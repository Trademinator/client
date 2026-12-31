// Test the real loader with controlled transports, without a browser or exchange.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const source=name=>readFileSync(new URL('../../m6/web/'+name+'.js',import.meta.url),'utf8');
const pending=new Map();
const world=vm.createContext({window:{},document:{hidden:false,addEventListener(){}},
    rpc(command,args){
        assert.equal(command,'chart.read');
        const job={args};
        job.promise=new Promise((resolve,reject)=>Object.assign(job,{resolve,reject}));
        pending.set(args.part,job);
        return job.promise;
    }});
vm.runInContext(source('charts').replace('    const hide=','    window.View=View; const hide='),world);
const tick=()=>new Promise(resolve=>setImmediate(resolve));
const response=(price,preview=false)=>({period:'1h',period_ms:3600000,preview,stale:preview,
    source:preview?'Cache':'Fixture',candles:[[3600000,10,20,5,price,1]]});
function view(owner) {
    pending.clear();
    const label=()=>({textContent:'',classList:{toggle(){},add(){}}});
    return Object.assign(Object.create(world.window.View.prototype),{
        owner,visible:true,a:{mode:'live',id:'fixture'},m:{symbol:'ANY/PAIR'},
        settings(){},schedule(){},plot(){},readHistory(){},rows:[],history:[],
        overlay:{replaceChildren(){}},legend:{replaceChildren(){}},
        status:label(),progress:label(),caption:label(),note:label()
    });
}
const v=view(true),ready=v.fetch();
pending.get('preview').resolve(response(11,true));
await tick();
assert.equal(v.rows[0].close,11);
assert.match(v.status.textContent,/stale/i);
assert.match(v.progress.textContent,/Refreshing/);
pending.get('candles').resolve(response(12));
await ready;
assert.equal(v.rows[0].close,12);
assert.match(v.progress.textContent,/indicators/);
pending.get('indicators').resolve({owner:true,period:'1h',algorithm:'Example',indicators:[{name:'EMA',values:[]}]});
await tick();
assert.equal(v.ownerSeries[0].name,'EMA');
assert.equal(v.progress.textContent,'');
const normal=view(false),done=normal.fetch();
pending.get('candles').resolve(response(13));
await done;
pending.get('preview').resolve(response(10,true));
await tick();
assert.equal(normal.rows[0].close,13);
assert.equal(pending.has('indicators'),false);
const offline=view(true),loading=offline.fetch();
pending.get('preview').resolve(response(10,true));
await tick();
pending.get('candles').reject(Error('offline'));
await loading;
assert.equal(offline.rows[0].close,10);
assert.match(offline.status.textContent,/Stale/);
const changed=view(true),requested=changed.fetch();
pending.get('candles').resolve(response(14));
await requested;
pending.get('indicators').resolve({owner:true,period:'4h',algorithm:'wrong period',indicators:[]});
await tick();
assert.equal(changed.algorithm,null);
assert.equal(changed.rows[0].close,14);
const empty=view(true);
const daily={period:'1d',period_ms:86400000,candles:[],empty_reason:{exchange:'empty',server:'deferred'}};
empty.applyPage(daily,{},0);
assert.equal(empty.retryMs,15000);
assert.match(empty.status.textContent,/Server deferred/);
const retry=empty.fetch();
assert.equal(pending.get('candles').args.count,60);
pending.get('candles').resolve({...daily,candles:response(12).candles});
await retry;
assert.equal(empty.retryMs,0);
assert.equal(empty.rows[0].close,12);
pending.get('indicators').resolve({owner:true,period:'1d',indicators:[]});
await tick();
const blocked=view(false);
blocked.applyPage({...daily,empty_reason:{exchange:'empty',server:'HTTP 403'}},{},0);
assert.equal(blocked.retryMs,0);
const history=view(false);
history.applyPage({...response(10),historical_only:true,stale:true},{},0);
history.applyPage({...response(15),candles:[[7200000,10,20,5,15,1]]},{},0);
assert.equal(history.rows.length,1);
assert.equal(history.rows[0].time,7200);
const failed=view(false);
delete failed.plot;
failed.applyPage(response(12),{},0);
failed.updateStatus();
assert.match(failed.status.textContent,/Missing chart library/);
console.log('PASS Daily retry, access denial, historical isolation and persistent drawing failure');
const app=source('app');
const ctx=vm.createContext({window:{},performance,socket:{},active:true,setTimeout,
    requestFrame:async()=>({candles:[]})});
vm.runInContext(app.slice(app.indexOf('async function rpc('),app.indexOf('function requestFrame(')),ctx);
for(let i=0;i<102;i++)await ctx.rpc('chart.read',{part:'candles',account:'private'});
assert.equal(ctx.window.tmChartTimings.length,100);
assert.equal(ctx.window.tmChartTimings[0].frames,1);
assert.ok(!JSON.stringify(ctx.window.tmChartTimings).includes('private'));
console.log('PASS Preview, background refresh, slow owner overlays, late replies, outages and bounded timings');
