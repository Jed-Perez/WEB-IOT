<?php
declare(strict_types=1);

namespace App\Commands;

use App\Core\Operations;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

final class GreenPulseBackup extends BaseCommand
{
    protected $group = 'GreenPulse';
    protected $name = 'greenpulse:backup';
    protected $description = 'Create and verify a GreenPulse database backup.';
    protected $usage = 'greenpulse:backup';

    public function run(array $params)
    {
        try {
            $result = (new Operations())->backup();
            CLI::write($result['detail'], $result['status'] === 'ok' ? 'green' : 'red');
            return $result['status'] === 'ok' ? 0 : 1;
        } catch (Throwable $error) {
            log_message('error', (string) $error);
            CLI::error('Backup or restore verification failed. Check server logs.');
            return 1;
        }
    }
}
