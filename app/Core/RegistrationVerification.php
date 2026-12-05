<?php
declare(strict_types=1);

namespace App\Core;

final class RegistrationVerification
{
    public static function begin(string $name, string $email, string $passwordHash): void
    {
        // Registration remains private to this browser session until email ownership is proven.
        $_SESSION['registration'] = ['name' => $name, 'email' => $email,
            'password_hash' => $passwordHash, 'started_at' => time()];
    }

    public static function pending(): ?array
    {
        $registration = $_SESSION['registration'] ?? null;
        if (!$registration || time() - $registration['started_at'] >= 3600) {
            self::clear();
            return null;
        }
        return $registration;
    }

    public static function issueCode(): string
    {
        if (!self::pending()) throw new \RuntimeException('Start registration again.');
        $code = (string) random_int(100000, 999999);
        $_SESSION['registration']['code_hash'] = password_hash($code, PASSWORD_DEFAULT);
        $_SESSION['registration']['expires_at'] = time() + 600;
        $_SESSION['registration']['attempts'] = 0;
        return $code;
    }

    public static function invalidateCode(): void
    {
        unset($_SESSION['registration']['code_hash'], $_SESSION['registration']['expires_at']);
    }

    public static function verify(string $code): bool
    {
        $registration = self::pending();
        if (!$registration || empty($registration['code_hash'])
            || $registration['expires_at'] <= time() || $registration['attempts'] >= 5) return false;
        $_SESSION['registration']['attempts']++;
        if (!preg_match('/^[0-9]{6}$/D', $code) || !password_verify($code, $registration['code_hash'])) return false;
        self::invalidateCode(); // Consume before account creation, including duplicate-account races.
        return true;
    }

    public static function clear(): void
    {
        unset($_SESSION['registration']);
    }
}
