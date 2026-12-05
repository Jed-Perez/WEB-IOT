(() => {
    "use strict";
    const config = window.greenPulse;
    const $ = (selector) => document.querySelector(selector);
    const $$ = (selector) => [...document.querySelectorAll(selector)];
    const escapeHtml = (value) => String(value ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
    const date = (value) => value ? new Date(value.replace(" ", "T") + "Z") : null;
    const dateLabel = (value) => value ? `${new Intl.DateTimeFormat("en-PH", { timeZone: "Asia/Manila", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", second: "2-digit", hourCycle: "h23" }).format(date(value))} PHT` : "Never";
    const number = (value, decimals = 1) => value === null || value === undefined ? "--" : Number(value).toFixed(decimals);
    let snapshot = null, rows = [], recentRows = [], historyBucketSeconds = 0, users = [], editingUser = null;
    let serverClockOffset = 0;
    let selectedSensor = "temperature", selectedRange = 24, activeView = "dash";
    let historyRequest = 0, refreshing = false;
    let dashboardAvailable = false;
    const actuatorRequests = new Set();
    const expandedSensorDetails = new Set();
    let queuedCommand = null;
    let chartPoints = [], inspectedTime = null, chartPinned = false, historyLive = true;
    let historyLoading = false;

    function message(text, error = false) {
        const box = $("#api-message");
        box.textContent = text;
        box.classList.toggle("hide", !text);
        box.classList.toggle("err", error);
    }
    async function api(path, body, retried = false) {
        const response = await fetch(`${config.baseUrl}/${path}`, {
            method: body === undefined ? "GET" : "POST",
            credentials: "same-origin", cache: "no-store",
            headers: body === undefined ? {} : { "Content-Type": "application/json", "X-CSRF-Token": config.csrf },
            body: body === undefined ? undefined : JSON.stringify(body)
        });
        const data = await response.json().catch(() => ({ error: "The server returned an invalid response." }));
        if (response.status === 428 && !retried && window.greenPulseConfirm) {
            await window.greenPulseConfirm();
            return api(path, body, true);
        }
        if (!response.ok) throw new Error(data.error || "Request failed.");
        return data;
    }
    async function action(button, work) {
        if (button) button.disabled = true;
        try { await work(); } catch (error) { message(error.message, true); }
        finally { if (button?.isConnected) button.disabled = false; }
    }
    function sensorState(sensor, now = Date.now() + serverClockOffset) {
        const at = sensor && Object.prototype.hasOwnProperty.call(sensor, 'recorded_at') ? sensor.recorded_at : snapshot?.recorded_at;
        const age = at ? Math.floor((now - date(at).getTime()) / 1000) : null;
        const stale = age !== null && age >= (snapshot?.sensor_settings?.stale_seconds ?? 60);
        const lastSeen = snapshot?.device?.last_seen_at;
        const offline = snapshot?.device && (!lastSeen || now - date(lastSeen).getTime() >= 120000);
        const fresh = dashboardAvailable && age !== null && !stale && !offline;
        const hasValue = sensor?.value != null;
        const hasRaw = sensor?.rawVoltage != null;
        const calibratedPHMissing = sensor?.key === 'ph' && sensor?.calibrated === true && !hasValue;
        const status = !dashboardAvailable ? (stale ? 'Stale reading · connection unavailable' : 'Connection unavailable')
            : stale ? 'Stale reading' : offline ? 'Device offline'
            : calibratedPHMissing ? 'pH reading unavailable'
            : !hasValue && !hasRaw ? 'Sensor unavailable'
            : sensor?.calibrated === false ? 'Not calibrated'
            : !hasValue ? 'Conversion unavailable' : 'Reading available';
        const ageLabel = age === null ? 'No sample received' : age < 0 ? `Timestamp is ${Math.abs(age)}s ahead of server time`
            : age < 60 ? `${age}s ago` : age < 3600 ? `${Math.floor(age / 60)}m ago` : `${Math.floor(age / 3600)}h ago`;
        const advice = !dashboardAvailable ? (stale ? 'This sample is stale. Reconnect to the server to verify new telemetry.' : 'Reconnect to the server to verify these readings.')
            : stale ? 'Last stored sample only. Check device power, Wi-Fi, and telemetry POST uploads.'
            : offline ? 'Last stored sample only. Check the device power and Wi-Fi connection.'
            : calibratedPHMissing ? 'Calibration is enabled on the device, but this upload contains no valid pH value. Check the live probe signal and connection; the application does not apply calibration again.'
            : !hasValue && !hasRaw ? 'No valid signal reported. Check the probe connection and device diagnostics.'
            : sensor?.calibrated === false ? 'The firmware reports calibration disabled. If the probe was already calibrated, enable its verified values in the firmware.'
            : !hasValue ? 'The device sent voltage without a valid pH value. Check its reported diagnostics and live signal.' : '';
        return { fresh, stale, status, ageLabel, advice };
    }
    function calibrationLabel(sensor) {
        const state = sensor?.calibrated === true ? 'Applied by device' : sensor?.calibrated === false ? 'Disabled in firmware' : 'Not reported by firmware';
        const calibration = sensor?.calibration;
        const parameters = calibration && ['slope', 'offset', 'voltage_divider'].every((key) => Number.isFinite(calibration[key]))
            ? ` Slope ${calibration.slope}; offset ${calibration.offset}; voltage divider ${calibration.voltage_divider}.` : '';
        return `Calibration: ${state}.${parameters}${sensor?.calibrated_at ? ` Date: ${sensor.calibrated_at}.` : ''}`;
    }
    function renderWaterChemistry() {
        const probes = snapshot.sensors.filter((sensor) => ["ph", "water_temperature"].includes(sensor.key));
        $("#water-chemistry").innerHTML = probes.map((sensor) => {
            const key = sensor.key;
            const hasValue = sensor?.value != null;
            const hasRaw = sensor?.rawVoltage != null;
            const isPH = key === "ph";
            const health = sensorState(sensor);
            const decimals = isPH ? 2 : sensor.decimals;
            const unit = isPH ? "pH" : sensor.unit;
            const value = hasValue ? Number(Number(sensor.value).toFixed(decimals)) : null;
            const range = !health.fresh || !hasValue ? ""
                : sensor.value < sensor.low ? "Below growing target"
                : sensor.value > sensor.high ? "Above growing target" : "Within growing target";
            const status = !health.fresh ? health.status : !hasValue ? health.status
                : isPH ? (value < 7 ? "Acidic" : value > 7 ? "Alkaline (basic)" : "Neutral")
                : range === "Within growing target" ? "Within target" : range === "Below growing target" ? "Below target" : "Above target";
            const scale = isPH ? `<div class="ph-scale" role="img" aria-label="pH scale: below 7 acidic, 7 neutral, above 7 alkaline${hasValue ? `; latest reading ${number(value, 2)}` : '; reading unavailable'}">
                <div class="ph-scale-track">${hasValue && health.fresh ? `<span class="ph-scale-marker" style="left:${Math.max(0, Math.min(100, value / 14 * 100))}%"></span>` : ''}</div>
                <div class="ph-scale-labels"><span>0 · Acidic</span><span>7 · Neutral</span><span>14 · Alkaline</span></div>
            </div><p class="sub">Uses the pH 7 neutral reference at about 25 °C.</p>` : '';
            return `<div class="col-12${probes.length > 1 ? ' col-lg-6' : ''}"><article class="card chemistry-card h-100" aria-labelledby="chemistry-${key}-heading">
                <span class="eyebrow">${isPH ? 'pH sensor' : 'Water sensor'}</span>
                <h4 id="chemistry-${key}-heading">${isPH ? 'Acidity / basicity' : 'Water temperature'}</h4>
                <div class="chemistry-reading"><strong>${hasValue ? number(value, decimals) : '--'} <small>${escapeHtml(unit)}</small></strong><span class="tag${hasValue && health.fresh ? '' : ' warn'}">${status}</span></div>
                <p class="sub">${!health.fresh ? health.advice : hasValue ? `${range} · Target ${number(sensor.low, decimals)}–${number(sensor.high, decimals)} ${escapeHtml(unit)}.` : health.advice || 'No reading received.'}</p>
                <p class="sub">Sample: ${health.ageLabel}</p>
                ${scale}
                ${config.isAdmin === false ? `<details class="sensor-details" data-sensor-details="${key}" ${expandedSensorDetails.has(key) ? 'open' : ''}><summary>Sensor details</summary>` : ''}
                ${isPH ? `<p class="sub">${escapeHtml(calibrationLabel(sensor))}</p>` : ''}
                ${isPH && hasRaw ? `<p class="sub">Original pH voltage (after divider correction): ${number(sensor.rawVoltage, 4)} V · received ${dateLabel(sensor.rawVoltageRecordedAt || sensor.recorded_at)}.</p>` : ''}
                <p class="chemistry-description">${isPH
                    ? 'Shows how acidic or basic your water is. The growing target is separate from the neutral point: water can be acidic and still be within your crop’s target range.'
                    : 'Tracks the reservoir water temperature and compares it with the configured growing range.'}</p>
                ${isPH ? '<p class="chemistry-note"><strong>Total alkalinity:</strong> Not measured by this probe. Alkalinity is the water’s ability to neutralize acid and needs a separate test.</p>' : ''}
                ${config.isAdmin === false ? '</details>' : ''}
                <button type="button" class="sensor-explore" data-explore="${escapeHtml(key)}" aria-label="Explore ${escapeHtml(sensor.name)} trend">Explore trend <span aria-hidden="true">↗</span></button>
            </article></div>`;
        }).join("");
    }
    function renderGauges() {
        const sensors = config.isAdmin === false ? snapshot.sensors.filter((sensor) => !['ph', 'water_temperature'].includes(sensor.key)) : snapshot.sensors;
        $("#gauges").innerHTML = sensors.map((sensor) => {
            const hasValue = sensor.value != null;
            const hasRaw = sensor.rawVoltage != null;
            const rawOnly = !hasValue && hasRaw;
            const voltagePrimary = rawOnly && sensor.key !== 'ph';
            const health = sensorState(sensor);
            const inRange = hasValue && sensor.value >= sensor.low && sensor.value <= sensor.high;
            const tone = !health.fresh || !hasValue ? "warn" : inRange ? "" : "critical";
            const label = !health.fresh || !hasValue ? health.status : inRange ? "In range" : sensor.value < sensor.low ? "Too low" : "Too high";
            const progress = hasValue ? Math.max(0, Math.min(100, (sensor.value - sensor.min) / (sensor.max - sensor.min) * 100)) : 0;
            return `<div class="${config.isAdmin === false ? 'col-12 col-sm-6' : 'col-12 col-sm-6 col-xl-4 col-xxl'}"><article class="card gauge h-100" data-sensor="${escapeHtml(sensor.key)}">
                <div class="gn">${escapeHtml(sensor.name)}</div>
                <svg viewBox="0 0 100 60" aria-hidden="true"><path d="M10 55A40 40 0 0 1 90 55" pathLength="100" fill="none" stroke="var(--line)" stroke-width="6" stroke-linecap="round"/><path d="M10 55A40 40 0 0 1 90 55" pathLength="100" fill="none" stroke="${tone === "critical" ? "var(--bad)" : "var(--sensor-color, var(--leaf))"}" stroke-width="6" stroke-linecap="round" stroke-dasharray="${progress} 100"/></svg>
                <div class="gv">${number(voltagePrimary ? sensor.rawVoltage : sensor.value, voltagePrimary ? 2 : sensor.decimals)}<small> ${escapeHtml(voltagePrimary ? 'V' : sensor.key === 'ph' ? 'pH' : sensor.unit)}</small></div>
                <span class="tag ${tone}">${label}</span><div class="sub">${health.advice || `Ideal ${sensor.low}–${sensor.high} ${escapeHtml(sensor.unit)}`}</div>
                <div class="sub" title="${escapeHtml(dateLabel(sensor.recorded_at || snapshot.recorded_at))}">Sample: ${health.ageLabel}</div>
                ${rawOnly ? '' : `<div class="range-meta">24h min <b>${number(sensor.minDay, sensor.decimals)}</b> · max <b>${number(sensor.maxDay, sensor.decimals)}</b></div>`}
                ${sensor.key === 'ph' ? `<div class="sub">${escapeHtml(calibrationLabel(sensor))}</div>` : ''}
                ${hasRaw && (hasValue || sensor.key === 'ph') ? `<div class="sub">${sensor.key === 'ph' ? 'Original pH voltage (after divider correction)' : 'Raw signal'}: ${number(sensor.rawVoltage, sensor.key === 'ph' ? 4 : 2)} V${sensor.key === 'ph' && sensor.rawVoltageRecordedAt ? ` · received ${escapeHtml(dateLabel(sensor.rawVoltageRecordedAt))}` : ''}</div>` : ''}
                <button type="button" class="sensor-explore" data-explore="${escapeHtml(sensor.key)}" aria-label="Explore ${escapeHtml(sensor.name)} trend">Explore trend <span aria-hidden="true">↗</span></button>
            </article></div>`;
        }).join("");
    }
    function renderDevices() {
        const device = snapshot.device;
        const online = device.last_seen_at && Date.now() + serverClockOffset - date(device.last_seen_at).getTime() < 120000;
        $(".live .dot").classList.toggle("is-online", Boolean(online));
        $("#device-status").textContent = online ? "Device online" : "Device offline";
        $("#device-status").classList.toggle("warn", !online);
        const readingAge = snapshot.recorded_at ? sensorState({ recorded_at: snapshot.recorded_at }).ageLabel : 'No sample received';
        $("#upd").textContent = snapshot.recorded_at ? `Last received: ${dateLabel(snapshot.recorded_at)} · ${readingAge}` : "Waiting for first reading";
        $("#device-rows").innerHTML = `<tr><td>${escapeHtml(device.name)}</td><td>${escapeHtml(device.type)}</td><td>${online ? "Online" : "Offline"}${Number(device.configured) ? "" : " · key not configured"}</td><td>${escapeHtml(dateLabel(device.last_seen_at))}</td></tr>`;
    }
    function renderAlerts() {
        if (!snapshot) return;
        const filter = $("#alert-filter").value;
        const levels = { w: "Warning", b: "Critical", i: "Info" };
        const alerts = snapshot.alerts.filter((item) => filter === "all" || item.level === filter);
        $("#alerts").innerHTML = alerts.map((item) => `<tr><td>${escapeHtml(dateLabel(item.created_at))}</td><td class="sev ${escapeHtml(item.level)}">${levels[item.level] || "Info"}</td><td>${escapeHtml(item.device)}</td><td>${escapeHtml(item.message)}</td><td>${escapeHtml(item.status)}</td><td>${item.status === "Resolved" ? "Resolved" : `${item.status === "Active" ? `<button class="text-btn" data-alert="${item.id}" data-status="Acknowledged">Acknowledge</button>` : ""}<button class="text-btn" data-alert="${item.id}" data-status="Resolved">Resolve</button>`}</td></tr>`).join("") || '<tr><td colspan="6" class="empty-state">No alerts match this filter.</td></tr>';
        $("#unread-count").textContent = snapshot.unread_count;
        $("#alert-summary").textContent = `${snapshot.unread_count} active alerts · Open the log to review events.`;
        $("#notification-bell").setAttribute("aria-label", `${snapshot.unread_count} active alerts`);
    }
    function actuatorControl(item, now = Date.now()) {
        const pending = item.command_status === "pending" && (!item.command_expires_at || date(item.command_expires_at).getTime() > now);
        const fresh = item.reported_at && now - date(item.reported_at).getTime() < 120000;
        const known = item.reported_on !== null && Boolean(fresh);
        const on = Number(item.reported_on) === 1;
        const cooldown = item.cooldown_until ? Math.max(0, Math.ceil((date(item.cooldown_until).getTime() - now) / 1000)) : 0;
        const reason = !dashboardAvailable ? 'Dashboard connection unavailable.'
            : actuatorRequests.has(Number(item.id)) ? 'Sending command…'
            : pending ? 'Waiting for the device to confirm…'
            : !known ? 'Waiting for a current device state.'
            : item.mode !== 'manual' ? 'Select Manual to use the switch.'
            : !on && cooldown ? `Ready to turn on in ${cooldown}s`
            : `Click to turn ${on ? 'OFF' : 'ON'}`;
        return { pending, known, on, cooldown, reason,
            disabled: !dashboardAvailable || actuatorRequests.has(Number(item.id)) || pending || !known || item.mode !== 'manual' || (!on && cooldown > 0) };
    }
    function updateActuatorControls() {
        if (!snapshot) return;
        for (const item of snapshot.actuators) {
            const control = actuatorControl(item);
            const button = $(`#act [data-toggle="${Number(item.id)}"]`);
            if (!button) continue;
            button.disabled = control.disabled;
            button.title = control.reason;
            const hint = $(`#act [data-actuator-hint="${Number(item.id)}"]`);
            if (hint) hint.textContent = control.reason;
        }
    }
    function renderActuators() {
        $("#act").innerHTML = snapshot.actuators.map((item) => {
            const { pending, known, on, reason, disabled } = actuatorControl(item);
            const state = known ? (on ? "ON" : "OFF") : "UNKNOWN";
            const feedback = pending ? `Pending: ${item.requested_mode} ${Number(item.desired_on) ? "ON" : "OFF / automatic"}; waiting for device` : item.command_status ? `Last command: ${item.command_status}` : "No commands sent";
            return `<div class="arow"><div class="actuator-heading"><b>${escapeHtml(item.name)}</b><span class="act-state ${known && on ? "is-on" : "is-off"}">Reported output: ${state}</span>
                <button class="sw" type="button" role="switch" aria-label="${escapeHtml(item.name)}" aria-checked="${known && on}" aria-describedby="actuator-hint-${item.id}" title="${escapeHtml(reason)}" data-toggle="${item.id}" ${disabled ? "disabled" : ""}></button></div>
                <small id="actuator-hint-${item.id}" data-actuator-hint="${item.id}" class="command-feedback">${escapeHtml(reason)}</small>
                <div class="actuator-details"><span class="sub">Reported mode: ${escapeHtml(item.mode)}</span><div class="seg"><button type="button" data-mode="auto" data-actuator="${item.id}" class="${item.mode === "auto" ? "on" : ""}" ${pending ? "disabled" : ""}>Auto</button><button type="button" data-mode="manual" data-actuator="${item.id}" class="${item.mode === "manual" ? "on" : ""}" ${pending ? "disabled" : ""}>Manual</button></div></div>
                <small class="command-feedback">${escapeHtml(feedback)} · max manual run ${item.max_seconds}s<br>Last reported: ${escapeHtml(dateLabel(item.reported_at))}</small></div>`;
        }).join("");
    }
    function rangeQuery() {
        const fromValue = $("#chart-date-from").value, toValue = $("#chart-date-to").value;
        if (Boolean(fromValue) !== Boolean(toValue)) throw new Error("Select both start and end dates.");
        const end = toValue ? new Date(`${toValue}T00:00:00`) : new Date(Date.now() + 1000);
        if (toValue) end.setDate(end.getDate() + 1);
        const start = fromValue ? new Date(`${fromValue}T00:00:00`) : new Date(end.getTime() - selectedRange * 3600000);
        if (end <= start || end - start > 31 * 86400000) throw new Error("Choose a date range of up to 31 days.");
        const iso = (value) => value.toISOString().replace(/\.\d{3}Z$/, "Z");
        return new URLSearchParams({ from: iso(start), to: iso(end) }).toString();
    }
    async function loadHistory() {
        const request = ++historyRequest;
        historyLoading = true;
        $("#chart").setAttribute("aria-busy", "true");
        $("#refresh-history").disabled = true;
        try {
            const result = await api(`history?${rangeQuery()}`);
            if (request !== historyRequest) return;
            rows = result.rows;
            recentRows = result.recent_rows;
            historyBucketSeconds = result.bucket_seconds;
            const interval = historyBucketSeconds === 86400 ? 'Daily (UTC)' : historyBucketSeconds === 3600 ? 'Hourly' : '5-minute';
            $("#history-status").textContent = `${interval} averages across the full selected range · ${result.sample_count} stored samples. Empty intervals remain gaps.`;
            renderChart();
        } catch (error) {
            if (request !== historyRequest) return;
            rows = []; recentRows = []; renderChart();
            $("#history-status").textContent = "History unavailable for the selected range.";
            throw error;
        } finally {
            if (request === historyRequest) {
                historyLoading = false;
                $("#chart").setAttribute("aria-busy", "false");
                $("#refresh-history").disabled = false;
            }
        }
    }
    function renderChart() {
        const sensor = snapshot?.sensors.find((item) => item.key === selectedSensor);
        if (!sensor) return;
        chartPoints = [];
        const unit = sensor.key === 'ph' ? 'pH' : sensor.unit;
        $("#chart-legend").textContent = `${sensor.name} (${unit}) · interval averages · gaps mean no data`;
        $("#history-rows").innerHTML = recentRows.slice(-100).reverse().map((row) => `<tr><td>${escapeHtml(dateLabel(row.recorded_at))}</td><td>${escapeHtml(sensor.name)}</td><td>${number(row[sensor.key], sensor.decimals)} ${escapeHtml(sensor.unit)}</td><td>${sensor.low}–${sensor.high}</td></tr>`).join("") || '<tr><td colspan="4" class="empty-state">No readings in this date range.</td></tr>';
        const values = rows.map((row) => row[sensor.key] == null ? null : Number(row[sensor.key]));
        const available = values.filter((value) => value !== null);
        const validRows = rows.filter((row) => row[sensor.key] != null);
        const sampleCount = validRows.reduce((sum, row) => sum + Number(row[sensor.key + '_count'] ?? 1), 0);
        const average = sampleCount ? validRows.reduce((sum, row) => sum + Number(row[sensor.key]) * Number(row[sensor.key + '_count'] ?? 1), 0) / sampleCount : null;
        const low = validRows.length ? Math.min(...validRows.map((row) => Number(row[sensor.key + '_min'] ?? row[sensor.key]))) : null;
        const high = validRows.length ? Math.max(...validRows.map((row) => Number(row[sensor.key + '_max'] ?? row[sensor.key]))) : null;
        $("#trend-summary").innerHTML = [["Average", average], ["Lowest", low], ["Highest", high]].map(([label, value]) => `<div><span>${label}</span><strong>${number(value, sensor.decimals)} <small>${escapeHtml(unit)}</small></strong></div>`).join('') + `<div><span>Sensor samples</span><strong>${sampleCount.toLocaleString()}</strong></div>`;
        $("#chart-scrubber").disabled = !available.length;
        if (!available.length) {
            $("#chart").innerHTML = '<text x="320" y="130" text-anchor="middle" fill="var(--mute)">No readings in this date range</text>';
            $("#chart-inspection").textContent = "No samples to inspect. Try another sensor or date range.";
            $("#chart-scrubber").max = '0';
            $("#chart-scrubber").value = '0';
            $("#chart-scrubber").setAttribute("aria-valuetext", "No samples");
            $("#chart-unpin").disabled = true;
            inspectedTime = null; chartPinned = false;
            return;
        }
        const focused = $("#chart-autoscale").checked;
        const padding = Math.max((Math.max(...available) - Math.min(...available)) * .15, Math.pow(10, -sensor.decimals));
        const min = focused ? Math.min(...available) - padding : Math.min(sensor.min, ...available);
        const max = focused ? Math.max(...available) + padding : Math.max(sensor.max, ...available);
        const times = rows.map((row) => date(row.recorded_at).getTime());
        const first = times[0], last = times.at(-1);
        const x = (i) => last === first ? 340 : 68 + (times[i] - first) / (last - first) * 554;
        const y = (value) => 226 - (value - min) / (max - min || 1) * 206;
        let grid = "";
        for (let i = 0; i < 5; i++) {
            const value = max - (max - min) * i / 4;
            grid += `<line x1="68" x2="622" y1="${y(value)}" y2="${y(value)}" stroke="var(--line)"/><text x="60" y="${y(value) + 4}" text-anchor="end" font-size="11" fill="var(--mute)">${value.toFixed(sensor.decimals)}</text>`;
        }
        const path = values.map((value, i) => value === null ? "" : `${i && values[i - 1] !== null && times[i] - times[i - 1] <= (historyBucketSeconds || 120) * 1000 ? "L" : "M"}${x(i).toFixed(1)} ${y(value).toFixed(1)}`).join(" ");
        const points = values.map((value, i) => {
            if (value === null) return '';
            chartPoints.push({ x: x(i), y: y(value), row: rows[i], value });
            return `<circle cx="${x(i)}" cy="${y(value)}" r="3" fill="${value < sensor.low || value > sensor.high ? 'var(--bad)' : 'var(--leaf)'}"><title>${escapeHtml(dateLabel(rows[i].recorded_at))}: average ${number(value, sensor.decimals)}; min ${number(rows[i][sensor.key + '_min'], sensor.decimals)}; max ${number(rows[i][sensor.key + '_max'], sensor.decimals)}; ${rows[i][sensor.key + '_count'] ?? 1} samples</title></circle>`;
        }).join("");
        const targetTop = y(Math.min(max, sensor.high)), targetBottom = y(Math.max(min, sensor.low));
        const target = $("#chart-target").checked && targetBottom >= targetTop
            ? `<rect x="68" y="${targetTop}" width="554" height="${targetBottom - targetTop}" fill="var(--leaf)" opacity=".09"/><text x="618" y="${Math.max(30, targetTop + 12)}" text-anchor="end" font-size="10" fill="var(--leaf)">Growing target ${sensor.low}–${sensor.high}</text>` : '';
        $("#chart").innerHTML = `${target}${grid}<path d="${path}" fill="none" stroke="var(--leaf)" stroke-width="2"/>${points}<text x="68" y="252" font-size="10" fill="var(--mute)">${escapeHtml(dateLabel(rows[0].recorded_at))}</text><text x="622" y="252" text-anchor="end" font-size="10" fill="var(--mute)">${escapeHtml(dateLabel(rows.at(-1).recorded_at))}</text><g id="chart-cursor" pointer-events="none"></g>`;
        $("#chart-scrubber").max = String(chartPoints.length - 1);
        const retained = chartPinned ? chartPoints.findIndex((point) => point.row.recorded_at === inspectedTime) : -1;
        if (retained < 0) chartPinned = false;
        inspectPoint(retained < 0 ? chartPoints.length - 1 : retained);
    }
    function inspectPoint(index) {
        const point = chartPoints[index];
        const sensor = snapshot?.sensors.find((item) => item.key === selectedSensor);
        if (!point || !sensor) return;
        inspectedTime = point.row.recorded_at;
        const unit = sensor.key === 'ph' ? 'pH' : sensor.unit;
        const row = point.row;
        const status = point.value < sensor.low ? 'Below target' : point.value > sensor.high ? 'Above target' : 'Within target';
        $("#chart-inspection").innerHTML = `<span class="inspection-time">${chartPinned ? 'Pinned · ' : ''}${escapeHtml(dateLabel(row.recorded_at))}</span><strong>${number(point.value, sensor.decimals)} ${escapeHtml(unit)} <span class="tag ${status === 'Within target' ? '' : 'warn'}">${status}</span></strong><span>Min ${number(row[sensor.key + '_min'] ?? point.value, sensor.decimals)} · Max ${number(row[sensor.key + '_max'] ?? point.value, sensor.decimals)} ${escapeHtml(unit)} · ${row[sensor.key + '_count'] ?? 1} samples</span>`;
        $("#chart-scrubber").value = String(index);
        $("#chart-scrubber").setAttribute("aria-valuetext", `${dateLabel(row.recorded_at)}, ${number(point.value, sensor.decimals)} ${unit}, ${status}`);
        $("#chart-unpin").disabled = !chartPinned;
        if ($("#chart-cursor")) $("#chart-cursor").innerHTML = `<line x1="${point.x}" x2="${point.x}" y1="20" y2="226" stroke="var(--mute)" stroke-dasharray="4 4"/><rect x="${point.x - 5}" y="${point.y - 5}" width="10" height="10" rx="5" fill="var(--card)" stroke="var(--leaf)" stroke-width="3"/>`;
    }
    function updateCommandFeedback() {
        if (!queuedCommand) return;
        const item = snapshot?.actuators.find((actuator) => Number(actuator.id) === queuedCommand.actuatorId);
        if (!item || Number(item.command_id) < queuedCommand.id) return;
        const ownsMessage = $("#api-message").textContent === queuedCommand.message;
        if (Number(item.command_id) !== queuedCommand.id) {
            if (ownsMessage) message("");
            queuedCommand = null;
            return;
        }
        if (item.command_status === "acknowledged") {
            if (ownsMessage) message(`Device confirmed the command. ${item.name}: ${item.mode === "manual" ? "Manual" : "Auto"} mode, reported output ${item.reported_on == null ? "unknown" : Number(item.reported_on) ? "ON" : "OFF"}.`);
            queuedCommand = null;
        } else if (item.command_status === "expired") {
            if (ownsMessage) message("The device did not confirm the command before it expired. Check the device connection and try again.", true);
            queuedCommand = null;
        }
    }
    async function refresh(includeHistory = true) {
        if (refreshing) return;
        refreshing = true;
        try {
            snapshot = await api("dashboard");
            serverClockOffset = snapshot.server_time ? date(snapshot.server_time).getTime() - Date.now() : 0;
            dashboardAvailable = true;
            const focusedExplore = document.activeElement?.closest('[data-explore]');
            const focusedContainer = focusedExplore?.closest('#gauges, #water-chemistry')?.id;
            const focusedSensor = focusedExplore?.dataset.explore;
            renderGauges(); renderWaterChemistry(); renderDevices(); renderAlerts(); renderActuators();
            if (focusedContainer && focusedSensor) $(`#${focusedContainer} [data-explore="${focusedSensor}"]`)?.focus({ preventScroll: true });
            updateCommandFeedback();
            if (includeHistory) await loadHistory().catch((error) => message(error.message, true));
        } catch (error) {
            dashboardAvailable = false;
            if (snapshot) { renderGauges(); renderWaterChemistry(); }
            $("#upd").textContent = snapshot?.recorded_at
                ? `Last received: ${dateLabel(snapshot.recorded_at)} · ${sensorState({ recorded_at: snapshot.recorded_at }).ageLabel} · connection unavailable`
                : "Waiting for first reading · connection unavailable";
            $(".live .dot").classList.remove("is-online");
            $("#device-status").textContent = "Connection unavailable";
            $("#device-status").classList.add("warn");
            $$("#act button").forEach((button) => { button.disabled = true; });
            message(error.message, true);
        } finally { refreshing = false; }
    }
    async function loadUsers() {
        if (!config.isAdmin) return;
        users = (await api("users")).users;
        $("#users").innerHTML = users.map((user) => `<tr><td>${escapeHtml(user.full_name)}</td><td>${escapeHtml(user.email)}</td><td>${escapeHtml(user.role)}</td><td>${escapeHtml(user.status)}</td><td class="table-actions">${user.status === "Pending" ? `<button class="text-btn" data-approve-user="${user.id}">Approve</button>` : ""}<button class="text-btn" data-edit-user="${user.id}">Edit</button>${Number(user.id) !== config.userId ? `<button class="text-btn danger-btn" data-delete-user="${user.id}">Delete</button>` : ""}</td></tr>`).join("");
    }
    function openUserDialog(id = null) {
        editingUser = id;
        const user = users.find((item) => Number(item.id) === id);
        $("#user-dialog-title").textContent = id === null ? "Add user" : "Edit user";
        $("#user-name").value = user?.full_name || "";
        $("#user-email").value = user?.email || "";
        $("#user-role").value = user?.role || "Farm Staff";
        $("#user-status").value = user?.status || "Active";
        $("#user-password").value = "";
        $("#user-password").required = id === null;
        $("#user-error").textContent = "";
        $("#user-dialog").showModal();
    }
    function showView(view) {
        activeView = view;
        const titles = { dash: "Greenhouse A", history: "Historical telemetry", act: "Actuator control", alerts: "Alert log", admin: "Admin management", profile: "Profile", settings: "Settings", devices: "Devices", reports: "Reports", activity: "Activity log", operations: "Email & backups" };
        $("#title").textContent = titles[view];
        $$(".nav[data-v]").forEach((button) => {
            button.classList.toggle("on", button.dataset.v === view);
            if (button.dataset.v === view) button.setAttribute("aria-current", "page"); else button.removeAttribute("aria-current");
        });
        const secondary = { admin: "admin-panel", profile: "profile-panel", settings: "settings-panel", devices: "devices-panel", reports: "reports-panel", activity: "activity-panel", operations: "operations-panel" };
        $$(".dashboard-part").forEach((part) => part.classList.toggle("hide", !(part.dataset.views || "dash").split(" ").includes(view)));
        Object.entries(secondary).forEach(([key, id]) => $(`#${id}`)?.classList.toggle("hide", view !== key));
        if (view === "admin") action(null, loadUsers);
        if (view === "activity") window.greenPulseActivity?.();
        if (view === "operations") window.greenPulseOperations?.();
        if (view === "reports") window.greenPulseReport?.();
        $("#sidebar").classList.remove("open"); $("#mobile-menu").setAttribute("aria-expanded", "false");
    }

    $$("button[data-v]").forEach((button) => button.addEventListener("click", () => showView(button.dataset.v)));
    $("#mobile-menu").addEventListener("click", () => $("#mobile-menu").setAttribute("aria-expanded", String($("#sidebar").classList.toggle("open"))));
    function closeSidebar() {
        $("#sidebar").classList.remove("open");
        $("#mobile-menu").setAttribute("aria-expanded", "false");
        $("#mobile-menu").focus();
    }
    $("#sidebar-close").addEventListener("click", closeSidebar);
    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && $("#sidebar").classList.contains("open")) closeSidebar();
    });
    $("#alert-filter").addEventListener("change", renderAlerts);
    $("#notification-bell").addEventListener("click", () => {
        $("#notification-popover").textContent = snapshot ? `${snapshot.unread_count} active alerts. Open the alert log to review them.` : "Loading alerts...";
        $("#notification-popover").classList.toggle("hide");
    });
    $("#alerts").addEventListener("click", (event) => {
        const button = event.target.closest("[data-alert]");
        if (button) action(button, async () => { await api("alerts/update", { id: Number(button.dataset.alert), status: button.dataset.status }); await refresh(); });
    });
    $("#act").addEventListener("click", (event) => {
        const button = event.target.closest("[data-toggle], [data-mode]");
        if (!button || button.disabled || !snapshot) return;
        const id = Number(button.dataset.toggle || button.dataset.actuator);
        const item = snapshot.actuators.find((actuator) => Number(actuator.id) === id);
        if (!item || actuatorRequests.has(id)) return;
        if (button.dataset.toggle && actuatorControl(item).disabled) return;
        actuatorRequests.add(id);
        updateActuatorControls();
        action(button, async () => {
            try {
                const result = await api("actuators/command", { id, mode: button.dataset.mode || "manual", on: button.dataset.toggle ? !Number(item.reported_on) : false });
                queuedCommand = { actuatorId: id, id: Number(result.id), message: result.message };
                message(result.message); await refresh(false);
            } finally {
                actuatorRequests.delete(id);
                updateActuatorControls();
            }
        }).finally(updateActuatorControls);
    });
    $("#sensor-select").addEventListener("click", (event) => {
        const button = event.target.closest("[data-sensor]");
        if (!button) return;
        selectSensor(button.dataset.key);
    });
    function selectSensor(key) {
        if (!snapshot?.sensors.some((sensor) => sensor.key === key)) return;
        selectedSensor = key; inspectedTime = null; chartPinned = false;
        $$("#sensor-select button").forEach((item) => {
            item.classList.toggle("on", item.dataset.key === key);
            item.setAttribute("aria-pressed", String(item.dataset.key === key));
        });
        renderChart();
    }
    ["#gauges", "#water-chemistry"].forEach((selector) => $(selector).addEventListener("click", (event) => {
        const button = event.target.closest('[data-explore]');
        if (!button) return;
        selectSensor(button.dataset.explore);
        showView('history');
        $('#chart-scrubber').focus({ preventScroll: true });
        $('#chart-column').scrollIntoView({ behavior: 'auto', block: 'start' });
        if (!historyLoading) action(null, loadHistory);
    }));
    function pointAtPointer(event) {
        const chart = $('#chart');
        const matrix = chart.getScreenCTM();
        if (!matrix || !chartPoints.length) return -1;
        const pointer = chart.createSVGPoint();
        pointer.x = event.clientX; pointer.y = event.clientY;
        const x = pointer.matrixTransform(matrix.inverse()).x;
        return chartPoints.reduce((best, point, index) => Math.abs(point.x - x) < Math.abs(chartPoints[best].x - x) ? index : best, 0);
    }
    $('#chart').addEventListener('pointermove', (event) => {
        if (!chartPinned && event.pointerType !== 'touch') inspectPoint(pointAtPointer(event));
    });
    $('#chart').addEventListener('click', (event) => {
        if (!chartPoints.length) return;
        chartPinned = true; inspectPoint(pointAtPointer(event));
    });
    $('#chart-scrubber').addEventListener('input', (event) => {
        chartPinned = true; inspectPoint(Number(event.target.value));
    });
    $('#chart-unpin').addEventListener('click', () => {
        chartPinned = false; inspectPoint(chartPoints.length - 1);
    });
    ['#chart-target', '#chart-autoscale'].forEach((selector) => $(selector).addEventListener('change', renderChart));
    $('#refresh-history').addEventListener('click', () => action(null, loadHistory));
    $('#history-live').addEventListener('click', (event) => {
        historyLive = !historyLive;
        event.currentTarget.setAttribute('aria-pressed', String(historyLive));
        event.currentTarget.textContent = historyLive ? 'Live history: on' : 'Live history: paused';
        if (historyLive && !historyLoading) action(null, loadHistory);
    });
    $("#rng").addEventListener("click", (event) => {
        const button = event.target.closest("[data-h]");
        if (!button) return;
        selectedRange = Number(button.dataset.h);
        inspectedTime = null; chartPinned = false;
        $("#chart-date-from").value = ""; $("#chart-date-to").value = "";
        $$("#rng button").forEach((item) => {
            item.classList.toggle("on", item === button);
            item.setAttribute('aria-pressed', String(item === button));
        });
        action(null, loadHistory);
    });
    ["#chart-date-from", "#chart-date-to"].forEach((selector) => $(selector).addEventListener("change", () => {
        if ($("#chart-date-from").value && $("#chart-date-to").value) {
            inspectedTime = null; chartPinned = false;
            $$("#rng button").forEach((item) => { item.classList.remove("on"); item.setAttribute('aria-pressed', 'false'); }); action(null, loadHistory);
        }
    }));
    ["#export-chart", "#export-history"].forEach((selector) => $(selector).addEventListener("click", () => action(null, async () => {
        window.location.assign(`${config.baseUrl}/history/export?${rangeQuery()}`);
    })));
    $("#water-chemistry").addEventListener("toggle", (event) => {
        const key = event.target.dataset.sensorDetails;
        if (!key) return;
        if (event.target.open) expandedSensorDetails.add(key); else expandedSensorDetails.delete(key);
    }, true);
    $("#print-report").addEventListener("click", () => window.print());
    $("#add-user")?.addEventListener("click", () => openUserDialog());
    $("#cancel-user")?.addEventListener("click", () => $("#user-dialog").close());
    $("#user-form")?.addEventListener("submit", async (event) => {
        event.preventDefault();
        const button = event.submitter; button.disabled = true;
        try {
            await api("users/save", { ...(editingUser === null ? {} : { id: editingUser }), full_name: $("#user-name").value, email: $("#user-email").value, role: $("#user-role").value, status: $("#user-status").value, password: $("#user-password").value });
            $("#user-dialog").close();
            if (editingUser === config.userId) { window.location.reload(); return; }
            await loadUsers(); message("Account saved.");
        } catch (error) { $("#user-error").textContent = error.message; }
        finally { button.disabled = false; }
    });
    $("#users")?.addEventListener("click", (event) => {
        const approve = event.target.closest("[data-approve-user]");
        if (approve) action(approve, async () => {
            const user = users.find((item) => Number(item.id) === Number(approve.dataset.approveUser));
            await api("users/save", { id: Number(user.id), full_name: user.full_name, email: user.email, role: user.role, status: "Active" });
            await loadUsers(); message("Account approved. The user can now sign in.");
        });
        const edit = event.target.closest("[data-edit-user]"), remove = event.target.closest("[data-delete-user]");
        if (edit) openUserDialog(Number(edit.dataset.editUser));
        if (remove && window.confirm("Delete this account? This cannot be undone.")) action(remove, async () => { await api("users/delete", { id: Number(remove.dataset.deleteUser) }); await loadUsers(); });
    });
    $("#rotate-device-key")?.addEventListener("click", (event) => {
        if (!window.confirm("Generate a new device key? Any previous key will stop working.")) return;
        action(event.currentTarget, async () => {
            const result = await api("devices/key", { id: 1 });
            $("#device-key").textContent = result.api_key;
            await refresh();
        });
    });
    window.greenPulseApi = api;
    window.greenPulseMessage = message;
    showView("dash"); refresh();
    $$('#rng button').forEach((button) => button.setAttribute('aria-pressed', String(Number(button.dataset.h) === selectedRange)));
    setInterval(() => {
        if (!document.hidden && activeView === 'history' && historyLive && !historyLoading) action(null, loadHistory);
    }, 15000);
    setInterval(() => { if (!document.hidden) refresh(false); }, 5000);
    setInterval(() => { if (!document.hidden) updateActuatorControls(); }, 1000);
    setInterval(() => {
        if (!document.hidden && (queuedCommand || snapshot?.actuators.some((item) => actuatorControl(item).pending))) refresh(false);
    }, 1000);
})();
