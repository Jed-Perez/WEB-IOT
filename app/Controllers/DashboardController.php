<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Models\User;
use App\Models\SensorThreshold;

final class DashboardController extends Controller
{
    public function index(): void
    {
        if (!isset($_SESSION['user_id'])) {
            gp_redirect('');
        }

        $user = \App\Core\AccountSecurity::current();
        if ($user === null) {
            $_SESSION = [];
            session_destroy();
            gp_redirect('');
        }

        $thresholds = (new SensorThreshold())->all();
        $this->render('dashboard/index', [
            'user' => $user,
            'thresholds' => $thresholds,
            'csrfToken' => $this->csrfToken(),
            'isAdmin' => ($user['role'] ?? '') === 'Administrator',
            'notice' => $_SESSION['dashboard_notice'] ?? ''
        ], 'dashboard');
        unset($_SESSION['dashboard_notice']);
    }

    public function updateThresholds(): void
    {
        $user = \App\Core\AccountSecurity::current();
        if ($user === null) gp_redirect('');
        if (($user['role'] ?? '') !== 'Administrator') {
            http_response_code(403);
            $_SESSION['dashboard_notice'] = 'Only administrators can change sensor thresholds.';
            gp_redirect('dashboard');
        }
        if (!$this->hasValidCsrfToken()) {
            $_SESSION['dashboard_notice'] = 'Your session expired. Please try again.';
            gp_redirect('dashboard');
        }
        \App\Core\AccountSecurity::requireConfirmation();
        $values = [];
        foreach ((new SensorThreshold())->all() as $sensor) {
            $key = $sensor['key'];
            $low = filter_var($_POST[$key . '_min'] ?? null, FILTER_VALIDATE_FLOAT);
            $high = filter_var($_POST[$key . '_max'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($low === false || $high === false || $low >= $high || $low < $sensor['min'] || $high > $sensor['max']) {
                $_SESSION['dashboard_notice'] = 'Check each threshold: minimum must be lower than maximum and within the sensor range.';
                gp_redirect('dashboard');
            }
            $values[$key] = [$low, $high];
        }
        (new SensorThreshold())->updateAll($values, (int) $user['id']);
        $_SESSION['dashboard_notice'] = 'Sensor thresholds saved.';
        gp_redirect('dashboard');
    }

    private function csrfToken(): string
    {
        if (!isset($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf_token'];
    }

    private function hasValidCsrfToken(): bool
    {
        return isset($_SESSION['csrf_token'], $_POST['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], (string) $_POST['csrf_token']);
    }
}
