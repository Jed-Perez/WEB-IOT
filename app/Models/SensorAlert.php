<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database as DB;

final class SensorAlert
{
    // Called inside the device's telemetry transaction; its device row is locked.
    public static function observe(int $deviceId, array $sensor, ?float $value): void
    {
        $settings = (new \Config\GreenPulseSensors())->settings();
        $now = time();
        $condition = $value === null ? null : ($value < $sensor['low'] ? 'low' : ($value > $sensor['high'] ? 'high' : 'normal'));
        $previous = DB::query('SELECT * FROM sensor_alert_state WHERE device_id = ? AND sensor_key = ?', [$deviceId, $sensor['key']])->get_result()->fetch_assoc();
        $continuous = $previous && $previous['condition_key'] === $condition && $condition !== null
            && $now - strtotime($previous['last_seen_at']) <= $settings['stale_seconds']
            && (float) $previous['ideal_min'] === (float) $sensor['low'] && (float) $previous['ideal_max'] === (float) $sensor['high'];
        $since = $continuous ? $previous['since_at'] : ($condition === null ? null : gmdate('Y-m-d H:i:s', $now));
        DB::query('INSERT INTO sensor_alert_state (device_id, sensor_key, condition_key, since_at, last_seen_at, ideal_min, ideal_max)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?) ON DUPLICATE KEY UPDATE condition_key = VALUES(condition_key), since_at = VALUES(since_at),
            last_seen_at = VALUES(last_seen_at), ideal_min = VALUES(ideal_min), ideal_max = VALUES(ideal_max)',
            [$deviceId, $sensor['key'], $condition, $since, $sensor['low'], $sensor['high']]);
        // Unavailable readings interrupt persistence, but never resolve an incident.
        if ($condition === null) return;
        $open = DB::query("SELECT id FROM alerts WHERE device_id = ? AND sensor_key = ? AND status <> 'Resolved' ORDER BY id DESC LIMIT 1", [$deviceId, $sensor['key']])->get_result()->fetch_assoc();
        if ($condition === 'normal') {
            if ($now - strtotime($since) >= $settings['recovery_seconds']) {
                DB::query("UPDATE alerts SET status = 'Resolved', updated_at = UTC_TIMESTAMP() WHERE device_id = ? AND sensor_key = ? AND status <> 'Resolved'", [$deviceId, $sensor['key']]);
            }
            return;
        }
        $message = $sensor['name'] . ': ' . $value . ' ' . $sensor['unit'] . '; ideal range ' . $sensor['low'] . ' - ' . $sensor['high'] . '.';
        if ($open) {
            DB::query('UPDATE alerts SET message = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$message, $open['id']]);
        } elseif ($now - strtotime($since) >= $settings['alert_seconds']) {
            DB::query('INSERT INTO alerts (device_id, sensor_key, message, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())', [$deviceId, $sensor['key'], $message]);
        }
    }
}
