<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/dashboard.php';
require_once __DIR__ . '/lib/email.php';
require_once __DIR__ . '/lib/workspace.php';
require_once __DIR__ . '/lib/storage.php';
require_once __DIR__ . '/lib/apps.php';
require_once __DIR__ . '/lib/assistant.php';
require_once __DIR__ . '/lib/office_exports.php';

bizcore_start_session();
$user = bizcore_current_user();
$userId = (int) ($user['id'] ?? 0);
if (!$user || $userId < 1) {
    http_response_code(401);
    exit('Sign in to continue.');
}

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
$returnTo = static function (string $fallback = 'index.php?view=dashboard'): string {
    $target = (string) ($_POST['return_to'] ?? $fallback);
    return preg_match('/^index\.php(?:\?[A-Za-z0-9_=&%.-]*)?$/', $target) ? $target : $fallback;
};
$errorReturnTo = static function (string $fallback): string {
    $target = (string) ($_POST['error_return_to'] ?? $_POST['return_to'] ?? $fallback);
    return preg_match('/^index\.php(?:\?[A-Za-z0-9_=&%.-]*)?$/', $target) ? $target : $fallback;
};
$redirect = static function (string $url): never {
    header('Location: ' . $url, true, 303);
    exit;
};
$flash = static function (string $kind, string $message): void {
    $_SESSION['bizcore_flash'] = ['kind' => $kind, 'message' => $message];
};
$json = static function (array $body, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
};

if ($action === 'attachment-download' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $attachmentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $statement = bizcore_database()->prepare(
        'SELECT a.*, e.calendar_id, e.visibility, e.created_by
         FROM event_attachments a JOIN calendar_events e ON e.id = a.event_id WHERE a.id = ?'
    );
    $statement->execute([$attachmentId ?: 0]);
    $attachment = $statement->fetch();
    if (!$attachment || !bizcore_calendar_event_visible($userId, (int) $attachment['event_id'])) {
        http_response_code(404);
        exit('Attachment not found.');
    }
    if (($attachment['storage_backend'] ?? 'local') === 'r2') {
        try {
            $contents = bizcore_storage_read_user_asset(
                (int) $attachment['uploaded_by'],
                'calendar-events/' . (int) $attachment['event_id'] . '/' . $attachment['stored_name']
            );
        } catch (RuntimeException $exception) {
            error_log('BIZCORE event attachment R2 read failed: ' . $exception->getMessage());
            http_response_code(404);
            exit('Attachment not found.');
        }
    } else {
        $path = __DIR__ . '/private/event-attachments/' . (int) $attachment['event_id'] . '-' . $attachment['stored_name'];
        if (!is_file($path) || !is_readable($path)) {
            http_response_code(404);
            exit('Attachment not found.');
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            http_response_code(404);
            exit('Attachment not found.');
        }
    }
    header('Content-Type: ' . $attachment['mime_type']);
    header('Content-Length: ' . strlen($contents));
    header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode($attachment['original_name']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $contents;
    exit;
}

if ($action === 'file-download' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $fileId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $statement = bizcore_database()->prepare(
        'SELECT f.* FROM files f
         JOIN workspace_members wm ON wm.workspace_id = f.workspace_id AND wm.user_id = ? AND wm.joined_at IS NOT NULL
         WHERE f.id = ? AND f.deleted_at IS NULL'
    );
    $statement->execute([$userId, $fileId ?: 0]);
    $file = $statement->fetch();
    if (!$file || !bizcore_workspace_feature_allowed($userId, (int) $file['workspace_id'], 'storage')) {
        http_response_code(404);
        exit('File not found.');
    }
    if (!preg_match('/^[a-f0-9]{32}$/', (string) $file['storage_path'])) {
        if ($file && ($file['storage_backend'] ?? '') === 'r2') {
            try {
                header('Location: ' . bizcore_storage_presigned_download($userId, (int) $file['id']), true, 302);
                exit;
            } catch (RuntimeException $exception) {
                http_response_code(403);
                exit($exception->getMessage());
            }
        }
        http_response_code(404);
        exit('File not found.');
    }
    $path = __DIR__ . '/private/workspace-files/' . $file['storage_path'];
    if (!is_file($path) || !is_readable($path)) {
        http_response_code(404);
        exit('File not found.');
    }
    header('Content-Type: ' . $file['mime_type']);
    header('Content-Length: ' . (int) $file['size_bytes']);
    header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode($file['name']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

if ($action === 'storage-preview' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $file = bizcore_storage_authorize_file($userId, (int) ($_GET['id'] ?? 0), 'view');
        $extension = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (in_array($extension, ['txt', 'csv', 'docx', 'xlsx'], true)) {
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            echo bizcore_storage_preview_html($userId, (int) $file['id']);
            exit;
        }
        header('Location: ' . bizcore_storage_presigned_download($userId, (int) $file['id'], 'view'), true, 302);
        exit;
    } catch (InvalidArgumentException $exception) {
        http_response_code(422);
        exit($exception->getMessage());
    } catch (RuntimeException $exception) {
        http_response_code(404);
        exit($exception->getMessage());
    }
}

if ($action === 'storage-version-download' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        header('Location: ' . bizcore_storage_version_download(
            $userId,
            (int) ($_GET['file_id'] ?? 0),
            (int) ($_GET['version_id'] ?? 0)
        ), true, 302);
        exit;
    } catch (RuntimeException $exception) {
        http_response_code(404);
        exit($exception->getMessage());
    }
}

if ($action === 'storage-file-versions' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $json(['versions' => bizcore_storage_file_versions($userId, (int) ($_GET['id'] ?? 0))]);
    } catch (RuntimeException $exception) {
        $json(['error' => $exception->getMessage()], 403);
    }
}

if ($action === 'storage-file-shares' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $fileId = (int) ($_GET['id'] ?? 0);
    $json([
        'shares' => bizcore_storage_file_shares($userId, $fileId),
        'history' => bizcore_storage_file_share_history($userId, $fileId),
    ]);
}

if ($action === 'assistant-attachment-download' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        [$attachment, $path] = bizcore_assistant_attachment_path($userId, (int) ($_GET['id'] ?? 0));
        if (($attachment['storage_backend'] ?? 'local') === 'r2') {
            $contents = bizcore_storage_read_user_asset($userId, $path);
        } else {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('That attachment is no longer available.');
            }
        }
        header('Content-Type: ' . $attachment['mime_type']);
        header('Content-Length: ' . strlen($contents));
        header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode($attachment['original_name']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo $contents;
        exit;
    } catch (RuntimeException) {
        http_response_code(404);
        exit('Attachment not found.');
    }
}

if ($action === 'document-export' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $document = bizcore_apps_document($userId, (int) ($_GET['id'] ?? 0));
        $format = (string) ($_GET['format'] ?? '');
        $title = (string) $document['title'];
        if ($format === 'docx' && $document['document_type'] === 'document') {
            $content = bizcore_office_export_docx(
                $title,
                bizcore_apps_sanitize_html((string) $document['content'])
            );
            $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            $extension = 'docx';
        } elseif ($format === 'xlsx' && $document['document_type'] === 'spreadsheet') {
            $workbook = bizcore_apps_decode_workbook((string) $document['content']);
            $content = bizcore_office_export_xlsx($workbook);
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            $extension = 'xlsx';
        } elseif (in_array($format, ['csv', 'txt'], true)) {
            $mime = 'text/plain; charset=utf-8';
            $extension = $format;
            if ($format === 'csv' && $document['document_type'] === 'spreadsheet') {
                $workbook = bizcore_apps_decode_workbook((string) $document['content']);
                $sheet = $workbook['sheets'][0] ?? ['cells' => []];
                $rows = [];
                for ($row = 1; $row <= 100; $row++) {
                    $values = [];
                    for ($column = 1; $column <= 26; $column++) {
                        $letters = '';
                        $number = $column;
                        while ($number > 0) {
                            $number--;
                            $letters = chr(65 + ($number % 26)) . $letters;
                            $number = intdiv($number, 26);
                        }
                        $cell = $sheet['cells'][$letters . $row] ?? '';
                        $value = is_array($cell) ? (string) ($cell['value'] ?? '') : (string) $cell;
                        $values[] = '"' . str_replace('"', '""', $value) . '"';
                    }
                    $rows[] = implode(',', $values);
                }
                $content = implode("\r\n", $rows);
                $mime = 'text/csv; charset=utf-8';
            } else {
                $content = $document['content_format'] === 'html'
                    ? trim(preg_replace('/\s+/', ' ', strip_tags((string) $document['content'])) ?? '')
                    : (string) $document['content'];
            }
        } else {
            throw new InvalidArgumentException('Choose a supported export format for this application.');
        }
        $safeTitle = preg_replace('/[^A-Za-z0-9._-]+/', '-', $title) ?: 'document';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . strlen($content));
        header('Content-Disposition: attachment; filename="' . $safeTitle . '.' . $extension . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo $content;
        exit;
    } catch (InvalidArgumentException $exception) {
        http_response_code(422);
        exit($exception->getMessage());
    } catch (RuntimeException $exception) {
        http_response_code(404);
        exit($exception->getMessage());
    }
}

if ($action === 'notifications' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $items = bizcore_notifications_for_user($userId, 8);
    foreach ($items as &$item) {
        $payload = json_decode((string) ($item['payload'] ?? ''), true);
        $item['url'] = is_array($payload) && isset($payload['url']) ? $payload['url'] : '';
    }
    unset($item);
    $json(['unread' => bizcore_unread_notification_count($userId), 'items' => $items]);
}

$applicationActions = [
    'apps-install',
    'apps-uninstall',
    'apps-settings',
    'apps-review-request',
    'apps-request',
    'apps-review-save',
    'billing-checkout',
    'billing-plan-change',
    'billing-portal',
    'billing-cancel',
    'billing-app-cancel',
    'team-member-permissions',
    'team-member-remove',
    'team-invitation-cancel',
    'app-document-create',
    'app-document-save',
    'app-document-delete',
    'app-document-favorite',
    'app-document-save-to-storage',
    'assistant-create',
    'assistant-delete',
    'assistant-feedback',
];
if (in_array($action, $applicationActions, true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bizcore_verify_csrf()) {
        $json(['error' => 'Your session expired. Reload and try again.'], 403);
    }
    try {
        $result = match ($action) {
            'apps-install' => ['status' => bizcore_apps_install($userId, (string) ($_POST['app_key'] ?? ''))],
            'apps-uninstall' => (static function () use ($userId): array {
                bizcore_apps_uninstall($userId, (string) ($_POST['app_key'] ?? ''));
                return ['ok' => true];
            })(),
            'apps-settings' => (static function () use ($userId): array {
                bizcore_apps_save_settings(
                    $userId,
                    (string) ($_POST['app_key'] ?? ''),
                    (string) ($_POST['settings_json'] ?? '')
                );
                return ['ok' => true];
            })(),
            'apps-review-request' => (static function () use ($userId): array {
                bizcore_apps_review_request(
                    $userId,
                    (int) ($_POST['request_id'] ?? 0),
                    (string) ($_POST['decision'] ?? '')
                );
                return ['ok' => true];
            })(),
            'apps-request' => ['request_id' => bizcore_apps_request(
                $userId,
                (string) ($_POST['app_key'] ?? ''),
                (string) ($_POST['request_message'] ?? '')
            )],
            'apps-review-save' => (static function () use ($userId): array {
                bizcore_apps_save_review(
                    $userId,
                    (string) ($_POST['app_key'] ?? ''),
                    (int) ($_POST['rating'] ?? 0),
                    (string) ($_POST['review'] ?? '')
                );
                return ['ok' => true];
            })(),
            'billing-checkout' => ['checkout_url' => bizcore_billing_checkout(
                $userId,
                (string) ($_POST['purchase_type'] ?? ''),
                (string) ($_POST['item_key'] ?? ''),
                (string) ($_POST['interval'] ?? 'month'),
                (int) ($_POST['request_id'] ?? 0)
            )],
            'billing-plan-change' => (static function () use ($userId): array {
                bizcore_billing_change_plan(
                    $userId,
                    (string) ($_POST['plan_key'] ?? ''),
                    (string) ($_POST['interval'] ?? 'month')
                );
                return ['ok' => true];
            })(),
            'billing-portal' => ['portal_url' => bizcore_billing_portal($userId)],
            'billing-cancel' => (static function () use ($userId): array {
                bizcore_billing_cancel_subscription($userId, (int) ($_POST['subscription_id'] ?? 0));
                return ['ok' => true];
            })(),
            'billing-app-cancel' => (static function () use ($userId): array {
                bizcore_billing_cancel_application_subscription($userId, (int) ($_POST['subscription_id'] ?? 0));
                return ['ok' => true];
            })(),
            'team-member-permissions' => (static function () use ($userId): array {
                $permissions = $_POST['permissions'] ?? [];
                bizcore_workspace_update_member_permissions(
                    $userId,
                    (int) ($_POST['member_id'] ?? 0),
                    is_array($permissions) ? $permissions : []
                );
                return ['ok' => true];
            })(),
            'team-member-remove' => (static function () use ($userId): array {
                bizcore_workspace_remove_member($userId, (int) ($_POST['member_id'] ?? 0));
                return ['ok' => true];
            })(),
            'team-invitation-cancel' => (static function () use ($userId): array {
                $workspaceId = bizcore_billing_workspace($userId);
                bizcore_billing_require_host($userId, $workspaceId);
                bizcore_database()->prepare(
                    'DELETE FROM invitations WHERE id = ? AND workspace_id = ? AND accepted_at IS NULL'
                )->execute([(int) ($_POST['invitation_id'] ?? 0), $workspaceId]);
                return ['ok' => true];
            })(),
            'app-document-create' => ['document_id' => bizcore_apps_create_document(
                $userId,
                (string) ($_POST['document_type'] ?? ''),
                (string) ($_POST['title'] ?? '')
            )],
            'app-document-save' => (static function () use ($userId): array {
                bizcore_apps_save_document(
                    $userId,
                    (int) ($_POST['document_id'] ?? 0),
                    (string) ($_POST['title'] ?? ''),
                    (string) ($_POST['content'] ?? ''),
                    (string) ($_POST['format'] ?? 'text'),
                    (string) ($_POST['category'] ?? ''),
                    isset($_POST['favorite']) ? (string) $_POST['favorite'] === '1' : null
                );
                return ['ok' => true];
            })(),
            'app-document-delete' => (static function () use ($userId): array {
                bizcore_apps_delete_document($userId, (int) ($_POST['document_id'] ?? 0));
                return ['ok' => true];
            })(),
            'app-document-favorite' => ['favorite' => bizcore_apps_toggle_favorite(
                $userId,
                (int) ($_POST['document_id'] ?? 0)
            )],
            'app-document-save-to-storage' => (static function () use ($userId): array {
                $document = bizcore_apps_document($userId, (int) ($_POST['document_id'] ?? 0));
                $title = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $document['title']) ?: 'document';
                if ($document['document_type'] === 'document') {
                    $fileName = $title . '.docx';
                    $contents = bizcore_office_export_docx(
                        (string) $document['title'],
                        bizcore_apps_sanitize_html((string) $document['content'])
                    );
                } elseif ($document['document_type'] === 'spreadsheet') {
                    $fileName = $title . '.xlsx';
                    $contents = bizcore_office_export_xlsx(bizcore_apps_decode_workbook((string) $document['content']));
                } else {
                    $fileName = $title . '.txt';
                    $contents = $document['content_format'] === 'html'
                        ? trim(preg_replace('/\s+/', ' ', strip_tags((string) $document['content'])) ?? '')
                        : (string) $document['content'];
                }
                return ['file_id' => bizcore_storage_save_generated_file($userId, $fileName, $contents)];
            })(),
            'assistant-create' => ['conversation_id' => bizcore_assistant_create_conversation($userId)],
            'assistant-delete' => (static function () use ($userId): array {
                bizcore_assistant_delete_conversation($userId, (int) ($_POST['conversation_id'] ?? 0));
                return ['ok' => true];
            })(),
            'assistant-feedback' => (static function () use ($userId): array {
                bizcore_assistant_feedback(
                    $userId,
                    (int) ($_POST['message_id'] ?? 0),
                    (int) ($_POST['feedback'] ?? 0)
                );
                return ['ok' => true];
            })(),
        };
        $json(['ok' => true, 'data' => $result]);
    } catch (InvalidArgumentException $exception) {
        $json(['error' => $exception->getMessage()], 422);
    } catch (RuntimeException $exception) {
        $json(['error' => $exception->getMessage()], 403);
    } catch (Throwable $exception) {
        error_log('BIZCORE application request failed: ' . $exception->getMessage());
        $json(['error' => 'The application request could not be completed. Please retry.'], 500);
    }
}

if ($action === 'assistant-send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bizcore_verify_csrf()) {
        $json(['error' => 'Your session expired. Reload and try again.'], 403);
    }
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no');
    header('Connection: keep-alive');
    $sendEvent = static function (string $event, array $data): void {
        echo 'event: ' . $event . "\n";
        echo 'data: ' . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n\n";
        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    };
    try {
        $context = $_POST['context'] ?? [];
        $context = is_array($context) ? $context : [];
        $result = bizcore_assistant_send(
            $userId,
            (int) ($_POST['conversation_id'] ?? 0),
            (string) ($_POST['message'] ?? ''),
            $_FILES['attachments'] ?? [],
            $context,
            null,
            static fn(string $chunk) => $sendEvent('delta', ['text' => $chunk])
        );
        $usage = bizcore_assistant_usage_snapshot($userId);
        $sendEvent('done', [
            'message_id' => $result['message_id'],
            'usage' => [
                'allowance_bytes' => $usage['allowance_bytes'],
                'used_bytes' => $usage['used_bytes'],
                'remaining_bytes' => $usage['remaining_bytes'],
            ],
        ]);
    } catch (Throwable $exception) {
        $sendEvent('error', ['message' => $exception->getMessage()]);
    }
    exit;
}

$storageActions = [
    'storage-upload-init',
    'storage-upload-complete',
    'storage-upload-cancel',
    'storage-folder-create',
    'storage-drive-create',
    'storage-file-rename',
    'storage-file-move',
    'storage-file-copy',
    'storage-file-trash',
    'storage-file-restore',
    'storage-file-purge',
    'storage-folder-rename',
    'storage-folder-move',
    'storage-folder-trash',
    'storage-folder-restore',
    'storage-folder-purge',
    'storage-favorite',
    'storage-share',
    'storage-share-revoke',
];
if (in_array($action, $storageActions, true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!bizcore_verify_csrf()) {
        $json(['error' => 'Your session expired. Reload and try again.'], 403);
    }
    try {
        $driveId = (int) ($_POST['drive_id'] ?? 0);
        $folderId = isset($_POST['folder_id']) && (string) $_POST['folder_id'] !== ''
            ? (int) $_POST['folder_id']
            : null;
        $fileId = (int) ($_POST['file_id'] ?? 0);
        $folderResourceId = (int) ($_POST['storage_folder_id'] ?? 0);
        $result = match ($action) {
            'storage-upload-init' => bizcore_storage_prepare_upload(
                $userId,
                $driveId,
                $folderId,
                (string) ($_POST['file_name'] ?? ''),
                (int) ($_POST['size_bytes'] ?? 0),
                isset($_POST['replace_file_id']) && (string) $_POST['replace_file_id'] !== ''
                    ? (int) $_POST['replace_file_id']
                    : null
            ),
            'storage-upload-complete' => ['file_id' => bizcore_storage_complete_upload(
                $userId,
                (string) ($_POST['reservation_id'] ?? '')
            )],
            'storage-upload-cancel' => (static function () use ($userId): array {
                bizcore_storage_cancel_upload($userId, (string) ($_POST['reservation_id'] ?? ''));
                return ['ok' => true];
            })(),
            'storage-folder-create' => ['folder_id' => bizcore_storage_create_folder(
                $userId,
                $driveId,
                $folderId,
                (string) ($_POST['name'] ?? '')
            )],
            'storage-drive-create' => ['drive_id' => bizcore_storage_create_drive($userId)],
            'storage-file-rename' => (static function () use ($userId, $fileId): array {
                bizcore_storage_rename_file($userId, $fileId, (string) ($_POST['name'] ?? ''));
                return ['ok' => true];
            })(),
            'storage-file-move' => (static function () use ($userId, $fileId, $folderId): array {
                bizcore_storage_move_file($userId, $fileId, $folderId);
                return ['ok' => true];
            })(),
            'storage-file-copy' => ['file_id' => bizcore_storage_copy_file($userId, $fileId)],
            'storage-file-trash' => (static function () use ($userId, $fileId): array {
                bizcore_storage_set_deleted($userId, $fileId, true);
                return ['ok' => true];
            })(),
            'storage-file-restore' => (static function () use ($userId, $fileId): array {
                bizcore_storage_set_deleted($userId, $fileId, false);
                return ['ok' => true];
            })(),
            'storage-file-purge' => (static function () use ($userId, $fileId): array {
                bizcore_storage_permanently_delete($userId, $fileId);
                return ['ok' => true];
            })(),
            'storage-folder-rename' => (static function () use ($userId, $folderResourceId): array {
                bizcore_storage_rename_folder($userId, $folderResourceId, (string) ($_POST['name'] ?? ''));
                return ['ok' => true];
            })(),
            'storage-folder-move' => (static function () use ($userId, $folderResourceId, $folderId): array {
                bizcore_storage_move_folder($userId, $folderResourceId, $folderId);
                return ['ok' => true];
            })(),
            'storage-folder-trash' => (static function () use ($userId, $folderResourceId): array {
                bizcore_storage_set_folder_deleted($userId, $folderResourceId, true);
                return ['ok' => true];
            })(),
            'storage-folder-restore' => (static function () use ($userId, $folderResourceId): array {
                bizcore_storage_set_folder_deleted($userId, $folderResourceId, false);
                return ['ok' => true];
            })(),
            'storage-folder-purge' => (static function () use ($userId, $folderResourceId): array {
                bizcore_storage_permanently_delete_folder($userId, $folderResourceId);
                return ['ok' => true];
            })(),
            'storage-favorite' => (static function () use ($userId, $fileId): array {
                bizcore_storage_toggle_favorite($userId, $fileId, (string) ($_POST['favorite'] ?? '') === '1');
                return ['ok' => true];
            })(),
            'storage-share' => ['share_id' => (string) ($_POST['resource_type'] ?? 'file') === 'folder'
                ? bizcore_storage_share_folder(
                    $userId,
                    $folderResourceId,
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['permission'] ?? ''),
                    isset($_POST['expires_at']) ? (string) $_POST['expires_at'] : null
                )
                : bizcore_storage_share(
                    $userId,
                    $fileId,
                    (string) ($_POST['email'] ?? ''),
                    (string) ($_POST['permission'] ?? ''),
                    isset($_POST['expires_at']) ? (string) $_POST['expires_at'] : null
                )],
            'storage-share-revoke' => (static function () use ($userId): array {
                bizcore_storage_revoke_share($userId, (int) ($_POST['share_id'] ?? 0));
                return ['ok' => true];
            })(),
            default => ['ok' => false],
        };
        $json(['ok' => true, 'data' => $result]);
    } catch (InvalidArgumentException $exception) {
        $json(['error' => $exception->getMessage()], 422);
    } catch (RuntimeException $exception) {
        $json(['error' => $exception->getMessage()], 400);
    } catch (Throwable $exception) {
        error_log('BIZCORE storage action failed: ' . $exception->getMessage());
        $json(['error' => 'The storage operation could not be completed. Please try again.'], 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !bizcore_verify_csrf()) {
    http_response_code($_SERVER['REQUEST_METHOD'] === 'POST' ? 403 : 405);
    exit($_SERVER['REQUEST_METHOD'] === 'POST' ? 'Your session expired. Reload and try again.' : 'Method not allowed.');
}

try {
    switch ($action) {
        case 'team-invite':
            $invitation = bizcore_invite_workspace_member($userId, (string) ($_POST['email'] ?? ''));
            if ($invitation['email_sent']) {
                $flash('success', 'Team invitation emailed to the invitee.');
            } else {
                $flash('warning', 'Invitation saved, but the email was not sent. Configure Resend before relying on email delivery.');
            }
            $redirect($returnTo('index.php?view=dashboard'));
        case 'team-invite-accept':
            bizcore_accept_workspace_invitation($userId, (string) ($_POST['token'] ?? ''));
            $flash('success', 'Invitation accepted. You are now in the invited workspace; use the workspace selector to switch between workspaces.');
            $redirect('index.php?view=dashboard');
        case 'workspace-switch':
            bizcore_switch_workspace($userId, (int) ($_POST['workspace_id'] ?? 0));
            $redirect($returnTo('index.php?view=dashboard'));
        case 'event-save':
            $upload = $_FILES['attachment'] ?? null;
            $mime = null;
            if (is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ((int) $upload['error'] !== UPLOAD_ERR_OK || (int) $upload['size'] > 10 * 1024 * 1024) {
                    throw new InvalidArgumentException('Event attachments must upload successfully and be under 10 MB.');
                }
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file((string) $upload['tmp_name']);
                $allowed = [
                    'application/pdf', 'text/plain', 'image/jpeg', 'image/png', 'image/webp',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ];
                if (!in_array($mime, $allowed, true) || !is_uploaded_file((string) $upload['tmp_name'])) {
                    throw new InvalidArgumentException('That attachment type is not supported.');
                }
                if (!bizcore_r2_is_configured()) {
                    throw new RuntimeException('Configure Cloudflare R2 before adding event attachments.');
                }
            }
            $eventId = bizcore_save_calendar_event($userId, $_POST);
            $returnDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date'] ?? ''))
                ? (string) $_GET['date']
                : (string) ($_POST['starts_at'] ?? '');
            $returnDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $returnDate) ? $returnDate : gmdate('Y-m-d');
            $_POST['error_return_to'] = 'index.php?view=calendar&calendar=' . (int) ($_POST['calendar_id'] ?? 0)
                . '&date=' . rawurlencode($returnDate) . '&event=' . $eventId;
            if (is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $storedName = bin2hex(random_bytes(16));
                $contents = file_get_contents((string) $upload['tmp_name']);
                if ($contents === false) {
                    throw new RuntimeException('The event was saved, but its attachment could not be read.');
                }
                $assetPath = 'calendar-events/' . $eventId . '/' . $storedName;
                bizcore_storage_store_user_asset($userId, $assetPath, $contents, (string) $mime);
                $originalName = basename((string) $upload['name']);
                $originalName = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?: '');
                $originalName = mb_substr($originalName ?: 'attachment', 0, 255);
                try {
                    bizcore_database()->prepare(
                        'INSERT INTO event_attachments
                            (event_id, uploaded_by, original_name, stored_name, mime_type, size_bytes, storage_backend, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, "r2", ?)'
                    )->execute([$eventId, $userId, $originalName, $storedName, (string) $mime, (int) $upload['size'], gmdate('Y-m-d H:i:s')]);
                } catch (Throwable $exception) {
                    try {
                        bizcore_storage_delete_user_asset($userId, $assetPath);
                    } catch (Throwable $cleanupException) {
                        error_log('BIZCORE could not remove an unregistered R2 event attachment.');
                    }
                    throw $exception;
                }
            }
            $workspaceStatement = bizcore_database()->prepare('SELECT active_workspace_id FROM users WHERE id = ?');
            $workspaceStatement->execute([$userId]);
            bizcore_log_workspace_activity($userId, (int) $workspaceStatement->fetchColumn(), 'calendar.event_saved', 'calendar_event', $eventId);
            $flash('success', 'Calendar event saved.');
            $redirect($returnTo('index.php?view=calendar'));
        case 'event-delete':
            bizcore_delete_calendar_event($userId, (int) ($_POST['event_id'] ?? 0));
            $flash('success', 'Calendar event deleted.');
            $redirect($returnTo('index.php?view=calendar'));
        case 'shared-calendar-create':
            $calendarId = bizcore_calendar_create_shared(
                $userId,
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['member_permission'] ?? 'view')
            );
            $flash('success', 'Shared calendar created.');
            $redirect('index.php?view=calendar&calendar=' . $calendarId);
        case 'calendar-member-permission':
            bizcore_calendar_set_member_permission(
                $userId,
                (int) ($_POST['calendar_id'] ?? 0),
                (int) ($_POST['member_id'] ?? 0),
                (string) ($_POST['permission'] ?? '')
            );
            $flash('success', 'Calendar permissions updated.');
            $redirect($returnTo('index.php?view=calendar'));
        case 'notification-read':
            bizcore_mark_notification_read($userId, (int) ($_POST['notification_id'] ?? 0));
            $redirect($returnTo('index.php?view=notifications'));
        case 'notifications-read-all':
            bizcore_mark_all_notifications_read($userId);
            $redirect($returnTo('index.php?view=notifications'));
        case 'notification-preferences':
            bizcore_save_notification_preferences($userId, $_POST);
            $flash('success', 'Notification preferences saved.');
            $redirect('index.php?view=notifications');
        case 'timezone':
            bizcore_save_user_timezone($userId, (string) ($_POST['time_zone'] ?? 'UTC'));
            $flash('success', 'Timezone preference saved.');
            $redirect($returnTo('index.php?view=calendar'));
        case 'resource-create':
            $resourceType = (string) ($_POST['resource_type'] ?? '');
            $resourceInput = $_POST;
            if ($resourceType === 'file') {
                throw new RuntimeException('New file uploads use Cloudflare R2. Open Storage and use the cloud upload dialog.');
            }
            $resourceId = bizcore_create_workspace_resource($userId, $resourceType, $resourceInput);
            if (in_array($resourceType, ['document', 'spreadsheet', 'note'], true)) {
                $redirect('index.php?view=documents&type=' . rawurlencode($resourceType) . '&id=' . $resourceId);
            }
            $flash('success', ucfirst($resourceType) . ' created.');
            $redirect($returnTo('index.php?view=dashboard'));
        case 'document-save':
            bizcore_save_workspace_document(
                $userId,
                (int) ($_POST['document_id'] ?? 0),
                (string) ($_POST['title'] ?? ''),
                (string) ($_POST['content'] ?? '')
            );
            $flash('success', 'Document saved.');
            $redirect($returnTo('index.php?view=documents'));
        default:
            throw new InvalidArgumentException('Unknown action.');
    }
} catch (InvalidArgumentException | RuntimeException $exception) {
    $flash('error', $exception->getMessage());
    $fallback = in_array($action, ['event-save', 'event-delete', 'shared-calendar-create', 'calendar-member-permission'], true)
        ? 'index.php?view=calendar'
        : 'index.php?view=dashboard';
    $redirect($errorReturnTo($fallback));
} catch (Throwable $exception) {
    error_log('BIZCORE API request failed for action ' . $action . ': ' . $exception->getMessage());
    $flash('error', 'The request could not be completed. Please try again.');
    $redirect($errorReturnTo('index.php?view=dashboard'));
}
