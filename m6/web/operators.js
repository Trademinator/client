'use strict';
window.OperatorUI=(()=>{
    let api,host,data,selected='',generation=0,reportSequence=0,targets=[],result=null,reportBox,peerBox,notice;
    const node=(tag,value='',id)=>{const n=document.createElement(tag);n.textContent=value;if(id)n.id=id;return n;};
    const button=(label,fn,id)=>{const b=node('button',label,id);b.type='button';b.className='btn btn-sm btn-outline-secondary';b.onclick=()=>Promise.resolve().then(fn).catch(error);return b;};
    const input=(id,value='',type='text')=>{const e=node('input','',id);e.type=type;e.value=value;e.className='form-control';return e;};
    const wrap=(label,control)=>{const l=node('label',label);l.append(control);return l;};
    const get=id=>document.getElementById(id);
    const error=e=>{if(notice)notice.textContent=({operator_conflict:'Permissions changed. Reload before continuing.',operator_denied:'This operator is not permitted to access that scope.',
        pairing_unavailable:'Pairing expired, was consumed, or no longer matches that identity.',report_unavailable:'Report unavailable. No result was returned.',
        invalid_arguments:'Choose a valid report scope and filters.'})[e.message]||'Unable to complete this request.';};
    const operator=()=>data?.operators.find(o=>o.identity===selected&&!o.revoked);
    function invalidate(){generation++;result=null;reportBox?.replaceChildren();ReportHub.invalidate();if(notice)notice.textContent='Access or context changed. Reload the operator before reading or exporting.';}
    function reset(){generation++;selected='';result=null;data=null;targets=[];ReportHub.reset();host?.replaceChildren();if(host)host.hidden=true;}
    function start(options){
        api=options;host=get('operator-panel');host.hidden=false;
        host.replaceChildren(node('h2','Operators and scoped reports'),button('Manage operators and reports',open,'operators-open'));
        ReportHub.init({...api,context:async o=>(await api.rpc('operators.context',{identity:o.identity,revision:o.version})).context,
            readContext:async(o,report,frozen)=>{
                const context=frozen??(await api.rpc('operators.context',{identity:o.identity,revision:o.version})).context;
                const filters=applicable(report,context);
                return api.rpc('operators.report',{identity:o.identity,revision:o.version,report,filters});
            }},renderPeers);
        if(ReportHub.sourceRequest())host.append(node('p','This window was opened for grouped reporting. Sign in, select the requested operator, then approve sharing below.'));
    }
    function applicable(report,context){
        const c={...context};delete c.timeframe;delete c.format;
        if(report==='activity')return {};
        if(['overview','wallets'].includes(report))return c;
        if(report==='reviews')delete c.symbol;
        return c;
    }
    async function open(){
        if(!api?.active())return;
        const seq=++generation;
        const [listing,snapshot]=await Promise.all([api.rpc('operators.list'),api.rpc('operations.snapshot')]);
        if(!api.active()||generation!==seq)return;
        data=listing;
        if(!operator())selected=data.operators.find(o=>!o.revoked)?.identity||'';
        host.replaceChildren(node('h2','Operators and scoped reports'));
        notice=node('p','','operator-notice');notice.role='status';host.append(notice);
        host.append(button('Reload operators',open,'operators-reload'),button('Create pairing code',()=>{
            api.mutate('operators.pair',{},response=>{
                if(!api.active())return;
                const box=node('section');box.append(node('p','Single-use code · expires '+new Date(response.expires*1000).toLocaleString()),
                    node('output',response.code,'operator-pair-code'),button('Hide code',()=>box.remove()));
                host.prepend(box);
            });
        },'operator-pair-create'));
        host.append(node('p','Telegram is not connected yet. Codes can be created now; approval requires a verified numeric identity from the future connection. Protected actions remain unavailable.'));
        const picker=node('select','','operator-select');picker.className='form-select';
        picker.append(new Option('Choose an operator',''));
        for(const o of data.operators)picker.append(new Option(o.label+' · '+o.identity+(o.revoked?' · Revoked':''),o.identity));
        picker.value=selected;picker.onchange=()=>{selected=picker.value;ReportHub.disconnect();invalidate();open().catch(error);};
        host.append(wrap('Operator',picker));
        const op=operator();
        const pairingSelect=node('select','','operator-pairing');
        pairingSelect.append(new Option('Choose a claimed identity',''));
        for(const pair of data.pairings.filter(p=>p.state==='claimed'))pairingSelect.append(new Option(pair.identity+' · expires '+new Date(pair.expires*1000).toLocaleTimeString(),pair.id));
        host.append(wrap('Pending pairing approval',pairingSelect));
        const waiting=data.pairings.filter(p=>p.state==='waiting').length;
        if(waiting)host.append(node('p',waiting+' pairing code(s) awaiting a verified identity.'));
        const form=node('fieldset');form.className='operator-grid';form.append(node('legend','Permissions'));
        const label=input('operator-label',op?.label||'');
        const role=node('select','','operator-role');for(const r of Object.keys(data.templates))role.append(new Option(r,r));role.value=op?.role||'Observer';
        form.append(wrap('Label',label),wrap('Role template',role));
        const accounts=node('select','','operator-accounts');accounts.multiple=true;accounts.className='form-select';
        const available=new Map((snapshot.accounts||[]).map(a=>[a.id,a]));
        for(const id of op?.scope.accounts||[])if(id!=='*'&&!available.has(id))available.set(id,{id,label:id,mode:'unavailable'});
        for(const a of available.values()){
            const option=new Option((a.label||a.exchange||a.id)+' · '+a.mode+' · '+a.id,a.id);
            option.selected=op?.scope.accounts.includes(a.id)||false;accounts.append(option);
        }
        const all=input('operator-all-accounts','','checkbox');all.checked=op?.scope.accounts.includes('*')||false;
        form.append(wrap('Allowed accounts (select one or more)',accounts),wrap('All current and future accounts',all));
        const exchanges=input('operator-exchanges',(op?.scope.exchanges||['*']).join(','));
        const modes=input('operator-modes',(op?.scope.modes||['paper','live']).join(','));
        const symbols=input('operator-symbols',(op?.scope.symbols||['*']).join(','));
        form.append(wrap('Exchanges (comma-separated; * means all)',exchanges),wrap('Modes: paper, live',modes),wrap('Markets (for example BTC/USD; * means all)',symbols));
        const grants=node('div','','operator-grants');
        const grantSet=new Set(op?.grants||data.templates[role.value]);
        for(const cap of [...data.read_capabilities,...data.protected_capabilities]){
            const c=input('operator-grant-'+cap,'','checkbox');c.dataset.capability=cap;c.checked=grantSet.has(cap);
            grants.append(wrap(cap+(data.protected_capabilities.includes(cap)?' · unavailable protected action':''),c));
        }
        role.onchange=()=>{const defaults=data.templates[role.value];grants.querySelectorAll('input').forEach(c=>c.checked=defaults.includes(c.dataset.capability));};
        form.append(grants);host.append(form);
        const list=id=>get(id).value.split(',').map(x=>x.trim()).filter(Boolean);
        function policy(){
            const chosen=[...grants.querySelectorAll('input:checked')].map(c=>c.dataset.capability);
            return {role:role.value,allow:chosen,deny:[...data.read_capabilities,...data.protected_capabilities].filter(x=>!chosen.includes(x)),
                scope:{accounts:all.checked?['*']:[...accounts.selectedOptions].map(o=>o.value),exchanges:list('operator-exchanges'),modes:list('operator-modes'),symbols:list('operator-symbols')}};
        }
        host.append(button('Approve pairing',()=>{
            const pair=data.pairings.find(p=>p.id===pairingSelect.value&&p.state==='claimed');
            if(!pair)throw Error('pairing_unavailable');
            if(!confirm('Approve Telegram identity '+pair.identity+' with exactly these permissions and account restrictions?'))return;
            api.mutate('operators.approve',{pairing:pair.id,identity:pair.identity,label:label.value,policy:policy()},async saved=>{selected=saved.identity;await open();});
        },'operator-approve'));
        if(op){
            host.append(button('Save permissions',()=>{
                if(!confirm('Replace permissions for '+op.identity+'? Saved context will be cleared.'))return;
                api.mutate('operators.update',{identity:op.identity,revision:op.version,label:label.value,policy:policy()},open);
            },'operator-save'),button('Revoke operator',()=>{
                if(!confirm('Revoke all access for '+op.identity+'?'))return;
                api.mutate('operators.revoke',{identity:op.identity,revision:op.version},open);
            },'operator-revoke'));
            await reports(op,seq);
        }
        if(generation!==seq||!api.active())return;
        const audit=node('section');audit.append(node('h3','Operator activity and warnings'));
        const auditBody=node('div','','operator-audit');audit.append(auditBody,
            button('All activity',()=>auditRead(false),'operator-audit-all'),button('Warnings only',()=>auditRead(true),'operator-audit-warnings'));
        host.append(audit);
        async function auditRead(warnings){
            const response=await api.rpc('operators.audit',{...(selected?{identity:selected}:{}),warnings});
            if(generation!==seq||!api.active())return;
            auditBody.replaceChildren(...response.events.map(e=>node('p',[new Date(e.at*1000).toLocaleString(),e.actor,e.subject,e.event,e.outcome].join(' · '))));
        }
        await auditRead(false);
    }
    async function reports(op,seq){
        const data=await api.rpc('operators.targets',{identity:op.identity,revision:op.version});
        if(generation!==seq||!api.active())return;
        targets=data.accounts;const section=node('section');section.append(node('h3','Scoped reports'));
        const kind=node('select','','operator-report');
        for(const cap of op.grants.filter(c=>['overview','wallets','orders','charts','performance','reviews','activity'].includes(c)))kind.append(new Option(cap,cap));
        const target=node('select','','operator-target');target.append(new Option('All permitted accounts (overview/wallets only)',''));
        targets.forEach((a,i)=>target.append(new Option((a.label||a.exchange)+' · '+a.mode+' · '+a.id+(a.simulation?' · '+a.simulation:''),String(i))));
        const symbol=node('select','','operator-symbol');symbol.append(new Option('All permitted markets',''));
        const from=input('operator-from','','date'),to=input('operator-to','','date'),currency=input('operator-currency','USD');
        const page=input('operator-page','0','number');page.min='0';page.max='10000';
        const context=node('pre','','operator-context');context.textContent=JSON.stringify(op.context,null,2);
        target.onchange=()=>{
            const a=targets[Number(target.value)];
            symbol.replaceChildren(new Option('All permitted markets',''));
            if(target.value!=='')for(const m of a.markets)symbol.append(new Option(m.symbol,m.symbol));
        };
        const saved=targets.findIndex(a=>a.id===op.context.account&&a.mode===op.context.mode&&(!op.context.simulation||a.simulation===op.context.simulation));
        if(saved>=0){target.value=String(saved);target.onchange();symbol.value=op.context.symbol||'';}
        section.append(wrap('Report',kind),wrap('Account and simulation',target),wrap('Market',symbol),
            wrap('From (performance)',from),wrap('To (performance)',to),wrap('Reporting currency (performance)',currency),wrap('Order/review page',page));
        function selection(){
            const selected={};
            if(target.value!==''){const a=targets[Number(target.value)];selected.account=a.id;selected.mode=a.mode;if(a.mode==='paper')selected.simulation=a.simulation;}
            if(symbol.value)selected.symbol=symbol.value;
            return selected;
        }
        function filters(){
            const f=applicable(kind.value,selection());
            if(kind.value==='activity')return {};
            if(kind.value==='performance'){if(from.value)f.from=from.value;if(to.value)f.to=to.value;f.currency=currency.value;}
            if(['orders','reviews'].includes(kind.value))f.page=Number(page.value);
            return f;
        }
        async function read(){
            const requested=++reportSequence,view=generation;result=null;reportBox.replaceChildren();
            const response=await api.rpc('operators.report',{identity:op.identity,revision:op.version,report:kind.value,filters:filters()});
            if(!api.active()||requested!==reportSequence||view!==generation)return null;
            result=response;ReportExport.render(reportBox,response);return response;
        }
        section.append(button('Preview targets',()=>{
            const chosen=selection();notice.textContent='Target: '+api.instance.name+' · '+(chosen.mode||'permitted modes')+' · '+(chosen.account||'permitted accounts')+' · '+(chosen.symbol||'permitted markets')+(chosen.simulation?' · '+chosen.simulation:'');
        },'operator-preview'),button('Read report',read,'operator-read'),
        button('Save context',()=>api.mutate('operators.context.set',{identity:op.identity,revision:op.version,context:selection()},open),'operator-context-save'),
        button('Clear context',()=>api.mutate('operators.context.set',{identity:op.identity,revision:op.version,context:{}},open),'operator-context-clear'));
        section.append(node('h4','Saved context'),context);
        const exports=node('div');for(const format of ['text','csv','json','pdf','png'])exports.append(button('Export '+format.toUpperCase(),async()=>{
            const fresh=await read();if(fresh)ReportExport.save(fresh,format);
        },'operator-export-'+format));section.append(exports);
        reportBox=node('div','','operator-report-result');section.append(reportBox);
        section.append(node('h3','Reports from several instances'),node('p','Authenticate and approve each source window for the same operator. Reports use each instance’s saved context. Results stay separate; financial totals are not added together.'));
        const url=input('operator-instance-url','https://');section.append(wrap('WebUI address',url),
            button('Connect instance',()=>ReportHub.add(url.value,op.identity),'operator-connect'),
            button('Read selected instances',()=>ReportHub.collect(kind.value),'operator-collect'));
        if(ReportHub.sourceRequest())section.append(button('Allow scoped reports to '+ReportHub.sourceRequest().origin,()=>ReportHub.consent(op),'operator-share'));
        peerBox=node('div','','operator-peer-results');section.append(peerBox);host.append(section);renderPeers();
    }
    function renderPeers(){
        if(!peerBox)return;peerBox.replaceChildren();
        for(const peer of ReportHub.entries()){
            const box=node('section');box.append(node('h4',(peer.instance?.name||peer.origin)+' · '+peer.status+(peer.late?' · Late result':'')));
            if(peer.context)box.append(node('p','Scope: '+JSON.stringify(peer.context)));
            if(peer.report){
                const detail=node('div');ReportExport.render(detail,peer.report);box.append(detail);
                const type=peer.report.report;
                for(const format of peer.report.formats)box.append(button('Export '+format.toUpperCase(),async()=>{
                    const fresh=await ReportHub.readOne(peer,type);ReportExport.save(fresh,format);
                }));
            }
            peerBox.append(box);
        }
    }
    return {start,open,reset,invalidate};
})();
