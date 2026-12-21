// Synthetic browser coverage; no daemon, credentials or exchange requests.
// M61G_CHROME=/path/to/chromium node tests/webui/sales.mjs
import {strict as assert} from 'node:assert';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';
const source = file => readFileSync(new URL('../../m6/web/' + file, import.meta.url), 'utf8');
const strings = JSON.parse(readFileSync(new URL('../../m6/lang/en.json', import.meta.url), 'utf8'));
const browser = await chromium.launch({executablePath: process.env.M61G_CHROME || undefined});
const page = await browser.newPage({viewport:{width:1000,height:900}});
const errors = [];
page.on('pageerror', e => errors.push(e.message));
try {
    await page.route('**/*', route => route.fulfill({contentType:'text/html', body:'<html><body><main id="operations"></main></body></html>'}));
    await page.goto('http://127.0.0.1/');
    for (const file of ['bootstrap.min.css','app.css']) await page.addStyleTag({content:source(file)});
    await page.addScriptTag({content:source('sales.js')});
    await page.evaluate(strings => {
        const row=(lot,quantity,price,cost,profit,remaining)=>({lot_id:lot,quantity,price,cost,profit,remaining,percent:'5'});
        window.fixture={sales:[
            {id:'S1',quantity:'0.5',profit:'3',percent:'6.66',matches:[row('B3','0.2','96','18','1.2','0'),row('B3','0.3','96','27','1.8','0')]},
            {id:'S2',quantity:'1',profit:'7.5',percent:'8.2',matches:[row('B3','0.4','99','36','3.6','0'),row('B3','0.3','99','27','2.7','0'),row('B2','0.3','99','28.5','1.2','0')]},
            {id:'S3',quantity:'0.8',profit:'6.5',percent:'8.38',matches:[row('B2','0.5','105','47.5','5','0'),row('B1','0.3','105','30','1.5','0.7')]}
        ]};
        window.market={symbol:'ETH/USD',orders:[{id:'S3',side:'sell',remaining:'0.2'}]};
        window.options={label:k=>strings['ops.'+k]||k,num:v=>v==null?'—':String(v).replace(/(\.\d*?)0+$/,'$1').replace(/\.$/,''),pct:v=>v==null?'—':Number(v).toFixed(2)+'%'};
        window.mount=(scope='paper/account/ETH/USD/run')=>{
            SaleMatches.unmount();document.querySelector('main').replaceChildren();
            SaleMatches.mount(document.querySelector('main'),fixture,market,scope,options);
        };
        mount();
    }, strings);
    const select=async(side,id)=>page.locator('.sm-node').filter({has:page.locator('strong',{hasText:side+' #'+id})}).click();
    assert.equal(await page.locator('.sm-node').count(),6);
    assert.equal(await page.locator('.sm-edge').count(),5,'Repeated fill allocations merge into one edge');
    assert.ok((await page.locator('.sm-node.buy').filter({hasText:'B3'}).textContent()).includes('1.2 ETH'));
    assert.equal(await page.locator('.sm-edge title').filter({hasText:'Buy #B3 → Sell #S2: 0.7 ETH'}).count(),1);
    await select('Sell','S2');
    assert.equal(await page.locator('.sm-node.buy').count(),2,'Selected SELL hides unrelated BUY lots');
    assert.equal(await page.locator('.sm-details details').count(),1);
    assert.equal(await page.locator('.sm-details .op-stack').count(),3,'Individual partial-fill matches retained');
    assert.equal(await page.locator('.sm-edge:not(.sm-muted)').count(),2);
    assert.equal(await page.locator('.sm-details details[open]').count(),1);
    await select('Buy','B2');
    assert.equal(await page.locator('.sm-details details').count(),2);
    assert.equal(await page.locator('.sm-details .op-stack').count(),2);
    assert.ok((await page.locator('.sm-selection').textContent()).includes('76 USD'));
    assert.ok((await page.locator('.sm-selection').textContent()).includes('6.2 USD'));
    assert.ok((await page.locator('.sm-details').textContent()).includes('Header totals cover the whole SELL'));
    await page.locator('.sm-details summary').first().click();
    await page.evaluate(()=>mount());
    assert.equal(await page.locator('.sm-node[aria-pressed=true] strong').textContent(),'Buy #B2');
    assert.equal(await page.locator('.sm-details details[open]').count(),1,'Collapse state survives refresh');
    await select('Sell','S3');
    assert.ok((await page.locator('.sm-node.sell[aria-pressed=true]').textContent()).includes('Order unfilled 0.2 ETH'));
    assert.equal(await page.locator('.sm-edge:not(.sm-muted)').count(),2,'Selected SELL connects to both matched BUYs only');
    for (const width of [1000,390,320]) {
        await page.setViewportSize({width,height:900});
        // A 390px viewport can still fit 144px squares. Wait for the resized
        // nodes to fit their graph, rather than requiring them to shrink.
        await page.waitForFunction(()=>{
            const graph=document.querySelector('.sm-graph').getBoundingClientRect();
            const nodes=[...document.querySelectorAll('.sm-node')];
            return nodes.length>0 && nodes.every(node=>{
                const rect=node.getBoundingClientRect();
                return rect.width>0 && Math.abs(rect.width-rect.height)<1 &&
                    rect.left>=graph.left-1 && rect.right<=graph.right+1 &&
                    rect.top>=graph.top-1 && rect.bottom<=graph.bottom+1;
            });
        });
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
        const sizes=await page.locator('.sm-node').evaluateAll(nodes=>nodes.map(n=>[n.offsetWidth,n.offsetHeight,getComputedStyle(n).borderRadius]));
        assert.ok(sizes.every(([w,h,r])=>w===h && !r.includes('%')));
        assert.ok(await page.locator('.sm-node.sell').evaluateAll(nodes=>nodes.every(n=>{
            const rows=[...n.children].map(c=>c.getBoundingClientRect());
            return rows.every((r,i)=>r.height>0 && (!i || r.top>=rows[i-1].bottom-0.5))
                && rows[0].top>=n.getBoundingClientRect().top;
        })), 'SELL text rows never overlap or clip the heading');
    }
    await page.evaluate(()=>mount('live/other-account/ETH/USD'));
    assert.equal(await page.locator('.sm-node[aria-pressed=true]').count(),0,'Scope changes clear selection');
    await page.evaluate(()=>{
        fixture.sales=[{id:'<sell>',quantity:'0.300000000000000003',profit:'0',matches:[
            {lot_id:'<img src=x onerror=alert(1)>',quantity:'0.100000000000000001',cost:'0',profit:'0',remaining:null},
            {lot_id:'<img src=x onerror=alert(1)>',quantity:'0.200000000000000002',cost:'0',profit:'0',remaining:null}
        ]}];mount();
    });
    assert.ok((await page.locator('.sm-node.buy').textContent()).includes('0.300000000000000003 ETH'));
    assert.equal(await page.locator('img').count(),0,'Identifiers rendered as text');
    assert.ok((await page.locator('.sm-node.buy').textContent()).includes('Inventory remaining —'));
    await page.evaluate(()=>{
        fixture.sales=[{id:'many',quantity:'12',profit:'0',matches:Array.from({length:12},(_,i)=>({lot_id:'lot-'+i,quantity:'1',cost:'1',profit:'0',remaining:'0'}))}];mount();
    });
    assert.equal(await page.locator('.sm-node.buy').count(),8);
    await page.getByRole('button',{name:'Next BUY lots',exact:true}).click();
    assert.equal(await page.locator('.sm-node.buy').count(),4);
    assert.equal(await page.locator('.sm-edge').count(),4);
    await select('Sell','many');
    assert.equal(await page.locator('.sm-node.buy').count(),12,'Selected SELL shows all linked BUYs without pagination');
    assert.equal(await page.locator('.sm-edge:not(.sm-muted)').count(),12);
    assert.equal(await page.locator('.sm-paging button').count(),0);
    await page.evaluate(()=>mount());
    assert.equal(await page.locator('.sm-node.buy').count(),12,'Selection survives refresh');
    await select('Buy','lot-0');
    assert.equal(await page.locator('.sm-node.buy[aria-pressed=true]').count(),1,'A selected BUY stays visible when returning to pages');
    await select('Sell','many');
    await page.getByRole('button',{name:'All recent matches',exact:true}).click();
    assert.equal(await page.locator('.sm-node.buy').count(),8);
    assert.equal(await page.locator('.sm-paging button').count(),2);
    await page.evaluate(()=>{
        fixture.sales=[{id:'precision',quantity:'1',profit:'0.50899518596396396396396',profit_display:'0.50899519',percent:'0.209',
            matches:[{lot_id:'one',quantity:'1',cost:'1',profit:'0.50899518596396396396396',remaining:'0'}]}];
        mount();
    });
    const profit=page.locator('.sm-node.sell');
    assert.ok((await profit.textContent()).includes('0.50899519 USD'),'Exchange quote precision is not capped to two places');
    assert.equal(await profit.locator('.sm-return').textContent(),'Profit +0.21%');
    assert.ok((await profit.getAttribute('title')).includes('0.50899518596396396396396'));
    await profit.click();
    assert.ok((await page.locator('.sm-details').textContent()).includes('0.50899518596396396396396'));
    await page.evaluate(()=>{fixture.sales[0].profit='-0.00000123456';fixture.sales[0].profit_display='-0.00000123';fixture.sales[0].percent='-2.345';mount();});
    assert.equal(await profit.locator('.sm-return').textContent(),'Profit -2.35%');
    assert.ok((await profit.textContent()).includes('-0.00000123 USD'));
    await page.evaluate(()=>{delete fixture.sales[0].profit_display;mount();});
    assert.ok((await profit.textContent()).includes('-0.00000123456 USD'),'No invented precision when exchange metadata is unavailable');
    await page.evaluate(()=>{fixture.sales[0].percent=null;mount();});
    assert.equal(await profit.locator('.sm-return').textContent(),'Profit —');
    await page.evaluate(()=>{fixture.sales=[];mount();});
    assert.equal(await page.locator('.sm-node').count(),0);
    await page.evaluate(()=>{SaleMatches.reset();document.querySelector('main').replaceChildren();});
    assert.deepEqual(errors,[]);
    console.log('PASS Many-to-many matches, partial fills, exact quantities, selection, refresh, scope isolation, mobile, paging and empty data');
} finally { await browser.close(); }
