// Run: node --test tests/integration/telemetry-api.test.cjs
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawn } = require('node:child_process');
const net = require('node:net');
const path = require('node:path');
const { setTimeout: delay } = require('node:timers/promises');

test('real HTTP telemetry accepts calibrated pH without TDS and preserves auth/validation', async () => {
    const root = path.resolve(__dirname, '../..');
    const listener = net.createServer();
    await new Promise((resolve, reject) => { listener.once('error', reject); listener.listen(0, '127.0.0.1', resolve); });
    const port = listener.address().port;
    await new Promise((resolve) => listener.close(resolve));
    const server = spawn(process.env.PHP_BINARY || 'php', ['-S', `127.0.0.1:${port}`, 'tests/_support/telemetry-http-router.php'], {
        cwd: root, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'],
        env: { ...process.env, GREENPULSE_HTTP_TEST: '1', 'app.baseURL': `http://127.0.0.1:${port}/` },
    });
    let output = '', spawnError = null;
    server.on('error', (error) => { spawnError = error; });
    server.stdout.on('data', (data) => { output += data; });
    server.stderr.on('data', (data) => { output += data; });
    const endpoint = `http://127.0.0.1:${port}/api/device/telemetry`;
    const key = 'a'.repeat(64); // Only accepted by the temporary fixture device.
    async function request(payload, expected, options = {}) {
        const response = await fetch(endpoint, {
            method: 'POST', signal: AbortSignal.timeout(10000),
            headers: { 'Content-Type': options.contentType || 'application/json',
                ...(options.token === null ? {} : { Authorization: `Bearer ${options.token || key}` }) },
            body: options.raw ?? JSON.stringify(payload),
        });
        const body = await response.text();
        assert.equal(response.status, expected, `${body}\n${output.slice(-2000)}`);
        assert.match(response.headers.get('content-type'), /application\/json/);
        const json = JSON.parse(body);
        if (expected === 201) assert.ok(Number.isInteger(json.id) && json.id > 0);
        else assert.equal(typeof json.error, 'string');
        return json;
    }
    try {
        for (let attempt = 0; attempt < 60; attempt++) {
            if (spawnError) throw spawnError;
            if (server.exitCode !== null) throw new Error(output);
            if (/Development Server.*started/.test(output)) break;
            await delay(100);
        }
        const calibration = { calibrated: true, slope: -5.909091, offset: 21.96659, voltage_divider: 2.0 };
        const actualPayload = {
            temperature: 32.9, humidity: 60.4, ph: 6.634423, water_temperature: 26.75,
            ph_voltage: 2.594675,
            diagnostics: { ph: { ...calibration, calibrated_at: '2026-12-04' } },
        };
        const saved = await request(actualPayload, 201);
        assert.ok(saved.id > 0, 'Actual no-TDS payload should be accepted and assigned a telemetry ID.');
        for (const ph of [0, 4.00, 6.86, 14]) {
            await request({ temperature: 24, humidity: 65, water_temperature: 23, ph,
                ph_voltage: 2.5565, diagnostics: { ph: calibration } }, 201);
        }
        await request({ ph: 6.86 }, 201); // Older firmware need not send diagnostics.
        await request({ ph: null, temperature: 31.8, humidity: 60, water_temperature: 26.13,
            ph_voltage: 4.6461, diagnostics: { ph: calibration } }, 201);
        await request({ ph_voltage: 2.5565, diagnostics: { ph: calibration } }, 201);
        for (const ph of [-0.01, 14.01, '6.86', true]) await request({ ph }, 422);
        await request({}, 422);
        await request({ ph: 6.86, diagnostics: { ph: { calibrated: false } } }, 422);
        await request({ ph: 6.86 }, 401, { token: null });
        await request({ ph: 6.86 }, 401, { token: 'b'.repeat(64) });
        await request({}, 400, { raw: '{broken' });
        await request({}, 400, { raw: '[]' });
        await request({}, 415, { contentType: 'text/plain' });
    } finally {
        const stopped = new Promise((resolve) => server.once('close', resolve));
        server.kill();
        await Promise.race([stopped, delay(2000)]);
    }
});
