<?php

declare(strict_types=1);

require_once __DIR__ . '/email.php';

function bizcore_notification_preference(int $userId, string $category): array
{
    $statement = bizcore_database()->prepare(
        'SELECT in_app_enabled, email_enabled FROM notification_preferences WHERE user_id = ? AND category = ?'
    );
    $statement->execute([$userId, $category]);
    $preference = $statement->fetch();
    return $preference ?: ['in_app_enabled' => 1, 'email_enabled' => 0];
}

function bizcore_create_notification(
    int $userId,
    string $category,
    string $title,
    string $body,
    string $url = ''
): ?int {
    if ($userId < 1 || !in_array($category, ['calendar', 'workspace', 'billing', 'support'], true)) {
        throw new InvalidArgumentException('A valid recipient and notification category are required.');
    }
    $preference = bizcore_notification_preference($userId, $category);
    if (!(bool) $preference['in_app_enabled']) {
        return null;
    }
    $database = bizcore_database();
    $database->prepare(
        'INSERT INTO notifications (user_id, notification_key, title, body, payload, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        $category,
        mb_substr(trim($title), 0, 255),
        mb_substr(trim($body), 0, 2000),
        $url !== '' ? json_encode(['url' => $url], JSON_THROW_ON_ERROR) : null,
        gmdate('Y-m-d H:i:s'),
    ]);
    $notificationId = (int) $database->lastInsertId();
    if ((bool) $preference['email_enabled']) {
        $userStatement = $database->prepare('SELECT email FROM users WHERE id = ?');
        $userStatement->execute([$userId]);
        $email = $userStatement->fetchColumn();
        if ($email && function_exists('bizcore_send_email_template')) {
            bizcore_send_email_template('notification', (string) $email, ['title' => $title, 'body' => $body, 'url' => $url]);
        }
    }
    return $notificationId;
}

function bizcore_notifications_for_user(int $userId, int $limit = 50): array
{
    $limit = max(1, min(100, $limit));
    $statement = bizcore_database()->prepare(
        'SELECT id, notification_key, title, body, payload, read_at, created_at
         FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . $limit
    );
    $statement->execute([$userId]);
    return $statement->fetchAll();
}

function bizcore_unread_notification_count(int $userId): int
{
    $statement = bizcore_database()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
    $statement->execute([$userId]);
    return (int) $statement->fetchColumn();
}

function bizcore_mark_notification_read(int $userId, int $notificationId): void
{
    bizcore_database()->prepare(
        'UPDATE notifications SET read_at = ? WHERE id = ? AND user_id = ? AND read_at IS NULL'
    )->execute([gmdate('Y-m-d H:i:s'), $notificationId, $userId]);
}

function bizcore_mark_all_notifications_read(int $userId): void
{
    bizcore_database()->prepare(
        'UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL'
    )->execute([gmdate('Y-m-d H:i:s'), $userId]);
}

function bizcore_save_notification_preferences(int $userId, array $input): void
{
    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $upsert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO notification_preferences (user_id, category, in_app_enabled, email_enabled, updated_at)
               VALUES (?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE in_app_enabled = VALUES(in_app_enabled), email_enabled = VALUES(email_enabled), updated_at = VALUES(updated_at)'
            : 'INSERT INTO notification_preferences (user_id, category, in_app_enabled, email_enabled, updated_at)
               VALUES (?, ?, ?, ?, ?)
               ON CONFLICT(user_id, category) DO UPDATE SET in_app_enabled = excluded.in_app_enabled,
                   email_enabled = excluded.email_enabled, updated_at = excluded.updated_at'
    );
    foreach (['calendar', 'workspace', 'billing', 'support'] as $category) {
        $upsert->execute([
            $userId,
            $category,
            isset($input['in_app'][$category]) ? 1 : 0,
            isset($input['email'][$category]) ? 1 : 0,
            $now,
        ]);
    }
}

function bizcore_process_due_calendar_reminders(): int
{
    $database = bizcore_database();
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $reminders = $database->query(
        'SELECT r.id AS reminder_id, r.minutes_before, e.id AS event_id, e.title, e.starts_at_utc, e.created_by
         FROM event_reminders r JOIN calendar_events e ON e.id = r.event_id
         WHERE r.sent_at IS NULL ORDER BY e.starts_at_utc LIMIT 500'
    )->fetchAll();
    $sent = 0;
    foreach ($reminders as $reminder) {
        $eventStart = new DateTimeImmutable($reminder['starts_at_utc'], new DateTimeZone('UTC'));
        if ($eventStart <= $now) {
            $database->prepare('UPDATE event_reminders SET sent_at = ? WHERE id = ? AND sent_at IS NULL')
                ->execute([$now->format('Y-m-d H:i:s'), (int) $reminder['reminder_id']]);
            continue;
        }
        $dueAt = $eventStart->modify('-' . (int) $reminder['minutes_before'] . ' minutes');
        if ($dueAt > $now) {
            continue;
        }
        $recipientStatement = $database->prepare(
            'SELECT user_id FROM (
                SELECT ? AS user_id
                UNION SELECT user_id FROM event_attendees WHERE event_id = ? AND user_id IS NOT NULL
            ) recipients'
        );
        $recipientStatement->execute([(int) $reminder['created_by'], (int) $reminder['event_id']]);
        foreach ($recipientStatement->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
            bizcore_create_notification(
                (int) $recipientId,
                'calendar',
                'Calendar reminder',
                (string) $reminder['title'] . ' starts at ' . $eventStart->format('M j, Y H:i') . ' UTC.',
                'index.php?view=calendar&event=' . (int) $reminder['event_id']
            );
        }
        $database->prepare('UPDATE event_reminders SET sent_at = ? WHERE id = ? AND sent_at IS NULL')
            ->execute([$now->format('Y-m-d H:i:s'), (int) $reminder['reminder_id']]);
        $sent++;
    }
    return $sent;
}
