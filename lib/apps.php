<?php

declare(strict_types=1);

require_once __DIR__ . '/notifications.php';

function bizcore_apps_workspace(int $userId): int
{
    $statement = bizcore_database()->prepare(
        'SELECT u.active_workspace_id
         FROM users u JOIN workspace_members wm
           ON wm.workspace_id = u.active_workspace_id AND wm.user_id = u.id AND wm.joined_at IS NOT NULL
         WHERE u.id = ?'
    );
    $statement->execute([$userId]);
    $workspaceId = (int) $statement->fetchColumn();
    if ($workspaceId < 1) {
        throw new RuntimeException('An active workspace is required to use applications.');
    }
    return $workspaceId;
}

function bizcore_apps_catalog(int $userId): array
{
    $workspaceId = bizcore_apps_workspace($userId);
    $statement = bizcore_database()->prepare(
        'SELECT a.*, i.id AS installation_id, i.settings_json, i.installed_at
         FROM applications a
         LEFT JOIN application_installations i
           ON i.application_id = a.id AND i.workspace_id = ?
         WHERE a.is_active = 1 ORDER BY a.mandatory DESC, a.name'
    );
    $statement->execute([$workspaceId]);
    return $statement->fetchAll();
}

function bizcore_apps_require_installed(int $userId, string $appKey): array
{
    if (!preg_match('/^[a-z0-9_-]{1,50}$/', $appKey)) {
        throw new InvalidArgumentException('Choose a valid application.');
    }
    $workspaceId = bizcore_apps_workspace($userId);
    $statement = bizcore_database()->prepare(
        'SELECT a.*, i.id AS installation_id, i.settings_json
         FROM applications a JOIN application_installations i ON i.application_id = a.id
         WHERE a.app_key = ? AND a.is_active = 1 AND i.workspace_id = ?'
    );
    $statement->execute([$appKey, $workspaceId]);
    $application = $statement->fetch();
    if (!$application) {
        throw new RuntimeException('This application is not installed in the active workspace.');
    }
    return $application;
}

function bizcore_apps_install(int $userId, string $appKey): string
{
    $workspaceId = bizcore_apps_workspace($userId);
    $statement = bizcore_database()->prepare('SELECT id, mandatory, name FROM applications WHERE app_key = ? AND is_active = 1');
    $statement->execute([$appKey]);
    $application = $statement->fetch();
    if (!$application) {
        throw new RuntimeException('That application is not available.');
    }
    if (!empty($application['mandatory'])) {
        return 'installed';
    }
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        $database = bizcore_database();
        $database->beginTransaction();
        try {
            if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $database->prepare('SELECT id FROM workspaces WHERE id = ? FOR UPDATE')->execute([$workspaceId]);
            }
            $existing = $database->prepare(
                'SELECT id FROM application_requests
                 WHERE workspace_id = ? AND application_id = ? AND requested_by = ? AND status = "pending"'
            );
            $existing->execute([$workspaceId, (int) $application['id'], $userId]);
            if ($existing->fetchColumn() !== false) {
                $database->commit();
                return 'requested';
            }
            $now = gmdate('Y-m-d H:i:s');
            $database->prepare(
                'INSERT INTO application_requests (workspace_id, application_id, requested_by, status, created_at, updated_at)
                 VALUES (?, ?, ?, "pending", ?, ?)'
            )->execute([$workspaceId, (int) $application['id'], $userId, $now, $now]);
            $database->commit();
        } catch (Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
        $hosts = $database->prepare(
            'SELECT user_id FROM workspace_members
             WHERE workspace_id = ? AND role = "host" AND joined_at IS NOT NULL'
        );
        $hosts->execute([$workspaceId]);
        foreach ($hosts->fetchAll(PDO::FETCH_COLUMN) as $hostId) {
            bizcore_create_notification(
                (int) $hostId,
                'workspace',
                'Application request',
                'A team member requested ' . $application['name'] . '.',
                'index.php?view=apps'
            );
        }
        return 'requested';
    }
    $now = gmdate('Y-m-d H:i:s');
    $insert = bizcore_database()->prepare(
        'INSERT ' . (bizcore_database()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'IGNORE ' : 'OR IGNORE ')
        . 'INTO application_installations (workspace_id, application_id, installed_by, installed_at)
           VALUES (?, ?, ?, ?)'
    );
    $insert->execute([$workspaceId, (int) $application['id'], $userId, $now]);
    return 'installed';
}

function bizcore_apps_pending_requests(int $userId): array
{
    $workspaceId = bizcore_apps_workspace($userId);
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        return [];
    }
    $statement = bizcore_database()->prepare(
        'SELECT r.id, r.created_at, a.name AS application_name, a.app_key,
                u.first_name, u.last_name, u.email
         FROM application_requests r
         JOIN applications a ON a.id = r.application_id
         JOIN users u ON u.id = r.requested_by
         WHERE r.workspace_id = ? AND r.status = "pending"
         ORDER BY r.created_at, r.id'
    );
    $statement->execute([$workspaceId]);
    return $statement->fetchAll();
}

function bizcore_apps_review_request(int $userId, int $requestId, string $decision): void
{
    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new InvalidArgumentException('Choose approve or reject for this application request.');
    }
    $workspaceId = bizcore_apps_workspace($userId);
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        throw new RuntimeException('Only a Host can review workspace application requests.');
    }
    $database = bizcore_database();
    $database->beginTransaction();
    try {
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $database->prepare('SELECT id FROM workspaces WHERE id = ? FOR UPDATE')->execute([$workspaceId]);
        }
        $request = $database->prepare(
            'SELECT r.application_id, r.requested_by, a.name AS application_name
             FROM application_requests r JOIN applications a ON a.id = r.application_id
             WHERE r.id = ? AND r.workspace_id = ? AND r.status = "pending"'
        );
        $request->execute([$requestId, $workspaceId]);
        $requestData = $request->fetch();
        if (!$requestData) {
            throw new RuntimeException('That application request is no longer pending.');
        }
        $update = $database->prepare(
            'UPDATE application_requests SET status = ?, updated_at = ?
             WHERE id = ? AND workspace_id = ? AND status = "pending"'
        );
        $update->execute([$decision === 'approve' ? 'approved' : 'rejected', gmdate('Y-m-d H:i:s'), $requestId, $workspaceId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('That application request is no longer pending.');
        }
        if ($decision === 'approve') {
            $database->prepare(
                'INSERT ' . ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'IGNORE ' : 'OR IGNORE ')
                . 'INTO application_installations (workspace_id, application_id, installed_by, installed_at)
                   VALUES (?, ?, ?, ?)'
            )->execute([$workspaceId, (int) $requestData['application_id'], $userId, gmdate('Y-m-d H:i:s')]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
    bizcore_create_notification(
        (int) $requestData['requested_by'],
        'workspace',
        $decision === 'approve' ? 'Application approved' : 'Application request declined',
        'Your request for ' . $requestData['application_name'] . ' was '
            . ($decision === 'approve' ? 'approved.' : 'declined.'),
        'index.php?view=apps'
    );
}

function bizcore_apps_uninstall(int $userId, string $appKey): void
{
    $workspaceId = bizcore_apps_workspace($userId);
    $statement = bizcore_database()->prepare('SELECT id, mandatory FROM applications WHERE app_key = ? AND is_active = 1');
    $statement->execute([$appKey]);
    $application = $statement->fetch();
    if (!$application) {
        throw new RuntimeException('That application is not available.');
    }
    if (!empty($application['mandatory'])) {
        throw new RuntimeException('Mandatory BIZCORE applications cannot be uninstalled.');
    }
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        throw new RuntimeException('Only a Host can manage workspace applications.');
    }
    bizcore_database()->prepare(
        'DELETE FROM application_installations WHERE workspace_id = ? AND application_id = ?'
    )->execute([$workspaceId, (int) $application['id']]);
}

function bizcore_apps_save_settings(int $userId, string $appKey, string $settingsJson): void
{
    $application = bizcore_apps_require_installed($userId, $appKey);
    $workspaceId = bizcore_apps_workspace($userId);
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        throw new RuntimeException('Only a Host can change workspace application settings.');
    }
    if (strlen($settingsJson) > 4000) {
        throw new InvalidArgumentException('Application settings must be under 4,000 bytes.');
    }
    try {
        $settings = json_decode($settingsJson === '' ? '{}' : $settingsJson, false, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Application settings must be valid JSON.');
    }
    if (!$settings instanceof stdClass) {
        throw new InvalidArgumentException('Application settings must be a JSON object.');
    }
    bizcore_database()->prepare(
        'UPDATE application_installations SET settings_json = ? WHERE id = ? AND workspace_id = ?'
    )->execute([json_encode($settings, JSON_THROW_ON_ERROR), (int) $application['installation_id'], $workspaceId]);
}

function bizcore_apps_document_type(string $type): string
{
    return match ($type) {
        'document' => 'wordbase',
        'spreadsheet' => 'spreadsheets',
        'note' => 'notes',
        default => throw new InvalidArgumentException('Choose a supported BIZCORE document type.'),
    };
}

function bizcore_apps_documents(int $userId, string $type, string $search = ''): array
{
    $appKey = bizcore_apps_document_type($type);
    $application = bizcore_apps_require_installed($userId, $appKey);
    $workspaceId = bizcore_apps_workspace($userId);
    $sql = 'SELECT id, document_type, title, content, content_format, category, is_favorite, updated_at
            FROM workspace_documents
            WHERE workspace_id = ? AND owner_user_id = ? AND document_type = ? AND deleted_at IS NULL';
    $parameters = [$workspaceId, $userId, $type];
    if (trim($search) !== '') {
        $sql .= ' AND LOWER(title || " " || COALESCE(category, "")) LIKE ?';
        $parameters[] = '%' . mb_strtolower(trim($search)) . '%';
    }
    $sql .= ' ORDER BY is_favorite DESC, updated_at DESC, id DESC LIMIT 100';
    $statement = bizcore_database()->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchAll();
}

function bizcore_apps_document(int $userId, int $documentId): array
{
    $workspaceId = bizcore_apps_workspace($userId);
    $statement = bizcore_database()->prepare(
        'SELECT * FROM workspace_documents
         WHERE id = ? AND workspace_id = ? AND owner_user_id = ? AND deleted_at IS NULL'
    );
    $statement->execute([$documentId, $workspaceId, $userId]);
    $document = $statement->fetch();
    if (!$document) {
        throw new RuntimeException('That document is unavailable in your active workspace.');
    }
    bizcore_apps_require_installed($userId, bizcore_apps_document_type((string) $document['document_type']));
    return $document;
}

function bizcore_apps_create_document(int $userId, string $type, string $title = ''): int
{
    bizcore_apps_require_installed($userId, bizcore_apps_document_type($type));
    $title = trim($title) ?: match ($type) {
        'document' => 'Untitled document',
        'spreadsheet' => 'Untitled spreadsheet',
        default => 'Untitled note',
    };
    if (mb_strlen($title) > 180) {
        throw new InvalidArgumentException('Document names must be 180 characters or fewer.');
    }
    $content = $type === 'spreadsheet'
        ? json_encode(['sheets' => [['name' => 'Sheet1', 'cells' => []]]], JSON_THROW_ON_ERROR)
        : '';
    $now = gmdate('Y-m-d H:i:s');
    $database = bizcore_database();
    $database->prepare(
        'INSERT INTO workspace_documents
            (workspace_id, owner_user_id, document_type, title, content, content_format, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        bizcore_apps_workspace($userId),
        $userId,
        $type,
        $title,
        $content,
        $type === 'spreadsheet' ? 'json' : ($type === 'document' ? 'html' : 'text'),
        $now,
        $now,
    ]);
    return (int) $database->lastInsertId();
}

function bizcore_apps_sanitize_html(string $html): string
{
    if (strlen($html) > 2_000_000) {
        throw new InvalidArgumentException('Rich text content must be under 2 MB.');
    }
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $allowed = ['p', 'h1', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'blockquote', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'br', 'img'];
    $render = static function (DOMNode $node) use (&$render, $allowed): string {
        if ($node instanceof DOMText) {
            return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if (!$node instanceof DOMElement) {
            $output = '';
            foreach ($node->childNodes as $child) {
                $output .= $render($child);
            }
            return $output;
        }
        $tag = strtolower($node->tagName);
        $children = '';
        foreach ($node->childNodes as $child) {
            $children .= $render($child);
        }
        if (!in_array($tag, $allowed, true)) {
            return $children;
        }
        if ($tag === 'img') {
            $src = $node->getAttribute('src');
            if (strlen($src) > 1_500_000 || !preg_match('#^data:image/(?:png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$#', $src)) {
                return '';
            }
            return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="">';
        }
        return '<' . $tag . '>' . $children . '</' . $tag . '>';
    };
    $output = '';
    $root = $document->getElementsByTagName('div')->item(0);
    if ($root) {
        foreach ($root->childNodes as $child) {
            $output .= $render($child);
        }
    }
    return $output;
}

function bizcore_apps_save_document(
    int $userId,
    int $documentId,
    string $title,
    string $content,
    string $format,
    string $category = '',
    ?bool $favorite = null
): void {
    $document = bizcore_apps_document($userId, $documentId);
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 180) {
        throw new InvalidArgumentException('Document names must be 1–180 characters.');
    }
    if ($document['document_type'] === 'spreadsheet') {
        bizcore_apps_decode_workbook($content);
        $format = 'json';
    } elseif ($document['document_type'] === 'document') {
        if ($format !== 'html') {
            throw new InvalidArgumentException('Wordbase content must be rich text.');
        }
        $content = bizcore_apps_sanitize_html($content);
    } else {
        if (mb_strlen($content) > 100_000) {
            throw new InvalidArgumentException('Note content must be under 100,000 characters.');
        }
        $format = $format === 'html' ? 'html' : 'text';
        if ($format === 'html') {
            $content = bizcore_apps_sanitize_html($content);
        }
        $category = trim($category);
        if (mb_strlen($category) > 100) {
            throw new InvalidArgumentException('Note categories must be 100 characters or fewer.');
        }
    }
    $database = bizcore_database();
    $sql = 'UPDATE workspace_documents SET title = ?, content = ?, content_format = ?, updated_at = ?';
    $parameters = [$title, $content, $format, gmdate('Y-m-d H:i:s')];
    if ($document['document_type'] === 'note') {
        $sql .= ', category = ?';
        $parameters[] = $category !== '' ? $category : null;
    }
    if ($favorite !== null) {
        $sql .= ', is_favorite = ?';
        $parameters[] = $favorite ? 1 : 0;
    }
    $sql .= ' WHERE id = ? AND owner_user_id = ? AND workspace_id = ?';
    array_push($parameters, $documentId, $userId, bizcore_apps_workspace($userId));
    $database->prepare($sql)->execute($parameters);
}

function bizcore_apps_decode_workbook(string $content): array
{
    if (strlen($content) > 2_000_000) {
        throw new InvalidArgumentException('Spreadsheet data must be under 2 MB.');
    }
    try {
        $workbook = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Spreadsheet data is invalid.');
    }
    if (!is_array($workbook)
        || !isset($workbook['sheets'])
        || !is_array($workbook['sheets'])
        || $workbook['sheets'] === []
        || count($workbook['sheets']) > 20
    ) {
        throw new InvalidArgumentException('Spreadsheet data must contain between one and twenty sheets.');
    }
    return $workbook;
}

function bizcore_apps_delete_document(int $userId, int $documentId): void
{
    bizcore_apps_document($userId, $documentId);
    bizcore_database()->prepare(
        'UPDATE workspace_documents SET deleted_at = ?, updated_at = ?
         WHERE id = ? AND owner_user_id = ?'
    )->execute([gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $documentId, $userId]);
}

function bizcore_apps_toggle_favorite(int $userId, int $documentId): bool
{
    $document = bizcore_apps_document($userId, $documentId);
    $favorite = empty($document['is_favorite']);
    bizcore_database()->prepare(
        'UPDATE workspace_documents SET is_favorite = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?'
    )->execute([$favorite ? 1 : 0, gmdate('Y-m-d H:i:s'), $documentId, $userId]);
    return $favorite;
}
