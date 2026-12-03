<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class GreenPulseOperations extends BaseConfig
{
    public function settings(): array
    {
        return [
            'notifications_enabled' => filter_var(env('NOTIFICATIONS_ENABLED', 'true'), FILTER_VALIDATE_BOOLEAN),
            'recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env('ALERT_EMAILS', ''))))),
            'abnormal_delay' => max(60, (int) env('ALERT_DELAY_SECONDS', 300)),
            'offline_delay' => max(120, (int) env('OFFLINE_DELAY_SECONDS', 300)),
            'command_delay' => max(30, (int) env('COMMAND_ALERT_DELAY_SECONDS', 60)),
            'repeat_seconds' => max(300, (int) env('ALERT_REPEAT_SECONDS', 3600)),
            'max_emails' => max(1, min(10, (int) env('ALERT_MAX_EMAILS', 3))),
            'hourly_limit' => max(1, min(100, (int) env('ALERT_HOURLY_LIMIT', 10))),
            'fresh_seconds' => 120,
            'backup_directory' => WRITEPATH . 'backups',
            'backup_keep' => max(2, (int) env('BACKUP_KEEP', 14)),
        ];
    }
}
