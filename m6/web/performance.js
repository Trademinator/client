'use strict';
window.PerformanceView=(()=>{
    const node=(tag,value='',css='')=>{
        const el=document.createElement(tag);
        el.className=css;
        el.textContent=value;
        return el;
    };
    const button=(name,fn)=>{
        const b=node('button',name,'btn btn-sm btn-outline-secondary');
        b.type='button';b.onclick=fn;
        return b;
    };
    const unique=values=>[...new Set(values.filter(Boolean))].sort();
    const options=(input,rows)=>{
        const current=input.value;
        input.replaceChildren(...rows.map(([k,v])=>new Option(v,k)));
        if(rows.some(([key])=>key===current)) input.value=current;
    };
    const fmt=ClientView.decimal;
    const percent=n=>ClientView.percent(n,3);
    const date=d=>[d.getUTCFullYear(),String(d.getUTCMonth()+1).padStart(2,'0'),String(d.getUTCDate()).padStart(2,'0')].join('-');
    const day=86400000;
    const utc=value=>new Date(value+'T00:00:00Z');
    let browserZone=Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    const localToday=zone=>{
        const parts=Object.fromEntries(new Intl.DateTimeFormat('en-US',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()).map(i=>[i.type,i.value]));
        return utc(parts.year+'-'+parts.month+'-'+parts.day);
    };
    function period(key,zone){
        const now=localToday(zone), y=now.getUTCFullYear(),m=now.getUTCMonth();
        const month=offset=>new Date(Date.UTC(y,offset,1));
        const previous=(first,next)=>[date(first),date(new Date(+next-day))];
        const since=first=>[date(first),date(now)];
        const monday=new Date(+now-((now.getUTCDay()+6)%7)*day);
        const quarter=m-m%3;
        switch(key){
            case 'today':return since(now);
            case 'yesterday':return previous(new Date(+now-day),now);
            case 'week':return since(monday);
            case 'prevweek':return previous(new Date(+monday-7*day),monday);
            case 'month':return since(month(m));
            case 'prevmonth':return previous(month(m-1),month(m));
            case 'quarter':return since(month(quarter));
            case 'prevquarter':return previous(month(quarter-3),month(quarter));
            case 'year':return since(month(0));
            case 'prevyear':return previous(month(-12),month(0));
            case 'all':return ['',date(now)];
            default:return since(new Date(+now-(Number(key)-1)*day));
        }
    }
    const ranges=[['today','Today'],['yesterday','Yesterday'],['week','Week to date'],['prevweek','Previous week'],
        ['month','Month to date'],['prevmonth','Previous month'],['quarter','Quarter to date'],['prevquarter','Previous quarter'],
        ['year','Year to date'],['prevyear','Previous year'],...['7','30','90','365'].map(v=>[v,'Last '+v+' days']),
        ['all','Since inception'],['custom','Custom dates']];
    const notes={
        unverified:'Sales without verified acquisition costs are excluded.',
        missing_fx:'Some historical conversion rates are unavailable. Converted totals exclude unpriced amounts.',
        historical_fx_estimate:'Some conversions use an estimated rate from the last completed exchange candle.',
        incomplete_valuation:'Portfolio history is incomplete. Missing or stale prices are excluded.',
        stale:'The latest valuation is stale.',
        flow_estimate:'Returns use the nearest recorded valuations around cash flows and are estimates.',
        scope:'Portfolio totals and cash-flow returns require whole accounts. Execution filters apply to trades only.',
        shortened:'The table or chart is shortened. Use a narrower date range or lower resolution.',
        unknown_source:'The funding origin of some deposits is unresolved.',
        estimate:'Returns cover the observed interval and may differ from intraday results.',
        incomplete_trading_costs:'Trading costs are unavailable because some fill history is incomplete.',
        incomplete_returns:'Cash-flow returns are unavailable because the valuation history is incomplete.'
    };
    const headings={
        profit:'Verified realized profit',cost:'Matched acquisition cost',weighted:'Weighted return',count:'Verified SELL fills',
        mean:'Mean return',median:'Median return',best:'Best return',worst:'Worst return',winRate:'Winning fills',
        wins:'Profitable fills',losses:'Losing fills',flat:'Break-even fills',averageGain:'Average gain',averageLoss:'Average loss',
        profitFactor:'Profit factor',orders:'Orders placed',filled:'Fulfilled orders',fillRate:'Fulfilment rate',
        partial:'Partial fills',cancelled:'Cancelled',expired:'Expired',rejected:'Rejected',holdDays:'Mean holding time · days',
        seconds:'Mean fulfilment time · s',etaError:'Mean absolute ETA error · s',fees:'Net trading fees',tradingFeeCharges:'Trading fee charges',tradingRebates:'Trading rebates',expenses:'Transfer fees',roundingExpenses:'Net rounding expenses',
        feeShare:'Net trading fees / traded notional',balance:'Last portfolio value',contributions:'Net external contributions',
        gain:'Net investment gain',free:'Available capital',reserved:'Reserved capital',traded:'Executed value',
        peak:'Period high',drawdown:'Max drawdown',twr:'Time-weighted return',xirr:'Annualized XIRR',
        excluded:'Unverified sales',incomplete:'Unconverted sales',fxEffect:'FX revaluation of realized profit',turnover:'Portfolio turnover'
    };
    const ratios=new Set('weighted mean median best worst winRate fillRate feeShare drawdown twr xirr turnover'.split(' '));
    const groups={
        Overview:'profit weighted balance fees gain twr xirr drawdown',
        Profit:'profit weighted cost count mean median worst best wins flat losses feeShare excluded incomplete fxEffect',
        Portfolio:'balance free reserved contributions gain twr xirr drawdown peak',
        Statistics:'winRate averageGain averageLoss profitFactor orders fillRate filled partial cancelled expired rejected holdDays fees tradingFeeCharges tradingRebates expenses roundingExpenses feeShare seconds etaError traded turnover'
    };
    const pages=['Overview','Profit','Portfolio','Markets','Allocation','Exchanges','Transactions','Statistics'];
    function table(title,labels,rows){
        const box=node('div','','panel op-table pf-list');
        box.append(node('h2',title));
        if(!rows.length) {
            box.append(node('p','No records for this selection.','op-empty'));
            return box;
        }
        const el=node('table'),head=el.createTHead().insertRow(),body=el.createTBody();
        for(const name of labels) head.append(node('th',name));
        for(const values of rows){
            const row=body.insertRow();
            values.forEach((value,index)=>{
                const td=row.insertCell();
                td.dataset.label=labels[index];
                if(value instanceof Node)td.append(value);else td.textContent=value??'—';
            });
        }
        box.append(el);
        return box;
    }
    function chart(view,title,points,key,type='line'){
        const valid=points.filter(p=>p[key]!=null && Number.isFinite(+p[key]));
        const api=window.LightweightCharts;
        if(!valid.length || !api) return;
        const panel=node('div','','panel pf-plot');
        const caption=node('small',valid.at(-1).date+' · '+fmt(valid.at(-1)[key]),'subtle');
        const top=node('div','','op-top');
        top.append(node('h2',title),caption);
        const host=node('div','','pf-series');
        panel.append(top,host);view.body.append(panel);
        const tag=time=>valid[Math.round((Number(time)-946684800)/86400)]?.date || '';
        const c=api.createChart(host,{height:208,autoSize:true,layout:{background:{color:'#111827'},textColor:'#a8bacf',fontSize:11},
            grid:{vertLines:{visible:false},horzLines:{color:'#243040'}},localization:{timeFormatter:tag,priceFormatter:fmt},
            timeScale:{tickMarkFormatter:tag,fixLeftEdge:true,fixRightEdge:true,timeVisible:true},
            handleScale:false,handleScroll:false});
        view.charts.push(c);
        const bars=type==='bar';
        const series=c.addSeries(bars?api.HistogramSeries:api.AreaSeries,{priceLineVisible:false,lastValueVisible:false,
            lineColor:'#74b8ff',lineWidth:2,pointMarkersVisible:valid.length<12,
            topColor:'rgba(76,151,233,.35)',bottomColor:'rgba(76,151,233,0)'});
        // Logical axis indexes represent the named report buckets, including ISO weeks.
        series.setData(valid.map((item,index)=>({time:946684800+index*86400,value:Number(item[key]),
            ...(bars?{color:key==='fees'?'#e6b268':Number(item[key])<0?'#eb858f':'#40c59c'}:{})})));
        if(key==='profit'&&valid.some(p=>p.fees!=null)) {
            const cost=c.addSeries(api.LineSeries,{color:'#e6b268',lineWidth:2,lastValueVisible:false,priceLineVisible:false});
            cost.setData(valid.flatMap((item,i)=>item.fees==null?[]:[{time:946684800+i*86400,value:Number(item.fees)}]));
            top.append(node('small','Gold line · Trading fees','subtle'));
        }
        c.timeScale().fitContent();
        c.subscribeCrosshairMove(event=>{
            const datum=event.seriesData.get(series);
            if(datum) caption.textContent=tag(event.time)+' · '+fmt(datum.value);
        });
    }
    function clearCharts(view){
        for(const c of view.charts) c.remove();
        view.charts=[];
    }
    function render(view){
        const {body,report,tab}=view;
        if(!report) return;
        const {period:p,comparison,currency}=report;
        clearCharts(view);
        body.replaceChildren();
        for(const child of view.tabs.children) child.setAttribute('aria-pressed',String(child.textContent===tab));
        if(tab==='Allocation'){
            CapitalAllocationView.render(body,report,view.allocationMarkets||[]);
            return;
        }
        const cards=node('div','','pf-cards');
        for(const key of groups[tab]?.split(' ')||[]){
            const current=p.summary[key],value=ratios.has(key)?percent:fmt;
            const item=node('div','','panel pf-card');
            item.append(node('small',headings[key]),node('strong',value(current)));
            if(comparison){
                const before=comparison[key];
                const change=current==null || before==null?'':ratios.has(key)?' · '+fmt(+current- +before)+' pp'
                    :+before!==0?' · '+percent((+current- +before)*100/Math.abs(+before)):'';
                item.append(node('small','Prior '+value(before)+change,'subtle'));
            }
            cards.append(item);
        }
        if(cards.childElementCount) body.append(cards);
        const rows=(title,kind,list)=>body.append(table(title,[kind,'SELL fills','Cost','Profit','Weighted return'],
            list.map(v=>[kind==='Exchange'?ClientView.account({exchange:v.key}):v.key,v.sales,fmt(v.cost),fmt(v.profit),+v.cost>0?percent(100*v.profit/v.cost):'—'])));
        if(tab==='Overview'||tab==='Profit'){
            chart(view,'Cumulative realized profit · '+currency,p.series,'cumulative');
            chart(view,'Realized profit by period',p.series,'profit','bar');
            if(tab==='Profit'){
                chart(view,'Trading fees by period',p.series,'fees','bar');
                chart(view,'Market profit distribution · '+currency,
                    p.markets.map(item=>({...item,date:item.key})),'profit','bar');
                rows('Original currencies','Currency',p.native);
                body.append(table('Profit history',['Period','Net profit','Trading fees','Cumulative'],
                    p.series.slice().reverse().map(x=>[x.date,fmt(x.profit),fmt(x.fees),fmt(x.cumulative)])));
            }
        }
        if(tab==='Overview'||tab==='Portfolio'){
            chart(view,'Portfolio value · '+currency,p.portfolio,'close');
            if(p.summary.firstSample!=null){
                const time=ms=>new Date(ms).toLocaleString(undefined,{timeZone:report.timezone});
                body.append(node('small','Observation window · '+time(p.summary.firstSample)+' – '+time(p.summary.lastSample),'subtle'));
            }
        }
        if(tab==='Portfolio'){
            body.append(table('Wallet composition',['Exchange','Asset','Quantity','Exchange rate','Value','Weight'],
                p.assets.map(a=>[ClientView.account({exchange:a.venue}),a.asset,fmt(a.units),fmt(a.rate),fmt(a.value),
                    +p.summary.balance>0&&a.value!=null?percent(100*a.value/p.summary.balance):'—'])));
            body.append(table('End-of-period values',['Period','Open','High','Low','Close'],
                p.portfolio.slice().reverse().map(x=>[x.date,fmt(x.open),fmt(x.high),fmt(x.low),fmt(x.close)])));
        }
        if(tab==='Portfolio'||tab==='Markets'){
            body.append(table('Current inventory · original quote currency',['Venue','Market','Units','Oldest lot','Cost','Market value','Unrealized','Net liquidation','Net unrealized','Break-even'],
                p.inventory.map(i=>[ClientView.account({exchange:i.venue}),i.symbol,fmt(i.quantity),i.oldest?new Date(i.oldest).toLocaleDateString(undefined,{timeZone:report.timezone}):'—',
                    ...['cost','mark','marketGain','liquidation','netGain','breakEven'].map(k=>fmt(i[k]))])));
            body.append(node('small','Current inventory is available for periods including today. Net liquidation requires fresh depth and fees. Live estimates use the higher applicable trading fee.','subtle'));
        }
        if(tab==='Markets'||tab==='Exchanges') {
            const market=tab==='Markets',groups=market?p.markets:p.exchanges;
            chart(view,(market?'Market':'Exchange')+' profit distribution · '+currency,
                groups.map(item=>({...item,date:item.key})),'profit','bar');
        }
        if(tab==='Markets'||tab==='Overview') rows('Realized profit by market','Market',p.markets);
        if(tab==='Exchanges') rows('Realized profit by exchange','Exchange',p.exchanges);
        if(tab==='Transactions'){
            body.append(table('Wallet movements',['Date','Venue','Type','Direction','Units','Asset',currency],
                p.transactions.map(t=>[new Date(t.at).toLocaleString(undefined,{timeZone:report.timezone}),ClientView.account({exchange:t.venue}),t.kind,t.direction,fmt(t.amount),t.asset,fmt(t.converted)])));
            body.append(node('small','Internal transfers are excluded from consolidated external contributions. Fees are recorded separately.','subtle'));
        }
        if(tab==='Statistics') body.append(node('small','Order outcomes apply to orders placed during this period. Profit metrics use confirmed sale fills executed in the selected period.','subtle'));
    }

    let main=null,detail=null;
    function destroy(view){
        if(!view) return;
        view.closed=true;
        clearCharts(view);
        view.panel.remove();
    }
    function mount(container,accounts,owner=false,market=null){
        const key=JSON.stringify([owner,market?.symbol,accounts.map(a=>[a.mode,a.exchange,a.id,a.simulation])]);
        const prior=market?detail:main;
        if(prior?.key===key){
            if(!container.contains(prior.panel)) container.append(prior.panel);
            return;
        }
        destroy(prior);
        const panel=node('section','','pf-view'),form=node('form','','panel pf-filter');
        const fields=node('div','','pf-fields'),extra=node('details','','pf-extra'),filters=node('div','','pf-fields');
        extra.append(node('summary','More filters'),filters);
        const tabs=node('div','','pf-tabs'),status=node('div','','subtle'),body=node('div','','pf-body');
        status.setAttribute('role','status');
        form.append(fields,extra);
        panel.append(form,node('p',ClientView.tr('performance_help','Realized profit covers verified matched sales. Portfolio returns also reflect wallet value and external contributions. Missing prices or costs are excluded and reported below.'),'subtle'),status,tabs,body);
        container.append(panel);
        const view={panel,tabs,body,key,tab:'Overview',charts:[],run:0};
        if(market) detail=view;else main=view;
        const inputs={};
        function field(group,k,name,choices,def=''){
            const el=node(Array.isArray(choices)?'select':'input','','form-'+(Array.isArray(choices)?'select':'control'));
            if(Array.isArray(choices)) options(el,choices);
            else {el.type=choices;el.maxLength=96;}
            if(def) el.value=def;
            const label=node('label',name);
            label.append(el);group.append(label);
            el.name=k;inputs[k]=el;
            return el;
        }
        const mode=field(fields,'mode','Mode',[['paper','Paper'],['live','Exchange']],accounts.some(a=>a.mode==='paper')?'paper':'live');
        const account=field(fields,'account','Account',[]);
        const periodPicker=field(fields,'period','Reporting period',ranges,'prevmonth');
        const currency=field(fields,'currency','Report currency','text','USD');
        const compare=field(fields,'comparison','Compare with',[['','Off'],['previous','Preceding period'],['year','Previous year'],['custom','Custom dates']]);
        const dates=node('div','','pf-fields');
        fields.after(dates);
        const from=field(dates,'from','From','date'),to=field(dates,'to','Through','date');
        const cf=field(dates,'compareFrom','Comparison from','date'),ct=field(dates,'compareTo','Comparison through','date');
        const updateDates=()=>{
            if(periodPicker.value!=='custom') [from.value,to.value]=period(periodPicker.value,browserZone);
            for(const n of [from,to]) n.parentNode.hidden=periodPicker.value!=='custom';
            for(const n of [cf,ct]) n.parentNode.hidden=compare.value!=='custom';
            dates.hidden=[...dates.children].every(n=>n.hidden);
            if(periodPicker.value==='custom'&&!from.value) from.value=to.value;
            if(compare.value==='custom'&&!cf.value){cf.value=from.value;ct.value=to.value;}
        };
        updateDates();periodPicker.onchange=compare.onchange=updateDates;
        const filtersFor=(list,field)=>[['','All'],...unique(list.map(field)).map(s=>[s,s])];
        const exchange=field(filters,'exchange','Exchange',filtersFor(accounts,a=>a.exchange).map(([id,title])=>[id,id?ClientView.venue(id):title]));
        const symbol=field(filters,'symbol','Market',filtersFor(accounts.flatMap(a=>a.markets||[]),m=>m.symbol),market?.symbol);
        for(const [k,name] of [['asset','Asset'],['base','Base currency'],['quote','Quote currency']]) field(filters,k,name,'text');
        field(filters,'role','Order role',[['','All'],['main','Main'],['backup','Backup']]);
        if(owner) field(filters,'model','Algorithm ID','text');
        field(filters,'resolution','Group by',[['day','Day'],['week','Week'],['month','Month'],['year','Year']]);
        const refreshAccounts=()=>{
            const pool=accounts.filter(a=>a.mode===mode.value&&(!exchange.value || exchange.value===a.exchange));
            options(account,[...(mode.value==='live'&&!market?[['','All accounts']]:[]),...pool.map(a=>[a.id,
                ClientView.historyName(a)])]);
            account.disabled=!pool.length;
            ClientView.accountSelect(account,()=>pool.find(a=>a.id===account.value));
        };
        ClientView.accountSelect(exchange,()=>({exchange:exchange.value}));
        mode.onchange=exchange.onchange=refreshAccounts;
        refreshAccounts();
        if(market) for(const n of [mode,exchange,account,symbol]) n.closest('label').hidden=true;
        const submit=node('button','Update report','btn btn-primary');submit.type='submit';fields.append(submit);
        for(const tab of pages) tabs.append(button(tab,()=>{view.tab=tab;render(view);}));
        async function run(){
            const seq=++view.run;
            clearCharts(view);body.replaceChildren();view.report=null;tabs.hidden=true;
            if(!account.options.length || account.disabled){status.textContent='No accounts in this mode.';return;}
            const a=Object.fromEntries(Object.entries(inputs).map(([k,n])=>[k,n.value.trim()]));
            for(const k of ['currency','asset','base','quote']) a[k]=a[k].toUpperCase();
            if(!a.currency) a.currency='USD';
            a.timezone=browserZone;
            if(a.mode==='paper'){
                const selected=accounts.find(x=>x.id===a.account&&x.mode==='paper');
                if(!selected){status.textContent='Choose a paper simulation.';return;}
                a.simulation=selected.simulation||'';
            }
            if(a.comparison==='previous'&&a.from){
                const span=+utc(a.to)-utc(a.from)+day;
                a.compareFrom=date(new Date(+utc(a.from)-span));
                a.compareTo=date(new Date(+utc(a.from)-day));
            } else if(a.comparison==='year'&&a.from){
                const yearAgo=value=>{
                    const dt=utc(value),month=dt.getUTCMonth();
                    dt.setUTCFullYear(dt.getUTCFullYear()-1);
                    if(dt.getUTCMonth()!==month)dt.setUTCDate(0);
                    return date(dt);
                };
                a.compareFrom=yearAgo(a.from);a.compareTo=yearAgo(a.to);
            } else if(a.comparison!=='custom'){a.compareFrom=a.compareTo='';}
            delete a.comparison;delete a.period;
            if(!a.to || a.from>a.to || (a.compareTo && (!a.compareFrom || a.compareFrom>a.compareTo))){
                status.textContent='Choose a valid date range.';return;
            }
            status.textContent='Preparing report…';
            try {
                let result;
                for(let retry=0;retry<100;retry++){
                    if(seq!==view.run||view.closed||!panel.isConnected) return;
                    result=await rpc('performance.read',a,()=>seq===view.run&&!view.closed&&panel.isConnected);
                    if(!result.pending_read) break;
                    await new Promise(resolve=>setTimeout(resolve,600));
                }
                if(seq!==view.run||view.closed||!panel.isConnected)return;
                if(result.pending_read) throw new Error('visual_busy');
                view.report=result;
                view.allocationMarkets=accounts.filter(item=>item.mode===a.mode && item.exchange===a.exchange)
                    .flatMap(item=>(item.markets||[]).map(m=>m.symbol));
                const title=[a.mode==='paper'?'Paper simulation':'Exchange wallets',a.from||'Inception','→',a.to,
                    ...(a.to>=date(localToday(browserZone))?['(in progress)']:[]),a.currency,browserZone];
                if(a.compareTo) title.push('vs',a.compareFrom,'→',a.compareTo);
                status.replaceChildren(node('span',title.join(' · ')));
                for(const code of result.warnings) if(notes[code]) status.append(node('div',notes[code],'op-amber'));
                tabs.hidden=false;render(view);
            } catch(error){
                if(seq===view.run&&!view.closed) status.textContent='Report unavailable. Check the selection and retry.';
            }
        }
        form.onsubmit=event=>{event.preventDefault();run();};
        form.onchange=()=>{
            ++view.run;view.report=null;clearCharts(view);body.replaceChildren();tabs.hidden=true;
            status.textContent='Select Update report to apply the new filters.';
        };
        run();
    }
    return {timezone(zone){if(zone)browserZone=zone;},mount,market:(container,a,m,owner)=>mount(container,[a],owner,m),
        reset(){destroy(main);destroy(detail);main=detail=null;}};
})();
