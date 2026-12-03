const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync('public/js/dashboard.js', 'utf8');
const renderer = source.slice(source.indexOf('    function sensorState('), source.indexOf('    function renderGauges()'));
const helper = source.split('\n').filter((line) => /^    const (number|date) =/.test(line)).join('\n');

function render(ph, tds, phVoltage = null, tdsVoltage = null) {
    const element = {};
    const context = {
        dashboardAvailable: true, serverClockOffset: 0, escapeHtml: (text) => String(text),
        snapshot: { recorded_at: new Date().toISOString().slice(0, 19).replace('T', ' '), sensors: [
            { key: 'ph', value: ph, rawVoltage: phVoltage, low: 5.5, high: 6.5, decimals: 1 },
            { key: 'tds', value: tds, rawVoltage: tdsVoltage, low: 560, high: 840, decimals: 0 },
        ] },
        $: () => element,
    };
    vm.createContext(context);
    vm.runInContext(`${helper}\n${renderer}\nrenderWaterChemistry();`, context);
    return element.innerHTML.split('</article></div>');
}

test('pH acidity is independent from the crop target', () => {
    const [ph] = render(6, 700);
    assert.match(ph, />Acidic</);
    assert.match(ph, /Within growing target/);
    assert.match(ph, /6\.00 <small>pH/);
    assert.match(ph, /Total alkalinity:.*Not measured/);
});

test('pH classifies either side of neutral at the displayed precision', () => {
    assert.match(render(6.99, 700)[0], />Acidic</);
    assert.match(render(7, 700)[0], />Neutral</);
    assert.match(render(7.01, 700)[0], />Alkaline \(basic\)</);
    assert.match(render(6.999, 700)[0], /7\.00 <small>pH/);
    assert.match(render(6.999, 700)[0], />Neutral</);
});

test('voltage-only packets never become chemical readings or classifications', () => {
    const cards = render(null, null, 2.5, 0);
    for (const card of cards.slice(0, 2)) {
        assert.match(card, /Conversion unavailable/);
        assert.match(card, /-- <small>/);
        assert.doesNotMatch(card, />Acidic<|>Neutral<|>Alkaline|Within growing target|class="ph-scale-marker"/);
    }
    assert.match(cards[0], /Raw signal: 2\.50 V/);
    assert.match(cards[1], /Raw signal: 0\.00 V/);
});

test('missing readings remain unavailable; calibrated zero is a measurement', () => {
    for (const card of render(null, null).slice(0, 2)) {
        assert.match(card, /No reading received/);
        assert.doesNotMatch(card, /Conversion unavailable/);
    }
    const [ph, tds] = render(0, 0);
    assert.match(ph, /0\.00 <small>pH/);
    assert.match(ph, />Acidic</);
    assert.match(tds, /0 <small>ppm/);
    assert.match(tds, /Below growing target/);
});

test('TDS uses configured growing targets and explains the combined estimate', () => {
    assert.match(render(6, 559)[1], /Below growing target/);
    assert.match(render(6, 560)[1], /Within growing target/);
    assert.match(render(6, 840)[1], /Within growing target/);
    const tds = render(6, 841)[1];
    assert.match(tds, /Above growing target/);
    assert.match(tds, /841 <small>ppm/);
    assert.match(tds, /Individual substances:.*Not identified/);
});
