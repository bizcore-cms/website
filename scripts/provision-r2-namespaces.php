<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/storage.php';

try {
    if (!bizcore_r2_is_configured()) {
        throw new RuntimeException('Cloudflare R2 is not configured. Set its private server environment variables first.');
    }

    $database = bizcore_database();
    $markerKeys = [];
    foreach ($database->query('SELECT username FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $username) {
        $userPrefix = bizcore_r2_user_prefix((string) $username);
        $markerKeys[$userPrefix . '.keep'] = true;
        foreach (['profile-images', 'calendar-events', 'assistant-attachments'] as $category) {
            $markerKeys[$userPrefix . $category . '/.keep'] = true;
        }
    }

    $drives = $database->query(
        'SELECT u.username, d.drive_name FROM storage_drives d
         JOIN users u ON u.id = d.user_id WHERE d.deleted_at IS NULL'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($drives as $drive) {
        $markerKeys[
            bizcore_r2_drive_files_prefix((string) $drive['username'], (string) $drive['drive_name'])
            . 'root/.keep'
        ] = true;
    }

    $applications = $database->query(
        'SELECT app_key FROM applications WHERE mandatory = 0 AND is_active = 1 ORDER BY app_key'
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($applications as $appKey) {
        $markerKeys[bizcore_storage_marketplace_app_prefix((string) $appKey) . '.keep'] = true;
    }

    $client = bizcore_r2_client();
    foreach (array_keys($markerKeys) as $key) {
        $client->putObject([
            'Bucket' => bizcore_r2_bucket(),
            'Key' => $key,
            'Body' => '',
            'ContentType' => 'application/octet-stream',
        ]);
    }
    fwrite(STDOUT, 'Provisioned ' . count($markerKeys) . " private Cloudflare R2 namespace markers.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'R2 namespace provisioning failed: ' . $exception->getMessage() . "\n");
    exit(1);
}
