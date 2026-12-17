'use strict';
const el = id => document.getElementById(id);
const text = (tag, value, css) => {
    const item = document.createElement(tag);
    if (css) item.className = css;
    item.textContent = value;
    return item;
};
const filterNames = ['search', 'severity', 'exchange', 'market', 'event'];
const pending = new Map();
let socket, reconnectTimer, statusTimer, filterTimer;
let delay = 1000, sequence = 0, revision = 0;
let pendingCommercial;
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

function rpc(command, args = {}) {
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
    if (message.event === 'activity') {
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
    pendingCommercial = null;
    targetSession = null;
    paused = false;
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
    for (const key of ['credit-summary', 'credit-warning', 'credit-markets', 'credit-activity', 'fallback-choice', 'payload', 'properties', 'sessions', 'instances', 'events', 'exchange-names', 'market-names', 'event-names', 'mode']) {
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
    showInstance(false);
    updateStatus().catch(report);
    statusTimer = setInterval(() => {
        updateStatus().catch(report);
        if (!el('instance').hidden && !document.activeElement?.closest('#fallback-form, #priority-form')) refreshCredits().catch(report);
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
    if (compactNav.matches && !el('nav').hidden) {
        setNavigation(false);
        el('nav-toggle').focus();
    }
    el('instance').hidden = !show;
    el('stream').hidden = show;
    el(show ? 'instance-tab' : 'activity-tab').setAttribute('aria-current', 'page');
    el(show ? 'activity-tab' : 'instance-tab').removeAttribute('aria-current');
    if (show) refresh().catch(report);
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
el('reauth').onclose = () => { el('verify').reset(); pendingCommercial = null; targetSession = null; };
el('verify').onsubmit = async event => {
    event.preventDefault();
    const id = targetSession;
    const action = pendingCommercial;
    const button = el('verify').querySelector('button');
    button.disabled = true;
    try {
        await rpc('auth.reauthenticate', proof('admin-'));
        if (!el('reauth').open || id !== targetSession || action !== pendingCommercial) return;
        if (action) {
            if (action.command === 'market.evaluate') {
                await rpc(action.command, action.args);
                el('reauth').close();
                return;
            }
            if (action.command === 'backup.configure') {
                const result = await rpc(action.command, action.args);
                el('cpu-status').textContent = 'Saved ' + result.percent + '%';
                el('reauth').close();
                return;
            }
            await rpc(action.command, action.args);
            pendingCommercial = null;
            el('credit-warning').textContent = t('commercial_queued');
            setTimeout(() => refreshCredits().catch(report), 2000);
        } else { await rpc('auth.revoke', {id, confirm: true}); }
        el('reauth').close();
        refresh().catch(report);
    } catch (error) { displayError('reauth-error', error); }
    finally { button.disabled = false; }
};

async function refreshCredits() {
    const data = await rpc('credits');
    if (!active) return;
    el('credit-summary').textContent = t('credit_balance') + ': ' + (data.balance ?? t('unknown'))
        + ' · ' + t('estimated_hours') + ': ' + (data.estimated_hours ?? '—');
    el('credit-warning').textContent = data.last_action?.state === 'failed' ? data.last_action.message
        : (data.warning ? t(data.warning) : (data.pending ? t('commercial_queued') : ''));
    if (data.fallback_required) {
        el('credit-warning').textContent += ' ' + t('fallback_required');
    }
    if (data.checked_at && data.live_disclosures_current !== true) {
        el('credit-warning').textContent += ' ' + t('live_disclosures_required');
    }
    el('fallback-choice').replaceChildren(new Option(t('choose_fallback'), '', false, !data.fallback_market_id));
    for (const market of data.choices.filter(item => item.is_active && item.market_id)) {
        el('fallback-choice').append(new Option(market.exchange + ' · ' + market.symbol, market.market_id, false, market.market_id === data.fallback_market_id));
    }
    el('credit-markets').replaceChildren();
    for (const market of data.markets) {
        const label = text('label', market.exchange + ' · ' + market.symbol + ' ');
        const input = document.createElement('input');
        input.type = 'number'; input.min = '1'; input.max = '10000'; input.className = 'form-control';
        input.dataset.market = market.id;
        input.value = market.priority === null ? '' : market.priority + 1;
        label.append(input); el('credit-markets').append(label);
    }
    el('credit-activity').replaceChildren(...data.recent_activity.map(item => text('li', item.created_at + ' · ' + item.delta + ' · ' + item.reason)));
}
async function commercialAction(command, args) {
    try {
        await rpc(command, args);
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
el('fallback-form').onsubmit = event => {
    event.preventDefault(); commercialAction('fallback', {market: el('fallback-choice').value});
};
el('priority-form').onsubmit = event => {
    event.preventDefault();
    const fields = [...el('credit-markets').querySelectorAll('input')].filter(input => input.value !== '');
    if (new Set(fields.map(input => Number(input.value))).size !== fields.length) { el('credit-warning').textContent = t('priority_unique'); return; }
    fields.sort((a, b) => Number(a.value) - Number(b.value));
    commercialAction('priority', {markets: fields.map(input => input.dataset.market).join(',')});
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
    const fmt = v => Number(v).toLocaleString(undefined, {maximumFractionDigits: 12});
    const pct = v => v == null ? '—' : Number(v).toFixed(2) + '%';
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
    const [base,quote] = record.market.split('/').map(encodeURIComponent);
    const urls = {binance:'https://www.binance.com/en/trade/'+base+'_'+quote,
        kraken:'https://pro.kraken.com/app/trade/'+base.toLowerCase()+'-'+quote.toLowerCase(),
        cryptocom:'https://crypto.com/exchange/trade/'+base+'_'+quote,
        bitso:'https://bitso.com/alpha/markets/'+base.toLowerCase()+'_'+quote.toLowerCase(),
        ndax:'https://ndax.io/en/trade/'+base+quote};
    if (Object.hasOwn(urls,record.exchange)) {
        const link = text('a','Exchange market');
        link.href = urls[record.exchange]; link.target = '_blank'; link.rel = 'noreferrer noopener';
        box.append(text('p',''),link);
    }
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
connect();
