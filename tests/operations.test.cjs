const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/js/operations.js', 'utf8');
const section = source.slice(source.indexOf('    let operationsBusy'), source.indexOf('    const manilaDate'));
const state = () => ({ email: { configured: true, enabled: true, recipient_count: 1, recipient_source: 'Active administrators' }, backup: { writable: true, count: 0, keep: 14, files: [] }, runs: [], deliveries: [] });
function setup(api) {
    const elements = new Map();
    function $(key) {
        if (!elements.has(key)) elements.set(key, { disabled: false, dataset: {}, listeners: {}, attributes: {}, classes: new Set(),
            addEventListener(name, callback) { this.listeners[name] = callback; },
            setAttribute(name, value) { this.attributes[name] = value; },
            classList: { toggle(name, on) { if (on) $(key).classes.add(name); else $(key).classes.delete(name); } },
        });
        return elements.get(key);
    }
    const buttons = ['smtp', 'test-email', 'notifications', 'backup'].map((job) => {
        const button = $(job); button.dataset.operation = job; return button;
    });
    const context = { $, api, document: { querySelectorAll: () => buttons }, window: { greenPulseMessage() {} } };
    vm.createContext(context);
    const helpers = source.split('\n').filter((line) => /^    const (escape|date|run) =/.test(line)).join('\n');
    vm.runInContext(`${helpers}\n${section}`, context);
    return { $, context, click: (job) => $('#operations-panel').listeners.click({ target: { closest: () => $(job) } }) };
}
test('operations disables actions whose prerequisites are missing', async () => {
    const data = state(); data.email.configured = false; data.backup.writable = false;
    const { $, context } = setup(async () => data);
    await context.window.greenPulseOperations();
    for (const job of ['smtp', 'test-email', 'notifications', 'backup']) assert.equal($(job).disabled, true);
    assert.match($('#email-readiness').textContent, /incomplete/);
    assert.equal($('#refresh-operations').disabled, false);
});
test('in-flight actions block duplicate requests and refresh status on completion', async () => {
    let finish, posts = 0, loads = 0;
    const { $, context, click } = setup(async (path) => {
        if (path === 'operations') { loads++; return state(); }
        posts++; return new Promise((resolve) => { finish = resolve; });
    });
    await context.window.greenPulseOperations();
    const pending = click('backup');
    assert.equal($('backup').disabled, true);
    await click('backup');
    assert.equal(posts, 1);
    finish({ status: 'ok', detail: 'Backup restored and verified.' });
    await pending;
    assert.equal(loads, 2);
    assert.equal($('backup').disabled, false);
    assert.match($('#operations-feedback').textContent, /verified/);
    assert.equal($('#operations-panel').attributes['aria-busy'], 'false');
});
test('SMTP failures remain visible rather than being reported as success', async () => {
    const { $, context, click } = setup(async (path) => path === 'operations' ? state() : { status: 'failed', detail: 'SMTP authentication failed.' });
    await context.window.greenPulseOperations(); await click('smtp');
    assert.equal($('#operations-feedback').classes.has('err'), true);
    assert.match($('#operations-feedback').textContent, /authentication failed/);
});
test('failed requests warn about uncertain completion and allow a status refresh', async () => {
    const { $, context, click } = setup(async (path) => { if (path === 'operations') return state(); throw new Error('Network unavailable'); });
    await context.window.greenPulseOperations(); await click('notifications');
    assert.match($('#operations-feedback').textContent, /Refresh status before retrying/);
    assert.equal($('#refresh-operations').disabled, false);
});
test('status outages disable actions until current readiness can be loaded', async () => {
    const { $, context } = setup(async () => { throw new Error('Database unavailable'); });
    await context.window.greenPulseOperations();
    assert.equal($('backup').disabled, true);
    assert.equal($('smtp').disabled, true);
    assert.match($('#operations-feedback').textContent, /Could not load current status/);
});
