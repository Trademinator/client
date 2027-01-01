import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const window={};
vm.runInNewContext(readFileSync('m6/web/capital-allocation.js','utf8'),{window,console});
const groups=window.CapitalAllocationView.weights([
    {key:'ATOM/USD',profit:'20',cost:'100'},
    {key:'ADA/USD',profit:'-5',cost:'100'},
    {key:'AVAX/USD',profit:'10',cost:'100'}
],['ATOM/USD','ADA/USD','AVAX/USD']);
assert.equal(groups.length,1);
assert.equal(groups[0].quote,'USD');
const rows=new Map(groups[0].rows.map(r=>[r.symbol,r]));
assert.equal(rows.get('ADA/USD').status,'Minimum trade only');
assert.equal(rows.get('ADA/USD').surplusShare,0);
assert(rows.get('ATOM/USD').surplusShare>rows.get('AVAX/USD').surplusShare);
const split=window.CapitalAllocationView.weights([
    {key:'ATOM/USD',profit:'2',cost:'10'}, {key:'ATOM/CAD',profit:'5',cost:'10'}
],['ATOM/USD','ATOM/CAD']);
assert.equal(split.length,2);
assert.equal(window.CapitalAllocationView.weights([],['ATOM/USD','ADA/USD'])[0].rows[0].status,'Equal until history');
console.log('Capital allocation browser comparison: PASS');
