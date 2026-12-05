<details class="calibration-panel">
    <summary>Probe calibration calculator (optional)</summary>
    <p class="sub">An already calibrated probe does not need this calculator. The dashboard displays the pH calculated by your device without calibrating it again. Use this tool only when intentionally replacing conversion values with new reference measurements. Calculations stay in this browser.</p>
    <div class="row g-3 mt-1">
        <div class="col-12">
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
    </div>
    <p class="sub">Copy the calculated values into <code>firmware/GreenPulse/Calibration.h</code>. Check against reference solutions before enabling the matching calibration flag, then build and upload the firmware. This calculator does not change the device.</p>
</details>
