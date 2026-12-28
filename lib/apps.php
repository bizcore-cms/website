<?php

declare(strict_types=1);

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/workspace.php';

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
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, 'apps')) {
        return [];
    }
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
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, 'apps')) {
        throw new RuntimeException('Your Host has disabled AppZone access for this workspace account.');
    }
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
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, 'apps')) {
        throw new RuntimeException('Your Host has disabled AppZone access for this workspace account.');
    }
    $statement = bizcore_database()->prepare(
        'SELECT id, mandatory, name, price_minor, approved FROM applications
         WHERE app_key = ? AND is_active = 1 AND (mandatory = 1 OR approved = 1)'
    );
    $statement->execute([$appKey]);
    $application = $statement->fetch();
    if (!$application) {
        throw new RuntimeException('That application is not available.');
    }
    if (!empty($application['mandatory'])) {
        return 'installed';
    }
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        if ((int) $application['price_minor'] > 0) {
            bizcore_apps_request($userId, $appKey);
            return 'requested';
        }
        bizcore_apps_install_free($userId, $workspaceId, (int) $application['id']);
        return 'installed';
    }
    if ((int) $application['price_minor'] > 0) {
        throw new RuntimeException('Paid AppZone listings must be purchased from the AppZone detail page.');
    }
    bizcore_apps_install_free($userId, $workspaceId, (int) $application['id']);
    return 'installed';
}

function bizcore_apps_install_free(int $userId, int $workspaceId, int $applicationId): void
{
    $now = gmdate('Y-m-d H:i:s');
    $insert = bizcore_database()->prepare(
        'INSERT ' . (bizcore_database()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'IGNORE ' : 'OR IGNORE ')
        . 'INTO application_installations (workspace_id, application_id, installed_by, installed_at)
           VALUES (?, ?, ?, ?)'
    );
    $insert->execute([$workspaceId, $applicationId, $userId, $now]);
}

function bizcore_apps_request(int $userId, string $appKey, string $message = ''): int
{
    $workspaceId = bizcore_apps_workspace($userId);
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, 'apps')) {
        throw new RuntimeException('Your Host has disabled AppZone access for this workspace account.');
    }
    if (bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        throw new RuntimeException('Hosts purchase paid applications directly from AppZone.');
    }
    $database = bizcore_database();
    $applicationQuery = $database->prepare(
        'SELECT id, app_key, name, price_minor FROM applications
         WHERE app_key = ? AND mandatory = 0 AND is_active = 1 AND approved = 1'
    );
    $applicationQuery->execute([$appKey]);
    $application = $applicationQuery->fetch();
    if (!$application || (int) $application['price_minor'] < 1) {
        throw new RuntimeException('Only paid AppZone applications can be requested from a Host.');
    }
    $requesterQuery = $database->prepare('SELECT first_name, last_name FROM users WHERE id = ?');
    $requesterQuery->execute([$userId]);
    $requester = $requesterQuery->fetch();
    $hostQuery = $database->prepare(
        'SELECT u.id, u.first_name FROM workspace_members wm JOIN users u ON u.id = wm.user_id
         WHERE wm.workspace_id = ? AND wm.role = "host" AND wm.joined_at IS NOT NULL ORDER BY u.id LIMIT 1'
    );
    $hostQuery->execute([$workspaceId]);
    $host = $hostQuery->fetch();
    if (!$requester || !$host) {
        throw new RuntimeException('The workspace Host could not be found.');
    }
    $message = trim($message);
    if ($message === '') {
        $message = 'Dear ' . trim((string) $host['first_name']) . ",\n\n"
            . trim((string) $requester['first_name'] . ' ' . (string) $requester['last_name'])
            . ' is requesting for you to take a look at ' . (string) $application['name'] . '.';
    }
    if (mb_strlen($message) > 2000) {
        throw new InvalidArgumentException('Request messages must be 2,000 characters or fewer.');
    }

    $now = gmdate('Y-m-d H:i:s');
    $database->beginTransaction();
    try {
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $database->prepare('SELECT id FROM workspaces WHERE id = ? FOR UPDATE')->execute([$workspaceId]);
        }
        $existing = $database->prepare(
            'SELECT id FROM application_requests
             WHERE workspace_id = ? AND application_id = ? AND requested_by = ? AND status IN ("pending", "checkout_pending")'
        );
        $existing->execute([$workspaceId, (int) $application['id'], $userId]);
        $requestId = (int) $existing->fetchColumn();
        if ($requestId > 0) {
            $database->prepare(
                'UPDATE application_requests SET request_message = ?, updated_at = ? WHERE id = ?'
            )->execute([$message, $now, $requestId]);
        } else {
            $database->prepare(
                'INSERT INTO application_requests
                    (workspace_id, application_id, requested_by, status, request_message, created_at, updated_at)
                 VALUES (?, ?, ?, "pending", ?, ?, ?)'
            )->execute([$workspaceId, (int) $application['id'], $userId, $message, $now, $now]);
            $requestId = (int) $database->lastInsertId();
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }

    bizcore_create_notification(
        (int) $host['id'],
        'workspace',
        'Application purchase request',
        trim((string) $requester['first_name'] . ' ' . (string) $requester['last_name'])
            . ' requested ' . $application['name'] . ' ($' . number_format((int) $application['price_minor'] / 100, 2) . ' / month).',
        'index.php?view=apps#requests'
    );
    return $requestId;
}

function bizcore_apps_marketplace_catalog(array $filters = []): array
{
    $sql = 'SELECT a.*, COALESCE(r.average_rating, 0) AS average_rating, COALESCE(r.review_count, 0) AS review_count
            FROM applications a
            LEFT JOIN (
                SELECT application_id, AVG(rating) AS average_rating, COUNT(*) AS review_count
                FROM application_reviews GROUP BY application_id
            ) r ON r.application_id = a.id
            WHERE a.mandatory = 0 AND a.is_active = 1 AND a.approved = 1';
    $parameters = [];
    $category = trim((string) ($filters['category'] ?? ''));
    if ($category !== '' && !in_array($category, ['free', 'paid', 'popular', 'recent'], true)) {
        $sql .= ' AND a.category = ?';
        $parameters[] = $category;
    } elseif ($category === 'free') {
        $sql .= ' AND a.price_minor = 0';
    } elseif ($category === 'paid') {
        $sql .= ' AND a.price_minor > 0';
    }
    $query = trim((string) ($filters['q'] ?? ''));
    if ($query !== '') {
        $sql .= ' AND (LOWER(a.name) LIKE ? OR LOWER(a.description) LIKE ? OR LOWER(a.category) LIKE ? OR LOWER(a.developer) LIKE ?)';
        $needle = '%' . mb_strtolower($query) . '%';
        array_push($parameters, $needle, $needle, $needle, $needle);
    }
    $sort = (string) ($filters['sort'] ?? ($category === 'recent' ? 'newest' : 'popular'));
    $order = match ($sort) {
        'price_asc' => 'a.price_minor ASC, a.name ASC',
        'price_desc' => 'a.price_minor DESC, a.name ASC',
        'newest' => 'a.created_at DESC, a.id DESC',
        'rating' => 'average_rating DESC, review_count DESC, a.name ASC',
        default => 'a.popularity DESC, a.name ASC',
    };
    $sql .= ' GROUP BY a.id ORDER BY ' . $order;
    $statement = bizcore_database()->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchAll();
}

function bizcore_apps_marketplace_featured(): array
{
    $statement = bizcore_database()->prepare(
        'SELECT a.* FROM application_advertisements ad JOIN applications a ON a.id = ad.application_id
         WHERE ad.approved = 1 AND ad.active = 1 AND a.is_active = 1 AND a.approved = 1 AND a.mandatory = 0
           AND (ad.starts_at IS NULL OR ad.starts_at <= ?) AND (ad.ends_at IS NULL OR ad.ends_at >= ?)
         ORDER BY ad.id'
    );
    $now = gmdate('Y-m-d H:i:s');
    $statement->execute([$now, $now]);
    $advertisements = $statement->fetchAll();
    if (count($advertisements) < 3) {
        return array_slice($advertisements, 0, 2);
    }
    $offset = (int) (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('z');
    $start = $offset % count($advertisements);
    $rotated = array_merge(array_slice($advertisements, $start), array_slice($advertisements, 0, $start));
    return array_slice($rotated, 0, 2);
}

function bizcore_apps_marketplace_listing(string $appKey): array
{
    $statement = bizcore_database()->prepare(
        'SELECT a.*, COALESCE(r.average_rating, 0) AS average_rating, COALESCE(r.review_count, 0) AS review_count
         FROM applications a
         LEFT JOIN (
            SELECT application_id, AVG(rating) AS average_rating, COUNT(*) AS review_count
            FROM application_reviews GROUP BY application_id
         ) r ON r.application_id = a.id
         WHERE a.app_key = ? AND a.mandatory = 0 AND a.is_active = 1 AND a.approved = 1'
    );
    $statement->execute([$appKey]);
    $application = $statement->fetch();
    if (!$application) {
        throw new RuntimeException('That AppZone listing is not available.');
    }
    $reviews = bizcore_database()->prepare(
        'SELECT r.rating, r.review, r.created_at, u.first_name, u.last_name
         FROM application_reviews r JOIN users u ON u.id = r.user_id
         WHERE r.application_id = ? ORDER BY r.updated_at DESC, r.id DESC LIMIT 20'
    );
    $reviews->execute([(int) $application['id']]);
    $application['reviews'] = $reviews->fetchAll();
    $features = json_decode((string) ($application['features_json'] ?? '[]'), true);
    $application['features'] = is_array($features) ? $features : [];
    $screenshots = json_decode((string) ($application['screenshots_json'] ?? '[]'), true);
    $application['screenshots'] = is_array($screenshots) ? $screenshots : [];
    return $application;
}

function bizcore_apps_save_review(int $userId, string $appKey, int $rating, string $review): void
{
    if ($rating < 1 || $rating > 5 || mb_strlen(trim($review)) > 2000) {
        throw new InvalidArgumentException('Choose a 1–5 star rating and a review under 2,000 characters.');
    }
    $workspaceId = bizcore_apps_workspace($userId);
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, 'apps')) {
        throw new RuntimeException('Your Host has disabled AppZone access for this workspace account.');
    }
    $application = bizcore_database()->prepare(
        'SELECT id FROM applications WHERE app_key = ? AND mandatory = 0 AND is_active = 1 AND approved = 1'
    );
    $application->execute([$appKey]);
    $applicationId = (int) $application->fetchColumn();
    if ($applicationId < 1) {
        throw new RuntimeException('That AppZone listing is not available.');
    }
    $installed = bizcore_database()->prepare(
        'SELECT 1 FROM application_installations WHERE workspace_id = ? AND application_id = ?'
    );
    $installed->execute([$workspaceId, $applicationId]);
    if (!$installed->fetchColumn()) {
        throw new RuntimeException('Install the application before rating it.');
    }
    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $upsert = $database->prepare(
        $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO application_reviews (application_id, user_id, rating, review, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE rating = VALUES(rating), review = VALUES(review), updated_at = VALUES(updated_at)'
            : 'INSERT INTO application_reviews (application_id, user_id, rating, review, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(application_id, user_id) DO UPDATE SET rating = excluded.rating, review = excluded.review, updated_at = excluded.updated_at'
    );
    $upsert->execute([$applicationId, $userId, $rating, trim($review), $now, $now]);
}

function bizcore_apps_pending_requests(int $userId): array
{
    $workspaceId = bizcore_apps_workspace($userId);
    if (!bizcore_user_has_permission($userId, 'billing.manage', $workspaceId)) {
        return [];
    }
    $statement = bizcore_database()->prepare(
        'SELECT r.id, r.created_at, r.status, r.request_message, a.name AS application_name, a.app_key,
                a.description AS application_description, a.icon_key, a.price_minor,
                u.first_name, u.last_name, u.email
         FROM application_requests r
         JOIN applications a ON a.id = r.application_id
         JOIN users u ON u.id = r.requested_by
         WHERE r.workspace_id = ? AND r.status IN ("pending", "checkout_pending")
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
            'SELECT r.application_id, r.requested_by, r.status, a.name AS application_name, a.price_minor
             FROM application_requests r JOIN applications a ON a.id = r.application_id
             WHERE r.id = ? AND r.workspace_id = ? AND r.status IN ("pending", "checkout_pending")'
        );
        $request->execute([$requestId, $workspaceId]);
        $requestData = $request->fetch();
        if (!$requestData) {
            throw new RuntimeException('That application request is no longer pending.');
        }
        if ($requestData['status'] === 'checkout_pending') {
            throw new RuntimeException('This request has an active Stripe checkout. Wait for it to finish or expire before changing the request.');
        }
        if ($decision === 'approve' && (int) $requestData['price_minor'] > 0) {
            throw new RuntimeException('Paid AppZone apps are enabled only after Stripe confirms the Host purchase.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $update = $database->prepare(
            'UPDATE application_requests SET status = ?, reviewed_at = ?, updated_at = ?
             WHERE id = ? AND workspace_id = ? AND status IN ("pending", "checkout_pending")'
        );
        $update->execute([$decision === 'approve' ? 'approved' : 'rejected', $now, $now, $requestId, $workspaceId]);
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
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, 'apps')) {
        throw new RuntimeException('Your Host has disabled AppZone access for this workspace account.');
    }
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
    $activeSubscription = bizcore_database()->prepare(
        'SELECT 1 FROM application_subscriptions
         WHERE workspace_id = ? AND application_id = ? AND status IN ("active", "trialing", "past_due")'
    );
    $activeSubscription->execute([$workspaceId, (int) $application['id']]);
    if ($activeSubscription->fetchColumn()) {
        throw new RuntimeException('Cancel the AppZone subscription and wait until it ends before uninstalling this application.');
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

function bizcore_apps_require_document_access(int $userId): void
{
    $workspaceId = bizcore_apps_workspace($userId);
    if (!bizcore_workspace_feature_allowed($userId, $workspaceId, 'documents')) {
        throw new RuntimeException('Your Host has disabled shared document access for this workspace account.');
    }
}

function bizcore_apps_documents(int $userId, string $type, string $search = ''): array
{
    bizcore_apps_require_document_access($userId);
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
    bizcore_apps_require_document_access($userId);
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
    bizcore_apps_require_document_access($userId);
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
    bizcore_apps_require_document_access($userId);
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
    bizcore_apps_require_document_access($userId);
    bizcore_apps_document($userId, $documentId);
    bizcore_database()->prepare(
        'UPDATE workspace_documents SET deleted_at = ?, updated_at = ?
         WHERE id = ? AND owner_user_id = ?'
    )->execute([gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $documentId, $userId]);
}

function bizcore_apps_toggle_favorite(int $userId, int $documentId): bool
{
    bizcore_apps_require_document_access($userId);
    $document = bizcore_apps_document($userId, $documentId);
    $favorite = empty($document['is_favorite']);
    bizcore_database()->prepare(
        'UPDATE workspace_documents SET is_favorite = ?, updated_at = ? WHERE id = ? AND owner_user_id = ?'
    )->execute([$favorite ? 1 : 0, gmdate('Y-m-d H:i:s'), $documentId, $userId]);
    return $favorite;
}
