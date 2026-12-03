<?php

namespace App\Commands;

use App\Database\Migrations\AllowPartialTelemetry;
use App\Database\Migrations\AddSensorVoltages;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class GreenPulseTelemetryUpgrade extends BaseCommand
{
    protected $group = 'GreenPulse';
    protected $name = 'greenpulse:telemetry-upgrade';
    protected $description = 'Enable partial sensor readings and raw voltages without changing stored readings.';

    public function run(array $params)
    {
        // Older installations already have the tables but no CI migration history.
        // Run only this idempotent upgrade instead of recreating their schema.
        require_once APPPATH . 'Database/Migrations/2026-12-01-000001_AllowPartialTelemetry.php';
        (new AllowPartialTelemetry())->up();
        require_once APPPATH . 'Database/Migrations/2026-12-01-000002_AddSensorVoltages.php';
        (new AddSensorVoltages())->up();
        CLI::write('Partial telemetry and raw sensor voltages enabled. Existing readings are preserved.', 'green');
    }
}
