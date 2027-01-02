import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const context={window:{},messages:JSON.parse(fs.readFileSync(new URL('../../m6/lang/en.json',import.meta.url),'utf8'))};
vm.createContext(context);
vm.runInContext(fs.readFileSync(new URL('../../m6/web/resources.js',import.meta.url),'utf8'),context);
const view=context.window.ResourceView;
const now=1800000000000;
const market={state:'running',period:'1h',at:now-300000,current:'49000',observation_due:now+300000,sampled_at_ms:now};
assert.equal(view.freshness(market,now),'');
assert.equal(view.marketState(market,now),'running');
assert.equal(view.freshness({...market,observation_due:now-30001},now),context.messages['ops.observation_overdue']);
assert.equal(view.freshness({...market,observation_due:now-30000},now),'');
assert.equal(view.freshness({...market,sampled_at_ms:now-15001},now),'Stale snapshot');
assert.equal(view.freshness({...market,observation_due:null},now),'Stale');
assert.equal(view.freshness({...market,sampled_at_ms:null},now),'Stale');
assert.equal(view.freshness({...market,at:now+31000},now),'Unavailable');
assert.equal(view.freshness({...market,current:null},now),'Unavailable');
assert.equal(view.freshness({...market,disconnected:true},now),'Disconnected');
const failure={http_status:409,reason:'stale_model'};
assert.equal(view.marketState({...market,state:'paused',inference_error:failure},now),'Market paused · Intelligence model expired (HTTP 409)');
assert.equal(view.marketState({...market,inference_error:{http_status:403}},now),'Intelligence unavailable (HTTP 403)');
assert.equal(view.marketState({...market,state:'paused',at:now-3600000},now),'Market paused');
assert.equal(view.marketState({...market,disconnected:true,inference_error:failure},now),'Disconnected');
assert.equal(view.failure({...market,inference_error:null}),'');
assert.equal(view.freshness({state:'running',period:'1h',at:now-60001,current:'1'},now),'Delayed');
assert.equal(view.freshness({state:'running',period:'1h',at:now-150001,current:'1'},now),'Stale');
console.log('PASS 17 scheduled freshness, overdue, paused, disconnected and inference diagnostics checks');

for (const state of ['STOPPED','stopped','STOPPING','stopping']) {
    const stopped={state,current:null,period:null,at:null};
    assert.equal(view.marketState(stopped,now),state.toLowerCase()==='stopped'?'Stopped':'Stopping');
    assert.equal(view.freshness(stopped,now),'');
    assert.equal(view.marketState({...stopped,current:'1',at:now,warning:'old_warning'},now),state.toLowerCase()==='stopped'?'Stopped':'Stopping');
}
assert.equal(view.marketState({state:'ACTIVE',current:null,period:null,at:null},now),'Unavailable');
assert.equal(view.marketState({state:'STOPPED',disconnected:true},now),'Disconnected');
console.log('PASS stopped and stopping states remain visible without price or intelligence; active and disconnected diagnostics remain intact');
for (const key of ['paper_worker_failed','paper_worker_memory']) {
    assert.equal(view.marketState({state:'failed',current:null,worker_failure:key},now),context.messages['ops.'+key]);
}
console.log('PASS worker failures take precedence over missing prices');

const abstention={...market,warning:'knn_abstention'};
assert.equal(view.marketWarning(abstention),null);
assert.equal(view.marketState(abstention,now),'Hold · KNN abstained');
assert.equal(view.marketState({...abstention,observation_due:null},now),'Stale');
assert.equal(view.marketState({...abstention,inference_error:failure},now),'Intelligence model expired (HTTP 409)');
assert.equal(view.marketWarning({...market,warning:'signal_superseded'}),'signal_superseded');
const app=fs.readFileSync(new URL('../../m6/web/app.js',import.meta.url),'utf8');
vm.runInContext(app.slice(app.indexOf('    function issues('),app.indexOf('    function renderWarnings(')),context);
Object.assign(context,{ResourceView:view,snapshot:{warnings:[]},page:'dashboard',pair:()=>market.symbol,label:k=>k,now:()=>now});
const alerts=m=>context.issues([],[[{}, {...abstention,orders:[],...m}]]);
assert.equal(alerts({}).length,0);
assert.equal(alerts({state:'paused'})[0][1],'paused');
assert.equal(alerts({missed:true})[0][1],'observation_overdue');
assert.equal(alerts({warning:'signal_superseded'})[0][1],'signal_superseded');
console.log('PASS KNN abstention is informational and independent warnings stay visible');
