const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const chart = source.slice(source.indexOf('    function renderChart()'), source.indexOf('    async function refresh('));

function render(readings) {
    const elements = {};
    const context = {
        snapshot: { sensors: [{ key: 'ph', name: 'pH', unit: '', decimals: 1, min: 0, max: 14, low: 5, high: 7 }] },
        selectedSensor: 'ph',
        rows: readings.map((ph, i) => ({ ph, recorded_at: `2026-12-01 00:00:${String(i * 10).padStart(2, '0')}` })),
        $: (selector) => elements[selector] ??= {},
        escapeHtml: (value) => String(value),
        dateLabel: (value) => value,
    };
    context.recentRows = context.rows;
    context.historyBucketSeconds = 0;
    vm.createContext(context);
    const helpers = source.split('\n').filter((line) => /^    const (number|date) =/.test(line)).join('\n');
    vm.runInContext(`${helpers}\n${chart}\nrenderChart();`, context);
    return elements;
}

test('missing readings show an empty chart and unavailable table cells', () => {
    const elements = render([null, null]);
    assert.match(elements['#chart'].innerHTML, /No readings/);
    assert.doesNotMatch(elements['#chart'].innerHTML, /<circle/);
    assert.match(elements['#history-rows'].innerHTML, /--/);
});

test('missing readings interrupt the line without plotting false zeroes', () => {
    const html = render([6, null, 7])['#chart'].innerHTML;
    assert.equal((html.match(/<circle/g) || []).length, 2);
    const path = html.match(/<path d="([^"]*)"/)[1];
    assert.equal((path.match(/M/g) || []).length, 2);
    assert.doesNotMatch(path, /L|NaN/);
});

test('zero and consecutive valid readings are plotted normally', () => {
    const html = render([0, 6])['#chart'].innerHTML;
    assert.equal((html.match(/<circle/g) || []).length, 2);
    assert.match(html.match(/<path d="([^"]*)"/)[1], /L/);
});

function renderGauge(value, rawVoltage, overrides = {}) {
    const element = {};
    const context = {
        dashboardAvailable: true, serverClockOffset: 0,
        snapshot: { recorded_at: new Date().toISOString().slice(0, 19).replace('T', ' '), sensors: [{ key: 'tds', name: 'TDS', unit: 'ppm', decimals: 0, min: 0, max: 1500, low: 560, high: 840, minDay: null, maxDay: null, value, rawVoltage, ...overrides }] },
        $: () => element,
        escapeHtml: (text) => String(text),
    };
    vm.createContext(context);
    const helper = source.split('\n').filter((line) => /^    const (number|date|dateLabel) =/.test(line)).join('\n');
    const health = source.slice(source.indexOf('    function sensorState('), source.indexOf('    function renderWaterChemistry()'));
    const gauges = source.slice(source.indexOf('    function renderGauges()'), source.indexOf('    function renderDevices()'));
    vm.runInContext(`${helper}\n${health}\n${gauges}\nrenderGauges();`, context);
    return element.innerHTML;
}

test('uncalibrated sensor shows measured volts without ppm thresholds', () => {
    const html = renderGauge(null, 1.23);
    assert.match(html, /1\.23<small> V/);
    assert.match(html, /Conversion unavailable/);
    assert.doesNotMatch(html, /Ideal|In range|Too low|Too high|24h min/);
});

test('raw zero displays as a detected voltage and absent signals remain unknown', () => {
    assert.match(renderGauge(null, 0), /0\.00<small> V/);
    assert.match(renderGauge(null, null), /Sensor unavailable/);
});

test('calibrated sensor keeps ppm and shows raw voltage separately', () => {
    const html = renderGauge(700, 1.23);
    assert.match(html, /700<small> ppm/);
    assert.match(html, /Raw signal: 1\.23 V/);
    assert.match(html, /In range/);
});


test('stale values keep their last measurement but lose in-range status', () => {
    const html = renderGauge(700, 1.23, { recorded_at: '2020-01-01 00:00:00' });
    assert.match(html, /700<small> ppm/);
    assert.match(html, /Stale reading/);
    assert.doesNotMatch(html, /In range/);
});

test('explicit disabled calibration differs from unavailable conversion', () => {
    assert.match(renderGauge(null, 1.23, { calibrated: false }), /Not calibrated/);
    assert.match(renderGauge(null, 1.23, { calibrated: true }), /Conversion unavailable/);
});
