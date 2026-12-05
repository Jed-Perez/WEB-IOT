<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AllowPartialTelemetry extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE telemetry
            MODIFY temperature DECIMAL(7,2) NULL,
            MODIFY humidity DECIMAL(7,2) NULL,
            MODIFY ph DECIMAL(9,6) NULL,
            MODIFY tds DECIMAL(9,2) NULL');
    }

    public function down()
    {
        $missing = $this->db->query('SELECT COUNT(*) AS total FROM telemetry
            WHERE temperature IS NULL OR humidity IS NULL OR ph IS NULL OR tds IS NULL OR ph <> ROUND(ph, 2)')->getRowArray();
        if ((int) $missing['total'] > 0) {
            throw new \RuntimeException('Cannot roll back partial or full-precision pH telemetry while such readings are stored.');
        }
        $this->db->query('ALTER TABLE telemetry
            MODIFY temperature DECIMAL(7,2) NOT NULL,
            MODIFY humidity DECIMAL(7,2) NOT NULL,
            MODIFY ph DECIMAL(7,2) NOT NULL,
            MODIFY tds DECIMAL(9,2) NOT NULL');
    }
}
