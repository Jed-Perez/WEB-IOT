<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class GreenPulseMail extends BaseConfig
{
    public function settings(): array
    {
        return [
            'host' => env('SMTP_HOST', 'smtp.gmail.com'),
            'port' => (int) env('SMTP_PORT', 587),
            'encryption' => strtolower((string) env('SMTP_ENCRYPTION', 'tls')),
            'username' => (string) env('SMTP_USERNAME', ''),
            'password' => (string) env('SMTP_PASSWORD', ''),
            'from_email' => (string) env('SMTP_FROM_EMAIL', ''),
            'from_name' => (string) env('SMTP_FROM_NAME', 'GreenPulse'),
        ];
    }
}
