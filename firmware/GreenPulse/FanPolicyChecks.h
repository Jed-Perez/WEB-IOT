#pragma once
#include "FanPolicy.h"
#include <limits>

static_assert(decideFan(false, true, false, true, true, 28, 18, 24, true, false).on, "Cooling continues offline");
static_assert(!decideFan(true, true, false, true, true, 17, 18, 24, true, false).on, "Offline cooling stops below low threshold");
static_assert(!decideFan(true, true, true, false, true, 28, 18, 24, true, false).on, "Stale temperature stops fan");
static_assert(!decideFan(true, true, false, true, true, -100, 18, 24, true, false).on, "Invalid temperature stops fan");
static_assert(!decideFan(true, true, false, true, true, std::numeric_limits<float>::quiet_NaN(), 18, 24, true, false).on, "Missing sensor stops fan");
static_assert(!decideFan(false, true, false, true, false, 28, 18, 24, true, false).on, "No cooling before thresholds received");
static_assert(!decideFan(false, true, false, true, true, 28, 18, 24, false, false).on, "Cooldown is enforced offline");
static_assert(decideFan(true, true, true, true, true, 21, 18, 24, false, false).on, "Hysteresis retains running fan");
static_assert(!decideFan(true, false, true, true, true, 28, 18, 24, true, true).on, "Manual timer shuts relay off");
static_assert(decideFan(true, false, false, true, true, 28, 18, 24, true, false).automatic, "Disconnect cancels manual mode");
static_assert(!decideFan(false, true, true, true, true, 28, 25, 20, true, false).on, "Invalid thresholds stop fan");
static_assert(!decideFan(false, false, true, true, true, 28, 18, 24, true, true).automatic, "Manual OFF persists while connected");
