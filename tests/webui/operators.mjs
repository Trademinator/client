import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';
const {password,ports}=JSON.parse(readFileSync(0,'utf8'));
const browser=await chromium.launch({executablePath:process.env.M61G_CHROME||undefined,slowMo:120});
const context=await browser.newContext({viewport:{width:1360,height:950},serviceWorkers:'block'});
const allowed=new Set(ports.map(p=>'http://127.0.0.1:'+p));
const errors=[];
await context.route('**/*',route=>{
    if(allowed.has(new URL(route.request().url()).origin))return route.continue();
    errors.push('External request');return route.abort();
});
context.on('page',page=>{
    page.on('pageerror',e=>errors.push(e.message));
    page.on('dialog',d=>d.accept());
    page.setDefaultTimeout(7000);
});
async function login(page){
    await page.locator('#password').fill(password);await page.locator('#login button').click();
    await page.locator('#workspace').waitFor({state:'visible'});
    await page.locator('#instance-tab').click();
    await page.locator('#operator-select').waitFor();
}
async function proof(page){
    await page.locator('#reauth[open]').waitFor();
    await page.locator('#admin-password').fill(password);
    await page.locator('#verify button[type=submit]').click();
    await page.locator('#reauth').waitFor({state:'hidden'});
}
async function select(page,id){
    await page.locator('#operator-select').selectOption(id);
    await page.waitForFunction(id=>document.querySelector('#operator-select')?.value===id&&document.querySelector('#operator-read'),id);
}
async function download(page,button){
    const [file]=await Promise.all([page.waitForEvent('download'),button.click()]);
    return readFileSync(await file.path());
}
const page=await context.newPage();
try{
    await page.goto('http://127.0.0.1:'+ports[0]+'/');await login(page);
    await page.locator('#operator-read').click();
    await page.locator('#operator-report-result table').waitFor();
    assert.ok(!(await page.locator('#operator-report-result').innerText()).includes('999999'));
    assert.ok(!(await page.locator('#operator-report-result').innerText()).includes('wallet'));
    console.log('PASS Observer preview hides balances, orders and other accounts');

    await select(page,'202');
    await page.locator('#operator-report').selectOption('orders');
    const json=JSON.parse((await download(page,page.locator('#operator-export-json'))).toString());
    assert.equal(json.operator,'202');assert.equal(json.data.orders[0].price,'12.34567890123456789');
    assert.ok(!JSON.stringify(json).includes('owner-only'));
    const csv=(await download(page,page.locator('#operator-export-csv'))).toString();
    assert.ok(csv.includes('12.34567890123456789')&&!csv.includes('owner-only'));
    const pdf=(await download(page,page.locator('#operator-export-pdf'))).toString();
    assert.ok(pdf.startsWith('%PDF-1.4')&&pdf.includes('12.34567890123456789'));
    await page.locator('#operator-report').selectOption('performance');
    await page.locator('#operator-read').click();
    await page.getByRole('heading',{name:/Source 1.*performance.*Partial/}).waitFor();
    assert.ok((await page.locator('#operator-report-result').innerText()).includes('0.1234567890123456789'));
    console.log('PASS Scoped JSON/CSV/PDF exports preserve exact source amounts and partial performance');

    await select(page,'101');
    await page.locator('#operator-report').selectOption('charts');
    const png=await download(page,page.locator('#operator-export-png'));
    assert.equal(png.subarray(1,4).toString(),'PNG');
    await page.locator('#operator-context-clear').click();await proof(page);
    await page.waitForFunction(()=>document.querySelector('#operator-context')?.textContent==='[]'||document.querySelector('#operator-context')?.textContent==='{}');
    await page.locator('#operator-target').selectOption('0');await page.locator('#operator-symbol').selectOption('BTC/USD');
    await page.locator('#operator-context-save').click();await proof(page);
    await page.waitForFunction(()=>document.querySelector('#operator-context')?.textContent.includes('BTC/USD'));
    console.log('PASS Candle PNG and scoped context reset/save use real controls');

    const pairing=await page.locator('#operator-pairing option').nth(1).getAttribute('value');
    await page.locator('#operator-pairing').selectOption(pairing);
    await page.locator('#operator-label').fill('New observer');
    await page.locator('#operator-approve').click();await proof(page);
    await page.waitForFunction(()=>document.querySelector('#operator-select')?.value==='303');
    assert.equal(await page.locator('#operator-label').inputValue(),'New observer');
    await page.locator('#operator-role').selectOption('Accountant');
    await page.locator('#operator-save').click();await proof(page);
    await page.waitForFunction(()=>document.querySelector('#operator-role')?.value==='Accountant');
    await page.locator('#operator-revoke').click();await proof(page);
    await page.locator('#operator-select option').filter({hasText:'303 · Revoked'}).waitFor({state:'attached'});
    console.log('PASS Verified pending identity approval, role change and revocation require existing fresh proof');

    await select(page,'101');
    await page.locator('#operator-instance-url').fill('http://127.0.0.1:'+ports[1]+'/');
    const [peer]=await Promise.all([page.waitForEvent('popup'),page.locator('#operator-connect').click()]);
    await login(peer);await peer.locator('#operator-share').click();
    await page.locator('#operator-peer-results').getByRole('heading',{name:/READY/}).waitFor();
    await page.locator('#operator-report').selectOption('overview');
    await page.locator('#operator-collect').click();
    await page.locator('#operator-peer-results').getByRole('heading',{name:/Source 2.*COMPLETED/}).waitFor();
    const shared=await page.locator('#operator-peer-results').innerText();
    assert.ok(shared.includes('Permitted 2')&&!shared.includes('Forbidden 2')&&!shared.includes('999999'));
    const remote=JSON.parse((await download(page,page.locator('#operator-peer-results').getByRole('button',{name:'Export JSON',exact:true}))).toString());
    assert.equal(remote.instance.name,'Source 2');assert.equal(remote.operator,'101');
    await page.evaluate(()=>{
        const p=ReportHub.entries()[0];
        window.dispatchEvent(new MessageEvent('message',{origin:'https://untrusted.example',source:p.window,data:{
            tag:'trademinator-scoped-reports-v1',nonce:p.nonce,type:'revoked'}}));
    });
    assert.ok((await page.locator('#operator-peer-results').innerText()).includes('COMPLETED'));
    console.log('PASS Independent authenticated instances, explicit source consent, scoped grouping, fresh remote exports and origin checks');

    await peer.locator('#operator-revoke').click();await proof(peer);
    await page.locator('#operator-peer-results').getByRole('heading',{name:/DENIED/}).waitFor();
    assert.equal(await page.locator('#operator-peer-results table').count(),0);
    await peer.close();
    await page.locator('#operator-collect').click();
    await page.locator('#operator-peer-results').getByRole('heading',{name:/OFFLINE/}).waitFor();
    console.log('PASS Source revocation clears received reports; offline source remains distinct from denial');
    await page.locator('#logout').click();
    assert.equal(await page.locator('#operator-panel').textContent(),'');
    assert.deepEqual(errors,[]);
    console.log('PASS Sign-out clears operator data and report channels; no external requests');
}catch(e){console.log('DIAGNOSTIC',await page.evaluate(()=>({selected:document.querySelector('#operator-select')?.value,notice:document.querySelector('#operator-notice')?.textContent,error:document.querySelector('#error')?.textContent,read:!!document.querySelector('#operator-read')})),errors);throw e;}finally{await browser.close();}
