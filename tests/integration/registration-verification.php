<?php
// Real registration controller/model with connection-local tables and captured mail.
// No real accounts are changed and no email leaves this process.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

final class RegistrationTestRedirect extends RuntimeException {}
function gp_redirect(string $path): never { throw new RegistrationTestRedirect($path); }
final class RegistrationTestMailer
{
    public static bool $available = true;
    public static bool $fail = false;
    public static array $messages = [];
    public static function configured(): bool { return self::$available; }
    public function sendRegistrationCode(string $email, string $code): void
    {
        if (self::$fail) throw new RuntimeException('Simulated SMTP failure');
        self::$messages[] = ['email' => $email, 'code' => $code];
    }
}
class_alias(RegistrationTestMailer::class, 'App\\Core\\Mailer');

define('ENVIRONMENT', 'development');
define('FCPATH', dirname(__DIR__, 2) . '/public/');
require dirname(__DIR__, 2) . '/app/Config/Paths.php';
$paths = new Config\Paths();
require $paths->systemDirectory . '/Boot.php';
CodeIgniter\Boot::bootConsole($paths);
date_default_timezone_set('UTC');

use App\Controllers\AuthController;
use App\Core\Database as DB;
use App\Core\RegistrationVerification as Verification;
use App\Models\User;

$db = DB::connection();
foreach (['users', 'rate_limits'] as $table) {
    $db->query("CREATE TEMPORARY TABLE gp_registration_$table LIKE $table");
    $db->query("ALTER TABLE gp_registration_$table RENAME TO $table");
}
$controller = new AuthController();
(new ReflectionProperty(CodeIgniter\Controller::class, 'response'))->setValue($controller, new CodeIgniter\HTTP\Response(config('App')));
$_SESSION = ['csrf_token' => 'registration-test-token'];
$_SERVER['REMOTE_ADDR'] = 'registration-test';

function verify(bool $pass, string $message): void
{
    if (!$pass) throw new RuntimeException($message);
}
function callRegistration(string $method, array $post = []): array
{
    global $controller;
    $_POST = $post + ['csrf_token' => $_SESSION['csrf_token']];
    ob_start();
    try {
        $controller->$method();
        return ['body' => ob_get_contents(), 'redirect' => null];
    } catch (RegistrationTestRedirect $redirect) {
        return ['body' => ob_get_contents(), 'redirect' => $redirect->getMessage()];
    } finally { ob_end_clean(); }
}
function startRegistration(string $email): array
{
    return callRegistration('register', ['full_name' => 'Verification Test', 'email' => $email, 'password' => 'TestPassword123!']);
}
function latestCode(): string { return RegistrationTestMailer::$messages[array_key_last(RegistrationTestMailer::$messages)]['code']; }
function accountCount(): int { return (int) DB::query('SELECT COUNT(*) total FROM users')->get_result()->fetch_assoc()['total']; }

// No account (including the bootstrap administrator) exists until the code is verified.
verify(startRegistration('first@example.test')['redirect'] === 'verify-email', 'Registration should open verification.');
verify(accountCount() === 0, 'Registration created an account before verification.');
verify((new User())->findByEmail('first@example.test') === null, 'Unverified user can be found for login.');
verify(!str_contains(json_encode(Verification::pending()), latestCode()), 'Plain code was stored in registration state.');
verify(!str_contains(json_encode(Verification::pending()), 'TestPassword123!'), 'Plain password was stored.');
$code = latestCode();
verify(str_contains(callRegistration('verifyRegistrationEmail', ['code' => 'bad'])['body'], 'invalid'), 'Invalid code accepted.');
verify(accountCount() === 0, 'Invalid code created an account.');
verify(callRegistration('verifyRegistrationEmail', ['code' => $code, 'email' => 'attacker@example.test', 'password' => 'changed'])['redirect'] === 'login', 'Verification did not finish.');
$first = (new User())->findByEmail('first@example.test');
verify($first !== null && $first['status'] === 'Active', 'First verified administrator was not created.');
verify(password_verify('TestPassword123!', $first['password']), 'POST tampering changed the registration password.');
verify(Verification::pending() === null, 'Successful verification left reusable state.');
verify(callRegistration('verifyRegistrationEmail', ['code' => $code])['redirect'] === 'register', 'Code replay was not rejected.');
verify(accountCount() === 1, 'Code replay created another account.');

// Resend replaces the old code, and verified staff still require approval.
startRegistration('staff@example.test');
$oldHash = Verification::pending()['code_hash'];
$oldCode = latestCode();
verify(callRegistration('resendRegistrationCode')['redirect'] === 'verify-email', 'Resend failed.');
$code = latestCode();
verify(Verification::pending()['code_hash'] !== $oldHash, 'Resend did not replace the stored code.');
if ($oldCode !== $code) verify(!Verification::verify($oldCode), 'Previous code still works after resend.');
verify(callRegistration('verifyRegistrationEmail', ['code' => $code])['redirect'] === 'login', 'Staff verification failed.');
verify((new User())->findByEmail('staff@example.test')['status'] === 'Pending', 'Verification bypassed administrator approval.');
// A verified email and correct password cannot bypass administrator approval.
$pendingLogin = callRegistration('login', ['email' => 'staff@example.test', 'password' => 'TestPassword123!', 'remember_me' => '1']);
verify($pendingLogin['redirect'] === null && str_contains($pendingLogin['body'], 'awaiting administrator approval'), 'Pending account was not blocked at sign-in.');
verify(!isset($_SESSION['user_id']), 'Pending account received a signed-in session.');

// Delivery/configuration errors do not create users or leave a usable code.
RegistrationTestMailer::$fail = true;
verify(str_contains(startRegistration('delivery@example.test')['body'], 'could not send'), 'Delivery failure was hidden.');
verify(empty(Verification::pending()['code_hash']), 'Failed email left a usable code.');
verify(accountCount() === 2, 'Failed delivery created an account.');
RegistrationTestMailer::$fail = false;
verify(callRegistration('resendRegistrationCode')['redirect'] === 'verify-email', 'Delivery cannot be retried.');
Verification::clear();
RegistrationTestMailer::$available = false;
verify(str_contains(startRegistration('unconfigured@example.test')['body'], 'temporarily unavailable'), 'Missing SMTP was not handled.');
verify(Verification::pending() === null && accountCount() === 2, 'Missing SMTP bypassed verification.');
RegistrationTestMailer::$available = true;

// Expiry and attempt limits are enforced independently of the shared rate limiter.
startRegistration('limits@example.test');
$code = latestCode();
$_SESSION['registration']['expires_at'] = time();
verify(!Verification::verify($code), 'Expired code accepted.');
$code = Verification::issueCode();
for ($i = 0; $i < 5; $i++) verify(!Verification::verify('invalid'), 'Malformed code accepted.');
verify(!Verification::verify($code), 'Attempt limit bypassed.');
$_SESSION['registration']['started_at'] = time() - 3600;
verify(Verification::pending() === null, 'Registration session did not expire.');

// Send limits persist across restarted registration sessions for the same email.
startRegistration('rate@example.test');
callRegistration('resendRegistrationCode');
callRegistration('resendRegistrationCode');
verify(str_contains(callRegistration('resendRegistrationCode')['body'], 'Too many attempts'), 'Resend limit was not enforced.');
verify(str_contains(startRegistration('rate@example.test')['body'], 'Too many attempts'), 'Restart bypassed email send limit.');
try {
    callRegistration('resendRegistrationCode', ['csrf_token' => 'invalid']);
    throw new RuntimeException('CSRF check was bypassed.');
} catch (App\Core\HttpException $error) {
    verify($error->status === 403, 'Wrong CSRF status.');
}
verify(accountCount() === 2, 'Unexpected account created by rejected flows.');
echo "Registration verification checks passed (temporary tables, captured email only).\n";
