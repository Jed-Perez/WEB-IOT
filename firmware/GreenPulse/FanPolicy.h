#pragma once

struct FanDecision { bool on; bool automatic; };

// Pure policy shared by the relay task and compile-time scenario checks.
constexpr FanDecision decideFan(bool on, bool automatic, bool connected,
    bool freshTemperature, bool thresholdsKnown, float temperature,
    float low, float high, bool cooledDown, bool manualExpired) {
  if (!freshTemperature || !(temperature >= -40 && temperature <= 85)
      || !thresholdsKnown || !(low >= 10 && high <= 40 && low < high)) return {false, true};
  if (!connected) automatic = true;
  if (!automatic) return on && manualExpired ? FanDecision{false, true} : FanDecision{on, false};
  if (temperature >= high) return {on || cooledDown, true};
  if (temperature <= low) return {false, true};
  return {on, true};
}
