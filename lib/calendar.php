<?php

declare(strict_types=1);

require_once __DIR__ . '/authorization.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/workspace.php';

function bizcore_calendar_timezone(int $userId): string
{
    $statement = bizcore_database()->prepare('SELECT time_zone FROM user_preferences WHERE user_id = ?');
    $statement->execute([$userId]);
    $timezone = (string) ($statement->fetchColumn() ?: 'UTC');
    try {
        new DateTimeZone($timezone);
        return $timezone;
    } catch (Throwable) {
        return 'UTC';
    }
}

function bizcore_calendar_list(int $userId): array
{
    $workspaceStatement = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $workspaceStatement->execute([$userId]);
    $workspaceId = (int) $workspaceStatement->fetchColumn();
    if ($workspaceId > 0 && !bizcore_workspace_feature_allowed($userId, $workspaceId, 'calendar')) {
        return [];
    }
    $statement = bizcore_database()->prepare(
        'SELECT c.*, cp.permission
         FROM calendars c
         JOIN calendar_permissions cp ON cp.calendar_id = c.id AND cp.user_id = ?
         ORDER BY CASE WHEN c.calendar_type = "personal" THEN 0 ELSE 1 END, c.name'
    );
    $statement->execute([$userId]);
    return $statement->fetchAll();
}

function bizcore_calendar_permission(int $userId, int $calendarId): ?string
{
    $statement = bizcore_database()->prepare(
        'SELECT permission FROM calendar_permissions WHERE calendar_id = ? AND user_id = ?'
    );
    $statement->execute([$calendarId, $userId]);
    $permission = $statement->fetchColumn();
    return $permission === false ? null : (string) $permission;
}

function bizcore_calendar_can_edit(int $userId, int $calendarId): bool
{
    return in_array(bizcore_calendar_permission($userId, $calendarId), ['edit', 'manage'], true);
}

function bizcore_parse_calendar_datetime(string $value, DateTimeZone $timezone): DateTimeImmutable
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$parsed || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $parsed->format('Y-m-d\TH:i') !== $value) {
        throw new InvalidArgumentException('Enter valid event start and end times.');
    }
    return $parsed;
}

function bizcore_calendar_create_shared(int $userId, string $name, string $memberPermission): int
{
    $user = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $user->execute([$userId]);
    $workspaceId = (int) $user->fetchColumn();
    if ($workspaceId < 1 || !bizcore_user_has_permission($userId, 'calendar.share', $workspaceId)) {
        throw new RuntimeException('You do not have permission to create a shared calendar.');
    }
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 120 || !in_array($memberPermission, ['view', 'edit'], true)) {
        throw new InvalidArgumentException('Enter a calendar name and choose valid member permissions.');
    }

    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $database->beginTransaction();
    try {
        $database->prepare(
            'INSERT INTO calendars (workspace_id, owner_user_id, name, calendar_type, member_permission, created_at)
             VALUES (?, ?, ?, "shared", ?, ?)'
        )->execute([$workspaceId, $userId, $name, $memberPermission, $now]);
        $calendarId = (int) $database->lastInsertId();
        $permissionInsert = $database->prepare(
            'INSERT INTO calendar_permissions (calendar_id, user_id, permission, updated_at) VALUES (?, ?, ?, ?)'
        );
        $members = $database->prepare(
            'SELECT user_id FROM workspace_members WHERE workspace_id = ? AND joined_at IS NOT NULL'
        );
        $members->execute([$workspaceId]);
        foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $memberId) {
            $memberId = (int) $memberId;
            $permissionInsert->execute([
                $calendarId,
                $memberId,
                $memberId === $userId ? 'manage' : $memberPermission,
                $now,
            ]);
        }
        $database->commit();
        return $calendarId;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function bizcore_calendar_set_member_permission(int $actorId, int $calendarId, int $memberId, string $permission): void
{
    $database = bizcore_database();
    $calendarStatement = $database->prepare('SELECT * FROM calendars WHERE id = ? AND calendar_type = "shared"');
    $calendarStatement->execute([$calendarId]);
    $calendar = $calendarStatement->fetch();
    if (!$calendar || !bizcore_user_has_permission($actorId, 'calendar.share', (int) $calendar['workspace_id'])) {
        throw new RuntimeException('You do not have permission to manage this shared calendar.');
    }
    if (!in_array($permission, ['none', 'view', 'edit'], true) || $memberId === (int) $calendar['owner_user_id']) {
        throw new InvalidArgumentException('Choose a valid permission for a team member.');
    }
    $member = $database->prepare(
        'SELECT 1 FROM workspace_members WHERE workspace_id = ? AND user_id = ? AND joined_at IS NOT NULL'
    );
    $member->execute([(int) $calendar['workspace_id'], $memberId]);
    if (!$member->fetchColumn()) {
        throw new RuntimeException('That user is not an active member of this workspace.');
    }
    if ($permission === 'none') {
        $database->prepare('DELETE FROM calendar_permissions WHERE calendar_id = ? AND user_id = ?')
            ->execute([$calendarId, $memberId]);
        return;
    }
    $insert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO calendar_permissions (calendar_id, user_id, permission, updated_at) VALUES (?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE permission = VALUES(permission), updated_at = VALUES(updated_at)'
            : 'INSERT INTO calendar_permissions (calendar_id, user_id, permission, updated_at) VALUES (?, ?, ?, ?)
               ON CONFLICT(calendar_id, user_id) DO UPDATE SET permission = excluded.permission, updated_at = excluded.updated_at'
    );
    $insert->execute([$calendarId, $memberId, $permission, gmdate('Y-m-d H:i:s')]);
}

function bizcore_calendar_event_visible(int $userId, int $eventId): bool
{
    $workspaceStatement = bizcore_database()->prepare(
        'SELECT c.workspace_id FROM calendar_events e JOIN calendars c ON c.id = e.calendar_id WHERE e.id = ?'
    );
    $workspaceStatement->execute([$eventId]);
    $workspaceId = (int) $workspaceStatement->fetchColumn();
    if ($workspaceId < 1 || !bizcore_workspace_feature_allowed($userId, $workspaceId, 'calendar')) {
        return false;
    }
    $statement = bizcore_database()->prepare(
        'SELECT 1
         FROM calendar_events e
         LEFT JOIN calendar_permissions cp ON cp.calendar_id = e.calendar_id AND cp.user_id = ?
         WHERE e.id = ?
           AND (cp.user_id IS NOT NULL OR EXISTS (
               SELECT 1 FROM event_attendees access_attendee
               WHERE access_attendee.event_id = e.id AND (
                   access_attendee.user_id = ? OR LOWER(access_attendee.attendee_email) = (
                       SELECT LOWER(email) FROM users WHERE id = ?
                   )
               )
           ))
           AND (
               e.visibility <> "private"
               OR e.created_by = ?
               OR EXISTS (
                   SELECT 1 FROM event_attendees a
                   WHERE a.event_id = e.id AND (a.user_id = ? OR LOWER(a.attendee_email) = (
                       SELECT LOWER(email) FROM users WHERE id = ?
                   ))
               )
           )
         LIMIT 1'
    );
    $statement->execute([$userId, $eventId, $userId, $userId, $userId, $userId, $userId]);
    return $statement->fetchColumn() !== false;
}

function bizcore_calendar_events(int $userId, string $rangeStartUtc, string $rangeEndUtc, ?int $calendarId = null): array
{
    $workspaceStatement = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $workspaceStatement->execute([$userId]);
    $workspaceId = (int) $workspaceStatement->fetchColumn();
    if ($workspaceId > 0 && !bizcore_workspace_feature_allowed($userId, $workspaceId, 'calendar')) {
        return [];
    }
    $sql = 'SELECT e.*, c.name AS calendar_name, c.calendar_type, c.owner_user_id, cp.permission
            FROM calendar_events e
            JOIN calendars c ON c.id = e.calendar_id
            LEFT JOIN calendar_permissions cp ON cp.calendar_id = c.id AND cp.user_id = ?
            WHERE ((e.recurrence_rule IS NULL AND e.ends_at_utc >= ? AND e.starts_at_utc <= ?)
                OR (e.recurrence_rule IS NOT NULL AND e.starts_at_utc <= ? AND e.recurrence_until_utc >= ?))
              AND (cp.user_id IS NOT NULL OR EXISTS (
                    SELECT 1 FROM event_attendees access_attendee
                    WHERE access_attendee.event_id = e.id AND (
                        access_attendee.user_id = ? OR LOWER(access_attendee.attendee_email) = (SELECT LOWER(email) FROM users WHERE id = ?)
                    )
              ))
              AND (e.visibility <> "private" OR e.created_by = ? OR EXISTS (
                    SELECT 1 FROM event_attendees a
                    WHERE a.event_id = e.id AND (
                        a.user_id = ? OR LOWER(a.attendee_email) = (SELECT LOWER(email) FROM users WHERE id = ?)
                    )
              ))';
    $params = [$userId, $rangeStartUtc, $rangeEndUtc, $rangeEndUtc, $rangeStartUtc, $userId, $userId, $userId, $userId, $userId];
    if ($calendarId !== null) {
        $sql .= ' AND e.calendar_id = ?';
        $params[] = $calendarId;
    }
    $statement = bizcore_database()->prepare($sql . ' ORDER BY e.starts_at_utc, e.id');
    $statement->execute($params);
    $events = [];
    $rangeStart = new DateTimeImmutable($rangeStartUtc, new DateTimeZone('UTC'));
    $rangeEnd = new DateTimeImmutable($rangeEndUtc, new DateTimeZone('UTC'));

    foreach ($statement->fetchAll() as $event) {
        $baseUtc = new DateTimeImmutable($event['starts_at_utc'], new DateTimeZone('UTC'));
        $duration = (new DateTimeImmutable($event['ends_at_utc'], new DateTimeZone('UTC')))->getTimestamp() - $baseUtc->getTimestamp();
        if (empty($event['recurrence_rule'])) {
            if ($baseUtc <= $rangeEnd && $baseUtc->modify('+' . max(0, $duration) . ' seconds') >= $rangeStart) {
                $events[] = bizcore_calendar_occurrence($event, $baseUtc, $duration);
            }
            continue;
        }

        try {
            $zone = new DateTimeZone($event['time_zone']);
        } catch (Throwable) {
            $zone = new DateTimeZone('UTC');
        }
        $localStart = $baseUtc->setTimezone($zone);
        $untilUtc = new DateTimeImmutable($event['recurrence_until_utc'], new DateTimeZone('UTC'));
        $cursor = $localStart;
        $monthlyDay = (int) $localStart->format('j');
        for ($count = 0; $count < 740; $count++) {
            $occurrenceUtc = $cursor->setTimezone(new DateTimeZone('UTC'));
            if ($occurrenceUtc > $untilUtc || $occurrenceUtc > $rangeEnd) {
                break;
            }
            $occurrenceEnd = $occurrenceUtc->modify('+' . max(0, $duration) . ' seconds');
            if ($occurrenceEnd >= $rangeStart) {
                $events[] = bizcore_calendar_occurrence($event, $occurrenceUtc, $duration);
            }
            if ($event['recurrence_rule'] === 'monthly') {
                $firstOfNextMonth = $cursor->modify('first day of next month');
                $next = $firstOfNextMonth
                    ->setDate((int) $firstOfNextMonth->format('Y'), (int) $firstOfNextMonth->format('n'), min($monthlyDay, (int) $firstOfNextMonth->format('t')))
                    ->setTime((int) $cursor->format('H'), (int) $cursor->format('i'), (int) $cursor->format('s'));
            } else {
                $next = match ($event['recurrence_rule']) {
                    'daily' => $cursor->modify('+1 day'),
                    'weekly' => $cursor->modify('+1 week'),
                    default => null,
                };
            }
            if (!$next || $next <= $cursor) {
                break;
            }
            $cursor = $next;
        }
    }
    usort($events, static fn(array $left, array $right): int => strcmp($left['occurrence_start_utc'], $right['occurrence_start_utc']));
    return $events;
}

function bizcore_calendar_occurrence(array $event, DateTimeImmutable $startUtc, int $duration): array
{
    $event['occurrence_start_utc'] = $startUtc->format('Y-m-d H:i:s');
    $event['occurrence_end_utc'] = $startUtc->modify('+' . max(0, $duration) . ' seconds')->format('Y-m-d H:i:s');
    return $event;
}

function bizcore_calendar_get_event(int $userId, int $eventId): ?array
{
    if (!bizcore_calendar_event_visible($userId, $eventId)) {
        return null;
    }
    $statement = bizcore_database()->prepare('SELECT * FROM calendar_events WHERE id = ?');
    $statement->execute([$eventId]);
    $event = $statement->fetch();
    if (!$event) {
        return null;
    }
    $attendees = bizcore_database()->prepare(
        'SELECT attendee_email FROM event_attendees WHERE event_id = ? ORDER BY attendee_email'
    );
    $attendees->execute([$eventId]);
    $event['attendee_emails'] = implode(', ', $attendees->fetchAll(PDO::FETCH_COLUMN));
    $reminder = bizcore_database()->prepare('SELECT minutes_before FROM event_reminders WHERE event_id = ? ORDER BY minutes_before LIMIT 1');
    $reminder->execute([$eventId]);
    $event['reminder_minutes'] = $reminder->fetchColumn();
    return $event;
}

function bizcore_save_calendar_event(int $userId, array $input): int
{
    $database = bizcore_database();
    $eventId = (int) ($input['event_id'] ?? 0);
    $calendarId = filter_var($input['calendar_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$calendarId || !bizcore_calendar_can_edit($userId, (int) $calendarId)) {
        throw new RuntimeException('You do not have permission to add events to this calendar.');
    }
    $title = trim((string) ($input['title'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $timezone = bizcore_calendar_timezone($userId);
    if ($title === '' || mb_strlen($title) > 180 || mb_strlen($description) > 10000) {
        throw new InvalidArgumentException('Enter an event name of 1–180 characters and a description under 10,000 characters.');
    }
    $timezoneObject = new DateTimeZone($timezone);
    $startLocal = bizcore_parse_calendar_datetime((string) ($input['starts_at'] ?? ''), $timezoneObject);
    $endLocal = bizcore_parse_calendar_datetime((string) ($input['ends_at'] ?? ''), $timezoneObject);
    if ($endLocal <= $startLocal || $endLocal->getTimestamp() - $startLocal->getTimestamp() > 366 * 86400) {
        throw new InvalidArgumentException('The event end must follow the start and be within one year.');
    }
    $allDay = !empty($input['all_day']) ? 1 : 0;
    $location = trim((string) ($input['location'] ?? ''));
    $meetingUrl = trim((string) ($input['meeting_url'] ?? ''));
    if (mb_strlen($location) > 255 || ($meetingUrl !== '' && (!filter_var($meetingUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($meetingUrl, PHP_URL_SCHEME)), ['http', 'https'], true)))) {
        throw new InvalidArgumentException('Enter a valid location and an HTTP or HTTPS meeting link.');
    }
    $color = (string) ($input['color'] ?? '#397CC5');
    if (!preg_match('/^#[a-fA-F0-9]{6}$/', $color)) {
        throw new InvalidArgumentException('Choose a valid event color.');
    }
    $visibility = (string) ($input['visibility'] ?? 'default');
    if (!in_array($visibility, ['default', 'private'], true)) {
        throw new InvalidArgumentException('Choose valid event visibility.');
    }
    $recurrence = (string) ($input['recurrence_rule'] ?? '');
    if ($recurrence === 'none') {
        $recurrence = '';
    }
    if ($recurrence !== '' && !in_array($recurrence, ['daily', 'weekly', 'monthly'], true)) {
        throw new InvalidArgumentException('Choose a valid recurrence option.');
    }
    $untilLocal = null;
    if ($recurrence !== '') {
        $untilRaw = (string) ($input['recurrence_until'] ?? '');
        $untilLocal = DateTimeImmutable::createFromFormat('!Y-m-d', $untilRaw, new DateTimeZone($timezone));
        if (!$untilLocal || $untilLocal < $startLocal || $untilLocal->getTimestamp() - $startLocal->getTimestamp() > 730 * 86400) {
            throw new InvalidArgumentException('Recurring events need an end date within two years of their start.');
        }
        $untilLocal = $untilLocal->setTime(23, 59, 59);
    }
    $reminderMinutes = filter_var($input['reminder_minutes'] ?? '', FILTER_VALIDATE_INT);
    if ($reminderMinutes === false || !in_array($reminderMinutes, [0, 5, 10, 15, 30, 60, 1440], true)) {
        throw new InvalidArgumentException('Choose a valid reminder interval.');
    }
    $attendeeEmails = [];
    foreach (preg_split('/[,;\n]+/', (string) ($input['attendees'] ?? '')) ?: [] as $email) {
        $email = strtolower(trim($email));
        if ($email === '') {
            continue;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
            throw new InvalidArgumentException('Every attendee must have a valid email address.');
        }
        $attendeeEmails[$email] = $email;
        if (count($attendeeEmails) > 20) {
            throw new InvalidArgumentException('An event can have up to 20 attendees.');
        }
    }
    if ($eventId > 0) {
        $existing = $database->prepare('SELECT * FROM calendar_events WHERE id = ?');
        $existing->execute([$eventId]);
        $current = $existing->fetch();
        if (!$current || !bizcore_calendar_can_edit($userId, (int) $current['calendar_id'])
            || ($current['visibility'] === 'private' && (int) $current['created_by'] !== $userId)) {
            throw new RuntimeException('You do not have permission to edit this event.');
        }
    }
    $now = gmdate('Y-m-d H:i:s');
    $startsUtc = $startLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $endsUtc = $endLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $untilUtc = $untilLocal?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $database->beginTransaction();
    try {
        if ($eventId > 0) {
            $database->prepare(
                'UPDATE calendar_events SET calendar_id = ?, title = ?, description = ?, starts_at_utc = ?, ends_at_utc = ?,
                    time_zone = ?, all_day = ?, location = ?, meeting_url = ?, color = ?, visibility = ?,
                    recurrence_rule = ?, recurrence_until_utc = ?, updated_at = ? WHERE id = ?'
            )->execute([
                (int) $calendarId, $title, $description, $startsUtc, $endsUtc, $timezone, $allDay, $location ?: null,
                $meetingUrl ?: null, strtoupper($color), $visibility, $recurrence ?: null, $untilUtc, $now, $eventId,
            ]);
            $database->prepare('DELETE FROM event_attendees WHERE event_id = ?')->execute([$eventId]);
            $database->prepare('DELETE FROM event_reminders WHERE event_id = ?')->execute([$eventId]);
        } else {
            $database->prepare(
                'INSERT INTO calendar_events
                    (calendar_id, created_by, title, description, starts_at_utc, ends_at_utc, time_zone, all_day,
                     location, meeting_url, color, visibility, recurrence_rule, recurrence_until_utc, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                (int) $calendarId, $userId, $title, $description, $startsUtc, $endsUtc, $timezone, $allDay,
                $location ?: null, $meetingUrl ?: null, strtoupper($color), $visibility, $recurrence ?: null,
                $untilUtc, $now, $now,
            ]);
            $eventId = (int) $database->lastInsertId();
        }
        $attendeeInsert = $database->prepare(
            'INSERT INTO event_attendees (event_id, user_id, attendee_email, created_at)
             VALUES (?, (SELECT id FROM users WHERE LOWER(email) = ?), ?, ?)'
        );
        foreach ($attendeeEmails as $email) {
            $attendeeInsert->execute([$eventId, $email, $email, $now]);
        }
        if ($reminderMinutes > 0) {
            $database->prepare(
                'INSERT INTO event_reminders (event_id, minutes_before, created_at) VALUES (?, ?, ?)'
            )->execute([$eventId, $reminderMinutes, $now]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }

    if (function_exists('bizcore_create_notification')) {
        foreach ($attendeeEmails as $email) {
            $recipient = $database->prepare('SELECT id, first_name FROM users WHERE LOWER(email) = ?');
            $recipient->execute([$email]);
            $user = $recipient->fetch();
            if ($user && (int) $user['id'] !== $userId) {
                bizcore_create_notification((int) $user['id'], 'calendar', 'Calendar invitation', $title, 'index.php?view=calendar&event=' . $eventId);
            }
            if (function_exists('bizcore_send_email_template')) {
                $organizerStatement = $database->prepare('SELECT first_name FROM users WHERE id = ?');
                $organizerStatement->execute([$userId]);
                bizcore_send_email_template('calendar_invitation', $email, [
                    'title' => $title,
                    'organizer' => (string) ($organizerStatement->fetchColumn() ?: 'A BIZCORE member'),
                    'starts_at' => $startLocal->format('D, M j, Y g:i A'),
                    'description' => $description,
                    'url' => bizcore_app_url('index.php?view=calendar&event=' . $eventId),
                ]);
            }
        }
    }
    return $eventId;
}

function bizcore_delete_calendar_event(int $userId, int $eventId): void
{
    $statement = bizcore_database()->prepare('SELECT * FROM calendar_events WHERE id = ?');
    $statement->execute([$eventId]);
    $event = $statement->fetch();
    if (!$event || !bizcore_calendar_can_edit($userId, (int) $event['calendar_id'])
        || ($event['visibility'] === 'private' && (int) $event['created_by'] !== $userId)) {
        throw new RuntimeException('You do not have permission to delete this event.');
    }
    $attachmentsStatement = bizcore_database()->prepare(
        'SELECT uploaded_by, stored_name, storage_backend FROM event_attachments WHERE event_id = ?'
    );
    $attachmentsStatement->execute([$eventId]);
    $attachments = $attachmentsStatement->fetchAll(PDO::FETCH_ASSOC);
    bizcore_database()->prepare('DELETE FROM calendar_events WHERE id = ?')->execute([$eventId]);
    foreach ($attachments as $attachment) {
        if (($attachment['storage_backend'] ?? 'local') !== 'r2') {
            continue;
        }
        try {
            bizcore_storage_delete_user_asset(
                (int) $attachment['uploaded_by'],
                'calendar-events/' . $eventId . '/' . $attachment['stored_name']
            );
        } catch (Throwable $exception) {
            error_log('BIZCORE event attachment R2 cleanup failed: ' . $exception->getMessage());
        }
    }
    $attachmentPath = dirname(__DIR__) . '/private/event-attachments';
    if (is_dir($attachmentPath)) {
        $files = glob($attachmentPath . '/' . $eventId . '-*');
        foreach ($files ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
