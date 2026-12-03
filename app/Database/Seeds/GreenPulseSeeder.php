<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class GreenPulseSeeder extends Seeder
{
    public function run()
    {
        $this->db->query(
            "INSERT INTO sensor_thresholds
                (sensor_key, display_name, unit, scale_min, scale_max, ideal_min, ideal_max, decimals, display_order)
             VALUES
                ('temperature', 'Temperature', 'C', 10, 40, 18, 24, 1, 1),
                ('humidity', 'Humidity', '%', 30, 100, 50, 70, 0, 2),
                ('ph', 'pH level', '', 4, 9, 5.5, 6.5, 1, 3),
                ('tds', 'TDS', 'ppm', 0, 1500, 560, 840, 0, 4),
                ('water_temperature', 'Water temperature', 'C', 0, 50, 18, 24, 1, 5)
             ON DUPLICATE KEY UPDATE sensor_key = VALUES(sensor_key)"
        );
        $this->db->query("INSERT IGNORE INTO devices (id, name) VALUES (1, 'Greenhouse A controller')");
        $this->db->query(
            "INSERT IGNORE INTO actuators (id, device_id, name, max_seconds, cooldown_seconds)
             VALUES (1, 1, 'Cooling fan', 120, 15)"
        );
    }
}
