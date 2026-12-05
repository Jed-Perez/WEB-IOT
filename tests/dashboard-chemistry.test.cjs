const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const renderer = source.slice(source.indexOf('    function sensorState('), source.indexOf('    function renderGauges()'));
const helper = source.split('\n').filter((line) => /^    const (number|date|dateLabel) =/.test(line)).join('\n');

function render(ph, waterTemperature, phVoltage = null) {
    const element = {};
    const context = {
        config: { isAdmin: true },
        dashboardAvailable: true, serverClockOffset: 0, escapeHtml: (text) => String(text),
        snapshot: {
            recorded_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
            sensors: [
                { key: 'ph', value: ph, rawVoltage: phVoltage, low: 5.5, high: 6.5, decimals: 2, unit: '' },
                { key: 'water_temperature', value: waterTemperature, low: 18, high: 24, decimals: 1, unit: '°C' },
            ],
        },
        $: () => element,
    };
    vm.createContext(context);
    vm.runInContext(`${helper}\n${renderer}\nrenderWaterChemistry();`, context);
    return element.innerHTML.split('</article></div>');
}

test('water monitoring replaces TDS with a water temperature card', () => {
    const cards = render(6, 26.75).join('');
    assert.match(cards, /6\.00 <small>pH/);
    assert.match(cards, /Water temperature/);
    assert.match(cards, /26\.8 <small>°C/);
    assert.match(cards, /Above growing target/);
    assert.doesNotMatch(cards, /TDS|ppm|chemistry-tds/);
});

test('pH acidity is independent from the crop target', () => {
    const [ph] = render(6, 22.5);
    assert.match(ph, />Acidic</);
    assert.match(ph, /Within growing target/);
    assert.match(ph, /6\.00 <small>pH/);
    assert.match(ph, /Total alkalinity:.*Not measured/);
});

test('pH classifies either side of neutral at the displayed precision', () => {
    assert.match(render(6.99, 22.5)[0], />Acidic</);
    assert.match(render(7, 22.5)[0], />Neutral</);
    assert.match(render(7.01, 22.5)[0], />Alkaline \(basic\)</);
    assert.match(render(6.999, 22.5)[0], /7\.00 <small>pH/);
    assert.match(render(6.999, 22.5)[0], />Neutral</);
});

test('voltage-only pH packets never become chemical readings', () => {
    const [ph] = render(null, 22.5, 2.5);
    assert.match(ph, /Conversion unavailable/);
    assert.match(ph, /-- <small>pH/);
    assert.match(ph, /Original pH voltage \(after divider correction\): 2\.5000 V/);
    assert.doesNotMatch(ph, />Acidic<|>Neutral<|>Alkaline|class="ph-scale-marker"/);
});

test('missing water temperature remains unavailable without inventing a value', () => {
    const [, water] = render(6, null);
    assert.match(water, /-- <small>°C/);
    assert.match(water, /Sensor unavailable/);
    assert.doesNotMatch(water, /0\.0 <small>°C/);
});
