'use strict';

// Display names and preferences only. Scope IDs sent to the daemon never change.
window.ClientView = (() => {
    // Display only. Exact decimal strings never pass through Number().
    function decimal(value) {
        if (value == null || value === '' || (typeof value === 'number' && !Number.isFinite(value))) return '—';
        const text=String(value);
        const match=/^([+-]?)(\d+)(?:\.(\d*))?(?:[eE]([+-]?\d+))?(%)?$/.exec(text);
        if (!match) return text;
        let [,sign,whole,fraction='',exponent='0',unit='']=match;
        const shift=Number(exponent);
        if (!Number.isSafeInteger(shift) || Math.abs(shift)>1000) return text;
        if (shift) {
            const digits=whole+fraction, point=whole.length+shift;
            if (point<=0) {whole='0';fraction='0'.repeat(-point)+digits;}
            else if (point>=digits.length) {whole=digits+'0'.repeat(point-digits.length);fraction='';}
            else {whole=digits.slice(0,point);fraction=digits.slice(point);}
        }
        fraction=fraction.replace(/0+$/, '');
        if (!/[1-9]/.test(whole+fraction)) return '0'+unit;
        return sign+whole+(fraction ? '.'+fraction : '')+unit;
    }
    // Keep the existing rounding of calculated percentages; remove display padding.
    function percent(value, digits=2) {
        if (value == null || value === '' || !Number.isFinite(Number(value))) return '—';
        return decimal(Number(value).toFixed(digits))+'%';
    }
    const numericFields=new Set(('amount quantity filled remaining price average_price current midpoint '+
        'balance free used total reserved available cost profit percent confidence projection speed_per_second '+
        'unit_cost remaining_inventory expected_profit rate value units converted delta estimated_hours '+
        'fees fee net gross equity cumulative open high low close volume budget cap distance '+
        'better_levels better_volume same_volume ahead original_ahead atr '+
        'roundingExpenses tradingFeeCharges tradingRebates transferFeeBasis expenses contributions traded '+
        'fxEffect weighted fillRate turnover gain peak realized unrealized loss initial final deposits withdrawals '+
        'invested returned income proceeds capital pnl wins losses winRate return twr xirr drawdown volatility '+
        'sharpe sortino feeShare feeShareBasis profitFactor averageGain averageLoss mean median best worst '+
        'holdDays seconds etaError mark liquidation breakEven marketGain netGain basis flow out in').split(' '));
    function displayField(path,value) {
        const field=path.split('.').at(-1);
        return numericFields.has(field) || /(?:^|\.)candles\.\d+\.[1-5]$/.test(path) ? decimal(value) : value;
    }
    const tr = (key, fallback) => typeof messages !== 'undefined' && messages['ui.' + key] || fallback;
    const venues = {binance:'Binance',binanceus:'Binance.US',bitso:'Bitso',cryptocom:'Crypto.com',kraken:'Kraken',ndax:'NDAX',coinbase:'Coinbase',coinbaseexchange:'Coinbase',bitfinex:'Bitfinex',kucoin:'KuCoin',poloniex:'Poloniex'};
    const venue = value => venues[value] || String(value || '').replace(/(^|[ _-])\w/g, s => s.toUpperCase());
    const scope = a => JSON.stringify([a.mode,a.exchange,a.id,a.simulation || '']);
    // Account labels are exchange names; persisted IDs remain untouched in every request.
    const name = a => venue(a.exchange);
    const transparent='data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="24" height="24"/%3E';
    function setExchangeIcon(image,exchange) {
        const iconKey=({coinbaseexchange:'coinbase',binanceus:'binance'})[exchange] || exchange;
        const source=window.ExchangeIcons?.[iconKey] || transparent;
        if(image.getAttribute('src')===source)return;
        image.classList.toggle('has-exchange-icon',source!==transparent);
        image.onerror=()=>{image.onerror=null;image.classList.remove('has-exchange-icon');image.src=transparent;};
        image.src=source;
    }
    function exchangeIcon(exchange) {
        const image=document.createElement('img');image.className='exchange-icon';image.width=image.height=24;
        image.alt='';image.setAttribute('aria-hidden','true');setExchangeIcon(image,exchange);return image;
    }
    function account(a,caption=name(a)) {
        const badge=document.createElement('span');badge.className='account-name';
        const label=document.createElement('span');label.textContent=caption;
        badge.append(exchangeIcon(a.exchange),label);return badge;
    }
    // Keep native select semantics, values and keyboard handling, with the selected exchange at its left.
    const selectors=new WeakMap();
    function accountSelect(select,resolve) {
        let state=selectors.get(select);
        if(!state) {
            const shell=document.createElement('span');shell.className='account-selector';
            const image=exchangeIcon('');select.before(shell);shell.append(image,select);
            state={image,resolve};selectors.set(select,state);
            const update=()=>setExchangeIcon(image,state.resolve()?.exchange);
            select.addEventListener('change',update);select.addEventListener('input',update);
        }
        state.resolve=resolve;setExchangeIcon(state.image,resolve()?.exchange);
    }
    function historyName(a) {
        const parts = [name(a), a.state === 'archived' ? tr('archived','Archived simulation') :
            a.mode === 'paper' ? tr('current_simulation','Current simulation') : tr('exchange_history','Exchange order history')];
        if (a.started_ms) parts.push(tr('started','Started') + ' ' + new Date(a.started_ms).toLocaleString());
        const activity=a.ended_ms || a.at;
        if (a.mode==='paper' && activity) parts.push(tr(a.state==='archived'?'through':'latest_activity',a.state==='archived'?'Through':'Latest activity') + ' ' + new Date(activity).toLocaleString());
        return parts.join(' · ');
    }
    function technicalDetails(a) {
        const details = document.createElement('details'); details.className='technical-details';
        const summary = document.createElement('summary'); summary.textContent=tr('technical_ids','Technical identifiers');
        const value = document.createElement('p'); value.textContent=[a.id,a.simulation].filter(Boolean).join(' · ');
        details.append(summary,value); return details;
    }
    const zero = value => typeof value === 'string' && /^[+-]?0+(?:\.0+)?$/.test(value);
    function inactive(wallet, activity, a, now=Date.now()) {
        if (!zero(wallet.total) || !zero(wallet.used) || !zero(wallet.free) || !activity?.complete || !Array.isArray(activity.currencies) || !Number.isFinite(activity.checked_at_ms) || now-activity.checked_at_ms>65000 ||
            activity.checked_at_ms>now+30000 || activity.mode!==a.mode || activity.account!==a.id ||
            (a.mode==='paper' && activity.simulation!==a.simulation)) return false;
        if ((a.markets || []).some(m => m.symbol.split('/').includes(wallet.currency) &&
            ((m.orders || []).length || (m.pending || []).length || (m.unconfirmed || []).length))) return false;
        return !activity.currencies.includes(wallet.currency);
    }
    function currency(code) {
        const cell=document.createElement('span');cell.className='wallet-currency';
        const image=document.createElement('img');image.width=image.height=24;image.alt='';image.setAttribute('aria-hidden','true');
        const empty='data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="24" height="24"/%3E';
        image.src=window.CurrencyIcons?.[code] || empty;
        image.onerror=()=>{image.onerror=null;image.src=empty;};
        const label=document.createElement('strong');label.textContent=code;
        cell.append(image,label);return cell;
    }
    return {decimal,percent,displayField,tr,venue,scope,name,account,accountSelect,exchangeIcon,historyName,technicalDetails,inactive,currency};
})();
