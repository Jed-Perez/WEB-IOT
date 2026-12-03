const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');
const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const controls = source.slice(source.indexOf('    function actuatorControl('), source.indexOf('    function renderActuators()'));
const now = Date.parse('2026-12-01T07:00:00Z');
const fixture = { id: '1', mode: 'manual', reported_on: '0', reported_at: '2026-12-01 07:00:00', cooldown_until: '2026-12-01 07:00:15', command_status: 'acknowledged' };

function setup(overrides = {}) {
    const requests = new Set();
    const button = { disabled: true, title: '' };
    const hint = { textContent: '' };
    const item = { ...fixture, ...overrides };
    const context = {
        actuatorRequests: requests, dashboardAvailable: true,
        snapshot: { actuators: [item] },
        date: (value) => value ? new Date(value.replace(' ', 'T') + 'Z') : null,
        $: (selector) => selector.includes('data-toggle') ? button : hint,
        Date: class extends Date { static now() { return now; } },
    };
    vm.createContext(context);
    vm.runInContext(controls, context);
    return { context, item, button, hint, requests };
}

test('cooldown shows a countdown and enables ON exactly when it expires', () => {
    const { context, item } = setup();
    assert.equal(context.actuatorControl(item, now).reason, 'Ready to turn on in 15s');
    assert.equal(context.actuatorControl(item, now + 14000).disabled, true);
    assert.equal(context.actuatorControl(item, now + 15000).disabled, false);
    assert.equal(context.actuatorControl(item, now + 15000).reason, 'Click to turn ON');
});

test('OFF remains available while the fan is on even if cooldown time is in the future', () => {
    const { context, item } = setup({ reported_on: '1' });
    assert.equal(context.actuatorControl(item, now).disabled, false);
    assert.equal(context.actuatorControl(item, now).reason, 'Click to turn OFF');
});

test('pending commands block duplicates until acknowledgment or expiry', () => {
    const { context, item } = setup({ command_status: 'pending', command_expires_at: '2026-12-01 07:01:00' });
    assert.equal(context.actuatorControl(item, now + 20000).disabled, true);
    assert.equal(context.actuatorControl(item, now + 60000).disabled, false);
    item.command_status = 'acknowledged';
    assert.equal(context.actuatorControl(item, now + 20000).disabled, false);
});

test('timer updates the existing switch without replacing it or enabling requests in flight', () => {
    const { context, button, hint, requests } = setup({ cooldown_until: null });
    context.updateActuatorControls();
    assert.equal(button.disabled, false);
    assert.equal(hint.textContent, 'Click to turn ON');
    requests.add(1);
    context.updateActuatorControls();
    assert.equal(button.disabled, true);
    assert.equal(hint.textContent, 'Sending command…');
});

test('automatic, stale and disconnected states do not enable manual switching', () => {
    const { context, item } = setup({ cooldown_until: null });
    item.mode = 'auto';
    assert.equal(context.actuatorControl(item, now).disabled, true);
    item.mode = 'manual';
    assert.equal(context.actuatorControl(item, now + 120000).disabled, true);
    context.dashboardAvailable = false;
    assert.equal(context.actuatorControl(item, now).disabled, true);
    assert.equal(context.actuatorControl(item, now).reason, 'Dashboard connection unavailable.');
});
