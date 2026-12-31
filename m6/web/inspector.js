'use strict';

// Orders are immutable, read-only views. The daemon owns scope, accounting and owner checks.
window.Inspector = (() => {
    let generation = 0, owner = false, accounts = [], drawer, listPanel, marketPanel;
    const pendingPages = new Map();
    const empty = '—';
    const node = (tag, value = '', cls = '') => {
        const item = document.createElement(tag);
        item.className = cls;
        if(value instanceof Node)item.append(value);else item.textContent = value;
        return item;
    };
    const row = (...children) => {
        const r = node('div', '', 'oi-row');
        r.append(...children);
        return r;
    };
    function button(name, action, classes = 'btn btn-sm btn-outline-secondary') {
        const el = node('button', name, classes);
        el.type = 'button';
        el.onclick = action;
        return el;
    }
    const hint = value => node('small', value, 'subtle');
    const at = (ms, local = true) => {
        if (!ms || !Number.isFinite(new Date(Number(ms)).getTime())) return empty;
        const d = new Date(Number(ms));
        return local ? d.toLocaleString() : d.toISOString();
    };
    const amount = (value, unit = '') => value == null ? empty : (ClientView.decimal(value) + ' ' + unit).trim();
    const label = value => messages['ops.' + value] || String(value ?? empty).replaceAll('_', ' ');
    const status = o => o.status === 'open' && Number(o.filled) > 0 ? 'partially_filled' : o.status;
    const state = o => messages['ops.state_' + status(o)] || label(status(o));
    const identity = a => [a.mode, a.exchange, a.id, a.simulation ?? ''];
    const compact = (o, fields) => Object.fromEntries(fields.split(' ').filter(k => o?.[k] != null &&
        ['number','string','boolean'].includes(typeof o[k])).map(k=>[k,o[k]]));
    const delay = () => new Promise(done => setTimeout(done, 150));
    const scope = (a,m) => ({mode:a.mode, account:a.id, symbol:m?.symbol || '',
        ...(a.mode === 'paper' && a.simulation ? {simulation:a.simulation} : {})});

    async function page(a,m,index,order,range = {}) {
        const args = {...scope(a,m), page:index, ...range};
        if (order != null) args.order = String(order);
        const key = JSON.stringify(args), start = generation;
        if (pendingPages.has(key)) return pendingPages.get(key);
        const job = rpc('orders.history',args).then(result => {
            if (generation !== start || !Array.isArray(result.orders)) throw new Error('History unavailable');
            for (const o of result.orders) {
                if (a.mode !== o.mode || a.id !== o.account || a.exchange !== o.exchange ||
                    (m?.symbol && m.symbol !== o.symbol) || (a.simulation && a.simulation !== o.simulation)) {
                    throw new Error('Account changed');
                }
            }
            return result;
        }).finally(()=>{ if (generation === start) pendingPages.delete(key); });
        pendingPages.set(key,job);
        return job;
    }

    // The chart loads just its first history page unless the user requests older evidence.
    async function history(a,m,all = false,proceed = () => true,range = {}) {
        const orders = [], seen = new Set(), start = generation;
        for (let n = 0; ; n++) {
            if (generation !== start || !proceed(orders.length)) throw new Error('History interrupted');
            const data = await page(a,m,n,undefined,range);
            const before = orders.length;
            for (const o of data.orders) {
                const key = JSON.stringify([o.symbol,o.id]);
                if (!seen.has(key)) orders.push(o);
                seen.add(key);
            }
            if (!all || !data.more) return orders;
            if (before === orders.length) throw new Error('Incomplete history');
            await delay();
        }
    }

    function facts(pairs) {
        const dl = node('dl');
        for (const [key,value] of pairs) dl.append(node('dt',key), node('dd',value ?? empty));
        return dl;
    }
    function section(title,expanded,...children) {
        const card = node('details');
        card.open = expanded;
        card.append(node('summary',title), ...children);
        return card;
    }
    const fees = f => (f.fees || []).map(fee=>amount(fee.amount, fee.currency)).join(' + ') || empty;
    function execution(o) {
        const [base, quote] = o.symbol.split('/');
        const box = node('div');
        box.append(facts([['Quantity',amount(o.quantity,base)], ['Filled',amount(o.filled,base)],
            ['Remaining',amount(o.remaining,base)], ['Average fill price',amount(o.average_price,quote)]]));
        for (const f of o.fills || []) {
            box.append(node('strong','Fill ' + (f.id ?? empty)),facts([
                ['Executed',at(f.time_ms)],['Quantity',amount(f.quantity,base)],['Price',amount(f.price,quote)],['Fees',fees(f)]
            ]));
        }
        return box;
    }
    function financial(o) {
        const [base,quote] = o.symbol.split('/');
        const box = node('div');
        box.append(facts([['Reserved',amount(o.reserved,o.reserve_currency)],['Expected profit',amount(o.expected_profit,quote)]]));
        for (const f of o.fills || []) {
            box.append(node('strong','Fill ' + (f.id ?? empty)));
            if (o.side === 'buy') {
                box.append(facts([['Acquisition lot',f.lot_id],['Unit cost',amount(f.unit_cost,quote)],
                    ['Remaining inventory',amount(f.remaining_inventory,base)]]));
            } else {
                box.append(facts([['Matched cost',amount(f.cost,quote)],['Realized profit',amount(f.profit,quote)]]));
                for (const l of f.matches || []) box.append(node('small','BUY · ' + l.lot_id,'oi-accent'),
                    facts([['Matched',amount(l.quantity,base)],['Acquisition price',amount(l.price,quote)],
                        ['Lot cost',amount(l.cost,quote)],['Lot profit',amount(l.profit,quote)],['Remaining',amount(l.remaining,base)]]));
            }
        }
        return box;
    }
    function duration(ms) {
        if (ms == null || ms < 0) return empty;
        const seconds = Math.ceil(ms/1000);
        return [Math.floor(seconds/3600)+'h',Math.floor(seconds/60)%60+'m',seconds%60+'s'].join(' ');
    }
    function queueDetail(a,m,o) {
        const q = o.queue || {}, base = m.symbol.split('/')[0];
        const interval = Math.max(1000, periodMs(m)/120);
        const age=q.at_ms ? Date.now()-q.at_ms : 0;
        const stale = q.stale || age > interval*5;
        const freshness=stale ? 'Stale' : age > interval*2 ? 'Delayed' : '';
        const eta = q.eta ?? o.eta;
        const tag = a.mode === 'paper' ? 'Simulated' : q.type === 'exact' ? 'Exact' :
            q.type === 'estimated' ? 'Estimated' : 'Unavailable';
        const progress = q.original_ahead > 0 && q.ahead != null ?
            ClientView.percent(100*(1-Number(q.ahead)/Number(q.original_ahead)),1) : empty;
        return facts([
            ['Queue position',tag],['Better price levels',ClientView.decimal(q.better_levels)],['Better-priced volume',amount(q.better_volume,base)],
            ['Same price ahead',amount(q.same_volume,base)],['Total ahead',amount(q.ahead,base)],['Volume reduction',progress],
            ['Elapsed',o.created_ms ? duration(Date.now()-o.created_ms) : empty],
            ['Original estimate',at(q.original_eta ?? o.eta)],
            ['Original wait',o.created_ms && (q.original_eta ?? o.eta) ? duration((q.original_eta ?? o.eta)-o.created_ms) : empty],
            ['Estimated completion',eta ? at(eta) : 'Insufficient data'],
            ['Estimated remaining', !eta ? empty : stale || eta < Date.now() ? 'Stale estimate' : duration(eta-Date.now())],
            ['Estimated range',q.eta_low && q.eta_high ? at(q.eta_low)+' – '+at(q.eta_high) : empty],
            ['Observed',[freshness,at(q.at_ms)].filter(Boolean).join(' · ')],
            ...(q.depth_incomplete ? [['Market depth','Incomplete']] : [])
        ]);
    }

    // The output schema is explicit. No arbitrary raw payloads or proprietary fields in downloads.
    function project(o,local) {
        const stamp = ms => ({utc:at(ms,false),...(local ? {local:at(ms)} : {})});
        return {
            ...compact(o,'account mode simulation exchange symbol id role parent side type status price quantity filled remaining reserve_currency reserved archive fills_incomplete'),
            created:stamp(o.created_ms), updated:stamp(o.updated_ms),
            decision:compact(o.decision,'action confidence'),
            fills:(o.fills || []).map(f=>({
                ...compact(f,'id price quantity lot_id unit_cost remaining_inventory cost profit'), ...stamp(f.time_ms),
                fees:(f.fees || []).map(fee=>compact(fee,'amount currency')),
                matches:(f.matches || []).map(l=>compact(l,'lot_id quantity price cost profit remaining'))
            })),
            events:(o.events || []).map(e=>({...compact(e,'type origin quantity price fill_id'),...stamp(e.time_ms)}))
        };
    }
    function csv(value) {
        let s = String(value ?? '');
        // Preserve signed financial decimals while neutralizing spreadsheet formula prefixes.
        if (/^[\s\u0000-\u001f]*[=+@-]/.test(s) && !/^-?\d+(?:\.\d+)?$/.test(s)) s = "'" + s;
        return '"' + s.replaceAll('"','""') + '"';
    }
    const columns = ['mode','simulation','account','exchange','symbol','id','role','parent','side','type','status',
        'price','quantity','filled','remaining','created_utc','updated_utc','created_local','updated_local',
        'reserved','reserve_currency','archive','fills_incomplete','decision','fills','events'];
    function csvOrder(o) {
        const flat = {...o,created_utc:o.created.utc,updated_utc:o.updated.utc,
            created_local:o.created.local,updated_local:o.updated.local};
        return columns.map(key=>csv(typeof flat[key]==='object' ? JSON.stringify(flat[key]) : flat[key])).join(',')+'\r\n';
    }
    function reportRows(o) {
        const [base,quote] = o.symbol.split('/');
        const lines=[
            [o.symbol,o.role,o.side,'#'+o.id].filter(Boolean).join(' · '),
            [ClientView.name({mode:o.mode,exchange:o.exchange,id:o.account,simulation:o.simulation}),o.archive ? 'Archive '+o.archive : null].filter(Boolean).join(' · '),
            [o.type,o.status,amount(o.quantity,base),amount(o.price,quote),o.parent && 'Parent #'+o.parent].filter(Boolean).join(' · '),
            ['Placed',o.created.utc,o.created.local].filter(Boolean).join(' · '),
            ['Updated',o.updated.utc,o.updated.local].filter(Boolean).join(' · '),
            'Filled '+amount(o.filled,base)+' · Remaining '+amount(o.remaining,base)+' · Reserved '+amount(o.reserved,o.reserve_currency)
        ];
        if (o.fills_incomplete) lines.push('Incomplete execution evidence');
        for (const f of o.fills) {
            lines.push(['Fill #'+f.id,f.utc,f.local,amount(f.quantity,base),amount(f.price,quote),
                'Fees '+fees(f)].filter(Boolean).join(' · '));
            if (o.side==='buy') lines.push('Unit cost '+amount(f.unit_cost,quote)+' · Remaining inventory '+amount(f.remaining_inventory,base));
            else lines.push('Matched cost '+amount(f.cost,quote)+' · Realized profit '+amount(f.profit,quote));
            for (const lot of f.matches) lines.push(['BUY #'+lot.lot_id,amount(lot.quantity,base),
                'Cost '+amount(lot.cost,quote),'Profit '+amount(lot.profit,quote)].join(' · '));
        }
        for (const e of o.events) lines.push([e.utc,e.local,label(e.type),e.origin,e.quantity==null?null:ClientView.decimal(e.quantity),e.price==null?null:ClientView.decimal(e.price)].filter(Boolean).join(' · '));
        return lines;
    }

    // Text-only PDF with a fixed-width standard font. Emit only ASCII commands and escaped
    // literal strings, so JavaScript string offsets are exact PDF byte offsets.
    function pdf(rows) {
        const objects=['','', '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold >>'];
        const pages=[];
        const literal=value=>value.replace(/[()\\]/g,'\\$&');
        let stream='',y=0;
        function finishPage() {
            if (!stream) return;
            const content=objects.push('<< /Length '+stream.length+' >>\nstream\n'+stream+'endstream');
            const page=objects.push('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] '+
                '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '+content+' 0 R >>');
            pages.push(page+' 0 R');
        }
        function beginPage() {
            finishPage();
            stream='0.08 0.16 0.26 rg 0 731 612 61 re f\n1 1 1 rg\n'+
                'BT /F2 13 Tf 34 754 Td (TRADEMINATOR   /   Order history) Tj ET\n'+
                'BT /F1 10 Tf 510 754 Td (Page '+(pages.length+1)+') Tj ET\n'+
                '0.08 0.16 0.26 rg\n';
            y=705;
        }
        for (const record of rows) {
            if (y<140) beginPage();
            for (let j=0;j<record.length;j++) {
                const value=record[j].replaceAll('·','|').replaceAll('—','-').replace(/[\u00a0\u202f]/g,' ');
                if (/[^ -~]/.test(value)) return null;
                const width=j===0?80:98;
                for (let i=0;i<value.length;i+=width) {
                    if (y<36) beginPage();
                    stream+='BT '+(j===0?'/F2 11':'/F1 9')+' Tf 34 '+y+' Td ('+literal(value.slice(i,i+width))+') Tj ET\n';
                    y-=j===0?19:14;
                }
            }
            y-=12;
        }
        finishPage();
        objects[0]='<< /Type /Catalog /Pages 2 0 R >>';
        objects[1]='<< /Type /Pages /Count '+pages.length+' /Kids ['+pages.join(' ')+'] >>';
        let output='%PDF-1.4\n',xref='xref\n0 '+(objects.length+1)+'\n0000000000 65535 f \n';
        objects.forEach((obj,i)=>{
            xref+=String(output.length).padStart(10,'0')+' 00000 n \n';
            output+=(i+1)+' 0 obj\n'+obj+'\nendobj\n';
        });
        return output+xref+'trailer\n<< /Root 1 0 R /Size '+(objects.length+1)+' >>\nstartxref\n'+output.length+'\n%%EOF\n';
    }
    function printUnicode(rows) {
        const paper=node('section','','oi-print');
        paper.append(node('h2','Trademinator · Order history'));
        for (const lines of rows) {
            const article=node('article');
            lines.forEach((line,i)=>article.append(node(i?'p':'h3',line)));
            paper.append(article);
        }
        document.body.append(paper);
        document.body.classList.add('oi-printing');
        try { window.print(); } finally { paper.remove(); document.body.classList.remove('oi-printing'); }
    }
    function exportsBar(getRows) {
        const local = node('input'), label = node('label'), output = hint('');
        local.type='checkbox';
        local.className='form-check-input';
        label.append(local,' Include local time');
        const box = row(label);
        output.role = 'status';
        let busy = false, cancelled = false;
        const cancel = button('Cancel',()=>{ cancelled = true; });
        cancel.hidden = true;
        async function start(type) {
            if (busy) return;
            const initial = generation, localTime = local.checked;
            busy = true;
            cancelled = false;
            cancel.hidden = false;
            output.textContent = 'Preparing export…';
            const live = () => !cancelled && initial === generation && box.isConnected;
            try {
                const records = await getRows(n=>{ output.textContent = n+' orders checked'; return live(); });
                if (!records.length) { output.textContent = 'No matching orders'; return; }
                const parts = [type==='csv' ? columns.join(',')+'\r\n' : '['];
                const report=[];
                for (let i=0; i<records.length; i++) {
                    if (!live()) return;
                    const record = project(records[i],localTime);
                    if (type==='pdf') report.push(reportRows(record));
                    else parts.push(type==='csv' ? csvOrder(record) : (i?',':'')+JSON.stringify(record));
                    if (i%50===49) {
                        output.textContent = (i+1)+' / '+records.length;
                        await new Promise(done=>setTimeout(done,0));
                    }
                }
                const documentData=type==='pdf' ? pdf(report) : null;
                if (type==='pdf' && !documentData) {
                    // Use browser font shaping when unsupported glyphs require native printing.
                    output.textContent='Choose Save as PDF to preserve all characters.';
                    printUnicode(report);
                    return;
                } else {
                    if (type==='json') parts.push(']');
                    const link = node('a');
                    link.download = 'Trademinator-'+records[0].mode+'-orders.'+type;
                    link.href = URL.createObjectURL(new Blob(type==='pdf'?[documentData]:parts,{type:type==='pdf'?'application/pdf':type==='json'?'application/json':'text/csv;charset=utf-8'}));
                    document.body.append(link);
                    link.click();
                    link.remove();
                    setTimeout(()=>URL.revokeObjectURL(link.href),30000);
                }
                output.textContent=records.length+' orders prepared';
            } catch { output.textContent='Export unavailable. Refresh the history and retry.'; }
            finally {
                if (cancelled) output.textContent='Export cancelled';
                busy=false;
                cancel.hidden=true;
            }
        }
        for (const type of ['csv','json','pdf']) box.append(button(type.toUpperCase(),()=>start(type)));
        box.append(cancel,output);
        return box;
    }

    // Only recorded links connect orders. Similar prices or timestamps never imply a relationship.
    function related(rows,o) {
        const available = new Map(rows.map(r=>[String(r.id),r]));
        available.set(String(o.id),o);
        const links = new Map();
        for (const item of available.values()) {
            const id = String(item.id);
            for (const edge of [item.parent,item.replaces,item.replacement]) if (edge != null) {
                const other = String(edge);
                if (!links.has(other)) links.set(other,[]);
                if (!links.has(id)) links.set(id,[]);
                links.get(other).push(id);
                links.get(id).push(other);
            }
        }
        const found = new Set([String(o.id)]);
        for (const id of found) for (const ref of links.get(id) || []) found.add(ref);
        return [...found].map(id=>available.get(id)).filter(Boolean);
    }

    const bookmark = (a,m,o) => '#order='+encodeURIComponent(JSON.stringify([...identity(a),m.symbol,String(o.id)]));
    const pageSuffix = '&view=page';
    const orderHash = hash => hash.endsWith(pageSuffix) ? hash.slice(0,-pageSuffix.length) : hash;
    function presentation(item, fullPage) {
        if (fullPage && item.replaying) item.present?.();
        item.fullPage=fullPage;
        item.hash=item.baseHash+(fullPage ? pageSuffix : '');
        item.panel.classList.toggle('oi-page',fullPage);
        item.panel.setAttribute('aria-label',fullPage ? 'Order details' : 'Order inspector');
        item.viewButton.textContent=fullPage ? 'Back to side panel' : 'View full page';
        item.heading.textContent=fullPage ? 'Order details' : 'Order inspector';
        const workspace=document.getElementById('workspace');
        if (workspace) workspace.inert=fullPage;
        if (fullPage) item.panel.querySelectorAll('.oi-sections > details').forEach(card=>card.open=true);
    }
    function close(restoreUrl=true) {
        if (!drawer) return;
        const item = drawer;
        drawer = null;
        clearTimeout(item.timer);
        item.matches?.reset();
        item.panel.remove();
        const workspace=document.getElementById('workspace');
        if (workspace) workspace.inert=false;
        if (item.replaying) window.Charts?.resume(item.a,item.m);
        if (restoreUrl && location.hash===item.hash) window.history.replaceState(null,'',location.pathname+location.search+item.previous);
        if (item.returnTo?.isConnected) item.returnTo.focus({preventScroll:true});
    }
    function timeline(item,o) {
        const shell = section('Lifecycle',true);
        const events = node('div','','oi-timeline'), links = row(), controls = row(), stamp = hint('');
        let chain = [o], selected = -1, combined = false, ordered = [];
        const previous = button('Previous event',()=>focus(selected-1));
        const next = button('Next event',()=>focus(selected+1));
        item.present=()=>focus(-1);
        const present = button('Return to present',item.present);
        controls.append(previous,next,present);
        function focus(i) {
            if (drawer!==item) return;
            selected=i;
            previous.disabled=i<=0;
            next.disabled=i>=ordered.length-1;
            present.disabled=i<0;
            const wasReplaying=item.replaying;
            item.replaying=i>=0;
            // Replay uses the market chart alongside the original side panel.
            if (item.replaying && item.fullPage) {
                presentation(item,false);
                window.history.replaceState(null,'',item.hash);
            }
            item.panel.classList.toggle('oi-historical',item.replaying);
            events.querySelector('[aria-current]')?.removeAttribute('aria-current');
            if (!item.replaying) {
                if (wasReplaying) window.Charts?.resume(item.a,item.m);
                stamp.textContent='';
                return;
            }
            const {event:e,order} = ordered[i];
            events.children[i]?.setAttribute('aria-current','step');
            const known = item.a.markets?.find(m=>m.symbol===item.m.symbol);
            if (known && e.time_ms && !item.focusedMarket) {
                item.focusedMarket=true;
                window.openMarket?.(item.a,known);
                // Market navigation may change the fragment. Retain the order bookmark.
                if (drawer===item) window.history.replaceState(null,'',item.hash);
            }
            const chart = known && e.time_ms && window.Charts?.focus(item.a,known,e.time_ms,order);
            const recorded = [at(e.time_ms),label(e.type),'#'+order.id,e.price==null?null:ClientView.decimal(e.price),e.quantity==null?null:ClientView.decimal(e.quantity),e.origin,
                e.action,e.confidence!=null && ClientView.percent(100*e.confidence),
                e.available != null && 'Available '+ClientView.decimal(e.available),e.reserved != null && 'Reserved '+ClientView.decimal(e.reserved)].filter(Boolean);
            if (!chart) recorded.push('Chart unavailable');
            stamp.textContent=recorded.join(' · ');
        }
        function redraw() {
            events.replaceChildren();
            links.replaceChildren();
            const shown = combined ? chain : [o];
            ordered=shown.flatMap(order=>(order.events || []).map(event=>({event,order})))
                .sort((x,y)=>(x.event.time_ms || 0)-(y.event.time_ms || 0));
            if (!ordered.length) events.append(hint('No lifecycle evidence recorded.'));
            ordered.forEach(({event:e,order},i)=>{
                const action=button('',()=>focus(i),'oi-event');
                action.append(hint(at(e.time_ms)),node('b',[label(e.type),e.quantity==null?null:ClientView.decimal(e.quantity),e.price==null?null:ClientView.decimal(e.price)].filter(Boolean).join(' · ')),
                    hint([combined ? '#'+order.id : null,e.origin,e.action,e.confidence!=null ? ClientView.percent(100*e.confidence) : null,e.reason].filter(Boolean).join(' · ')));
                events.append(action);
            });
            if (combined) {
                for (const member of chain) links.append(button('#'+member.id,()=>open(item.a,item.m,member)));
                links.append(hint('Export related orders'),exportsBar(()=>chain));
            }
            focus(-1);
        }
        const switchView = button('Load related orders',async ()=>{
            switchView.disabled=true;
            switchView.textContent='Working on it… Loading related orders';
            try {
                if (!combined) {
                    chain=related(await history(item.a,item.m,true,n=>{
                        switchView.textContent=n+' checked';
                        return drawer===item;
                    }),o);
                }
                if (item!==drawer) return;
                combined=!combined;
                switchView.textContent=combined ? 'Individual order' : 'Load related orders';
                redraw();
            } catch { switchView.textContent='Retry related orders'; }
            finally { switchView.disabled=false; }
        });
        const replay = node('div','','oi-replay');
        replay.append(node('strong','Historical view'),stamp,controls,hint('Only recorded event evidence is shown.'));
        shell.append(row(switchView),links,replay,events);
        redraw();
        return shell;
    }

    function orderOverview(a,m,o) {
        const [base,quote]=m.symbol.split('/');
        const box = node('div','','oi-overview');
        if (o.fills_incomplete) box.append(node('small','Incomplete execution evidence','op-tag amber'));
        const ratio = Number(o.quantity)>0 && o.filled != null ? Number(o.filled)/Number(o.quantity) : null;
        box.append(node('strong',amount(o.price,quote)),hint([state(o), amount(o.remaining,base)+' remaining'].join(' · ')));
        if (Number.isFinite(ratio)) {
            const progress=node('progress');
            progress.max=1;
            progress.value=ratio;
            progress.setAttribute('aria-label','Order filled');
            box.append(progress,hint(Number((ratio*100).toFixed(3))+'% filled'));
        }
        return box;
    }
    function compatibility(item,o) {
        item.matches?.reset();
        const token=item.matchRequest=(item.matchRequest || 0)+1;
        if (['cancelled','canceled'].includes(status(o))) return null;
        const card=section('Buy / sell compatibility',true);
        card.classList.add('oi-compatibility');
        const message=hint('Working on it… Reading recorded buy / sell matches.');
        message.role='status';message.setAttribute('aria-live','polite');
        card.append(message);
        if (!item.evidence) return card;
        const valid=()=>drawer===item && token===item.matchRequest;
        const stop=button('Stop loading matches',()=>{
            item.matchRequest++;message.textContent='Match lookup stopped. Reopen the order to retry.';stop.remove();
            card.setAttribute('aria-busy','false');
        });
        function unmatched() {
            const bubble=node('div','','oi-unmatched-bubble '+o.side);
            bubble.append(node('strong',label(o.side)+' #'+o.id),hint(amount(window.SaleMatches.trimDecimal(o.filled),o.symbol.split('/')[0])+' filled'));
            card.append(bubble);
            message.textContent=o.fills_incomplete ? 'Complete execution evidence is unavailable; confirmed matches cannot be shown.'
                : o.side==='buy' ? 'No confirmed sell matches found for this buy. Its inventory may still be waiting to sell.'
                : 'No confirmed buy / sell matches recorded yet. Open orders show realized profit after matched fills are recorded.';
        }
        async function load() {
            card.setAttribute('aria-busy','true');
            try {
                const graph=window.SaleMatches?.create();
                if (!graph) throw new Error('Graph unavailable');
                if (o.fills_incomplete) {unmatched();return;}
                let candidates=[o];
                if (o.side==='buy') {
                    const lots=new Set((o.fills || []).map(f=>f.lot_id).filter(Boolean));
                    if (!lots.size) { unmatched();return; }
                    card.append(stop);
                    candidates=(await history(item.a,item.m,true,count=>{
                        if (valid()) message.textContent='Working on it… '+count+' orders checked for linked sales.';
                        return valid();
                    })).filter(order=>order.side==='sell' && (order.fills || []).some(f=>(f.matches || []).some(m=>lots.has(m.lot_id))));
                }
                if (!valid()) return;
                const sales=[];
                for (const order of candidates) {
                    if (order.side!=='sell' || order.fills_incomplete) continue;
                    const fills=(order.fills || []).filter(f=>f.matches?.length && f.cost!=null && f.profit!=null);
                    if (!fills.length) continue;
                    const cost=graph.sum(fills.map(f=>f.cost)), profit=graph.sum(fills.map(f=>f.profit));
                    sales.push({id:order.id,quantity:graph.sum(fills.map(f=>f.quantity)),cost,profit,
                        percent:Number(cost)>0 ? String(Number(profit)/Number(cost)*100) : null,
                        matches:fills.flatMap(f=>f.matches.map(m=>({...m,price:f.price})))});
                }
                if (!sales.length) { unmatched();return; }
                message.textContent='Confirmed allocations: green buy lots connect to red sells. Profit uses recorded costs and fees.';
                item.matches=graph;
                const host=node('div');card.append(host);
                graph.mount(host,{sales},{...item.m,orders:candidates},JSON.stringify([...identity(item.a),item.m.symbol,o.id]),
                    {label,num:ClientView.decimal,pct:ClientView.percent});
                // A selected SELL displays every linked BUY, including those beyond the graph's first page.
                if (o.side==='sell') host.querySelector('.sm-node.sell')?.click();
            } catch {
                if (valid()) message.textContent='Compatibility matches unavailable. Reopen this order to retry.';
            } finally {
                if (valid()) {stop.remove();card.setAttribute('aria-busy','false');}
            }
        }
        load();
        return card;
    }

    function orderSections(item,o) {
        const {a,m,panel} = item;
        const group=node('div','','oi-sections');
        group.append(orderOverview(a,m,o));
        const marketDetails = [['Account',ClientView.account(a)],['Exchange',ClientView.account(a)],['Market',m.symbol],['ID',o.id],
            ['Type',o.type ?? (o.price != null ? 'Limit' : empty)],['Parent',o.parent],['Placed',at(o.created_ms)],
            ['Updated',at(o.updated_ms)],['Reason',o.reason ? label(o.reason) : empty]];
        if (o.archive) marketDetails.push(['Archive',o.archive]);
        group.append(section('Order',true,facts(marketDetails)),ClientView.technicalDetails(a));
        if (['open','partially_filled'].includes(status(o))) {
            item.queue=section('Queue and fulfilment',true,queueDetail(a,m,o));
            group.append(item.queue);
        }
        group.append(section('Execution',false,execution(o)));
        if (owner) {
            const d=o.decision || {};
            group.append(section('Intelligence',false,facts([['Signal',d.action],['Confidence',ClientView.decimal(d.confidence)],
                ['Model',d.model_id],['Candle period',d.period || (o.period_ms ? o.period_ms/60000+' min' : empty)],['Projection',ClientView.decimal(d.forecast?.projection)],['Decision',d.reason ?? d.outcome]])));
        }
        const matches=compatibility(item,o);
        if (matches) group.append(matches);
        group.append(section('Financial',false,financial(o)));
        const lifecycle=timeline(item,o);
        lifecycle.classList.add('oi-lifecycle');
        group.append(lifecycle);
        if (o.account && o.mode && o.exchange) group.append(exportsBar(()=>[o]));
        panel.querySelector('.oi-sections')?.remove();
        panel.append(group);
        if (item.fullPage) group.querySelectorAll(':scope > details').forEach(card=>card.open=true);
    }
    const periodMs = m => {
        const parts = /^(\d+)([mhdw])$/.exec(m.period);
        return m.period_ms || (parts ? Number(parts[1])*({m:60000,h:3600000,d:86400000,w:604800000})[parts[2]] : 0);
    };
    function activeOrderKey(m,id) {
        const found=m.orders?.find(row=>String(row.id)===String(id));
        return found && JSON.stringify([found.status,found.filled,found.remaining,found.price]);
    }
    function open(a,m,o) {
        if (!active || !m?.symbol || o?.id == null) return;
        const fullPage=location.hash.endsWith(pageSuffix);
        const previous = drawer?.previous ?? (location.hash.startsWith('#order=') ? '' : location.hash);
        const trigger=drawer?.returnTo || document.activeElement;
        close(false);
        const panel=node('aside','','oi-drawer panel');
        panel.id='oi-inspector';
        panel.setAttribute('aria-label','Order inspector');
        const hash = bookmark(a,m,o);
        const item = drawer = {a,m,panel,previous,hash,baseHash:hash,returnTo:trigger};
        const exit = button('Close',()=>close());
        const message = hint('Working on it… Reading stored order evidence.');
        message.role='status';message.setAttribute('aria-live','polite');
        const line = node('h2',[m.symbol,label(o.role),label(o.side)].join(' · '));
        const viewButton=button('View full page',()=>{
            if (drawer!==item) return;
            presentation(item,!item.fullPage);
            window.history.pushState(null,'',item.hash);
            panel.scrollTop=0;
            viewButton.focus({preventScroll:true});
        },'btn btn-sm btn-primary');
        item.viewButton=viewButton;
        item.heading=node('b','Order inspector');
        const heading = row(item.heading,row(viewButton,exit));
        heading.classList.add('oi-heading');
        const top=node('div','','oi-title');
        top.append(hint(ClientView.account(a)),line,message);
        panel.append(heading,top);
        document.body.append(panel);
        presentation(item,fullPage);
        if (item.hash!==location.hash) window.history.pushState(null,'',item.hash);
        exit.focus({preventScroll:true});
        window.Charts?.select?.(a,m,o);
        orderSections(item,{...o,symbol:m.symbol});
        async function update(initial) {
            if (drawer!==item) return;
            const token=item.request=(item.request || 0)+1;
            clearTimeout(item.timer);
            try {
                if (initial || (!document.hidden && !item.replaying && item.queue)) {
                    const data = await page(a,m,0,o.id);
                    if (drawer!==item || token!==item.request) return;
                    const record=data.orders.find(x=>String(x.id)===String(o.id));
                    if (!record) {
                        message.textContent='No stored order records found for this order.';
                        panel.querySelector('.oi-sections')?.remove();
                        item.matches?.reset();++item.matchRequest;
                        return;
                    }
                    item.evidence=true;
                    if (item.replaying) { item.timer=setTimeout(()=>update(false),3000); return; }
                    const current=item.m.orders?.find(row=>String(row.id)===String(record.id));
                    const value={...o,...current,...record,symbol:m.symbol};
                    line.textContent=[m.symbol,label(value.role),label(value.side)].join(' · ');
                    message.textContent='Read only · '+(data.truncated ? 'Some evidence unavailable' : 'Stored order evidence');
                    const digest=JSON.stringify([value.status,value.filled,value.updated_ms]);
                    if (initial || digest!==item.digest) {
                        item.digest=digest;
                        window.Charts?.select?.(item.a,item.m,value);
                        item.queue=null;
                        orderSections(item,value);
                    } else if (item.queue) {
                        item.queue.querySelector('dl').replaceWith(queueDetail(a,m,value));
                    }
                }
            } catch { if (drawer===item && token===item.request) {
                message.textContent='Stored evidence unavailable. Showing the last available values.';
                const matchStatus=panel.querySelector('.oi-compatibility [role=status]');
                if (!item.evidence && matchStatus) matchStatus.textContent='Compatibility evidence unavailable. Reopen the order to retry.';
            } }
            if (item===drawer && token===item.request && item.queue && item.m.orders) item.timer=setTimeout(()=>update(false),Math.max(1000,periodMs(item.m)/120));
        }
        item.refresh=()=>update(true);
        item.id=o.id;
        update(true);
    }

    function restore(all,authorized) {
        if (owner !== (authorized === true)) reset();
        owner=authorized===true;
        accounts=all;
        if (!active || !location.hash.startsWith('#order=')) {
            if (drawer && !drawer.replaying) close(false);
            return;
        }
        if (drawer?.baseHash===orderHash(location.hash)) {
            if (drawer.hash!==location.hash) presentation(drawer,location.hash.endsWith(pageSuffix));
            const account=accounts.find(a=>identity(a).every((k,i)=>k===identity(drawer.a)[i]));
            const market=account?.markets?.find(m=>m.symbol===drawer.m.symbol);
            if (market) {
                const changed=activeOrderKey(market,drawer.id)!==activeOrderKey(drawer.m,drawer.id);
                drawer.a=account;
                drawer.m=market;
                if (changed && !drawer.replaying) drawer.refresh();
            }
            return;
        }
        if (drawer) close(false);
        let key;
        try { key=JSON.parse(decodeURIComponent(orderHash(location.hash).slice(7))); } catch { return; }
        if (!Array.isArray(key) || key.length!==6 || key.some(k=>typeof k!=='string' || k.length>128)) return;
        const a=accounts.find(x=>identity(x).every((k,i)=>k===key[i]));
        if (!a) return;
        const m=a.markets?.find(x=>x.symbol===key[4]) ?? {symbol:key[4]};
        const order=m.orders?.find(x=>String(x.id)===key[5]) || {id:key[5]};
        open(a,m,order);
    }
    window.addEventListener('hashchange',()=>restore(accounts,owner));
    document.addEventListener('click',event=>{
        if (drawer && event.target.closest('#nav button')) {
            close(false);
            if (location.hash.startsWith('#order=')) window.history.replaceState(null,'',location.pathname+location.search);
        }
    },true);
    document.addEventListener('keydown',e=>{
        if (drawer && e.key==='Escape' && !document.querySelector('dialog[open]')) close();
    });

    function input(name,type='search') {
        const field=node('input','','form-control');
        field.type=type;
        field.placeholder=name;
        field.setAttribute('aria-label',name);
        return field;
    }
    function select(name,choices) {
        const field=node('select','','form-select');
        field.setAttribute('aria-label',name);
        for (const [value,title] of choices) field.add(new Option(title,value));
        return field;
    }
    function historyGroups(choices) {
        const groups=new Map(), seen=new Set();
        for (const a of choices) {
            const id=JSON.stringify(identity(a));
            if (seen.has(id)) continue;
            seen.add(id);
            const key=JSON.stringify([a.exchange,a.mode]);
            if (!groups.has(key)) groups.set(key,{key,exchange:a.exchange,mode:a.mode,scopes:[]});
            groups.get(key).scopes.push(a);
        }
        return [...groups.values()];
    }
    function panel(choices,market) {
        let groups=historyGroups(choices);
        const root=node('section','','oi-history panel');
        const head=row(node('h2','Order history'));
        const account=select('Exchange and mode',[]);
        let selected;
        function options(key) {
            account.replaceChildren();
            groups.forEach((g,i)=>account.add(new Option(ClientView.name(g)+' · '+ClientView.tr('mode_'+g.mode,g.mode==='live'?'Live':'Paper'),String(i))));
            account.selectedIndex=Math.max(0,groups.findIndex(g=>g.key===key));
            selected=groups[account.selectedIndex];
        }
        options();
        if (!market) {head.append(account);ClientView.accountSelect(account,()=>selected);}
        const filters=node('div','','oi-filters');
        const search=input('Search order ID'), symbol=input('Market'), from=input('From','date'), to=input('Through','date');
        const localDate=d=>[d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');
        const today=new Date(), beginning=new Date(today);
        beginning.setDate(beginning.getDate()-29);
        from.value=localDate(beginning);to.value=localDate(today);
        const option=(name,values)=>select(name,[['',name],...values.map(v=>[v,messages['ops.state_'+v] || label(v)])]);
        const role=option('All roles',['main','backup','unidentified']);
        const side=option('Both sides',['buy','sell']);
        const statusFilter=option('All states',['pending','open','partially_filled','filled','closed','cancelled','expired','rejected','replaced']);
        const titled=(name,control)=>{ const label=node('label',name); label.append(control); return label; };
        if (!market) filters.append(titled('Market',symbol));
        filters.append(titled('Order ID',search),titled('Role',role),titled('Side',side),titled('State',statusFilter),
            titled('Activity from',from),titled('Through',to));
        const output = node('div','','oi-results'), message = hint('');
        message.role='status';message.setAttribute('aria-live','polite');
        let rows=[], pages=[], streams=[], range={}, index=0, job=0, busy=false, complete=false, more=false, pendingStreams=null, timer;
        const prev=button('Previous',()=>visit(index-1));
        const next=button('Next',()=>visit(index+1));
        const reload=button('Refresh',()=>load());
        const stop=button('Stop',()=>{job++;clearTimeout(timer);if(pendingStreams)streams=pendingStreams;pendingStreams=null;complete=false;more=false;waiting(false);message.textContent='Loading stopped · '+rows.length+' rows shown. Refresh to retry.';});
        stop.hidden=true;
        function dateRange() {
            const range={};
            if (from.value) range.from=String(new Date(from.value+'T00:00:00').getTime());
            if (to.value) {
                const end=new Date(to.value+'T00:00:00');end.setDate(end.getDate()+1);
                range.to=String(end.getTime());
            }
            if (Object.values(range).some(v=>!Number.isSafeInteger(Number(v)) || Number(v)<0) ||
                (range.from && range.to && Number(range.from)>=Number(range.to))) throw new Error('Invalid date range');
            return range;
        }
        const inputValues = () => {
            const id=search.value.trim().toLowerCase(), pair=symbol.value.trim().toLowerCase();
            const r=role.value,s=side.value,k=statusFilter.value;
            return o=>(!id || String(o.id).toLowerCase().includes(id)) && (!pair || o.symbol.toLowerCase().includes(pair)) &&
                (!r || o.role===r) && (!s || o.side===s) && (!k || status(o)===k || (k==='cancelled' && o.status==='canceled'));
        };
        function show() {
            output.replaceChildren();
            const current=rows;
            for (const o of current) {
                const a=selected.scopes.find(a=>a.id===o.account && a.mode===o.mode &&
                    (a.simulation??null)===(o.simulation??null));
                const [base,quote]=o.symbol.split('/');
                const b=button('',()=>{
                    const m=a.markets?.find(x=>x.symbol===o.symbol) || {symbol:o.symbol};
                    open(a,m,o);
                },'oi-order');
                const name=node('span');
                name.append(node('b',o.symbol),hint('#'+o.id));
                const details=node('span');
                details.append(node('b',amount(o.price,quote)),hint(amount(o.filled ?? empty,base)+' filled'));
                b.append(name, node('span',[label(o.role),label(o.side)].join(' · '),
                    'op-tag '+(o.side==='buy'||o.side==='sell'?o.side:'')),
                    details,node('span',state(o)),hint(at(o.created_ms)));
                output.append(b);
            }
            if (complete) {
                if (!current.length) output.append(hint('No orders found for this exchange, mode, date range and filters.'));
                message.textContent=rows.length ? 'Page '+(index+1)+' · '+rows.length+' orders shown'+(more?' · More available':' · End of results')
                    : '0 orders found.';
            }
            prev.disabled=busy || index===0;
            next.disabled=busy || !complete || !more;
        }
        function waiting(value) {
            busy=value;root.setAttribute('aria-busy',String(value));
            reload.disabled=value;stop.hidden=!value;
            exports.querySelectorAll('button').forEach(b=>b.disabled=value || !complete);
            show();
        }
        async function visit(target) {
            if (busy || target<0) return;
            if (pages[target]) {
                index=target;({rows,more}=pages[target]);complete=true;show();return;
            }
            const id=++job, start=generation;
            const valid=()=>job===id && generation===start && root.isConnected;
            const checkpoint=streams.map(s=>({...s,buffer:[...s.buffer]}));pendingStreams=checkpoint;
            index=target;rows=[];complete=false;waiting(true);
            message.textContent='Working on it… Loading the newest available orders.';
            try {
                while (rows.length<20) {
                    // A head from each simulation is necessary to merge chronologically.
                    // Keep only small bounded buffers; never drain all histories for a count.
                    const needed=streams.filter(s=>!s.buffer.length && s.more);
                    // Match the daemon's small visual-worker budget, even with many runs.
                    for (let offset=0;offset<needed.length;offset+=2) {
                        if (!valid()) return;
                        await Promise.all(needed.slice(offset,offset+2).map(async s=>{
                            const data=await page(s.account,market,0,undefined,{...range,view:'list',count:Math.min(5,20-rows.length),...(s.cursor?{cursor:s.cursor}:{})});
                            if (!valid()) return;
                            if (data.more && (!data.orders.length || !data.next || data.next===s.cursor)) throw new Error('Incomplete history');
                            s.buffer=data.orders;s.more=!!data.more;s.cursor=data.next;
                        }));
                    }
                    if (!valid()) return;
                    const available=streams.filter(s=>s.buffer.length);
                    if (!available.length) break;
                    available.sort((a,b)=>b.buffer[0].created_ms-a.buffer[0].created_ms ||
                        JSON.stringify(identity(a.account)).localeCompare(JSON.stringify(identity(b.account))));
                    rows.push(available[0].buffer.shift());show();
                    message.textContent='Working on it… '+rows.length+' of up to 20 rows loaded on this page.';
                    // Let the browser paint rows even when responses resolve immediately.
                    if (rows.length%5===0) await new Promise(resolve=>setTimeout(resolve,0));
                }
                if (!valid()) return;
                more=streams.some(s=>s.buffer.length || s.more);
                pages[index]={rows:[...rows],more};pendingStreams=null;complete=true;waiting(false);
            } catch {
                if (!valid()) return;
                streams=checkpoint;pendingStreams=null;more=false;waiting(false);
                message.textContent='Order history loading failed · '+rows.length+' rows shown. This page is incomplete. Refresh to retry.';
            }
        }
        function load() {
            clearTimeout(timer);++job;
            rows=[];pages=[];index=0;complete=false;more=false;pendingStreams=null;busy=false;
            try { range={...dateRange(),search:search.value.trim(),market:symbol.value.trim(),role:role.value,side:side.value,state:statusFilter.value}; }
            catch { waiting(false);message.textContent='Choose a valid date range: From must be on or before Through.';return; }
            streams=selected.scopes.map(account=>({account,buffer:[],more:true,cursor:null}));
            return visit(0);
        }
        account.onchange=()=>{selected=groups[account.selectedIndex];load();};
        filters.oninput=()=>{
            ++job;clearTimeout(timer);rows=[];pages=[];complete=false;more=false;waiting(true);
            message.textContent='Working on it… Updating the filters.';
            timer=setTimeout(()=>load(),300);
        };
        const exports=exportsBar(async proceed=>{
            // Export explicitly requests the whole filtered history, independently of
            // page navigation. Preserve all evidence fields in existing exports.
            if (!complete || busy) throw new Error('History not ready');
            const id=job, start=generation, scopes=[...selected.scopes], dates=dateRange(), matches=inputValues();
            const collected=[];
            for (const a of scopes) {
                const records=await history(a,market,true,count=>id===job && generation===start && proceed(collected.length+count),dates);
                if (id!==job || generation!==start) throw new Error('History changed');
                collected.push(...records.filter(matches));
            }
            return collected.sort((a,b)=>b.created_ms-a.created_ms);
        });
        head.append(reload);
        for (const input of [account,...filters.querySelectorAll('input,select')]) input.dataset.focus='order-history-'+input.getAttribute('aria-label');
        root.append(head,filters,row(stop,message),output,row(prev,next),
            hint('Dates include orders placed or filled during the selected local days. Matching saved histories are selected automatically. Clear both dates for all history.'),exports);
        return {root,load,update(next){
            const key=selected.key;groups=historyGroups(next);options(key);
            if (!market) ClientView.accountSelect(account,()=>selected);
            load();
        }};
    }
    // Snapshot refreshes replace the surrounding DOM. Reattach controls and restore focus.
    function attach(container,choices,market) {
        if (!choices.length) return;
        const key=JSON.stringify([choices.map(identity),market?.symbol,owner]);
        let target=market ? marketPanel : listPanel;
        if (target && !market && target.key!==key) {
            target.key=key;container.append(target.root);target.update(choices);return;
        }
        if (!target || target.key!==key) {
            target={key,...panel(choices,market)};
            if (market) marketPanel=target;
            else listPanel=target;
            container.append(target.root);
            target.load(0);
        } else container.append(target.root);
    }
    function reset() {
        ++generation;
        close(false);
        owner=false;
        accounts=[];
        pendingPages.clear();
        listPanel?.root.remove();
        marketPanel?.root.remove();
        listPanel=marketPanel=null;
        document.querySelectorAll('.oi-print').forEach(n=>n.remove());
    }
    return {
        history,open,reset,restore,
        mount(container,a,m) { attach(container,[a],m); },
        list(container,all) { attach(container,all,null); }
    };
})();
