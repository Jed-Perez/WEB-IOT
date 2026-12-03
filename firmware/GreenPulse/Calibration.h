#pragma once

// Replace these with measured probe conversion values before enabling.
const bool PH_CALIBRATED = false;
const bool TDS_CALIBRATED = false;
const float PH_SLOPE = 0.0f;
const float PH_OFFSET = 0.0f;
const float TDS_K = 1.0f;
// YYYY-MM-DD, or empty when unknown.
const char* PH_CALIBRATED_AT = "";
const char* TDS_CALIBRATED_AT = "";
