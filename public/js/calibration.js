(() => {
    'use strict';
    function bounded(value, min, max, label) {
        if (value === '' || value == null || !Number.isFinite(Number(value)) || Number(value) < min || Number(value) > max) throw new Error(`${label} must be between ${min} and ${max}.`);
        return Number(value);
    }
    function phCalibration(input) {
        const ph1 = bounded(input.ph1, 0, 14, 'Buffer 1 pH'), ph2 = bounded(input.ph2, 0, 14, 'Buffer 2 pH');
        const v1 = bounded(input.voltage1, 0, 5.2, 'Voltage 1'), v2 = bounded(input.voltage2, 0, 5.2, 'Voltage 2');
        if (Math.abs(ph2 - ph1) < 0.1 || Math.abs(v2 - v1) < 0.01) throw new Error('Use distinct buffers and voltages at least 0.01 V apart.');
        const slope = (ph2 - ph1) / (v2 - v1);
        return { slope, offset: ph1 - slope * v1 };
    }
    if (typeof module !== 'undefined') module.exports = { phCalibration };
    if (typeof document === 'undefined') return;
    for (const key of ['ph']) {
        document.querySelector(`#${key}-calibration-form`)?.addEventListener('submit', (event) => {
            event.preventDefault();
            const input = Object.fromEntries(new FormData(event.currentTarget));
            const result = document.querySelector(`#${key}-calibration-result`);
            try {
                const date = input.calibrated_at || '';
                if (date && !/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('Enter a valid calibration date.');
                if (key === 'ph') {
                    const { slope, offset } = phCalibration(input);
                    result.textContent = `PH_SLOPE = ${slope.toFixed(8)};\nPH_OFFSET = ${offset.toFixed(8)};\nPH_CALIBRATED_AT = "${date}";`;
                }
                result.classList.remove('err');
            } catch (error) {
                result.textContent = error.message;
                result.classList.add('err');
            }
        });
    }
})();
