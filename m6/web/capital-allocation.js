'use strict';
window.CapitalAllocationView=(()=>{
    const el=(tag,text='',klass='')=>{
        const result=document.createElement(tag);
        result.className=klass;
        result.textContent=text;
        return result;
    };
    // Read-only report comparison. Never used for sizing, exchange orders or
    // daemon permissions. The daemon independently verifies live rules.
    function weights(markets,subscribed){
        const history=new Map((markets||[]).map(row=>[row.key,row]));
        const names=[...new Set([...(subscribed||[]),...history.keys()])].filter(s=>/^[A-Z0-9._:-]+\/[A-Z0-9._:-]+$/.test(s)).sort();
        const groups=new Map();
        for(const symbol of names){
            const quote=symbol.split('/')[1], record=history.get(symbol);
            const cost=record&&Number(record.cost),profit=record&&Number(record.profit);
            const valid=Number.isFinite(cost)&&Number.isFinite(profit)&&cost>0;
            const net=valid?100*profit/cost:null;
            const weight=!valid?1:net<0?0:1+net/100;
            if(!groups.has(quote))groups.set(quote,[]);
            groups.get(quote).push({symbol,net,weight,cost:record?.cost??null,profit:record?.profit??null});
        }
        return [...groups.entries()].map(([quote,rows])=>{
            const sum=rows.reduce((n,row)=>n+row.weight,0);
            return {quote,rows:rows.map(row=>({...row,surplusShare:sum>0?100*row.weight/sum:0,
                status:row.net===null?'Equal until history':row.net<0?'Minimum trade only':'Profit weighted'}))};
        });
    }
    function render(container,report,subscribed){
        const info=el('section','','panel pf-card');
        info.append(el('h2','Capital allocation · performance comparison'),
            el('p','Markets are grouped by their shared quote currency. Higher verified returns receive a larger share of surplus capital; losing markets retain funding for one minimum valid trade when available.','subtle'),
            el('p','These percentages compare the selected Performance reporting period. Actual live orders use the daemon’s verified account history, fresh CCXT / Server minimums, outstanding commitments, risk limits, and the existing 30% per-pair trading cap. Changing this report does not change live allocations.','subtle'));
        container.append(info);
        const groups=weights(report.period?.markets||[],subscribed);
        if(!groups.length){
            container.append(el('p','No subscribed or historically traded markets for this account and period.','op-empty'));
            return;
        }
        for(const group of groups){
            const box=el('section','','panel op-table pf-list');
            box.append(el('h2',group.quote+' funding group'));
            const table=el('table','','table table-striped');
            const head=el('thead'),tr=el('tr');
            for(const title of ['Market','Verified return','Surplus weight','Allocation rule']){
                const th=el('th',title);tr.append(th);
            }
            head.append(tr);table.append(head);
            const body=el('tbody');
            for(const row of group.rows){
                const line=el('tr');
                for(const value of [row.symbol,row.net===null?'No verified sale':ClientView.percent(row.net,2),
                    ClientView.percent(row.surplusShare,2),row.status]){
                    line.append(el('td',value));
                }
                body.append(line);
            }
            table.append(body);box.append(table);container.append(box);
        }
    }
    return {weights,render};
})();
