<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddSensorVoltages extends Migration
{
    public function up()
    {
        // Result metadata avoids SHOW COLUMNS, which crashes this local MariaDB build.
        $fields = $this->db->query('SELECT * FROM telemetry LIMIT 0')->getFieldNames();
        if (in_array('ph_voltage', $fields, true)) {
            $this->db->query('ALTER TABLE telemetry MODIFY ph_voltage DECIMAL(8,6) NULL');
        } else {
            $this->db->query('ALTER TABLE telemetry ADD COLUMN ph_voltage DECIMAL(8,6) NULL');
        }
        if (!in_array('tds_voltage', $fields, true)) {
            $this->db->query('ALTER TABLE telemetry ADD COLUMN tds_voltage DECIMAL(7,4) NULL');
        }
    }

    public function down()
    {
        $stored = $this->db->query('SELECT COUNT(*) AS total FROM telemetry
            WHERE ph_voltage IS NOT NULL OR tds_voltage IS NOT NULL')->getRowArray();
        if ((int) $stored['total'] > 0) {
            throw new \RuntimeException('Cannot remove sensor voltage columns while historical voltage readings are stored.');
        }
        $this->db->query('ALTER TABLE telemetry DROP COLUMN ph_voltage, DROP COLUMN tds_voltage');
    }
}
