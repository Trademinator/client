import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';

const {port,password,account}=JSON.parse(readFileSync(0,'utf8'));
const url='http://127.0.0.1:'+port;
const browser=await chromium.launch({executablePath:process.env.M61G_CHROME || undefined});
const page=await browser.newPage({viewport:{width:1280,height:850},serviceWorkers:'block'});
page.setDefaultTimeout(7000);
const errors=[],actions=[];
page.on('pageerror',e=>errors.push(e.message));
page.on('websocket',ws=>ws.on('framesent',({payload})=>{
    const message=JSON.parse(payload);
    if(message.command==='reviews.action') actions.push(message.args);
}));
await page.route('**/*',route=>new URL(route.request().url()).origin===url?route.continue():route.abort());
try {
    await page.goto(url);
    await page.locator('#password').fill(password);
    await page.locator('#login button').click();
    await page.locator('[data-page="reviews"]').click();
    const rows=page.locator('#ops-content tbody tr');
    await rows.filter({hasText:'Kraken'}).getByRole('button',{name:'Review account'}).click();
    assert.equal(await page.getByRole('button',{name:'Recheck exchange access',exact:true}).count(),0);
    await page.locator('#review-close').click();
    await rows.filter({hasText:'Crypto.com'}).getByRole('button',{name:'Review account'}).click();
    const recheck=page.getByRole('button',{name:'Recheck exchange access',exact:true});
    await recheck.waitFor();
    assert.equal(await recheck.isEnabled(),true);
    assert.equal(await page.getByRole('button',{name:'Reconcile now',exact:true}).isDisabled(),true);
    await recheck.click();
    await page.locator('#review-summary').filter({hasText:'IP allowlist'}).waitFor();
    assert.equal(await page.locator('#reason-label').isVisible(),false);
    await page.locator('#cancel').click();
    assert.deepEqual(actions,[]);
    await recheck.click();
    await page.locator('#admin-password').fill(password);
    await page.locator('#verify button[type=submit]').click();
    assert.equal(await page.locator('#review-consent').evaluate(n=>n.validity.valueMissing),true);
    assert.deepEqual(actions,[]);
    await page.locator('#review-consent').check();
    await page.locator('#verify button[type=submit]').click();
    await page.waitForFunction(()=>!document.getElementById('reauth').open);
    assert.equal(await recheck.isDisabled(),true);
    assert.deepEqual(actions,[{account,action:'recheck_access',confirm:true}]);
    await page.waitForFunction(()=>[...document.querySelectorAll('#review-body button')]
        .some(b=>b.textContent==='Recheck exchange access' && !b.disabled),null,{timeout:16000});
    await recheck.click();
    await page.locator('#admin-password').fill(password);
    await page.locator('#review-consent').check();
    await page.locator('#verify button[type=submit]').click();
    await page.locator('#review-body .op-top').first().filter({hasText:'Ready'}).waitFor();
    assert.deepEqual(actions,Array.from({length:2},()=>({account,action:'recheck_access',confirm:true})));
    assert.equal(await recheck.count(),0);
    assert.deepEqual(errors,[]);
    assert.equal(await page.locator('#error').isVisible(),false);
    console.log('PASS Access button requires consent and authentication, respects failed-retry cooldown, and clears after recovery');
} finally { await browser.close(); }
