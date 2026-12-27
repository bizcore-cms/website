<?php

declare(strict_types=1);

function bizcore_app_url(string $path = ''): string
{
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/');
    $base = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($base === '.' || $base === '/') {
        $base = '';
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . $base . '/' . ltrim($path, '/');
}

function bizcore_send_verification_email(string $email, string $firstName, string $token): void
{
    $verifyUrl = bizcore_app_url('?action=verify-email&token=' . urlencode($token));
    $subject = 'Verify your BIZCORE email address';
    $body = "Hi {$firstName},\n\nVerify your BIZCORE account: {$verifyUrl}\n\nThis link expires in 24 hours.";
    $from = getenv('BIZCORE_MAIL_FROM') ?: 'noreply@bizcore.local';

    $sent = false;
    $smtpHost = getenv('BIZCORE_SMTP_HOST');
    if (!$smtpHost) {
        $sent = @mail($email, $subject, $body, "From: BIZCORE <{$from}>\r\nContent-Type: text/plain; charset=UTF-8");
    }

    if (!$sent) {
        $directory = dirname(__DIR__) . '/data';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents(
            $directory . '/verification-mails.log',
            '[' . gmdate('c') . '] ' . $email . ' ' . $verifyUrl . PHP_EOL,
            FILE_APPEND
        );
    }
}

function bizcore_send_password_reset_email(string $email, string $token): bool
{
    $resetUrl = bizcore_app_url('account.php?action=reset-password&token=' . urlencode($token));
    $subject = 'Reset your BIZCORE password';
    $body = "Reset your BIZCORE password: {$resetUrl}\n\nThis link expires in one hour.";
    $from = getenv('BIZCORE_MAIL_FROM') ?: 'noreply@bizcore.local';
    $headers = "From: BIZCORE <{$from}>\r\nContent-Type: text/plain; charset=UTF-8";

    $sent = mail($email, $subject, $body, $headers);
    if (!$sent) {
        error_log('BIZCORE password reset email could not be sent.');
    }

    return $sent;
}
