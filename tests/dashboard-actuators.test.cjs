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

function commandFeedback(overrides = {}, banner = 'Command queued; waiting for the device.') {
    const item = { ...fixture, command_id: '24', command_status: 'pending', ...overrides };
    const box = { textContent: banner };
    const messages = [];
    const context = {
        queuedCommand: { actuatorId: 1, id: 24, message: 'Command queued; waiting for the device.' },
        snapshot: { actuators: [item] },
        $: () => box,
        message: (text, error = false) => { box.textContent = text; messages.push({ text, error }); },
    };
    vm.createContext(context);
    vm.runInContext(source.slice(source.indexOf('    function updateCommandFeedback()'), source.indexOf('    async function refresh(')), context);
    return { context, item, box, messages };
}

test('queued banner changes only when the submitted command is acknowledged', () => {
    const { context, item, messages, box } = commandFeedback({ command_id: '23', command_status: 'acknowledged', name: 'Cooling fan' });
    context.updateCommandFeedback();
    assert.equal(messages.length, 0, 'An older dashboard response must not confirm the new command.');
    item.command_id = '24';
    item.command_status = 'pending';
    context.updateCommandFeedback();
    assert.equal(messages.length, 0);
    item.command_status = 'acknowledged';
    context.updateCommandFeedback();
    assert.equal(box.textContent, 'Device confirmed the command. Cooling fan: Manual mode, reported output OFF.');
    assert.equal(context.queuedCommand, null);
    context.updateCommandFeedback();
    assert.equal(messages.length, 1);
});

test('expired commands replace the queued banner with a connection error', () => {
    const { context, messages } = commandFeedback({ command_status: 'expired' });
    context.updateCommandFeedback();
    assert.equal(messages[0].error, true);
    assert.match(messages[0].text, /did not confirm.*expired/);
    assert.equal(context.queuedCommand, null);
});

test('command confirmation preserves a newer unrelated message', () => {
    const { context, messages, box } = commandFeedback({ command_status: 'acknowledged' }, 'Report unavailable.');
    context.updateCommandFeedback();
    assert.equal(messages.length, 0);
    assert.equal(box.textContent, 'Report unavailable.');
    assert.equal(context.queuedCommand, null);
});

test('a later command clears the stale queued banner without claiming confirmation', () => {
    const { context, box } = commandFeedback({ command_id: '25', command_status: 'acknowledged' });
    context.updateCommandFeedback();
    assert.equal(box.textContent, '');
    assert.equal(context.queuedCommand, null);
});

test('pending command polling runs every second even before the queued command appears in a snapshot', () => {
    const intervals = [];
    let refreshes = 0;
    const context = {
        document: { hidden: false }, queuedCommand: { id: 24 }, snapshot: { actuators: [] },
        setInterval: (callback, milliseconds) => intervals.push({ callback, milliseconds }),
        refresh: () => refreshes++, updateActuatorControls() {},
        actuatorControl: (item) => ({ pending: item.command_status === 'pending' }),
    };
    vm.createContext(context);
    vm.runInContext(source.slice(source.indexOf('    setInterval('), source.lastIndexOf('})();')), context);
    intervals.filter((timer) => timer.milliseconds === 1000).forEach((timer) => timer.callback());
    assert.equal(refreshes, 1);
    context.queuedCommand = null;
    intervals.filter((timer) => timer.milliseconds === 1000).forEach((timer) => timer.callback());
    assert.equal(refreshes, 1, 'An idle dashboard should use its normal polling interval.');
    context.queuedCommand = { id: 24 };
    context.document.hidden = true;
    intervals.forEach((timer) => timer.callback());
    assert.equal(refreshes, 1, 'A hidden dashboard should not poll.');
});
