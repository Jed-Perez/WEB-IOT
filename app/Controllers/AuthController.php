<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Mailer;
use App\Core\RememberLogin;
use App\Core\RateLimit;
use App\Core\RegistrationVerification;
use App\Core\HttpException;
use App\Models\PasswordReset;
use App\Models\User;
use RuntimeException;

final class AuthController extends Controller
{
    public function showLogin(): void
    {
        if (isset($_SESSION['user_id'])) {
            gp_redirect('dashboard');
        }

        $this->render('auth/login', [
            'error' => '',
            'email' => '',
            'notice' => $_SESSION['flash'] ?? ''
        ]);
        unset($_SESSION['flash']);
    }

    public function login(): void
    {
        $this->requireCsrf();
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $remember = ($_POST['remember_me'] ?? '') === '1';
        RateLimit::hit('login-ip', RateLimit::ip(), 50, 900);
        RateLimit::hit('login-account', $email, 5, 900);
        $user = (new User())->findByEmail($email);

        if ($user !== null && password_verify($password, $user['password'])) {
            RateLimit::clear('login-account', $email);
            if ($user['status'] !== 'Active') {
                $error = $user['status'] === 'Pending'
                    ? 'Your account is awaiting administrator approval. You can sign in after an administrator approves it.'
                    : 'Your account has been disabled or rejected. Contact an administrator.';
                $this->render('auth/login', ['error' => $error, 'email' => $email, 'notice' => '', 'remember' => $remember]);
                return;
            }
            RememberLogin::forget();
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['session_version'] = (int) $user['session_version'];
            unset($_SESSION['password_confirmed_at']);
            if ($remember) RememberLogin::issue((int) $user['id']);
            gp_redirect('dashboard');
        }

        $this->render('auth/login', [
            'error' => 'Invalid email or password.',
            'email' => $email,
            'notice' => '',
            'remember' => $remember,
        ]);
    }

    public function showForgotPassword(): void
    {
        if (isset($_SESSION['user_id'])) {
            gp_redirect('dashboard');
        }

        $this->render('auth/forgot-password', [
            'error' => '',
            'email' => '',
            'notice' => $_SESSION['flash'] ?? '',
            'otpStep' => false,
            'csrfToken' => $this->csrfToken()
        ]);
        unset($_SESSION['flash']);
    }

    public function requestPasswordReset(): void
    {
        $email = trim((string) ($_POST['email'] ?? ''));
        if (!$this->hasValidCsrfToken()) {
            $this->render('auth/forgot-password', [
                'error' => 'Your session expired. Please try again.',
                'email' => $email,
                'notice' => '',
                'otpStep' => false,
                'csrfToken' => $this->csrfToken()
            ]);
            return;
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->render('auth/forgot-password', [
                'error' => 'Enter a valid email address.',
                'email' => $email,
                'notice' => '',
                'otpStep' => false,
                'csrfToken' => $this->csrfToken()
            ]);
            return;
        }

        if (!$this->checkResetRateLimit($email, false)) return;
        unset($_SESSION['password_reset_user_id']);
        $user = (new User())->findByEmail($email);
        if ($user !== null) {
            $code = (string) random_int(100000, 999999);
            $codeHash = hash('sha256', $code);
            $passwordReset = new PasswordReset();
            $userId = (int) $user['id'];
            $passwordReset->create($userId, $codeHash);

            try {
                (new Mailer())->sendPasswordResetCode($email, $code);
            } catch (RuntimeException $exception) {
                $passwordReset->deleteForUser($userId);
                error_log('GreenPulse password reset email delivery failed: ' . $exception->getMessage());
                // Preserve the same public response for known and unknown accounts.
            }
        }

        $this->render('auth/forgot-password', [
            'error' => '',
            'email' => $email,
            'notice' => 'If an account exists for that email, a 6-digit reset code will be sent. The code expires in 10 minutes.',
            'otpStep' => true,
            'csrfToken' => $this->csrfToken()
        ]);
    }

    public function verifyPasswordResetOtp(): void
    {
        $email = trim((string) ($_POST['email'] ?? ''));
        $code = trim((string) ($_POST['code'] ?? ''));

        if (!$this->hasValidCsrfToken()) {
            $this->render('auth/forgot-password', [
                'error' => 'Your session expired. Please request a new code.',
                'email' => $email,
                'notice' => '',
                'otpStep' => true,
                'csrfToken' => $this->csrfToken()
            ]);
            return;
        }

        if (!$this->checkResetRateLimit($email, true)) return;
        $user = filter_var($email, FILTER_VALIDATE_EMAIL)
            ? (new User())->findByEmail($email)
            : null;
        $verified = $user !== null
            && preg_match('/^\d{6}$/', $code) === 1
            && (new PasswordReset())->verifyCode((int) $user['id'], hash('sha256', $code));

        if (!$verified) {
            $this->render('auth/forgot-password', [
                'error' => 'That code is invalid, expired, or has reached the attempt limit. Request a new code.',
                'email' => $email,
                'notice' => '',
                'otpStep' => true,
                'csrfToken' => $this->csrfToken()
            ]);
            return;
        }

        session_regenerate_id(true);
        $_SESSION['password_reset_user_id'] = (int) $user['id'];
        gp_redirect('reset-password');
    }

    public function showPasswordReset(): void
    {
        $userId = (int) ($_SESSION['password_reset_user_id'] ?? 0);
        if ($userId < 1) {
            gp_redirect('forgot-password');
        }

        $this->render('auth/reset-password', [
            'valid' => true,
            'error' => '',
            'csrfToken' => $this->csrfToken()
        ]);
    }

    public function resetPassword(): void
    {
        $userId = (int) ($_SESSION['password_reset_user_id'] ?? 0);
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirmation = (string) ($_POST['password_confirmation'] ?? '');
        $error = '';

        if (!$this->hasValidCsrfToken()) {
            $error = 'Your session expired. Please request a new code.';
        } elseif ($userId < 1) {
            gp_redirect('forgot-password');
        } elseif (strlen($password) < 8 || strlen($password) > 72) {
            $error = 'Password must contain 8 to 72 bytes.';
        } elseif ($password !== $passwordConfirmation) {
            $error = 'The password confirmation does not match.';
        } else {
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if ((new PasswordReset())->consumeVerified($userId, $passwordHash)) {
                unset($_SESSION['password_reset_user_id']);
                $_SESSION['flash'] = 'Password updated. You can sign in with your new password.';
                gp_redirect('login');
            }
            unset($_SESSION['password_reset_user_id']);
            $error = 'The reset code has expired. Request a new code.';
        }

        $this->render('auth/reset-password', [
            'valid' => $userId > 0 && isset($_SESSION['password_reset_user_id']),
            'error' => $error,
            'csrfToken' => $this->csrfToken()
        ]);
    }

    public function showRegistration(): void
    {
        if (isset($_SESSION['user_id'])) {
            gp_redirect('dashboard');
        }

        $this->render('auth/register', [
            'error' => '',
            'name' => '',
            'email' => ''
        ]);
    }

    public function register(): void
    {
        $this->requireCsrf();
        RateLimit::hit('register-ip', RateLimit::ip(), 10, 3600);
        $name = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $error = '';

        if ($name === '' || mb_strlen($name) > 100 || strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter your name and a valid email.';
        } elseif (strlen($password) < 8 || strlen($password) > 72) {
            $error = 'Password must contain 8 to 72 bytes.';
        } else {
            $userModel = new User();
            if ($userModel->findByEmail($email) !== null) {
                $error = 'That email is already registered.';
            } elseif (!Mailer::configured()) {
                $error = 'Email verification is temporarily unavailable. Please contact the administrator.';
            } else {
                if (!$this->checkRegistrationRateLimit($email, false, false)) return;
                RegistrationVerification::begin($name, $email, password_hash($password, PASSWORD_DEFAULT));
                $this->sendRegistrationCode();
                return;
            }
        }

        $this->render('auth/register', [
            'error' => $error,
            'name' => $name,
            'email' => $email
        ]);
    }

    public function showEmailVerification(): void
    {
        $this->renderEmailVerification();
    }

    public function verifyRegistrationEmail(): void
    {
        $this->requireCsrf();
        $registration = RegistrationVerification::pending();
        if (!$registration) gp_redirect('register');
        if (!$this->checkRegistrationRateLimit($registration['email'], true)) return;
        if (!RegistrationVerification::verify(trim((string) ($_POST['code'] ?? '')))) {
            $this->renderEmailVerification('That code is invalid, expired, or has reached the attempt limit. Request a new code.');
            return;
        }
        try {
            $status = (new User())->create($registration['name'], $registration['email'], $registration['password_hash']);
        } catch (\mysqli_sql_exception $exception) {
            if ($exception->getCode() !== 1062) throw $exception;
            RegistrationVerification::clear();
            $_SESSION['flash'] = 'That email is already registered. Sign in or reset your password.';
            gp_redirect('login');
        }
        RegistrationVerification::clear();
        $_SESSION['flash'] = $status === 'Active'
            ? 'Email verified. Administrator account created. You can sign in now.'
            : 'Email verified. An administrator must approve your account before you can sign in.';
        gp_redirect('login');
    }

    public function resendRegistrationCode(): void
    {
        $this->requireCsrf();
        $registration = RegistrationVerification::pending();
        if (!$registration) gp_redirect('register');
        if (!$this->checkRegistrationRateLimit($registration['email'], false)) return;
        $this->sendRegistrationCode();
    }

    private function sendRegistrationCode(): void
    {
        $registration = RegistrationVerification::pending();
        if (!$registration) gp_redirect('register');
        $code = RegistrationVerification::issueCode();
        try {
            (new Mailer())->sendRegistrationCode($registration['email'], $code);
        } catch (RuntimeException $exception) {
            RegistrationVerification::invalidateCode();
            error_log('GreenPulse registration email delivery failed: ' . $exception->getMessage());
            $this->renderEmailVerification('We could not send your verification email. Try resending, or contact the administrator. Your account has not been created.');
            return;
        }
        gp_redirect('verify-email');
    }

    private function renderEmailVerification(string $error = ''): void
    {
        $registration = RegistrationVerification::pending();
        if (!$registration) gp_redirect('register');
        $this->render('auth/verify-email', ['email' => $registration['email'], 'error' => $error,
            'codeSent' => isset($registration['code_hash'])]);
    }

    private function checkRegistrationRateLimit(string $email, bool $verifying, bool $verificationPage = true): bool
    {
        try {
            $scope = $verifying ? 'registration-verify' : 'registration-send';
            RateLimit::hit($scope . '-ip', RateLimit::ip(), $verifying ? 30 : 20, 3600);
            RateLimit::hit($scope . '-email', $email, $verifying ? 10 : 3, 3600);
            return true;
        } catch (HttpException $exception) {
            if ($exception->status !== 429) throw $exception;
            $this->response->setStatusCode(429);
            if ($verificationPage) $this->renderEmailVerification($exception->getMessage());
            else $this->render('auth/register', ['name' => trim((string) ($_POST['full_name'] ?? '')),
                'email' => $email, 'error' => $exception->getMessage()]);
            return false;
        }
    }

    public function logout(): void
    {
        $this->requireCsrf();
        RememberLogin::forget();
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
        }

        session_destroy();
        gp_redirect('');
    }

    private function checkResetRateLimit(string $email, bool $otpStep): bool
    {
        try {
            $scope = $otpStep ? 'otp' : 'reset';
            $seconds = $otpStep ? 900 : 3600;
            RateLimit::hit($scope . '-ip', RateLimit::ip(), $otpStep ? 30 : 20, $seconds);
            RateLimit::hit($scope . '-account', $email, $otpStep ? 5 : 3, $seconds);
            return true;
        } catch (HttpException $exception) {
            if ($exception->status !== 429) throw $exception;
            http_response_code(429);
            $this->render('auth/forgot-password', [
                'error' => $exception->getMessage(),
                'email' => $email,
                'notice' => '',
                'otpStep' => $otpStep,
                'csrfToken' => $this->csrfToken(),
            ]);
            return false;
        }
    }

    private function csrfToken(): string
    {
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    private function requireCsrf(): void
    {
        if (!$this->hasValidCsrfToken()) throw new \App\Core\HttpException(403, 'Your session expired. Reload the form and try again.');
    }

    private function hasValidCsrfToken(): bool
    {
        $submittedToken = (string) ($_POST['csrf_token'] ?? '');
        return isset($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $submittedToken);
    }
}
