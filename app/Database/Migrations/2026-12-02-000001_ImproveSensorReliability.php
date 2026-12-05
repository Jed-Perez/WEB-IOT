<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class ImproveSensorReliability extends Migration
{
    public function up()
    {
        $fields = $this->db->query('SELECT * FROM telemetry LIMIT 0')->getFieldNames();
        foreach (['water_temperature' => 'DECIMAL(5,2) NULL', 'diagnostics' => 'TEXT NULL'] as $name => $definition) {
            if (!in_array($name, $fields, true)) $this->db->query("ALTER TABLE telemetry ADD COLUMN $name $definition");
        }
        $this->db->query("INSERT IGNORE INTO sensor_thresholds
            (sensor_key, display_name, unit, scale_min, scale_max, ideal_min, ideal_max, decimals, display_order)
            VALUES ('water_temperature', 'Water temperature', 'C', 0, 50, 18, 24, 1, 5)");
        $this->db->query("CREATE TABLE IF NOT EXISTS sensor_alert_state (
            device_id INT NOT NULL, sensor_key VARCHAR(32) NOT NULL,
            condition_key VARCHAR(8) NULL, since_at DATETIME NULL, last_seen_at DATETIME NOT NULL,
            ideal_min DECIMAL(10,2) NOT NULL, ideal_max DECIMAL(10,2) NOT NULL,
            PRIMARY KEY (device_id, sensor_key),
            CONSTRAINT fk_sensor_alert_state_device FOREIGN KEY (device_id) REFERENCES devices(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down()
    {
        $stored = $this->db->query('SELECT COUNT(*) AS total FROM telemetry
            WHERE water_temperature IS NOT NULL OR diagnostics IS NOT NULL')->getRowArray();
        $alertState = $this->db->query('SELECT COUNT(*) AS total FROM sensor_alert_state')->getRowArray();
        if ((int) $stored['total'] > 0 || (int) $alertState['total'] > 0) {
            throw new \RuntimeException('Cannot remove water-temperature or diagnostic columns while these readings or alert states are stored.');
        }
        $this->db->query('DROP TABLE IF EXISTS sensor_alert_state');
        $this->db->query("DELETE FROM sensor_thresholds WHERE sensor_key = 'water_temperature'");
        $this->db->query('ALTER TABLE telemetry DROP COLUMN water_temperature, DROP COLUMN diagnostics');
    }
}
