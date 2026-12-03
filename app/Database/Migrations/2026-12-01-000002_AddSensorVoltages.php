<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddSensorVoltages extends Migration
{
    public function up()
    {
        // Result metadata avoids SHOW COLUMNS, which crashes this local MariaDB build.
        $fields = $this->db->query('SELECT * FROM telemetry LIMIT 0')->getFieldNames();
        foreach (['ph_voltage', 'tds_voltage'] as $column) {
            if (!in_array($column, $fields, true)) {
                $this->db->query("ALTER TABLE telemetry ADD COLUMN $column DECIMAL(7,4) NULL");
            }
        }
    }

    public function down()
    {
        $this->db->query('ALTER TABLE telemetry DROP COLUMN ph_voltage, DROP COLUMN tds_voltage');
    }
}
