<?php
declare(strict_types=1);

namespace App\Commands;

use App\Core\Backup;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

final class GreenPulseRestore extends BaseCommand
{
    protected $group = 'GreenPulse';
    protected $name = 'greenpulse:restore';
    protected $description = 'Restore a trusted backup into a new recovery database.';
    protected $usage = 'greenpulse:restore <backup-file> <greenpulse_recovered_name>';
    protected $arguments = [
        'backup-file' => 'Path to a trusted local GreenPulse backup.',
        'greenpulse_recovered_name' => 'Name of a new recovery database.',
    ];

    public function run(array $params)
    {
        if (count($params) !== 2) {
            CLI::error('Usage: ' . $this->usage);
            return 2;
        }

        $result = (new Backup())->restore($params[0], $params[1]);
        CLI::write(json_encode($result, JSON_THROW_ON_ERROR));
        CLI::write('The application database was not changed. Update DB_DATABASE only after reviewing the recovered copy.');
        return 0;
    }
}
