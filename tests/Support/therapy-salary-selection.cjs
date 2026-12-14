const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
for (const group of ['clinic', 'israel-partner']) {
    const control = JSON.parse(fs.readFileSync(`storage/framework/testing/payroll-selection/therapy-select-all-${group}.json`, 'utf8'));
    const state = vm.runInNewContext(`(${control.data})`, {$wire: {$entangle: () => ({live: []})}});
    const context = {...state, $event: {target: {checked: true}}};
    vm.runInNewContext(control.change, context);
    assert.deepEqual(Array.from(context.selected), Array.from(state.ids));
    assert.equal(context.selected.length, 2);
    context.$event.target.checked = false;
    vm.runInNewContext(control.change, context);
    assert.equal(context.selected.length, 0);
    console.log(`PASS: ${group} rendered select-all and deselect-all controls`);
}
