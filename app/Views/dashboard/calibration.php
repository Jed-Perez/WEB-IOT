<details class="calibration-panel">
    <summary>Probe calibration calculator</summary>
    <p class="sub">Use stable measurements from known reference solutions. Probe adjustment alone does not provide the conversion values the dashboard needs. Calculations stay in this browser.</p>
    <div class="row g-3 mt-1">
        <div class="col-12 col-lg-6">
            <form id="ph-calibration-form" class="calibration-form">
                <h4>pH: two reference points</h4>
                <p class="sub">Use the original pH voltage shown by the device, after its voltage-divider correction.</p>
                <?php foreach ([1, 2] as $point): ?>
                <div class="row g-2">
                    <label class="col-6">Buffer <?= $point ?> pH<input name="ph<?= $point ?>" type="number" min="0" max="14" step="any" required></label>
                    <label class="col-6">Measured voltage (V)<input name="voltage<?= $point ?>" type="number" min="0" max="5.2" step="any" required></label>
                </div>
                <?php endforeach; ?>
                <label>Calibration date (optional)<input name="calibrated_at" type="date"></label>
                <button class="btn btn-outline-success btn-sm" type="submit">Calculate pH conversion</button>
                <output id="ph-calibration-result" class="calibration-result" aria-live="polite"></output>
            </form>
        </div>
        <div class="col-12 col-lg-6">
            <form id="tds-calibration-form" class="calibration-form">
                <h4>TDS: reference solution</h4>
                <p class="sub">Uses the TDS conversion equation in your current firmware. Confirm that equation matches your sensor model.</p>
                <label>Reference concentration (ppm)<input name="ppm" type="number" min="0.01" max="10000" step="any" required></label>
                <div class="row g-2">
                    <label class="col-6">Measured voltage (V)<input name="voltage" type="number" min="0.001" max="3.3" step="any" required></label>
                    <label class="col-6">Water temperature (°C)<input name="temperature" type="number" min="0" max="50" step="any" required></label>
                </div>
                <label>Calibration date (optional)<input name="calibrated_at" type="date"></label>
                <button class="btn btn-outline-success btn-sm" type="submit">Calculate TDS correction</button>
                <output id="tds-calibration-result" class="calibration-result" aria-live="polite"></output>
            </form>
        </div>
    </div>
    <p class="sub">Copy the calculated values into <code>firmware/GreenPulse/Calibration.h</code>. Check against reference solutions before enabling the matching calibration flag, then build and upload the firmware. This calculator does not change the device.</p>
</details>
