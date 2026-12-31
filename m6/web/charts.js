'use strict';

// All calculations in this view are descriptive only. No trading commands are issued here.
window.Charts = (() => {
    const instances = new Map();
    const colours = ['#ffc569','#7faeff','#df95ff','#5fd0fc','#d5df95','#ffa47b'];
    const buy='#32cca0', sell='#f47985';
    const fields = {
        volume:'Volume', main:'Main orders', backup:'Backup orders', fills:'Executions',
        closed:'Cancelled and expired', profit:'Profit estimate', log:'Log scale',
        news:'News check markers', projection:'Captured projections'
    };
    const defaults = {
        volume:true,main:true,backup:true,fills:true,closed:false,profit:false,log:false,
        news:true,projection:false,bars:90,ema:20,slow:50,rsi:14,sma:0,bands:0,atr:0,macd:false,hidden:[]
    };
    const fmt = ClientView.decimal;
    const keyFor=(a,m)=>JSON.stringify([a.mode,a.exchange,a.id,a.simulation,m.symbol]);
    // The key indexes visual preferences only. Authorization is enforced by the daemon.
    function prefKey(a,m,owner) {
        let s=JSON.stringify([a.exchange,m.symbol,owner]), x=7,y=31;
        for(const ch of s) { x=Math.imul(31,x)^ch.charCodeAt(0); y=Math.imul(16777619,y)^ch.charCodeAt(0); }
        return 'm.'+(x>>>0).toString(16).padStart(8,'0')+(y>>>0).toString(16).padStart(8,'0');
    }
    function prefs(data) {
        const p={...defaults};
        for(const k of Object.keys(p)) {
            const v=data?.[k];
            if(typeof p[k]==='boolean' && typeof v==='boolean') p[k]=v;
            if(typeof p[k]==='number' && Number.isInteger(v) && v>=0 && v<=200) p[k]=v;
        }
        p.bars=Math.max(10,p.bars);
        p.hidden=Array.isArray(data?.hidden)?data.hidden.filter(Number.isInteger).slice(0,40):[];
        return p;
    }
    function node(tag,cls='',label='') {
        const n=document.createElement(tag);
        n.className=cls;
        n.textContent=label;
        return n;
    }
    function button(label,fn,cls='') {
        const b=node('button',cls,label);
        b.type='button'; b.onclick=fn;
        return b;
    }
    function control(parent,type,label,value,oninput,min=0,max=200) {
        const l=node('label'), input=node('input');
        input.type=type;
        if(type==='checkbox') { input.checked=value; l.append(input,label); }
        else {
            input.min=min; input.max=max; input.step=type==='number'?'any':1;
            input.value=value; l.append(label,input);
        }
        input.onchange=()=>{
            if(input.reportValidity()) oninput(type==='checkbox'?input.checked:type==='number'?input.value:Number(input.value));
        };
        parent.append(l);
        return input;
    }

    function mean(xs,n) {
        let sum=0;
        return xs.map((x,i)=>{ sum+=x-(i>=n?xs[i-n]:0);return i>=n-1?sum/n:null; });
    }
    function smooth(xs,n,alpha=2/(n+1)) {
        let v=0, count=0;
        return xs.map(x=>{
            if(x==null) return null;
            v=count<n?v+x:v+alpha*(x-v);
            if(++count===n)v/=n;
            return count<n?null:v;
        });
    }
    function indicators(data,p) {
        const result=[], c=data.map(b=>b.close);
        const add=(name,values,pane=0)=>result.push({name,pane,values});
        for(const n of new Set([p.ema,p.slow])) if(n) add('EMA '+n,smooth(c,n));
        if(p.sma) add('SMA '+p.sma,mean(c,p.sma));
        if(p.bands) {
            const n=p.bands,avg=mean(c,n),squares=mean(c.map(v=>v*v),n);
            for(const side of [-1,1]) add('BB '+(side===1?'upper':'lower'),avg.map((a,i)=>
                a==null?null:a+side*2*Math.sqrt(Math.max(0,squares[i]-a*a))));
        }
        if(p.rsi) {
            const n=p.rsi;
            const delta=c.map((v,i)=>i?v-c[i-1]:null);
            const gains=smooth(delta.map(v=>v==null?null:Math.max(v,0)),n,1/n);
            const losses=smooth(delta.map(v=>v==null?null:Math.max(-v,0)),n,1/n);
            add('RSI '+n,gains.map((g,i)=>g==null?null:g+losses[i]===0?50:100*g/(g+losses[i])),1);
        }
        if(p.atr) add('ATR '+p.atr,smooth(data.map(({high,low},i)=>
            Math.max(high,c[i-1]??high)-Math.min(low,c[i-1]??low)),p.atr,1/p.atr),2);
        if(p.macd) {
            const fast=smooth(c,12),slow=smooth(c,26);
            const dif=slow.map((x,i)=>x==null?null:fast[i]-x);
            add('MACD',dif,3); add('Signal',smooth(dif,9),3);
        }
        return result;
    }

    class View {
        constructor(a,m,owner,inline) {
            this.a=a;this.m=m;this.owner=owner===true;
            this.key=keyFor(a,m);
            this.pref=prefKey(a,m,this.owner);
            this.p={...defaults}; this.history=[];this.rows=[];this.last=0;
            this.root=node('section','panel tm-chart'+(inline?' tm-inline':''));
            this.head=node('div','tm-tools');
            this.caption=node('strong','',m.symbol);
            this.status=node('small','','Loading candles…');
            this.status.setAttribute('role','status');
            this.options=node('div','tm-options');
            this.options.hidden=true;
            this.legend=node('div','tm-legend');
            this.stage=node('div','tm-stage');
            this.host=node('div','tm-host');
            this.overlay=node('div','tm-layers');
            this.stage.append(this.host,this.overlay);
            this.note=node('small','tm-note');
            this.note.setAttribute('role','status');
            this.floating=node('div','tm-tray');
            this.floating.hidden=true;
            this.progress=node('small','');
            this.progress.setAttribute('role','status');
            this.head.append(this.caption,this.status,this.progress,
                button('Settings',()=>{this.options.hidden=!this.options.hidden;}),
                button('Latest',()=>this.resume()),
                button('Load older',()=>{if(this.first&&!this.boundary)this.fetch(this.first*1000);}),
                button('All executions',()=>this.readHistory(true)),
                button('Fit active orders',()=>this.scale(true)),
                button('Reset scale',()=>this.scale(false)),
                button('Expand',e=>{
                    e.currentTarget.textContent=this.root.classList.toggle('tm-large')?'Normal':'Expand';
                }),
                button('Fullscreen',()=>this.full(!this.root.classList.contains('tm-full'))));
            this.grip=node('div','tm-grip');
            this.grip.title='Drag to resize · Double-click to reset';
            this.grip.onpointerdown=e=>{ this.grip.setPointerCapture(e.pointerId); };
            this.grip.onpointermove=e=>{
                if(!this.grip.hasPointerCapture(e.pointerId)) return;
                this.height(Math.round(e.clientY-this.stage.getBoundingClientRect().top));
            };
            this.grip.onpointerup=()=>storage('localStorage','tm.chart.height',String(this.stage.clientHeight));
            this.grip.ondblclick=()=>{ storage('localStorage','tm.chart.height',null);this.stage.style.removeProperty('height'); };
            const height=Number(storage('localStorage','tm.chart.height'));
            if(height>0) this.height(height);
            this.orders=button('Orders',()=>{this.floating.hidden=!this.floating.hidden;});
            this.orders.hidden=true;
            this.head.append(this.orders);
            this.fullButton=this.orders.previousElementSibling;
            const footer=node('div','tm-credits');
            const attribution=node('a','','TradingView Lightweight Charts™ · © TradingView, Inc.');
            attribution.href='https://www.tradingview.com/';attribution.target='_blank';attribution.rel='noopener noreferrer';
            footer.append(attribution);
            this.root.append(this.head,this.options,this.legend,this.stage,this.floating,this.grip,this.note,footer);
            this.observer=new IntersectionObserver(entries=>{
                this.visible=entries.at(-1).isIntersecting;
                this.schedule();
            });
            this.observer.observe(this.root);
            this.resize=new ResizeObserver(()=>this.paintSoon());
            this.resize.observe(this.host);
            this.stage.addEventListener('wheel',()=>this.paintSoon(),{passive:true});
            this.stage.addEventListener('pointermove',e=>{if(e.buttons)this.paintSoon();});
            this.stage.addEventListener('pointerup',()=>this.paintSoon());
            this.stage.addEventListener('touchmove',()=>this.paintSoon(),{passive:true});
            this.load();
        }
        height(n) { this.stage.style.height=Math.min(innerHeight*.9,Math.max(300,n))+'px'; }
        full(on) {
            this.root.classList.toggle('tm-full',on);
            this.fullButton.textContent=on?'Exit fullscreen':'Fullscreen';
            this.orders.hidden=!on;
            if(!on)this.floating.hidden=true;
        }
        dispose() {
            this.disposed=true;
            clearTimeout(this.timer);cancelAnimationFrame(this.frame);
            this.observer.disconnect(); this.resize.disconnect();
            this.chart?.remove();this.root.remove();
        }
        async load() {
            try {
                const read=async key=>JSON.parse((await rpc('chart.preferences',{key})).value||'null');
                const personal=await read(this.pref);
                if(this.disposed)return;
                this.p=prefs(personal);
            } catch { this.note.textContent='Chart preferences unavailable'; }
            if(this.disposed)return;
            this.settings();
            this.ready=true;
            this.schedule();
        }
        async save(global=false) {
            try {
                const value=JSON.stringify(global?{...this.p,projection:false,hidden:[]}:this.p);
                await rpc('chart.preferences',{key:global?'default':this.pref,value});
                if(global) for(const v of instances.values()) if(v!==this) {
                    v.p=prefs(JSON.parse(value));v.settings();v.plot(true);
                }
                this.note.textContent=global?'Applied to all markets':'Saved for this market';
            } catch { this.note.textContent='Unable to save preferences'; }
        }
        settings() {
            const box=this.options;
            box.replaceChildren();
            const change=(key,value)=>{
                this.p[key]=value;
                this.plot(true);this.save();
            };
            for(const [key,label] of Object.entries(fields)) {
                if(key==='projection'&&!this.owner)continue;
                control(box,'checkbox',label,this.p[key],v=>{
                    change(key,v);
                    if(key==='profit') {this.settings();if(v)this.readHistory();}
                });
            }
            const numbers={bars:'Visible candles',ema:'EMA',slow:'Slow EMA',rsi:'RSI',sma:'SMA',bands:'Bollinger',atr:'ATR'};
            for(const [key,label] of Object.entries(numbers)) {
                control(box,'number',label,this.p[key],v=>{ change(key,Math.round(v));if(key==='bars')this.latest(); },key==='bars'?10:0);
            }
            control(box,'checkbox','MACD',this.p.macd,v=>change('macd',v));
            if(this.owner) (this.ownerSeries||[]).forEach((item,i)=>{
                control(box,'checkbox',item.name,!this.p.hidden.includes(i),v=>
                    change('hidden',v?this.p.hidden.filter(x=>x!==i):[...this.p.hidden,i]));
            });
            if(this.p.profit) control(box,'number','SELL quantity',this.qty||'',v=>{
                this.qty=v;this.specific=null;this.paintSoon();
            },0,Number.MAX_SAFE_INTEGER);
            box.append(node('small','','Set indicator length to 0 to hide it.'),
                button('Reset to defaults',()=>{this.p=prefs();this.settings();this.plot(true);this.latest();this.save();}),
                button('Apply to all markets',()=>this.save(true)));
        }
        async readHistory(all=false) {
            if(!window.Inspector || this.getting || !this.visible || document.hidden)return;
            this.getting=true;
            try {
                const history=await Inspector.history(this.a,this.m,all,()=>!this.disposed&&this.visible&&!document.hidden);
                if(this.disposed)return;
                if(Array.isArray(history)) {
                    this.history=all?history:[...history,...this.history.filter(o=>!history.some(h=>h.id===o.id))];
                    this.paintSoon();
                }
            } catch { this.note.textContent='Order history unavailable'; }
            finally {this.getting=false;}
        }
        updateStatus() {
            if(this.drawError) {this.status.textContent=this.drawError;return;}
            if(!this.freshness||!this.rows.length)return;
            const {bad,latest,previous,src}=this.freshness;
            const age=(Date.now()-latest)/Math.max(1000,this.period/120);
            const stale=bad||age>5;
            this.status.classList.toggle('op-amber',!!previous||(!stale&&age>2));
            this.status.classList.toggle('tm-stale',!!stale);
            this.status.textContent=[previous?'Last winning period':'',stale?'Stale':age>2?'Delayed':'',src,
                new Date(latest).toLocaleTimeString()].filter(Boolean).join(' · ');
        }
        emptyPage(reason) {
            this.emptyAttempts=(this.emptyAttempts||0)+1;
            const restricted=['HTTP 401','HTTP 403','HTTP 429'].includes(reason?.server);
            this.retryMs=restricted?0:Math.min(120000,15000*2**Math.min(3,this.emptyAttempts-1));
            const details=reason?['Exchange '+reason.exchange,'Server '+reason.server]:[];
            this.last=Date.now();
            this.status.textContent=['Candles unavailable',...details,
                this.retryMs?'Retry in '+this.retryMs/1000+'s':'Use Latest to retry'].join(' · ');
        }
        schedule() {
            clearTimeout(this.timer);
            if(this.disposed||!this.ready||document.hidden||!this.visible||this.loading||this.replay)return;
            const delay=this.retryMs||Math.max(1000,(this.period||this.m.period_ms||600000)/120);
            this.timer=setTimeout(()=>this.fetch(),Math.max(0,this.last+delay-Date.now()));
        }
        async fetch(before=0) {
            if(this.disposed||this.loading||document.hidden||!this.visible||this.replay)return;
            this.loading=true;
            const args={account:this.a.id,mode:this.a.mode,symbol:this.m.symbol,before};
            if(!before) {
                this.last=Date.now();
                // A smaller first recovery page also accommodates exchange history limits.
                if(this.emptyAttempts===1 && this.retryMs)args.count=60;
            }
            try {
                const current=()=>!this.disposed&&!document.hidden&&!this.replay&&this.visible;
                let settled=false;
                this.progress.textContent=before?'Loading older candles…':'Refreshing candles…';
                if(!before&&!this.rows.length) {
                    // Start both jobs immediately. A late preview must never replace a refresh.
                    rpc('chart.read',{...args,part:'preview'},()=>!settled&&current()).then(data=>{
                        if(!settled&&current()&&data.preview&&data.candles?.length) {
                            this.applyPage(data,args,before);
                        }
                    }).catch(()=>{ /* Optional cache miss. The authoritative read continues. */ });
                }
                let result;
                try { result=await rpc('chart.read',{...args,part:'candles'},current); }
                finally { settled=true;this.progress.textContent=''; }
                if(!current()) {this.last=0;return;}
                this.applyPage(result,args,before);
            } catch (error) {
                if(this.disposed||document.hidden||this.replay||!this.visible) {
                    this.last=0;
                    return;
                }
                if(this.freshness)this.freshness.bad=true;
                this.status.textContent=this.rows.length?'Stale · refresh unavailable':'Chart unavailable';
                this.status.classList.add('op-amber');
            } finally {
                this.loading=false;
                this.schedule();
            }
        }
        applyPage(result,args,before) {
            if(!result.period_ms || result.waiting) {
                this.emptyAttempts=this.retryMs=0;this.drawError=null;
                this.indicatorJob=null;this.algorithm=null;this.freshness=null;
                this.caption.textContent=this.m.symbol;
                this.ownerSeries=[];this.settings();
                if(this.chart) {
                    this.chart.remove(); this.chart=null;this.rows=[];this.period=null;
                    this.overlay.replaceChildren();this.legend.replaceChildren();
                }
                this.status.textContent='Waiting for a winning period';
                return;
            }
            if(!before && this.result?.historical_only && this.result.period===result.period && !result.candles?.length && this.rows.length) {
                this.status.textContent='Stale · historical candles only';
                return;
            }
            // Keep native historical timestamps separate from aligned price data.
            if(before && this.result && !!result.historical_only!==!!this.result.historical_only) {
                this.boundary=true;this.note.textContent='Older candles have a different time alignment';return;
            }
            if(this.period!==result.period_ms || this.result?.period!==result.period ||
                (!before && !!this.result?.historical_only!==!!result.historical_only && result.candles?.length)) {
                this.algorithm=null;this.indicatorJob=null;this.period=result.period_ms;this.rows=[];this.ownerSeries=[];this.boundary=false;
                this.settings();
                this.chart?.remove();this.chart=null;this.overlay.replaceChildren();this.legend.replaceChildren();
            }
            this.caption.textContent=[this.m.symbol,result.period||this.period/60000+'m',this.owner?(result.algorithm||this.algorithm):null].filter(Boolean).join(' · ');
            if(!before) {
                this.estimateKey=null;
                this.result=result;
                const latest=result.observed_at_ms || Date.now();
                this.freshness={bad:result.stale,latest,previous:result.previous||result.last_winner,src:result.source};
                this.updateStatus();
            }
            const map=new Map(this.rows.map(b=>[b.time,b]));
            const old=map.size;
            for(const row of result.candles||[]) {
                const [ms,open,high,low,close,volume]=row.map(Number);
                if([ms,open,high,low,close,volume].every(Number.isFinite) && ms>0 && low>0 && high>=low)
                    map.set(Math.floor(ms/1000),{time:Math.floor(ms/1000),open,high,low,close,volume});
            }
            if(before&&map.size===old&&!result.pending) {
                this.boundary=true; this.note.textContent='Start of available candle history';
            }
            this.rows=[...map.values()].sort((a,b)=>a.time-b.time);
            if(!this.rows.length) {
                if(result.pending)this.status.textContent='Loading candles…';
                else this.emptyPage(result.empty_reason);
                return;
            }
            if(!before && !result.preview)this.emptyAttempts=this.retryMs=0;
            this.plot();this.updateStatus();
            if(this.drawError)return;
            if(result.preview)this.status.textContent='Cached candles · stale';
            else if(this.owner)this.loadIndicators(args,result,before);
            if(!result.preview&&!before&&!this.history.length&&!this.attempted) {
                this.attempted=true;this.readHistory();
            }
        }
        async loadIndicators(args,page,before) {
            if(!this.owner||this.disposed)return;
            if(this.indicatorJob?.before===before) {this.progress.textContent='Loading indicators…';return;}
            const job=this.indicatorJob={before};
            const current=()=>this.indicatorJob===job&&!this.disposed&&!this.replay&&this.visible&&!document.hidden;
            this.progress.textContent='Loading indicators…';
            try {
                const result=await rpc('chart.read',{...args,part:'indicators'},current);
                if(!current()||!result.owner||result.period!==page.period)return;
                if(this.note.textContent==='Owner indicators unavailable')this.note.textContent='';
                this.algorithm=result.algorithm||null;
                this.caption.textContent=[this.m.symbol,page.period,this.algorithm].filter(Boolean).join(' · ');
                const next=this.owner&&result.owner&&Array.isArray(result.indicators)?result.indicators:[];
                const prior=this.ownerSeries||[];
                if(this.owner) {
                    if(!before&&JSON.stringify(next.map(x=>x.name))!==JSON.stringify(prior.map(x=>x.name))) {
                        this.ownerSeries=next;
                        this.settings();
                    } else this.ownerSeries=prior.map(item=>{
                        const more=next.find(d=>d.name===item.name);
                        return more?{...item,values:[...new Map([...item.values,...more.values]).entries()]}:item;
                    });
                }
                this.plot();
            } catch {
                if(current()) {
                    this.note.textContent='Owner indicators unavailable';
                    this.algorithm=null;this.ownerSeries=[];
                    this.caption.textContent=[this.m.symbol,page.period].join(' · ');
                    this.settings();this.plot();
                }
            } finally {
                if(this.indicatorJob===job) {
                    this.indicatorJob=null;
                    if(!this.loading)this.progress.textContent='';
                }
            }
        }
        estimate(quantity,id) {
            if(!quantity || !this.visible || this.disposed) return null;
            const args={mode:this.a.mode,account:this.a.id,symbol:this.m.symbol,quantity:String(quantity)};
            if(this.a.simulation)args.simulation=this.a.simulation;
            if(id!=null)args.order=String(id);
            const key=JSON.stringify(args);
            if(this.estimateKey===key)return this.estimateResult;
            this.estimateKey=key;this.estimateResult=null;this.estimating=true;
            rpc('orders.estimate',args,()=>this.estimateKey===key&&!this.disposed&&this.visible)
                .then(r=>{
                    if(this.estimateKey===key && r.basis>0 && r.even>0 && r.minimum>0)this.estimateResult=r;
                }).catch(()=>{}).finally(()=>{
                    if(this.disposed||this.estimateKey!==key)return;
                    this.estimating=false;this.paintSoon();
                });
            return null;
        }
        scale(fit) {
            this.fit=fit;
            if(!this.price || !this.chart)return;
            this.chart.priceScale('right').applyOptions({autoScale:true,mode:this.p.log?1:0});
            this.paintSoon();
        }
        latest() {
            if(!this.chart)return;
            this.chart.timeScale().setVisibleLogicalRange({from:this.rows.length-this.p.bars,to:this.rows.length});
            this.paintSoon();
        }
        plot(rebuild=false) {
            const recovering=this.drawError;
            this.drawError=null;
            try {
                this.drawChart(rebuild);
                if(recovering&&!this.drawError)this.updateStatus();
            }
            catch {
                this.drawError='Chart rendering failed · use Latest to retry';
                this.status.textContent=this.drawError;
                try { this.chart?.remove(); } catch {}
                this.chart=null;
                this.host.replaceChildren();
            }
        }
        drawChart(rebuild=false) {
            if(this.disposed || !this.rows.length)return;
            const L=window.LightweightCharts;
            if(!L) {this.drawError=this.status.textContent='Missing chart library';return;}
            const chart=this.chart, data=this.rows, start=data[0].time, end=data.at(-1).time;
            const oldRange=chart?.timeScale().getVisibleLogicalRange();
            const offset=this.first?Math.max(0,data.findIndex(row=>row.time===this.first)):0;
            const atEnd=!oldRange||oldRange.to>=this.size-1;
            const shift=atEnd?data.length-this.size:offset;
            const precision=Math.max(2,...data.slice(-90).map(b=>(String(b.close).split('.')[1]||'').length));
            const priceFormat={type:'price',precision:Math.min(12,precision),minMove:10**-Math.min(12,precision)};
            const lines=indicators(data,this.p);
            if(this.owner&&!this.replay) (this.ownerSeries||[]).forEach((series,i)=>{
                if(this.p.hidden.includes(i)||!Array.isArray(series.values))return;
                const points=new Map(series.values.map(([ms,v])=>[ms/1000,v]));
                lines.push({name:series.name,pane:series.pane?String(series.name).split('(')[0]:0,values:data.map(b=>points.get(b.time))});
            });
            const sig=JSON.stringify([this.p.volume,this.p.log,priceFormat,lines.map(x=>[x.name,x.pane])]);
            const fresh=!chart||rebuild||this.sig!==sig;
            this.sig=sig;this.first=start;this.size=data.length;
            if(fresh) {
                chart?.remove();
                this.chart=L.createChart(this.host,{
                    autoSize:true,layout:{background:{type:L.ColorType.Solid,color:'#141c29'},textColor:'#a6b4c8',
                        attributionLogo:false,panes:{enableResize:true,separatorColor:'#344051'}},
                    grid:{vertLines:{color:'#232e3e'},horzLines:{color:'#273141'}},
                    rightPriceScale:{borderVisible:false,mode:this.p.log?1:0},
                    timeScale:{borderVisible:false,timeVisible:this.period<86400000,secondsVisible:false,minBarSpacing:0.3},
                    localization:{priceFormatter:fmt,percentageFormatter:ClientView.percent},
                    crosshair:{mode:L.CrosshairMode.Normal}
                });
                this.price=this.chart.addSeries(L.CandlestickSeries,{
                    upColor:'#159b83',downColor:'#d64a5e',wickUpColor:'#159b83',wickDownColor:'#d64a5e',borderVisible:false,priceFormat,
                    autoscaleInfoProvider:base=>{
                        const scale=base();
                        if(this.fit&&scale?.priceRange) {
                            const r=scale.priceRange;
                            for(const o of this.m.orders||[]) if(+o.price>0) {
                                r.minValue=Math.min(r.minValue,+o.price);
                                r.maxValue=Math.max(r.maxValue,+o.price);
                            }
                        }
                        return scale;
                    }
                });
                const panes=new Map([[0,0]]),lineOptions={lastValueVisible:false,priceLineVisible:false};
                const pane=k=>{if(!panes.has(k))panes.set(k,panes.size);return panes.get(k);};
                this.volume=null;
                if(this.p.volume) {
                    this.volume=this.chart.addSeries(L.HistogramSeries,{...lineOptions,priceFormat:{type:'volume'}},pane('volume'));
                    this.average=this.chart.addSeries(L.LineSeries,{...lineOptions,lineWidth:1,color:'#d9afe8',priceFormat:{type:'volume'}},pane('volume'));
                }
                this.plots=lines.map(({pane:k},i)=>this.chart.addSeries(L.LineSeries,{
                    ...lineOptions,lineWidth:1,color:colours[i%colours.length],priceFormat:k?{type:'price',precision:3,minMove:.001}:priceFormat
                },pane(k)));
                this.chart.panes().forEach((p,i)=>p.setStretchFactor?.(i?1:4));
                this.chart.timeScale().subscribeVisibleLogicalRangeChange(range=>{
                    this.paintSoon();
                    if(range && range.from<6 && !this.loading && !this.boundary && !this.replay
                        && this.rows.length && range.from!==this.lastLoad) {
                        this.lastLoad=range.from;
                        this.fetch(this.first*1000);
                    }
                });
                this.chart.subscribeCrosshairMove(e=>{
                    if(this.rows.length)this.legendFor(e.time??this.rows.at(-1).time);
                });
            }
            const incomplete=end*1000+this.period>Date.now();
            this.price.setData(data.map(({time,open,high,low,close})=>({time,open,high,low,close,
                ...(time===end&&incomplete?{color:'#ebb95c',wickColor:'#ebb95c'}:{})})));
            const points=values=>data.flatMap(({time},i)=>values[i]!=null&&Number.isFinite(+values[i])?
                [{time,value:+values[i]}]:[]);
            this.avg=mean(data.map(x=>x.volume),20);
            if(this.volume) {
                this.volume.setData(data.map(({time,volume:value,open,close})=>({
                    time,value,color:time===end&&incomplete?'#ebb95c99':(close>=open?buy:sell)+'aa'
                })));
                this.average.setData(points(this.avg));
            }
            this.lines=lines;
            lines.forEach((line,i)=>this.plots[i].setData(points(line.values)));
            this.legendFor(end);
            if(oldRange) this.chart.timeScale().setVisibleLogicalRange({from:oldRange.from+shift,to:oldRange.to+shift});
            else this.latest();
            this.paintSoon();
        }
        legendFor(time) {
            const i=this.rows.findIndex(b=>b.time===time);
            if(i<0)return;
            const b=this.rows[i],ms=b.time*1000;
            const partial=ms+this.period>Date.now();
            const values=[node('span','',new Date(ms).toISOString().slice(0,16).replace('T',' ')+' UTC'),
                node('span',partial?'op-amber':'',(partial?'Forming · ':'')+
                    ['O','H','L','C'].map((name,n)=>name+' '+fmt([b.open,b.high,b.low,b.close][n])).join('  '))];
            this.lines?.forEach(({name,values:s},j)=>{
                const line=node('span','',name+' '+fmt(s[i]));
                line.style.color=colours[j%colours.length];values.push(line);
            });
            if(this.volume) {
                const avg=this.avg[i-1];
                const fraction=Math.min(1,Math.max(0,(Date.now()-ms)/this.period));
                const relative=avg>0&&fraction>0?' · '+ClientView.percent(100*b.volume/avg/fraction,1)+' of expected':'';
                values.push(node('span','','Volume '+fmt(b.volume)+' · 20-bar avg '+fmt(avg)+relative));
                const floor=this.owner&&!this.replay?this.m.decision?.forecast?.volume_floor:null;
                if(floor!=null&&partial)values.push(node('span','','Floor '+fmt(floor)));
            }
            this.legend.replaceChildren(...values);
        }
        paintSoon() {
            if(this.frame||this.disposed)return;
            this.frame=requestAnimationFrame(()=>{this.frame=0;this.paint();});
        }
        select(o) {
            if(!o||o.id==null)return;
            if(Array.isArray(o.fills)) {
                const index=this.history.findIndex(row=>row.id===o.id);
                if(index<0)this.history.push(o);
                else this.history[index]={...this.history[index],...o};
            }
            if(o.side==='sell' && +o.remaining>0) {
                this.qty=o.remaining;this.specific=o.id;
                if(this.p.profit)this.settings();
            }
            this.selected=o.id;this.paintSoon();
        }
        open(o) {
            if(this.root.classList.contains('tm-full'))this.full(false);
            this.select(o);
            window.Inspector?.open(this.a,this.m,o);
        }
        paint() {
            if(!this.chart||!this.rows.length||!this.root.isConnected||this.stage.hidden)return;
            const w=this.chart.timeScale().width(), h=this.chart.panes()[0].getHeight();
            if(!w||!h)return;
            this.overlay.style.width=w+'px'; this.overlay.style.height=h+'px';
            const layer=document.createDocumentFragment(),y=p=>this.price.priceToCoordinate(+p);
            const levels=[];
            const top=this.rows[0].time*1000,end=this.rows.at(-1).time*1000;
            const x=ms=>{
                let lo=0,hi=this.rows.length;
                while(lo<hi) { const mid=(lo+hi)>>1;if(this.rows[mid].time*1000<=ms)lo=mid+1;else hi=mid; }
                const i=lo-1;
                if(i<0)return -100;
                const fraction=(ms-this.rows[i].time*1000)/this.period;
                return this.chart.timeScale().logicalToCoordinate(i+Math.floor(fraction))+
                    (fraction%1)*this.chart.timeScale().options().barSpacing;
            };
            const draw=(left,at,right,bottom,color,dashed=false,click=null,label='')=>{
                const el=node('div','tm-path');
                el.style.left=left+'px';el.style.top=at+'px';
                el.style.width=Math.hypot(right-left,bottom-at)+'px';
                el.style.transform='rotate('+Math.atan2(bottom-at,right-left)+'rad)';
                el.style.borderTopColor=color; el.style.borderTopStyle=dashed?'dashed':'solid';
                if(click) {
                    el.classList.add('tm-hit');el.title=label;
                    el.onclick=click;
                }
                layer.append(el);
            };
            const labelled=(at,label,color,click,dash=true)=>{
                if(at==null||!Number.isFinite(at))return;
                const off=at<0||at>h;
                const mark=button((off?at<0?'↑ ':'↓ ':'')+label,off?()=>this.scale(true):click,'tm-level');
                mark.title=off?'Fit active orders':label;
                mark.style.color=color;
                let placed=Math.min(h-12,Math.max(12,at));
                const jump=placed>h/2?-26:26;
                while(levels.some(v=>Math.abs(placed-v)<25)&&placed+jump>10&&placed+jump<h-10)placed+=jump;
                levels.push(placed);mark.style.top=placed+'px';
                if(!off)draw(0,at,w,at,color,dash,click,label);
                layer.append(mark);
            };
            if(this.p.profit&&!this.replay) {
                const auto=this.qty==null?this.m.orders?.find(o=>o.side==='sell'):null;
                const qty=this.qty??auto?.remaining;
                const value=this.estimate(qty,this.specific??auto?.id);
                if(value) {
                    for(const [k,name,c] of [['basis','Unit cost','#a4b6cb'],['even','Break-even','#ffd587'],['minimum','Min. SELL',buy]]) {
                        const at=y(value[k]);
                        if(at<0||at>h)continue;
                        if(k==='minimum') {
                            const area=node('div','tm-profit');area.style.height=at+'px';layer.append(area);
                        }
                        labelled(at,name+' ≈ '+fmt(value[k]),c,()=>{this.options.hidden=false;});
                    }
                    this.note.textContent='Estimated for '+fmt(qty)+' · Unit cost '+fmt(value.basis)+' · Break-even '+fmt(value.even)+
                        ' · Min. SELL '+fmt(value.minimum)+' · Verified lots only';
                } else this.note.textContent=this.estimating?'Checking verified inventory…':'Profit estimate unavailable · Check SELL quantity, fees and verified inventory';
            }
            const decision=this.replay?this.replay.order?.decision:this.m.decision;
            if(this.owner&&this.p.projection&&decision?.forecast) {
                const f=decision.forecast;
                const start=decision.time_ms??decision.decision_at_ms;
                if(f.atr>0&&f.projection>0) {
                    const band=node('div','tm-band');
                    band.style.top=y(+f.projection+ +f.atr)+'px';
                    band.style.height=(y(+f.projection-f.atr)-y(+f.projection+ +f.atr))+'px';
                    layer.append(band);
                }
                const until=start&&f.horizon ? start+Number(f.horizon):null;
                for(const [price,title,c] of [[f.projection,'Projection','#82acff'],[f.backup_price,'Backup projection','#be8df9']]) {
                    if(!(price>0)||y(price)<0||y(price)>h)continue;
                    labelled(y(price),title+' '+fmt(price),c,()=>{
                        this.note.textContent=[f.method,'Speed '+fmt(f.speed_per_second),'ATR '+fmt(f.atr),
                            'Direction '+fmt(f.confidence),'Main confidence '+fmt(decision.confidence),'Backup confidence '+fmt(f.backup_confidence),'Attempts '+fmt(decision.attempts),decision.backup_reason].filter(Boolean).join(' · ');
                    });
                }
                if(this.m.next&&!this.replay) draw(x(this.m.next),0,x(this.m.next),h,'#95a6c7',true);
                if(until&&!this.replay) {
                    if(start&&f.projection>0&&f.speed_per_second!=null) {
                        draw(x(start),y(f.main_price??(+f.projection-(decision.action==='buy'?-1:1)*(until-start)/1000*f.speed_per_second)),x(until),y(f.projection),'#82acff',true);
                    }
                }
            }
            const selected=this.history.find(o=>o.id===this.selected);
            const crossings=new Map(),buyers=new Map();
            for(const o of this.history) {
                if(this.p.closed&&(!this.replay||o.updated_ms<=this.replay.ms)&&/cancel|expired|replaced|rejected/.test(o.status)&&o.price>0&&o.created_ms&&o.updated_ms>=top) {
                    const at=y(o.price),from=x(o.created_ms),to=x(o.updated_ms);
                    if(to>0&&from<w) {
                        draw(from,at,to,at,o.status==='expired'?'#fdac43':'#9bacbd',true);
                        const tag=button(o.status==='rejected'?'×':o.status,()=>this.open(o),'tm-closed');
                        tag.style.left=Math.max(0,from)+'px';tag.style.top=at+'px';layer.append(tag);
                    }
                }
                if (this.owner && this.p.news && o.decision?.news_check_id && o.price > 0 &&
                    (!this.replay || o.created_ms <= this.replay.ms)) {
                    const left=x(o.created_ms), at=y(o.price);
                    if (left>=0 && left<=w && at!=null && at>=0 && at<=h) {
                        const tag=button('N',()=>this.open(o),'tm-closed');
                        tag.title='Extra intelligence check · ' + new Date(o.created_ms).toLocaleString();
                        tag.style.left=left+'px'; tag.style.top=Math.max(0,at-18)+'px'; layer.append(tag);
                    }
                }
                if(!this.p.fills)continue;
                for(const fill of o.fills||[]) {
                    if(this.replay&&fill.time_ms>this.replay.ms)continue;
                    if(o.side==='buy'&&fill.lot_id!=null)buyers.set(String(fill.lot_id),fill);
                    if(!fill.time_ms||fill.time_ms<top||fill.time_ms>=end+this.period||!(fill.price>0))continue;
                    const left=x(fill.time_ms),at=y(fill.price);
                    if(left<0||left>w||at==null||at<0||at>h)continue;
                    const bucket=Math.round(left/12)+'/'+Math.round(at/14);
                    if(!crossings.has(bucket))crossings.set(bucket,[]);
                    crossings.get(bucket).push({o,fill,left,at});
                }
            }
            if(this.p.fills&&selected?.side==='sell') for(const fill of selected.fills||[]) {
                for(const match of fill.matches||[]) {
                    const source=buyers.get(String(match.lot_id));
                    if(source&&(!this.replay||fill.time_ms<=this.replay.ms))draw(x(source.time_ms),y(source.price),x(fill.time_ms),y(fill.price),'#ffca78');
                }
            }
            for(const group of crossings.values()) {
                const {o,left,at}=group[0];
                const show=({o,fill})=>o.role+' '+o.side+' · '+fmt(fill.quantity)+' @ '+fmt(fill.price)+' · '+new Date(fill.time_ms).toLocaleString();
                const mark=button((o.side==='buy'?'▲':'▼')+(group.length>1?group.length:''),()=>{
                    if(group.length===1) this.open(o);
                    else this.note.replaceChildren(...group.map(item=>button(show(item),()=>this.open(item.o))));
                },'tm-point');
                mark.title=group.map(show).join('\n');mark.setAttribute('aria-label',mark.title);
                mark.style.left=left+'px';mark.style.top=at+'px';mark.style.color=o.side==='buy'?buy:sell;
                layer.append(mark);
            }
            if(this.replay)draw(x(this.replay.ms),0,x(this.replay.ms),h,'#f1c46e');
            const orders=this.replay?this.history.filter(o=>o.created_ms&&o.created_ms<=this.replay.ms&&
                (o.updated_ms>=this.replay.ms||['open','partially_filled'].includes(o.status))):this.m.orders||[];
            const tray=[];
            for(const o of orders) {
                if(!(o.price>0)||this.p[o.role]===false)continue;
                const side=String(o.side).toUpperCase();
                const role=o.role==='main'?'Main':o.role==='backup'?'Backup':'Order';
                const distance=this.m.current>0?(o.price/this.m.current-1)*100:null;
                const pct=+o.quantity>0?Math.min(100,+o.filled/o.quantity*100):null;
                const label=[role+' '+side,fmt(o.price),...(this.replay?[]:[fmt(o.remaining)+' '+this.m.symbol.split('/')[0]+' left',
                    distance==null?'':ClientView.percent(distance),pct==null?'':fmt(Math.round(pct*100)/100)+'% filled'])].filter(Boolean).join(' · ');
                const inspect=()=>this.open(o);
                labelled(y(o.price),label,side==='BUY'?buy:sell,inspect,o.role!=='main');
                tray.push(button(label,inspect));
            }
            this.floating.replaceChildren(...tray);
            this.overlay.replaceChildren(layer);
        }
        focus(ms,order) {
            this.replay={ms,order};this.selected=order.id;
            this.note.textContent='Historical view · '+new Date(ms).toLocaleString()+' · Latest returns to present';
            this.note.classList.add('op-amber');
            clearTimeout(this.timer);
            if(!this.history.some(o=>o.id===order.id))this.history.push(order);
            // A timeline can be opened from Orders before the chart has received its first page.
            if(!this.period) {
                this.stage.hidden=true;this.legend.hidden=true;
                const current=this.replay;
                this.note.textContent+=' · Loading the recorded interval…';
                rpc('chart.read',{account:this.a.id,mode:this.a.mode,symbol:this.m.symbol,before:0},
                    ()=>this.replay===current&&!this.disposed).then(data=>{
                    if(this.disposed||this.replay!==current)return;
                    if(!data.period_ms) { this.note.textContent+=' · Candles unavailable';return; }
                    this.period=data.period_ms;
                    this.caption.textContent=this.m.symbol+' · '+data.period;
                    this.focus(ms,order);
                }).catch(()=>{if(this.replay===current)this.note.textContent+=' · Candles unavailable';});
                return;
            }
            if(order.period_ms&&order.period_ms!==this.period) {
                this.note.textContent+=' · Historical period differs from the current winning period';
                this.overlay.replaceChildren();
                this.stage.hidden=true;
                this.legend.hidden=true;
                return;
            }
            this.stage.hidden=false;this.legend.hidden=false;
            const i=this.rows.findIndex(b=>b.time*1000+this.period>ms);
            if(this.chart && i>=0 && ms>=this.rows[i].time*1000) {
                this.plot();
                this.chart?.timeScale().setVisibleLogicalRange({from:i-45,to:i+45});
                this.paintSoon();
            } else this.historical(this.replay);
        }
        async historical(replay) {
            this.stage.hidden=true;
            this.legend.hidden=true;
            if(!this.period||document.hidden) {this.note.textContent+=' · Candles unavailable';return;}
            try {
                const {period_ms,candles}=await rpc('chart.read',{
                    account:this.a.id,mode:this.a.mode,symbol:this.m.symbol,
                    before:Math.min(Date.now(),replay.ms+46*this.period)
                },()=>!this.disposed&&!document.hidden&&this.replay===replay);
                if(this.replay!==replay || this.disposed)return;
                const data=candles.map(([ms,o,h,l,c,v])=>({
                    time:Math.floor(ms/1000),open:+o,high:+h,low:+l,close:+c,volume:+v
                }));
                const i=data.findIndex(b=>b.time*1000<=replay.ms&&b.time*1000+this.period>replay.ms);
                if(period_ms!==this.period||i<0)throw new Error('Outside historical window');
                if(!this.currentRows)this.currentRows=this.rows;
                this.rows=data;
                this.stage.hidden=false;this.legend.hidden=false;
                this.plot(true);
                this.chart?.timeScale().setVisibleLogicalRange({from:i-45,to:i+45});
                this.paintSoon();
            } catch {
                if(this.replay===replay)this.note.textContent+=' · Candles unavailable';
            }
        }
        resume() {
            this.replay=null;this.selected=null;this.note.textContent='';
            this.stage.hidden=false;this.legend.hidden=false;
            if(this.currentRows) {
                this.rows=this.currentRows;this.currentRows=null;
                this.plot(true);
            } else this.plot();
            this.note.classList.remove('op-amber');
            if(!this.rows.length)this.last=0;
            this.latest();this.schedule();
        }
    }
    const hide=()=>{for(const v of instances.values())v.dispose();instances.clear();};
    const sweep=()=>{
        for(const [k,v] of instances)if(!v.root.isConnected) {v.dispose();instances.delete(k);}
    };
    document.addEventListener('visibilitychange',()=>{for(const v of instances.values())v.schedule();});
    document.addEventListener('keydown',e=>{
        if(e.key==='Escape')for(const v of instances.values())v.full(false);
    });
    return {
        mount(container,a,m,owner,inline=false) {
            const k=keyFor(a,m);
            let v=instances.get(k);
            if(!v||v.owner!==(owner===true)) {
                v?.dispose();v=new View(a,m,owner,inline);instances.set(k,v);
            } else {
                if(v.m.period!==m.period||v.m.period_ms!==m.period_ms)v.last=0;
                const changed=JSON.stringify(m.orders?.map(o=>[o.id,o.filled,o.remaining,o.status]))!==
                    JSON.stringify(v.m.orders?.map(o=>[o.id,o.filled,o.remaining,o.status]))||v.m.decision?.time_ms!==m.decision?.time_ms;
                v.a=a; v.m=m;
                v.root.classList.toggle('tm-inline',inline);
                if(changed || v.balanceSignature!==JSON.stringify(a.wallet)) {
                    v.balanceSignature=JSON.stringify(a.wallet);v.estimateKey=null;
                    if(v.specific!=null) {
                        const order=m.orders.find(o=>o.id===v.specific);
                        v.qty=order?.remaining;v.specific=order?.id;
                    }
                }
                if(changed&&!v.replay&&v.visible&&!document.hidden)v.readHistory();
                v.updateStatus();v.paintSoon();v.schedule();
            }
            container.append(v.root);
            queueMicrotask(sweep);
        },
        focus(a,m,ms,o) {
            const v=instances.get(keyFor(a,m));
            if(!v)return false;
            v.focus(ms,o);
            return true;
        },
        select(a,m,o) {if(a&&m)instances.get(keyFor(a,m))?.select(o);},
        resume(a,m) {instances.get(keyFor(a,m))?.resume();},
        hide,reset:hide
    };
})();
