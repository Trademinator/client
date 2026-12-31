// Synthetic histories only; no daemon, credentials, or exchange traffic.
import {strict as assert} from 'node:assert';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';
const source=file=>readFileSync(new URL('../../m6/web/'+file,import.meta.url),'utf8');
const strings=JSON.parse(readFileSync(new URL('../../m6/lang/en.json',import.meta.url),'utf8'));
const browser=await chromium.launch({executablePath:process.env.M61G_CHROME || undefined});
const page=await browser.newPage({timezoneId:'America/Toronto',viewport:{width:1100,height:900}});
page.setDefaultTimeout(8000);
const errors=[];page.on('pageerror',e=>errors.push(e.message));
try {
    await page.route('**/*',route=>route.fulfill({contentType:'text/html',body:'<html><body><main></main></body></html>'}));
    await page.goto('http://127.0.0.1/');
    for(const name of ['bootstrap.min.css','app.css','inspector.css']) await page.addStyleTag({content:source(name)});
    await page.evaluate(strings=>{
        window.active=true;window.messages=strings;window.requests=[];
        window.accounts=[
            {id:'new',simulation:'new-sim',mode:'paper',exchange:'kraken'},
            {id:'old',simulation:'old-sim',mode:'paper',exchange:'kraken',state:'archived'},
            {id:'live',mode:'live',exchange:'kraken'},
            {id:'bitso',simulation:'bitso-sim',mode:'paper',exchange:'bitso'}
        ];
        const start=new Date('2026-03-08T00:00:00').getTime(), end=new Date('2026-03-09T00:00:00').getTime();
        const row=(a,id,time,extra={})=>({account:a.id,simulation:a.simulation??null,mode:a.mode,exchange:a.exchange,
            symbol:'ETH/USD',id,created_ms:time,updated_ms:time,side:'buy',status:'filled',quantity:'1',filled:'1',remaining:'0',price:'100',
            events:[],fills:[],...extra});
        window.records={};
        for(const a of accounts) records[a.id]=Array.from({length:24},(_,i)=>row(a,String(i),start+i));
        const matches=Array.from({length:12},(_,i)=>({lot_id:'buy-'+i,quantity:'0.1',cost:'10',profit:'1',remaining:'0',percent:'10',price:'100'}));
        records.new[0]=row(accounts[0],'sell',start,{side:'sell',fills:[{id:'s',time_ms:start,quantity:'1.2',price:'110',cost:'120',profit:'12',matches}]});
        records.new[1]=row(accounts[0],'buy',start+1,{fills:[{id:'b',lot_id:'buy-0',time_ms:start+1,quantity:'1',price:'100',unit_cost:'100',fees:[]}]});
        records.new.push(row(accounts[0],'cancelled',start+30,{status:'cancelled'}));
        records.new.push(row(accounts[0],'end-inclusive',end-1));
        records.new.push(row(accounts[0],'end-exclusive',end));
        records.new.push(row(accounts[0],'old-with-fill',start-86400000,{fills:[{id:'f',quantity:'1',price:'100',time_ms:start+40}]}));
        records.old.push(row(accounts[1],'old-only',start+40));
        window.rpc=async(command,args)=>{
            requests.push({command,args:{...args}});
            if(command!=='orders.history')throw Error('Unexpected command');
            if(window.hold && args.account==='new' && !args.order) await new Promise(resolve=>window.release=resolve);
            const a=accounts.find(a=>a.id===args.account);
            if(!a || a.mode!==args.mode || (a.simulation??null)!==(args.simulation??null))throw Error('Wrong scope');
            let rows=records[a.id].filter(o=>(!args.order || o.id===args.order) && (!args.symbol || o.symbol===args.symbol));
            if(args.from || args.to) rows=rows.filter(o=>[o.created_ms,...o.fills.map(f=>f.time_ms)].some(t=>t>=Number(args.from??0) && t<Number(args.to??8640000000000000)));
            rows.sort((a,b)=>b.created_ms-a.created_ms || a.id.localeCompare(b.id));
            if(args.view==='list') {
                rows=rows.filter(o=>(!args.search || o.id.toLowerCase().includes(args.search.toLowerCase())) &&
                    (!args.market || o.symbol.toLowerCase().includes(args.market.toLowerCase())) &&
                    (!args.role || o.role===args.role) && (!args.side || o.side===args.side) &&
                    (!args.state || o.status===args.state));
                const offset=Number(args.cursor??0),count=args.count??20;
                if(window.holdLater && offset>=5) await new Promise(resolve=>window.releaseLater=resolve);
                if(window.failLater && offset>=5) throw Error('Synthetic failed page');
                return {orders:rows.slice(offset,offset+count).map(({events,fills,...o})=>o),more:rows.length>offset+count,next:String(offset+count)};
            }
            return {orders:rows.slice(args.page*7,args.page*7+7),more:rows.length>(args.page+1)*7};
        };
    },strings);
    for(const name of ['exchange-icons.js','presentation.js','sales.js','inspector.js']) await page.addScriptTag({content:source(name)});
    await page.evaluate(()=>{Inspector.restore(accounts,false);Inspector.list(document.querySelector('main'),[...accounts,accounts[1]]);});
    const panel=page.locator('.oi-history'), selector=page.getByRole('combobox',{name:'Exchange and mode'});
    const ready=()=>page.waitForFunction(()=>document.querySelector('.oi-history')?.getAttribute('aria-busy')==='false');
    const dates=async(from,to)=>{await page.getByLabel('From',{exact:true}).fill(from);await page.getByLabel('Through',{exact:true}).fill(to);await ready();};
    await ready();
    assert.equal(await selector.locator('option').count(),3,'One option per exchange and mode, regardless of simulation count');
    assert.deepEqual(await selector.locator('option').allTextContents(),['Kraken · Paper','Kraken · Live','Bitso · Paper']);
    await dates('2026-03-08','2026-03-08');
    await page.getByText(/Page 1 · 20 orders shown · More available/).waitFor();
    const loaded=await page.evaluate(()=>requests.filter(r=>r.args.view==='list' && r.args.from).slice(-10));
    assert.ok(loaded.every(r=>Number(r.args.cursor??0)<20),'Initial page never drains a simulation');
    assert.equal(await panel.locator('.oi-order').count(),20);
    await panel.getByRole('button',{name:'Next',exact:true}).click();await ready();
    assert.equal(await panel.locator('.oi-order').count(),20);
    await panel.getByRole('button',{name:'Next',exact:true}).click();await ready();
    assert.equal(await panel.locator('.oi-order').count(),12);
    const calls=await page.evaluate(()=>requests.length);
    await panel.getByRole('button',{name:'Previous',exact:true}).click();await ready();
    assert.equal(await panel.locator('.oi-order').count(),20);
    assert.equal(await page.evaluate(()=>requests.length),calls,'Previous reuses its cached page');
    const result=await page.evaluate(()=>requests.filter(r=>r.args.from && r.args.to && Number(r.args.to)-Number(r.args.from)===23*3600000));
    assert.ok(result.some(r=>r.args.account==='old') && result.some(r=>r.args.account==='new'),'DST local day includes all simulations through scoped date queries');
    await page.getByLabel('Search order ID').fill('old-only');await ready();
    assert.equal(await panel.locator('.oi-order').count(),1);
    await panel.locator('.oi-order').click();
    await page.getByText(/Stored order evidence/).waitFor();
    assert.ok(await page.evaluate(()=>requests.some(r=>r.args.order==='old-only' && r.args.account==='old' && r.args.simulation==='old-sim')));
    await page.getByRole('button',{name:'Close',exact:true}).click();
    await page.getByLabel('Search order ID').fill('end-exclusive');await ready();
    await page.getByText('0 orders found.',{exact:true}).waitFor();
    await page.getByLabel('Search order ID').fill('old-with-fill');await ready();
    assert.equal(await panel.locator('.oi-order').count(),1,'Old orders filled in range remain visible');
    await page.getByLabel('Search order ID').fill('sell');await ready();
    await panel.locator('.oi-order').click();
    await page.locator('.oi-compatibility .sm-node.sell').waitFor();
    assert.equal(await page.locator('.oi-compatibility .sm-node.buy').count(),12,'Sell automatically shows all linked lots beyond graph pagination');
    assert.equal(await page.locator('.oi-compatibility .sm-edge').count(),12);
    assert.ok((await page.locator('.oi-compatibility .sm-node.sell').textContent()).includes('12 USD'));
    await page.setViewportSize({width:390,height:844});
    await page.waitForFunction(()=>{const el=document.querySelector('#oi-inspector');return el.scrollWidth<=el.clientWidth+1;}).catch(async e=>{console.log(await page.locator('#oi-inspector').evaluate(el=>({width:el.clientWidth,scroll:el.scrollWidth,wide:[...el.querySelectorAll('*')].filter(n=>n.getBoundingClientRect().right>el.getBoundingClientRect().right).map(n=>[n.className,n.getBoundingClientRect().width,n.scrollWidth]).slice(0,20)})));throw e;});
    await page.getByRole('button',{name:'Close',exact:true}).click();
    await page.getByLabel('Search order ID').fill('buy');await ready();
    await panel.locator('.oi-order').click();
    await page.locator('.oi-compatibility .sm-node.sell').waitFor();
    assert.ok(await page.evaluate(()=>requests.some(r=>r.args.account==='new' && !r.args.order && !r.args.from)),'Buy follows recorded lot matches beyond list date range');
    await page.getByRole('button',{name:'Close',exact:true}).click();
    await page.getByLabel('Search order ID').fill('cancelled');await ready();
    await panel.locator('.oi-order').click();
    await page.getByText(/Stored order evidence/).waitFor();
    assert.equal(await page.locator('.oi-compatibility').count(),0);
    await page.getByRole('button',{name:'Close',exact:true}).click();
    await page.getByLabel('Search order ID').fill('');await ready();
    await dates('2026-03-10','2026-03-09');
    await page.getByText(/Choose a valid date range/).waitFor();
    await dates('2026-03-10','2026-03-10');
    await page.getByText('0 orders found.',{exact:true}).waitFor();
    await page.evaluate(()=>{window.hold=true;});
    await page.getByLabel('From',{exact:true}).fill('2026-03-08');
    await page.getByLabel('Through',{exact:true}).fill('2026-03-08');
    await page.waitForFunction(()=>typeof window.release==='function');
    await page.getByText(/Working on it/).waitFor();
    await selector.selectOption('2');await ready();
    await page.evaluate(()=>{window.hold=false;window.release();});
    await page.waitForTimeout(400);
    assert.ok((await panel.textContent()).includes('Page 1 · 20 orders shown'),'Late result from prior exchange cannot replace current selection');
    await page.evaluate(()=>{
        const extra={id:'additional',mode:'paper',exchange:'kraken',simulation:'extra'};
        records.additional=[];accounts.push(extra);Inspector.list(document.querySelector('main'),accounts);
    });
    await ready();
    assert.equal(await selector.inputValue(),'2','Scope refresh preserves selected exchange and dates');
    assert.equal(await page.getByLabel('From',{exact:true}).inputValue(),'2026-03-08');
    // Rows must be visible while a later batch is still pending.
    await page.evaluate(()=>{window.holdLater=true;});
    await panel.getByRole('button',{name:'Refresh',exact:true}).click();
    await page.waitForFunction(()=>typeof window.releaseLater==='function');
    assert.equal(await panel.locator('.oi-order').count(),5);
    assert.equal(await panel.getAttribute('aria-busy'),'true');
    await page.evaluate(()=>{window.holdLater=false;window.releaseLater();});await ready();
    assert.equal(await panel.locator('.oi-order').count(),20);
    await page.evaluate(()=>{window.failLater=true;});
    await panel.getByRole('button',{name:'Refresh',exact:true}).click();await ready();
    assert.equal(await panel.locator('.oi-order').count(),5);
    await page.getByText(/This page is incomplete/).waitFor();
    assert.ok(await panel.getByRole('button',{name:'Next',exact:true}).isDisabled());
    await page.evaluate(()=>{window.failLater=false;});
    await panel.getByRole('button',{name:'Refresh',exact:true}).click();await ready();
    assert.deepEqual(errors,[]);
    console.log('PASS Grouped simulations, scoped date queries, DST, pagination, identity, compatibility graphs, mobile, empty/error states and stale responses');
} finally {await browser.close();}
