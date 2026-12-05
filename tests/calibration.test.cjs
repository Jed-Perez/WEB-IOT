const assert = require('node:assert/strict');
const { test } = require('node:test');
const { phCalibration } = require('../public/js/calibration.js');

test('two-point pH conversion reproduces both references and an intermediate point', () => {
    const { slope, offset } = phCalibration({ ph1: 4, voltage1: 3, ph2: 7, voltage2: 2.5 });
    assert.equal(slope * 3 + offset, 4);
    assert.equal(slope * 2.5 + offset, 7);
    assert.equal(slope * 2.75 + offset, 5.5);
});

test('pH calibration rejects missing, identical and out-of-range inputs', () => {
    for (const input of [{ ph1: 4, voltage1: 2.5, ph2: 7, voltage2: 2.5 }, { ph1: '', voltage1: 3, ph2: 7, voltage2: 2.5 }, { ph1: 15, voltage1: 3, ph2: 7, voltage2: 2.5 }]) assert.throws(() => phCalibration(input));
});
