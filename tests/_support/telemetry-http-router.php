<?php
// Test-only front controller. Launch with tests/integration/telemetry-api.test.cjs.
// Each request shadows production tables with connection-local temporary tables.
// No test readings, keys, commands, or alerts are written to real tables.
if (PHP_SAPI !== 'cli-server' || getenv('GREENPULSE_HTTP_TEST') !== '1') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
\CodeIgniter\Events\Events::on('pre_system', static function (): void {
    $db = \App\Core\Database::connection();
    foreach (['devices', 'telemetry', 'telemetry_ranges', 'alerts', 'sensor_thresholds', 'sensor_alert_state'] as $table) {
        $db->query("CREATE TEMPORARY TABLE `gp_http_$table` LIKE `$table`");
        $db->query("ALTER TABLE `gp_http_$table` RENAME TO `$table`");
    }
    \App\Core\Database::query('INSERT INTO devices (id, name, api_key_hash) VALUES (1, ?, ?)',
        ['HTTP test device', hash('sha256', str_repeat('a', 64))]);
    $db->query("INSERT INTO sensor_thresholds (sensor_key, display_name, unit, scale_min, scale_max, ideal_min, ideal_max, decimals, display_order) VALUES
        ('temperature', 'Temperature', 'C', 10, 40, 18, 24, 1, 1),
        ('humidity', 'Humidity', '%', 30, 100, 50, 70, 0, 2),
        ('ph', 'pH level', '', 0, 14, 5.5, 6.5, 2, 3),
        ('tds', 'TDS', 'ppm', 0, 1500, 560, 840, 0, 4),
        ('water_temperature', 'Water temperature', 'C', 0, 50, 18, 24, 1, 5)");
    $_ENV['TDS_SENSOR_ENABLED'] = 'false';
}, 1);

// Use the application's actual router, controller, auth, error handler and model.
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/public/index.php';
require $root . '/public/index.php';
