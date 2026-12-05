const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');
const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const helpers = source.split('\n').filter((line) => /^    const (date|dateLabel) =/.test(line)).join('\n');
const health = source.slice(source.indexOf('    function sensorState('), source.indexOf('    function renderWaterChemistry()'));
const now = Date.parse('2026-12-02T00:02:00Z');
function status(sensor = {}, overrides = {}) {
    const context = { dashboardAvailable: true, serverClockOffset: 0, snapshot: { recorded_at: '2026-12-02 00:02:00', sensor_settings: { stale_seconds: 60 } }, ...overrides };
    vm.createContext(context);
    vm.runInContext(`${helpers}\n${health}`, context);
    return context.sensorState({ key: 'ph', value: 6, ...sensor }, now);
}
test('freshness expires even if the device still sends heartbeats', () => {
    assert.equal(status({ recorded_at: '2026-12-02 00:01:01' }).fresh, true);
    const stale = status({ recorded_at: '2026-12-02 00:01:00' });
    assert.equal(stale.fresh, false);
    assert.equal(stale.status, 'Stale reading');
    assert.equal(stale.ageLabel, '1m ago');
});
test('timestamps display in Manila time and dashboard polling runs every five seconds', () => {
    const context = {};
    vm.createContext(context);
    vm.runInContext(helpers, context);
    assert.match(vm.runInContext('dateLabel("2026-12-04 06:00:00")', context), /14:00:00 PHT/);
    assert.match(source, /timeZone: "Asia\/Manila"/);
    assert.match(source, /setInterval\(\(\) => \{ if \(!document\.hidden\) refresh\(false\); \}, 5000\);/);
    assert.match(source, /Last received:/);
});
test('API disconnection and device disconnection are distinct', () => {
    assert.equal(status({}, { dashboardAvailable: false }).status, 'Connection unavailable');
    const offline = status({}, { snapshot: { recorded_at: '2026-12-02 00:02:00', device: { last_seen_at: '2026-12-02 00:00:00' } } });
    assert.equal(offline.fresh, false);
    assert.equal(offline.status, 'Device offline');
});
test('missing measurements, disabled calibration and conversion failures differ', () => {
    assert.equal(status({ value: null, rawVoltage: null }).status, 'Sensor unavailable');
    assert.equal(status({ value: null, rawVoltage: 0, calibrated: false }).status, 'Not calibrated');
    assert.equal(status({ value: null, rawVoltage: 2.5, calibrated: true }).status, 'pH reading unavailable');
});

test('known calibration remains enabled when the device has no valid pH', () => {
    for (const voltage of [null, 4.6461]) {
        const state = status({ value: null, rawVoltage: voltage, calibrated: true });
        assert.equal(state.status, 'pH reading unavailable');
        assert.match(state.advice, /Calibration is enabled on the device/);
        assert.doesNotMatch(state.advice, /Enter verified|recalibrat|Check the pH conversion/);
    }
    assert.equal(status({ value: 6.86, calibrated: true }).status, 'Reading available');
});
