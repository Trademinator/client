import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const source=name=>readFileSync(new URL('../../m6/web/'+name,import.meta.url),'utf8');
function environment() {
    const downloads=[];
    const element=tag=>({tag,children:[],textContent:'',append(...items){this.children.push(...items);},
        replaceChildren(...items){this.children=items;},click(){},remove(){}});
    const context={window:{},document:{createElement:element,body:element('body')},
        Blob:class {constructor(parts,options){this.parts=parts;this.options=options;}},
        URL:{createObjectURL(blob){downloads.push(blob);return 'blob:fixture';},revokeObjectURL(){}},setTimeout(){}};
    vm.createContext(context);
    vm.runInContext(source('presentation.js'),context);
    context.ClientView=context.window.ClientView;
    vm.runInContext(source('sales.js'),context);
    vm.runInContext(source('report-export.js'),context);
    return {context,downloads,element,...context.window};
}
test('exact amounts keep every significant digit and normalize zero',()=>{
    const {ClientView}=environment();
    for(const [value,expected] of [
        ['21136.00000000000000000000','21136'],['1.230000','1.23'],['1000','1000'],
        ['900719925474099312345.123456789012345678900','900719925474099312345.1234567890123456789'],
        ['0.00000000000000000001','0.00000000000000000001'],['-0.000','0'],['000.000','0'],
        [0,'0'],[-0,'0'],['-12.3400','-12.34'],['2.00%','2%'],['0.00%','0%'],
        ['1.2300e-8','0.0000000123'],['1e21','1000000000000000000000'],
        [null,'—'],['','—'],[Infinity,'—'],[NaN,'—'],['—','—'],['not a number','not a number']
    ])assert.equal(ClientView.decimal(value),expected);
});
test('percentage display retains existing rounding without padding',()=>{
    const {ClientView}=environment();
    assert.equal(ClientView.percent('25.000'),'25%');
    assert.equal(ClientView.percent(-0.0001),'0%');
    assert.equal(ClientView.percent(1.23456,3),'1.235%');
    assert.equal(ClientView.percent(null),'—');
});
test('bubble formatter uses the shared exact formatter',()=>{
    const {ClientView,SaleMatches}=environment();
    for(const value of ['1.2300','-0.00','0.00000000000000000001'])
        assert.equal(SaleMatches.trimDecimal(value),ClientView.decimal(value));
});
test('report display formats amounts and leaves identifiers untouched',()=>{
    const {ClientView}=environment();
    assert.equal(ClientView.displayField('data.orders.0.quantity','1.2000'),'1.2');
    assert.equal(ClientView.displayField('data.period.summary.tradingFeeCharges','1.2000'),'1.2');
    assert.equal(ClientView.displayField('data.candles.0.4','1.2000'),'1.2');
    assert.equal(ClientView.displayField('data.candles.0.0','1700000000000'),'1700000000000');
    for(const key of ['id','account','symbol','simulation','model_id','version','label','at'])
        assert.equal(ClientView.displayField('data.'+key,'001.000'),'001.000');
});
const report=()=>Object.freeze({instance:Object.freeze({id:'001.000',name:'Fixture'}),report:'wallets',
    formats:Object.freeze(['json','csv','text']),data:Object.freeze({quantity:'21136.00000000000000000000',id:'001.000',profit:'-0.000'})});
test('raw JSON and CSV exports preserve source precision and source objects',()=>{
    const {ReportExport,downloads}=environment(),value=report(),before=JSON.stringify(value);
    ReportExport.save(value,'json');ReportExport.save(value,'csv');
    assert.deepEqual(JSON.parse(downloads[0].parts.join('')),JSON.parse(before));
    assert.match(downloads[1].parts.join(''),/21136\.00000000000000000000/);
    assert.equal(JSON.stringify(value),before);
});
test('human report views and text exports trim only display values',()=>{
    const {ReportExport,downloads,element}=environment(),value=report(),host=element('section');
    ReportExport.render(host,value);
    const text=node=>String(node.textContent??'')+node.children.map(text).join('|');
    const displayed=text(host);
    assert.match(displayed,/21136/);assert.doesNotMatch(displayed,/21136\.000/);assert.match(displayed,/001\.000/);
    ReportExport.save(value,'text');
    assert.match(downloads[0].parts.join(''),/data.quantity: 21136\n/);
    assert.match(downloads[0].parts.join(''),/data.profit: 0/);
    assert.equal(value.data.quantity,'21136.00000000000000000000');
});
