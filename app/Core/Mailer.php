<?php
declare(strict_types=1);

namespace App\Core;

use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

final class Mailer
{
    public static function configured(): bool
    {
        $config = (new \Config\GreenPulseMail())->settings();
        return class_exists(PHPMailer::class) && trim($config['host']) !== '' && $config['port'] > 0 && $config['port'] <= 65535
            && $config['username'] !== '' && $config['password'] !== ''
            && (bool) filter_var($config['from_email'], FILTER_VALIDATE_EMAIL)
            && in_array($config['encryption'], ['tls', 'ssl'], true);
    }

    public function sendPasswordResetCode(string $recipient, string $code): void
    {
        $this->sendNotification($recipient, 'GreenPulse | Password reset code',
            "Your GreenPulse password reset code is: $code\n\nThis code expires in 10 minutes and can be used only once. Do not share it.\n\nIf you did not request this, you can ignore this email.");
    }

    public function sendRegistrationCode(string $recipient, string $code): void
    {
        $this->sendNotification($recipient, 'GreenPulse | Verify your email',
            "Your GreenPulse email verification code is: $code\n\nEnter it in the browser where you started registration. This code expires in 10 minutes and can be used only once. Do not share it.\n\nIf you did not request an account, ignore this email. No account will be created without verification.");
    }

    public function sendNotification(string $recipient, string $subject, string $message): void
    {
        $mail = $this->client();
        try {
            $mail->addAddress($recipient);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = '<html><body style="font-family:Arial,sans-serif;color:#14261c"><h1>GreenPulse</h1><p>'
                . nl2br(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p><p>This is an automated message.</p></body></html>';
            $mail->AltBody = $message . "\n\nThis is an automated message.";
            $mail->send();
        } catch (\PHPMailer\PHPMailer\Exception $error) {
            throw new RuntimeException('SMTP email delivery failed.', 0, $error);
        } finally {
            $mail->smtpClose();
        }
    }

    // Authenticates with SMTP without sending an email.
    public function checkConnection(): void
    {
        $mail = $this->client();
        try {
            if (!$mail->smtpConnect()) throw new RuntimeException('SMTP connection failed.');
        } catch (\Throwable $error) {
            throw new RuntimeException('SMTP connection or authentication failed. Check SMTP settings and server connectivity.', 0, $error);
        } finally {
            $mail->smtpClose();
        }
    }

    private function client(): PHPMailer
    {
        if (!self::configured()) throw new RuntimeException('SMTP configuration is incomplete or PHPMailer is not installed.');
        $config = (new \Config\GreenPulseMail())->settings();
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $config['host'];
        $mail->SMTPAuth = true;
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        $mail->SMTPSecure = $config['encryption'] === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $config['port'];
        $mail->Timeout = 10;
        $mail->Timelimit = 15;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom($config['from_email'], $config['from_name']);
        return $mail;
    }
}
