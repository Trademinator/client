// Offline presentation acceptance. No exchange connections or financial commands.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';
const browser=await chromium.launch({executablePath:process.env.M61G_CHROME||undefined});
const page=await browser.newPage({viewport:{width:1280,height:900},timezoneId:'America/Toronto'});
const errors=[];page.on('pageerror',e=>errors.push(e.message));
const source=f=>readFileSync(new URL('../../m6/web/'+f,import.meta.url),'utf8');
try {
    await page.setContent('<!doctype html><html data-bs-theme="dark"><body class="tr-site"><main><section id="credit-panel" class="panel options"><ol id="credit-markets"></ol><p id="priority-status"></p><button id="save-priority">Save</button><button id="reload-priority">Reload</button></section><div id="wallets"></div></main></body></html>');
    for(const f of ['bootstrap.min.css','app.css'])await page.addStyleTag({content:source(f)});
    for(const f of ['exchange-icons.js','presentation.js','currency-icons.js','credits.js'])await page.addScriptTag({content:source(f)});
    await page.evaluate(()=>{
        window.actions=[];window.commercialAction=(command,args)=>actions.push({command,args});
        window.data={fallback_market_id:'m2',markets:[
            {id:'a1',exchange:'kraken',symbol:'ETH/USD',priority:1},
            {id:'a2',exchange:'kraken',symbol:'BTC/USD',priority:9},
            {id:'a3',exchange:'bitso',symbol:'XRP/MXN',priority:2}],choices:[
            {market_id:'m1',exchange:'kraken',symbol:'ETH/USD',is_active:true},
            {market_id:'m2',exchange:'kraken',symbol:'BTC/USD',is_active:true},
            {market_id:'m3',exchange:'bitso',symbol:'XRP/MXN',is_active:true},
            {market_id:'m4',exchange:'ndax',symbol:'ETH/CAD',is_active:true}]};
        CreditPriority.init();CreditPriority.update(data);
    });
    const order=()=>page.evaluate(()=>CreditPriority.order());
    assert.equal(await order(),'a2,a1,a3');
    assert.equal(await page.locator('[data-pinned] [data-star]').innerText(),'★');
    assert.equal(await page.locator('[data-pinned]').getAttribute('draggable'),'false');
    assert.equal(await page.locator('[data-access=a1] [data-step="-1"]').isDisabled(),true);
    await page.locator('[data-access=a3] [data-step="-1"]').click();
    assert.equal(await order(),'a2,a3,a1');
    await page.evaluate(()=>CreditPriority.update(data));
    assert.equal(await order(),'a2,a3,a1','Polling must preserve an unsaved local order');
    await page.locator('[data-access=a3]').dragTo(page.locator('[data-access=a1]'));
    assert.equal(await order(),'a2,a1,a3','Drag/drop uses the same order as arrows');
    await page.locator('[data-access=a1]').dragTo(page.locator('[data-pinned]'));
    assert.equal(await order(),'a2,a1,a3','Fallback cannot be displaced by dropping on it');
    await page.locator('[data-market=m4] [data-star]').click();
    assert.deepEqual(await page.evaluate(()=>actions),[{command:'fallback',args:{market:'m4'}}]);
    await page.evaluate(()=>{CreditPriority.queued('fallback');CreditPriority.update({...data,pending:true});});
    assert.equal(await order(),null);assert.equal(await page.locator('#save-priority').isDisabled(),true);
    await page.evaluate(()=>CreditPriority.update({...data,fallback_market_id:'m4',pending:false}));
    assert.equal(await page.locator('[data-pinned]').getAttribute('data-market'),'m4');
    assert.equal(await page.locator('[data-pinned] [data-position]').innerText(),'1');
    await page.evaluate(()=>CreditPriority.update(data,true));
    await page.locator('[data-access=a3] [data-step="-1"]').click();
    await page.evaluate(()=>{window.newData={...data,markets:data.markets.slice(0,2)};CreditPriority.update(newData);});
    assert.equal(await order(),null,'Changed Server membership requires a reload before saving');
    await page.locator('#reload-priority').click();assert.equal(await order(),'a2,a1');
    await page.evaluate(()=>{
        const a={mode:'paper',exchange:'kraken',id:'auto-kraken-123',simulation:'sim1',at:1798455600000};
        const b={...a,id:'auto-kraken-456',simulation:'sim2',state:'archived',ended_ms:1798369200000};
        window.names=[ClientView.historyName(a),ClientView.historyName(b)];
        const wallet={currency:'CAD',free:'0.000',used:'0',total:'0'};
        const activity={mode:a.mode,account:a.id,simulation:a.simulation,checked_at_ms:Date.now(),complete:true,currencies:[]};
        const check=(w=wallet,x=activity,acc=a)=>ClientView.inactive(w,x,acc);
        window.inactivity=[check(),check({...wallet,total:'0.000000000000000000000001'}),
            check({...wallet,used:'1'}),check(wallet,{...activity,complete:false}),
            check(wallet,{...activity,simulation:'sim2'}),check(wallet,{...activity,checked_at_ms:Date.now()-70000}),
            check(wallet,{...activity,currencies:['CAD']}),
            check(wallet,activity,{...a,markets:[{symbol:'BTC/CAD',orders:[{id:'open'}]}]})];
        const n={mode:'live',exchange:'kraken',id:'a',label:'Household'};
        window.named=ClientView.name(n);
        document.getElementById('wallets').append(ClientView.currency('BTC'),ClientView.currency('CAD'));
    });
    const names=await page.evaluate(()=>names);
    assert.ok(names[0].includes('Current simulation') && names[0].includes('2026') && !names[0].includes('auto-'));
    assert.ok(names[1].includes('Archived simulation') && names[1].includes('2026') && !names[1].includes('sim2'));
    assert.deepEqual(await page.evaluate(()=>inactivity),[true,false,false,false,false,false,false,false]);
    assert.equal(await page.evaluate(()=>named),'Kraken');
    assert.equal(await page.locator('.wallet-currency img').evaluateAll(nodes=>nodes.every(n=>n.width===24&&n.height===24)),true);
    assert.ok((await page.locator('.wallet-currency img').first().getAttribute('src')).includes('%3Csvg'));
    assert.ok(!(await page.locator('.wallet-currency img').last().getAttribute('src')).includes('path'));
    await page.evaluate(()=>{
        const host=document.getElementById('wallets');
        host.append(ClientView.account({exchange:'bitso',id:'scope-1',label:'Bitso-m2-test'}),
            ClientView.account({exchange:'unknownvenue',id:'scope-2',label:'Internal label'}));
        const select=document.createElement('select');select.id='scope-picker';
        select.add(new Option('Bitso','unchanged-scope'));select.add(new Option('Kraken','other-scope'));
        host.append(select);ClientView.accountSelect(select,()=>({exchange:select.value==='unchanged-scope'?'bitso':'kraken'}));
        window.picked=[];select.onchange=()=>picked.push(select.value);
    });
    assert.equal(await page.locator('#wallets .account-name').first().innerText(),'Bitso');
    const missing=page.locator('#wallets .account-name').last().locator('img');
    assert.equal(await missing.evaluate(n=>n.classList.contains('has-exchange-icon')),false);
    assert.equal(await missing.evaluate(n=>n.width),24);
    await page.selectOption('#scope-picker','other-scope');
    assert.deepEqual(await page.evaluate(()=>picked),['other-scope']);
    assert.equal(await page.locator('#scope-picker').inputValue(),'other-scope');
    assert.equal(await page.locator('.account-selector img').getAttribute('src'),await page.evaluate(()=>ExchangeIcons.kraken));
    await page.evaluate(()=>{
        const gallery=document.createElement('div');gallery.id='exchange-gallery';
        for(const exchange of Object.keys(ExchangeIcons))gallery.append(ClientView.account({exchange}));
        document.getElementById('wallets').append(gallery);
    });
    await page.waitForFunction(()=>[...document.querySelectorAll('#exchange-gallery img')].every(n=>n.complete && n.naturalWidth>0));
    assert.ok(await page.locator('#exchange-gallery img').evaluateAll(nodes=>nodes.length>=9 && nodes.every(n=>n.classList.contains('has-exchange-icon'))));
    await page.evaluate(()=>{
        ExchangeIcons.broken='data:image/png;base64,invalid';
        const badge=ClientView.account({exchange:'broken'});badge.id='failed-icon';document.getElementById('wallets').append(badge);
    });
    await page.waitForFunction(()=>document.querySelector('#failed-icon img').complete && !document.querySelector('#failed-icon img').classList.contains('has-exchange-icon'));
    assert.ok(await page.locator('#failed-icon img').evaluate(n=>n.naturalWidth>0));
    await page.setViewportSize({width:390,height:844});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
    assert.deepEqual(errors,[]);
    console.log('PASS Human account/simulation labels, currency spacing, exact inactive-wallet decisions, pinned fallback, arrows, drag/drop, queued and conflicting priorities, mobile layout');
} finally {await browser.close();}
