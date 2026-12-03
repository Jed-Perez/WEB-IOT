<?php

namespace App\Commands;

use App\Database\Migrations\ImproveSensorReliability;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class GreenPulseSensorUpgrade extends BaseCommand
{
    protected $group = 'GreenPulse';
    protected $name = 'greenpulse:sensor-upgrade';
    protected $description = 'Add water temperature, probe diagnostics and persistent sensor alert tracking.';

    public function run(array $params)
    {
        // Support existing installations without CI migration history.
        require_once APPPATH . 'Database/Migrations/2026-12-02-000001_ImproveSensorReliability.php';
        (new ImproveSensorReliability())->up();
        CLI::write('Sensor reliability upgrade applied. Existing readings preserved.', 'green');
    }
}
