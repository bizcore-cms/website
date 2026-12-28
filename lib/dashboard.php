<?php

declare(strict_types=1);

require_once __DIR__ . '/calendar.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/workspace.php';

function bizcore_log_workspace_activity(int $userId, int $workspaceId, string $action, string $entityType, int $entityId): void
{
    bizcore_database()->prepare(
        'INSERT INTO audit_logs (actor_user_id, workspace_id, action, entity_type, entity_id, created_at)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$userId, $workspaceId, $action, $entityType, (string) $entityId, gmdate('Y-m-d H:i:s')]);
}

function bizcore_dashboard_data(array $user): array
{
    $userId = (int) ($user['id'] ?? 0);
    $workspaceId = (int) ($user['active_workspace_id'] ?? 0);
    if ($userId < 1 || $workspaceId < 1) {
        return [
            'workspace_id' => 0, 'is_host' => false, 'storage_bytes' => 0, 'file_count' => 0,
            'event_count' => 0, 'app_count' => 0, 'team_count' => 0, 'pending_requests' => 0,
            'files' => [], 'events' => [], 'activity' => [], 'projects' => [], 'applications' => [],
        ];
    }

    $database = bizcore_database();
    $membership = $database->prepare(
        'SELECT 1 FROM workspace_members
         WHERE workspace_id = ? AND user_id = ? AND joined_at IS NOT NULL'
    );
    $membership->execute([$workspaceId, $userId]);
    if (!$membership->fetchColumn()) {
        return [
            'workspace_id' => 0, 'is_host' => false, 'storage_bytes' => 0, 'file_count' => 0,
            'event_count' => 0, 'app_count' => 0, 'team_count' => 0, 'pending_requests' => 0,
            'files' => [], 'events' => [], 'activity' => [], 'projects' => [], 'applications' => [],
        ];
    }
    $isHost = bizcore_user_has_permission($userId, 'billing.manage', $workspaceId);
    $canUseStorage = bizcore_workspace_feature_allowed($userId, $workspaceId, 'storage');
    $canUseApps = bizcore_workspace_feature_allowed($userId, $workspaceId, 'apps');
    $canCollaborate = bizcore_workspace_feature_allowed($userId, $workspaceId, 'collaboration');
    $storageBytes = 0;
    $fileCount = 0;
    $files = [];
    if ($canUseStorage) {
        $statement = $database->prepare('SELECT COALESCE(SUM(size_bytes), 0) FROM files WHERE workspace_id = ?');
        $statement->execute([$workspaceId]);
        $storageBytes = (int) $statement->fetchColumn();
        $versionStatement = $database->prepare(
            'SELECT COALESCE(SUM(v.size_bytes), 0)
             FROM storage_file_versions v JOIN files f ON f.id = v.file_id
             WHERE f.workspace_id = ? AND v.object_key <> f.storage_path'
        );
        $versionStatement->execute([$workspaceId]);
        $storageBytes += (int) $versionStatement->fetchColumn();
        $statement = $database->prepare('SELECT COUNT(*) FROM files WHERE workspace_id = ? AND deleted_at IS NULL');
        $statement->execute([$workspaceId]);
        $fileCount = (int) $statement->fetchColumn();
        $fileStatement = $database->prepare(
            'SELECT id, name, mime_type, size_bytes, storage_path, updated_at
             FROM files WHERE workspace_id = ? AND deleted_at IS NULL
             ORDER BY updated_at DESC, id DESC LIMIT 8'
        );
        $fileStatement->execute([$workspaceId]);
        $files = $fileStatement->fetchAll();
    }

    $appCount = 0;
    $applications = [];
    if ($canUseApps) {
        $statement = $database->prepare('SELECT COUNT(*) FROM application_installations WHERE workspace_id = ?');
        $statement->execute([$workspaceId]);
        $appCount = (int) $statement->fetchColumn();
        $applicationStatement = $database->prepare(
            'SELECT a.app_key, a.name FROM application_installations i
             JOIN applications a ON a.id = i.application_id
             WHERE i.workspace_id = ? ORDER BY a.name'
        );
        $applicationStatement->execute([$workspaceId]);
        $applications = $applicationStatement->fetchAll();
    }
    $teamCount = 0;
    $pendingRequests = 0;
    if ($isHost) {
        $statement = $database->prepare('SELECT COUNT(DISTINCT user_id) FROM workspace_members WHERE workspace_id = ? AND role = "team_member" AND joined_at IS NOT NULL');
        $statement->execute([$workspaceId]);
        $teamCount = (int) $statement->fetchColumn();
        $statement = $database->prepare('SELECT COUNT(*) FROM application_requests WHERE workspace_id = ? AND status = "pending"');
        $statement->execute([$workspaceId]);
        $pendingRequests = (int) $statement->fetchColumn();
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $weekEnd = $now->modify('+7 days');
    $events = bizcore_calendar_events(
        $userId,
        $now->format('Y-m-d H:i:s'),
        $weekEnd->format('Y-m-d H:i:s')
    );
    $eventCount = count($events);
    $events = array_slice($events, 0, 5);

    $projects = [];
    $activity = [];
    if ($canCollaborate) {
        $projectStatement = $database->prepare(
            'SELECT id, name, updated_at FROM workspace_projects WHERE workspace_id = ? ORDER BY updated_at DESC, id DESC LIMIT 20'
        );
        $projectStatement->execute([$workspaceId]);
        $projects = $projectStatement->fetchAll();
    }
    if ($isHost) {
        $activityStatement = $database->prepare(
            'SELECT a.action, a.entity_type, a.created_at, u.first_name, u.last_name
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id
             WHERE a.workspace_id = ? ORDER BY a.created_at DESC, a.id DESC LIMIT 8'
        );
        $activityStatement->execute([$workspaceId]);
        $activity = $activityStatement->fetchAll();
    }

    return [
        'workspace_id' => $workspaceId,
        'is_host' => $isHost,
        'storage_bytes' => $storageBytes,
        'file_count' => $fileCount,
        'event_count' => $eventCount,
        'app_count' => $appCount,
        'team_count' => $teamCount,
        'pending_requests' => $pendingRequests,
        'files' => $files,
        'events' => $events,
        'activity' => $activity,
        'projects' => $projects,
        'applications' => $applications,
    ];
}

function bizcore_create_workspace_resource(int $userId, string $type, array $input): int
{
    $database = bizcore_database();
    $userStatement = $database->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $userStatement->execute([$userId]);
    $workspaceId = (int) $userStatement->fetchColumn();
    if ($workspaceId < 1) {
        throw new RuntimeException('An active workspace is required to create this item.');
    }
    $feature = match ($type) {
        'project', 'message' => 'collaboration',
        'file', 'folder' => 'storage',
        'document', 'spreadsheet', 'note' => 'documents',
        default => null,
    };
    if ($feature === null) {
        throw new InvalidArgumentException('Unsupported workspace item type.');
    }
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, $feature)) {
        throw new RuntimeException('Your Host has disabled this workspace feature for your account.');
    }
    $name = trim((string) ($input['name'] ?? ''));
    $now = gmdate('Y-m-d H:i:s');
    if ($name === '' || mb_strlen($name) > 180) {
        throw new InvalidArgumentException('Enter a name of 1–180 characters.');
    }
    if ($type === 'project') {
        $database->prepare(
            'INSERT INTO workspace_projects (workspace_id, owner_user_id, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$workspaceId, $userId, $name, $now, $now]);
        $id = (int) $database->lastInsertId();
        bizcore_log_workspace_activity($userId, $workspaceId, 'project.created', 'project', $id);
        return $id;
    }
    if ($type === 'folder') {
        $database->prepare(
            'INSERT INTO folders (workspace_id, owner_user_id, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$workspaceId, $userId, $name, $now, $now]);
        $id = (int) $database->lastInsertId();
        bizcore_log_workspace_activity($userId, $workspaceId, 'folder.created', 'folder', $id);
        return $id;
    }
    if ($type === 'file') {
        $mimeType = trim((string) ($input['mime_type'] ?? 'application/octet-stream'));
        $sizeBytes = filter_var($input['size_bytes'] ?? 0, FILTER_VALIDATE_INT);
        $storagePath = (string) ($input['storage_path'] ?? '');
        if ($mimeType === '' || strlen($mimeType) > 120 || $sizeBytes === false || $sizeBytes < 0
            || ($storagePath !== '' && !preg_match('/^[a-f0-9]{32}$/', $storagePath))) {
            throw new InvalidArgumentException('The uploaded file metadata is invalid.');
        }
        $database->prepare(
            'INSERT INTO files (workspace_id, owner_user_id, name, mime_type, size_bytes, storage_path, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$workspaceId, $userId, $name, $mimeType, $sizeBytes, $storagePath ?: null, $now, $now]);
        $id = (int) $database->lastInsertId();
        bizcore_log_workspace_activity($userId, $workspaceId, 'file.created', 'file', $id);
        return $id;
    }
    if (in_array($type, ['document', 'spreadsheet', 'note'], true)) {
        $database->prepare(
            'INSERT INTO workspace_documents (workspace_id, owner_user_id, document_type, title, content, created_at, updated_at)
             VALUES (?, ?, ?, ?, "", ?, ?)'
        )->execute([$workspaceId, $userId, $type, $name, $now, $now]);
        $id = (int) $database->lastInsertId();
        bizcore_log_workspace_activity($userId, $workspaceId, $type . '.created', 'document', $id);
        return $id;
    }
    if ($type === 'message') {
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 5000) {
            throw new InvalidArgumentException('Enter a message of 1–5,000 characters.');
        }
        $database->prepare(
            'INSERT INTO workspace_messages (workspace_id, sender_user_id, subject, body, created_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$workspaceId, $userId, $name, $body, $now]);
        $id = (int) $database->lastInsertId();
        $members = $database->prepare(
            'SELECT user_id FROM workspace_members WHERE workspace_id = ? AND user_id <> ? AND joined_at IS NOT NULL'
        );
        $members->execute([$workspaceId, $userId]);
        foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $memberId) {
            bizcore_create_notification((int) $memberId, 'workspace', 'New workspace message', $name, 'index.php?view=messages');
        }
        bizcore_log_workspace_activity($userId, $workspaceId, 'message.created', 'message', $id);
        return $id;
    }
    throw new InvalidArgumentException('Unsupported workspace item type.');
}

function bizcore_save_workspace_document(int $userId, int $documentId, string $title, string $content): void
{
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 180 || mb_strlen($content) > 100000) {
        throw new InvalidArgumentException('Enter a title of 1–180 characters and content under 100,000 characters.');
    }
    $database = bizcore_database();
    $document = $database->prepare('SELECT workspace_id FROM workspace_documents WHERE id = ?');
    $document->execute([$documentId]);
    $workspaceId = (int) $document->fetchColumn();
    if ($workspaceId < 1) {
        throw new RuntimeException('That document could not be found.');
    }
    $member = $database->prepare(
        'SELECT 1 FROM workspace_members WHERE workspace_id = ? AND user_id = ? AND joined_at IS NOT NULL'
    );
    $member->execute([$workspaceId, $userId]);
    if (!$member->fetchColumn()) {
        throw new RuntimeException('You do not have access to this document.');
    }
    $database->prepare('UPDATE workspace_documents SET title = ?, content = ?, updated_at = ? WHERE id = ?')
        ->execute([$title, $content, gmdate('Y-m-d H:i:s'), $documentId]);
}

function bizcore_save_user_timezone(int $userId, string $timezone): void
{
    try {
        new DateTimeZone($timezone);
    } catch (Throwable) {
        throw new InvalidArgumentException('Choose a valid timezone.');
    }
    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $statement = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO user_preferences (user_id, appearance, time_zone, updated_at) VALUES (?, "system", ?, ?)
               ON DUPLICATE KEY UPDATE time_zone = VALUES(time_zone), updated_at = VALUES(updated_at)'
            : 'INSERT INTO user_preferences (user_id, appearance, time_zone, updated_at) VALUES (?, "system", ?, ?)
               ON CONFLICT(user_id) DO UPDATE SET time_zone = excluded.time_zone, updated_at = excluded.updated_at'
    );
    $statement->execute([$userId, $timezone, $now]);
}
