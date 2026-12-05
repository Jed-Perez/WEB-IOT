<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Notifications;

final class Operations
{
    public function status(): array
    {
        $config = (new \Config\GreenPulseOperations())->settings();
        $recipients = Notifications::recipients($config);
        $directory = $config['backup_directory'];
        $files = glob($directory . '/greenpulse-*.jsonl.gz') ?: [];
        rsort($files);
        return [
            'email' => ['configured' => Mailer::configured(), 'enabled' => $config['notifications_enabled'],
                'recipient_count' => count($recipients), 'recipient_source' => $config['recipients'] ? 'Active administrators and additional alert recipients' : 'Active administrators'],
            'backup' => ['writable' => is_dir($directory) ? is_writable($directory) : is_writable(dirname($directory)),
                'keep' => $config['backup_keep'], 'count' => count($files),
                'files' => array_map(static fn($file) => ['name' => basename($file), 'bytes' => filesize($file),
                    'created_at' => gmdate('Y-m-d H:i:s', filemtime($file)), 'checksum_present' => is_file($file . '.sha256')], array_slice($files, 0, 20))],
            'runs' => Database::query('SELECT * FROM maintenance_runs ORDER BY job')->get_result()->fetch_all(MYSQLI_ASSOC),
            'deliveries' => Database::query('SELECT d.id, d.recipient, d.status, d.attempts, d.sent_at, d.last_error, i.kind, i.message FROM notification_deliveries d JOIN notification_incidents i ON i.id = d.incident_id ORDER BY d.id DESC LIMIT 50')->get_result()->fetch_all(MYSQLI_ASSOC),
        ];
    }

    public static function record(string $job, string $status, string $detail): array
    {
        Database::query('INSERT INTO maintenance_runs (job, last_run_at, status, detail) VALUES (?, UTC_TIMESTAMP(), ?, ?) ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), status = VALUES(status), detail = VALUES(detail)', [$job, $status, $detail]);
        return ['status' => $status, 'detail' => $detail];
    }

    public function checkMail(): array
    {
        try {
            (new Mailer())->checkConnection();
            return self::record('smtp', 'ok', 'SMTP connection and authentication succeeded. No email was sent.');
        } catch (\Throwable $error) {
            log_message('error', 'SMTP check failed: ' . $error->getMessage());
            return self::record('smtp', 'failed', 'SMTP check failed. Verify SMTP host, port, encryption, username and password, and the server internet connection.');
        }
    }

    public function backup(): array
    {
        $database = Database::query('SELECT DATABASE() name')->get_result()->fetch_assoc()['name'];
        $lock = 'gp-backup-' . substr(hash('sha256', $database), 0, 32);
        if (!(int) Database::query('SELECT GET_LOCK(?, 0) acquired', [$lock])->get_result()->fetch_assoc()['acquired']) {
            return ['status' => 'busy', 'detail' => 'A backup is already running. Refresh status shortly.'];
        }
        try {
            $backup = new Backup();
            $path = $backup->create();
            $result = $backup->verifyRestore($path);
            $detail = basename($path) . '; restore verified: ' . $result['tables'] . ' tables, ' . $result['rows'] . ' rows.';
            // Prune only after the new backup has been successfully restored and checked.
            $backup->prune();
            return self::record('backup', 'ok', $detail);
        } catch (\Throwable $error) {
            log_message('error', 'Backup or restore verification failed: ' . $error->getMessage());
            return self::record('backup', 'failed', 'Backup or restore verification failed. Check backup folder permissions, free disk space, database CREATE/DROP permissions and server logs.');
        } finally {
            Database::query('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
