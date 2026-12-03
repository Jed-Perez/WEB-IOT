<?php
declare(strict_types=1);

namespace App\Commands;

use App\Core\Backup;
use App\Core\Database as DB;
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
        $database = DB::query('SELECT DATABASE() name')->get_result()->fetch_assoc()['name'];
        $lock = 'gp-backup-' . substr(hash('sha256', $database), 0, 32);
        if (!(int) DB::query('SELECT GET_LOCK(?, 0) acquired', [$lock])->get_result()->fetch_assoc()['acquired']) {
            CLI::error('A GreenPulse backup is already running.');
            return 1;
        }

        try {
            $backup = new Backup();
            $path = $backup->create();
            $result = $backup->verifyRestore($path);
            $backup->prune();
            $detail = basename($path) . '; restore verified: ' . $result['tables'] . ' tables, ' . $result['rows'] . ' rows.';
            DB::query(
                "INSERT INTO maintenance_runs (job, last_run_at, status, detail)
                 VALUES ('backup', UTC_TIMESTAMP(), 'ok', ?)
                 ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), status = VALUES(status), detail = VALUES(detail)",
                [$detail],
            );
            CLI::write($detail, 'green');
            return 0;
        } catch (Throwable $error) {
            try {
                DB::query(
                    "INSERT INTO maintenance_runs (job, last_run_at, status, detail)
                     VALUES ('backup', UTC_TIMESTAMP(), 'failed', 'Backup or restore verification failed. Check server logs.')
                     ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), status = VALUES(status), detail = VALUES(detail)",
                );
            } catch (Throwable $recordError) {
                log_message('error', 'Could not record GreenPulse backup failure: ' . $recordError->getMessage());
            }

            log_message('error', (string) $error);
            CLI::error('Backup or restore verification failed. Check server logs.');
            return 1;
        } finally {
            DB::query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
