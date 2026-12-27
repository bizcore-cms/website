<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/email.php';

bizcore_start_session();

$action = (string) ($_GET['action'] ?? 'login');
$page = (string) ($_GET['page'] ?? '');
if ($page === 'privacy' || $page === 'terms') {
    $action = $page;
}
$errors = [];
$message = '';
$devVerificationUrl = '';
$devResetUrl = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bizcore_verify_csrf()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $postAction = (string) ($_POST['action'] ?? '');
        if ($postAction === 'register') {
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            $termsAccepted = isset($_POST['terms']);

            if ($firstName === '' || $lastName === '') {
                $errors[] = 'Enter your first and last name.';
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Enter a valid email address.';
            }
            if (strlen($password) < 8) {
                $errors[] = 'Your password must be at least 8 characters.';
            }
            if (!hash_equals($password, $confirmation)) {
                $errors[] = 'Password confirmation does not match.';
            }
            if (!$termsAccepted) {
                $errors[] = 'Accept the Terms of Service and Privacy Policy.';
            }

            if (!$errors) {
                $database = bizcore_database();
                $existing = $database->prepare('SELECT id FROM users WHERE email = ?');
                $existing->execute([strtolower($email)]);
                if ($existing->fetch()) {
                    $errors[] = 'An account already exists with that email address.';
                }
            }

            if (!$errors) {
                try {
                    $registration = bizcore_register_user($firstName, $lastName, $email, $password);
                    bizcore_send_verification_email(strtolower(trim($email)), $firstName, $registration['token']);
                    $message = 'Account created. Your username is ' . $registration['username'] . '. Check your email to verify your address.';
                    $devVerificationUrl = bizcore_app_url('?action=verify-email&token=' . urlencode($registration['token']));
                    $action = 'verify';
                } catch (Throwable $exception) {
                    $errors[] = 'We could not create the account. Please try again.';
                }
            }
        } elseif ($postAction === 'login') {
            try {
                bizcore_login((string) ($_POST['identifier'] ?? $_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
                header('Location: ' . bizcore_app_url('?view=dashboard'));
                exit;
            } catch (RuntimeException $exception) {
                $errors[] = $exception->getMessage();
            }
        } elseif ($postAction === 'resend-verification') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $database = bizcore_database();
            $statement = $database->prepare('SELECT * FROM users WHERE email = ?');
            $statement->execute([$email]);
            $user = $statement->fetch();
            if ($user && empty($user['email_verified_at'])) {
                $token = bin2hex(random_bytes(32));
                $database->prepare(
                    'INSERT INTO email_verification_tokens (user_id, token_hash, expires_at, created_at)
                     VALUES (?, ?, ?, ?)'
                )->execute([
                    $user['id'],
                    hash('sha256', $token),
                    gmdate('Y-m-d H:i:s', time() + 86400),
                    gmdate('Y-m-d H:i:s'),
                ]);
                bizcore_send_verification_email($email, $user['first_name'], $token);
                $message = 'If that account needs verification, a new email has been sent.';
            } else {
                $message = 'If that account needs verification, a new email has been sent.';
            }
            $action = 'verify';
        } elseif ($postAction === 'forgot-password') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $database = bizcore_database();
            $statement = $database->prepare('SELECT * FROM users WHERE email = ?');
            $statement->execute([$email]);
            $user = $statement->fetch();
            if ($user) {
                $token = bin2hex(random_bytes(32));
                $now = gmdate('Y-m-d H:i:s');
                $database->beginTransaction();
                try {
                    $database->prepare(
                        'UPDATE password_reset_tokens SET used_at = ?
                         WHERE user_id = ? AND used_at IS NULL'
                    )->execute([$now, $user['id']]);
                    $database->prepare(
                        'INSERT INTO password_reset_tokens (user_id, token_hash, expires_at, created_at)
                         VALUES (?, ?, ?, ?)'
                    )->execute([
                        $user['id'],
                        hash('sha256', $token),
                        gmdate('Y-m-d H:i:s', time() + 3600),
                        $now,
                    ]);
                    $database->commit();
                } catch (Throwable $exception) {
                    if ($database->inTransaction()) {
                        $database->rollBack();
                    }
                    throw $exception;
                }

                $sent = bizcore_send_password_reset_email($email, $token);
                if (getenv('APP_ENV') !== 'production') {
                    $devResetUrl = bizcore_app_url('account.php?action=reset-password&token=' . urlencode($token));
                } elseif (!$sent) {
                    $database->prepare(
                        'UPDATE password_reset_tokens SET used_at = ? WHERE token_hash = ?'
                    )->execute([$now, hash('sha256', $token)]);
                }
            }
            $message = 'If an account exists for that email, password reset instructions have been sent.';
            $action = 'forgot-password';
        } elseif ($postAction === 'reset-password') {
            $password = (string) ($_POST['password'] ?? '');
            $confirmation = (string) ($_POST['password_confirmation'] ?? '');
            if (strlen($password) < 8) {
                $errors[] = 'Your password must be at least 8 characters.';
            } elseif (!hash_equals($password, $confirmation)) {
                $errors[] = 'Password confirmation does not match.';
            } else {
                $database = bizcore_database();
                $hash = hash('sha256', (string) ($_POST['token'] ?? ''));
                $statement = $database->prepare(
                    'SELECT * FROM password_reset_tokens
                     WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?'
                );
                $statement->execute([$hash, gmdate('Y-m-d H:i:s')]);
                $record = $statement->fetch();
                if (!$record) {
                    $errors[] = 'This password reset link is invalid or has expired.';
                } else {
                    $now = gmdate('Y-m-d H:i:s');
                    $database->beginTransaction();
                    try {
                        $database->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
                            ->execute([password_hash($password, PASSWORD_DEFAULT), $now, $record['user_id']]);
                        $database->prepare('UPDATE password_reset_tokens SET used_at = ? WHERE id = ?')
                            ->execute([$now, $record['id']]);
                        $database->commit();
                        $message = 'Password updated successfully. You can now sign in.';
                        $action = 'login';
                    } catch (Throwable $exception) {
                        if ($database->inTransaction()) {
                            $database->rollBack();
                        }
                        throw $exception;
                    }
                }
            }
        }
    }
}

if ($action === 'verify-email' && isset($_GET['token'])) {
    if (bizcore_verify_email((string) $_GET['token'])) {
        $message = 'Email verified successfully. You can now sign in.';
        $action = 'login';
    } else {
        $errors[] = 'This verification link is invalid or has expired.';
        $action = 'verify';
    }
}

if ($action === 'logout') {
    bizcore_logout();
    header('Location: ' . bizcore_app_url('?page=login'));
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $action === 'register' ? 'Create account' : ($action === 'privacy' ? 'Privacy Policy' : ($action === 'terms' ? 'Terms of Service' : 'Sign in')) ?> — BIZCORE</title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261227-auth">
</head>
<body class="auth-page">
    <main class="auth-layout">
        <section class="auth-brand-panel" aria-label="BIZCORE">
            <a class="brand auth-brand" href="<?= htmlspecialchars(bizcore_app_url(''), ENT_QUOTES, 'UTF-8') ?>">
                <span class="brand-word">BIZ<span>CORE</span></span>
            </a>
            <div class="auth-brand-content">
                <p class="auth-kicker"><span aria-hidden="true"></span> YOUR WORK, IN ONE PLACE</p>
                <h1>Make work flow.<br><span>Grow with confidence.</span></h1>
                <p class="auth-brand-description">Bring your team, tools, and ideas together in one workspace built for your business.</p>
                <ul class="auth-feature-list" aria-label="BIZCORE workspace benefits">
                    <li><span aria-hidden="true">✓</span> Your work, organized</li>
                    <li><span aria-hidden="true">✓</span> Your team, connected</li>
                    <li><span aria-hidden="true">✓</span> Your next step, clearer</li>
                </ul>
            </div>
        </section>

        <section class="auth-form-panel">
            <div class="auth-card">
                <?php if ($action === 'register'): ?>
                    <a class="auth-back" href="?action=login">← Back to sign in</a>
                    <p class="auth-eyebrow">CREATE YOUR ACCOUNT</p>
                    <h2>Join BIZCORE</h2>
                    <p class="auth-subtitle">Start with a 30-day Free Trial.</p>
                <?php elseif ($action === 'privacy'): ?>
                    <a class="auth-back" href="./">← Back to BIZCORE</a>
                    <p class="auth-eyebrow">LEGAL</p>
                    <h2>Privacy Policy</h2>
                    <div class="auth-policy">
                        <p>BIZCORE respects your privacy and handles account and workspace data with care.</p>
                        <p>We use the information you provide to operate your account, deliver requested services, secure the platform, and communicate essential account updates.</p>
                        <p>We do not sell personal information. We may use trusted service providers only where needed to provide BIZCORE features, subject to appropriate data protections.</p>
                        <p>You may request access to or deletion of your account information by contacting the BIZCORE support team.</p>
                    </div>
                <?php elseif ($action === 'terms'): ?>
                    <a class="auth-back" href="./">← Back to BIZCORE</a>
                    <p class="auth-eyebrow">LEGAL</p>
                    <h2>Terms of Service</h2>
                    <div class="auth-policy">
                        <p>By using BIZCORE, you agree to use the service lawfully and to protect your account credentials.</p>
                        <p>You retain ownership of the content you add to BIZCORE. You grant us permission to process that content only to provide, secure, improve, and support the service.</p>
                        <p>Subscriptions, trials, and paid features may be subject to additional billing terms presented when you purchase or upgrade a plan.</p>
                        <p>We may suspend access that violates these terms or places the security or integrity of the platform at risk.</p>
                    </div>
                <?php elseif ($action === 'verify'): ?>
                    <p class="auth-eyebrow">VERIFY YOUR EMAIL</p>
                    <h2>Check your inbox</h2>
                    <p class="auth-subtitle">We sent you a verification link.</p>
                <?php elseif ($action === 'forgot-password'): ?>
                    <p class="auth-eyebrow">ACCOUNT RECOVERY</p>
                    <h2>Reset your password</h2>
                    <p class="auth-subtitle">Enter your account email address.</p>
                <?php elseif ($action === 'reset-password'): ?>
                    <p class="auth-eyebrow">ACCOUNT RECOVERY</p>
                    <h2>Choose a new password</h2>
                    <p class="auth-subtitle">Use at least 8 characters.</p>
                <?php else: ?>
                    <p class="auth-eyebrow">WELCOME BACK</p>
                    <h2>Sign in to BIZCORE</h2>
                    <p class="auth-subtitle">Sign in with your email address or username.</p>
                <?php endif; ?>

                <?php if ($errors): ?>
                    <div class="auth-alert auth-alert-error" role="alert">
                        <?php foreach ($errors as $error): ?>
                            <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($message): ?>
                    <div class="auth-alert auth-alert-success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>

                <?php if ($action === 'register'): ?>
                    <form method="post" class="auth-form" autocomplete="on">
                        <input type="hidden" name="action" value="register">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <div class="auth-name-grid">
                            <label>First name<input name="first_name" value="<?= htmlspecialchars((string) ($_POST['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="given-name" required></label>
                            <label>Last name<input name="last_name" value="<?= htmlspecialchars((string) ($_POST['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="family-name" required></label>
                        </div>
                        <label>Email address<input type="email" name="email" value="<?= htmlspecialchars((string) ($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required></label>
                        <label>Password<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
                        <label>Confirm password<input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required></label>
                        <label class="auth-checkbox"><input type="checkbox" name="terms" <?= isset($_POST['terms']) ? 'checked' : '' ?> required><span>I accept the <a href="?page=terms">Terms of Service</a> and <a href="?page=privacy">Privacy Policy</a>.</span></label>
                        <button class="auth-submit" type="submit">Create account</button>
                    </form>
                <?php elseif ($action === 'verify'): ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="resend-verification">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>Email address<input type="email" name="email" value="<?= htmlspecialchars((string) ($_POST['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="email" required></label>
                        <button class="auth-submit" type="submit">Resend verification email</button>
                    </form>
                    <?php if ($devVerificationUrl && (getenv('APP_ENV') !== 'production')): ?>
                        <div class="auth-dev-link"><strong>Development verification link:</strong><a href="<?= htmlspecialchars($devVerificationUrl, ENT_QUOTES, 'UTF-8') ?>">Verify this account</a></div>
                    <?php endif; ?>
                <?php elseif ($action === 'forgot-password'): ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="forgot-password">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>Email address<input type="email" name="email" autocomplete="email" required></label>
                        <button class="auth-submit" type="submit">Send reset instructions</button>
                    </form>
                    <?php if ($devResetUrl && getenv('APP_ENV') !== 'production'): ?>
                        <div class="auth-dev-link"><strong>Development password reset link:</strong><a href="<?= htmlspecialchars($devResetUrl, ENT_QUOTES, 'UTF-8') ?>">Reset password</a></div>
                    <?php endif; ?>
                <?php elseif ($action === 'reset-password'): ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="reset-password">
                        <input type="hidden" name="token" value="<?= htmlspecialchars((string) ($_GET['token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>New password<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
                        <label>Confirm password<input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required></label>
                        <button class="auth-submit" type="submit">Update password</button>
                    </form>
                <?php else: ?>
                    <form method="post" class="auth-form">
                        <input type="hidden" name="action" value="login">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bizcore_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <label>Username or email<input type="text" name="identifier" autocomplete="username" required></label>
                        <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
                        <button class="auth-submit" type="submit">Sign in</button>
                    </form>
                    <p class="auth-switch"><a href="?action=forgot-password">Forgot your password?</a></p>
                    <p class="auth-switch">New to BIZCORE? <a href="?action=register">Create an account</a></p>
                <?php endif; ?>
            </div>
        </section>
    </main>
</body>
</html>
