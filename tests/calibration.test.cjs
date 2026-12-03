const assert = require('node:assert/strict');
const { test } = require('node:test');
const { phCalibration, tdsCalibration } = require('../public/js/calibration.js');

test('two-point pH conversion reproduces both references and an intermediate point', () => {
    const { slope, offset } = phCalibration({ ph1: 4, voltage1: 3, ph2: 7, voltage2: 2.5 });
    assert.equal(slope * 3 + offset, 4);
    assert.equal(slope * 2.5 + offset, 7);
    assert.equal(slope * 2.75 + offset, 5.5);
});

test('pH calibration rejects missing, identical and out-of-range inputs', () => {
    for (const input of [{ ph1: 4, voltage1: 2.5, ph2: 7, voltage2: 2.5 }, { ph1: '', voltage1: 3, ph2: 7, voltage2: 2.5 }, { ph1: 15, voltage1: 3, ph2: 7, voltage2: 2.5 }]) assert.throws(() => phCalibration(input));
});

test('TDS correction reproduces a known reference with temperature compensation', () => {
    for (const temperature of [10, 25, 35]) {
        const voltage = 1.3, ppm = 707;
        const k = tdsCalibration({ ppm, voltage, temperature });
        const predicted = (133.42 * voltage ** 3 - 255.86 * voltage ** 2 + 857.39 * voltage) * k * 0.5 / (1 + 0.02 * (temperature - 25));
        assert.ok(Math.abs(predicted - ppm) < 0.00001);
    }
    assert.throws(() => tdsCalibration({ ppm: 707, voltage: 0, temperature: 25 }));
    assert.throws(() => tdsCalibration({ ppm: 707, voltage: 1.3, temperature: '' }));
});
