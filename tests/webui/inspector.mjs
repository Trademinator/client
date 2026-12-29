// Run with node tests/webui/inspector.mjs after the M6.1G browser installation.
// Synthetic orders only. Browser requests never reach an actual daemon or an exchange.
import {strict as assert} from 'node:assert';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';

const catalogue=JSON.parse(readFileSync(new URL('../../m6/capabilities.json',import.meta.url),'utf8'));
const exportCapability=catalogue.capabilities.find(c=>c.id==='browser.orders.export');
const exportWeb={...exportCapability.coverage,...exportCapability.interfaces.web};
assert.equal(exportWeb.status,'implemented');
assert.deepEqual([...exportWeb.formats].sort(),['csv','json','pdf']);

const browser = await chromium.launch({executablePath:process.env.M61G_CHROME || undefined});
const page = await browser.newPage();
page.setDefaultTimeout(5000);
const errors=[];
page.on('pageerror',error=>errors.push(error.message));
try {
    await page.route('**/*', route=>route.fulfill({contentType:'text/html',
        body:'<!doctype html><html data-bs-theme="dark"><meta charset="utf-8"><body class="tr-site"><main id="root"></main></body></html>'}));
    await page.goto('http://127.0.0.1/');
    const source=file=>readFileSync(new URL('../../m6/web/'+file,import.meta.url),'utf8');
    for (const name of ['bootstrap.min.css','app.css','inspector.css']) await page.addStyleTag({content:source(name)});
    await page.evaluate(()=>{
        window.active=true;
        window.messages={};
        window.owner=false;
        window.Charts={focus:()=>true,resume:()=>{}};
        const sample={account:'test',simulation:'demo',mode:'paper',exchange:'kraken',symbol:'ETH/USD',
            side:'sell',status:'open',quantity:'1',remaining:'0.75',filled:'0.25',price:'2450.15',
            created_ms:1700000000000,updated_ms:1700000030000,decision:{model_id:'owner-only',action:'sell'},
            events:[{type:'submitted',time_ms:1700000000000},{type:'fill',time_ms:1700000030000}],
            fills:[{id:'leg',time_ms:1700000030000,price:'2450.15',quantity:'0.25',fees:[{amount:'0.10',currency:'USD'}],
                cost:'500',profit:'112.4375',matches:[{lot_id:'lot-1',quantity:'0.25',price:'2000',cost:'500',profit:'112.4375'}]}],
            queue:{type:'simulated',better_levels:3,ahead:'40',original_ahead:'80',eta:Date.now()+60000,at_ms:Date.now()}};
        window.rows=[{...sample,id:'=SUM(1)',role:'main'},{...sample,id:'backup-02',role:'backup',parent:'=SUM(1)'}];
        window.market={symbol:'ETH/USD',period:'4h',orders:rows};
        window.account={id:'test',simulation:'demo',mode:'paper',exchange:'kraken',markets:[market]};
        window.rpc=async(command,args)=>{
            if (command!=='orders.history' || args.account!=='test' || args.mode!=='paper' ||
                args.simulation!=='demo') throw new Error('Wrong history request');
            if (args.order) return {orders:rows.filter(o=>o.id===args.order),more:false};
            return {orders:[rows[args.page]],more:args.page===0};
        };
    });
    await page.addScriptTag({content:source('exchange-icons.js')});
    await page.addScriptTag({content:source('presentation.js')});
    await page.addScriptTag({content:source('inspector.js')});
    await page.evaluate(()=>{
        Inspector.restore([account],false);
        Inspector.list(document.querySelector('main'),[account],false);
    });
    const click=name=>page.getByRole('button',{name,exact:true}).click();
    const download=async type=>{
        const [file]=await Promise.all([page.waitForEvent('download'),click(type)]);
        return readFileSync(await file.path(),'utf8');
    };
    await page.locator('.oi-order').waitFor();
    await click('Next');
    await page.getByText('#backup-02',{exact:true}).waitFor();
    await click('Previous');
    await page.getByText('#=SUM(1)',{exact:true}).waitFor();
    await click('Search all pages');
    await page.getByText(/2 matches/).waitFor();
    const csv=await download('CSV');
    assert.ok(csv.includes("\"'=SUM(1)\""));
    const json=await download('JSON');
    for (const record of JSON.parse(json)) {
        for (const field of Object.keys(record)) {
            assert.ok(exportWeb.format_fields.json.includes(field),'Unmapped JSON export field: '+field);
        }
    }
    assert.equal(JSON.parse(json)[1].fills[0].matches[0].profit,'112.4375');
    assert.ok(!json.includes('owner-only'));
    const pdf=await download('PDF');
    assert.ok(pdf.startsWith('%PDF-1.4') && pdf.includes('112.4375') && pdf.endsWith('%%EOF\n'));
    await page.locator('.oi-order').last().click();
    await page.getByText(/Stored order evidence/).waitFor();
    const details=page.locator('#oi-inspector');
    assert.ok(!((await details.textContent()).includes('owner-only')));
    assert.ok((await details.textContent()).includes('50.0%'));
    await click('Load related orders');
    await details.getByText('Individual order',{exact:true}).waitFor();
    await details.locator('.oi-event').first().click();
    await page.getByText('Historical view',{exact:true}).waitFor();
    await click('Return to present');
    assert.equal(await details.locator('.oi-event').count(),4);
    await page.setViewportSize({width:390,height:844});
    assert.ok(await details.evaluate(el=>el.scrollWidth<=el.clientWidth+1));
    await page.keyboard.press('Escape');
    assert.equal(await details.count(),0);
    await page.evaluate(()=>{
        Inspector.restore([account],true);
        Inspector.open(account,market,rows[0]);
    });
    await page.getByText(/Stored order evidence/).waitFor();
    assert.ok((await details.textContent()).includes('owner-only'));
    await page.evaluate(()=>Inspector.reset());
    assert.equal(await details.count(),0);
    assert.deepEqual(errors,[]);
    console.log('PASS History paging, exports, order chain, queue, replay, mobile and owner isolation');
} finally {
    await page.close();
    await browser.close();
}
