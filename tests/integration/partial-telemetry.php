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
    ('tds', 'TDS', 'ppm', 0, 1500, 560, 840, 0, 4)");
$db->query("INSERT INTO devices (id, name) VALUES (1, 'Temporary integration test')");
$_ENV['SENSOR_ALERT_SECONDS'] = 0;
$_ENV['SENSOR_RECOVERY_SECONDS'] = 0;
$model = new Greenhouse();
$full = $model->record(1, ['temperature' => 23, 'humidity' => 60, 'ph' => 10, 'tds' => 700]);
$partial = $model->record(1, ['temperature' => 24, 'humidity' => 65, 'ph' => null, 'ph_voltage' => 2.1, 'tds_voltage' => 1.23]);
Database::query('UPDATE telemetry SET recorded_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND) WHERE id = ?', [$full]);
Database::query('UPDATE telemetry SET recorded_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 SECOND) WHERE id = ?', [$partial]);

$snapshot = $model->snapshot(1);
$sensors = array_column($snapshot['sensors'], null, 'key');
verify($sensors['temperature']['value'] === 24.0, 'Temperature was lost.');
verify($sensors['humidity']['value'] === 65.0, 'Humidity was lost.');
verify($sensors['ph']['value'] === null && $sensors['tds']['value'] === null, 'Missing readings became zero or stale values.');
verify($sensors['ph']['rawVoltage'] === 2.1 && $sensors['tds']['rawVoltage'] === 1.23, 'Raw voltages were lost or treated as calibrated readings.');
verify($sensors['ph']['minDay'] === 10.0, 'Missing readings polluted daily minimum.');
verify(count($snapshot['alerts']) === 1 && $snapshot['alerts'][0]['status'] === 'Active', 'Missing pH changed its existing alert.');
$history = $model->history(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1));
verify($history[0]['ph'] === null, 'History lost null readings.');
verify((float) $history[0]['tds_voltage'] === 1.23, 'History lost raw voltage.');
$report = (new Report())->summary(1, gmdate('Y-m-d H:i:s', time() - 300), gmdate('Y-m-d H:i:s', time() + 1));
$phCount = 0;
$temperatureCount = 0;
foreach ($report['days'] as $day) {
    $phCount += $day['sensors']['ph']['count'];
    $temperatureCount += $day['sensors']['temperature']['count'];
    if ($day['sensors']['ph']['count']) verify($day['sensors']['ph']['average'] === 10.0, 'Missing pH polluted the report average.');
}
verify($phCount === 1 && $temperatureCount === 2, 'Report counted missing measurements.');
$model->record(1, ['tds' => 0]);
$sensors = array_column($model->snapshot(1)['sensors'], null, 'key');
verify($sensors['tds']['value'] === 0.0 && $sensors['temperature']['value'] === null, 'Zero or unavailable sensor handling regressed.');
verify($sensors['tds']['rawVoltage'] === null, 'An old raw voltage was carried forward.');
$alertCount = count($model->snapshot(1)['alerts']);
$model->record(1, ['ph_voltage' => 0, 'tds_voltage' => 1.23]);
$rawSnapshot = $model->snapshot(1);
$sensors = array_column($rawSnapshot['sensors'], null, 'key');
verify($sensors['ph']['rawVoltage'] === 0.0 && $sensors['tds']['rawVoltage'] === 1.23, 'Raw-only packet was not stored.');
verify($sensors['ph']['value'] === null && $sensors['tds']['value'] === null, 'Voltage became a pH/ppm measurement.');
verify(count($rawSnapshot['alerts']) === $alertCount, 'Raw voltages triggered calibrated sensor alerts.');
echo "PASS: partial/raw storage, snapshots, history, reports, alerts, and real zero readings. Temporary tables only.\n";
