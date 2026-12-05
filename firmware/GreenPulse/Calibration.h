#pragma once

// Calibrated pH conversion supplied for the current probe.
const bool PH_CALIBRATED = true;
const float PH_SLOPE = -5.909091f;
const float PH_OFFSET = 21.966591f;
const float PH_DIVIDER = 2.0f;
// Verified original (divider-corrected) voltages:
// pH 4.00: 3.0405 V; pH 6.86: 2.5565 V.
// YYYY-MM-DD, or empty when unknown.
const char* PH_CALIBRATED_AT = "";
