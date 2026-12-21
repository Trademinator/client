// Synthetic full-app browser regression. No daemon or exchange access.
import {strict as assert} from 'node:assert';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';
const source=name=>readFileSync(new URL('../../m6/web/'+name,import.meta.url),'utf8');
const messages=JSON.parse(readFileSync(new URL('../../m6/lang/en.json',import.meta.url),'utf8'));
const browser=await chromium.launch({executablePath:process.env.M61G_CHROME||undefined});
const page=await browser.newPage({viewport:{width:1280,height:900}});
const errors=[];
page.on('pageerror',e=>errors.push(e.message));
page.setDefaultTimeout(7000);
try {
    const html=source('index.html').replace(/<script\b[^>]*>[\s\S]*?<\/script>/g,'').replace(/<link\b[^>]*>/g,'');
    await page.route('**/*',r=>r.fulfill({contentType:'text/html',body:html}));
    await page.goto('http://127.0.0.1/');
    for(const file of ['bootstrap.min.css','app.css']) await page.addStyleTag({content:source(file)});
    await page.evaluate(()=>{
        window.WebSocket=class {static OPEN=1;constructor(){this.readyState=1}send(){}close(){}};
        window.Charts={mount(){},hide(){},reset(){}};
        window.Inspector={restore(){},reset(){}};
        window.PerformanceView={timezone(){},reset(){}};
        window.ResourceView={render(){},freshness(){return null},interval(){return 999999}};
        window.market={symbol:'ETH/USD',state:'running',decision:{},orders:[],sales_omitted:true,profit:'68',cost:'6800',percent:'1'};
        window.account={mode:'paper',id:'test-account',simulation:'test-run',exchange:'binance',markets:[market],wallet:[]};
        window.calls=[];window.jobs=[];
        window.salesFixture={sales:[{id:'sell-1',quantity:'0.68',cost:'6800',profit:'68.123456789123',profit_display:'68.12345679',percent:'1',matches:Array.from({length:68},(_,i)=>({
            lot_id:'buy-'+i,quantity:'0.01',cost:'100',profit:'1',percent:'1',price:'10100',remaining:'0'
        }))}]};
        window.scope='test-run';
    });
    await page.addScriptTag({content:source('sales.js')});
    await page.addScriptTag({content:source('app.js')});
    await page.evaluate(messages=>{
        window.uiMessages=messages;
    },messages);
    await page.evaluate(()=>{
        messages=uiMessages;
        active=true;
        rpc=async(command,args)=>{
            if(command==='operations.snapshot') return {owner:false,time:Date.now(),timezone:'UTC',warnings:[],accounts:[account],execution:{},paper:'running'};
            if(command==='sales.read') {calls.push(args);return new Promise((resolve,reject)=>jobs.push({resolve,reject}));}
            throw new Error('Unexpected request '+command);
        };
        document.getElementById('workspace').hidden=false;
        operations.open('markets');
    });
    await page.getByRole('button',{name:'ETH/USD',exact:true}).click();
    await page.getByRole('button',{name:messages['ops.sales'],exact:true}).click();
    await page.getByText(messages['ops.matches_loading'],{exact:true}).waitFor();
    await page.evaluate(()=>operations.render());
    assert.equal(await page.evaluate(()=>calls.length),1,'Snapshot rerenders coalesce the pending read');
    assert.deepEqual(await page.evaluate(()=>calls[0]),{mode:'paper',account:'test-account',symbol:'ETH/USD',simulation:'test-run'});
    await page.evaluate(()=>jobs.shift().resolve(salesFixture));
    await page.locator('.sm-node.sell').waitFor();
    assert.ok((await page.locator('.sm-node.sell').textContent()).includes('68.12345679 USD'),'Worker precision reaches the graph');
    await page.locator('.sm-node.sell').click();
    assert.equal(await page.locator('.sm-details .op-stack').count(),68,'All omitted match rows restored');
    await page.evaluate(()=>operations.render());
    assert.equal(await page.locator('.sm-details .op-stack').count(),68);
    assert.equal(await page.evaluate(()=>calls.length),1,'Successful read is reused across refresh');
    // A new accounting total invalidates the cached history without replacing the simulation.
    await page.evaluate(()=>{market.profit='69';operations.render();});
    await page.getByText(messages['ops.matches_loading'],{exact:true}).waitFor();
    await page.evaluate(()=>jobs.shift().reject(new Error('unavailable')));
    await page.getByText(messages['ops.matches_unavailable'],{exact:true}).waitFor();
    await page.getByRole('button',{name:messages['ops.reload_view'],exact:true}).click();
    await page.getByText(messages['ops.matches_loading'],{exact:true}).waitFor();
    // A late result from the old simulation must not paint over the new one.
    await page.evaluate(()=>{
        account.simulation='new-run';market.sales=[];delete market.sales_omitted;
        openMarket(account,market);
        jobs.shift().resolve(salesFixture);
    });
    await page.getByText(messages['ops.no_match'],{exact:true}).waitFor();
    assert.equal(await page.locator('.sm-node').count(),0);
    // Small snapshots need the same exchange formatting as omitted sales.
    await page.evaluate(()=>{market.sales=structuredClone(salesFixture.sales);delete market.sales[0].profit_display;operations.render();});
    await page.locator('.sm-node.sell').waitFor();
    assert.ok((await page.locator('.sm-node.sell').textContent()).includes('68.123456789123 USD'));
    await page.evaluate(()=>jobs.shift().resolve(salesFixture));
    await page.waitForFunction(()=>document.querySelector('.sm-node.sell').textContent.includes('68.12345679 USD'));
    await page.evaluate(()=>{operations.reset();});
    assert.equal(await page.locator('.sm-node').count(),0);
    assert.deepEqual(errors,[]);
    console.log('PASS Omitted sales load, 68 match rows, pending coalescing, cached refresh, error/retry and late-response scope isolation');
} finally {await browser.close();}
