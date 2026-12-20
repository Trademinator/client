import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright-core';

const {port,password}=JSON.parse(readFileSync(0,'utf8'));
const url='http://127.0.0.1:'+port;
const browser=await chromium.launch({executablePath:process.env.M61G_CHROME || undefined});
const errors=[];
const actions=[];
const page=await browser.newPage({viewport:{width:1360,height:850},serviceWorkers:'block'});
page.setDefaultTimeout(6500);
page.on('pageerror',e=>errors.push(e.message));
page.on('websocket',ws=>{
    assert.equal(ws.url(),'ws://127.0.0.1:'+port+'/ws');
    ws.on('framesent',({payload})=>{
        const {command,args}=JSON.parse(payload);
        if(command==='reviews.action') actions.push(args.action);
    });
});
await page.route('**/*',route=>{
    if(new URL(route.request().url()).origin===url) return route.continue();
    errors.push('Unexpected external request');
    return route.abort();
});
const find=selector=>page.locator(selector);
const click=selector=>find(selector).click();
const visible=selector=>find(selector).waitFor({state:'visible'});
const contains=async (selector,value)=>{
    await find(selector).filter({hasText:value}).first().waitFor({state:'visible'});
};
const check=async name=>{
    assert.deepEqual(errors,[]);
    assert.equal(await find('#error').isVisible(),false,await find('#error').textContent());
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Horizontal overflow on '+name);
    console.log('PASS '+name);
};
async function navigate(name){
    if(!await find('#nav').isVisible()) await click('#nav-toggle');
    const tab=['activity','instance'].includes(name)?'#'+name+'-tab':'[data-page="'+name+'"]';
    await click(tab);
    await find(tab+'[aria-current="page"]').waitFor({state:'attached'});
}
async function login(){
    await find('#password').fill(password);
    await click('#login button');
    await contains('#ops-content','Live execution disabled');
    assert.equal(await find('#password').inputValue(),'');
}
try {
    await page.goto(url);
    await visible('#password');
    assert.equal(await find('#workspace').isVisible(),false);
    await login();
    assert.deepEqual(await find('.op-metric strong').allTextContents().then(a=>a.slice(0,3)),['1','2','1']);
    await contains('#ops-content','2432.125');
    await contains('#ops-content','2401.025');
    await check('Desktop authenticated dashboard with Main, Backup and one partial fill');
    await navigate('markets');
    await find('#ops-mode').selectOption('live');
    assert.equal(await find('#ops-content').getByText('ETH/USD').count(),0);
    await find('#ops-mode').selectOption('paper');
    await find('#ops-query').fill('nonexistent');
    assert.equal(await find('#ops-content').getByText('ETH/USD').count(),0);
    await find('#ops-query').fill('eth');
    await find('#ops-content').getByText('ETH/USD').click();
    await find('.tm-chart canvas').first().waitFor();
    await contains('.tm-level','Main');
    assert.equal((await find('#ops-content').innerText()).includes('fixture-regression'),false);
    await page.getByRole('button',{name:'Recent matched sales'}).click();
    await click('.op-sale summary');
    await contains('.op-sale','lot-03');
    await check('Mode and symbol filters, market evidence and matched sale lot');
    await find('#ops-content .op-top button').first().click();
    await find('#ops-query').fill('');
    await find('#ops-mode').selectOption('');
    await navigate('orders');
    await contains('tr','Partially filled');
    await contains('tr','0.625');
    await contains('tr','backup-002');
    await navigate('wallets');
    await contains('#ops-content','123.000001');
    await navigate('decisions');
    await contains('#ops-content','91.00%');
    await check('Order remainder, precise wallet balance and decision confidence');
    await navigate('activity');
    await click('#toggle');
    await contains('#toggle','Resume');
    await click('#toggle');
    await contains('#toggle','Pause');
    await navigate('instance');
    await contains('#credit-summary','321');
    await visible('#sessions li');
    await check('Activity pause and resume, session list and credits');
    await page.reload();
    await contains('#ops-content','ETH/USD');
    await page.setViewportSize({width:390,height:844});
    await check('Session resumes after reload at mobile width');
    await navigate('warnings');
    await click('#ops-content button:has-text("kraken")');
    await contains('#review-body','ETHW');
    const reject=find('#review-body').getByRole('button',{name:'Reject classification'}).first();
    await reject.click();
    await find('#review-reason').fill('Cancelled');
    await find('#review-consent').check();
    await click('#cancel');
    await click('#review-close');
    assert.deepEqual(actions,[]);
    await check('Mobile warning opens Kraken evidence and cancellation sends no action');
    // Keep a second operator's original ticket open while the first makes a decision.
    const other=await browser.newPage({viewport:{width:1280,height:800}});
    other.setDefaultTimeout(6500);
    other.on('pageerror',e=>errors.push(e.message));
    await other.goto(url);
    await other.fill('#password',password);
    await other.click('#login button');
    await other.click('[data-page="reviews"]');
    await other.click('#ops-content button:has-text("Review account")');
    await other.getByRole('button',{name:'Reject classification'}).first().click();
    await other.fill('#review-reason','Stale review');
    await other.check('#review-consent');
    await other.fill('#admin-password',password);
    await page.bringToFront();
    await navigate('reviews');
    await click('#ops-content button:has-text("Review account")');
    await reject.click();
    assert.equal(await find('#review-reason').inputValue(),'');
    assert.equal(await find('#review-consent').isChecked(),false);
    await find('#review-reason').fill('Synthetic review');
    await find('#admin-password').fill(password);
    await click('#verify button[type=submit]');
    assert.equal(await find('#review-consent').evaluate(n=>n.validity.valueMissing),true);
    assert.deepEqual(actions,[]);
    await find('#review-consent').check();
    await click('#verify button[type=submit]');
    await contains('#review-body','Classification rejected');
    assert.deepEqual(actions,['reject']);
    await check('Fresh consent and reauthentication allow one synthetic rejection');
    await other.bringToFront();
    await other.click('#verify button[type=submit]');
    await other.locator('#reauth-error').filter({hasText:'evidence has changed'}).waitFor();
    await other.close();
    await page.bringToFront();
    await check('Concurrent browser cannot save a superseded review');

    await click('#review-close');
    await navigate('reviews');
    await click('#ops-content button:has-text("Review account")');
    await reject.click();
    await find('#review-reason').fill('Interrupted');
    await find('#admin-password').fill(password);
    await find('#review-consent').check();
    // Close the actual browser WebSocket without navigating or clearing the session.
    await page.evaluate(()=>socket.close());
    await find('#reauth').waitFor({state:'hidden'});
    await contains('#ops-content','Live execution disabled');
    assert.equal(await find('#admin-password').inputValue(),'');
    assert.equal(await find('#review-reason').inputValue(),'');
    assert.equal(await find('#review-body').textContent(),'');
    assert.deepEqual(actions,['reject']);
    await check('Reconnect clears private fields and never resubmits an interrupted action');
    await click('#logout');
    await visible('#password');
    await page.reload();
    await visible('#password:enabled');
    assert.equal(await find('#workspace').isVisible(),false);
    assert.equal(await find('#review-body').textContent(),'');
    await check('Sign-out prevents session resumption');
} catch(error) {
    console.error('Page errors',errors,'UI status',await find('#error,#ops-notice,#reauth-error,#login-error').allTextContents());
    throw error;
} finally {
    await page.close();
    await browser.close();
}
