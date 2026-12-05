<?php
// Run explicitly: php tests/integration/partial-telemetry.php
// Uses connection-local temporary tables; no real readings or device keys are changed.
define('ENVIRONMENT', 'development');
define('FCPATH', dirname(__DIR__, 2) . '/public/');
require dirname(__DIR__, 2) . '/app/Config/Paths.php';
$paths = new Config\Paths();
require $paths->systemDirectory . '/Boot.php';
CodeIgniter\Boot::bootConsole($paths);
date_default_timezone_set('UTC');

use App\Core\Database;
use App\Models\Greenhouse;
use App\Models\Report;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = Database::connection();
foreach (['devices', 'telemetry', 'telemetry_ranges', 'alerts', 'actuators', 'actuator_commands', 'actuator_state_history', 'sensor_thresholds', 'sensor_alert_state'] as $table) {
    $db->query("CREATE TEMPORARY TABLE `greenpulse_test_$table` LIKE `$table`");
    $db->query("ALTER TABLE `greenpulse_test_$table` RENAME TO `$table`");
}
$db->query("INSERT INTO sensor_thresholds (sensor_key, display_name, unit, scale_min, scale_max, ideal_min, ideal_max, decimals, display_order) VALUES
    ('temperature', 'Temperature', 'C', 10, 40, 18, 24, 1, 1),
    ('humidity', 'Humidity', '%', 30, 100, 50, 70, 0, 2),
    ('ph', 'pH', '', 0, 14, 5.5, 6.5, 1, 3),
    ('tds', 'TDS', 'ppm', 0, 1500, 560, 840, 0, 4),
    ('water_temperature', 'Water temperature', 'C', 0, 50, 18, 24, 1, 5)");
$db->query("INSERT INTO devices (id, name) VALUES (1, 'Temporary integration test')");
Database::query("INSERT INTO alerts (device_id, sensor_key, level, message, status, created_at, updated_at)
    VALUES (1, 'tds', 'w', 'Legacy TDS alert', 'Resolved', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$_ENV['SENSOR_ALERT_SECONDS'] = 0;
$_ENV['SENSOR_RECOVERY_SECONDS'] = 0;
$model = new Greenhouse();
// Exercise backwards compatibility with installations that still use TDS.
$_ENV['TDS_SENSOR_ENABLED'] = 'true';
$full = $model->record(1, ['temperature' => 23, 'humidity' => 60, 'ph' => 10, 'tds' => 700]);
$partial = $model->record(1, ['temperature' => 24, 'humidity' => 65, 'ph' => null, 'ph_voltage' => 2.1, 'tds_voltage' => 1.23]);
Database::query('UPDATE telemetry SET recorded_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE id = ?', [$full]);
Database::query('UPDATE telemetry SET recorded_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 SECOND) WHERE id = ?', [$partial]);

$snapshot = $model->snapshot(1);
$sensors = array_column($snapshot['sensors'], null, 'key');
verify($sensors['temperature']['value'] === 24.0, 'Temperature was lost.');
verify($sensors['humidity']['value'] === 65.0, 'Humidity was lost.');
verify($sensors['ph']['value'] === 10.0 && !isset($sensors['tds']), 'A missing pH sample erased the last valid reading or TDS stayed active.');
verify($sensors['ph']['recorded_at'] === Database::query('SELECT recorded_at FROM telemetry WHERE id = ?', [$full])->get_result()->fetch_assoc()['recorded_at'], 'Per-sensor reading age did not track the last valid pH sample.');
verify($sensors['ph']['minDay'] === 10.0, 'Missing readings polluted daily minimum.');
verify(count($snapshot['alerts']) === 1 && $snapshot['alerts'][0]['status'] === 'Active', 'Missing pH changed its existing alert.');
$history = $model->history(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1));
verify($history[0]['ph'] === null, 'History lost null readings.');
verify((float) $history[0]['tds_voltage'] === 1.23, 'History lost raw voltage.');
verify((float) Database::query('SELECT tds FROM telemetry WHERE id = ?', [$full])->get_result()->fetch_assoc()['tds'] === 700.0, 'Legacy TDS history was not preserved.');
$report = (new Report())->summary(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1));
$phCount = 0;
$temperatureCount = 0;
foreach ($report['days'] as $day) {
    $phCount += $day['sensors']['ph']['count'];
    $temperatureCount += $day['sensors']['temperature']['count'];
    if ($day['sensors']['ph']['count']) verify($day['sensors']['ph']['average'] === 10.0, 'Missing pH polluted the report average.');
}
verify($phCount === 1 && $temperatureCount === 2, 'Report counted missing measurements.');
$model->record(1, ['water_temperature' => 0]);
$sensors = array_column($model->snapshot(1)['sensors'], null, 'key');
verify($sensors['water_temperature']['value'] === 0.0 && $sensors['temperature']['value'] === 24.0, 'Zero or partial sensor reading handling regressed.');
$alertCount = count($model->snapshot(1)['alerts']);
$model->record(1, ['ph_voltage' => 0, 'tds_voltage' => 1.23]);
$rawSnapshot = $model->snapshot(1);
$sensors = array_column($rawSnapshot['sensors'], null, 'key');
verify($sensors['ph']['rawVoltage'] === 0.0 && !isset($sensors['tds']), 'Raw-only packet was not stored or TDS remained active.');
verify($sensors['ph']['value'] === 10.0, 'A raw-only packet replaced the last valid pH measurement.');
verify((float) $model->history(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1))[0]['tds_voltage'] === 1.23, 'Legacy TDS voltage history was not preserved.');
verify(count($rawSnapshot['alerts']) === $alertCount, 'Raw voltages triggered calibrated sensor alerts.');
// TDS is permanently inactive, regardless of an obsolete environment toggle.
$_ENV['TDS_SENSOR_ENABLED'] = 'false';
$withoutTds = $model->record(1, ['temperature' => 24.5, 'humidity' => 65, 'ph' => 6.1, 'water_temperature' => 22.5]);
$snapshot = $model->snapshot(1);
verify(!in_array('tds', array_column($snapshot['sensors'], 'key'), true), 'Removed TDS remains in live sensors and settings.');
$html = view('dashboard/index', ['thresholds' => (new \App\Models\SensorThreshold())->all(), 'user' => ['id' => 1, 'full_name' => 'Test User', 'email' => 'test@example.com', 'role' => 'Administrator'], 'csrfToken' => 'test', 'isAdmin' => true, 'notice' => '']);
verify(!str_contains($html, 'data-sensor="TDS"') && !str_contains($html, 'tds-calibration-form') && !str_contains($html, 'name="tds_min"'), 'Removed TDS controls still render.');
verify(str_contains($html, 'ph-calibration-form') && str_contains($html, 'name="ph_min"'), 'Removing TDS also removed pH controls.');
verify(!in_array('tds', array_column($snapshot['alerts'], 'sensor_key'), true), 'Removed TDS remains in current alerts.');
verify($snapshot['unread_count'] === count(array_filter($snapshot['alerts'], fn($alert) => $alert['status'] === 'Active')), 'Removed TDS still contributes to unread alerts.');
$stored = Database::query('SELECT tds, tds_voltage, water_temperature FROM telemetry WHERE id = ?', [$withoutTds])->get_result()->fetch_assoc();
verify($stored['tds'] === null && $stored['tds_voltage'] === null && (float) $stored['water_temperature'] === 22.5, 'No-TDS firmware payload was not stored correctly.');
verify((int) Database::query("SELECT COUNT(*) total FROM alerts WHERE sensor_key = 'tds'")->get_result()->fetch_assoc()['total'] > 0, 'Historical TDS incidents were deleted.');
$report = (new Report())->summary(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1));
foreach ($report['days'] as $day) verify(!isset($day['sensors']['tds']), 'Removed TDS remains in daily reports.');
$_ENV['TDS_SENSOR_ENABLED'] = 'true';
verify(!in_array('tds', array_column($model->snapshot(1)['sensors'], 'key'), true), 'Obsolete configuration re-enabled TDS.');

// Firmware pH and its informational calibration must survive the full model path.
$_ENV['TDS_SENSOR_ENABLED'] = 'false';
$calibration = ['calibrated' => true, 'slope' => -5.909091, 'offset' => 21.966591, 'voltage_divider' => 2.0];
foreach ([0.0, 4.0, 6.86, 14.0] as $ph) {
    $id = $model->record(1, ['temperature' => 24, 'humidity' => 60, 'water_temperature' => 23,
        'ph' => $ph, 'ph_voltage' => 2.5565, 'diagnostics' => ['ph' => $calibration]]);
    $sensors = array_column($model->snapshot(1)['sensors'], null, 'key');
    verify($sensors['ph']['value'] === $ph, 'The model recalibrated or clamped device pH.');
    verify($sensors['ph']['calibrated'] === true && $sensors['ph']['calibration'] == $calibration + ['calibrated_at' => null], 'Calibration metadata did not survive storage.');
    verify($sensors['ph']['rawVoltage'] === 2.5565, 'The original voltage was multiplied again.');
    verify($sensors['water_temperature']['value'] === 23.0, 'Water temperature was not exposed.');
    $stored = Database::query('SELECT ph, tds, diagnostics FROM telemetry WHERE id = ?', [$id])->get_result()->fetch_assoc();
    verify((float) $stored['ph'] === $ph && $stored['tds'] === null, 'No-TDS calibrated reading was not stored correctly.');
    $history = $model->history(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1));
    verify((float) $history[0]['ph'] === $ph, 'History changed the device pH.');
}
$model->record(1, ['ph_voltage' => 4.6461, 'diagnostics' => ['ph' => $calibration]]);
$sensors = array_column($model->snapshot(1)['sensors'], null, 'key');
verify($sensors['ph']['value'] === 14.0 && $sensors['ph']['calibrated'] === true, 'Missing pH replaced the last valid reading or disabled calibration.');

// Exact ESP32 payload: verify calibrated pH, voltage, water temperature and diagnostics persist unchanged.
$actualCalibration = ['calibrated' => true, 'slope' => -5.909091, 'offset' => 21.96659, 'voltage_divider' => 2.0];
$actual = ['temperature' => 32.9, 'humidity' => 60.4, 'ph' => 6.634423, 'water_temperature' => 26.75,
    'ph_voltage' => 2.594675, 'diagnostics' => ['ph' => $actualCalibration + ['calibrated_at' => '2026-12-04']]];
$actualId = $model->record(1, $actual);
$stored = Database::query('SELECT temperature, humidity, ph, tds, water_temperature, ph_voltage, diagnostics FROM telemetry WHERE id = ?', [$actualId])->get_result()->fetch_assoc();
verify((float) $stored['temperature'] === 32.9 && (float) $stored['humidity'] === 60.4, 'Actual ESP32 air readings changed in storage.');
verify((float) $stored['ph'] === 6.634423 && (float) $stored['water_temperature'] === 26.75, 'Actual ESP32 water/pH readings changed in storage.');
verify($stored['tds'] === null && (float) $stored['ph_voltage'] === 2.594675, 'Actual no-TDS payload was not stored correctly.');
verify(json_decode($stored['diagnostics'], true) == ['ph' => $actualCalibration + ['calibrated_at' => '2026-12-04']], 'Actual pH diagnostics changed in storage.');
$history = $model->history(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1));
verify($history[0]['diagnostics']['ph']['offset'] === 21.96659 && (float) $history[0]['ph_voltage'] === 2.594675, 'History did not return pH diagnostics and voltage.');

echo "PASS: partial/no-TDS storage, exact ESP32 payload, snapshots, history, reports, alerts, and real zero readings. Temporary tables only.\n";
