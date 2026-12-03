const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');
const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const helpers = source.split('\n').filter((line) => /^    const date =/.test(line)).join('\n');
const health = source.slice(source.indexOf('    function sensorState('), source.indexOf('    function renderWaterChemistry()'));
const now = Date.parse('2026-12-02T00:02:00Z');
function status(sensor = {}, overrides = {}) {
    const context = { dashboardAvailable: true, serverClockOffset: 0, snapshot: { recorded_at: '2026-12-02 00:02:00', sensor_settings: { stale_seconds: 120 } }, ...overrides };
    vm.createContext(context);
    vm.runInContext(`${helpers}\n${health}`, context);
    return context.sensorState({ key: 'ph', value: 6, ...sensor }, now);
}
test('freshness expires even if the device still sends heartbeats', () => {
    assert.equal(status({ recorded_at: '2026-12-02 00:00:01' }).fresh, true);
    const stale = status({ recorded_at: '2026-12-02 00:00:00' });
    assert.equal(stale.fresh, false);
    assert.equal(stale.status, 'Stale reading');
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
    assert.equal(status({ value: null, rawVoltage: 2.5, calibrated: true }).status, 'Conversion unavailable');
});
