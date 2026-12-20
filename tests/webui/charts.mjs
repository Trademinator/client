// Isolated browser chart tests. Use the real bundled renderer and never contact an exchange.
import {strict as assert} from 'node:assert';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';

const browser=await chromium.launch({executablePath:process.env.M61G_CHROME||undefined});
const page=await browser.newPage({viewport:{width:1360,height:850}});
const errors=[];
page.on('pageerror',error=>errors.push(error.message));
page.setDefaultTimeout(6000);
try {
    await page.route('**/*',route=>{
        const path=new URL(route.request().url()).pathname.slice(1);
        if(!path)return route.fulfill({contentType:'text/html',headers:{
            'Content-Security-Policy':"default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' data:"
        },body:'<!doctype html><html data-bs-theme="dark"><meta charset="utf-8">'+
            ['bootstrap.min','app','charts'].map(f=>'<link rel="stylesheet" href="/'+f+'.css">').join('')+
            '<body class="tr-site"><main id="container"></main><script src="/lightweight-charts.js"></script>'+
            '<script src="/charts.js"></script></body></html>'});
        if(!['bootstrap.min.css','app.css','charts.css','lightweight-charts.js','charts.js'].includes(path))return route.abort();
        return route.fulfill({contentType:path.endsWith('.js')?'text/javascript':'text/css',
            body:readFileSync(new URL('../../m6/web/'+path,import.meta.url))});
    });
    await page.goto('http://127.0.0.1/');
    await page.evaluate(()=>{
        const duration=14400000, latest=Math.floor(Date.now()/duration)*duration;
        window.account={id:'demo',exchange:'kraken',mode:'paper',simulation:'fixture'};
        window.market={symbol:'ETH/USD',period:'4h',period_ms:duration,current:'100',orders:[
            {id:'x',role:'main',side:'buy',price:'99',filled:'0.375',quantity:'1',remaining:'0.625'},
            {id:'y',role:'backup',side:'buy',price:'97',filled:'0',quantity:'1',remaining:'1'}
        ]};
        const prefs={};
        window.reads=[];
        window.storage=()=>null;
        window.rpc=async(command,args)=>{
            if(command==='chart.preferences') {
                if(args.value)prefs[args.key]=args.value;
                return {value:prefs[args.key]??null};
            }
            if(command==='orders.estimate') {
                if(args.quantity!=='1')throw new Error('Unexpected hypothetical quantity');
                return {basis:'95',even:'95.96',minimum:'97.88'};
            }
            if(command!=='chart.read'||args.account!=='demo'||args.mode!=='paper'||args.symbol!=='ETH/USD')
                throw new Error('Unexpected chart request');
            reads.push(args.before);
            if(window.noWinner)return {waiting:true,candles:[]};
            const candles=Array.from({length:130},(_,i)=>[
                (args.before?args.before-duration:latest)+(i-129)*duration,100,107,93,100+Math.sin(i),250+i
            ]);
            return {candles,period:'4h',period_ms:duration,last_winner:!!window.previous,source:'Fixture',owner:true,
                indicators:[{name:'Owner EMA',pane:0,values:candles.map(r=>[r[0],102])}]};
        };
        window.fixtureOrder={id:'sold',role:'main',side:'sell',created_ms:latest-duration*10,
            fills:[{time_ms:latest-duration*9,price:101,quantity:'0.25'}],
            inventory:[{available:'4',unit_cost:'95'}],taker_fee:'0.01',price_step:'0.01',minimum_profit:'0.02',
            fee_asset:'quote',amount_step:'0.1'};
        window.Inspector={history:async()=>[fixtureOrder],open:(a,m,o)=>{window.opened=o.id;}};
        window.show=owner=>Charts.mount(document.querySelector('main'),account,market,owner);
        show(false);
    });
    const click=name=>page.getByRole('button',{name,exact:true}).click();
    const legend=page.locator('.tm-legend'), main=page.locator('.tm-level').filter({hasText:'Main BUY'});
    await main.waitFor();
    // Playwright's browser can have a different numeric locale from Node.
    const [filled,breakEven]=await page.evaluate(()=>[37.5,95.96].map(
        value=>value.toLocaleString(undefined,{maximumSignificantDigits:10})
    ));
    assert.ok((await main.textContent()).includes(filled+'% filled'));
    assert.equal(await page.locator('.tm-level').count(),2);
    assert.ok(await page.locator('canvas').count()>0);
    for(const label of ['EMA 20','EMA 50','RSI 14','Volume']) assert.ok((await legend.textContent()).includes(label));
    assert.ok(!(await legend.textContent()).includes('Owner EMA'));
    await main.click();
    assert.equal(await page.evaluate(()=>window.opened),'x');
    await page.locator('.tm-point').first().click({force:true});
    await page.evaluate(()=>show(false));
    await click('Load older');
    await page.waitForFunction(()=>reads.some(b=>b>0));
    await click('Settings');
    await page.getByLabel('Profit estimate').check();
    await page.getByLabel('SELL quantity').fill('1');
    await page.getByLabel('SELL quantity').press('Tab');
    await page.getByText('Break-even ≈ '+breakEven).first().waitFor();
    await click('Settings');
    await click('Fullscreen');
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('.tm-full').count(),0);
    await page.evaluate(()=>Charts.focus(account,market,fixtureOrder.fills[0].time_ms,fixtureOrder));
    await page.getByText(/Historical view/).first().waitFor();
    await click('Latest');
    await page.setViewportSize({width:390,height:844});
    await page.evaluate(()=>{window.previous=true;show(true);});
    await page.getByText(/Last winning period/).waitFor();
    await legend.filter({hasText:'Owner EMA'}).waitFor();
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    await page.evaluate(()=>{window.noWinner=true;show(false);});
    await page.getByText('Waiting for a winning period').waitFor();
    assert.equal(await page.locator('canvas').count(),0);
    await page.evaluate(()=>Charts.reset());
    assert.equal(await page.locator('.tm-chart').count(),0);
    assert.deepEqual(errors,[]);
    console.log('PASS Bundled candlesticks, order lines, paging, break-even, historical focus, mobile, ownership and period availability');
} catch(error) {
    console.error(errors,await page.locator('main').innerText());
    throw error;
} finally {
    await page.close();
    await browser.close();
}
