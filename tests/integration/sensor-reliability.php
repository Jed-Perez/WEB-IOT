<?php
// Temporary tables only; run after greenpulse:sensor-upgrade.
define('ENVIRONMENT', 'development');
define('FCPATH', dirname(__DIR__, 2) . '/public/');
require dirname(__DIR__, 2) . '/app/Config/Paths.php';
$paths = new Config\Paths();
require $paths->systemDirectory . '/Boot.php';
CodeIgniter\Boot::bootConsole($paths);
date_default_timezone_set('UTC');

use App\Core\Database as DB;
use App\Models\Greenhouse;
use App\Models\Report;

function verify(bool $pass, string $message): void { if (!$pass) throw new RuntimeException($message); }
$db = DB::connection();
foreach (['devices', 'telemetry', 'telemetry_ranges', 'alerts', 'actuators', 'actuator_commands', 'actuator_state_history', 'sensor_thresholds', 'sensor_alert_state'] as $table) {
    $db->query("CREATE TEMPORARY TABLE gp_reliability_$table LIKE $table");
    $db->query("ALTER TABLE gp_reliability_$table RENAME TO $table");
}
$db->query("INSERT INTO devices (id, name) VALUES (1, 'Alert tests'), (2, 'History tests')");
$db->query("INSERT INTO sensor_thresholds (sensor_key, display_name, unit, scale_min, scale_max, ideal_min, ideal_max, decimals, display_order) VALUES
    ('ph', 'pH', '', 0, 14, 5.5, 6.5, 2, 1), ('water_temperature', 'Water temperature', 'C', 0, 50, 18, 24, 1, 2)");
$_ENV['SENSOR_ALERT_SECONDS'] = 60;
$_ENV['SENSOR_RECOVERY_SECONDS'] = 60;
$_ENV['SENSOR_STALE_SECONDS'] = 120;
$model = new Greenhouse();
$model->record(1, ['ph' => 9, 'water_temperature' => 22.5, 'diagnostics' => ['ph' => ['calibrated' => true, 'calibrated_at' => '2026-12-01']]]);
$snapshot = $model->snapshot(1);
$sensors = array_column($snapshot['sensors'], null, 'key');
verify($sensors['water_temperature']['value'] === 22.5 && $sensors['ph']['calibrated'] === true, 'Measurement/diagnostics lost.');
verify($sensors['ph']['calibrated_at'] === '2026-12-01' && $sensors['water_temperature']['recorded_at'] !== null, 'Dates lost.');
verify(count($snapshot['alerts']) === 0, 'One abnormal sample created an alert.');
$db->query("UPDATE sensor_alert_state SET since_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 SECOND) WHERE device_id = 1 AND sensor_key = 'ph'");
$model->record(1, ['ph' => 9]);
verify(count($model->snapshot(1)['alerts']) === 1, 'Persistent abnormal reading did not alert.');
$model->record(1, ['ph' => 9]);
verify(count($model->snapshot(1)['alerts']) === 1, 'Duplicate active incident.');
$model->record(1, ['water_temperature' => 22]);
verify($model->snapshot(1)['alerts'][0]['status'] === 'Active', 'Missing sensor resolved alert.');
$model->record(1, ['ph' => 6]);
verify($model->snapshot(1)['alerts'][0]['status'] === 'Active', 'One normal sample resolved alert.');
$db->query("UPDATE sensor_alert_state SET since_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 SECOND) WHERE device_id = 1 AND sensor_key = 'ph'");
$model->record(1, ['ph' => 6]);
verify($model->snapshot(1)['alerts'][0]['status'] === 'Resolved', 'Sustained recovery did not resolve.');
$model->record(1, ['ph' => 9]);
$db->query("UPDATE sensor_alert_state SET since_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 200 SECOND), last_seen_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 130 SECOND) WHERE device_id = 1 AND sensor_key = 'ph'");
$model->record(1, ['ph' => 9]);
verify(count($model->snapshot(1)['alerts']) === 1, 'Stale gap counted as continuous abnormal time.');
$db->query("UPDATE sensor_alert_state SET since_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 SECOND) WHERE device_id = 1 AND sensor_key = 'ph'");
$model->record(1, ['ph' => 3]);
verify(count($model->snapshot(1)['alerts']) === 1, 'Switching high to low failed to restart persistence.');
$db->query("UPDATE sensor_alert_state SET since_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 SECOND) WHERE device_id = 1 AND sensor_key = 'ph'");
$db->query("UPDATE sensor_thresholds SET ideal_min = 5.6 WHERE sensor_key = 'ph'");
$model->record(1, ['ph' => 3]);
verify(count($model->snapshot(1)['alerts']) === 1, 'Changed thresholds failed to restart persistence.');

// >1,000 samples plus old readings and empty intervals across the requested span.
$now = time();
$db->begin_transaction();
for ($i = 0; $i < 1205; $i++) DB::query('INSERT INTO telemetry (device_id, ph, water_temperature, recorded_at) VALUES (2, ?, ?, ?)', [6, 22, gmdate('Y-m-d H:i:s', $now - 50000 + $i * 30)]);
DB::query('INSERT INTO telemetry (device_id, ph, water_temperature, recorded_at) VALUES (2, ?, ?, ?)', [0, 0, gmdate('Y-m-d H:i:s', $now - 6 * 86400)]);
DB::query('INSERT INTO telemetry (device_id, ph, water_temperature, recorded_at) VALUES (2, NULL, NULL, ?)', [gmdate('Y-m-d H:i:s', $now - 3 * 86400)]);
$db->commit();
foreach ([1 => 300, 7 => 3600, 30 => 86400] as $days => $bucket) {
    $history = $model->chartHistory(2, gmdate('Y-m-d H:i:s', $now - $days * 86400), gmdate('Y-m-d H:i:s', $now + 1));
    verify($history['bucket_seconds'] === $bucket, 'Wrong history interval.');
    verify($history['sample_count'] === ($days === 1 ? 1205 : 1207), 'History truncated or lost samples.');
    verify(count($history['recent_rows']) === 100, 'Recent raw readings not bounded.');
    verify(count(array_filter($history['rows'], fn($row) => $row['ph'] === null)) > 0, 'Empty intervals became false readings.');
    if ($days > 1) verify(count(array_filter($history['rows'], fn($row) => $row['ph'] === 0.0 && $row['water_temperature'] === 0.0)) === 1, 'Old zero reading omitted.');
}
$report = (new Report())->summary(2, gmdate('Y-m-d H:i:s', $now - 7 * 86400), gmdate('Y-m-d H:i:s', $now + 1));
verify(array_sum(array_map(fn($day) => $day['sensors']['water_temperature']['count'], $report['days'])) === 1206, 'Water temperature report omitted samples.');
echo "PASS: water temperature, metadata, alert persistence/recovery/gaps, complete 1/7/30-day charts, raw history and reports. Temporary tables only.\n";
