import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
const source = readFileSync(new URL('../../m6/web/app.js', import.meta.url), 'utf8');
const elements = {
    'disclosure-warning': {hidden: true},
    'disclosure-profile': {removeAttribute(name) {delete this[name];}}
};
const context = vm.createContext({URL, el: id => elements[id]});
vm.runInContext(source.slice(source.indexOf('function updateDisclosureWarning(data)'), source.indexOf('async function refreshCredits()')), context);
const update = data => context.updateDisclosureWarning(data);
update({checked_at: '2026-12-31', live_disclosures_current: false, profile_url: 'https://server.example/settings/profile#disclosures'});
assert.equal(elements['disclosure-warning'].hidden, false);
assert.equal(elements['disclosure-profile'].href, 'https://server.example/settings/profile#disclosures');
update({checked_at: '2026-12-31', live_disclosures_current: true});
assert.equal(elements['disclosure-warning'].hidden, true);
for (const profile_url of ['javascript:alert(1)', 'https://user:password@server.example/', 'invalid']) {
    update({checked_at: '2026-12-31', live_disclosures_current: false, profile_url});
    assert.equal(elements['disclosure-warning'].hidden, false);
    assert.equal(elements['disclosure-profile'].href, undefined);
}
update({});
assert.equal(elements['disclosure-warning'].hidden, true);
console.log('PASS: pending, accepted, unknown and unsafe profile links');
