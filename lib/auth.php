<?php

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/authorization.php';

function bizcore_start_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function bizcore_csrf_token(): string
{
    return (string) ($_SESSION['csrf_token'] ?? '');
}

function bizcore_verify_csrf(): bool
{
    $provided = (string) ($_POST['csrf_token'] ?? '');
    return $provided !== '' && hash_equals(bizcore_csrf_token(), $provided);
}

function bizcore_admin_config_value(string $key): ?string
{
    if (!in_array($key, ['ADMIN_NAME', 'ADMIN_EMAIL', 'ADMIN_PASSWORD'], true)) {
        throw new InvalidArgumentException('Unsupported admin configuration key.');
    }

    $value = getenv($key);
    if ($value !== false) {
        return $value;
    }
    if (isset($_SERVER[$key])) {
        return (string) $_SERVER[$key];
    }
    if (isset($_ENV[$key])) {
        return (string) $_ENV[$key];
    }

    $envFile = dirname(__DIR__) . '/.env';
    if (!is_readable($envFile)) {
        return null;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return null;
    }
    foreach ($lines as $line) {
        if (!preg_match('/^\s*' . preg_quote($key, '/') . '\s*=\s*(.*?)\s*$/', $line, $matches)) {
            continue;
        }

        $value = $matches[1];
        if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
            return stripcslashes(substr($value, 1, -1));
        }
        if (strlen($value) >= 2 && $value[0] === "'" && str_ends_with($value, "'")) {
            return substr($value, 1, -1);
        }

        $value = preg_replace('/\s+#.*$/', '', $value);
        return trim((string) $value);
    }

    return null;
}

function bizcore_admin_config(): ?array
{
    $email = bizcore_admin_config_value('ADMIN_EMAIL');
    $password = bizcore_admin_config_value('ADMIN_PASSWORD');
    if ($email === null || $password === null || trim($email) === '' || $password === '') {
        return null;
    }

    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    return [
        'name' => trim(bizcore_admin_config_value('ADMIN_NAME') ?? '') ?: 'BIZCORE Admin',
        'email' => $email,
        'password' => $password,
    ];
}

function bizcore_admin_user(array $config): array
{
    return [
        'id' => 0,
        'first_name' => $config['name'],
        'last_name' => '',
        'email' => $config['email'],
        'username' => 'ADMIN',
        'primary_role' => 'admin',
        'active_workspace_id' => null,
    ];
}

function bizcore_current_user(): ?array
{
    if (!empty($_SESSION['admin_authenticated'])) {
        $config = bizcore_admin_config();
        if ($config && hash_equals($config['email'], (string) ($_SESSION['admin_email'] ?? ''))) {
            return bizcore_admin_user($config);
        }
        unset($_SESSION['admin_authenticated'], $_SESSION['admin_email']);
    }

    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $statement = bizcore_database()->prepare('SELECT * FROM users WHERE id = ?');
    $statement->execute([(int) $_SESSION['user_id']]);
    $user = $statement->fetch();
    return $user ?: null;
}

function bizcore_random_username(int $length = 10): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    if ($length < 3 || $length > 10) {
        throw new InvalidArgumentException('Usernames must be between 3 and 10 characters.');
    }

    $username = [
        'ABCDEFGHIJKLMNOPQRSTUVWXYZ'[random_int(0, 25)],
        'abcdefghijklmnopqrstuvwxyz'[random_int(0, 25)],
        '0123456789'[random_int(0, 9)],
    ];
    for ($index = 3; $index < $length; $index++) {
        $username[] = $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    for ($index = $length - 1; $index > 0; $index--) {
        $swapIndex = random_int(0, $index);
        [$username[$index], $username[$swapIndex]] = [$username[$swapIndex], $username[$index]];
    }

    return implode('', $username);
}

function bizcore_register_user(string $firstName, string $lastName, string $email, string $password): array
{
    $firstName = trim($firstName);
    $lastName = trim($lastName);
    $database = bizcore_database();
    $normalizedEmail = strtolower(trim($email));
    if ($firstName === '' || $lastName === '' || !filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('A first name, last name, and valid email address are required.');
    }
    if (strlen($firstName) > 100 || strlen($lastName) > 100 || strlen($password) < 8) {
        throw new InvalidArgumentException('Names must be 100 characters or fewer and passwords must contain at least 8 characters.');
    }

    $now = gmdate('Y-m-d H:i:s');
    $token = bin2hex(random_bytes(32));
    $database->beginTransaction();
    $userId = 0;
    try {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $username = bizcore_random_username();
            try {
                $statement = $database->prepare(
                    'INSERT INTO users
                        (first_name, last_name, email, username, password_hash, terms_accepted_at, primary_role,
                         email_verified_at, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, "free", NULL, ?, ?)'
                );
                $statement->execute([
                    $firstName,
                    $lastName,
                    $normalizedEmail,
                    $username,
                    password_hash($password, PASSWORD_DEFAULT),
                    $now,
                    $now,
                    $now,
                ]);
                $userId = (int) $database->lastInsertId();
                break;
            } catch (PDOException $exception) {
                $message = $exception->getMessage();
                $isUsernameCollision =
                    str_contains($message, 'UNIQUE constraint failed: users.username')
                    || str_contains($message, 'uq_users_username')
                    || str_contains($message, 'for key \'uq_users_username\'');
                if ($isUsernameCollision) {
                    continue;
                }
                throw $exception;
            }
        }

        if ($userId < 1) {
            throw new RuntimeException('Unable to generate a unique username.');
        }

        $workspaceStatement = $database->prepare(
            'INSERT INTO workspaces (name, owner_user_id, plan, trial_ends_at, created_at)
             VALUES (?, ?, "free_trial", ?, ?)'
        );
        $workspaceStatement->execute([
            trim($firstName) . '\'s Workspace',
            $userId,
            gmdate('Y-m-d H:i:s', time() + 30 * 86400),
            $now,
        ]);
        $workspaceId = (int) $database->lastInsertId();

        $membershipStatement = $database->prepare(
            'INSERT INTO workspace_memberships
                (workspace_id, user_id, role, permissions, joined_at, invited_at)
             VALUES (?, ?, "host", "{}", ?, ?)'
        );
        $membershipStatement->execute([$workspaceId, $userId, $now, $now]);
        $database->prepare(
            'INSERT INTO workspace_members (workspace_id, user_id, role, permissions, joined_at, invited_at)
             VALUES (?, ?, "host", "{}", ?, ?)'
        )->execute([$workspaceId, $userId, $now, $now]);
        bizcore_assign_role($database, $userId, 'free_member', null, $now);
        bizcore_assign_role($database, $userId, 'host', $workspaceId, $now);

        $database->prepare('UPDATE users SET active_workspace_id = ?, updated_at = ? WHERE id = ?')
            ->execute([$workspaceId, $now, $userId]);

        $database->prepare(
            'INSERT INTO calendars (workspace_id, owner_user_id, name, calendar_type, created_at)
             VALUES (?, ?, "Personal", "personal", ?)'
        )->execute([$workspaceId, $userId, $now]);
        $calendarId = (int) $database->lastInsertId();
        $database->prepare(
            'INSERT INTO calendar_permissions (calendar_id, user_id, permission, updated_at)
             VALUES (?, ?, "manage", ?)'
        )->execute([$calendarId, $userId, $now]);
        $installApplication = $database->prepare(
            'INSERT INTO application_installations (workspace_id, application_id, installed_by, installed_at)
             SELECT ?, id, ?, ? FROM applications WHERE mandatory = 1'
        );
        $installApplication->execute([$workspaceId, $userId, $now]);
        $preference = $database->prepare(
            'INSERT INTO user_preferences (user_id, appearance, time_zone, updated_at) VALUES (?, "system", "UTC", ?)'
        );
        $preference->execute([$userId, $now]);
        $notificationPreference = $database->prepare(
            'INSERT INTO notification_preferences (user_id, category, updated_at) VALUES (?, ?, ?)'
        );
        foreach (['calendar', 'workspace', 'billing', 'support'] as $category) {
            $notificationPreference->execute([$userId, $category, $now]);
        }

        $driveName = 'USD-' . $username . '-001';
        $driveStatement = $database->prepare(
            'INSERT INTO storage_drives (user_id, workspace_id, username, drive_name, drive_number, created_at)
             SELECT ?, ?, ?, ?, 1, ?
             WHERE NOT EXISTS (SELECT 1 FROM storage_drives WHERE user_id = ? AND drive_number = 1)'
        );
        $driveStatement->execute([$userId, $workspaceId, $username, $driveName, $now, $userId]);

        $database->prepare(
            'INSERT INTO email_verification_tokens (user_id, token_hash, expires_at, created_at)
             VALUES (?, ?, ?, ?)'
        )->execute([
            $userId,
            hash('sha256', $token),
            gmdate('Y-m-d H:i:s', time() + 86400),
            $now,
        ]);

        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }

    return [
        'id' => $userId,
        'username' => $username,
        'token' => $token,
    ];
}

function bizcore_verify_email(string $token): bool
{
    $database = bizcore_database();
    $hash = hash('sha256', $token);
    $statement = $database->prepare(
        'SELECT * FROM email_verification_tokens
         WHERE token_hash = ? AND used_at IS NULL AND expires_at >= ?'
    );
    $statement->execute([$hash, gmdate('Y-m-d H:i:s')]);
    $record = $statement->fetch();
    if (!$record) {
        return false;
    }

    $now = gmdate('Y-m-d H:i:s');
    $database->beginTransaction();
    try {
        $database->prepare('UPDATE email_verification_tokens SET used_at = ? WHERE id = ?')
            ->execute([$now, $record['id']]);
        $database->prepare('UPDATE users SET email_verified_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$now, $now, $record['user_id']]);
        $database->commit();
        return true;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function bizcore_login(string $identifier, string $password): array
{
    $identifier = trim($identifier);
    $identifierHash = hash('sha256', strtolower($identifier));
    $addressHash = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $windowStart = gmdate('Y-m-d H:i:s', time() - 900);
    $database->prepare('DELETE FROM login_attempts WHERE created_at < ?')
        ->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
    $attemptsStatement = $database->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE identifier_hash = ? AND address_hash = ? AND successful = 0 AND created_at >= ?'
    );
    $attemptsStatement->execute([$identifierHash, $addressHash, $windowStart]);
    if ((int) $attemptsStatement->fetchColumn() >= 5) {
        throw new RuntimeException('Too many unsuccessful sign-in attempts. Try again later.');
    }

    $admin = bizcore_admin_config();
    if ($admin && strtolower($identifier) === $admin['email']) {
        if (!hash_equals($admin['password'], $password)) {
            $database->prepare(
                'INSERT INTO login_attempts (identifier_hash, address_hash, successful, created_at) VALUES (?, ?, 0, ?)'
            )->execute([$identifierHash, $addressHash, $now]);
            throw new RuntimeException('The username/email or password is incorrect.');
        }

        $database->prepare(
            'INSERT INTO login_attempts (identifier_hash, address_hash, successful, created_at) VALUES (?, ?, 1, ?)'
        )->execute([$identifierHash, $addressHash, $now]);
        $database->prepare(
            'DELETE FROM login_attempts WHERE identifier_hash = ? AND address_hash = ? AND successful = 0'
        )->execute([$identifierHash, $addressHash]);
        session_regenerate_id(true);
        unset($_SESSION['user_id']);
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_email'] = $admin['email'];
        return bizcore_admin_user($admin);
    }

    if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
        $statement = $database->prepare('SELECT * FROM users WHERE email = ?');
        $statement->execute([strtolower($identifier)]);
    } else {
        $usernameCondition = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'BINARY username = BINARY ?'
            : 'username = ?';
        $statement = $database->prepare('SELECT * FROM users WHERE ' . $usernameCondition);
        $statement->execute([$identifier]);
    }
    $user = $statement->fetch();
    if (!$user || !password_verify($password, $user['password_hash'])) {
        $database->prepare(
            'INSERT INTO login_attempts (identifier_hash, address_hash, successful, created_at) VALUES (?, ?, 0, ?)'
        )->execute([$identifierHash, $addressHash, $now]);
        throw new RuntimeException('The username/email or password is incorrect.');
    }
    if (empty($user['email_verified_at'])) {
        $database->prepare(
            'INSERT INTO login_attempts (identifier_hash, address_hash, successful, created_at) VALUES (?, ?, 0, ?)'
        )->execute([$identifierHash, $addressHash, $now]);
        throw new RuntimeException('Please verify your email address before signing in.');
    }
    $database->prepare(
        'INSERT INTO login_attempts (identifier_hash, address_hash, successful, created_at) VALUES (?, ?, 1, ?)'
    )->execute([$identifierHash, $addressHash, $now]);
    $database->prepare(
        'DELETE FROM login_attempts WHERE identifier_hash = ? AND address_hash = ? AND successful = 0'
    )->execute([$identifierHash, $addressHash]);
    session_regenerate_id(true);
    unset($_SESSION['admin_authenticated'], $_SESSION['admin_email']);
    $_SESSION['user_id'] = (int) $user['id'];
    return $user;
}

function bizcore_logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}
