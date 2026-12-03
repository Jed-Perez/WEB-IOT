<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class GreenPulseSensors extends BaseConfig
{
    public function settings(): array
    {
        return [
            'stale_seconds' => max(30, min(600, (int) env('SENSOR_STALE_SECONDS', 120))),
            'alert_seconds' => max(0, min(3600, (int) env('SENSOR_ALERT_SECONDS', 60))),
            'recovery_seconds' => max(0, min(3600, (int) env('SENSOR_RECOVERY_SECONDS', 60))),
        ];
    }
}
