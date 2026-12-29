import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
let listener,sequence=0,timerId=0;
const timers=new Map(),sent=[];
const window={
    opener:null,addEventListener:(type,fn)=>{if(type==='message')listener=fn;},
    open:()=>({closed:false,postMessage:(message,origin)=>sent.push({message,origin})}),
};
const sandbox={window,location:{origin:'http://127.0.0.1:8765',hash:''},URL,URLSearchParams,
    crypto:{randomUUID:()=>'00000000-0000-4000-8000-'+String(++sequence).padStart(12,'0')},
    setTimeout:fn=>{timers.set(++timerId,fn);return timerId;},clearTimeout:id=>timers.delete(id),console};
vm.runInNewContext(readFileSync(new URL('../../m6/web/report-hub.js',import.meta.url),'utf8'),sandbox);
const hub=window.ReportHub;hub.init({active:()=>true},()=>{});
assert.throws(()=>hub.origin('http://192.168.7.1:8765/'),/HTTPS/);
assert.throws(()=>hub.origin('https://user:password@example.com/'),/origin/);
assert.throws(()=>hub.origin('https://example.com/?token=secret'),/origin/);
hub.add('http://127.0.0.1:8766/','101');
const peer=hub.entries()[0],tag='trademinator-scoped-reports-v1';
const event=(data,origin=peer.origin,source=peer.window)=>listener({data:{tag,nonce:peer.nonce,...data},origin,source});
await event({type:'ready',instance:{id:'source-1',name:'One'},identity:'101',version:1,context:{account:'a1'}},'https://hostile.example');
assert.equal(peer.status,'AWAITING_APPROVAL');
await event({type:'ready',instance:{id:'source-1',name:'One'},identity:'101',version:1,context:{account:'a1'}});
assert.equal(peer.status,'READY');
const timed=hub.readOne(peer,'overview');const timedCheck=assert.rejects(timed,/timeout/);
const request=peer.request;
timers.get(timerId)();await timedCheck;
assert.equal(peer.status,'TIMEOUT');
assert.equal(sent.filter(s=>s.message.type==='read').length,1,'Timeout does not retry');
await event({type:'result',request,status:'COMPLETED',result:{instance:{id:'source-1'},operator:'101',permission_version:1,report:'overview',data:{accounts:[]}}});
assert.equal(peer.status,'COMPLETED');assert.equal(peer.late,true);
const denied=hub.readOne(peer,'orders');const deniedCheck=assert.rejects(denied,/operator_denied/);
await event({type:'revoked'});await deniedCheck;
assert.equal(peer.status,'DENIED');assert.equal(peer.report,null);
await event({type:'result',request,status:'COMPLETED',result:{instance:{id:'source-1'},operator:'101',permission_version:1,report:'overview',data:{secret:'must not return'}}});
assert.equal(peer.report,null,'Revocation invalidates the outstanding request reference');
await event({type:'ready',instance:{id:'source-1',name:'One'},identity:'101',version:2,context:{}});
const stale=hub.readOne(peer,'orders');const staleCheck=assert.rejects(stale,/report_unavailable/);
await event({type:'result',request:peer.request,status:'COMPLETED',result:{instance:{id:'source-1'},operator:'101',permission_version:1,report:'orders',data:{}}});
await staleCheck;assert.equal(peer.report,null);
hub.add('http://127.0.0.1:8767/','101');
const second=hub.entries()[1];
await listener({origin:second.origin,source:second.window,data:{tag,nonce:second.nonce,type:'ready',identity:'101',version:1,instance:{id:'source-1',name:'Duplicate'}}});
assert.equal(second.status,'DENIED','Duplicate instance identity is not counted twice');
assert.ok(!JSON.stringify(sent).includes('password'));
peer.window.closed=true;
await assert.rejects(hub.readOne(peer,'overview'),/disconnected/);
assert.equal(peer.status,'OFFLINE');
hub.reset();assert.equal(hub.entries().length,0);
console.log('PASS Report hub origins, identities, timeout without retry, late results, revocation, stale versions, duplicate instances and offline state');
