'use strict';
const el = id => document.getElementById(id);
const text = (tag, value, css) => {
    const item = document.createElement(tag);
    if (css) item.className = css;
    if(value instanceof Node)item.append(value);else item.textContent = value;
    return item;
};
const filterNames = ['search', 'severity', 'exchange', 'market', 'event'];
const pending = new Map();
let socket, reconnectTimer, statusTimer, filterTimer;
let delay = 1000, sequence = 0, revision = 0;
let pendingCommercial;
CreditPriority.init();
let hello, statusInfo, active = false, paused = false, targetSession;
let messages = {connected: 'Connected', connecting: 'Connecting', disconnected: 'Disconnected', failed: 'The request failed.'};
const t = key => Object.hasOwn(messages, key) ? messages[key] : key;
const displayError = (id, error) => {
    el(id).hidden = !error;
    el(id).textContent = error ? t(Object.hasOwn(messages, error.message) ? error.message : 'failed') : '';
};

// Keep the bearer scoped to this origin and instance. Never retain the password or TOTP.
function storage(name, key, value) {
    try {
        if (value === undefined) return window[name].getItem(key);
        if (value === null) window[name].removeItem(key);
        else window[name].setItem(key, value);
    } catch { /* Storage can be disabled. The socket still works. */ }
}
const tokenKey = () => 'trademinator.session.' + hello.instance.id;
function forget() {
    storage('sessionStorage', tokenKey(), null);
    storage('localStorage', tokenKey(), null);
}

// The portal sidebar stays open on desktop and opens on demand on narrow screens.
const compactNav = matchMedia('(max-width: 991.98px)');
function setNavigation(open) {
    const expanded = active && open;
    el('nav').hidden = !expanded;
    el('nav-toggle').setAttribute('aria-expanded', String(expanded));
    document.body.classList.toggle('nav-open', expanded);
}
function syncNavigation() {
    setNavigation(!compactNav.matches && storage('localStorage', 'trademinator.sidebar') !== 'collapsed');
}
el('nav-toggle').onclick = () => {
    const show = el('nav').hidden;
    setNavigation(show);
    if (!compactNav.matches) storage('localStorage', 'trademinator.sidebar', show ? 'open' : 'collapsed');
};
compactNav.addEventListener('change', syncNavigation);
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && compactNav.matches && !el('nav').hidden) {
        setNavigation(false);
        el('nav-toggle').focus();
    }
});
document.addEventListener('click', event => {
    if (compactNav.matches && !el('nav').hidden && !event.target.closest('#nav, #nav-toggle')) {
        setNavigation(false);
    }
});

async function rpc(command, args = {}, proceed = ()=>true) {
    const timed=['operations.snapshot','chart.preferences','chart.read'].includes(command);
    const start=performance.now();
    let frames=0,ok=false;
    try {
        const result=await pollFrames(command,args,proceed,()=>frames++);
        ok=true;
        return result;
    } finally {
        if(timed) {
            // Bounded diagnostic history. No identifiers, prices or response payloads.
            const log=window.tmChartTimings??=[];
            log.push({command,part:args.part||'',frames,ok,ms:Math.round(performance.now()-start)});
            if(log.length>100)log.shift();
        }
    }
}
async function pollFrames(command,args,proceed,count) {
    const connection=socket, until=Date.now()+60000;
    let delay=command==='chart.read' && args.part==='preview'?75:450;
    while(true) {
        count();
        const data=await requestFrame(command,args);
        if(!data?.pending_read) return data;
        await new Promise(resolve=>setTimeout(resolve,delay));
        delay=Math.min(1100,delay+150);
        if(!proceed()||connection!==socket||!active||Date.now()>until) throw new Error('visual_busy');
    }
}
function requestFrame(command, args) {
    return new Promise((resolve, reject) => {
        if (socket?.readyState !== WebSocket.OPEN) return reject(new Error('disconnected'));
        const id = String(++sequence);
        const timer = setTimeout(() => {
            pending.delete(id);
            reject(new Error('disconnected'));
            socket.close();
        }, 15000);
        pending.set(id, {resolve, reject, timer});
        socket.send(JSON.stringify({v: 1, id, command, args}));
    });
}

function receive(event) {
    let message;
    try { message = JSON.parse(event.data); } catch { socket.close(); return; }
    if (message?.v !== 1) return;
    if (message.event === 'operators.changed') {
        OperatorUI.invalidate();
        return;
    }
    if (message.event === 'activity') {
        if (active) operations.changed();
        if (active && !paused) appendEvent(message.data);
        return;
    }
    const request = pending.get(message.id);
    if (!request) return;
    clearTimeout(request.timer);
    pending.delete(message.id);
    if (message.ok) request.resolve(message.data);
    else {
        if (active && message.error === 'authentication_required') {
            forget();
            lock();
            displayError('login-error', new Error('authentication_required'));
        }
        request.reject(new Error(message.error));
    }
}

function setConnection(state) {
    el('connection').textContent = t(state);
    el('connection').classList.toggle('online', state === 'connected');
    el('retry').hidden = state !== 'disconnected';
}

async function translate(locale) {
    const data = await rpc('hello', locale ? {locale} : {});
    hello = data;
    // An older running listener may still have the previous language catalogue in memory.
    messages = {navigation: 'Navigation', platform: 'Platform', toggle_navigation: 'Toggle navigation', ...data.messages};
    document.documentElement.lang = data.locale.replaceAll('_', '-');
    document.title = data.instance.name + ' · ' + t('app.title');
    document.querySelectorAll('[data-i18n]').forEach(node => node.textContent = t(node.dataset.i18n));
    document.querySelectorAll('.instance-name').forEach(node => node.textContent = data.instance.name);
    document.querySelectorAll('[placeholder]').forEach(node => node.placeholder = t('any'));
    el('language').replaceChildren(...data.locales.map(code => new Option(code.toUpperCase(), code)));
    el('language').value = data.locales.includes(data.locale) ? data.locale : 'en';
    el('logout').setAttribute('aria-label', t('sign_out'));
    el('nav').setAttribute('aria-label', t('navigation'));
    el('nav-toggle').setAttribute('aria-label', t('toggle_navigation'));
    el('language').disabled = false;
    el('market-refresh').hidden = data.market_refresh !== true;
    el('setup').hidden = data.configured;
    el('hint').hidden = el('login').hidden = !data.configured;
    el('otp').hidden = !data.totp;
    el('code').required = data.totp;
    setConnection('connected');
    if (active) {
        streamState();
        operations.render();
        renderStatus();
        for (const tag of el('events').querySelectorAll('[data-level]')) tag.textContent = t(tag.dataset.level);
        if (!el('instance').hidden) await refresh();
    }
}

async function openSession() {
    try {
        const preferred = storage('localStorage', 'trademinator.locale');
        try { await translate(preferred); }
        catch (error) {
            if (!preferred || error.message !== 'invalid_arguments') throw error;
            storage('localStorage', 'trademinator.locale', null);
            await translate();
        }
        delay = 1000;
        if (!hello.configured) return;
        const token = storage('sessionStorage', tokenKey()) || storage('localStorage', tokenKey());
        if (token) {
            try {
                await rpc('auth.resume', {token});
                enter();
                return;
            } catch (error) {
                if (error.message !== 'disconnected') forget();
                displayError('login-error', error);
            }
        }
        el('credentials').disabled = false;
        el('password').focus();
    } catch (error) {
        displayError('login-error', error);
        socket.close();
    }
}

function connect() {
    clearTimeout(reconnectTimer);
    setConnection('connecting');
    socket = new WebSocket((location.protocol === 'https:' ? 'wss://' : 'ws://') + location.host + '/ws');
    socket.onopen = openSession;
    socket.onmessage = receive;
    socket.onclose = () => {
        for (const request of pending.values()) {
            clearTimeout(request.timer);
            request.reject(new Error('disconnected'));
        }
        pending.clear();
        lock();
        el('credentials').disabled = el('language').disabled = true;
        setConnection('disconnected');
        reconnectTimer = setTimeout(connect, delay);
        delay = Math.min(delay * 2, 15000);
    };
}

function lock() {
    active = false;
    el('disclosure-warning').hidden = true;
    el('disclosure-profile').removeAttribute('href');
    OperatorUI.reset();
    operations.reset();
    el("order-detail")?.remove();
    pendingCommercial = null;
    targetSession = null;
    paused = false;
    CreditPriority.reset();
    revision++;
    clearInterval(statusTimer);
    clearTimeout(filterTimer);
    setNavigation(false);
    el('nav-toggle').hidden = el('workspace').hidden = el('logout').hidden = true;
    el('gate').hidden = false;
    el('reauth').close();
    el('detail').close();
    el('login').reset();
    el('filters').reset();
    el('filter-switch').setAttribute('aria-expanded', 'false');
    el('news-checks')?.replaceChildren();
    for (const key of ['credit-summary', 'credit-warning', 'credit-markets', 'credit-activity', 'priority-status', 'access', 'payload', 'properties', 'sessions', 'instances', 'events', 'exchange-names', 'market-names', 'event-names', 'mode']) {
        el(key).replaceChildren();
    }
    statusInfo = null;
    displayError('error');
    displayError('login-error');
    el('credentials').disabled = !hello?.configured;
}

function report(error) {
    if (active) displayError('error', error);
}
function enter() {
    active = true;
    rpc('backup.cpu').then(data => { if (active) el('cpu-limit').value = data.percent; }).catch(report);
    el('login').reset();
    el('gate').hidden = true;
    el('nav-toggle').hidden = el('workspace').hidden = el('logout').hidden = false;
    syncNavigation();
    operations.open('dashboard');
    if (hello.operator_management) OperatorUI.start({rpc,instance:hello.instance,active:()=>active,mutate:operatorMutation});
    updateStatus().catch(report);
    refreshDisclosureWarning().catch(report);
    statusTimer = setInterval(() => {
        updateStatus().catch(report);
        if (!el('instance').hidden && !document.activeElement?.closest('#priority-form')) refreshCredits().catch(report);
        else refreshDisclosureWarning().catch(report);
    }, 10000);
    subscribe().catch(report);
}

function proof(prefix = '') {
    const password = el(prefix + 'password'), code = el(prefix + 'code');
    const result = {password: password.value};
    if (code) {
        result.code = code.value;
        code.value = '';
    }
    password.value = '';
    return result;
}

el('login').onsubmit = async event => {
    event.preventDefault();
    displayError('login-error');
    el('credentials').disabled = true;
    const remember = el('remember').checked;
    try {
        const result = await rpc('auth.login', {...proof(), remember});
        forget();
        storage(remember ? 'localStorage' : 'sessionStorage', tokenKey(), result.token);
        enter();
    } catch (error) {
        displayError('login-error', error);
        el('credentials').disabled = socket.readyState !== WebSocket.OPEN;
        el('password').focus();
    }
};
el('logout').onclick = async () => {
    forget();
    lock();
    el('credentials').disabled = true;
    try { await rpc('auth.logout'); } catch { /* Close this socket even if logout failed. */ }
    socket.close();
};
el('language').onchange = async () => {
    el('language').disabled = true;
    try {
        await translate(el('language').value);
        storage('localStorage', 'trademinator.locale', hello.locale);
    } catch (error) { displayError(active ? 'error' : 'login-error', error); }
    finally { el('language').disabled = false; }
};
el('retry').onclick = connect;
el('reload').onclick = () => location.reload();

function showInstance(show) {
    operations.hide();
    if (compactNav.matches && !el('nav').hidden) {
        setNavigation(false);
        el('nav-toggle').focus();
    }
    el('instance').hidden = !show;
    el('stream').hidden = show;
    el(show ? 'instance-tab' : 'activity-tab').setAttribute('aria-current', 'page');
    el(show ? 'activity-tab' : 'instance-tab').removeAttribute('aria-current');
    if (show) { refresh().catch(report); if(hello.operator_management) OperatorUI.open().catch(report); }
}
el('activity-tab').onclick = () => showInstance(false);
el('instance-tab').onclick = () => showInstance(true);
// Only an explicit button press requests a market check. The worker reports results through Activity.
async function manualRefresh(event) {
    const button = event.currentTarget;
    if (!active || button.disabled) return;
    button.disabled = true;
    displayError('error');
    try {
        const tasks = [];
        if (button.id === 'refresh') tasks.push(refresh());
        if (hello.market_refresh) tasks.push(rpc('market.refresh'));
        await Promise.all(tasks);
        if (active && hello.market_refresh) {
            button.querySelector('span').textContent = t('refresh_requested');
            await new Promise(resolve => setTimeout(resolve, 2000));
        }
    } catch (error) { report(error); }
    finally {
        button.querySelector('span').textContent = t('refresh');
        button.disabled = false;
    }
}
el('refresh').onclick = el('market-refresh').onclick = manualRefresh;

async function updateStatus() {
    const result = await rpc('status');
    if (active) {
        operations.status(result);
        statusInfo = result;
        renderStatus();
    }
}
function renderStatus() {
    if (!statusInfo) return;
    const {mode, state, uptime_seconds, version, trading_enabled, admin_active} = statusInfo;
    const label = t(mode === 'paper_trading' ? 'paper' : mode);
    el('mode').textContent = label;
    el('mode').classList.toggle('live-risk', !!trading_enabled);
    el('access').textContent=ClientView.tr(admin_active?'admin_session':'monitor_session',admin_active?'Admin session':'Monitoring session');
    el('access').title=ClientView.tr('access_help','Sensitive actions require a fresh password. Session access does not enable trading.');
    const total = Math.floor(uptime_seconds);
    const uptime = [Math.floor(total / 3600), Math.floor(total / 60) % 60, total % 60]
        .map(part => String(part).padStart(2, '0')).join(':');
    const values = {
        name: hello.instance.name, instance_id: hello.instance.id, address: hello.instance.url,
        version, state: t(state), mode: label, uptime, session: t(admin_active ? 'admin' : 'monitor'),
        totp: t(hello.totp ? 'enabled' : 'disabled')
    };
    el('properties').replaceChildren();
    for (const [key, value] of Object.entries(values)) {
        el('properties').append(text('dt', t(key)), text('dd', value ?? t('unknown')));
    }
}

async function refresh() {
    displayError('error');
    refreshCredits().catch(report);
    const [, {sessions}, instances] = await Promise.all([updateStatus(), rpc('auth.sessions'), rpc('instances.list')]);
    if (!active) return;
    el('sessions').replaceChildren();
    for (const session of sessions) {
        const row = text('li', '');
        const data = text('div', new Date(session.created_at).toLocaleString());
        data.append(text('small', session.current ? t('current') : session.id.slice(0, 10)));
        row.append(data);
        if (!session.current) {
            const button = text('button', t('revoke'), 'btn btn-sm btn-outline-danger');
            button.onclick = () => {
                if (!confirm(t('confirm_revoke'))) return;
                pendingCommercial = null;
                targetSession = session.id;
                displayError('reauth-error');
                el('reauth').showModal();
            };
            row.append(button);
        }
        el('sessions').append(row);
    }
    el('instances').replaceChildren();
    const seen = new Set();
    for (const item of [hello.instance, ...instances.local, ...instances.saved]) {
        let url;
        try { url = new URL(item.url); } catch { continue; }
        if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password || seen.has(url.origin)) continue;
        seen.add(url.origin);
        const row = text('li', '');
        const link = text(seen.size === 1 ? 'strong' : 'a', item.name);
        if (link.tagName === 'A') {
            link.href = url.origin;
            link.rel = 'noopener noreferrer';
        }
        link.append(text('small', url.origin));
        row.append(link);
        el('instances').append(row);
    }
}
el('cancel').onclick = () => el('reauth').close();
el('reauth').onclose = () => {
    el('verify').reset();
    el('review-proof').hidden=true;
    el('review-summary').textContent='';
    for (const id of ['review-reason','review-consent','admin-code']) el(id).required=false;
    pendingCommercial = null;
    targetSession = null;
};
el('verify').onsubmit = async event => {
    event.preventDefault();
    const id = targetSession;
    const action = pendingCommercial;
    const button = el('verify').querySelector('button');
    button.disabled = true;
    try {
        if (action?.command==='reviews.action' && el('review-reason').required) {
            const reason=el('review-reason').value.trim();
            if (!reason || new TextEncoder().encode(reason).length>512) throw new Error('review_reason_required');
            action.args.reason=reason;
        }
        await rpc('auth.reauthenticate', proof('admin-'));
        if (!el('reauth').open || id !== targetSession || action !== pendingCommercial) return;
        if (action) {
            if (action.command.startsWith('operators.')) {
                const result=await rpc(action.command,action.args);
                el('reauth').close();action.done(result);return;
            }
            if (action.command==='wallets.deposit' || action.command==='wallets.reset') {
                const result=await rpc(action.command,action.args);
                el('reauth').close();action.done(result);return;
            }
            if (action.command==='reviews.action' || action.command==='reviews.import') {
                await rpc(action.command,action.args);
                if (active && el('reauth').open && pendingCommercial===action) {
                    el('reauth').close();
                    action.done();
                    operations.changed();
                }
                return;
            }
            if (action.command === 'market.evaluate') {
                await rpc(action.command, action.args);
                el('reauth').close();
                return;
            }
            if (action.command === 'backup.configure') {
                const result = await rpc(action.command, action.args);
                el('cpu-status').textContent = 'Saved ' + ClientView.decimal(result.percent) + '%';
                el('reauth').close();
                return;
            }
            await rpc(action.command, action.args);
            CreditPriority.queued(action.command);
            pendingCommercial = null;
            el('credit-warning').textContent = t('commercial_queued');
            setTimeout(() => refreshCredits().catch(report), 2000);
        } else { await rpc('auth.revoke', {id, confirm: true}); }
        el('reauth').close();
        refresh().catch(report);
    } catch (error) { displayError('reauth-error', error); }
    finally { button.disabled = false; }
};

async function refreshDisclosureWarning() {
    const data = await rpc('credits');
    if (active) updateDisclosureWarning(data);
}

function updateDisclosureWarning(data) {
    const warning = el('disclosure-warning');
    const link = el('disclosure-profile');
    warning.hidden = !data.checked_at || data.live_disclosures_current === true;
    link.removeAttribute('href');
    try {
        const url = new URL(data.profile_url);
        if (['https:', 'http:'].includes(url.protocol) && !url.username && !url.password) link.href = url.href;
    } catch (_) { /* Keep the warning visible if no valid profile URL is available. */ }
}

async function refreshCredits() {
    const data = await rpc('credits');
    if (!active) return;
    updateDisclosureWarning(data);
    await refreshNews();
    if (!active) return;
    el('credit-summary').textContent = t('credit_balance') + ': ' + (data.balance == null ? t('unknown') : ClientView.decimal(data.balance))
        + ' · ' + t('estimated_hours') + ': ' + ClientView.decimal(data.estimated_hours);
    const coverage = data.coverage;
    if (coverage?.renewing) {
        const date = at => at === null ? t('beyond_forecast') : new Date(at * 1000).toLocaleString();
        el('credit-summary').textContent += ' · ' + t('renewing_markets') + ': ' + coverage.renewing
            + ' · ' + t('first_coverage_loss') + ': ' + date(coverage.first_at)
            + ' · ' + t('last_coverage_loss') + ': ' + date(coverage.last_at);
        if (coverage.affected) el('credit-summary').textContent += ' · ' + t('affected_markets') + ': '
            + coverage.affected + ' (' + coverage.first_market + ')';
    }
    el('credit-warning').textContent = data.last_action?.state === 'failed' ? data.last_action.message
        : (data.warning ? t(data.warning) : (data.pending ? t('commercial_queued') : ''));
    if (coverage?.notice) {
        el('credit-warning').textContent += ' ' + coverage.notice.title + '. ' + coverage.notice.message;
    }
    if (data.fallback_required) {
        el('credit-warning').textContent += ' ' + t('fallback_required');
    }
    if (data.checked_at && data.live_disclosures_current !== true) {
        el('credit-warning').textContent += ' ' + t('live_disclosures_required');
    }
    CreditPriority.update(data);
    el('credit-activity').replaceChildren(...data.recent_activity.map(item => text('li', item.created_at + ' · ' + ClientView.decimal(item.delta) + ' · ' + item.reason)));
}
async function refreshNews() {
    let panel = el('news-checks');
    if (!panel) {
        panel = document.createElement('section');
        panel.id = 'news-checks';
        el('credit-activity').after(panel);
    }
    let data;
    try { data = await rpc('news.status'); }
    catch { panel.replaceChildren(); return; }
    if (!active) return;
    const stamp = ms => ms ? new Date(ms).toLocaleString() : '—';
    panel.replaceChildren(text('h3', 'Extra intelligence checks'),
        text('p', 'News only changes when the Client checks. Live checks can lead to real orders under the usual trading rules.'));
    function toggle(mode, subscription, enabled, label) {
        const button = text('button', label + (enabled ? ' · On' : ' · Off'));
        button.type = 'button';
        button.className = 'btn btn-outline-secondary';
        button.onclick = () => {
            if (!window.confirm((enabled ? 'Disable ' : 'Enable ') + label + '?')) return;
            commercialAction('news.configure', {mode, subscription, value: enabled ? 'off' : 'on', confirm: true});
        };
        panel.append(button);
    }
    for (const mode of ['paper','live']) toggle(mode, '*', data[mode], mode + ' news checks');
    for (const row of data.markets) {
        panel.append(text('p', row.exchange + ' · ' + row.symbol + ' · ' + row.selected_period +
            ' · Next regular ' + stamp(row.next_regular_ms) + ' · News ' + stamp(row.news_ms)));
        toggle(row.mode, row.subscription_id, row.enabled, row.mode + ' permission for ' + row.exchange + ' ' + row.symbol);
    }
    const log = document.createElement('details');
    log.append(text('summary', 'Recent news checks'));
    for (const row of data.recent) log.append(text('p', [row.mode, row.exchange, row.symbol, row.selected_period,
        stamp(row.execute_at_ms), row.trigger, row.state, row.result].filter(Boolean).join(' · ')));
    panel.append(log);
}
function operatorMutation(command,args,done) {
    pendingCommercial={command,args:{...args,confirm:true},done};targetSession=null;
    displayError('reauth-error');el('reauth').showModal();
}
async function commercialAction(command, args) {
    try {
        await rpc(command, args);
        CreditPriority.queued(command);
        el('credit-warning').textContent = t('commercial_queued');
        setTimeout(() => refreshCredits().catch(report), 2000);
    } catch (error) {
        if (error.message !== 'reauthentication_required') { report(error); return; }
        pendingCommercial = {command, args}; targetSession = null;
        displayError('reauth-error'); el('reauth').showModal();
    }
}
el('cpu-form').onsubmit = event => {
    event.preventDefault();
    pendingCommercial = {command:'backup.configure',args:{percent:el('cpu-limit').value}};
    targetSession = null;
    displayError('reauth-error');
    el('reauth').showModal();
};
el('priority-form').onsubmit = event => {
    event.preventDefault();
    const markets=CreditPriority.order();
    if(markets!==null) commercialAction('priority',{markets});
};

function streamState() {
    const count = el('events').childElementCount;
    el('count').textContent = count;
    el('empty').hidden = count > 0;
    const filtered = filterNames.filter(key => el(key).value.trim()).length;
    el('applied').textContent = filtered ? '(' + filtered + ')' : '';
    el('empty-title').textContent = t(filtered ? 'no_matches' : 'empty');
    el('empty-hint').textContent = t(filtered ? 'no_matches_hint' : 'empty_hint');
    el('stream-state').textContent = t(paused ? 'paused' : 'live');
    el('stream-state').classList.toggle('online', !paused);
    el('criteria').disabled = paused;
    const action = paused ? 'resume' : 'pause';
    el('toggle').querySelector('use').setAttribute('href', '#' + action);
    el('toggle').querySelector('span').textContent = t(action);
}
let detailTimer;
function exchangeLink(exchange,symbol) {
    if (!symbol?.includes('/')) return null;
    const [base,quote] = symbol.split('/').map(encodeURIComponent);
    const urls = {binance:'https://www.binance.com/en/trade/'+base+'_'+quote,
        kraken:'https://pro.kraken.com/app/trade/'+base.toLowerCase()+'-'+quote.toLowerCase(),
        cryptocom:'https://crypto.com/exchange/trade/'+base+'_'+quote,
        bitso:'https://bitso.com/alpha/markets/'+base.toLowerCase()+'_'+quote.toLowerCase(),
        ndax:'https://ndax.io/en/trade/'+base+quote};
    if (Object.hasOwn(urls,exchange)) {
        const link = text('a',t('ops.link'));
        link.href = urls[exchange]; link.target = '_blank'; link.rel = 'noreferrer noopener';
        return link;
    }
}
function marketDetail(record) {
    clearInterval(detailTimer);
    document.getElementById('order-detail')?.remove();
    if (record.event === 'live_market_evaluated' && !record.context.order_detail) {
        rpc('market.detail',{market:record.context.market_id}).then(detail => {
            if (active && el('detail').open && el('detail').dataset.at === record.at) {
                marketDetail({...record,context:{...record.context,order_detail:detail}});
            }
        }).catch(report);
        return;
    }
    const data = record.context?.order_detail;
    if (!data?.current) return;
    const box = document.createElement('section');
    box.id = 'order-detail';
    const fmt = ClientView.decimal;
    const pct = ClientView.percent;
    const countdown = text('small', '');
    const tick = () => {
        const seconds = Math.ceil((data.next - Date.now()) / 1000);
        countdown.textContent = seconds > 0 ? 'Next evaluation in ' + seconds + 's' : 'Evaluation due at ' + new Date(data.next).toLocaleTimeString();
    };
    tick();
    detailTimer = setInterval(tick, 1000);
    el('detail').onclose = () => clearInterval(detailTimer);
    box.dataset.scope = JSON.stringify([record.exchange,record.market,record.context.paper_run,record.context.account_id]);
    if (record.context.paper_run || record.context.account_id) {
        const mode = record.context.paper_run ? 'paper' : 'live';
        const evaluate = text('button', mode === 'live' ? 'Evaluate live orders' : 'Evaluate paper orders', 'btn btn-secondary');
        evaluate.type = 'button';
        evaluate.onclick = () => {
            if (!confirm('Evaluate ' + mode + ' ' + record.exchange + ' ' + record.market + '? This can place or cancel orders.')) return;
            pendingCommercial = {command:'market.evaluate',args:{exchange:record.exchange,symbol:record.market,mode,
                account:record.context.paper_run || record.context.account_id,confirm:true}};
            targetSession = null;
            el('detail').close();
            displayError('reauth-error');
            el('reauth').showModal();
        };
        box.append(evaluate);
    }
    box.append(text('h3', record.market + ' · Midpoint ' + fmt(data.current)), countdown);
    const venueLink=exchangeLink(record.exchange,record.market);
    if (venueLink) box.append(text('p',''),venueLink);
    for (const order of data.orders || []) {
        if (order.eta) box.append(text('small',order.role+' · estimated fill '+new Date(order.eta).toLocaleString()));
        const direction = +order.distance > 0 ? 'above' : +order.distance < 0 ? 'below' : 'at';
        box.append(text('p', order.role.toUpperCase() + ' · ' + order.side + ' ' + fmt(order.remaining) +
            ' at ' + fmt(order.price) + ' · ' + fmt(Math.abs(order.distance)) + ' (' + pct(Math.abs(order.percent)) + ') ' + direction + ' midpoint'));
    }
    box.append(text('h4', 'Realized ' + fmt(data.profit) + ' (' + pct(data.percent) + ')'));
    for (const sale of data.sales || []) {
        const node = document.createElement('details');
        node.append(text('summary', 'SELL ' + sale.id + ' · ' + fmt(sale.quantity) + ' · ' + fmt(sale.profit) + ' (' + pct(sale.percent) + ')'));
        for (const lot of sale.matches || []) {
            node.append(text('p', 'BUY ' + lot.lot_id + ' → ' + fmt(lot.quantity) + ' sold at ' + fmt(lot.price) +
                ' · ' + fmt(lot.remaining) + ' left · ' + fmt(lot.profit) + ' (' + pct(lot.percent) + ')'));
        }
        box.append(node);
    }
    const note = document.createElement('textarea');
    note.placeholder = 'Optional decision comment';
    const key = 'decision:' + JSON.stringify([record.run_id,record.market,record.at]);
    let feedback = {};
    try { feedback = JSON.parse(localStorage.getItem(key)) || {}; } catch {}
    note.value = feedback.comment || '';
    const status = text('small', feedback.rating || '');
    box.append(note);
    for (const rating of ['Good','Bad']) {
        const button = text('button', rating);
        button.type = 'button';
        button.onclick = () => {
            feedback = {market:record.market,run:record.run_id,at:record.at,rating,comment:note.value};
            try { localStorage.setItem(key,JSON.stringify(feedback)); status.textContent = rating; }
            catch { status.textContent = 'Browser storage unavailable'; }
        };
        box.append(button);
    }
    const download = text('button','Export feedback');
    download.type = 'button';
    download.onclick = () => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([JSON.stringify(feedback)], {type:'application/json'}));
        link.download = 'decision-feedback.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href),1000);
    };
    box.append(status,download);
    el('payload').before(box);
}

function eventRow(record) {
    const row = document.createElement('tr');
    const at = new Date(record.at);
    const time = text('td', at.toLocaleTimeString([], {hourCycle:'h23'}));
    time.title = at.toLocaleString();
    const level = text('span', t(record.level), 'level');
    level.dataset.level = record.level;
    const details = text('button', record.event, 'event-link');
    details.title = t('details');
    row.onclick = () => {
        el('detail').dataset.at = record.at;
        marketDetail(record);
        el('payload').textContent = JSON.stringify(record, null, 2);
        el('detail').showModal();
    };
    row.append(time);
    row.insertCell().append(level);
    row.insertCell().append(details);
    row.append(text('td', record.exchange || '—'), text('td', record.market || '—'), text('td', record.message));
    for (const key of ['exchange','market','event']) {
        const list = el(key + '-names');
        if (record[key] && list.options.length < 100 && !Array.from(list.options).some(o => o.value === record[key])) {
            list.append(new Option(record[key], record[key]));
        }
    }
    return row;
}

function appendEvent(record) {
    const detail = document.getElementById('order-detail');
    if (detail && el('detail').open && (record.context?.order_detail?.next || record.event === 'live_market_evaluated') &&
        detail.dataset.scope === JSON.stringify([record.exchange,record.market,record.context.paper_run,record.context.account_id])) {
        el('detail').dataset.at = record.at;
        const note = detail.querySelector('textarea')?.value;
        marketDetail(record);
        const field = document.querySelector('#order-detail textarea');
        if (field && note) field.value = note;
        el('payload').textContent = JSON.stringify(record, null, 2);
    }
    const body = el('events');
    body.prepend(eventRow(record));
    if (body.childElementCount > 100) body.lastElementChild.remove();
    streamState();
}
async function subscribe() {
    const current = ++revision;
    const args = {limit: 100};
    for (const key of filterNames) {
        const value = el(key).value.trim();
        if (value) args[key] = value;
    }
    const {events} = await rpc('activity.subscribe', args);
    if (current !== revision || !active || paused) return;
    displayError('error');
    el('events').replaceChildren(...events.reverse().map(eventRow));
    streamState();
}
function schedule() {
    if (!active || paused) return;
    clearTimeout(filterTimer);
    filterTimer = setTimeout(() => subscribe().catch(report), 250);
}
el('filter-switch').onclick = event => {
    const button = event.currentTarget;
    button.setAttribute('aria-expanded', String(button.getAttribute('aria-expanded') !== 'true'));
};
el('filters').oninput = schedule;
el('filters').onreset = schedule;
el('filters').onsubmit = event => { event.preventDefault(); schedule(); };
el('toggle').onclick = async () => {
    clearTimeout(filterTimer);
    revision++;
    paused = !paused;
    el('toggle').disabled = true;
    try {
        if (paused) await rpc('activity.unsubscribe');
        else await subscribe();
    } catch (error) {
        paused = true;
        report(error);
    } finally {
        streamState();
        el('toggle').disabled = false;
    }
};
el('close').onclick = () => el('detail').close();
el('detail').onclose = () => el('payload').replaceChildren();

// All values come from the daemon. Only presentation and relative times run here.
const operations = (() => {
    const root = el('operations'), body = el('ops-content'), sync = el('ops-sync');
    const query = el('ops-query'), mode = el('ops-mode'), account = el('ops-account');
    const pages = [...document.querySelectorAll('#nav [data-page]')];
    let page, selected, snapshot, generation = 0, pendingRead = false, timer, wake, lastRead = 0;
    let offset = 0, failed = false, liveDetail = null, detailRead = 0;
    let salesDetail = null, salesPending = null;
    const label = key => messages['ops.' + key] ||
        (key==='knn_abstention' ? 'Hold · KNN abstained' : String(key || '—').replaceAll('_', ' '));
    const stateName = key => messages['ops.state_' + key] || label(key);
    const num = ClientView.decimal;
    const pct = ClientView.percent;
    const date = ms => ms ? new Date(ms).toLocaleString() : '—';
    const now = () => Date.now() + offset;
    const box = (css = '') => text('div', '', css);
    const stack = (title, value) => {
        const cell = box('op-stack');
        cell.append(text('strong', title), text('small', value, 'subtle'));
        return cell;
    };
    const tag = (value, css = '') => text('span', label(value), 'op-tag ' + css);
    const signal = value => tag(value, ['buy','sell'].includes(value) ? value : '');
    const button = (title, action, css = 'op-link') => {
        const b = text('button', title, css);
        b.type = 'button';
        b.onclick = action;
        return b;
    };
    const accountKey = a => JSON.stringify([a.mode, a.exchange, a.id, a.simulation]);
    const marketKey = (a,m) => JSON.stringify([accountKey(a), m.symbol]);
    const accountName = ClientView.name;
    const timerNode = ms => {
        const node = text('time', '—');
        if (ms) { node.dataset.due = ms; node.title = date(ms); }
        return node;
    };
    function age(ms) {
        if (!ms) return '—';
        const seconds = Math.max(0,Math.floor((now()-ms)/1000));
        const [value,unit] = seconds<60 ? [seconds,'second'] : seconds<3600 ? [Math.floor(seconds/60),'minute']
            : seconds<86400 ? [Math.floor(seconds/3600),'hour'] : [Math.floor(seconds/86400),'day'];
        return new Intl.RelativeTimeFormat(document.documentElement.lang,{style:'short'}).format(-value,unit);
    }
    function tick() {
        if (!page || !active) return;
        for (const node of body.querySelectorAll('[data-due]')) {
            const seconds = Math.ceil((Number(node.dataset.due) - now()) / 1000);
            node.textContent = seconds <= 0 ? label('due') : [Math.floor(seconds/3600), Math.floor(seconds/60)%60, seconds%60]
                .map(n => String(n).padStart(2,'0')).join(':');
            node.classList.toggle('op-amber', seconds <= 0);
        }
    }
    function choices(select, entries) {
        const before = select.value;
        const key = JSON.stringify(entries);
        if (select.dataset.items === key) return;
        select.dataset.items = key;
        select.replaceChildren(...entries.map(([id, name]) => new Option(name,id)));
        if (entries.some(([id]) => id === before)) select.value = before;
    }
    function table(headers, rows, empty = 'empty') {
        if (!rows.length) return text('p', label(empty), 'op-empty panel');
        const shell = box('panel op-table'), grid = document.createElement('table');
        const tr = grid.createTHead().insertRow();
        for (const key of headers) tr.append(text('th', label(key)));
        const data = grid.createTBody();
        for (const row of rows) {
            const line = data.insertRow();
            row.forEach((value, i) => {
                const td = line.insertCell();
                td.dataset.label = label(headers[i]);
                td.append(value ?? '—');
            });
        }
        shell.append(grid);
        return shell;
    }
    function exchangeTables(markets,renderTable) {
        if(!markets.length) { body.append(renderTable(markets));return; }
        const groups=new Map();
        for(const item of markets) {
            const exchange=item[0].exchange;
            if(!groups.has(exchange))groups.set(exchange,[]);
            groups.get(exchange).push(item);
        }
        for(const [exchange,rows] of groups) {
            const section=document.createElement('section');section.className='market-exchange';section.dataset.exchange=exchange;
            const heading=box('market-exchange-heading'),title=text('h2',ClientView.account({exchange}));
            title.id='market-exchange-'+body.querySelectorAll('.market-exchange').length;
            section.setAttribute('aria-labelledby',title.id);
            heading.append(title,text('span',rows.length+' · '+label('markets'),'subtle'));
            section.append(heading,renderTable(rows));body.append(section);
        }
    }
    function facts(title, pairs) {
        const card = box('panel op-card');
        card.append(text('h2',label(title)));
        const dl = document.createElement('dl');
        for (const [key, value] of pairs) {
            const dd = text('dd','');
            dd.append(value ?? '—');
            dl.append(text('dt',label(key)),dd);
        }
        card.append(dl);
        return card;
    }
    let archived=[],readingRuns=false,lastRuns=0,runsFailed=false,runsLoaded=false;
    function storedAccounts(){
        if((page==='orders'||page==='performance'||location.hash.startsWith('#order=')) && !readingRuns && Date.now()-lastRuns>60000) {
            const session=socket;
            lastRuns=Date.now();readingRuns=true;runsFailed=false;
            rpc('orders.scopes').then(({runs})=>{
                if(session!==socket||!active)return;
                if(!Array.isArray(runs))throw new Error('Saved histories unavailable');
                runsLoaded=true;
                archived=runs.map(a=>({...a,mode:'paper',markets:[],wallet:[],state:'archived'}));
            }).catch(error=>{if(session===socket){runsFailed=true;report(error);}}).finally(()=>{
                if(session===socket){readingRuns=false;if(active)render();}
            });
        }
        return archived.filter(a=>!snapshot.accounts.some(x=>x.mode==='paper'&&x.id===a.id&&x.simulation===a.simulation));
    }
    let currentMarkets=[],inline=null,tab='trace',owner=false;
    const marketHash=(a,m)=>'#market='+encodeURIComponent(marketKey(a,m));
    function go(step) {
        const i=currentMarkets.findIndex(([a,m])=>marketKey(a,m)===selected);
        if(currentMarkets[i+step]) inspect(...currentMarkets[i+step]);
    }
    document.addEventListener('keydown',event=>{
        if(!active||!selected||!event.altKey||document.querySelector('dialog[open]'))return;
        if(['ArrowUp','ArrowDown'].includes(event.key)){
            event.preventDefault(); go(event.key==='ArrowUp'?-1:1);
        }
    });
    function linked(){
        if(!location.hash.startsWith('#market='))return null;
        try {return decodeURIComponent(location.hash.slice(8));}catch{return null;}
    }
    window.addEventListener('popstate',()=>{
        if(!active||location.hash.startsWith('#order='))return;
        selected=linked();liveDetail=null;detailRead=0;
        if(!page)open('markets');else render();
    });
    window.openMarket=(a,m)=>{
        if(!page||page==='performance')open('markets');
        query.value=mode.value=account.value='';
        inspect(a,m);
    };
    function inspect(a,m) {
        if(location.hash!==marketHash(a,m)) history.pushState(null,'',marketHash(a,m));
        inline=null;
        selected = marketKey(a,m);
        liveDetail = null;
        detailRead = 0;
        render();
        el('ops-title').focus();
        refresh();
    }
    function pair(a,m,showAccount=true) {
        const b = button(m.symbol, () => inspect(a,m));
        b.dataset.focus = marketKey(a,m);
        const group = box('op-stack');
        group.append(b);
        if(showAccount)group.append(text('small',ClientView.account(a),'subtle'));
        if(page==='dashboard'&&!selected) {
            const key=marketKey(a,m);
            const toggle=button((inline===key?'− ':'+ ')+label('chart'),()=>{
                inline=inline===key?null:key;render();
            });
            toggle.setAttribute('aria-expanded',String(inline===key));
            group.append(toggle);
        }
        return group;
    }
    function orderStatus(o) {
        return o.status === 'partially_filled' || (o.status === 'open' && Number(o.filled)>0) ? 'partially_filled' : o.status;
    }
    function orderRows(markets) {
        return markets.flatMap(([a,m]) => [...m.orders,...(m.pending || [])].map(o => [pair(a,m),tag(a.mode),button(label(o.role)+' · '+o.id,()=>Inspector.open(a,m,o)),
            signal(o.side),num(o.price),num(o.filled),num(o.remaining),stateName(orderStatus(o))]));
    }
    const desk=el('review-desk'), content=el('review-body');
    let reviewEpoch=0, reviewTimer;
    const selectedReviews=new Map();
    let selectionAccount, selectionRevision;
    function clearReview() {
        selectedReviews.clear();
        selectionAccount=selectionRevision=undefined;
        ++reviewEpoch;
        clearTimeout(reviewTimer);
        content.replaceChildren();
        el('review-title').textContent='';
    }
    desk.onclose=clearReview;
    for(const id of ['review-close','review-close-bottom'])el(id).onclick=()=>desk.close();

    function legs(item) {
        return item.postings.map(p=>[label(p.direction==='in'?'credit':'debit'),num(p.amount),p.currency,
            p.at ? new Date(p.at).toLocaleString() : p.date].join(' · '));
    }
    function reviewAction(a,action,item,summary) {
        const args={account:a.id,action,confirm:true};
        const importing=action==='import' || action==='remove_csv';
        if (importing) { args.csv=item.csv; args.remove=action==='remove_csv'; delete args.action; }
        else if (action==='confirm') args.tickets=item.tickets;
        else if (item) args.ticket=item[action];
        const decision=action==='confirm' || action==='reject';
        targetSession=null;
        pendingCommercial={command:importing?'reviews.import':'reviews.action',args,done:()=>{ selectedReviews.clear(); loadReview(a); }};
        el('review-proof').hidden=false;
        el('review-summary').replaceChildren(ClientView.account(a),'\n'+[label('do_'+action),...summary].join('\n'));
        el('reason-label').hidden=!decision;
        el('review-reason').required=decision;
        el('review-consent').required=true;
        el('review-otp').hidden=!hello.totp;
        el('admin-code').required=!!hello.totp;
        displayError('reauth-error');
        el('reauth').showModal();
    }
    function reviewItem(a,item,disabled,selection) {
        const card=box('review-item'), header=box('op-top');
        const title=item.type==='gap'?label('funding_gap'):item.type==='proposal'||item.type==='history'
            ?label(item.kind):label('review_'+item.type);
        header.append(text('strong',title));
        if (item.status) header.append(tag(item.status==='pending'?'state_pending':item.status,item.status==='confirmed'?'buy':'amber'));
        if (item.ref) {const evidence=document.createElement('details');evidence.className='technical-details';evidence.append(text('summary',ClientView.tr('evidence_reference','Evidence reference')),text('small',item.ref));card.append(evidence);}
        card.append(header);
        let summary=[];
        if (item.postings) {
            summary=legs(item);
            card.append(text('p',label(item.rule),'subtle'));
            for (const line of summary) card.append(text('div',line,'review-leg'));
            if (item.type==='history') {
                for (const log of item.audit) card.append(text('p',
                    [label(log.status),label(log.actor),new Date(log.at).toLocaleString()].join(' · '),'subtle'));
                return card;
            }
            const facts=item.facts;
            const note=label(facts.requires_confirmation);
            summary=[title,note,...summary];
            const evidence=[];
            if (facts.ledger_subtype) evidence.push(label(facts.ledger_subtype));
            if (facts.parent_balance_verified) evidence.push(facts.parent+' · '+label('parent_verified'));
            if (facts.matches_truncation_at_posted_scale) evidence.push(label('rounded_credit'));
            if (facts.shared_reference===false) evidence.push(label('no_shared_ref'));
            if (facts.debit_clears_balance) evidence.push(label('clears_balance'));
            if (facts.gap_seconds!=null) evidence.push(label('posting_gap')+' '+facts.gap_seconds+' s');
            if (evidence.length) card.append(text('p',evidence.join(' · '),'subtle'));
            card.append(text('p',note,'op-amber'));
        } else if (item.type==='balance') {
            card.append(text('p',item.currency+' · '+label('expected')+' '+num(item.expected)+' · '+label('actual')+' '+num(item.actual)));
        } else {
            summary=[[item.type==='gap'?label('at_least'):label(item.direction || item.kind),num(item.amount),item.currency,
                new Date(item.at || item.occurred_at).toLocaleString()].join(' · ')];
            card.append(text('div',summary[0],'review-leg'));
            const note=label(item.type==='gap'?'gap_explanation':item.acknowledge?'origin_unknown':item.reason);
            summary.push(note);
            card.append(text('p',note,'subtle'));
        }
        const controls=box('op-top');
        if (item.confirm) {
            const check=document.createElement('input');
            check.type='checkbox';
            check.className='form-check-input classification-check';
            check.checked=selectedReviews.has(item.confirm);
            check.disabled=selection.disabled;
            const caption=text('label','','review-check');
            caption.append(check,text('span',label('select_classification')));
            check.onchange=()=>{
                if (check.checked) selectedReviews.set(item.confirm,[label(item.rule),...summary]);
                else selectedReviews.delete(item.confirm);
                selection.update();
            };
            controls.append(caption);
        }
        for (const action of ['reject','acknowledge']) {
            if (!item[action]) continue;
            const b=button(label('do_'+action),()=>reviewAction(a,action,item,summary),
                action==='reject'?'btn btn-outline-secondary':'btn btn-primary');
            b.disabled=action==='acknowledge'?selection.disabled:disabled;
            controls.append(b);
        }
        if (controls.childNodes.length) card.append(controls);
        return card;
    }
    async function loadReview(a,index=0,poll=false) {
        if (!active) return;
        clearTimeout(reviewTimer);
        const epoch=++reviewEpoch;
        el('review-title').replaceChildren(ClientView.account(a));
        if (!poll) content.replaceChildren(text('p',label('pending')));
        if (!desk.open) desk.showModal();
        try {
            const data=await rpc('reviews.account',{account:a.id,page:index});
            if (epoch!==reviewEpoch || !active || !desk.open || data.account!==a.id) return;
            const queued=data.csv_status==='csv_queued' || data.outcome==='review_queued';
            const busy=data.sync.in_progress || queued;
            const disabled=busy || data.state==='AUTH_BLOCKED';
            const selection={disabled:queued || data.state==='AUTH_BLOCKED'};
            const changed=selectionAccount===a.id && selectedReviews.size>0 && selectionRevision!==data.revision;
            if (selectionAccount!==a.id || changed || selection.disabled) selectedReviews.clear();
            selectionAccount=a.id;
            selectionRevision=data.revision;
            const header=box('op-top');
            const reload=button(label('do_refresh'),()=>reviewAction(a,'refresh',null,[label('refresh_hint')]),'btn btn-secondary');
            reload.disabled=disabled;
            header.append(tag(data.state,data.state==='READY'?'buy':'amber'),text('span',label('pending_reviews')+' · '+data.pending),reload);
            if (data.state==='AUTH_BLOCKED') {
                const recheck=button(label('do_recheck_access'),()=>reviewAction(a,'recheck_access',null,
                    [label('recheck_access_hint')]),'btn btn-primary');
                recheck.disabled=busy || data.weekly?.in_progress || data.access_recheck_wait_ms>0;
                recheck.title=label(data.access_recheck_wait_ms>0?'recheck_access_wait':'recheck_access_hint');
                header.append(recheck);
            }
            const nodes=[header,ClientView.technicalDetails(a)];
            if(disabled) nodes.push(text('p',ClientView.tr(data.state==='AUTH_BLOCKED'?'review_auth':'review_wait',data.state==='AUTH_BLOCKED'?'Correct the API credentials, permissions or IP allowlist, then recheck exchange access.':'Reconciliation is running. Changes that require a stable account will become available when it finishes.'),'review-note'));
            reload.title=disabled?nodes.at(-1).textContent:label('refresh_hint');
            if (changed) nodes.push(text('p',label('selection_changed'),'op-amber'));
            if (selectedReviews.size || data.items.some(item=>item.confirm)) {
                const bar=box('op-top review-selection');
                const submit=button('',()=>{
                    const entries=[...selectedReviews];
                    if (!entries.length || entries.length>100 || selection.disabled) return;
                    const summary=entries.flatMap(([,lines],i)=>['', (i+1)+'. '+lines[0],...lines.slice(1)]);
                    reviewAction(a,'confirm',{tickets:entries.map(([ticket])=>ticket)},summary);
                },'btn btn-primary');
                const hint=text('span',label('selection_limit'),'op-amber');
                selection.update=()=>{
                    submit.textContent=label('confirm_selected')+' ('+selectedReviews.size+')';
                    submit.disabled=selection.disabled || !selectedReviews.size || selectedReviews.size>100;
                    hint.hidden=selectedReviews.size<=100;
                };
                selection.update();
                bar.append(hint,submit);
                nodes.push(bar);
            }
            const upload=document.createElement('input');
            upload.type='file';
            upload.accept='.csv,text/csv';
            upload.hidden=true;
            const notice=box('op-stack');
            notice.setAttribute('role','status');
            const csvDisabled=queued || data.state==='AUTH_BLOCKED';
            const choose=button(label('do_import'),()=>{
                clearTimeout(reviewTimer);
                upload.click();
            },'btn btn-secondary');
            choose.disabled=csvDisabled;
            upload.oncancel=()=>loadReview(a,index);
            upload.onchange=async()=>{
                const file=upload.files[0];
                if (!file) return;
                choose.disabled=true;
                try {
                    if (file.size>16000000) throw new Error('csv_invalid');
                    const lines=(await file.text()).replace(/[\r\n]+$/,'').split(/\r\n?|\n/);
                    if (epoch!==reviewEpoch || !active || !desk.open) return;
                    const head=lines.shift();
                    if (!lines.length) throw new Error('csv_invalid');
                    const previewRows=async csv=>{
                        if (new TextEncoder().encode(csv).length>12000) throw new Error('csv_selection');
                        const preview=await rpc('reviews.preview',{account:a.id,csv});
                        if (epoch!==reviewEpoch || !active || !desk.open) return;
                        if (preview.known) {
                            notice.replaceChildren(text('span',label('csv_known')+' '),
                                button(label('do_remove_csv'),()=>reviewAction(a,'remove_csv',{csv},
                                    [label('csv_remove_hint'),...preview.summary])));
                        } else reviewAction(a,'import',{csv},[label('csv_hint'),...preview.summary]);
                    };
                    if (lines.length===1) {
                        notice.replaceChildren();
                        await previewRows(head+'\n'+lines[0]+'\n');
                    } else {
                        const list=box('op-stack'), error=text('span','','op-amber'), selected=new Set();
                        const filter=document.createElement('input');
                        filter.type='search';
                        filter.placeholder=label('csv_search');
                        list.style.maxHeight='16rem';
                        list.style.overflow='auto';
                        const next=button(label('csv_preview'),async()=>{
                            try {
                                error.textContent='';
                                const rows=lines.filter((_,i)=>selected.has(i));
                                if (!rows.length || rows.length>100) throw new Error('csv_selection');
                                await previewRows([head,...rows,''].join('\n'));
                            } catch(e) { error.textContent=t(e.message); }
                        });
                        const count=()=>{ next.textContent=label('csv_preview')+' ('+selected.size+')'; };
                        const show=()=>{
                            list.replaceChildren();
                            let n=0;
                            const query=filter.value.toLowerCase();
                            for (let i=0;i<lines.length;i++) {
                                if (!lines[i].toLowerCase().includes(query)) continue;
                                if (++n>200) { list.append(text('span',label('csv_more'))); break; }
                                const row=document.createElement('label'), check=document.createElement('input');
                                check.type='checkbox';
                                check.checked=selected.has(i);
                                check.onchange=()=>{ if(check.checked) selected.add(i); else selected.delete(i); count(); };
                                row.append(check,document.createTextNode(' '+lines[i]));
                                list.append(row);
                            }
                        };
                        filter.oninput=show;
                        show();
                        count();
                        notice.replaceChildren(text('strong',label('csv_pick')),filter,text('small',head),list,next,error);
                    }
                } catch(error) { notice.textContent=t(error.message); }
                finally { choose.disabled=csvDisabled; upload.value=''; }
            };
            header.append(choose,upload);
            nodes.push(notice);
            if (data.conversions?.length) nodes.push(text('h3',label('conversions')));
            for (const c of data.conversions || []) {
                const card=box('review-item');
                const summary=[(c.start?date(c.start)+' – ':'')+date(c.at),
                    c.out+' '+c.from+' → '+c.in+' '+c.to,
                    c.source==='balance_inference'?label('balance_inference'):c.source];
                card.append(text('p',summary.join(' · ')));
                if (c.confirm_cost) {
                    const confirm=button(label('do_confirm_cost'),()=>reviewAction(a,'confirm_cost',c,[...summary,label('cost_consent')]));
                    confirm.disabled=disabled;
                    card.append(text('p',label('conversion_cost_required'),'op-amber'),confirm);
                } else if (c.confirmed_ms) card.append(text('p',label('cost_confirmed')+' · '+date(c.confirmed_ms)));
                nodes.push(card);
            }
            if (data.csv_status) nodes.push(text('p',label(data.csv_status),'review-note'));
            if (data.outcome) nodes.push(text('div',label(data.outcome),'review-note'));
            if (busy) nodes.push(text('p',[ClientView.tr('sync_running','Current synchronization'),label(data.sync.stage || 'review_queued'),data.sync.requests_finished,
                data.sync.elapsed_ms!=null?Math.floor(data.sync.elapsed_ms/1000)+' s':null].filter(x=>x!=null).join(' · '),'subtle'));
            if (data.warning || data.error.reason) {
                const previous=document.createElement('details');previous.className='review-note';
                previous.append(text('summary',ClientView.tr('last_sync_issue','Last synchronization issue')),text('p',[data.warning,data.error.stage,data.error.reason].filter(Boolean).map(label).join(' · ')));nodes.push(previous);
            }
            if (data.weekly.due_ms) nodes.push(facts('weekly_review',[
                ['last_success',date(data.weekly.last_success_ms)],['next',date(data.weekly.due_ms)],
                ['blocked_markets',data.weekly.blocked_symbols.join(', ')||'—']]));
            let history=false;
            for (const item of data.items) {
                if (item.type==='history' && !history) { history=true;nodes.push(text('h3',label('decision_history'))); }
                nodes.push(reviewItem(a,item,disabled,selection));
            }
            if (!data.total) nodes.push(text('p',label('no_reviews'),'subtle'));
            if (data.truncated) nodes.push(text('p',label('incomplete'),'op-amber'));
            const footer=box('op-top');
            if (index>0) footer.append(button(label('previous_reviews'),()=>loadReview(a,index-1)));
            if (Math.max(data.total,data.conversion_count || 0)>(index+1)*20) footer.append(button(label('more_reviews'),()=>loadReview(a,index+1)));
            content.replaceChildren(...nodes,footer);
            if (!poll) desk.scrollTop=0;
            if (busy || data.state==='RECONCILING' || data.access_recheck_wait_ms>0) {
                reviewTimer=setTimeout(()=>loadReview(a,index,true),3000);
            }
        } catch(error) {
            if (epoch===reviewEpoch && desk.open) content.replaceChildren(text('p',t(error.message),'error'),
                button(label('reload_view'),()=>loadReview(a)));
        }
    }
    function intelligenceRefresh(m) {
        if (!m.id || !m.intelligence_refresh_available) return null;
        const b=button(label(m.intelligence_refresh_pending?'intelligence_refresh_pending':'intelligence_refresh'),async()=>{
            b.disabled=true;
            try { await rpc('intelligence.refresh',{market:m.id}); b.textContent=label('intelligence_refresh_pending'); }
            catch(error) { b.disabled=false; report(error); }
        });
        b.disabled=Boolean(m.intelligence_refresh_pending);
        b.title=label('intelligence_refresh_help');
        return b;
    }
    function issues(accounts, markets) {
        const kind=key=>['unclassified_movement','weekly_reconciliation_required','unidentified','uncertain','pending_ids'].includes(key)?'review':
            ['waiting_for_sample','waiting_for_intelligence','awaiting_intelligence','signal_superseded','reconciling','submitting_main','submitting_backup','server_hold'].includes(key)?'waiting':'blocked';
        const out = snapshot.warnings.map(key => ['—',label(key),kind(key)]);
        if (snapshot.paper === 'failed') out.push([label('paper'), label('failed')]);
        for (const a of accounts) {
            const name = ()=>ClientView.account(a);
            if (a.warning) out.push([name(),label(a.warning)+(a.snapshot_retries?' · '+a.snapshot_retries:''),kind(a.warning)]);
            if (a.mode === 'paper' && a.sampled && now()-a.sampled>15000) out.push([name(),label('stale')]);
            if (a.state === 'offline' || (a.state === 'failed' && !(a.mode === 'paper' && a.warning))) out.push([name(),stateName(a.state)]);
            if (a.discrepancies) out.push([name(),label('discrepancies')+' · '+a.discrepancies,'review']);
            const link=()=>page==='warnings' && a.mode==='live'?button(name(),()=>loadReview(a)):name();
            if (a.movement_reviews) out.push([link(),label('movement_reviews')+' · '+a.movement_reviews,'review']);
            if (a.transfer_reviews) out.push([link(),label('transfer_reviews')+' · '+a.transfer_reviews,'review']);
            if (a.reviews && !a.movement_reviews && !a.transfer_reviews) out.push([name(),label('reviews')+' · '+a.reviews,'review']);
        }
        for (const [a,m] of markets) {
            const flags = new Set();
            if (m.weekly_blocked) flags.add('weekly_reconciliation_required');
            if (m.backup_warning) flags.add(m.backup_warning);
            const warning=ResourceView.marketWarning(m);
            if (warning && warning!=='server_hold') flags.add(warning);
            if (m.state==='paused') flags.add('paused');
            if (m.inference_error) out.push([pair(a,m),ResourceView.failure(m)]);
            if (m.managed && !m.qualified) flags.add('unqualified');
            if (['uncertain','reconciling','submitting_main','submitting_backup'].includes(m.phase)) flags.add(m.phase);
            if (m.orders.some(o=>o.role==='unidentified')) flags.add('unidentified');
            if (m.unconfirmed?.length) flags.add('pending_ids');
            if (m.missed) flags.add('observation_overdue');
            if (m.next && now()-m.next>60000) flags.add('overdue');
            if (page!=='warnings') {
                for (const flag of flags) out.push([pair(a,m),label(flag),kind(flag)]);
                continue;
            }
            let refresh=intelligenceRefresh(m);
            for (const flag of flags) {
                const message=box('op-top');
                message.append(text('span',label(flag)));
                if (refresh) { message.append(refresh); refresh=null; }
                out.push([pair(a,m),message,kind(flag)]);
            }
        }
        return out;
    }
    function renderWarnings(items) {
        if(!items.length){body.append(text('p',label('none'),'op-empty panel'));return;}
        for(const [kind,title,hint] of [
            ['review','Action required','Open the account or market to review the evidence and available actions.'],
            ['blocked','Unavailable or blocked','Open the affected market to see its state and last successful update.'],
            ['waiting','Waiting or informational','These observations may clear on the next scheduled update.']]) {
            const rows=items.filter(row=>(row[2]||'blocked')===kind);
            if(!rows.length)continue;
            const section=text('section','','attention-group');
            section.append(text('h2',ClientView.tr('attention_'+kind,title)+' ('+rows.length+')'),
                text('p',ClientView.tr('attention_'+kind+'_help',hint),'subtle'),
                table(['scope','warning'],rows.map(row=>row.slice(0,2))));
            body.append(section);
        }
    }
    const walletActivity=new Map();
    let walletEpoch=0;
    const walletPreference=()=> 'trademinator.hide-inactive.'+hello.instance.id;
    function recentActivity(a) {
        const key=ClientView.scope(a),cached=walletActivity.get(key);
        if(cached && (cached.pending || now()-cached.at<60000))return cached;
        const entry={at:now(),pending:true},epoch=walletEpoch,session=socket;
        walletActivity.set(key,entry);
        rpc('wallets.activity',{mode:a.mode,account:a.id,...(a.mode==='paper'?{simulation:a.simulation}:{})},
            ()=>active && session===socket && epoch===walletEpoch && page==='wallets')
            .then(data=>{if(epoch===walletEpoch && session===socket){entry.data=data;}})
            .catch(()=>{entry.error=true;})
            .finally(()=>{entry.pending=false;if(active && epoch===walletEpoch && session===socket && page==='wallets')render();});
        return entry;
    }
    const walletJobs=new Map();
    const walletRequest=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
    const walletScope=(a)=>({mode:a.mode,account:a.id,simulation:a.simulation||'',request:walletRequest()});
    async function walletResult(args,result,current=()=>active) {
        const connection=socket,until=Date.now()+310000;
        while(result.pending) {
            await new Promise(resolve=>setTimeout(resolve,750));
            if(!current() || socket!==connection)throw new Error('Connection changed. Reload Wallets to check the result before retrying.');
            if(Date.now()>until)throw new Error('Wallet operation is still pending. Reload Wallets before retrying.');
            result=await rpc('wallets.job',{mode:args.mode,account:args.account,simulation:args.simulation,request:args.request});
        }
        if(result.error)throw new Error(result.error);
        return result;
    }
    async function watchWallet(a,args,result) {
        const entry={busy:true,message:'Working on it…'};walletJobs.set(a.id,entry);render();
        try {
            await walletResult(args,result);
            entry.message=args.mode==='live'?'Wallets and active orders refreshed from the exchange.':args.source?'Paper account synchronized and reset.':'Money added to the paper wallet.';
            walletActivity.delete(ClientView.scope(a));operations.changed();
        } catch(error) { entry.message=error.message; }
        finally { entry.busy=false;if(active && page==='wallets')render(); }
    }
    async function walletDialog(a,reset) {
        const dialog=document.createElement('dialog'),form=document.createElement('form');
        let simulation=a.simulation||'';
        dialog.className='paper-wallet-dialog';form.className='paper-wallet-form';
        const live=a.mode==='live';
        const heading=text('h2',reset?(live?'Sync from exchange — Live':'Sync & reset — Paper'):'Add money — Paper');
        const hint=text('p',live?'Refresh wallets and active orders from the exchange through normal synchronization. Live data is not reset or rebuilt.':reset
            ?'Delete all operations in this paper simulation and replace its wallets and active orders with a fresh exchange snapshot.'
            :'Simulate a deposit. Its timestamp and estimated historical rate are recorded for the compatibility algorithm.');
        const status=text('p','Loading available currencies and connected accounts…','subtle');status.setAttribute('role','status');
        const choices=document.createElement('select'),choiceLabel=text('label',reset?'Exchange account':'Currency');
        choices.required=true;choiceLabel.append(choices);
        const amount=document.createElement('input'),amountLabel=text('label','Amount');
        amount.type='text';amount.inputMode='decimal';amount.pattern='[0-9]{1,35}(\\.[0-9]{1,24})?';amount.required=!reset;amount.autocomplete='off';
        amountLabel.append(amount);amountLabel.hidden=reset;
        const controls=box('actions'),cancel=text('button','Cancel'),submit=text('button',reset?'Sync & reset':'Add money');
        cancel.type='button';submit.type='submit';submit.disabled=true;controls.append(cancel,submit);
        form.append(heading,text('p',ClientView.account(a)),hint,status,choiceLabel,amountLabel,controls);dialog.append(form);document.body.append(dialog);
        cancel.onclick=()=>dialog.close();dialog.onclose=()=>dialog.remove();dialog.showModal();
        form.onsubmit=event=>{
            event.preventDefault();
            if(!reset && !/[1-9]/.test(amount.value)){status.textContent='Enter an amount greater than zero.';return;}
            const args={...walletScope(a),simulation,confirm:true,...(reset?{source:choices.value}:{currency:choices.value,amount:amount.value})};
            if(!choices.value)return;
            dialog.close();targetSession=null;
            pendingCommercial={command:reset?'wallets.reset':'wallets.deposit',args,done:result=>watchWallet(a,args,result)};
            el('review-proof').hidden=false;
            el('review-summary').textContent=ClientView.account(a)+'\n'+(live
                ?'Refresh wallets and active orders from the exchange. Live data is not reset or rebuilt, and real exchange orders are not placed or cancelled.'
                :reset
                ?'Delete all operations in this paper simulation and sync wallets and active orders from the selected exchange account.'
                :'Add '+ClientView.decimal(args.amount)+' '+args.currency+' to this paper wallet.');
            el('reason-label').hidden=true;el('review-reason').required=false;el('review-consent').required=true;
            el('review-otp').hidden=!hello.totp;el('admin-code').required=reset && !!hello.totp;
            displayError('reauth-error');el('reauth').showModal();
        };
        try {
            const args=walletScope(a),result=await walletResult(args,await rpc('wallets.options',args),()=>active && dialog.open);
            if(!dialog.open)return;
            simulation=result.simulation||simulation;
            const rows=reset?result.sources.map(row=>[row.id,row.label||row.exchange]):result.currencies.map(currency=>[currency,currency]);
            for(const [value,title] of rows){const option=document.createElement('option');option.value=value;option.textContent=title;choices.append(option);}
            status.textContent=rows.length?(live?'This refresh uses normal exchange synchronization and preserves local history.':reset?'The existing simulation is kept if synchronization fails.':'Deposit time is recorded when you confirm.'):
                (reset?'Connect an exchange account before using sync & reset.':'No available currencies were returned.');
            if(rows.length)choices.selectedIndex=0;
            submit.disabled=!rows.length;
            if(!reset)amount.focus();
        } catch(error) { if(dialog.open)status.textContent=error.message; }
    }
    function renderWallets(accounts,matches) {
        if(!accounts.length)body.append(text('p',label('empty'),'op-empty panel'));
        const hide=el('hide-inactive-wallets').checked;
        for(const a of accounts) {
            const title=box('op-top'),activity=hide?recentActivity(a):null;
            title.append(tag(a.mode),text('strong',ClientView.account(a)),text('small',stateName(a.state)+' · '+date(a.at),'subtle'));
            if(a.state!=='archived') {
                for(const [label,reset] of [...(a.mode==='paper'?[['Add money',false]]:[]),['Sync & reset',true]]) {
                    const button=text('button',label);button.type='button';button.disabled=!!walletJobs.get(a.id)?.busy;
                    button.onclick=()=>walletDialog(a,reset);title.append(button);
                }
            }
            const all=a.wallet.filter(w=>matches(a,w.currency) || a.markets.some(m=>matches(a,m.symbol)));
            const visible=all.filter(w=>!hide || !ClientView.inactive(w,activity?.data,a,now()));
            body.append(title,table(['currency','free','used','total'],visible.map(w=>[
                ClientView.currency(w.currency),num(w.free),num(w.used),num(w.total)]),a.wallet.length?'empty':'wallet_missing'));
            const job=walletJobs.get(a.id);if(job){const message=text('p',job.message,'subtle');message.setAttribute('role','status');body.append(message);}
            if(hide) body.append(text('p',activity.pending?ClientView.tr('wallet_checking','Checking recent order activity… All wallets remain visible until the check finishes.'):
                activity.error || !activity.data?.complete?ClientView.tr('wallet_unknown','Recent order activity is unavailable. All wallets remain visible.'):
                ClientView.tr('wallet_hidden','Inactive wallets hidden')+': '+(all.length-visible.length),'subtle'));
        }
    }
    el('hide-inactive-wallets').onchange=()=>{
        storage('localStorage',walletPreference(),el('hide-inactive-wallets').checked?'1':'0');render();
    };
    function detailedSales(a,m,report) {
        const key=marketKey(a,m), stamp=JSON.stringify([report.cost,report.profit]);
        if (salesDetail?.key===key && salesDetail.stamp===stamp && Date.now()-salesDetail.at<30000) return salesDetail;
        if (salesPending?.key===key && salesPending.stamp===stamp) return null;
        const request={key,stamp,generation,owner};
        salesPending=request;
        const current=()=>active && selected===key && generation===request.generation && owner===request.owner;
        rpc('sales.read',{mode:a.mode,account:a.id,symbol:m.symbol,
            ...(a.mode==='paper' && a.simulation?{simulation:a.simulation}:{})},()=>current() && tab==='sales')
            .then(data=>{
                if (!current() || salesPending!==request) return;
                if (!Array.isArray(data.sales)) throw new Error('invalid_sales');
                salesDetail={key,stamp,at:Date.now(),sales:data.sales};
            }).catch(()=>{
                if (current() && salesPending===request) salesDetail={key,stamp,at:Date.now(),error:true};
            }).finally(()=>{
                if (salesPending!==request) return;
                salesPending=null;
                if (current() && tab==='sales') render();
            });
        return null;
    }
    function details(a,m) {
        const cached = liveDetail?.key===selected ? liveDetail.data : null;
        const d = m.decision, review = cached?.decision || d, f = review.forecast || {};
        const current = m.current ?? cached?.current;
        if (a.sampled && now()-a.sampled>15000) body.append(text('p',label('stale'),'op-amber'));
        const top = box('op-top');
        top.append(button('← '+label('back'),()=>{ history.replaceState(null,'',location.pathname+location.search);selected=null; liveDetail=null; render(); },'btn btn-sm btn-outline-secondary'),
            tag(a.mode), ClientView.account(a), tag(m.state));
        const refresh=intelligenceRefresh(m);
        if (refresh) top.append(refresh);
        const [base,quote] = m.symbol.split('/');
        const url = exchangeLink(a.exchange,m.symbol);
        if (url) top.append(url);
        const nav=box('op-top market-nav');
        const list=document.createElement('datalist'), input=document.createElement('input');
        input.setAttribute('list',list.id='market-choices');input.className='form-control';
        input.placeholder=label('switch_market');input.setAttribute('aria-label',input.placeholder);
        currentMarkets.forEach(([acc,item])=>list.append(new Option('',item.symbol+' · '+ClientView.historyName(acc))));
        input.onchange=()=>{
            const i=[...list.options].findIndex(o=>o.value===input.value);
            if(i>=0)inspect(...currentMarkets[i]);
        };
        const pos=currentMarkets.findIndex(([acc,item])=>marketKey(acc,item)===selected);
        const previous=button('←',()=>go(-1)),next=button('→',()=>go(1));
        previous.title='Previous market · Alt + ↑';next.title='Next market · Alt + ↓';
        previous.disabled=pos<=0;next.disabled=pos>=currentMarkets.length-1;
        nav.append(previous,input,list,next);
        ClientView.accountSelect(input,()=>a);
        top.append(nav);
        body.append(top);
        const overview=box('market-overview panel');
        overview.append(text('strong',ResourceView.failure(m) || label(m.warning || m.state)),
            text('span',ClientView.tr('last_signal','Last received signal')+' · '+label(d.action)),
            text('span',ClientView.tr('signal_help','A signal is not an order. Execution still depends on account and market checks.')));
        body.append(overview);
        Charts.mount(body,a,{...m,decision:{...d,...review}},owner);
        const group = box('op-grid');
        group.append(facts('market',[['account',ClientView.account(a)],...(a.simulation?[['simulation',ClientView.account(a,ClientView.historyName(a))]]:[]),
            [a.mode==='paper'?'midpoint':m.current!=null?'last_trade':'midpoint',num(current)+' '+quote],
            ['price_time',date(m.at || cached?.decision?.time_ms)],
            ...(a.mode==='paper'?[['observation_due',date(m.observation_due)]]:[]),['period',m.period || (m.period_ms ? m.period_ms/60000+' min':'—')],
            ['next',timerNode(m.next)],['warning',ResourceView.failure(m) || (ResourceView.marketWarning(m) ? label(m.warning):m.missed ? label('observation_overdue'):'—')]]));
        group.append(facts('trace',[['action',signal(d.action)],['last',date(d.time_ms || d.decision_at_ms)],
            ...(owner?[['algorithm',d.model_id]]:[]),['confidence',d.confidence==null?'—':pct(d.confidence*100)],
            ['expires',date(d.expires_at_ms)],['reason',label(d.reason)],['outcome',label(review.outcome)],
            ['last_execution',date(review.time_ms)]]));
        if(owner)group.append(facts('forecast',[['backup_reason',label(review.backup_reason)],['attempts',review.attempts],
            ['method',label(f.method)],['projection',num(f.projection)],['speed',num(f.speed_per_second)],
            ['cap',num(f.cap)],['periods',review.periods?.map(ms=>ms/60000+' min').join(', ') || '—']]));
        if(owner && review.inferences?.length){
            group.append(facts('attempts',review.inferences.map(x=>[num(x.price),[x.action,
                x.confidence==null?'—':pct(x.confidence*100),date(x.projected_at_ms)].join(' · ')])));
        }
        if (a.mode==='live') group.append(facts('accounting',[['account_status',stateName(a.state)],
            ['trade',label(!m.managed?'monitor':m.qualified?'qualified':'unqualified')],['phase',label(m.phase)],
            ['pending_ids',m.unconfirmed?.join(', ') || '—']]));
        const orders = box('op-grid');
        for (const o of [...m.orders,...(m.pending || [])]) {
            const evidence = cached?.orders?.find(item=>item.id===o.id);
            const dist = o.distance!=null ? o : evidence;
            const delta = dist?.distance == null ? '—' : num(dist.distance)+' '+quote+' · '+pct(dist.percent)+' '+label(dist.distance>0?'above':dist.distance<0?'below':'at');
            const card=facts(o.role,[['id',o.id],['parent',o.parent],['side',signal(o.side)],['state',stateName(orderStatus(o))],
                ['limit',num(o.price)+' '+quote],['distance',delta],['quantity',num(o.quantity)+' '+base],
                ['filled',num(o.filled)],['remaining',num(o.remaining)],...(o.reserved?[['used',num(o.reserved)+' '+o.reserve_currency]]:[]),['eta',date(o.eta ?? evidence?.eta)],
                ...(o.allocation?.cap?[['allocation',num(o.allocation.cap)+' '+quote],['available',num(o.allocation.remaining)+' '+quote]]:[]),
                ['queue',label(o.queue?.type||'unavailable')],
                ...(o.queue?.better_volume!=null?[['ahead',num(o.queue.better_volume)+' '+base]]:[])]);
            card.append(button(label('inspect_order')+' →',()=>Inspector.open(a,m,o)));
            orders.append(card);
        }
        body.append(text('h2',label('orders')),orders.childElementCount ? orders : text('p',label('no_orders'),'subtle'));
        const tabs=box('op-top market-tabs');
        for(const name of ['trace','history','sales','performance']) {
            const b=button(label(name),()=>{tab=name;render();},'btn btn-sm '+(tab===name?'btn-primary':'btn-outline-secondary'));
            b.setAttribute('aria-pressed',String(tab===name));tabs.append(b);
        }
        body.append(tabs);
        if(tab==='history'){ Inspector.mount(body,a,m,owner);return; }
        if(tab==='performance'){ PerformanceView.market(body,a,m,owner);return; }
        if(tab==='trace'){body.append(group);return;}
        let report = cached || m;
        body.append(text('h2',label('sales')));
        // The reporting worker also supplies exchange-precision display amounts.
        if (report.sales?.length || report.sales_omitted || m.sales_omitted) {
            const result=detailedSales(a,m,report);
            if (!result || result.error) {
                body.append(text('p',label(result?.error?'matches_unavailable':'matches_loading'),'subtle'));
                if (result?.error) body.append(button(label('reload_view'),()=>{salesDetail=null;render();},'btn btn-sm btn-outline-secondary'));
                if (!Array.isArray(report.sales)) return;
            } else report={...report,sales:result.sales};
        }
        if (!report.sales?.length) body.append(text('p',label(!Array.isArray(report.sales) && m.sales_omitted?'omitted':'no_match'),'subtle'));
        else {
            body.append(text('p',label('total_profit')+' · '+num(report.profit)+' '+quote+' ('+pct(report.percent)+')','subtle'));
            SaleMatches.mount(body, report, m, marketKey(a,m), {label, num, pct});
        }
    }
    function render() {
        if (!active || !page) return;
        if (document.fullscreenElement || (body.contains(document.activeElement) && document.activeElement.matches('input,select,textarea'))) return;
        const focus = document.activeElement?.dataset.focus;
        SaleMatches.unmount();
        const expanded = new Set([...body.querySelectorAll('details[data-sale][open]')].map(n=>n.dataset.sale));
        body.replaceChildren();
        el('ops-title').textContent = label(page);
        el('wallet-filter').hidden=el('wallet-filter-help').hidden=page!=='wallets' || !!selected;
        query.placeholder = label('search');
        for (const [node,key] of [[query,'search'],[mode,'mode'],[account,'account']]) node.setAttribute('aria-label',label(key));
        choices(mode, ['', 'paper','live'].map(k=>[k,label(k||'mode')]));
        const pool = (snapshot?.accounts || []).filter(a=>!mode.value || a.mode===mode.value);
        choices(account,[['',label('all')],...pool.map(a=>[accountKey(a),accountName(a)+' · '+label(a.mode)])]);
        ClientView.accountSelect(account,()=>pool.find(a=>accountKey(a)===account.value));
        const notice = el('ops-notice');
        notice.hidden = !failed;
        notice.textContent = failed ? label('unavailable') : '';
        sync.classList.toggle('online',!failed && !!snapshot);
        sync.textContent = snapshot ? label(failed?'stale':'updated')+' '+new Date(snapshot.time).toLocaleTimeString() : label('pending');
        if (!snapshot) {
            if(linked()&&!failed)body.append(text('p','Loading market…'));
            return;
        }
        const older=storedAccounts();
        Inspector.restore([...snapshot.accounts,...older],owner);
        PerformanceView.timezone(snapshot.timezone);
        if(page==='performance'){
            el('ops-filters').hidden=true;
            PerformanceView.mount(body,[...snapshot.accounts,...older],owner);
            return;
        }
        if((page==='dashboard'||page==='warnings')&&!selected){
            const info=box('resource-summary');
            ResourceView.render(info,snapshot);body.append(info);
        }
        const needle = query.value.trim().toLowerCase();
        const matches = (a,s='') => [a.id,a.exchange,accountName(a),a.label,s].join(' ').toLowerCase().includes(needle);
        const accounts = pool.filter(a=>(!account.value || account.value===accountKey(a)) &&
            (matches(a) || a.markets.some(m=>matches(a,m.symbol)) || a.wallet.some(w=>matches(a,w.currency))));
        const markets = currentMarkets = accounts.flatMap(a=>a.markets.filter(m=>matches(a,m.symbol)).map(m=>[a,m]));
        // Keep market navigation in the same exchange order as the grouped list.
        if(['dashboard','markets','decisions'].includes(page))markets.sort(([a],[b])=>ClientView.venue(a.exchange).localeCompare(ClientView.venue(b.exchange)) || a.exchange.localeCompare(b.exchange));
        // A book may age between planned checks. Execution freshness stays in the engine.
        for (const [,m] of markets) m.missed=m.state==='running' && m.observation_due>0 && now()>m.observation_due+30000;
        if(!selected && linked()) selected=linked();
        const chosen = selected && markets.find(([a,m])=>marketKey(a,m)===selected);
        el('ops-filters').hidden = !!chosen;
        if (chosen) {
            el('ops-title').textContent = chosen[1].symbol;
            details(...chosen);
            for (const d of body.querySelectorAll('details[data-sale]')) {
                if (!d.closest('.sm-view')) d.open=expanded.has(d.dataset.sale);
            }
        } else {
            selected=null;
            if(!inline || !markets.some(([a,m])=>marketKey(a,m)===inline)) Charts.hide();
            const warnings = issues(accounts,markets);
            const orders = markets.flatMap(([,m])=>m.orders);
            const waiting = accounts.some(a=>a.warning==='waiting_for_sample');
            const incomplete = waiting || accounts.some(a=>a.mode==='paper' && a.state==='failed') || markets.some(([,m])=>m.unconfirmed?.length) || snapshot.warnings.includes('snapshot_truncated');
            if (page!=='dashboard' && page!=='warnings' && (incomplete || accounts.some(a=>a.sampled && now()-a.sampled>15000))) {
                body.append(button(label('incomplete')+' →',()=>open('warnings'),'op-alert'));
            }
            if (page==='dashboard') {
                const header = box('op-top');
                header.append(tag(snapshot.execution.writes_enabled?'live_on':'live_off',snapshot.execution.writes_enabled?'sell':''),
                    text('span',label('paper')+' · '+stateName(snapshot.paper)),text('span',ClientView.tr('view_help','Viewing this page does not place orders.'),'subtle'));
                const stats = box('op-metrics');
                for (const [title,value,dest] of [['markets',markets.length,'markets'],['open',orders.length,'orders'],
                    ['partial',orders.filter(o=>orderStatus(o)==='partially_filled').length,'orders'],['alerts',warnings.length,'warnings']]) {
                    const card = button('',()=>open(dest),'panel op-metric');
                    card.append(text('span',label(title)),text('strong',incomplete && title==='open'?'—':waiting && !value?'—':value,title==='alerts' && value?'op-amber':''));
                    stats.append(card);
                }
                body.append(header,stats);
                if (warnings.length) {
                    const first=warnings[0];
                    const caption=document.createElement('span');
                    const scope=first[0] instanceof Element && first[0].classList.contains('op-stack')
                        ? [...first[0].children].slice(0,2).map(n=>n.textContent).join(' · ')
                        : first[0] instanceof Node?first[0].textContent:first[0];
                    const icon=first[0] instanceof Element?first[0].querySelector('.exchange-icon'):null;
                    caption.append(label('review')+' · ');
                    if(icon)caption.append(icon.cloneNode());
                    caption.append(' '+scope+' · '+first[1]+' →');
                    body.append(button(caption,()=>open('warnings'),'op-alert'));
                }
                body.append(text('h2',label('markets')));
            }
            if (page==='dashboard' || page==='markets') {
                const role = (m,key) => {
                    const o=m.orders.find(o=>o.role===key);
                    return o ? stack(num(o.price),label(o.side)+' · '+num(o.remaining)) : '—';
                };
                const marketTable=rows=>table(['market','mode_column','state','current','last_signal','main','backup','next'],rows.map(([a,m])=>[
                    pair(a,m,false),tag(a.mode),tag(ResourceView.marketState(m,now()),ResourceView.freshness(m,now()) || m.inference_error || ResourceView.marketWarning(m) || m.missed || m.state==='paused'?'amber':''),
                    stack(num(m.current),age(m.at)),signal(m.decision.action),role(m,'main'),role(m,'backup'),timerNode(m.next)
                ]),waiting?'pending':'empty');
                exchangeTables(markets,marketTable);
                if(inline && page==='dashboard'){
                    const i=markets.findIndex(([a,m])=>marketKey(a,m)===inline);
                    const row=body.querySelectorAll('tbody tr')[i];
                    if(row){
                        const expansion=document.createElement('tr'),cell=expansion.insertCell();
                        cell.colSpan=8;cell.className='inline-chart';row.after(expansion);
                        Charts.mount(cell,...markets[i],owner,true);
                    }
                }
            } else if (page==='orders') {
                body.append(table(['market','mode_column','role','side','limit','filled','remaining','state'],orderRows(markets),incomplete?'incomplete':'no_orders'));
                if((readingRuns && !runsLoaded) || runsFailed) {
                    const status=text('p',readingRuns ? 'Working on it… Finding saved order histories.' :
                        'Saved order histories unavailable. Retry to load complete history.','subtle');
                    status.role='status';body.append(status);
                    if(runsFailed) body.append(button('Retry order history',()=>{lastRuns=0;render();}));
                } else if(!snapshot.accounts.length && !older.length) {
                    const status=text('p','No order history accounts found.','subtle');status.role='status';body.append(status);
                } else Inspector.list(body,[...snapshot.accounts,...older],owner);
            } else if (page==='wallets') {
                renderWallets(accounts,matches);
            } else if (page==='decisions') {
                exchangeTables(markets,rows=>table(['market','mode_column','last','last_signal','confidence',...(owner?['reason','backup_reason']:[])],rows.map(([a,m])=>{
                    const d=m.decision;
                    return [pair(a,m,false),tag(a.mode),date(d.time_ms || d.decision_at_ms),signal(d.action),
                        d.confidence==null?'—':pct(d.confidence*100),...(owner?[label(d.outcome || d.reason || m.warning),label(d.backup_reason)]:[])];
                })));
            } else if (page==='reviews') {
                const live=accounts.filter(a=>a.mode==='live');
                body.append(text('p',label('review_intro'),'subtle'),table(['account','state','review_items','last_check','action'],
                    live.map(a=>[ClientView.account(a),tag(a.state,a.state==='READY'?'buy':'amber'),
                        tag(String(a.reviews+a.discrepancies),a.reviews+a.discrepancies?'amber':''),date(a.at),
                        button(label('open_reviews')+' →',()=>loadReview(a))]),'no_review_accounts'));
            } else if (page==='warnings') renderWarnings(warnings);
        }
        if (focus) [...body.querySelectorAll('[data-focus]')].find(n=>n.dataset.focus===focus)?.focus({preventScroll:true});
        tick();
    }
    async function refresh() {
        if (!active || !page || pendingRead || document.hidden) return;
        const before=generation;
        pendingRead=true;
        lastRead=Date.now();
        try {
            const result=await rpc('operations.snapshot');
            if (before!==generation || !active) return;
            if(owner!==(result.owner===true)){
                owner=result.owner===true;
                Inspector.reset();Charts.reset();PerformanceView.reset();liveDetail=null;
                body.replaceChildren();
            }
            snapshot=result;
            offset=result.time-Date.now();
            failed=false;
            render();
            const key=selected;
            const live=result.accounts.find(a=>a.mode==='live' && a.markets.some(m=>marketKey(a,m)===key));
            if (live && Date.now()-detailRead>10000) {
                const m=live.markets.find(m=>marketKey(live,m)===key);
                detailRead=Date.now();
                const data=await rpc('market.detail',{market:m.id}).catch(()=>null);
                if (active && generation===before && selected===key) { liveDetail={key,data}; render(); }
            }
        } catch {
            if (generation===before) { failed=true; render(); }
        } finally { if (generation===before) pendingRead=false; }
    }
    function status(data) {
        if(owner!==(data.owner===true)){
            owner=data.owner===true;
            Inspector.reset();Charts.reset();PerformanceView.reset();liveDetail=null;
            snapshot=null;body.replaceChildren();refresh();
        }
        if(snapshot&&data.resources){
            snapshot.resources=data.resources;
            const info=body.querySelector('.resource-summary');
            if(info){info.replaceChildren();ResourceView.render(info,snapshot);}
        }
    }
    function interval() {
        if(!snapshot||failed||!currentMarkets.length)return 3000;
        const visible=selected?currentMarkets.filter(([a,m])=>marketKey(a,m)===selected):currentMarkets;
        return Math.min(...visible.map(([,m])=>ResourceView.interval(m)||3000));
    }
    function changed() {
        if (!page || wake) return;
        wake=setTimeout(()=>{ wake=null; refresh(); },Math.max(50,450-(Date.now()-lastRead)));
    }
    function hide() {
        SaleMatches.reset();
        salesDetail=salesPending=null;
        generation++;
        clearInterval(timer);
        clearTimeout(wake);
        Charts.hide();inline=null;
        page=selected=wake=liveDetail=null;
        pendingRead=false;
        root.hidden=true;
        for (const b of pages) b.removeAttribute('aria-current');
    }
    function reset() {
        hide();
        archived=[];lastRuns=0;readingRuns=false;runsFailed=false;runsLoaded=false;walletEpoch++;walletActivity.clear();walletJobs.clear();
        document.querySelectorAll('.paper-wallet-dialog').forEach(dialog=>dialog.close());
        Inspector.reset();PerformanceView.reset();owner=false;tab='trace';
        desk.close();
        clearReview();
        snapshot=null;
        failed=false;
        query.value='';
        for (const node of [mode,account]) { node.replaceChildren(); delete node.dataset.items; }
        body.replaceChildren();
        el('ops-title').textContent=sync.textContent='';
    }
    function open(name) {
        hide();
        page=name;
        if(page==='wallets')el('hide-inactive-wallets').checked=storage('localStorage',walletPreference())==='1';
        if (compactNav.matches) setNavigation(false);
        for (const id of ['stream','instance']) el(id).hidden=true;
        for (const id of ['activity-tab','instance-tab']) el(id).removeAttribute('aria-current');
        pages.find(b=>b.dataset.page===name).setAttribute('aria-current','page');
        root.hidden=false;
        render();
        el('ops-title').focus();
        refresh();
        timer=setInterval(()=>{
            if(document.hidden)return;
            tick();
            if(Date.now()-lastRead>=interval())refresh();
        },500);
    }
    for (const b of pages) b.onclick=()=>{
        if(location.hash)history.pushState(null,'',location.pathname+location.search);
        open(b.dataset.page);
    };
    for (const node of [query,mode,account]) node.oninput=render;
    document.addEventListener('visibilitychange',refresh);
    return {open,hide,reset,render,changed,status};
})();
connect();
