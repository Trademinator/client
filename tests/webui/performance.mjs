// Offline browser acceptance using only the shipped plotting library and synthetic report data.
import {strict as assert} from 'node:assert';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';

const browser=await chromium.launch({executablePath:process.env.M61G_CHROME||undefined});
const page=await browser.newPage({timezoneId:'America/Toronto'});
page.setDefaultTimeout(6000);
const errors=[];
page.on('pageerror',error=>errors.push(error.message));
try {
    await page.route('**/*',route=>route.fulfill({contentType:'text/html',
        body:'<!doctype html><html data-bs-theme="dark"><meta charset="utf-8"><body class="tr-site"><main id="operations"><div id="host"></div></main></body></html>'}));
    await page.goto('http://127.0.0.1/');
    const source=file=>readFileSync(new URL('../../m6/web/'+file,import.meta.url),'utf8');
    for(const name of ['bootstrap.min.css','app.css','performance.css']) await page.addStyleTag({content:source(name)});
    for(const name of ['exchange-icons.js','presentation.js','lightweight-charts.js','performance.js']) await page.addScriptTag({content:source(name)});
    await page.evaluate(()=>{
        const market={symbol:'ETH/USD'};
        window.accounts=[{mode:'live',exchange:'kraken',id:'abc',markets:[market]},
            {mode:'paper',exchange:'kraken',id:'run',simulation:'sim-01',markets:[market]}];
        window.requests=[];
        window.rpc=async(command,args)=>{
            if(command!=='performance.read') throw Error('Wrong command');
            requests.push(args);
            const summary={profit:'60',weighted:60/11,balance:'123',twr:5};
            const group=[{key:'ETH/USD',sales:2,cost:'1100',profit:'60'}];
            const series=[{date:'2024-01-01',profit:'50',cumulative:'50',fees:'1'},{date:'2024-01-02',profit:'10',cumulative:'60',fees:'2'}];
            return {currency:args.currency,timezone:args.timezone,warnings:[],comparison:args.compareTo?{profit:'48'}:null,
                period:{summary,series,portfolio:series.map(p=>({...p,close:p.cumulative})),assets:[],markets:group,inventory:[],
                    exchanges:[],native:[],transactions:[{at:1704067200000,venue:'kraken',kind:'deposit',asset:'USD',amount:'150',converted:'150'}]}};
        };
        PerformanceView.mount(document.getElementById('host'),accounts,false);
    });
    const latest=()=>page.evaluate(()=>requests.at(-1));
    const click=name=>page.getByRole('button',{name,exact:true}).click();
    await page.locator('.pf-series canvas').first().waitFor();
    assert.equal(await page.locator('[name=model]').count(),0);
    const initial=await latest();
    assert.equal(initial.mode,'paper');
    assert.equal(initial.simulation,'sim-01');
    assert.equal(initial.timezone,'America/Toronto');
    assert.ok(initial.from.endsWith('-01'));
    assert.ok(!initial.compareFrom);
    await page.selectOption('[name=mode]','live');
    await page.selectOption('[name=comparison]','year');
    await click('Update report');
    await page.getByText(/Prior 48/).waitFor();
    assert.equal((await latest()).mode,'live');
    assert.equal((await latest()).simulation,undefined);
    assert.equal(+(await latest()).compareFrom.slice(0,4),+initial.from.slice(0,4)-1);
    await click('Profit');
    assert.equal(await page.locator('.pf-plot').count(),4);
    await click('Markets');
    await page.getByText(/Market profit distribution/).waitFor();
    await click('Transactions');
    await page.getByText('deposit',{exact:true}).waitFor();
    await page.setViewportSize({width:390,height:844});
    await click('Portfolio');
    await page.getByText('Wallet composition',{exact:true}).waitFor();
    assert.ok(await page.locator('.pf-view').evaluate(n=>n.scrollWidth<=n.clientWidth+1));
    await page.evaluate(()=>{
        PerformanceView.reset();
        PerformanceView.market(document.getElementById('host'),accounts[0],accounts[0].markets[0],true);
    });
    assert.equal((await latest()).symbol,'ETH/USD');
    assert.equal(await page.locator('[name=model]').count(),1);
    await page.evaluate(()=>PerformanceView.reset());
    assert.equal(await page.locator('.pf-view').count(),0);
    assert.deepEqual(errors,[]);
    console.log('PASS Performance chart rendering, periods, comparisons, scope isolation and mobile layout');
} finally {
    await page.close();
    await browser.close();
}
