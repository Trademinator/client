'use strict';
// Formatting only: all financial values and totals come from the daemon.
window.ReportExport=(()=>{
    function flatten(value,path='',rows=[]){
        if(value!==null&&typeof value==='object'&&Object.keys(value).length){
            for(const [key,item] of Object.entries(value))flatten(item,path?path+'.'+key:key,rows);
        }else rows.push([path,typeof value==='string'?value:JSON.stringify(value)]);
        return rows;
    }
    function download(name,type,value){
        const a=document.createElement('a'),url=URL.createObjectURL(new Blob([value],{type}));
        a.href=url;a.download=name;document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    }
    const csv=value=>{
        let s=String(value??'');
        if(/^[\s\u0000-\u001f]*[=+@-]/.test(s)&&!/^-\d+(?:\.\d+)?$/.test(s))s="'"+s;
        return '"'+s.replaceAll('"','""')+'"';
    };
    function pdf(lines){
        if(lines.some(line=>/[^\x20-\x7e]/.test(line)))return null;
        const pages=[];
        for(let i=0;i<lines.length;i+=46)pages.push(lines.slice(i,i+46));
        const objects=['<< /Type /Catalog /Pages 2 0 R >>','',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>'];
        const kids=[];
        for(const lines of pages){
            const id=objects.length+1;kids.push(id+' 0 R');
            const text=lines.map(line=>'('+line.replaceAll('\\','\\\\').replaceAll('(','\\(').replaceAll(')','\\)')+') Tj 0 -15 Td').join('\n');
            const stream='BT /F1 9 Tf 36 790 Td\n'+text+'\nET';
            objects.push('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 828] /Resources << /Font << /F1 3 0 R >> >> /Contents '+(id+1)+' 0 R >>',
                '<< /Length '+stream.length+' >>\nstream\n'+stream+'\nendstream');
        }
        objects[1]='<< /Type /Pages /Count '+kids.length+' /Kids ['+kids.join(' ')+'] >>';
        let out='%PDF-1.4\n';const offsets=[0];
        objects.forEach((obj,i)=>{offsets.push(out.length);out+=(i+1)+' 0 obj\n'+obj+'\nendobj\n';});
        const xref=out.length;
        out+='xref\n0 '+offsets.length+'\n0000000000 65535 f \n'+offsets.slice(1).map(n=>String(n).padStart(10,'0')+' 00000 n \n').join('');
        return out+'trailer\n<< /Size '+offsets.length+' /Root 1 0 R >>\nstartxref\n'+xref+'\n%%EOF\n';
    }
    function chart(report){
        const rows=report.data.candles??[],canvas=document.createElement('canvas');canvas.width=1200;canvas.height=680;
        const ctx=canvas.getContext('2d');ctx.fillStyle='#10151d';ctx.fillRect(0,0,1200,680);
        ctx.fillStyle='#fff';ctx.font='16px sans-serif';
        const title=[report.instance.name,report.instance.id,report.scope.mode,report.scope.account,report.scope.simulation,report.scope.symbol].filter(Boolean).join(' · ');
        for(let i=0;i<title.length;i+=115)ctx.fillText(title.slice(i,i+115),24,28+Math.floor(i/115)*22);
        ctx.fillText('Candles · '+(report.data.period??'')+' · '+new Date(report.generated_at*1000).toISOString()+(report.partial?' · PARTIAL':''),24,100);
        if(!rows.length){ctx.fillText('No candles available',24,150);return canvas;}
        const lo=Math.min(...rows.map(r=>Number(r[3]))),hi=Math.max(...rows.map(r=>Number(r[2]))),range=hi-lo||1;
        const y=v=>580-(Number(v)-lo)/range*420;
        const step=1120/rows.length;
        rows.forEach((r,i)=>{
            const x=48+(i+.5)*step;
            ctx.strokeStyle=ctx.fillStyle=Number(r[4])>=Number(r[1])?'#51cf97':'#ff7b86';
            ctx.beginPath();ctx.moveTo(x,y(r[2]));ctx.lineTo(x,y(r[3]));ctx.stroke();
            ctx.fillRect(x-Math.max(1,step*.3),Math.min(y(r[1]),y(r[4])),Math.max(2,step*.6),Math.max(1,Math.abs(y(r[1])-y(r[4]))));
        });
        ctx.fillStyle='#fff';ctx.fillText(ClientView.decimal(lo)+' — '+ClientView.decimal(hi),24,620);
        ctx.fillText(new Date(Number(rows[0][0])).toISOString()+' — '+new Date(Number(rows.at(-1)[0])).toISOString(),24,650);
        return canvas;
    }
    function render(host,report){
        host.replaceChildren();
        const title=document.createElement('h3');title.textContent=report.instance.name+' · '+report.report+(report.partial?' · Partial results':'');host.append(title);
        if(report.report==='charts')host.append(chart(report));
        const table=document.createElement('table');table.className='table';const body=document.createElement('tbody');
        for(const [path,value] of flatten(report)){
            const tr=document.createElement('tr'),th=document.createElement('th'),td=document.createElement('td');
            th.textContent=path;td.textContent=ClientView.displayField(path,value);tr.append(th,td);body.append(tr);
        }
        table.append(body);host.append(table);
    }
    function save(report,format){
        if(!report.formats.includes(format))throw Error('Unsupported report format');
        const name='Trademinator-'+report.instance.id+'-'+report.report;
        const rows=flatten(report);
        if(format==='json')return download(name+'.json','application/json',JSON.stringify(report,null,2));
        if(format==='csv')return download(name+'.csv','text/csv','field,value\r\n'+rows.map(row=>row.map(csv).join(',')).join('\r\n'));
        const displayRows=rows.map(([k,v])=>[k,ClientView.displayField(k,v)]);
        if(format==='text')return download(name+'.txt','text/plain',displayRows.map(([k,v])=>k+': '+v).join('\n'));
        if(format==='png'){
            const canvas=chart(report);canvas.toBlob(blob=>{const a=document.createElement('a'),url=URL.createObjectURL(blob);a.href=url;a.download=name+'.png';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);},'image/png');return;
        }
        const lines=displayRows.flatMap(([k,v])=>(k+': '+v).match(/.{1,96}/gu)||['']);
        const bytes=pdf(lines);
        if(bytes)return download(name+'.pdf','application/pdf',bytes);
        const area=document.createElement('section');area.className='operator-print';
        const pre=document.createElement('pre');pre.textContent=displayRows.map(([k,v])=>k+': '+v).join('\n');area.append(pre);document.body.append(area);
        document.body.classList.add('operator-printing');
        try{window.print();}finally{area.remove();document.body.classList.remove('operator-printing');}
    }
    return {flatten,render,save,chart};
})();
