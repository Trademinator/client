// Synthetic DOM checks; no credentials, daemon, or exchange traffic.
import {Window} from 'happy-dom';
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';
const source=f=>readFileSync(new URL('../../m6/web/'+f,import.meta.url),'utf8');
const w=new Window({url:'http://localhost/'});
w.document.body.innerHTML='<main></main>';w.active=true;
w.Option=function(text,value){const o=w.document.createElement('option');o.textContent=text;o.value=value;o.selected=value==='';return o;};
w.messages=JSON.parse(readFileSync(new URL('../../m6/lang/en.json',import.meta.url),'utf8'));
w.ResizeObserver=class {observe(){} disconnect(){}};
const accounts=[{id:'a',simulation:'a1',mode:'paper',exchange:'kraken'},{id:'b',simulation:'b1',mode:'paper',exchange:'kraken'},
    {id:'c',simulation:'c1',mode:'paper',exchange:'bitso'},{id:'d',simulation:'d1',mode:'paper',exchange:'kraken'}];
const base=Date.now()-100000;
const records=Object.fromEntries(accounts.map((a,j)=>[a.id,Array.from({length:35},(_,i)=>({account:a.id,simulation:a.simulation,mode:a.mode,exchange:a.exchange,
    id:String(i),symbol:'ETH/USD',created_ms:base+i*100+j,side:'buy',role:'main',status:'cancelled',price:'100',filled:'0',quantity:'1',remaining:'1',events:[],fills:[]}))]));
records.b[30]={...records.b[30],side:'sell',status:'filled',filled:'1',remaining:'0',fills:[{id:'sale',quantity:'1',price:'100',time_ms:base+3001,cost:'98',profit:'2',fees:[],matches:[
    {lot_id:'buy-one',quantity:'0.5',cost:'49',profit:'1',remaining:'0'},
    {lot_id:'buy-two',quantity:'0.5',cost:'49',profit:'1',remaining:'0'}]}]};
Object.defineProperty(w.HTMLElement.prototype,'clientWidth',{get(){return 700}});
records.d=[];let inFlight=0,maxInFlight=0;
const requests=[];let release,hold=false,fail=false,holdNext=false,releaseNext;
w.rpc=async(command,args)=>{
    inFlight++;maxInFlight=Math.max(maxInFlight,inFlight);try {
    requests.push({...args});assert.equal(command,'orders.history');
    if(hold && args.account==='a') await new Promise(r=>release=r);
    if(holdNext && Number(args.cursor??0)>=20) await new Promise(r=>releaseNext=r);
    if(fail && Number(args.cursor??0)>=20) throw Error('Synthetic failure');
    let rows=records[args.account].filter(o=>(!args.order || o.id===args.order) && (!args.search || o.id.includes(args.search)) &&
        (!args.side || o.side===args.side) && (!args.state || o.status===args.state) &&
        (!args.from || o.created_ms>=Number(args.from)) && (!args.to || o.created_ms<Number(args.to)));
    rows.sort((a,b)=>b.created_ms-a.created_ms);
    if(args.view==='list') {
        const offset=Number(args.cursor??0),count=args.count;
        await new Promise(r=>setTimeout(r,5));
        return {orders:rows.slice(offset,offset+count).map(({events,fills,...o})=>o),more:offset+count<rows.length,next:String(offset+count)};
    }
    return {orders:rows.slice(args.page*20,args.page*20+20),more:(args.page+1)*20<rows.length};
    } finally {inFlight--;}
};
for(const name of ['exchange-icons.js','presentation.js','sales.js','inspector.js']) w.eval(source(name));
const main=w.document.querySelector('main');
const wait=async test=>{for(let i=0;i<500;i++){if(test())return;await new Promise(r=>setTimeout(r,5));}throw Error('Timed out: '+test+'\n'+main.textContent+'\n'+JSON.stringify(requests));};
const root=()=>main.querySelector('.oi-history');
const ready=()=>wait(()=>root()?.getAttribute('aria-busy')==='false');
const buttons=()=>[...root().querySelectorAll('button')];
const button=name=>buttons().find(b=>b.textContent===name);
const rows=()=>[...root().querySelectorAll('.oi-order')];
const ids=()=>rows().map(r=>r.querySelector('small').textContent.slice(1));
const field=name=>root().querySelector('[aria-label="'+name+'"]');
const input=async(name,value)=>{const f=field(name);f.value=value;f.dispatchEvent(new w.Event('input',{bubbles:true}));await ready();};
let checks=0;const check=(label,fn)=>{fn();checks++;console.log('PASS '+label);};
try {
    w.Inspector.restore(accounts,false);w.Inspector.list(main,accounts);await ready();
    // happy-dom auto-selects the second option when the first has value=''.
    for(const name of ['All roles','Both sides','All states']) field(name).selectedIndex=0;
    requests.length=0;button('Refresh').click();
    await wait(()=>rows().length>=5 && root().getAttribute('aria-busy')==='true');
    check('Rows appear before the page finishes loading',()=>assert.ok(rows().length<20));
    await ready();
    check('Initial load stops at one visible page',()=>{
        assert.equal(rows().length,20);assert.ok(requests.every(a=>a.view==='list' && Number(a.cursor??0)<=10));
        assert.equal(ids()[0],'34');assert.equal(ids()[1],'34');assert.ok(maxInFlight<=2,'Requests respect the visual worker budget');
    });
    const first=ids();button('Next').click();await ready();const second=ids();
    check('Next fetches older rows on demand',()=>{assert.equal(rows().length,20);assert.equal(ids()[0],'24');});
    let count=requests.length;button('Previous').click();await ready();
    check('Previous uses cached rows without querying',()=>{assert.deepEqual(ids(),first);assert.equal(requests.length,count);});
    button('Next').click();await ready();
    check('Returning to an already visited page uses cache',()=>{assert.deepEqual(ids(),second);assert.equal(requests.length,count);});
    // Stop a partially received next page, then navigate back and retry it.
    holdNext=true;button('Next').click();await wait(()=>releaseNext);
    button('Stop').click();holdNext=false;releaseNext();await new Promise(r=>setTimeout(r,15));
    button('Previous').click();await ready();button('Next').click();await ready();
    check('Stopped page can be retried without losing rows',()=>assert.equal(ids()[0],'14'));
    button('Next').click();await ready();
    check('Last page reports the end without an eager total',()=>{assert.equal(rows().length,10);assert.ok(button('Next').disabled);});
    await input('Search order ID','0');
    check('Filtering searches older unloaded rows too',()=>{assert.equal(rows().length,8);assert.ok(ids().includes('0'));});
    rows()[0].click();await wait(()=>w.document.querySelector('#oi-inspector')?.textContent.includes('Stored order evidence'));
    await wait(()=>w.document.querySelectorAll('.oi-compatibility .sm-node.buy').length===2);
    check('Compatibility graph loads full evidence for a lightweight row',()=>assert.equal(w.document.querySelectorAll('.oi-compatibility .sm-node.sell').length,1));
    check('Opening a row requests full scoped evidence',()=>assert.ok(requests.some(a=>a.order==='30' && !a.view)));
    [...w.document.querySelectorAll('#oi-inspector button')].find(b=>b.textContent==='Close').click();
    await input('Search order ID','missing');
    check('No matching orders is explicit',()=>assert.ok(root().textContent.includes('0 orders found.')));
    hold=true;const f=field('Search order ID');f.value='';f.dispatchEvent(new w.Event('input',{bubbles:true}));await wait(()=>release);
    const selector=field('Exchange and mode');selector.value='1';selector.dispatchEvent(new w.Event('change'));await ready();
    hold=false;release();await new Promise(r=>setTimeout(r,20));
    check('Late responses cannot replace the new exchange',()=>assert.equal(field('Exchange and mode').value,'1'));
    fail=true;button('Next').click();await ready();
    check('Failed pages are explicitly incomplete',()=>{assert.ok(root().textContent.includes('This page is incomplete'));assert.ok(button('Next').disabled);});
    fail=false;button('Previous').click();await ready();button('Next').click();await ready();
    check('Retry after failure preserves the page boundary',()=>{assert.equal(ids()[0],'14');assert.equal(rows().length,15);});
    // A full export is the only list action that intentionally drains all evidence.
    let exported;
    w.URL.createObjectURL=blob=>{exported=blob;return 'blob:synthetic';};w.URL.revokeObjectURL=()=>{};
    button('JSON').click();await wait(()=>root().textContent.includes('35 orders prepared'));
    check('Export retains all matching orders beyond the current page',()=>assert.ok(exported));
    w.Inspector.reset();check('Reset clears private rows',()=>assert.equal(main.querySelectorAll('.oi-order').length,0));
    console.log(checks+' lazy history DOM checks passed (layout not browser-validated)');
} finally {await w.happyDOM.abort();}
