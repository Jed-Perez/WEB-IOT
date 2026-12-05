<?php
// Connection-local tables and fake SMTP/backup transports: no real emails or data changes.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

final class OperationsTestMailer
{
    public static bool $fail = false;
    public static function configured(): bool { return true; }
    public function checkConnection(): void { if (self::$fail) throw new RuntimeException('Simulated failure'); }
}
final class OperationsTestBackup
{
    public static array $calls = [];
    public static bool $fail = false;
    public function create(): string { self::$calls[] = 'create'; return 'greenpulse-test.jsonl.gz'; }
    public function verifyRestore(string $path): array
    {
        self::$calls[] = 'verify';
        if (self::$fail) throw new RuntimeException('Simulated verification failure');
        return ['tables' => 2, 'rows' => 4];
    }
    public function prune(): void { self::$calls[] = 'prune'; }
}
class_alias(OperationsTestMailer::class, 'App\\Core\\Mailer');
class_alias(OperationsTestBackup::class, 'App\\Core\\Backup');
define('ENVIRONMENT', 'development');
define('FCPATH', dirname(__DIR__, 2) . '/public/');
require dirname(__DIR__, 2) . '/app/Config/Paths.php';
$paths = new Config\Paths();
require $paths->systemDirectory . '/Boot.php';
CodeIgniter\Boot::bootConsole($paths);
date_default_timezone_set('UTC');

use App\Core\{Database as DB, HttpException, Operations};
use App\Models\Notifications;
use App\Controllers\SecurityController;

$db = DB::connection();
foreach (['users', 'maintenance_runs', 'notification_incidents', 'notification_deliveries', 'devices', 'alerts', 'actuators', 'actuator_commands', 'rate_limits', 'remember_tokens'] as $table) {
    $db->query("CREATE TEMPORARY TABLE gp_ops_$table LIKE $table");
    $db->query("ALTER TABLE gp_ops_$table RENAME TO $table");
}
function check(bool $pass, string $message): void { if (!$pass) throw new RuntimeException($message); }
function denied(callable $work, int $status): void {
    try { $work(); } catch (HttpException $error) { check($error->status === $status, 'Wrong permission response'); return; }
    throw new RuntimeException('Unauthorized operation was allowed');
}
DB::query("INSERT INTO users (id, full_name, email, password, role, status) VALUES (1, 'Admin test', 'admin@example.test', 'unused', 'Administrator', 'Active'), (2, 'Staff test', 'staff@example.test', 'unused', 'Farm Staff', 'Active')");
$controller = new SecurityController();
$_SESSION = [];
denied(fn() => $controller->operations(), 401);
denied(fn() => $controller->runOperation(), 401);
$version = DB::query('SELECT session_version FROM users WHERE id = 2')->get_result()->fetch_assoc()['session_version'];
$_SESSION = ['user_id' => 2, 'session_version' => $version];
denied(fn() => $controller->operations(), 403);
denied(fn() => $controller->runOperation(), 403);
$version = DB::query('SELECT session_version FROM users WHERE id = 1')->get_result()->fetch_assoc()['session_version'];
$_SESSION = ['user_id' => 1, 'session_version' => $version, 'csrf_token' => 'operations-test'];
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'invalid';
denied(fn() => $controller->runOperation(), 403);

$operations = new Operations();
check($operations->checkMail()['status'] === 'ok', 'SMTP success not recorded');
OperationsTestMailer::$fail = true;
check($operations->checkMail()['status'] === 'failed', 'SMTP failure not recorded');
check($operations->backup()['status'] === 'ok', 'Verified backup failed');
check(OperationsTestBackup::$calls === ['create', 'verify', 'prune'], 'Backup must verify before retention cleanup');
OperationsTestBackup::$calls = []; OperationsTestBackup::$fail = true;
check($operations->backup()['status'] === 'failed', 'Verification failure reported success');
check(OperationsTestBackup::$calls === ['create', 'verify'], 'Failed backup pruned old backups');

$_ENV['ALERT_EMAILS'] = '';
$_ENV['NOTIFICATIONS_ENABLED'] = 'true';
DB::query("INSERT INTO devices (id, name, api_key_hash, last_seen_at) VALUES (1, 'Offline test device', ?, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR))", [hash('sha256', 'test')]);
$sent = [];
$result = (new Notifications())->run(function ($recipient, $subject, $body) use (&$sent) { $sent[] = [$recipient, $subject, $body]; });
check($result['status'] === 'ok' && $result['sent'] === 1, 'Eligible alert was not processed');
check($sent[0][0] === 'admin@example.test', 'Fallback recipient must be an active administrator');
$result = (new Notifications())->run(function () { throw new RuntimeException('Repeat was sent too soon'); });
check($result['sent'] === 0 && $result['status'] === 'ok', 'Duplicate alert email was sent');
$state = $operations->status();
check($state['email']['recipient_count'] === 1 && count($state['deliveries']) === 1, 'Status does not reflect deliveries');
check($state['deliveries'][0]['status'] === 'sent', 'Sent delivery was not persisted');
$_ENV['NOTIFICATIONS_ENABLED'] = 'false';
check((new Notifications())->run(fn() => null)['status'] === 'waiting', 'Disabled notifications must not send');
// Newly created and older unresolved alerts both reach administrators on the next run.
$_ENV['NOTIFICATIONS_ENABLED'] = 'true';
$_ENV['ALERT_DELAY_SECONDS'] = '0';
$_ENV['ALERT_EMAILS'] = 'ADMIN@example.test,extra@example.test';
DB::query('UPDATE devices SET api_key_hash = NULL');
DB::query('DELETE FROM notification_deliveries');
DB::query('DELETE FROM notification_incidents');
DB::query("INSERT INTO users (id, full_name, email, password, role, status) VALUES (3, 'Second admin', 'admin2@example.test', 'unused', 'Administrator', 'Active'), (4, 'Inactive admin', 'inactive@example.test', 'unused', 'Administrator', 'Suspended')");
DB::query("INSERT INTO alerts (device_id, sensor_key, message, created_at, updated_at) VALUES (1, 'temperature', 'Temperature above target', UTC_TIMESTAMP(), UTC_TIMESTAMP()), (1, 'humidity', 'Humidity below target', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR))");
DB::query("INSERT INTO alerts (device_id, sensor_key, level, message, created_at, updated_at) VALUES (1, 'temperature', 'i', 'Informational event only', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$sent = [];
$result = (new Notifications())->run(function ($recipient, $subject, $body) use (&$sent) { $sent[] = [$recipient, $subject, $body]; });
check($result['sent'] === 6, 'Both new and stale unresolved alerts should reach two admins and the additional recipient');
check(count(array_filter($sent, fn($mail) => $mail[0] === 'admin@example.test')) === 2, 'Case-insensitive recipients must not receive duplicate messages');
check(!array_filter($sent, fn($mail) => in_array($mail[0], ['staff@example.test', 'inactive@example.test'], true)), 'Staff or suspended administrators received email');
check(str_contains($sent[0][2], 'Last alert update:'), 'Email must distinguish stored alert state from current readings');
check(str_contains($sent[0][1], 'Action needed:'), 'Alert subject must identify that attention is needed');
check(str_contains($sent[0][2], 'Action needed:') && str_contains($sent[0][2], url('dashboard')), 'Email must include an action and the configured dashboard link');
check(!array_filter($sent, fn($mail) => str_contains($mail[2], 'Informational event only')), 'Informational events must not email administrators');
check((new Notifications())->run(fn() => throw new RuntimeException('Unexpected repeat'))['sent'] === 0, 'Repeated task must not resend immediately');
DB::query("UPDATE alerts SET status = 'Resolved'");
$resolved = (new Notifications())->run(fn() => throw new RuntimeException('Resolved alert sent'));
check($resolved['status'] === 'ok' && $resolved['sent'] === 0, 'Resolved or normal conditions must not trigger emails');
check((int) DB::query('SELECT COUNT(*) count FROM notification_incidents WHERE resolved_at IS NULL')->get_result()->fetch_assoc()['count'] === 0, 'Resolved alerts must stop email reminders');
echo "Operations integration passed: admin/CSRF authorization, SMTP results, verified backup ordering, retention protection, alert delivery and duplicate prevention.\n";
