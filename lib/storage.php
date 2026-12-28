<?php

declare(strict_types=1);

require_once __DIR__ . '/workspace.php';
use Aws\S3\S3Client;

require_once __DIR__ . '/notifications.php';

$bizcoreComposerAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($bizcoreComposerAutoload)) {
    require_once $bizcoreComposerAutoload;
}

function bizcore_r2_configuration(): array
{
    $accountId = trim((string) getenv('R2_ACCOUNT_ID'));
    $endpoint = trim((string) getenv('R2_ENDPOINT'));
    if ($endpoint === '' && $accountId !== '') {
        $endpoint = 'https://' . $accountId . '.r2.cloudflarestorage.com';
    }
    $configuration = [
        'account_id' => $accountId,
        'access_key_id' => trim((string) getenv('R2_ACCESS_KEY_ID')),
        'secret_access_key' => (string) getenv('R2_SECRET_ACCESS_KEY'),
        'bucket' => trim((string) getenv('R2_BUCKET_NAME')),
        'endpoint' => rtrim($endpoint, '/'),
        'region' => trim((string) (getenv('R2_REGION') ?: 'auto')),
    ];
    $parts = $configuration['endpoint'] !== '' ? parse_url($configuration['endpoint']) : false;
    $configuration['valid'] = $configuration['access_key_id'] !== ''
        && $configuration['secret_access_key'] !== ''
        && $configuration['bucket'] !== ''
        && is_array($parts)
        && ($parts['scheme'] ?? '') === 'https'
        && !empty($parts['host'])
        && empty($parts['user'])
        && empty($parts['pass'])
        && empty($parts['query'])
        && empty($parts['fragment']);

    return $configuration;
}

function bizcore_r2_is_configured(): bool
{
    return (bool) bizcore_r2_configuration()['valid'];
}

function bizcore_r2_client(): S3Client
{
    static $client = null;
    if ($client instanceof S3Client) {
        return $client;
    }
    $configuration = bizcore_r2_configuration();
    if (!$configuration['valid']) {
        throw new RuntimeException(
            'Cloudflare R2 is not configured. Set R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, R2_BUCKET_NAME, and R2_ENDPOINT.'
        );
    }
    if (!class_exists(S3Client::class)) {
        throw new RuntimeException('The AWS SDK for PHP is missing. Run composer install before enabling Cloudflare R2.');
    }
    $client = new S3Client([
        'version' => 'latest',
        'region' => $configuration['region'],
        'endpoint' => $configuration['endpoint'],
        'use_path_style_endpoint' => true,
        'credentials' => [
            'key' => $configuration['access_key_id'],
            'secret' => $configuration['secret_access_key'],
        ],
        'http' => ['connect_timeout' => 5, 'timeout' => 30],
    ]);
    return $client;
}

function bizcore_r2_bucket(): string
{
    return (string) bizcore_r2_configuration()['bucket'];
}

function bizcore_r2_user_prefix(string $username): string
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/', $username)) {
        throw new InvalidArgumentException('That user storage namespace is invalid.');
    }
    return 'users/' . $username . '/';
}

function bizcore_r2_drive_files_prefix(string $username, string $driveName): string
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $driveName)) {
        throw new InvalidArgumentException('That storage drive namespace is invalid.');
    }
    return bizcore_r2_user_prefix($username) . 'drives/' . $driveName . '/files/';
}

function bizcore_r2_user_asset_key(int $userId, string $relativePath): string
{
    $segments = explode('/', $relativePath);
    if (count($segments) < 2
        || !in_array($segments[0] ?? '', ['profile-images', 'calendar-events', 'assistant-attachments'], true)) {
        throw new InvalidArgumentException('Choose a supported private user file category.');
    }
    foreach ($segments as $segment) {
        if ($segment === '.' || $segment === '..'
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $segment)) {
            throw new InvalidArgumentException('Private user file paths may contain only safe file and folder names.');
        }
    }
    $statement = bizcore_database()->prepare('SELECT username FROM users WHERE id = ?');
    $statement->execute([$userId]);
    $username = $statement->fetchColumn();
    if (!is_string($username) || $username === '') {
        throw new RuntimeException('The owner of this private user file could not be found.');
    }
    $key = bizcore_r2_user_prefix($username) . implode('/', $segments);
    if (strlen($key) > 512) {
        throw new InvalidArgumentException('The private user file path is too long.');
    }
    return $key;
}

function bizcore_storage_store_user_asset(int $userId, string $relativePath, string $contents, string $mimeType): void
{
    if ($contents === '' || strlen($contents) > 25 * 1024 * 1024
        || !preg_match('#^[A-Za-z0-9.+-]+/[A-Za-z0-9.+-]+$#', $mimeType)) {
        throw new InvalidArgumentException('Private user files must have a supported size and content type.');
    }
    if (!bizcore_r2_is_configured()) {
        throw new RuntimeException('Cloudflare R2 is not configured. Configure the private R2 environment before uploading user files.');
    }
    $key = bizcore_r2_user_asset_key($userId, $relativePath);
    try {
        bizcore_r2_client()->putObject([
            'Bucket' => bizcore_r2_bucket(),
            'Key' => $key,
            'Body' => $contents,
            'ContentType' => $mimeType,
        ]);
    } catch (Throwable $exception) {
        throw new RuntimeException('Cloudflare R2 could not store this private user file.', 0, $exception);
    }
}

function bizcore_storage_read_user_asset(int $userId, string $relativePath): string
{
    if (!bizcore_r2_is_configured()) {
        throw new RuntimeException('Cloudflare R2 is not configured. Configure the private R2 environment before reading user files.');
    }
    $key = bizcore_r2_user_asset_key($userId, $relativePath);
    try {
        $object = bizcore_r2_client()->getObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $key]);
        return (string) $object['Body'];
    } catch (Throwable $exception) {
        throw new RuntimeException('Cloudflare R2 could not retrieve this private user file.', 0, $exception);
    }
}

function bizcore_storage_delete_user_asset(int $userId, string $relativePath): void
{
    if (!bizcore_r2_is_configured()) {
        throw new RuntimeException('Cloudflare R2 is not configured. Configure the private R2 environment before removing user files.');
    }
    $key = bizcore_r2_user_asset_key($userId, $relativePath);
    try {
        bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $key]);
    } catch (Throwable $exception) {
        throw new RuntimeException('Cloudflare R2 could not remove this private user file.', 0, $exception);
    }
}

function bizcore_storage_marketplace_app_prefix(string $appKey): string
{
    if (!preg_match('/^[a-z0-9_-]{1,50}$/', $appKey)) {
        throw new InvalidArgumentException('Choose a valid AppZone application.');
    }
    $statement = bizcore_database()->prepare(
        'SELECT mandatory, is_active, r2_prefix FROM applications WHERE app_key = ?'
    );
    $statement->execute([$appKey]);
    $application = $statement->fetch();
    $expectedPrefix = 'apps/' . $appKey . '/';
    if (!$application || !empty($application['mandatory']) || empty($application['is_active'])
        || (string) $application['r2_prefix'] !== $expectedPrefix) {
        throw new RuntimeException('Only active AppZone marketplace applications have an R2 app namespace.');
    }
    return $expectedPrefix;
}

function bizcore_storage_marketplace_app_key(string $appKey, string $assetPath): string
{
    $prefix = bizcore_storage_marketplace_app_prefix($appKey);
    if ($assetPath === '' || str_contains($assetPath, '\\') || str_starts_with($assetPath, '/')) {
        throw new InvalidArgumentException('Choose a relative AppZone asset path.');
    }
    $segments = explode('/', $assetPath);
    foreach ($segments as $segment) {
        if ($segment === '.' || $segment === '..'
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $segment)) {
            throw new InvalidArgumentException('AppZone asset paths may contain only safe file and folder names.');
        }
    }
    $objectKey = $prefix . implode('/', $segments);
    if (strlen($objectKey) > 512) {
        throw new InvalidArgumentException('The AppZone asset path is too long.');
    }
    return $objectKey;
}

function bizcore_storage_plan_bytes(string $plan): int
{
    $limits = [
        'free_trial' => 5,
        'starter' => 20,
        'standard' => 50,
        'pro' => 100,
        'executive' => 250,
        'corporate_pro' => 500,
    ];
    $plan = strtolower(str_replace([' ', '-'], '_', trim($plan)));
    return ($limits[$plan] ?? $limits['free_trial']) * 1024 * 1024 * 1024;
}

function bizcore_storage_quota_snapshot(int $workspaceId): array
{
    $database = bizcore_database();
    $planStatement = $database->prepare('SELECT plan FROM workspaces WHERE id = ?');
    $planStatement->execute([$workspaceId]);
    $plan = $planStatement->fetchColumn();
    if ($plan === false) {
        throw new RuntimeException('The storage workspace could not be found.');
    }
    $statement = $database->prepare(
        'SELECT COALESCE(SUM(size_bytes), 0) FROM files WHERE workspace_id = ?'
    );
    $statement->execute([$workspaceId]);
    $used = (int) $statement->fetchColumn();
    $privateAssetsStatement = $database->prepare(
        'SELECT
            (SELECT COALESCE(SUM(a.size_bytes), 0)
             FROM event_attachments a
             JOIN calendar_events e ON e.id = a.event_id
             JOIN calendars c ON c.id = e.calendar_id
             WHERE c.workspace_id = ? AND a.storage_backend = "r2")
            + (SELECT COALESCE(SUM(a.size_bytes), 0)
               FROM assistant_attachments a
               JOIN assistant_messages m ON m.id = a.message_id
               JOIN assistant_conversations c ON c.id = m.conversation_id
               WHERE c.workspace_id = ? AND a.storage_backend = "r2")
            + (SELECT COALESCE(SUM(p.profile_image_size), 0)
               FROM profiles p JOIN users u ON u.id = p.user_id
               WHERE u.active_workspace_id = ? AND p.profile_image_storage_backend = "r2")'
    );
    $privateAssetsStatement->execute([$workspaceId, $workspaceId, $workspaceId]);
    $used += (int) $privateAssetsStatement->fetchColumn();
    $versionsStatement = $database->prepare(
        'SELECT COALESCE(SUM(v.size_bytes), 0)
         FROM storage_file_versions v JOIN files f ON f.id = v.file_id
         WHERE f.workspace_id = ? AND v.object_key <> f.storage_path'
    );
    $versionsStatement->execute([$workspaceId]);
    $used += (int) $versionsStatement->fetchColumn();
    $statement = $database->prepare(
        'SELECT COALESCE(SUM(expected_bytes), 0) FROM storage_upload_reservations
         WHERE workspace_id = ? AND status = "pending" AND expires_at > ?'
    );
    $statement->execute([$workspaceId, gmdate('Y-m-d H:i:s')]);
    $reserved = (int) $statement->fetchColumn();
    $statement = $database->prepare(
        'SELECT COALESCE(SUM(additional_bytes), 0) FROM workspace_storage_addons
         WHERE workspace_id = ? AND active = 1'
    );
    $statement->execute([$workspaceId]);
    $additional = (int) $statement->fetchColumn();
    $total = bizcore_storage_plan_bytes((string) $plan) + $additional;
    $warningThreshold = filter_var(getenv('BIZCORE_STORAGE_WARNING_PERCENT') ?: 80, FILTER_VALIDATE_INT);
    $warningThreshold = max(50, min(100, $warningThreshold === false ? 80 : $warningThreshold));

    return [
        'plan' => (string) $plan,
        'total_bytes' => $total,
        'used_bytes' => $used,
        'reserved_bytes' => $reserved,
        'available_bytes' => max(0, $total - $used - $reserved),
        'usage_percent' => $total > 0 ? min(100, (int) floor(($used / $total) * 100)) : 100,
        'additional_bytes' => $additional,
        'warning_threshold' => $warningThreshold,
        'warning' => $total > 0 && ($used / $total) * 100 >= $warningThreshold,
    ];
}

function bizcore_storage_drives(int $userId): array
{
    $workspaceStatement = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $workspaceStatement->execute([$userId]);
    $workspaceId = (int) $workspaceStatement->fetchColumn();
    if ($workspaceId > 0 && !bizcore_workspace_feature_allowed($userId, $workspaceId, 'storage')) {
        return [];
    }
    $statement = bizcore_database()->prepare(
        'SELECT d.id, d.username, d.drive_name, d.drive_number, d.workspace_id, d.created_at, w.name AS workspace_name
         FROM storage_drives d JOIN workspaces w ON w.id = d.workspace_id
         WHERE d.user_id = ? AND d.deleted_at IS NULL ORDER BY d.drive_number'
    );
    $statement->execute([$userId]);
    $favoriteFiles = [];
    foreach ($statement->fetchAll() as $file) {
        $fullFile = bizcore_storage_file((int) $file['id']);
        if ($fullFile && bizcore_storage_permission_for_file($userId, $fullFile) !== null) {
            $favoriteFiles[] = $file;
        }
    }
    return $favoriteFiles;
}

function bizcore_storage_drive(int $userId, int $driveId): array
{
    $statement = bizcore_database()->prepare(
        'SELECT d.*, w.plan, w.name AS workspace_name
         FROM storage_drives d JOIN workspaces w ON w.id = d.workspace_id
         WHERE d.id = ? AND d.user_id = ? AND d.deleted_at IS NULL'
    );
    $statement->execute([$driveId, $userId]);
    $drive = $statement->fetch();
    if (!$drive) {
        throw new RuntimeException('That drive is not available to your account.');
    }
    $activeWorkspaceStatement = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $activeWorkspaceStatement->execute([$userId]);
    if ((int) $activeWorkspaceStatement->fetchColumn() === (int) $drive['workspace_id']
        && !bizcore_workspace_feature_allowed($userId, (int) $drive['workspace_id'], 'storage')) {
        throw new RuntimeException('Your Host has disabled Storage access for this workspace account.');
    }
    return $drive;
}

function bizcore_storage_create_drive(int $userId, string $name = ''): int
{
    $database = bizcore_database();
    $database->beginTransaction();
    try {
        $userQuery = 'SELECT username, active_workspace_id FROM users WHERE id = ?';
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $userQuery .= ' FOR UPDATE';
        }
        $userStatement = $database->prepare($userQuery);
        $userStatement->execute([$userId]);
        $user = $userStatement->fetch();
        if (!$user || (int) $user['active_workspace_id'] < 1) {
            throw new RuntimeException('An active workspace is required to create a drive.');
        }
        $lastDrive = $database->prepare('SELECT COALESCE(MAX(drive_number), 0) FROM storage_drives WHERE user_id = ?');
        $lastDrive->execute([$userId]);
        $driveNumber = (int) $lastDrive->fetchColumn() + 1;
        if ($driveNumber > 999) {
            throw new RuntimeException('This account has reached its drive limit.');
        }
        $driveName = sprintf('USD-%s-%03d', $user['username'], $driveNumber);
        $database->prepare(
            'INSERT INTO storage_drives (user_id, workspace_id, username, drive_name, drive_number, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            (int) $user['active_workspace_id'],
            $user['username'],
            $driveName,
            $driveNumber,
            gmdate('Y-m-d H:i:s'),
        ]);
        $driveId = (int) $database->lastInsertId();
        $database->commit();
        return $driveId;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }
}

function bizcore_storage_allowed_extensions(): array
{
    return [
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv',
        'txt' => 'text/plain',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'zip' => 'application/zip',
    ];
}

function bizcore_storage_validate_object(string $extension, string $sample): void
{
    $allowed = bizcore_storage_allowed_extensions();
    if (!isset($allowed[$extension])) {
        throw new InvalidArgumentException('This file extension is not supported.');
    }
    if ($sample === '' && in_array($extension, ['txt', 'csv'], true)) {
        return;
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detected = $finfo->buffer($sample);
    $acceptable = match ($extension) {
        'docx', 'xlsx', 'zip' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/octet-stream'],
        'csv', 'txt' => ['text/plain', 'text/csv', 'application/csv', 'application/octet-stream'],
        default => [$allowed[$extension]],
    };
    if (!is_string($detected) || !in_array($detected, $acceptable, true)
        || (in_array($extension, ['docx', 'xlsx', 'zip'], true) && !str_starts_with($sample, "PK\x03\x04"))
        || (in_array($extension, ['csv', 'txt'], true) && str_contains($sample, "\0"))) {
        throw new InvalidArgumentException('The file contents do not match the selected file type.');
    }
}

function bizcore_storage_validate_folder(int $userId, int $driveId, ?int $folderId): void
{
    if ($folderId === null || $folderId < 1) {
        return;
    }
    $statement = bizcore_database()->prepare(
        'SELECT 1 FROM folders WHERE id = ? AND drive_id = ? AND deleted_at IS NULL'
    );
    $statement->execute([$folderId, $driveId]);
    if (!$statement->fetchColumn()) {
        throw new RuntimeException('That folder is not available in this drive.');
    }
}

function bizcore_storage_create_folder(int $userId, int $driveId, ?int $parentId, string $name): int
{
    $drive = bizcore_storage_drive($userId, $driveId);
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 180) {
        throw new InvalidArgumentException('Folder names must be 1–180 characters.');
    }
    bizcore_storage_validate_folder($userId, $driveId, $parentId);
    $now = gmdate('Y-m-d H:i:s');
    $database = bizcore_database();
    $database->prepare(
        'INSERT INTO folders (workspace_id, owner_user_id, drive_id, parent_folder_id, name, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        (int) $drive['workspace_id'],
        $userId,
        $driveId,
        $parentId,
        $name,
        $now,
        $now,
    ]);
    return (int) $database->lastInsertId();
}

function bizcore_storage_prepare_upload(
    int $userId,
    int $driveId,
    ?int $folderId,
    string $fileName,
    int $sizeBytes,
    ?int $replaceFileId = null
): array
{
    if (!bizcore_r2_is_configured()) {
        throw new RuntimeException('Cloudflare R2 is not configured. Add the R2 environment variables before uploading.');
    }
    if ($sizeBytes < 1 || $sizeBytes > 5_000_000_000) {
        throw new InvalidArgumentException('Files must be larger than 0 bytes and no larger than 5 GB.');
    }
    $fileName = trim(str_replace(["\0", "\r", "\n"], '', basename(str_replace('\\', '/', $fileName))));
    if ($fileName === '' || mb_strlen($fileName) > 255) {
        throw new InvalidArgumentException('Choose a file name up to 255 characters long.');
    }
    $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
    $mimeType = bizcore_storage_allowed_extensions()[$extension] ?? null;
    if ($mimeType === null) {
        throw new InvalidArgumentException('Supported files are PDF, DOCX, XLSX, CSV, TXT, PNG, JPG, JPEG, and ZIP.');
    }
    $drive = bizcore_storage_drive($userId, $driveId);
    if ($replaceFileId !== null) {
        $replaceFile = bizcore_storage_authorize_file($userId, $replaceFileId, 'edit');
        if ((int) $replaceFile['owner_user_id'] !== $userId
            || (int) $replaceFile['drive_id'] !== $driveId
            || ($replaceFile['storage_backend'] ?? '') !== 'r2') {
            throw new RuntimeException('Only an existing Cloudflare R2 file in this drive can be replaced.');
        }
        if ($folderId === null) {
            $folderId = $replaceFile['folder_id'] === null ? null : (int) $replaceFile['folder_id'];
        }
    }
    bizcore_storage_validate_folder($userId, $driveId, $folderId);
    bizcore_storage_cleanup_expired_uploads(10);
    $database = bizcore_database();
    $database->beginTransaction();
    $objectKey = '';
    $reservationId = bin2hex(random_bytes(16));
    try {
        $workspaceQuery = 'SELECT id FROM workspaces WHERE id = ?';
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $workspaceQuery .= ' FOR UPDATE';
        }
        $workspaceStatement = $database->prepare($workspaceQuery);
        $workspaceStatement->execute([(int) $drive['workspace_id']]);
        if (!$workspaceStatement->fetchColumn()) {
            throw new RuntimeException('The drive workspace could not be found.');
        }
        $quota = bizcore_storage_quota_snapshot((int) $drive['workspace_id']);
        if ($sizeBytes > $quota['available_bytes']) {
            throw new RuntimeException('This upload exceeds the workspace storage allowance. Free up space or add storage before trying again.');
        }
        $safeObjectName = $reservationId . '.' . $extension;
        $folderPart = $folderId === null ? 'root' : (string) $folderId;
        $objectKey = bizcore_r2_drive_files_prefix((string) $drive['username'], (string) $drive['drive_name'])
            . $folderPart . '/' . $safeObjectName;
        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 900);
        $database->prepare(
            'INSERT INTO storage_upload_reservations
                (id, workspace_id, drive_id, user_id, replace_file_id, folder_id, object_key, file_name, extension, mime_type,
                 expected_bytes, status, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", ?, ?)'
        )->execute([
            $reservationId,
            (int) $drive['workspace_id'],
            $driveId,
            $userId,
            $replaceFileId,
            $folderId,
            $objectKey,
            $fileName,
            $extension,
            $mimeType,
            $sizeBytes,
            $expiresAt,
            $now,
        ]);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $exception;
    }

    try {
        $command = bizcore_r2_client()->getCommand('PutObject', [
            'Bucket' => bizcore_r2_bucket(),
            'Key' => $objectKey,
            'ContentType' => $mimeType,
        ]);
        $request = bizcore_r2_client()->createPresignedRequest($command, '+10 minutes');
    } catch (Throwable $exception) {
        $database->prepare('UPDATE storage_upload_reservations SET status = "failed" WHERE id = ?')
            ->execute([$reservationId]);
        throw new RuntimeException('Could not prepare the secure Cloudflare R2 upload. Check the R2 endpoint, bucket, and credentials.', 0, $exception);
    }

    return [
        'reservation_id' => $reservationId,
        'url' => (string) $request->getUri(),
        'method' => 'PUT',
        'headers' => ['Content-Type' => $mimeType],
        'expires_in' => 600,
        'file_name' => $fileName,
        'expected_bytes' => $sizeBytes,
    ];
}

function bizcore_storage_cleanup_expired_uploads(int $limit = 50): int
{
    $database = bizcore_database();
    $statement = $database->prepare(
        'SELECT id, object_key FROM storage_upload_reservations
         WHERE status = "pending" AND expires_at <= ? ORDER BY expires_at LIMIT ?'
    );
    $statement->bindValue(1, gmdate('Y-m-d H:i:s'));
    $statement->bindValue(2, max(1, min(200, $limit)), PDO::PARAM_INT);
    $statement->execute();
    $expired = $statement->fetchAll();
    if ($expired === []) {
        return 0;
    }
    $cleaned = 0;
    foreach ($expired as $reservation) {
        try {
            if (bizcore_r2_is_configured()) {
                bizcore_r2_client()->deleteObject([
                    'Bucket' => bizcore_r2_bucket(),
                    'Key' => $reservation['object_key'],
                ]);
            }
            $database->prepare('UPDATE storage_upload_reservations SET status = "expired" WHERE id = ? AND status = "pending"')
                ->execute([$reservation['id']]);
            $cleaned++;
        } catch (Throwable $exception) {
            error_log('BIZCORE expired R2 reservation cleanup failed: ' . $exception->getMessage());
        }
    }
    return $cleaned;
}

function bizcore_storage_cancel_upload(int $userId, string $reservationId): void
{
    if (!preg_match('/^[a-f0-9]{32}$/', $reservationId)) {
        throw new InvalidArgumentException('That upload reservation is invalid.');
    }
    $statement = bizcore_database()->prepare(
        'SELECT object_key FROM storage_upload_reservations WHERE id = ? AND user_id = ? AND status = "pending"'
    );
    $statement->execute([$reservationId, $userId]);
    $objectKey = $statement->fetchColumn();
    if ($objectKey === false) {
        return;
    }
    if (bizcore_r2_is_configured()) {
        try {
            bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $objectKey]);
        } catch (Throwable $exception) {
            throw new RuntimeException('The abandoned R2 upload could not be removed yet.', 0, $exception);
        }
    }
    bizcore_database()->prepare(
        'UPDATE storage_upload_reservations SET status = "cancelled" WHERE id = ? AND user_id = ? AND status = "pending"'
    )->execute([$reservationId, $userId]);
}

function bizcore_storage_complete_upload(int $userId, string $reservationId): int
{
    if (!preg_match('/^[a-f0-9]{32}$/', $reservationId)) {
        throw new InvalidArgumentException('That upload reservation is invalid.');
    }
    $database = bizcore_database();
    $statement = $database->prepare(
        'SELECT * FROM storage_upload_reservations WHERE id = ? AND user_id = ? AND status = "pending" AND expires_at > ?'
    );
    $statement->execute([$reservationId, $userId, gmdate('Y-m-d H:i:s')]);
    $reservation = $statement->fetch();
    if (!$reservation) {
        throw new RuntimeException('That upload expired or has already been completed.');
    }
    $client = bizcore_r2_client();
    try {
        $object = $client->headObject([
            'Bucket' => bizcore_r2_bucket(),
            'Key' => $reservation['object_key'],
        ]);
        if ((int) ($object['ContentLength'] ?? -1) !== (int) $reservation['expected_bytes']
            || !str_contains((string) $reservation['object_key'], '/' . $reservationId . '.')) {
            throw new InvalidArgumentException('The uploaded object did not match its reserved size or upload token.');
        }
        $sampleResult = $client->getObject([
            'Bucket' => bizcore_r2_bucket(),
            'Key' => $reservation['object_key'],
            'Range' => 'bytes=0-4095',
        ]);
        bizcore_storage_validate_object((string) $reservation['extension'], (string) $sampleResult['Body']);
    } catch (Throwable $exception) {
        try {
            $client->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $reservation['object_key']]);
        } catch (Throwable $cleanupException) {
            error_log('BIZCORE failed to remove an unverified R2 upload: ' . $cleanupException->getMessage());
        }
        $database->prepare('UPDATE storage_upload_reservations SET status = "failed" WHERE id = ? AND status = "pending"')
            ->execute([$reservationId]);
        if ($exception instanceof InvalidArgumentException) {
            throw $exception;
        }
        throw new RuntimeException('Could not verify the uploaded file in Cloudflare R2. The upload was rejected.', 0, $exception);
    }

    $now = gmdate('Y-m-d H:i:s');
    $database->beginTransaction();
    $reservationClaimed = false;
    try {
        $lockSql = 'SELECT id FROM storage_upload_reservations WHERE id = ? AND user_id = ? AND status = "pending"';
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $lockSql .= ' FOR UPDATE';
        }
        $lock = $database->prepare($lockSql);
        $lock->execute([$reservationId, $userId]);
        if (!$lock->fetchColumn()) {
            throw new RuntimeException('This upload reservation was already used.');
        }
        $reservationClaimed = true;
        $replaceFileId = (int) ($reservation['replace_file_id'] ?? 0);
        if ($replaceFileId > 0) {
            $replaceSql = 'SELECT * FROM files WHERE id = ? AND owner_user_id = ? AND drive_id = ? AND deleted_at IS NULL';
            if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $replaceSql .= ' FOR UPDATE';
            }
            $replaceStatement = $database->prepare($replaceSql);
            $replaceStatement->execute([$replaceFileId, $userId, (int) $reservation['drive_id']]);
            $replaceFile = $replaceStatement->fetch();
            if (!$replaceFile || (string) $replaceFile['storage_backend'] !== 'r2') {
                throw new RuntimeException('The file selected for replacement is no longer available.');
            }
            $versionStatement = $database->prepare('SELECT COALESCE(MAX(version_number), 0) + 1 FROM storage_file_versions WHERE file_id = ?');
            $versionStatement->execute([$replaceFileId]);
            $versionNumber = (int) $versionStatement->fetchColumn();
            $database->prepare(
                'UPDATE files SET folder_id = ?, name = ?, mime_type = ?, size_bytes = ?, storage_path = ?, updated_at = ?
                 WHERE id = ?'
            )->execute([
                $reservation['folder_id'],
                $reservation['file_name'],
                $reservation['mime_type'],
                (int) $reservation['expected_bytes'],
                $reservation['object_key'],
                $now,
                $replaceFileId,
            ]);
            $fileId = $replaceFileId;
        } else {
            $database->prepare(
                'INSERT INTO files
                    (workspace_id, owner_user_id, drive_id, folder_id, name, mime_type, size_bytes, storage_path,
                     storage_backend, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, "r2", ?, ?)'
            )->execute([
                (int) $reservation['workspace_id'],
                $userId,
                (int) $reservation['drive_id'],
                $reservation['folder_id'] === null ? null : (int) $reservation['folder_id'],
                $reservation['file_name'],
                $reservation['mime_type'],
                (int) $reservation['expected_bytes'],
                $reservation['object_key'],
                $now,
                $now,
            ]);
            $fileId = (int) $database->lastInsertId();
            $versionNumber = 1;
        }
        $database->prepare(
            'INSERT INTO storage_file_versions
                (file_id, version_number, object_key, size_bytes, mime_type, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $fileId,
            $versionNumber,
            $reservation['object_key'],
            (int) $reservation['expected_bytes'],
            $reservation['mime_type'],
            $userId,
            $now,
        ]);
        $database->prepare('UPDATE storage_upload_reservations SET status = "completed" WHERE id = ? AND status = "pending"')
            ->execute([$reservationId]);
        $database->commit();
        return $fileId;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($reservationClaimed) {
            try {
                $client->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $reservation['object_key']]);
            } catch (Throwable $cleanupException) {
                error_log('BIZCORE failed to clean up an unregistered R2 upload: ' . $cleanupException->getMessage());
            }
        }
        throw $exception;
    }
}

function bizcore_storage_save_generated_file(int $userId, string $fileName, string $contents): int
{
    $drives = bizcore_storage_drives($userId);
    if ($drives === []) {
        throw new RuntimeException('Create a private storage drive before saving an application export.');
    }
    if ($contents === '' || strlen($contents) > 25 * 1024 * 1024) {
        throw new InvalidArgumentException('Application exports must be between 1 byte and 25 MB.');
    }
    $upload = bizcore_storage_prepare_upload(
        $userId,
        (int) $drives[0]['id'],
        null,
        $fileName,
        strlen($contents)
    );
    try {
        $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
        $mimeType = bizcore_storage_allowed_extensions()[$extension] ?? 'application/octet-stream';
        $objectStatement = bizcore_database()->prepare('SELECT object_key FROM storage_upload_reservations WHERE id = ?');
        $objectStatement->execute([(string) $upload['reservation_id']]);
        $objectKey = $objectStatement->fetchColumn();
        if (!is_string($objectKey) || $objectKey === '') {
            throw new RuntimeException('The generated file upload reservation is unavailable.');
        }
        bizcore_r2_client()->putObject([
            'Bucket' => bizcore_r2_bucket(),
            'Key' => $objectKey,
            'Body' => $contents,
            'ContentType' => $mimeType,
        ]);
        return bizcore_storage_complete_upload($userId, (string) $upload['reservation_id']);
    } catch (Throwable $exception) {
        try {
            bizcore_storage_cancel_upload($userId, (string) $upload['reservation_id']);
        } catch (Throwable $cleanupException) {
            error_log('BIZCORE generated export cleanup failed: ' . $cleanupException->getMessage());
        }
        if ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            throw $exception;
        }
        throw new RuntimeException('Could not save this generated file to Cloudflare R2.', 0, $exception);
    }
}

function bizcore_storage_file(int $fileId): ?array
{
    $statement = bizcore_database()->prepare('SELECT * FROM files WHERE id = ?');
    $statement->execute([$fileId]);
    $file = $statement->fetch();
    return $file ?: null;
}

function bizcore_storage_permission_for_file(int $userId, array $file): ?string
{
    $activeWorkspaceStatement = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
    $activeWorkspaceStatement->execute([$userId]);
    $activeWorkspaceId = (int) $activeWorkspaceStatement->fetchColumn();
    if ($activeWorkspaceId === (int) $file['workspace_id']
        && !bizcore_workspace_feature_allowed($userId, $activeWorkspaceId, 'storage')) {
        return null;
    }
    if ((int) $file['owner_user_id'] === $userId) {
        return 'owner';
    }
    $now = gmdate('Y-m-d H:i:s');
    $statement = bizcore_database()->prepare(
        'SELECT s.permission FROM storage_shares s
         WHERE s.shared_with_user_id = ? AND s.revoked_at IS NULL AND (s.expires_at IS NULL OR s.expires_at > ?)
           AND (s.file_id = ? OR s.folder_id = ?)
           AND EXISTS (
               SELECT 1 FROM workspace_members wm
               WHERE wm.workspace_id = s.workspace_id AND wm.user_id = s.shared_with_user_id AND wm.joined_at IS NOT NULL
           )
         ORDER BY CASE s.permission WHEN "edit" THEN 3 WHEN "download" THEN 2 ELSE 1 END DESC
         LIMIT 1'
    );
    $statement->execute([$userId, $now, (int) $file['id'], (int) ($file['folder_id'] ?? 0)]);
    $permission = $statement->fetchColumn();
    $bestPermission = $permission === false ? null : (string) $permission;
    $rank = ['view' => 1, 'download' => 2, 'edit' => 3];
    $folderId = (int) ($file['folder_id'] ?? 0);
    $database = bizcore_database();
    for ($depth = 0; $folderId > 0 && $depth < 64; $depth++) {
        $share = $database->prepare(
            'SELECT s.permission FROM storage_shares s
             WHERE s.folder_id = ? AND s.shared_with_user_id = ? AND s.revoked_at IS NULL
               AND (s.expires_at IS NULL OR s.expires_at > ?)
               AND EXISTS (
                   SELECT 1 FROM workspace_members wm
                   WHERE wm.workspace_id = s.workspace_id AND wm.user_id = s.shared_with_user_id AND wm.joined_at IS NOT NULL
               )
             ORDER BY CASE s.permission WHEN "edit" THEN 3 WHEN "download" THEN 2 ELSE 1 END DESC LIMIT 1'
        );
        $share->execute([$folderId, $userId, $now]);
        $permission = $share->fetchColumn();
        if ($permission !== false && ($bestPermission === null || $rank[(string) $permission] > $rank[$bestPermission])) {
            $bestPermission = (string) $permission;
        }
        $parent = $database->prepare('SELECT parent_folder_id FROM folders WHERE id = ?');
        $parent->execute([$folderId]);
        $folderId = (int) $parent->fetchColumn();
    }
    return $bestPermission;
}

function bizcore_storage_authorize_file(int $userId, int $fileId, string $action): array
{
    $file = bizcore_storage_file($fileId);
    if (!$file || !empty($file['deleted_at'])) {
        throw new RuntimeException('That file is not available.');
    }
    $permission = bizcore_storage_permission_for_file($userId, $file);
    $allowed = match ($action) {
        'view' => in_array($permission, ['owner', 'view', 'edit'], true),
        'download' => in_array($permission, ['owner', 'edit', 'download'], true),
        'edit', 'share', 'delete' => in_array($permission, ['owner', 'edit'], true),
        default => false,
    };
    if (!$allowed) {
        throw new RuntimeException('You do not have permission to access this file.');
    }
    return $file;
}

function bizcore_storage_presigned_download(int $userId, int $fileId, string $action = 'download'): string
{
    $file = bizcore_storage_authorize_file($userId, $fileId, $action);
    if (($file['storage_backend'] ?? 'local') !== 'r2') {
        throw new RuntimeException('This legacy file is stored locally and does not have a Cloudflare R2 link.');
    }
    $command = bizcore_r2_client()->getCommand('GetObject', [
        'Bucket' => bizcore_r2_bucket(),
        'Key' => $file['storage_path'],
        'ResponseContentType' => $file['mime_type'],
        'ResponseContentDisposition' => $action === 'view'
            ? 'inline; filename*=UTF-8\'\'' . rawurlencode((string) $file['name'])
            : 'attachment; filename*=UTF-8\'\'' . rawurlencode((string) $file['name']),
    ]);
    return (string) bizcore_r2_client()->createPresignedRequest($command, '+5 minutes')->getUri();
}

function bizcore_storage_preview_html(int $userId, int $fileId): string
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'view');
    if (($file['storage_backend'] ?? '') !== 'r2') {
        throw new RuntimeException('This legacy file does not have an in-app cloud preview.');
    }
    if ((int) $file['size_bytes'] > 10 * 1024 * 1024) {
        throw new RuntimeException('This file is too large for an in-browser document preview. Download it to view.');
    }
    $extension = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, ['txt', 'csv', 'docx', 'xlsx'], true)) {
        throw new RuntimeException('This file type uses a secure presigned preview link instead.');
    }
    $object = bizcore_r2_client()->getObject([
        'Bucket' => bizcore_r2_bucket(),
        'Key' => $file['storage_path'],
    ]);
    $contents = (string) $object['Body'];
    if (strlen($contents) > 10 * 1024 * 1024) {
        throw new RuntimeException('This file is too large for an in-browser document preview. Download it to view.');
    }
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = $escape((string) $file['name']);
    $body = '';

    if ($extension === 'txt') {
        $body = '<pre>' . $escape($contents) . '</pre>';
    } elseif ($extension === 'csv') {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Could not prepare the CSV preview.');
        }
        fwrite($stream, $contents);
        rewind($stream);
        $body = '<div class="table-wrap"><table>';
        $rowCount = 0;
        while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false && $rowCount < 100) {
            $body .= '<tr>';
            foreach (array_slice($row, 0, 30) as $cell) {
                $body .= '<td>' . $escape((string) $cell) . '</td>';
            }
            $body .= '</tr>';
            $rowCount++;
        }
        fclose($stream);
        $body .= '</table></div>';
    } else {
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class) || !class_exists(DOMXPath::class)) {
            throw new RuntimeException('DOCX and XLSX previews require PHP ZipArchive and DOM extensions. Download the file instead.');
        }
        $temporaryFile = tempnam(sys_get_temp_dir(), 'bizcore-preview-');
        if ($temporaryFile === false) {
            throw new RuntimeException('Could not prepare the office document preview.');
        }
        try {
            if (file_put_contents($temporaryFile, $contents) !== strlen($contents)) {
                throw new RuntimeException('Could not prepare the office document preview.');
            }
            $archive = new ZipArchive();
            if ($archive->open($temporaryFile) !== true) {
                throw new InvalidArgumentException('This Office document is not a valid previewable file.');
            }
            if ($archive->numFiles > 1000) {
                $archive->close();
                throw new InvalidArgumentException('This Office document has too many archive entries to preview safely.');
            }
            if ($extension === 'docx') {
                $documentStat = $archive->statName('word/document.xml');
                if (!is_array($documentStat) || (int) ($documentStat['size'] ?? 0) > 5 * 1024 * 1024) {
                    $archive->close();
                    throw new InvalidArgumentException('This Word document is too large to preview safely.');
                }
                $xml = $archive->getFromName('word/document.xml');
                if (!is_string($xml) || str_contains($xml, '<!DOCTYPE')) {
                    $archive->close();
                    throw new InvalidArgumentException('This Word document could not be previewed.');
                }
                $document = new DOMDocument();
                if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                    $archive->close();
                    throw new InvalidArgumentException('This Word document could not be previewed.');
                }
                $xpath = new DOMXPath($document);
                $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                foreach ($xpath->query('//w:p') ?: [] as $paragraph) {
                    $text = '';
                    foreach ($xpath->query('.//w:t', $paragraph) ?: [] as $textNode) {
                        $text .= $textNode->textContent;
                    }
                    $body .= '<p>' . $escape($text) . '</p>';
                }
            } else {
                $sharedStrings = [];
                $sharedStat = $archive->statName('xl/sharedStrings.xml');
                if (is_array($sharedStat) && (int) ($sharedStat['size'] ?? 0) > 5 * 1024 * 1024) {
                    $archive->close();
                    throw new InvalidArgumentException('This spreadsheet is too large to preview safely.');
                }
                $sharedXml = $archive->getFromName('xl/sharedStrings.xml');
                if (is_string($sharedXml) && !str_contains($sharedXml, '<!DOCTYPE')) {
                    $sharedDocument = new DOMDocument();
                    if ($sharedDocument->loadXML($sharedXml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                        $sharedXPath = new DOMXPath($sharedDocument);
                        foreach ($sharedXPath->query('//*[local-name()="si"]') ?: [] as $item) {
                            $value = '';
                            foreach ($sharedXPath->query('.//*[local-name()="t"]', $item) ?: [] as $textNode) {
                                $value .= $textNode->textContent;
                            }
                            $sharedStrings[] = $value;
                        }
                    }
                }
                $sheetName = null;
                for ($entry = 0; $entry < $archive->numFiles; $entry++) {
                    $candidate = $archive->getNameIndex($entry);
                    if (is_string($candidate) && preg_match('~^xl/worksheets/sheet\d+\.xml$~', $candidate)) {
                        $sheetName = $candidate;
                        break;
                    }
                }
                $sheetStat = $sheetName !== null ? $archive->statName($sheetName) : false;
                if (!is_array($sheetStat) || (int) ($sheetStat['size'] ?? 0) > 5 * 1024 * 1024) {
                    $archive->close();
                    throw new InvalidArgumentException('This spreadsheet is too large to preview safely.');
                }
                $sheetXml = $sheetName !== null ? $archive->getFromName($sheetName) : false;
                if (!is_string($sheetXml) || str_contains($sheetXml, '<!DOCTYPE')) {
                    $archive->close();
                    throw new InvalidArgumentException('This spreadsheet could not be previewed.');
                }
                $sheetDocument = new DOMDocument();
                if (!$sheetDocument->loadXML($sheetXml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                    $archive->close();
                    throw new InvalidArgumentException('This spreadsheet could not be previewed.');
                }
                $xpath = new DOMXPath($sheetDocument);
                $rows = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');
                $body = '<div class="table-wrap"><table>';
                $rowCount = 0;
                foreach ($rows ?: [] as $row) {
                    if ($rowCount >= 100) {
                        break;
                    }
                    $body .= '<tr>';
                    $cells = $xpath->query('./*[local-name()="c"]', $row);
                    $cellCount = 0;
                    foreach ($cells ?: [] as $cell) {
                        if ($cellCount++ >= 30) {
                            break;
                        }
                        $valueNode = $xpath->query('./*[local-name()="v"]', $cell)?->item(0);
                        $value = $valueNode?->textContent ?? '';
                        if ($cell->getAttribute('t') === 's' && ctype_digit($value)) {
                            $value = $sharedStrings[(int) $value] ?? '';
                        }
                        $body .= '<td>' . $escape($value) . '</td>';
                    }
                    $body .= '</tr>';
                    $rowCount++;
                }
                $body .= '</table></div>';
            }
            $archive->close();
        } finally {
            if (is_file($temporaryFile) && !unlink($temporaryFile)) {
                error_log('BIZCORE could not remove a temporary office document preview.');
            }
        }
    }

    return '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; frame-ancestors \'self\'; base-uri \'none\'">'
        . '<title>' . $title . '</title><style>body{font:15px system-ui,sans-serif;margin:2rem;color:#252729}pre{white-space:pre-wrap;overflow-wrap:anywhere}.table-wrap{overflow:auto}table{border-collapse:collapse}td{border:1px solid #dfe3e8;padding:6px;max-width:22rem;overflow-wrap:anywhere}p{white-space:pre-wrap}</style>'
        . '<h1>' . $title . '</h1>' . ($body !== '' ? $body : '<p>No previewable content.</p>') . '</html>';
}

function bizcore_storage_list_files(int $userId, int $driveId, ?int $folderId, string $view, string $search, string $sort): array
{
    $drive = $view === 'shared' ? null : bizcore_storage_drive($userId, $driveId);
    if ($view === 'trash') {
        $statement = bizcore_database()->prepare(
            'SELECT id, name, mime_type, size_bytes, folder_id, storage_backend, updated_at, deleted_at
             FROM files WHERE drive_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC LIMIT 200'
        );
        $statement->execute([$driveId]);
        return $statement->fetchAll();
    }
    if ($view === 'favorites') {
        $statement = bizcore_database()->prepare(
            'SELECT f.id, f.name, f.mime_type, f.size_bytes, f.folder_id, f.storage_backend, f.updated_at
             FROM storage_favorites fav JOIN files f ON f.id = fav.file_id
             WHERE fav.user_id = ? AND f.deleted_at IS NULL ORDER BY f.updated_at DESC LIMIT 200'
        );
        $statement->execute([$userId]);
        return $statement->fetchAll();
    }
    if ($view === 'shared') {
        $statement = bizcore_database()->prepare(
            'SELECT id, name, mime_type, size_bytes, folder_id, storage_backend, updated_at
             FROM files f WHERE EXISTS (
                 SELECT 1 FROM workspace_members wm
                 WHERE wm.workspace_id = f.workspace_id AND wm.user_id = ? AND wm.joined_at IS NOT NULL
             ) AND deleted_at IS NULL ORDER BY updated_at DESC LIMIT 500'
        );
        $statement->execute([$userId]);
        $sharedFiles = [];
        foreach ($statement->fetchAll() as $file) {
            $fullFile = bizcore_storage_file((int) $file['id']);
            if ($fullFile && bizcore_storage_permission_for_file($userId, $fullFile) !== null
                && (int) $fullFile['owner_user_id'] !== $userId) {
                $sharedFiles[] = $file;
            }
        }
        return $sharedFiles;
    }
    $search = trim($search);
    $sortColumn = match ($sort) {
        'name' => 'name',
        'size' => 'size_bytes',
        default => 'updated_at',
    };
    $sql = 'SELECT id, name, mime_type, size_bytes, folder_id, storage_backend, updated_at
            FROM files WHERE drive_id = ? AND deleted_at IS NULL';
    $parameters = [$driveId];
    if ($view === 'recent') {
        $sql .= ' AND updated_at >= ?';
        $parameters[] = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    } else {
        $sql .= $folderId === null ? ' AND folder_id IS NULL' : ' AND folder_id = ?';
        if ($folderId !== null) {
            $parameters[] = $folderId;
        }
    }
    if ($search !== '') {
        $sql .= ' AND LOWER(name) LIKE ?';
        $parameters[] = '%' . strtolower($search) . '%';
    }
    $sql .= ' ORDER BY ' . $sortColumn . ($sortColumn === 'name' ? ' COLLATE NOCASE' : '') . ' LIMIT 200';
    $statement = bizcore_database()->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchAll();
}

function bizcore_storage_list_folders(int $userId, int $driveId, ?int $parentId): array
{
    bizcore_storage_drive($userId, $driveId);
    $sql = 'SELECT id, parent_folder_id, name, updated_at FROM folders WHERE drive_id = ? AND deleted_at IS NULL';
    $parameters = [$driveId];
    $sql .= $parentId === null ? ' AND parent_folder_id IS NULL' : ' AND parent_folder_id = ?';
    if ($parentId !== null) {
        $parameters[] = $parentId;
    }
    $statement = bizcore_database()->prepare($sql . ' ORDER BY name');
    $statement->execute($parameters);
    return $statement->fetchAll();
}

function bizcore_storage_list_deleted_folders(int $userId, int $driveId): array
{
    bizcore_storage_drive($userId, $driveId);
    $statement = bizcore_database()->prepare(
        'SELECT id, parent_folder_id, name, deleted_at
         FROM folders WHERE drive_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC LIMIT 200'
    );
    $statement->execute([$driveId]);
    return $statement->fetchAll();
}

function bizcore_storage_all_folders(int $userId, int $driveId): array
{
    bizcore_storage_drive($userId, $driveId);
    $statement = bizcore_database()->prepare(
        'SELECT id, parent_folder_id, name FROM folders WHERE drive_id = ? AND deleted_at IS NULL ORDER BY name'
    );
    $statement->execute([$driveId]);
    return $statement->fetchAll();
}

function bizcore_storage_file_shares(int $userId, int $fileId): array
{
    $file = bizcore_storage_file($fileId);
    if (!$file || (int) $file['owner_user_id'] !== $userId) {
        return [];
    }
    $statement = bizcore_database()->prepare(
        'SELECT s.id, s.permission, s.expires_at, s.revoked_at, s.created_at,
                u.first_name, u.last_name, u.email
         FROM storage_shares s JOIN users u ON u.id = s.shared_with_user_id
         WHERE s.file_id = ? ORDER BY s.created_at DESC, s.id DESC'
    );
    $statement->execute([$fileId]);
    return $statement->fetchAll();
}

function bizcore_storage_file_share_history(int $userId, int $fileId): array
{
    $file = bizcore_storage_file($fileId);
    if (!$file || (int) $file['owner_user_id'] !== $userId) {
        return [];
    }
    $statement = bizcore_database()->prepare(
        'SELECT h.share_id, h.action, h.created_at, u.first_name, u.last_name
         FROM storage_share_history h JOIN users u ON u.id = h.actor_user_id
         JOIN storage_shares s ON s.id = h.share_id
         WHERE s.file_id = ? ORDER BY h.id DESC LIMIT 100'
    );
    $statement->execute([$fileId]);
    return $statement->fetchAll();
}

function bizcore_storage_shared_folders(int $userId): array
{
    $statement = bizcore_database()->prepare(
        'SELECT DISTINCT f.id, f.name, f.workspace_id, u.first_name, u.last_name, s.permission, s.expires_at
         FROM storage_shares s JOIN folders f ON f.id = s.folder_id
         JOIN users u ON u.id = s.created_by
         JOIN workspace_members wm ON wm.workspace_id = s.workspace_id
             AND wm.user_id = s.shared_with_user_id AND wm.joined_at IS NOT NULL
         WHERE s.shared_with_user_id = ? AND s.revoked_at IS NULL
           AND (s.expires_at IS NULL OR s.expires_at > ?) AND f.deleted_at IS NULL
         ORDER BY f.name'
    );
    $statement->execute([$userId, gmdate('Y-m-d H:i:s')]);
    return $statement->fetchAll();
}

function bizcore_storage_folder_permission(int $userId, int $folderId): ?string
{
    $folderStatement = bizcore_database()->prepare('SELECT * FROM folders WHERE id = ? AND deleted_at IS NULL');
    $folderStatement->execute([$folderId]);
    $folder = $folderStatement->fetch();
    if (!$folder) {
        return null;
    }
    if ((int) $folder['owner_user_id'] === $userId) {
        return 'owner';
    }
    $database = bizcore_database();
    $now = gmdate('Y-m-d H:i:s');
    $currentId = $folderId;
    $bestPermission = null;
    $rank = ['view' => 1, 'download' => 2, 'edit' => 3];
    for ($depth = 0; $currentId > 0 && $depth < 64; $depth++) {
        $share = $database->prepare(
            'SELECT s.permission FROM storage_shares s
             JOIN workspace_members wm ON wm.workspace_id = s.workspace_id
                 AND wm.user_id = s.shared_with_user_id AND wm.joined_at IS NOT NULL
             WHERE s.folder_id = ? AND s.shared_with_user_id = ? AND s.revoked_at IS NULL
               AND (s.expires_at IS NULL OR s.expires_at > ?)
             ORDER BY CASE s.permission WHEN "edit" THEN 3 WHEN "download" THEN 2 ELSE 1 END DESC LIMIT 1'
        );
        $share->execute([$currentId, $userId, $now]);
        $permission = $share->fetchColumn();
        if ($permission !== false && ($bestPermission === null || $rank[(string) $permission] > $rank[$bestPermission])) {
            $bestPermission = (string) $permission;
        }
        $parent = $database->prepare('SELECT parent_folder_id FROM folders WHERE id = ?');
        $parent->execute([$currentId]);
        $currentId = (int) $parent->fetchColumn();
    }
    return $bestPermission;
}

function bizcore_storage_shared_folder_contents(int $userId, int $folderId): array
{
    $permission = bizcore_storage_folder_permission($userId, $folderId);
    if (!in_array($permission, ['owner', 'view', 'edit'], true)) {
        throw new RuntimeException('You do not have permission to browse this shared folder.');
    }
    $database = bizcore_database();
    $folders = $database->prepare(
        'SELECT id, parent_folder_id, name, updated_at
         FROM folders WHERE parent_folder_id = ? AND deleted_at IS NULL ORDER BY name'
    );
    $folders->execute([$folderId]);
    $files = $database->prepare(
        'SELECT id, name, mime_type, size_bytes, folder_id, storage_backend, updated_at
         FROM files WHERE folder_id = ? AND deleted_at IS NULL ORDER BY updated_at DESC LIMIT 200'
    );
    $files->execute([$folderId]);
    $visibleFiles = [];
    foreach ($files->fetchAll() as $file) {
        $fullFile = bizcore_storage_file((int) $file['id']);
        if ($fullFile && bizcore_storage_permission_for_file($userId, $fullFile) !== null) {
            $file['permission'] = bizcore_storage_permission_for_file($userId, $fullFile);
            $visibleFiles[] = $file;
        }
    }
    return ['folders' => $folders->fetchAll(), 'files' => $visibleFiles];
}

function bizcore_storage_shared_folder_path(int $userId, int $folderId): array
{
    $permission = bizcore_storage_folder_permission($userId, $folderId);
    if (!in_array($permission, ['owner', 'view', 'edit'], true)) {
        throw new RuntimeException('You do not have permission to browse this shared folder.');
    }
    $path = [];
    $statement = bizcore_database()->prepare('SELECT id, parent_folder_id, name FROM folders WHERE id = ? AND deleted_at IS NULL');
    $currentId = $folderId;
    for ($depth = 0; $currentId > 0 && $depth < 64; $depth++) {
        $statement->execute([$currentId]);
        $folder = $statement->fetch();
        if (!$folder) {
            throw new RuntimeException('That shared folder path is no longer available.');
        }
        array_unshift($path, $folder);
        $currentId = (int) ($folder['parent_folder_id'] ?? 0);
    }
    return $path;
}

function bizcore_storage_version_download(int $userId, int $fileId, int $versionId): string
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'view');
    if ((int) $file['owner_user_id'] !== $userId) {
        throw new RuntimeException('Version history is available to the file owner only.');
    }
    $statement = bizcore_database()->prepare(
        'SELECT object_key, mime_type FROM storage_file_versions WHERE id = ? AND file_id = ?'
    );
    $statement->execute([$versionId, $fileId]);
    $version = $statement->fetch();
    if (!$version || ($file['storage_backend'] ?? '') !== 'r2') {
        throw new RuntimeException('That file version is not available.');
    }
    $command = bizcore_r2_client()->getCommand('GetObject', [
        'Bucket' => bizcore_r2_bucket(),
        'Key' => $version['object_key'],
        'ResponseContentType' => $version['mime_type'],
        'ResponseContentDisposition' => 'attachment; filename*=UTF-8\'\'' . rawurlencode((string) $file['name']),
    ]);
    return (string) bizcore_r2_client()->createPresignedRequest($command, '+5 minutes')->getUri();
}

function bizcore_storage_folder(int $userId, int $folderId, bool $includeDeleted = false): array
{
    $sql = 'SELECT * FROM folders WHERE id = ?';
    if (!$includeDeleted) {
        $sql .= ' AND deleted_at IS NULL';
    }
    $statement = bizcore_database()->prepare($sql);
    $statement->execute([$folderId]);
    $folder = $statement->fetch();
    if (!$folder || (int) $folder['owner_user_id'] !== $userId) {
        throw new RuntimeException('That folder is not available to your account.');
    }
    return $folder;
}

function bizcore_storage_folder_descendants(int $folderId, bool $includeDeleted = false): array
{
    $database = bizcore_database();
    $ids = [$folderId];
    for ($index = 0; $index < count($ids) && count($ids) <= 5000; $index++) {
        $sql = 'SELECT id FROM folders WHERE parent_folder_id = ?';
        if (!$includeDeleted) {
            $sql .= ' AND deleted_at IS NULL';
        }
        $statement = $database->prepare($sql);
        $statement->execute([$ids[$index]]);
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $childId) {
            $ids[] = (int) $childId;
        }
    }
    if (count($ids) > 5000) {
        throw new RuntimeException('This folder contains too many nested folders to process at once.');
    }
    return array_values(array_unique($ids));
}

function bizcore_storage_rename_folder(int $userId, int $folderId, string $name): void
{
    bizcore_storage_folder($userId, $folderId);
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 180) {
        throw new InvalidArgumentException('Folder names must be 1–180 characters.');
    }
    bizcore_database()->prepare('UPDATE folders SET name = ?, updated_at = ? WHERE id = ?')
        ->execute([$name, gmdate('Y-m-d H:i:s'), $folderId]);
}

function bizcore_storage_move_folder(int $userId, int $folderId, ?int $destinationFolder): void
{
    $folder = bizcore_storage_folder($userId, $folderId);
    $driveId = (int) $folder['drive_id'];
    bizcore_storage_validate_folder($userId, $driveId, $destinationFolder);
    if ($destinationFolder !== null && in_array($destinationFolder, bizcore_storage_folder_descendants($folderId), true)) {
        throw new InvalidArgumentException('A folder cannot be moved inside itself.');
    }
    bizcore_database()->prepare('UPDATE folders SET parent_folder_id = ?, updated_at = ? WHERE id = ?')
        ->execute([$destinationFolder, gmdate('Y-m-d H:i:s'), $folderId]);
}

function bizcore_storage_set_folder_deleted(int $userId, int $folderId, bool $deleted): void
{
    bizcore_storage_folder($userId, $folderId, !$deleted);
    $ids = bizcore_storage_folder_descendants($folderId, !$deleted);
    $now = $deleted ? gmdate('Y-m-d H:i:s') : null;
    $updatedAt = gmdate('Y-m-d H:i:s');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $database = bizcore_database();
    $database->prepare("UPDATE folders SET deleted_at = ?, updated_at = ? WHERE id IN ($placeholders)")
        ->execute(array_merge([$now, $updatedAt], $ids));
    $database->prepare("UPDATE files SET deleted_at = ?, updated_at = ? WHERE folder_id IN ($placeholders) AND deleted_at IS " . ($deleted ? 'NULL' : 'NOT NULL'))
        ->execute(array_merge([$now, $updatedAt], $ids));
}

function bizcore_storage_permanently_delete_folder(int $userId, int $folderId): void
{
    bizcore_storage_folder($userId, $folderId, true);
    $ids = bizcore_storage_folder_descendants($folderId, true);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $statement = bizcore_database()->prepare(
        "SELECT id FROM files WHERE folder_id IN ($placeholders) AND deleted_at IS NOT NULL"
    );
    $statement->execute($ids);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $fileId) {
        bizcore_storage_permanently_delete($userId, (int) $fileId);
    }
    bizcore_database()->prepare("DELETE FROM folders WHERE id IN ($placeholders)")
        ->execute($ids);
}

function bizcore_storage_file_versions(int $userId, int $fileId): array
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'view');
    if ((int) $file['owner_user_id'] !== $userId) {
        throw new RuntimeException('Version history is available to the file owner only.');
    }
    $statement = bizcore_database()->prepare(
        'SELECT id, version_number, size_bytes, mime_type, created_at
         FROM storage_file_versions WHERE file_id = ? ORDER BY version_number DESC'
    );
    $statement->execute([$fileId]);
    return $statement->fetchAll();
}

function bizcore_storage_new_object_key(array $drive, ?int $folderId, string $extension): string
{
    return bizcore_r2_drive_files_prefix((string) $drive['username'], (string) $drive['drive_name'])
        . ($folderId === null ? 'root' : (string) $folderId) . '/'
        . bin2hex(random_bytes(16)) . '.' . $extension;
}

function bizcore_storage_copy_object(string $sourceKey, string $targetKey, string $mimeType): void
{
    $encodedSource = implode('/', array_map('rawurlencode', explode('/', $sourceKey)));
    try {
        bizcore_r2_client()->copyObject([
            'Bucket' => bizcore_r2_bucket(),
            'Key' => $targetKey,
            'CopySource' => bizcore_r2_bucket() . '/' . $encodedSource,
            'MetadataDirective' => 'REPLACE',
            'ContentType' => $mimeType,
        ]);
    } catch (Throwable $exception) {
        throw new RuntimeException('Cloudflare R2 could not copy the file. Check bucket access and try again.', 0, $exception);
    }
}

function bizcore_storage_rename_file(int $userId, int $fileId, string $name): void
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'edit');
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 255) {
        throw new InvalidArgumentException('File names must be 1–255 characters.');
    }
    $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    $mimeType = bizcore_storage_allowed_extensions()[$extension] ?? null;
    if ($mimeType === null || $mimeType !== (string) $file['mime_type']) {
        throw new InvalidArgumentException('Choose a supported file extension.');
    }
    $newObjectKey = null;
    if (($file['storage_backend'] ?? 'local') === 'r2') {
        $drive = bizcore_storage_drive((int) $file['owner_user_id'], (int) $file['drive_id']);
        $newObjectKey = bizcore_storage_new_object_key(
            $drive,
            $file['folder_id'] === null ? null : (int) $file['folder_id'],
            $extension
        );
        bizcore_storage_copy_object((string) $file['storage_path'], $newObjectKey, (string) $file['mime_type']);
    }
    $database = bizcore_database();
    $database->beginTransaction();
    try {
        $database->prepare('UPDATE files SET name = ?, storage_path = COALESCE(?, storage_path), updated_at = ? WHERE id = ?')
            ->execute([$name, $newObjectKey, gmdate('Y-m-d H:i:s'), $fileId]);
        if ($newObjectKey !== null) {
            $database->prepare('UPDATE storage_file_versions SET object_key = ? WHERE file_id = ? AND version_number = 1')
                ->execute([$newObjectKey, $fileId]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($newObjectKey !== null) {
            try {
                bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $newObjectKey]);
            } catch (Throwable $cleanupException) {
                error_log('BIZCORE failed to clean up a renamed R2 file: ' . $cleanupException->getMessage());
            }
        }
        throw $exception;
    }
    if ($newObjectKey !== null) {
        try {
            bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $file['storage_path']]);
        } catch (Throwable $exception) {
            error_log('BIZCORE failed to remove the previous R2 file after rename: ' . $exception->getMessage());
        }
    }
}

function bizcore_storage_move_file(int $userId, int $fileId, ?int $destinationFolder): void
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'edit');
    bizcore_storage_validate_folder($userId, (int) $file['drive_id'], $destinationFolder);
    $newObjectKey = null;
    if (($file['storage_backend'] ?? 'local') === 'r2') {
        $drive = bizcore_storage_drive((int) $file['owner_user_id'], (int) $file['drive_id']);
        $extension = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $newObjectKey = bizcore_storage_new_object_key($drive, $destinationFolder, $extension);
        bizcore_storage_copy_object((string) $file['storage_path'], $newObjectKey, (string) $file['mime_type']);
    }
    $database = bizcore_database();
    $database->beginTransaction();
    try {
        $database->prepare('UPDATE files SET folder_id = ?, storage_path = COALESCE(?, storage_path), updated_at = ? WHERE id = ?')
            ->execute([$destinationFolder, $newObjectKey, gmdate('Y-m-d H:i:s'), $fileId]);
        if ($newObjectKey !== null) {
            $database->prepare('UPDATE storage_file_versions SET object_key = ? WHERE file_id = ? AND version_number = 1')
                ->execute([$newObjectKey, $fileId]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($newObjectKey !== null) {
            try {
                bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $newObjectKey]);
            } catch (Throwable $cleanupException) {
                error_log('BIZCORE failed to clean up a moved R2 file: ' . $cleanupException->getMessage());
            }
        }
        throw $exception;
    }
    if ($newObjectKey !== null) {
        try {
            bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $file['storage_path']]);
        } catch (Throwable $exception) {
            error_log('BIZCORE failed to remove the previous R2 file after move: ' . $exception->getMessage());
        }
    }
}

function bizcore_storage_copy_file(int $userId, int $fileId): int
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'download');
    if ((int) $file['owner_user_id'] !== $userId) {
        throw new RuntimeException('Only the owner can copy a shared file into this drive.');
    }
    if (($file['storage_backend'] ?? 'local') !== 'r2') {
        throw new RuntimeException('Only Cloudflare R2 files can be copied.');
    }
    $drive = bizcore_storage_drive($userId, (int) $file['drive_id']);
    $database = bizcore_database();
    $database->beginTransaction();
    $newObjectKey = null;
    try {
        $workspaceQuery = 'SELECT id FROM workspaces WHERE id = ?';
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $workspaceQuery .= ' FOR UPDATE';
        }
        $workspaceStatement = $database->prepare($workspaceQuery);
        $workspaceStatement->execute([(int) $file['workspace_id']]);
        $quota = bizcore_storage_quota_snapshot((int) $file['workspace_id']);
        if ((int) $file['size_bytes'] > $quota['available_bytes']) {
            throw new RuntimeException('There is not enough remaining storage to copy this file.');
        }
        $extension = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $newObjectKey = bizcore_storage_new_object_key(
            $drive,
            $file['folder_id'] === null ? null : (int) $file['folder_id'],
            $extension
        );
        bizcore_storage_copy_object((string) $file['storage_path'], $newObjectKey, (string) $file['mime_type']);
        $copyName = mb_substr(pathinfo((string) $file['name'], PATHINFO_FILENAME) . ' copy.' . $extension, 0, 255);
        $now = gmdate('Y-m-d H:i:s');
        $database->prepare(
            'INSERT INTO files
                (workspace_id, owner_user_id, drive_id, folder_id, name, mime_type, size_bytes, storage_path,
                 storage_backend, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, "r2", ?, ?)'
        )->execute([
            (int) $file['workspace_id'],
            $userId,
            (int) $file['drive_id'],
            $file['folder_id'],
            $copyName,
            $file['mime_type'],
            (int) $file['size_bytes'],
            $newObjectKey,
            $now,
            $now,
        ]);
        $copyId = (int) $database->lastInsertId();
        $database->prepare(
            'INSERT INTO storage_file_versions
                (file_id, version_number, object_key, size_bytes, mime_type, created_by, created_at)
             VALUES (?, 1, ?, ?, ?, ?, ?)'
        )->execute([$copyId, $newObjectKey, (int) $file['size_bytes'], $file['mime_type'], $userId, $now]);
        $database->commit();
        return $copyId;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($newObjectKey !== null) {
            try {
                bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $newObjectKey]);
            } catch (Throwable $cleanupException) {
                error_log('BIZCORE failed to clean up a copied R2 file: ' . $cleanupException->getMessage());
            }
        }
        throw $exception;
    }
}

function bizcore_storage_set_deleted(int $userId, int $fileId, bool $deleted): void
{
    $file = bizcore_storage_file($fileId);
    if (!$file || (int) $file['owner_user_id'] !== $userId) {
        throw new RuntimeException('Only the file owner can manage its Trash state.');
    }
    $value = $deleted ? gmdate('Y-m-d H:i:s') : null;
    bizcore_database()->prepare('UPDATE files SET deleted_at = ?, updated_at = ? WHERE id = ?')
        ->execute([$value, gmdate('Y-m-d H:i:s'), $fileId]);
}

function bizcore_storage_permanently_delete(int $userId, int $fileId): void
{
    $file = bizcore_storage_file($fileId);
    if (!$file || (int) $file['owner_user_id'] !== $userId || empty($file['deleted_at'])) {
        throw new RuntimeException('Only the owner can permanently delete a file already in Trash.');
    }
    if (($file['storage_backend'] ?? 'local') === 'r2') {
        $versions = bizcore_database()->prepare('SELECT object_key FROM storage_file_versions WHERE file_id = ?');
        $versions->execute([$fileId]);
        $keys = array_unique(array_merge([(string) $file['storage_path']], $versions->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($keys as $key) {
            bizcore_r2_client()->deleteObject(['Bucket' => bizcore_r2_bucket(), 'Key' => $key]);
        }
    } elseif (!empty($file['storage_path'])) {
        $localPath = dirname(__DIR__) . '/private/workspace-files/' . basename((string) $file['storage_path']);
        if (is_file($localPath) && !unlink($localPath)) {
            throw new RuntimeException('The local legacy file could not be permanently deleted.');
        }
    }
    bizcore_database()->prepare('DELETE FROM files WHERE id = ?')->execute([$fileId]);
}

function bizcore_storage_toggle_favorite(int $userId, int $fileId, bool $favorite): void
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'view');
    $database = bizcore_database();
    if ($favorite) {
        $database->prepare(
            'INSERT INTO storage_favorites (user_id, file_id, created_at)
             SELECT ?, ?, ? WHERE NOT EXISTS (
                 SELECT 1 FROM storage_favorites WHERE user_id = ? AND file_id = ?
             )'
        )->execute([$userId, $fileId, gmdate('Y-m-d H:i:s'), $userId, $fileId]);
    } else {
        $database->prepare('DELETE FROM storage_favorites WHERE user_id = ? AND file_id = ?')
            ->execute([$userId, $fileId]);
    }
}

function bizcore_storage_share(int $userId, int $fileId, string $email, string $permission, ?string $expiresAt): int
{
    $file = bizcore_storage_authorize_file($userId, $fileId, 'share');
    return bizcore_storage_insert_share($userId, (int) $file['workspace_id'], $fileId, null, $email, $permission, $expiresAt);
}

function bizcore_storage_share_folder(
    int $userId,
    int $folderId,
    string $email,
    string $permission,
    ?string $expiresAt
): int {
    $folder = bizcore_storage_folder($userId, $folderId);
    return bizcore_storage_insert_share(
        $userId,
        (int) $folder['workspace_id'],
        null,
        $folderId,
        $email,
        $permission,
        $expiresAt
    );
}

function bizcore_storage_insert_share(
    int $userId,
    int $workspaceId,
    ?int $fileId,
    ?int $folderId,
    string $email,
    string $permission,
    ?string $expiresAt
): int {
    if (!in_array($permission, ['view', 'edit', 'download'], true)) {
        throw new InvalidArgumentException('Choose a valid sharing permission.');
    }
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid Team Member email address.');
    }
    $expiration = null;
    if ($expiresAt !== null && trim($expiresAt) !== '') {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $expiresAt, new DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d') !== $expiresAt || $parsed <= new DateTimeImmutable('today', new DateTimeZone('UTC'))) {
            throw new InvalidArgumentException('Choose a future sharing expiration date.');
        }
        $expiration = $parsed->setTime(23, 59, 59)->format('Y-m-d H:i:s');
    }
    $database = bizcore_database();
    $recipient = $database->prepare(
        'SELECT u.id FROM users u JOIN workspace_members wm ON wm.user_id = u.id
         WHERE LOWER(u.email) = ? AND wm.workspace_id = ? AND wm.joined_at IS NOT NULL'
    );
    $recipient->execute([$email, $workspaceId]);
    $recipientId = (int) $recipient->fetchColumn();
    if ($recipientId < 1 || $recipientId === $userId) {
        throw new RuntimeException('Sharing is limited to another active member of this workspace.');
    }
    $now = gmdate('Y-m-d H:i:s');
    $database->prepare(
        'INSERT INTO storage_shares
            (workspace_id, file_id, folder_id, shared_with_user_id, created_by, permission, expires_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$workspaceId, $fileId, $folderId, $recipientId, $userId, $permission, $expiration, $now]);
    $shareId = (int) $database->lastInsertId();
    $database->prepare(
        'INSERT INTO storage_share_history (share_id, actor_user_id, action, created_at) VALUES (?, ?, "shared", ?)'
    )->execute([$shareId, $userId, $now]);
    bizcore_create_notification(
        $recipientId,
        'workspace',
        'Storage shared with you',
        $fileId !== null ? 'A workspace member shared a file.' : 'A workspace member shared a folder.',
        'index.php?view=storage&tab=shared'
    );
    return $shareId;
}

function bizcore_storage_revoke_share(int $userId, int $shareId): void
{
    $database = bizcore_database();
    $statement = $database->prepare('SELECT * FROM storage_shares WHERE id = ?');
    $statement->execute([$shareId]);
    $share = $statement->fetch();
    if (!$share || (int) $share['created_by'] !== $userId) {
        throw new RuntimeException('That share is not available to revoke.');
    }
    $now = gmdate('Y-m-d H:i:s');
    $database->prepare('UPDATE storage_shares SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')
        ->execute([$now, $shareId]);
    $database->prepare(
        'INSERT INTO storage_share_history (share_id, actor_user_id, action, created_at) VALUES (?, ?, "revoked", ?)'
    )->execute([$shareId, $userId, $now]);
}
