'use strict';

window.CreditPriority = (() => {
    let signature='',dirty=false,submitted=false,conflict=false,dragged=null,latest=null;
    const tr=ClientView.tr;
    const list=()=>document.getElementById('credit-markets');
    const status=()=>document.getElementById('priority-status');
    const rows=()=>[...list().children];
    const movable=row=>row?.dataset.access && !row.hasAttribute('data-pinned');
    const button=(text,label,fn)=>{
        const b=document.createElement('button');b.type='button';b.textContent=text;b.setAttribute('aria-label',label);b.onclick=fn;return b;
    };
    function changed() {
        dirty=true;status().textContent=tr('priority_unsaved','Priority order changed. Save to apply.');refresh();
    }
    function refresh() {
        let position=0;
        for (const row of rows()) {
            const pinned=row.hasAttribute('data-pinned');
            row.querySelector('[data-position]').textContent=pinned || row.dataset.access ? ++position : '—';
            for(const b of row.querySelectorAll('[data-step]')) {
                const neighbor=b.dataset.step==='-1'?row.previousElementSibling:row.nextElementSibling;
                b.disabled=submitted || conflict || !movable(neighbor);
            }
            row.draggable=!!movable(row) && !submitted && !conflict;
            const star=row.querySelector('[data-star]');star.disabled=pinned || !row.dataset.market || submitted || conflict;
        }
        document.getElementById('save-priority').disabled=submitted || conflict || !rows().some(r=>r.dataset.access);
        document.getElementById('reload-priority').hidden=!dirty && !conflict;
    }
    function model(data) {
        const choices=data.choices || [],items=new Map();
        for(const m of data.markets || []) {
            const choice=choices.find(c=>c.market_id===m.market_id || c.exchange===m.exchange && c.symbol===m.symbol);
            items.set(m.exchange+'|'+m.symbol,{...m,access:m.id,market:(m.market_id || choice?.market_id)===data.fallback_market_id?data.fallback_market_id:(choice?.is_active?choice.market_id:null)});
        }
        for(const c of choices) if(c.is_active && c.market_id && !items.has(c.exchange+'|'+c.symbol))
            items.set(c.exchange+'|'+c.symbol,{...c,access:null,market:c.market_id});
        return [...items.values()].sort((a,b)=>{
            const pin=x=>!!x.market && x.market===data.fallback_market_id;
            return Number(pin(b))-Number(pin(a)) || Number(!!b.access)-Number(!!a.access) ||
                (a.priority??10001)-(b.priority??10001) || (a.exchange+' '+a.symbol).localeCompare(b.exchange+' '+b.symbol);
        });
    }
    function update(data,force=false) {
        latest=data;
        const items=model(data),next=JSON.stringify([data.fallback_market_id,items.map(x=>[x.access,x.market,x.priority])]);
        if(submitted && data.pending) return;
        if(submitted) {submitted=false;dirty=false;force=true;}
        if(!force && dirty && next!==signature) {
            conflict=true;status().textContent=tr('priority_conflict','Markets or priorities changed on the Server. Reload priorities before saving.');refresh();return;
        }
        if(!force && next===signature && list().childElementCount) {refresh();return;}
        signature=next;dirty=conflict=false;list().replaceChildren();
        for(const item of items) {
            const row=document.createElement('li');
            row.dataset.access=item.access || '';row.dataset.market=item.market || '';
            const pinned=item.market && item.market===data.fallback_market_id;if(pinned)row.dataset.pinned='';
            const position=document.createElement('span');position.dataset.position='';
            const label=ClientView.venue(item.exchange)+' · '+item.symbol;
            const title=document.createElement('strong');title.append(ClientView.account({exchange:item.exchange}),' · '+item.symbol);
            if(!item.access) {const hint=document.createElement('small');hint.textContent=tr('unclaimed','Not yet claimed by the Client');title.append(hint);}
            const star=button(pinned?'★':'☆',tr('fallback_for','Fallback market')+' · '+label,()=>commercialAction('fallback',{market:item.market}));
            star.dataset.star='';star.setAttribute('aria-pressed',String(!!pinned));
            const arrows=document.createElement('span');arrows.className='priority-arrows';
            if(item.access && !pinned) for(const step of [-1,1]) {
                const arrow=button(step<0?'↑':'↓',(step<0?tr('move_up','Move up'):tr('move_down','Move down'))+' · '+label,()=>{
                    const neighbor=step<0?row.previousElementSibling:row.nextElementSibling;
                    if(submitted || conflict || !movable(neighbor))return;
                    step<0?neighbor.before(row):neighbor.after(row);changed();
                    (arrow.disabled?row.querySelector('[data-step]:enabled'):arrow)?.focus();
                });arrow.dataset.step=String(step);arrows.append(arrow);
            }
            row.append(position,title,star,arrows);list().append(row);
        }
        status().textContent=items.length?tr('priority_saved','Showing the saved Server order.'):tr('priority_empty','Follow a ready market to choose a fallback.');
        refresh();
    }
    function init() {
        const root=list();
        root.addEventListener('dragstart',e=>{
            const row=e.target.closest('li');if(!movable(row)||submitted||conflict){e.preventDefault();return;}
            dragged=row;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',row.dataset.access);row.classList.add('moving');
        });
        root.addEventListener('dragover',e=>{if(dragged&&movable(e.target.closest('li')))e.preventDefault();});
        root.addEventListener('drop',e=>{
            const target=e.target.closest('li');if(!dragged||target===dragged||!movable(target)||submitted||conflict)return;
            e.preventDefault();rows().indexOf(dragged)<rows().indexOf(target)?target.after(dragged):target.before(dragged);changed();
        });
        root.addEventListener('dragend',()=>{dragged?.classList.remove('moving');dragged=null;});
        document.getElementById('reload-priority').onclick=()=>{if(latest)update(latest,true);};
    }
    function order() { return conflict || submitted ? null : rows().map(r=>r.dataset.access).filter(Boolean).join(','); }
    function queued(command) {
        if(!['priority','fallback'].includes(command))return;
        submitted=true;status().textContent=tr('priority_queued','Change queued. Waiting for the Server to confirm.');refresh();
    }
    function reset() {signature='';dirty=submitted=conflict=false;dragged=latest=null;list()?.replaceChildren();}
    return {init,update,order,queued,reset};
})();
