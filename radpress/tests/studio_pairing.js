const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const app = fs.readFileSync(require('node:path').join(__dirname, '../../public_html/assets/js/app.js'), 'utf8');
const code = app.slice(app.lastIndexOf("document.addEventListener('DOMContentLoaded'", app.indexOf('[data-bp-studio-refresh]')));
const origin = 'https://example.org';
const href = origin + '/press/admin/connections';

async function simulate(link, statuses, editing = false) {
    const events = {}, timers = [], visits = [], calls = [];
    const document = {querySelector: () => link, addEventListener: (key, fn) => { events[key] = fn; }};
    const window = {fetch: true, setTimeout: (fn, ms) => { assert.equal(ms, 3000); timers.push(fn); }};
    const location = {origin, replace: target => visits.push(target)};
    const fetch = async (url, options) => {
        calls.push([url, options.cache, options.credentials, options.redirect, options.headers['X-Press-Studio-Status']]);
        const status = statuses.shift();
        if (!status) throw Error('Offline');
        return {ok: true, json: async () => ({status})};
    };
    vm.runInNewContext(code, {document, window, location, URL, fetch});
    events.DOMContentLoaded();
    if (editing) events.input();
    while (timers.length && statuses.length) await timers.shift()();
    return {calls, visits};
}

(async () => {
    const poll = [href, 'no-store', 'same-origin', 'error', '1'];
    const idle = {calls: [], visits: []};
    assert.deepEqual(await simulate(null, ['Connected']), idle);
    assert.deepEqual(await simulate({href: 'https://other.example/'}, ['Connected']), idle);
    assert.deepEqual(await simulate({href}, ['Connected'], true), idle);
    assert.deepEqual(await simulate({href}, [null, 'Connecting', 'Connected']), {calls: [poll, poll, poll], visits: [href]});
    assert.deepEqual(await simulate({href}, ['Expired']), {calls: [poll], visits: [href]});
    console.log('Studio status polling checks passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
