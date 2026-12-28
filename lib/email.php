<?php

declare(strict_types=1);

function bizcore_app_url(string $path = ''): string
{
    $configuredUrl = trim((string) (getenv('BIZCORE_APP_URL') ?: ''));
    if ($configuredUrl !== '') {
        $parts = parse_url($configuredUrl);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('BIZCORE_APP_URL must be a canonical HTTP or HTTPS base URL without query or fragment data.');
        }
        return rtrim($configuredUrl, '/') . '/' . ltrim($path, '/');
    }
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/');
    $base = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($base === '.' || $base === '/') {
        $base = '';
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . $base . '/' . ltrim($path, '/');
}

function bizcore_resend_configuration_warning(): ?string
{
    $sender = trim((string) (getenv('BIZCORE_RESEND_FROM') ?: getenv('BIZCORE_MAIL_FROM') ?: ''));
    if (!(getenv('RESEND_API_KEY') ?: '') || $sender === '') {
        return 'Transactional email is not configured. Set RESEND_API_KEY and BIZCORE_RESEND_FROM in the private server environment.';
    }
    if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        return 'Transactional email sender configuration is invalid. Set BIZCORE_RESEND_FROM to a verified sender email address.';
    }
    if (getenv('APP_ENV') === 'production' && !(getenv('BIZCORE_APP_URL') ?: '')) {
        return 'Set BIZCORE_APP_URL to the canonical HTTPS site URL so email links cannot depend on the incoming Host header.';
    }
    if (!function_exists('curl_init')) {
        return 'Transactional email is unavailable because the PHP cURL extension is not enabled.';
    }
    return null;
}

function bizcore_email_template(string $template, array $data): array
{
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $actionLink = static function (string $url, string $label) use ($escape): string {
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return '';
        }
        return '<p><a href="' . $escape($url) . '" style="display:inline-block;padding:11px 17px;border-radius:6px;background:#397cc5;color:#fff;text-decoration:none">'
            . $escape($label) . '</a></p>';
    };
    $title = '';
    $body = '';
    $url = '';
    $button = 'Open BIZCORE';

    switch ($template) {
        case 'welcome':
            $title = 'Welcome to BIZCORE';
            $body = 'Hi ' . $escape((string) ($data['first_name'] ?? 'there')) . ', your BIZCORE workspace is ready.';
            break;
        case 'verification':
            $title = 'Verify your BIZCORE email address';
            $body = 'Hi ' . $escape((string) ($data['first_name'] ?? 'there')) . ', use the secure link below to verify your account. The link expires in 24 hours.';
            $url = (string) ($data['url'] ?? '');
            $button = 'Verify email';
            break;
        case 'password_reset':
            $title = 'Reset your BIZCORE password';
            $body = 'Use the secure link below to choose a new password. The link expires in one hour.';
            $url = (string) ($data['url'] ?? '');
            $button = 'Reset password';
            break;
        case 'team_invitation':
            $title = 'You are invited to a BIZCORE workspace';
            $body = $escape((string) ($data['inviter'] ?? 'A BIZCORE member')) . ' invited you to join '
                . $escape((string) ($data['workspace'] ?? 'a workspace')) . '.';
            $url = (string) ($data['url'] ?? '');
            $button = 'View invitation';
            break;
        case 'calendar_invitation':
            $title = 'Calendar invitation: ' . trim((string) ($data['title'] ?? 'BIZCORE event'));
            $body = 'You are invited to ' . $escape((string) ($data['title'] ?? 'a BIZCORE event'))
                . ' by ' . $escape((string) ($data['organizer'] ?? 'a BIZCORE member')) . '.';
            if (!empty($data['starts_at'])) {
                $body .= '<p><strong>When:</strong> ' . $escape((string) $data['starts_at']) . '</p>';
            }
            if (!empty($data['description'])) {
                $body .= '<p>' . nl2br($escape((string) $data['description'])) . '</p>';
            }
            $url = (string) ($data['url'] ?? '');
            $button = 'Open calendar';
            break;
        case 'notification':
            $title = trim((string) ($data['title'] ?? 'BIZCORE notification'));
            $body = nl2br($escape((string) ($data['body'] ?? 'You have a new BIZCORE notification.')));
            $url = (string) ($data['url'] ?? '');
            break;
        default:
            throw new InvalidArgumentException('Unsupported BIZCORE email template.');
    }

    $action = $actionLink($url, $button);
    $html = '<!doctype html><html><body style="margin:0;padding:32px;background:#f4f5f7;font-family:Arial,sans-serif;color:#303236">'
        . '<main style="max-width:560px;margin:0 auto;padding:28px;background:#fff;border-radius:10px">'
        . '<p style="font-weight:bold;letter-spacing:2px;color:#397cc5">BIZCORE</p><h1 style="font-size:22px">'
        . $escape($title) . '</h1><div style="font-size:15px;line-height:1.6">' . $body . $action
        . '</div><p style="margin-top:28px;color:#777;font-size:12px">If you did not expect this message, you can ignore it.</p>'
        . '</main></body></html>';
    $subject = trim(preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', $title) ?? $title);
    return ['subject' => $subject, 'html' => $html, 'text' => trim(strip_tags(str_replace(['</p>', '<br>'], "\n", $body))) . ($url !== '' ? "\n" . $url : '')];
}

function bizcore_send_email_template(string $template, string $email, array $data): bool
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('A valid email recipient is required.');
    }
    $warning = bizcore_resend_configuration_warning();
    if ($warning !== null) {
        error_log('BIZCORE email not sent: ' . $warning);
        return false;
    }
    $message = bizcore_email_template($template, $data);
    $from = getenv('BIZCORE_RESEND_FROM') ?: getenv('BIZCORE_MAIL_FROM');
    $payload = json_encode([
        'from' => 'BIZCORE <' . $from . '>',
        'to' => [strtolower(trim($email))],
        'subject' => $message['subject'],
        'html' => $message['html'],
        'text' => $message['text'],
    ], JSON_THROW_ON_ERROR);
    $curl = curl_init('https://api.resend.com/emails');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . getenv('RESEND_API_KEY'),
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($response === false || $status < 200 || $status >= 300) {
        error_log('BIZCORE Resend delivery failed (HTTP ' . $status . '): ' . ($error ?: 'provider rejected request'));
        return false;
    }
    return true;
}

function bizcore_send_verification_email(string $email, string $firstName, string $token): bool
{
    $verifyUrl = bizcore_app_url('?action=verify-email&token=' . urlencode($token));
    $sent = bizcore_send_email_template('verification', $email, ['url' => $verifyUrl, 'first_name' => $firstName]);
    if (!$sent && getenv('APP_ENV') !== 'production') {
        $directory = dirname(__DIR__) . '/data';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            error_log('BIZCORE could not create development email log directory.');
            return false;
        }
        $logged = file_put_contents(
            $directory . '/verification-mails.log',
            '[' . gmdate('c') . '] ' . strtolower(trim($email)) . ' ' . $verifyUrl . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
        if ($logged === false) {
            error_log('BIZCORE could not write the development verification email log.');
        }
    }
    return $sent;
}

function bizcore_send_password_reset_email(string $email, string $token): bool
{
    $resetUrl = bizcore_app_url('account.php?action=reset-password&token=' . urlencode($token));
    return bizcore_send_email_template('password_reset', $email, ['url' => $resetUrl]);
}
