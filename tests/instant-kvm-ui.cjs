const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
function fixture(responses = [{ok: true, status: 200, json: async () => ({JavascriptUrl: 'https://kvmproxy-ny1.reliablesite.net/embed/v1/kvm.js?token=fixture%2Btoken&x=1'})}]) {
    assert.ok(fs.existsSync(path.join(__dirname, '../views/instant-kvm.blade.php')), 'Dedicated console template missing');
    const html = execFileSync('php', [path.join(__dirname, 'render-instant-kvm.php')], {encoding:'utf8'});
    const script = html.match(/<script>([\s\S]*?)<\/script>/)[1];
    const elements = Object.fromEntries(['instant-kvm', 'kvm-status', 'kvm-message', 'kvm-retry', 'kvm-reopen'].map(id => [id, {hidden: false, disabled: false, textContent: '', dataset: {}, addEventListener(event, fn) { this[event] = fn; }}]));
    const calls = [], scripts = [];
    let reloads = 0;
    const context = {URL, AbortSignal, setTimeout, clearTimeout,
        document: {getElementById: id => elements[id], createElement: () => ({dataset:{}}), body: {appendChild: s => scripts.push(s)}},
        fetch: async (url, options) => { calls.push({url, options}); const result = responses.shift(); if (result instanceof Error) throw result; return result; },
        location: {reload() { reloads++; }},
    };
    vm.runInNewContext(script, context);
    return {calls, scripts, elements, html, get reloads() { return reloads; }};
}
const settle = () => new Promise(resolve => setImmediate(resolve));
test('pre-mount failures require manual retry, never auto-loop', async () => {
    for (const failure of [new Error('secret failure'), {ok:false, status:502, json:async()=>({error:'SECRET'})}, {ok:true, status:200, json:async()=>({JavascriptUrl:'https://evil.test/a?token=secret'})}]) {
        const f = fixture([failure, {ok:true, status:200, json:async()=>({JavascriptUrl:'https://kvmproxy-ny1.reliablesite.net/a?token=fresh'})}]);
        await settle();
        assert.equal(f.calls.length, 1); assert.equal(f.scripts.length, 0);
        assert.equal(f.elements['kvm-retry'].hidden, false);
        assert.ok(!f.elements['kvm-message'].textContent.includes('SECRET'));
        await f.elements['kvm-retry'].click(); await settle();
        assert.equal(f.calls.length, 2); assert.equal(f.scripts.length, 1);
    }
});
test('script load failure offers fresh page, never remounts existing page', async () => {
    const f = fixture(); await settle();
    assert.equal(typeof f.scripts[0].onerror, 'function', 'script error handling missing');
    f.scripts[0].onerror();
    assert.equal(f.elements['kvm-status'].hidden, false);
    assert.equal(f.elements['kvm-reopen'].hidden, false);
    assert.equal(f.elements['kvm-retry'].hidden, true);
    await f.elements['kvm-retry'].click(); await settle();
    assert.equal(f.calls.length, 1); assert.equal(f.scripts.length, 1);
});

test('fresh-launch control navigates to a fresh page', async () => {
    const f = fixture(); await settle(); f.scripts[0].onerror();
    assert.equal(typeof f.elements['kvm-reopen'].click, 'function', 'Fresh launch control has no handler');
    f.elements['kvm-reopen'].click(); assert.equal(f.reloads, 1);
});

test('dedicated console posts once then mounts exact provider URL into viewport target', async () => {
    const f = fixture(); await settle();
    assert.equal(f.calls.length, 1);
    assert.equal(f.calls[0].options.method, 'POST');
    assert.equal(f.calls[0].options.cache, 'no-store');
    assert.equal(f.calls[0].options.credentials, 'same-origin');
    assert.equal(f.calls[0].options.headers['X-CSRF-TOKEN'], 'synthetic-csrf');
    assert.equal(f.scripts.length, 1);
    assert.equal(f.scripts[0].src, 'https://kvmproxy-ny1.reliablesite.net/embed/v1/kvm.js?token=fixture%2Btoken&x=1');
    assert.equal(f.scripts[0].dataset.target, 'instant-kvm');
    assert.equal(f.scripts[0].referrerPolicy, 'no-referrer');
    f.scripts[0].onload();
    assert.equal(f.elements['kvm-status'].hidden, true);
    await f.elements['kvm-retry'].click(); await settle();
    assert.equal(f.calls.length, 1); assert.equal(f.scripts.length, 1);
});
