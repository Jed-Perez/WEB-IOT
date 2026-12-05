<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\{Database as DB, Mailer};

final class Notifications
{
    public static function recipients(array $config): array
    {
        $admins = array_column(DB::query("SELECT email FROM users WHERE role = 'Administrator' AND status = 'Active'")->get_result()->fetch_all(MYSQLI_ASSOC), 'email');
        $recipients = array_map(static fn($email) => strtolower(trim($email)), array_merge($admins, $config['recipients']));
        return array_values(array_unique(array_filter($recipients, fn($email) => filter_var($email, FILTER_VALIDATE_EMAIL))));
    }

    public function run(?callable $send = null, int $batchSize = 25): array
    {
        $config = (new \Config\GreenPulseOperations())->settings();
        $lock = 'gp-notifications-' . substr(hash('sha256', DB::query('SELECT DATABASE() db')->get_result()->fetch_assoc()['db']), 0, 32);
        if (!(int) DB::query('SELECT GET_LOCK(?, 0) acquired', [$lock])->get_result()->fetch_assoc()['acquired']) return ['status' => 'busy', 'sent' => 0, 'detail' => 'Notification processing is already running.'];
        try {
            $this->detect($config);
            DB::query('DELETE FROM rate_limits WHERE resets_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
            DB::query('DELETE FROM remember_tokens WHERE expires_at <= UTC_TIMESTAMP()');
            $recipients = self::recipients($config);
            if (!$config['notifications_enabled'] || (!$send && !Mailer::configured()) || !$recipients) {
                return $this->result('waiting', 0, !$config['notifications_enabled'] ? 'Alert emails are disabled. Enable NOTIFICATIONS_ENABLED in the server configuration.' : (!$send && !Mailer::configured() ? 'SMTP settings are incomplete. Configure SMTP on the server, then run Check SMTP.' : 'No valid alert recipient. Set ALERT_EMAILS or activate an administrator account with a valid email.'));
            }
            foreach (DB::query('SELECT * FROM notification_incidents WHERE resolved_at IS NULL')->get_result()->fetch_all(MYSQLI_ASSOC) as $incident) {
                $delay = match ($incident['kind']) { 'abnormal' => $config['abnormal_delay'], 'offline' => $config['offline_delay'], default => $config['command_delay'] };
                if (time() - strtotime($incident['started_at']) < $delay || (int) $incident['send_count'] >= $config['max_emails']) continue;
                if ($incident['last_queued_at'] && time() - strtotime($incident['last_queued_at']) < $config['repeat_seconds']) continue;
                Greenhouse::transaction(function () use ($incident, $recipients) {
                    $repeat = (int) $incident['send_count'] + 1;
                    foreach ($recipients as $email) DB::query('INSERT IGNORE INTO notification_deliveries (incident_id, recipient, repeat_number, generation, next_attempt_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())', [$incident['id'], $email, $repeat, $incident['generation']]);
                    DB::query('UPDATE notification_incidents SET send_count = ?, last_queued_at = UTC_TIMESTAMP() WHERE id = ?', [$repeat, $incident['id']]);
                });
            }
            $sent = 0; $failed = 0;
            // A process dying after SMTP acceptance can cause one duplicate on retry.
            // Persist per-recipient delivery and bound both retries and repeats.
            $batchSize = max(1, min(25, $batchSize));
            $pending = DB::query("SELECT d.*, i.message, i.kind FROM notification_deliveries d JOIN notification_incidents i ON i.id = d.incident_id WHERE d.status = 'pending' AND d.next_attempt_at <= UTC_TIMESTAMP() AND i.resolved_at IS NULL AND d.generation = i.generation ORDER BY d.id LIMIT $batchSize")->get_result()->fetch_all(MYSQLI_ASSOC);
            foreach ($pending as $delivery) {
                if (!in_array($delivery['recipient'], $recipients, true)) {
                    DB::query("UPDATE notification_deliveries SET status = 'cancelled' WHERE id = ?", [$delivery['id']]);
                    continue;
                }
                $recent = (int) DB::query("SELECT COUNT(*) total FROM notification_deliveries WHERE recipient = ? AND sent_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)", [$delivery['recipient']])->get_result()->fetch_assoc()['total'];
                if ($recent >= $config['hourly_limit']) {
                    DB::query('UPDATE notification_deliveries SET next_attempt_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE id = ?', [$delivery['id']]);
                    continue;
                }
                try {
                    $title = match ($delivery['kind']) {
                        'abnormal' => 'Sensor reading outside target',
                        'offline' => 'Greenhouse device offline',
                        'command' => 'Equipment command not confirmed',
                        default => 'Greenhouse alert',
                    };
                    $action = match ($delivery['kind']) {
                        'abnormal' => 'Review the current readings and growing targets. Check the sensor and greenhouse conditions, then address the condition outside the target range.',
                        'offline' => 'Check the controller power, Wi-Fi and internet connection. Confirm that new readings appear on the dashboard.',
                        'command' => 'Check the device connection and its reported equipment state before retrying. Do not assume the command was carried out.',
                        default => 'Review the alert log and current device readings.',
                    };
                    $body = $delivery['message'] . "\n\nAction needed: " . $action
                        . "\n\nOpen GreenPulse: " . url('dashboard')
                        . "\n\nSign in with your administrator account to review the alert. This email describes the stored incident; verify current conditions before acting.";
                    ($send ?? [new Mailer(), 'sendNotification'])($delivery['recipient'], 'GreenPulse | Action needed: ' . $title, $body);
                    DB::query("UPDATE notification_deliveries SET status = 'sent', attempts = attempts + 1, sent_at = UTC_TIMESTAMP(), last_error = NULL WHERE id = ?", [$delivery['id']]);
                    $sent++;
                } catch (\Throwable $error) {
                    error_log('GreenPulse notification delivery failed: ' . $error->getMessage());
                    $attempts = (int) $delivery['attempts'] + 1;
                    DB::query('UPDATE notification_deliveries SET status = ?, attempts = ?, next_attempt_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND), last_error = ? WHERE id = ?',
                        [$attempts >= 3 ? 'failed' : 'pending', $attempts, 300 * $attempts, 'SMTP delivery failed. Check mail configuration and server logs.', $delivery['id']]);
                    $failed++;
                }
            }
            return $this->result($failed ? 'warning' : 'ok', $sent, "$sent emails sent; $failed delivery attempts failed." . (!$pending ? ' No eligible alerts are due for delivery.' : ' Remaining queued deliveries are processed on the next run.'));
        } finally { DB::query('SELECT RELEASE_LOCK(?)', [$lock]); }
    }

    private function detect(array $config): void
    {
        $conditions = [];
        // An unresolved alert must still be delivered after a worker outage or stale telemetry.
        // Missing sensor updates do not mean the incident has recovered.
        $alerts = DB::query("SELECT a.*, d.name FROM alerts a JOIN devices d ON d.id = a.device_id WHERE a.status <> 'Resolved' AND a.level IN ('w', 'b')")->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($alerts as $alert) {
            if (!(new \Config\GreenPulseSensors())->enabled($alert['sensor_key'])) continue;
            $conditions['alert:' . $alert['id']] = ['abnormal', $alert['device_id'], $alert['name'] . ': ' . $alert['message'] . ' Last alert update: ' . $alert['updated_at'] . ' UTC. Review the dashboard for current readings.', $alert['created_at']];
        }
        $devices = DB::query('SELECT * FROM devices WHERE api_key_hash IS NOT NULL')->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($devices as $device) {
            $last = $device['last_seen_at'] ?? $device['created_at'];
            if (time() - strtotime($last) >= $config['fresh_seconds']) $conditions['offline:' . $device['id']] = ['offline', $device['id'], $device['name'] . ' has not contacted GreenPulse since ' . $last . ' UTC.', $last];
        }
        DB::query("UPDATE actuator_commands SET status = 'expired' WHERE status = 'pending' AND expires_at <= UTC_TIMESTAMP()");
        $commands = DB::query("SELECT c.*, a.device_id, a.name FROM actuator_commands c JOIN actuators a ON a.id = c.actuator_id WHERE c.status = 'expired' AND c.expires_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)")->get_result()->fetch_all(MYSQLI_ASSOC);
        foreach ($commands as $command) $conditions['command:' . $command['id']] = ['command', $command['device_id'], 'Command #' . $command['id'] . ' for ' . $command['name'] . ' expired without a device acknowledgment.', $command['expires_at']];
        Greenhouse::transaction(function () use ($conditions) {
            $existing = DB::query('SELECT * FROM notification_incidents FOR UPDATE')->get_result()->fetch_all(MYSQLI_ASSOC);
            $byKey = array_column($existing, null, 'incident_key');
            foreach ($conditions as $key => [$kind, $device, $message, $start]) {
                $old = $byKey[$key] ?? null;
                if (!$old) DB::query('INSERT INTO notification_incidents (incident_key, kind, device_id, message, started_at) VALUES (?, ?, ?, ?, ?)', [$key, $kind, $device, $message, $start]);
                elseif ($old['resolved_at']) DB::query('UPDATE notification_incidents SET message = ?, started_at = UTC_TIMESTAMP(), resolved_at = NULL, send_count = 0, last_queued_at = NULL, generation = generation + 1 WHERE id = ?', [$message, $old['id']]);
                else DB::query('UPDATE notification_incidents SET message = ? WHERE id = ?', [$message, $old['id']]);
            }
            foreach ($existing as $old) {
                if (!$old['resolved_at'] && !isset($conditions[$old['incident_key']])) {
                    DB::query('UPDATE notification_incidents SET resolved_at = UTC_TIMESTAMP() WHERE id = ?', [$old['id']]);
                    DB::query("UPDATE notification_deliveries SET status = 'cancelled' WHERE incident_id = ? AND status = 'pending'", [$old['id']]);
                }
            }
        });
    }

    private function result(string $status, int $sent, string $detail): array
    {
        DB::query("INSERT INTO maintenance_runs (job, last_run_at, status, detail) VALUES ('notifications', UTC_TIMESTAMP(), ?, ?) ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), status = VALUES(status), detail = VALUES(detail)", [$status, $detail]);
        return ['status' => $status, 'sent' => $sent, 'detail' => $detail];
    }
}
