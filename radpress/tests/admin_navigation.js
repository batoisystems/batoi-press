const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public_html/assets/js/admin-navigation.js'), 'utf8');

function fixture(headings, cells = headings.length) {
    const cell = (textContent, cellIndex) => ({textContent, cellIndex, colSpan: 1, rowSpan: 1, dataset: {}});
    const headers = headings.map(cell);
    const data = Array.from({length: cells}, (_, i) => cell('Value ' + i, i));
    const table = {tHead: {rows: [{cells: headers}]}, tBodies: [{rows: [{cells: data}]}]};
    return {headers, data, classList: new Set(), querySelector: () => table, closest: () => null};
}

const users = fixture([' Username ', 'Role', 'Actions']);
const missing = fixture(['Name', 'Status'], 1);
const unnamed = fixture(['Name', '']);
const merged = fixture(['Name', 'Date']);
merged.headers[0].colSpan = 2;
const grouped = fixture(['Name', 'Date']);
grouped.data[0].rowSpan = 2;
const editor = fixture(['Name', 'Status']);
editor.closest = () => ({});
const unchanged = [missing, unnamed, merged, grouped, editor];
const document = {querySelector: () => null, getElementById: () => null, querySelectorAll: () => [users, ...unchanged]};
vm.runInNewContext(source, {document});
assert(users.classList.has('bp-labelled-table'));
assert.deepEqual(users.data.map(cell => cell.dataset.bpColumn), ['Username', 'Role', 'Actions']);
for (const wrapper of unchanged) {
    assert.equal(wrapper.classList.size, 0);
    assert(wrapper.data.every(cell => !cell.dataset.bpColumn));
}
console.log('Responsive admin table checks passed');
