'use strict';
// Consent-based, read-only window bridge. Each source uses its own same-origin session.
window.ReportHub=(()=>{
    const tag='trademinator-scoped-reports-v1',peers=new Map();
    let api,source=null,reading=false,changed=()=>{},serial=0;
    function origin(value){
        const u=new URL(value);
        if(!['http:','https:'].includes(u.protocol)||u.username||u.password||u.pathname!=='/'||u.search||u.hash)throw Error('Use a WebUI origin only');
        if(!/^(localhost|127(?:\.\d{1,3}){3}|\[::1\])$/.test(u.hostname)&&u.protocol!=='https:')throw Error('Remote instances require HTTPS');
        return u.origin;
    }
    function sourceRequest(){
        const p=new URLSearchParams(location.hash.slice(1));
        if(!p.has('report-source'))return null;
        try{
            const value={origin:origin(p.get('report-source')),nonce:p.get('nonce'),identity:p.get('operator')};
            if(!/^[a-f0-9-]{36}$/.test(value.nonce)||!/^[1-9][0-9]{0,19}$/.test(value.identity)||!window.opener)return null;
            return value;
        }catch{return null;}
    }
    function send(peer,message){peer.window.postMessage({tag,nonce:peer.nonce,...message},peer.origin);}
    function invalidate(){
        serial++;
        for(const peer of peers.values()){peer.reject?.(Error('operator_denied'));peer.resolve=peer.reject=null;peer.report=null;peer.request=null;clearTimeout(peer.timer);peer.status=peer.window.closed?'OFFLINE':'RELOAD_REQUIRED';}
        if(source){window.opener?.postMessage({tag,nonce:source.nonce,type:'revoked'},source.origin);source=null;}
        changed();
    }
    function disconnect(){invalidate();for(const peer of peers.values())send(peer,{type:'disconnect'});peers.clear();}
    function reset(){disconnect();api=null;}
    function add(url,identity){
        const destination=origin(url);
        if(destination===location.origin||[...peers.values()].some(p=>p.origin===destination))throw Error('Instance already selected');
        const nonce=crypto.randomUUID();
        const child=window.open(destination+'/#'+new URLSearchParams({'report-source':location.origin,nonce,operator:identity}),'tm-report-'+nonce);
        if(!child)throw Error('Allow a popup to authenticate this instance');
        peers.set(nonce,{nonce,origin:destination,window:child,identity,status:'AWAITING_APPROVAL',report:null});
        changed();
    }
    async function consent(operator){
        const request=sourceRequest();if(!request)throw Error('No report-source request');
        if(operator.identity!==request.identity)throw Error('Select Telegram identity '+request.identity+' to share these reports');
        const context=await api.context(operator);
        source={...request,context,operator:{identity:operator.identity,version:operator.version}};
        window.opener.postMessage({tag,nonce:source.nonce,type:'ready',instance:api.instance,identity:operator.identity,version:operator.version,context},source.origin);
    }
    function readOne(peer,report){
        peer.report=null;
        if(peer.window.closed){peer.status='OFFLINE';changed();return Promise.reject(Error('disconnected'));}
        if(peer.requireConsent||!peer.instance||!['READY','COMPLETED','DENIED','FAILED','TIMEOUT'].includes(peer.status))return Promise.reject(Error('operator_denied'));
        if(peer.reject)peer.reject(Error('superseded'));
        peer.status='ACCEPTED';peer.request=String(++serial);peer.requestedReport=report;
        clearTimeout(peer.timer);
        const promise=new Promise((resolve,reject)=>{peer.resolve=resolve;peer.reject=reject;});
        peer.timer=setTimeout(()=>{if(peer.status==='ACCEPTED'){peer.status='TIMEOUT';peer.reject?.(Error('timeout'));peer.resolve=peer.reject=null;changed();}},60000);
        send(peer,{type:'read',request:peer.request,report});changed();return promise;
    }
    function collect(report){
        for(const peer of peers.values())readOne(peer,report).catch(()=>{});
    }
    window.addEventListener('message',async event=>{
        const m=event.data;
        if(!m||m.tag!==tag||typeof m.nonce!=='string')return;
        if(source&&event.source===window.opener&&event.origin===source.origin&&m.nonce===source.nonce){
            if(m.type==='disconnect'){source=null;return;}
            if(m.type!=='read'||typeof m.request!=='string'||m.request.length>80||typeof m.report!=='string'||!['overview','wallets','orders','charts','performance','reviews','activity'].includes(m.report)||reading)return;
            const expected=source;reading=true;
            try{
                if(!api?.active())throw Error('operator_denied');
                const current=await api.context(expected.operator);
                if(JSON.stringify(current)!==JSON.stringify(expected.context))throw Error('operator_denied');
                const result=await api.readContext(expected.operator,m.report,expected.context);
                if(source!==expected||!api.active())return;
                window.opener.postMessage({tag,nonce:source.nonce,type:'result',request:m.request,status:'COMPLETED',result},source.origin);
            }catch(e){
                if(source===expected)window.opener.postMessage({tag,nonce:source.nonce,type:'result',request:m.request,
                    status:['operator_denied','operator_conflict','authentication_required'].includes(e.message)?'DENIED':'FAILED'},source.origin);
            }
            finally{reading=false;}
            return;
        }
        const peer=peers.get(m.nonce);
        if(!peer||event.source!==peer.window||event.origin!==peer.origin)return;
        if(m.type==='ready'){
            if(m.identity!==peer.identity||!m.instance?.id||[...peers.values()].some(p=>p!==peer&&p.instance?.id===m.instance.id)){
                peer.status='DENIED';send(peer,{type:'disconnect'});changed();return;
            }
            peer.instance={id:m.instance.id,name:m.instance.name};peer.version=m.version;peer.context=m.context;
            peer.requireConsent=false;peer.status='READY';peer.report=null;changed();return;
        }
        if(m.type==='revoked'){peer.requireConsent=true;peer.reject?.(Error('operator_denied'));peer.resolve=peer.reject=null;clearTimeout(peer.timer);peer.status='DENIED';peer.report=null;peer.request=null;changed();return;}
        if(m.type!=='result'||m.request!==peer.request)return;
        clearTimeout(peer.timer);
        const late=peer.status==='TIMEOUT';
        peer.report=null;
        if(m.status==='COMPLETED'&&m.result?.instance?.id===peer.instance?.id&&m.result.operator===peer.identity&&m.result.permission_version===peer.version&&m.result.report===peer.requestedReport){
            peer.report=m.result;peer.status='COMPLETED';peer.late=late;
        }else peer.status=m.status==='DENIED'?'DENIED':'FAILED';
        if(peer.report)peer.resolve?.(peer.report);else peer.reject?.(Error(peer.status==='DENIED'?'operator_denied':'report_unavailable'));
        peer.resolve=peer.reject=null;changed();
    });
    return {init(options,onchange){api=options;changed=onchange;},add,collect,readOne,consent,invalidate,reset,disconnect,sourceRequest,
        entries:()=>[...peers.values()],origin};
})();
