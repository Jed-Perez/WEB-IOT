<?php
declare(strict_types=1);

namespace App\Commands;

use App\Models\Notifications;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

final class GreenPulseNotifications extends BaseCommand
{
    protected $group = 'GreenPulse';
    protected $name = 'greenpulse:notifications';
    protected $description = 'Check greenhouse incidents and deliver queued notifications.';
    protected $usage = 'greenpulse:notifications';

    public function run(array $params)
    {
        try {
            $result = (new Notifications())->run();
        } catch (Throwable $error) {
            log_message('error', (string) $error);
            CLI::error('Notification processing failed. Check server logs.');
            return 1;
        }

        CLI::write(json_encode($result, JSON_THROW_ON_ERROR));
        return $result['status'] === 'warning' ? 1 : 0;
    }
}
