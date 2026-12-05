<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\{ApiController, AccountSecurity, Database as DB, HttpException, Mailer, Operations, RateLimit, RememberLogin};
use App\Models\{Activity, Greenhouse, Notifications};

final class SecurityController extends ApiController
{
    public function confirm(): void
    {
        $user = $this->user(write: true);
        $input = $this->input();
        RateLimit::hit('confirm-user', (string) $user['id'], 5, 900);
        $hash = DB::query('SELECT password FROM users WHERE id = ?', [$user['id']])->get_result()->fetch_assoc()['password'];
        if (!is_string($input['password'] ?? null) || !password_verify($input['password'], $hash)) throw new HttpException(422, 'Incorrect password.');
        RateLimit::clear('confirm-user', (string) $user['id']);
        $_SESSION['password_confirmed_at'] = time();
        $this->json(['message' => 'Password confirmed for five minutes.']);
    }

    public function logoutAll(): void
    {
        $user = $this->user(write: true);
        AccountSecurity::requireConfirmation();
        Greenhouse::transaction(function () use ($user) {
            AccountSecurity::revoke((int) $user['id']);
            Activity::record((int) $user['id'], 'sessions.revoke_all', 'user', $user['id']);
        });
        RememberLogin::forget();
        $_SESSION = [];
        session_regenerate_id(true);
        $this->json(['message' => 'Signed out on all devices.', 'redirect' => url('login')]);
    }

    public function activity(): void
    {
        $this->user(admin: true);
        $before = isset($_GET['before']) ? $this->id($_GET['before']) : PHP_INT_MAX;
        $rows = DB::query('SELECT * FROM activity_log WHERE id < ? ORDER BY id DESC LIMIT 51', [$before])->get_result()->fetch_all(MYSQLI_ASSOC);
        $page = array_slice($rows, 0, 50);
        $this->json(['rows' => $page, 'next' => count($rows) > 50 ? (int) end($page)['id'] : null]);
    }

    public function operations(): void
    {
        $this->user(admin: true);
        $this->json((new Operations())->status());
    }

    public function runOperation(): void
    {
        $user = $this->user(admin: true, write: true);
        $job = $this->input()['job'] ?? null;
        if (!in_array($job, ['smtp', 'test-email', 'notifications', 'backup'], true)) throw new HttpException(422, 'Choose a valid maintenance action.');
        RateLimit::hit('operations-' . $job, 'greenhouse', $job === 'notifications' ? 6 : 3, $job === 'backup' ? 3600 : 300);
        Activity::record((int) $user['id'], 'operations.request', 'maintenance', $job);
        // Browser jobs use bounded email batches; scheduled CLI runs can process more.
        @set_time_limit(120);
        session_write_close();
        $operations = new Operations();
        try {
            $result = match ($job) {
                'smtp' => $operations->checkMail(),
                'backup' => $operations->backup(),
                'notifications' => (new Notifications())->run(batchSize: 3),
                'test-email' => $this->sendTestEmail($user),
            };
        } catch (\Throwable $error) {
            log_message('error', 'Maintenance action failed (' . $job . '): ' . $error->getMessage());
            $result = Operations::record($job, 'failed', 'The action failed. Check SMTP settings, database access and server logs before retrying.');
        }
        Activity::record((int) $user['id'], 'operations.result', 'maintenance', $job, after: ['status' => $result['status']]);
        $this->json($result);
    }

    private function sendTestEmail(array $user): array
    {
        // The recipient is the authenticated administrator, never a submitted address.
        (new Mailer())->sendNotification($user['email'], 'GreenPulse | Email delivery test',
            'You requested this test from Email & backups. GreenPulse successfully submitted this message using the configured SMTP server.');
        return Operations::record('test-email', 'ok', 'Test email accepted by SMTP for your account. Check your inbox and spam folder.');
    }
}
