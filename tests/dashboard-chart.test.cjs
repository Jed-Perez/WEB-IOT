const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const chart = source.slice(source.indexOf('    function renderChart()'), source.indexOf('    async function refresh('));

function setupChart(readings, options = {}) {
    const elements = {};
    const context = {
        snapshot: { sensors: [{ key: 'ph', name: 'pH', unit: '', decimals: 1, min: 0, max: 14, low: 5, high: 7 }] },
        selectedSensor: 'ph',
        rows: readings.map((ph, i) => ({ recorded_at: `2026-12-01 00:00:${String(i * 10).padStart(2, '0')}`, ...(ph !== null && typeof ph === 'object' ? ph : { ph }) })),
        chartPoints: [], inspectedTime: null, chartPinned: false,
        $: (selector) => elements[selector] ??= { checked: selector === '#chart-target', attributes: {}, setAttribute(name, value) { this.attributes[name] = value; } },
        escapeHtml: (value) => String(value),
        dateLabel: (value) => value,
        ...options,
    };
    context.recentRows = context.rows;
    context.historyBucketSeconds = 0;
    vm.createContext(context);
    const helpers = source.split('\n').filter((line) => /^    const (number|date) =/.test(line)).join('\n');
    vm.runInContext(`${helpers}\n${chart}\nrenderChart();`, context);
    return { elements, context };
}

function render(readings) {
    return setupChart(readings).elements;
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

test('range summary weights interval averages by actual sensor sample counts', () => {
    const { elements } = setupChart([{ ph: 4, ph_count: 3, ph_min: 2, ph_max: 5 }, { ph: 8, ph_count: 1, ph_min: 7, ph_max: 9 }, null]);
    const summary = elements['#trend-summary'].innerHTML;
    assert.match(summary, /Average<\/span><strong>5\.0/);
    assert.match(summary, /Lowest<\/span><strong>2\.0/);
    assert.match(summary, /Highest<\/span><strong>9\.0/);
    assert.match(summary, /Sensor samples<\/span><strong>4/);
});

test('scrubbing inspects only valid points and exposes accessible values including zero', () => {
    const { elements, context } = setupChart([0, null, 7]);
    assert.equal(elements['#chart-scrubber'].max, '1');
    context.chartPinned = true;
    context.inspectPoint(0);
    assert.match(elements['#chart-inspection'].innerHTML, /Pinned/);
    assert.match(elements['#chart-inspection'].innerHTML, /0\.0 pH/);
    assert.match(elements['#chart-scrubber'].attributes['aria-valuetext'], /Below target/);
    assert.equal(elements['#chart-unpin'].disabled, false);
});

test('pinned sample survives refresh and clears when it leaves the selected range', () => {
    const { elements, context } = setupChart([5, 6, 7]);
    context.chartPinned = true;
    context.inspectPoint(1);
    context.rows.push({ recorded_at: '2026-12-01 00:00:30', ph: 8 });
    context.renderChart();
    assert.equal(elements['#chart-scrubber'].value, '1');
    assert.match(elements['#chart-inspection'].innerHTML, /Pinned/);
    context.rows = context.rows.slice(2);
    context.renderChart();
    assert.equal(context.chartPinned, false);
    assert.match(elements['#chart-inspection'].innerHTML, /8\.0 pH/);
});

test('empty refresh clears inspection and disables its controls', () => {
    const { elements, context } = setupChart([5, 6]);
    context.chartPinned = true;
    context.rows = [];
    context.renderChart();
    assert.equal(elements['#chart-scrubber'].disabled, true);
    assert.equal(elements['#chart-unpin'].disabled, true);
    assert.match(elements['#chart-inspection'].textContent, /No samples/);
    assert.equal(context.chartPoints.length, 0);
});

test('unpinned inspection follows the newest sample on live refresh', () => {
    const { elements, context } = setupChart([5, 6]);
    context.inspectPoint(0);
    context.rows.push({ recorded_at: '2026-12-01 00:00:30', ph: 7 });
    context.renderChart();
    assert.equal(elements['#chart-scrubber'].value, '2');
    assert.match(elements['#chart-inspection'].innerHTML, /7\.0 pH/);
    assert.equal(context.chartPinned, false);
});

test('target visibility and focused scale work for flat readings without invalid coordinates', () => {
    const { elements, context } = setupChart([6, 6, 6]);
    assert.match(elements['#chart'].innerHTML, /Growing target 5–7/);
    elements['#chart-target'].checked = false;
    elements['#chart-autoscale'].checked = true;
    context.renderChart();
    assert.doesNotMatch(elements['#chart'].innerHTML, /Growing target|NaN|Infinity/);
    assert.match(elements['#chart'].innerHTML, /6\.1/);
    assert.match(elements['#chart'].innerHTML, /5\.9/);
});

function renderGauge(value, rawVoltage, overrides = {}) {
    const element = {};
    const key = overrides.key || 'water_temperature';
    const context = {
        config: { isAdmin: true },
        dashboardAvailable: true, serverClockOffset: 0,
        snapshot: { recorded_at: new Date().toISOString().slice(0, 19).replace('T', ' '), sensors: [{
            key, name: key === 'ph' ? 'pH' : 'Water temperature', unit: key === 'ph' ? '' : '°C',
            decimals: key === 'ph' ? 2 : 1, min: key === 'ph' ? 0 : 0, max: key === 'ph' ? 14 : 50,
            low: key === 'ph' ? 5.5 : 18, high: key === 'ph' ? 6.5 : 24,
            minDay: null, maxDay: null, value, rawVoltage, ...overrides,
        }] },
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

test('water temperature gauge displays measurements and configured range', () => {
    const html = renderGauge(22.5, null);
    assert.match(html, /22\.5<small> °C/);
    assert.match(html, /In range/);
    assert.doesNotMatch(html, /TDS|ppm/);
});

test('water temperature zero is a reading and missing data remains unknown', () => {
    assert.match(renderGauge(0, null), /0\.0<small> °C/);
    assert.match(renderGauge(null, null), /Sensor unavailable/);
});

test('stale water temperature keeps its last value but loses in-range status', () => {
    const html = renderGauge(22.5, null, { recorded_at: '2020-01-01 00:00:00' });
    assert.match(html, /22\.5<small> °C/);
    assert.match(html, /Stale reading/);
    assert.doesNotMatch(html, /In range/);
});

test('pH gauge displays device pH and keeps original voltage separate', () => {
    const options = { key: 'ph', name: 'pH', unit: '', decimals: 2, calibrated: true,
        calibration: { calibrated: true, slope: -5.909091, offset: 21.966591, voltage_divider: 2 } };
    const valid = renderGauge(6.86, 2.5565, options);
    assert.match(valid, /6\.86<small> pH/);
    assert.match(valid, /Calibration: Applied by device/);
    assert.match(valid, /Slope -5\.909091; offset 21\.966591; voltage divider 2/);
    const missing = renderGauge(null, 4.6461, options);
    assert.match(missing, /--<small> pH/);
    assert.match(missing, /Original pH voltage \(after divider correction\): 4\.6461 V/);
    assert.match(missing, /pH reading unavailable/);
    assert.doesNotMatch(missing, /4\.65<small>|Not calibrated|Not recorded|Enter verified/);
});
