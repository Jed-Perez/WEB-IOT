<?php
declare(strict_types=1);

namespace App\Commands;

use App\Core\Backup;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

final class GreenPulseRestoreVerify extends BaseCommand
{
    protected $group = 'GreenPulse';
    protected $name = 'greenpulse:restore-verify';
    protected $description = 'Verify a trusted backup by restoring it to a temporary database.';
    protected $usage = 'greenpulse:restore-verify <backup-file>';
    protected $arguments = [
        'backup-file' => 'Path to a trusted local GreenPulse backup.',
    ];

    public function run(array $params)
    {
        if (count($params) !== 1) {
            CLI::error('Usage: ' . $this->usage);
            return 2;
        }

        $result = (new Backup())->verifyRestore($params[0]);
        CLI::write(json_encode($result, JSON_THROW_ON_ERROR));
        return 0;
    }
}
