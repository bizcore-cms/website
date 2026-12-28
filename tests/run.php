<?php

declare(strict_types=1);

putenv('BIZCORE_DB_DSN=sqlite::memory:');
putenv('BIZCORE_DB_USER=');
putenv('BIZCORE_DB_PASSWORD=');
putenv('APP_ENV=test');
putenv('ADMIN_NAME=Test Administrator');
putenv('ADMIN_EMAIL=admin@example.test');
putenv('ADMIN_PASSWORD=test-only-secret');
putenv('RESEND_API_KEY=');
putenv('BIZCORE_RESEND_FROM=');
putenv('R2_ACCOUNT_ID=');
putenv('R2_ACCESS_KEY_ID=');
putenv('R2_SECRET_ACCESS_KEY=');
putenv('R2_BUCKET_NAME=');
putenv('R2_ENDPOINT=');
putenv('R2_REGION=auto');
putenv('AI_API_KEY=');
putenv('AI_API_BASE_URL=');
putenv('AI_MODEL=');
putenv('AI_USAGE_UNIT_BYTES=');
putenv('STRIPE_SECRET_KEY=');
putenv('STRIPE_PUBLISHABLE_KEY=');
putenv('STRIPE_WEBHOOK_SECRET=');

require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/onboarding.php';
require_once dirname(__DIR__) . '/lib/dashboard.php';
require_once dirname(__DIR__) . '/lib/email.php';
require_once dirname(__DIR__) . '/lib/notifications.php';
require_once dirname(__DIR__) . '/lib/workspace.php';
require_once dirname(__DIR__) . '/lib/storage.php';
require_once dirname(__DIR__) . '/lib/apps.php';
require_once dirname(__DIR__) . '/lib/assistant.php';
require_once dirname(__DIR__) . '/lib/office_exports.php';

bizcore_start_session();
$database = bizcore_database();
$checks = 0;
$failures = [];

$assert = static function (bool $condition, string $label) use (&$checks, &$failures): void {
    $checks++;
    if (!$condition) {
        $failures[] = $label;
    }
};

$expectRuntimeMessage = static function (callable $operation, string $expectedMessage) use ($assert): void {
    try {
        $operation();
        $assert(false, 'Expected exception: ' . $expectedMessage);
    } catch (RuntimeException $exception) {
        $assert(
            str_contains($exception->getMessage(), $expectedMessage),
            'Unexpected exception: ' . $exception->getMessage()
        );
    }
};

$csrfToken = bizcore_csrf_token();
$_POST['csrf_token'] = $csrfToken;
$assert(bizcore_verify_csrf(), 'The current CSRF token should validate.');
$_POST['csrf_token'] = 'invalid-token';
$assert(!bizcore_verify_csrf(), 'A mismatched CSRF token should be rejected.');
unset($_POST['csrf_token']);

$tables = $database->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
foreach ([
    'users', 'profiles', 'roles', 'permissions', 'workspaces', 'workspace_members',
    'invitations', 'plans', 'subscriptions', 'subscription_items', 'addons', 'payments',
    'notifications', 'audit_logs', 'login_attempts', 'user_preferences',
    'calendars', 'calendar_events', 'calendar_permissions', 'event_attendees',
    'event_reminders', 'event_attachments', 'files', 'folders', 'applications',
    'application_installations', 'application_requests', 'notification_preferences',
    'application_subscriptions', 'application_reviews', 'application_advertisements',
    'stripe_webhook_events', 'billing_trial_notices', 'workspace_billing_profiles',
    'workspace_projects', 'workspace_documents', 'workspace_messages',
    'storage_upload_reservations', 'storage_file_versions', 'storage_favorites',
    'storage_shares', 'storage_share_history', 'workspace_storage_addons',
    'assistant_conversations', 'assistant_messages', 'assistant_attachments', 'assistant_usage',
] as $table) {
    $assert(in_array($table, $tables, true), 'Missing foundation table: ' . $table);
}

$migrationCountBefore = (int) $database->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
bizcore_run_migrations($database);
$assert(
    (int) $database->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === $migrationCountBefore,
    'Migrations should be safe to run more than once.'
);
$planRows = $database->query('SELECT plan_key, monthly_price_minor, yearly_price_minor, assistant_allowance_mb, storage_limit_gb, seat_limit, white_label, support_level, paid_apps, trial_days FROM plans')->fetchAll(PDO::FETCH_UNIQUE);
$expectedPlans = [
    'free_trial' => [0, null, 10, 5, 0, 0, 'limited', 0, 30],
    'starter' => [999, 9999, 50, 20, 1, 0, 'limited', 1, 0],
    'standard' => [1999, 19999, 100, 50, 3, 0, '24_hour', 1, 0],
    'pro' => [2999, 29999, 150, 100, 5, 1, '24_hour', 1, 0],
    'executive' => [4999, 49999, 250, 250, 10, 1, '24_hour', 1, 0],
    'corporate_pro' => [9999, 99999, 500, 500, 25, 1, '24_hour', 1, 0],
];
foreach ($expectedPlans as $key => $expected) {
    $actual = $planRows[$key] ?? [];
    $assert(
        $actual !== [] && array_values($actual) === $expected,
        'The ' . $key . ' membership plan must use the specified price and allowances.'
    );
}
$expectedAddonPrices = [
    'seats_5' => [5, 1499, 14990],
    'seats_10' => [10, 2499, 24990],
    'seats_15' => [15, 3499, 34990],
    'seats_25' => [25, 4999, 49990],
    'assistant_10mb' => [10, 199, 1990],
    'assistant_25mb' => [25, 399, 3990],
    'assistant_50mb' => [50, 699, 6990],
    'assistant_100mb' => [100, 1299, 12990],
    'assistant_250mb' => [250, 2999, 29990],
    'storage_10gb' => [10, 199, 1990],
    'storage_25gb' => [25, 399, 3990],
    'storage_50gb' => [50, 699, 6990],
    'storage_100gb' => [100, 1299, 12990],
    'storage_250gb' => [250, 2999, 29990],
];
$addonRows = $database->query('SELECT addon_key, allowance_amount, monthly_price_minor, yearly_price_minor FROM addons')->fetchAll(PDO::FETCH_UNIQUE);
foreach ($expectedAddonPrices as $key => $expected) {
    $actual = $addonRows[$key] ?? [];
    $assert($actual !== [] && array_values($actual) === $expected, 'The ' . $key . ' add-on must use the specified price and allowance.');
}
$demoPrices = $database->query('SELECT app_key, price_minor FROM applications WHERE app_key IN ("taskflow", "invoicepro", "clienthub", "campaignpro", "teamconnect", "analytics360")')->fetchAll(PDO::FETCH_KEY_PAIR);
$expectedDemoPrices = ['taskflow' => 0, 'invoicepro' => 499, 'clienthub' => 999, 'campaignpro' => 1299, 'teamconnect' => 1499, 'analytics360' => 1999];
ksort($demoPrices);
ksort($expectedDemoPrices);
$assert(
    $demoPrices === $expectedDemoPrices,
    'The six AppZone demo applications must use the requested monthly prices.'
);

$first = bizcore_register_user('Alex', 'Host', 'alex@example.test', 'correct-horse-1');
$second = bizcore_register_user('Taylor', 'Member', 'taylor@example.test', 'correct-horse-2');
$assert(strlen($first['username']) === 10, 'Generated usernames must be 10 characters.');
$assert($first['username'] !== $second['username'], 'Generated usernames must be unique.');
$assert(
    preg_match('/^(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])[A-Za-z0-9]{10}$/', $first['username']) === 1,
    'Generated usernames must contain upper, lower, and numeric characters.'
);

$userStatement = $database->prepare('SELECT * FROM users WHERE id = ?');
$userStatement->execute([$first['id']]);
$firstUser = $userStatement->fetch();
$assert($firstUser !== false && empty($firstUser['email_verified_at']), 'New registrations must require email verification.');

$expectRuntimeMessage(
    static fn() => bizcore_login('alex@example.test', 'correct-horse-1'),
    'verify your email'
);
$assert(bizcore_verify_email($first['token']), 'A valid verification token should verify the account.');
$assert(!bizcore_verify_email($first['token']), 'A verification token can only be used once.');
$signedIn = bizcore_login('alex@example.test', 'correct-horse-1');
$assert((int) $signedIn['id'] === (int) $first['id'], 'A verified user should sign in by email.');
$signedInByUsername = bizcore_login($first['username'], 'correct-horse-1');
$assert((int) $signedInByUsername['id'] === (int) $first['id'], 'A verified user should sign in by username.');

$workspaceId = (int) $signedIn['active_workspace_id'];
$onboardingValues = [
    'company_name' => 'Alex Company',
    'company_address' => '',
    'company_phone' => '',
    'company_email' => 'company@example.test',
    'company_website' => '',
    'social_media' => '',
    'first_name' => 'Alex',
    'last_name' => 'Host',
    'personal_email' => 'alex@example.test',
    'mobile_phone' => '555-0100',
];
bizcore_save_onboarding_profile($signedIn, $onboardingValues, null);
$assert(bizcore_onboarding_is_complete($signedIn), 'A verified user should be able to complete onboarding.');
$assert(
    $database->query('SELECT company_name FROM profiles WHERE user_id = ' . (int) $first['id'])->fetchColumn() === 'Alex Company',
    'Completed onboarding should be stored in the canonical profiles table.'
);
$assert(
    bizcore_user_has_permission((int) $first['id'], 'team.invite', $workspaceId),
    'A Host should have permission to invite workspace members.'
);
$assert(
    !bizcore_user_has_permission((int) $first['id'], 'admin.access'),
    'A Host must not have administrator access.'
);
bizcore_assign_role($database, (int) $second['id'], 'team_member', $workspaceId, gmdate('Y-m-d H:i:s'));
$assert(
    !bizcore_user_has_permission((int) $second['id'], 'billing.manage', $workspaceId),
    'A Team Member must not manage the Host workspace billing.'
);
$assert(
    !bizcore_user_has_permission((int) $second['id'], 'team.invite', $workspaceId),
    'A Team Member must not invite members to the Host workspace.'
);
// The dashboard/calendar integration checks use a verified Host and one active Team Member.
$secondUserId = (int) $second['id'];
$database->prepare('DELETE FROM workspace_members WHERE user_id = ?')->execute([$secondUserId]);
$database->prepare(
    'INSERT INTO workspace_members (workspace_id, user_id, role, permissions, joined_at, invited_at)
     VALUES (?, ?, "team_member", "{}", ?, ?)'
)->execute([$workspaceId, $secondUserId, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$database->prepare('UPDATE users SET active_workspace_id = ? WHERE id = ?')->execute([$workspaceId, $secondUserId]);
$allFeatures = ['storage' => true, 'calendar' => true, 'apps' => true, 'documents' => true, 'collaboration' => true];
bizcore_workspace_update_member_permissions((int) $first['id'], $secondUserId, [
    'storage' => false, 'calendar' => true, 'apps' => true, 'documents' => true, 'collaboration' => true,
]);
$assert(
    !bizcore_workspace_feature_allowed($secondUserId, $workspaceId, 'storage')
        && bizcore_workspace_feature_allowed($secondUserId, $workspaceId, 'calendar'),
    'A Host may revoke one workspace feature without revoking unrelated features.'
);
$expectRuntimeMessage(
    static fn() => bizcore_create_workspace_resource($secondUserId, 'folder', ['name' => 'Blocked folder']),
    'disabled'
);
bizcore_workspace_update_member_permissions((int) $first['id'], $secondUserId, $allFeatures);
$sharedCalendarId = bizcore_calendar_create_shared((int) $first['id'], 'Project Team', 'view');
$assert(
    bizcore_calendar_can_edit((int) $first['id'], $sharedCalendarId)
        && !bizcore_calendar_can_edit($secondUserId, $sharedCalendarId),
    'Shared calendar access should follow the Host-selected member permission.'
);

$nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$eventStart = $nowUtc->modify('+10 days')->setTime(10, 0);
$eventPayload = [
    'calendar_id' => $sharedCalendarId,
    'title' => 'Recurring planning session',
    'description' => 'Review the next milestones.',
    'starts_at' => $eventStart->format('Y-m-d\TH:i'),
    'ends_at' => $eventStart->modify('+1 hour')->format('Y-m-d\TH:i'),
    'recurrence_rule' => 'weekly',
    'recurrence_until' => $eventStart->modify('+15 days')->format('Y-m-d'),
    'reminder_minutes' => '0',
    'color' => '#397CC5',
    'visibility' => 'default',
    'attendees' => '',
];
$recurringEventId = bizcore_save_calendar_event((int) $first['id'], $eventPayload);
$recurrences = bizcore_calendar_events(
    $secondUserId,
    $eventStart->modify('-1 day')->format('Y-m-d H:i:s'),
    $eventStart->modify('+22 days')->format('Y-m-d H:i:s'),
    $sharedCalendarId
);
$assert(
    count(array_filter($recurrences, static fn(array $event): bool => (int) $event['id'] === $recurringEventId)) === 3,
    'Weekly recurring events should expand into each occurrence inside the requested range.'
);
$assert(
    bizcore_calendar_event_visible($secondUserId, $recurringEventId),
    'Team members with view access should see non-private shared calendar events.'
);
$updatedEventPayload = $eventPayload;
$updatedEventPayload['event_id'] = $recurringEventId;
$updatedEventPayload['title'] = 'Updated recurring planning session';
bizcore_save_calendar_event((int) $first['id'], $updatedEventPayload);
$assert(
    bizcore_calendar_get_event((int) $first['id'], $recurringEventId)['title'] === 'Updated recurring planning session',
    'Calendar event updates should persist edited details.'
);

$privatePayload = $eventPayload;
$privatePayload['title'] = 'Private planning notes';
$privatePayload['recurrence_rule'] = 'none';
$privatePayload['recurrence_until'] = '';
$privatePayload['visibility'] = 'private';
$privatePayload['starts_at'] = $nowUtc->modify('+2 days')->setTime(12, 0)->format('Y-m-d\TH:i');
$privatePayload['ends_at'] = $nowUtc->modify('+2 days')->setTime(13, 0)->format('Y-m-d\TH:i');
$privateEventId = bizcore_save_calendar_event((int) $first['id'], $privatePayload);
$assert(
    !bizcore_calendar_event_visible($secondUserId, $privateEventId)
        && bizcore_calendar_get_event($secondUserId, $privateEventId) === null,
    'Private event details must not be visible to another calendar member.'
);

$invitePayload = $privatePayload;
$invitePayload['title'] = 'Private event for invitee';
$invitePayload['attendees'] = 'taylor@example.test';
$invitedPrivateEventId = bizcore_save_calendar_event((int) $first['id'], $invitePayload);
$assert(
    bizcore_calendar_event_visible($secondUserId, $invitedPrivateEventId),
    'An invited attendee may see a private event while unrelated members may not.'
);
$assert(
    (int) $database->query('SELECT COUNT(*) FROM notifications WHERE user_id = ' . $secondUserId . ' AND notification_key = "calendar"')->fetchColumn() >= 1,
    'Calendar invitations should create in-app notifications for registered attendees.'
);

bizcore_calendar_set_member_permission((int) $first['id'], $sharedCalendarId, $secondUserId, 'edit');
$assert(bizcore_calendar_can_edit($secondUserId, $sharedCalendarId), 'The Host can grant a Team Member event editing permission.');
bizcore_calendar_set_member_permission((int) $first['id'], $sharedCalendarId, $secondUserId, 'none');
$assert(!bizcore_calendar_event_visible($secondUserId, $recurringEventId), 'Removing calendar access must immediately hide its events.');
bizcore_delete_calendar_event((int) $first['id'], $recurringEventId);
$assert(bizcore_calendar_get_event((int) $first['id'], $recurringEventId) === null, 'Calendar event deletion should remove the event and its recurring series.');

$fileId = bizcore_create_workspace_resource((int) $first['id'], 'file', [
    'name' => 'Actual report.pdf',
    'mime_type' => 'application/pdf',
    'size_bytes' => 2048,
    'storage_path' => str_repeat('a', 32),
]);
$folderId = bizcore_create_workspace_resource((int) $first['id'], 'folder', ['name' => 'Reports']);
$documentId = bizcore_create_workspace_resource((int) $first['id'], 'note', ['name' => 'Planning notes']);
bizcore_save_workspace_document((int) $first['id'], $documentId, 'Planning notes', 'Saved note content.');
$dashboardData = bizcore_dashboard_data($signedIn);
$assert($fileId > 0 && $folderId > 0, 'Workspace files and folders should be persisted as real records.');
$shareId = bizcore_storage_share(
    (int) $first['id'],
    $fileId,
    'taylor@example.test',
    'download',
    null
);
$assert($shareId > 0, 'Workspace file sharing should persist a recipient and permission.');
$assert(
    (int) bizcore_storage_authorize_file($secondUserId, $fileId, 'download')['id'] === $fileId,
    'A Team Member with download access should be authorized to download a shared file.'
);
$expectRuntimeMessage(
    static fn() => bizcore_storage_authorize_file($secondUserId, $fileId, 'view'),
    'You do not have permission'
);
$firstDrive = bizcore_storage_drives((int) $first['id'])[0];
$parentFolderId = bizcore_storage_create_folder((int) $first['id'], (int) $firstDrive['id'], null, 'Shared parent');
$childFolderId = bizcore_storage_create_folder((int) $first['id'], (int) $firstDrive['id'], $parentFolderId, 'Shared child');
$database->prepare('UPDATE files SET folder_id = ? WHERE id = ?')->execute([$childFolderId, $fileId]);
bizcore_storage_share_folder((int) $first['id'], $parentFolderId, 'taylor@example.test', 'edit', null);
$sharedFile = bizcore_storage_file($fileId);
$assert(
    $sharedFile !== null
        && bizcore_storage_permission_for_file($secondUserId, $sharedFile) === 'edit'
        && bizcore_storage_folder_permission($secondUserId, $childFolderId) === 'edit'
        && (int) bizcore_storage_authorize_file($secondUserId, $fileId, 'edit')['id'] === $fileId,
    'The strongest active folder permission should override a weaker direct file share and inherit through nested folders.'
);
$assert(
    ($dashboardData['files'][0]['storage_path'] ?? null) === str_repeat('a', 32),
    'Dashboard file rows should include the private storage key needed for authorized downloads.'
);
$assert($dashboardData['file_count'] === 1 && $dashboardData['storage_bytes'] === 2048, 'Dashboard file statistics should reflect persisted file records and byte sizes.');
$storageQuota = bizcore_storage_quota_snapshot($workspaceId);
$assert(
    $storageQuota['total_bytes'] === 5 * 1024 * 1024 * 1024
        && $storageQuota['used_bytes'] >= 2048
        && $storageQuota['available_bytes'] < $storageQuota['total_bytes'],
    'Storage usage should honor the configured workspace plan allowance and persisted file sizes.'
);
$secondDriveId = bizcore_storage_create_drive((int) $first['id']);
$secondDrive = bizcore_storage_drive((int) $first['id'], $secondDriveId);
$assert(
    $secondDrive['drive_name'] === 'USD-' . $first['username'] . '-002',
    'Additional user drives should use the next permanent sequence number.'
);
$database->prepare('UPDATE storage_drives SET deleted_at = ? WHERE id = ?')
    ->execute([gmdate('Y-m-d H:i:s'), $secondDriveId]);
$thirdDriveId = bizcore_storage_create_drive((int) $first['id']);
$thirdDrive = bizcore_storage_drive((int) $first['id'], $thirdDriveId);
$assert(
    $thirdDrive['drive_name'] === 'USD-' . $first['username'] . '-003',
    'Deleted drive numbers must never be reused.'
);
$assert(!bizcore_r2_is_configured(), 'R2 must remain explicitly unavailable when private credentials are unset.');
$expectRuntimeMessage(
    static fn() => bizcore_storage_prepare_upload((int) $first['id'], $thirdDriveId, null, 'test.txt', 10),
    'Cloudflare R2 is not configured'
);
$expectRuntimeMessage(
    static fn() => bizcore_storage_store_user_asset((int) $first['id'], 'profile-images/image.jpg', 'image', 'image/jpeg'),
    'Cloudflare R2 is not configured'
);
$assert($dashboardData['event_count'] >= 1 && $dashboardData['is_host'], 'Dashboard events and Host status should come from workspace data and permissions.');
$assert($dashboardData['app_count'] === 4, 'Dashboard installed application count should use application installation rows.');

$assert(
    bizcore_r2_user_prefix((string) $first['username']) === 'users/' . $first['username'] . '/'
        && bizcore_r2_user_asset_key((int) $first['id'], 'assistant-attachments/0123456789abcdef') ===
            'users/' . $first['username'] . '/assistant-attachments/0123456789abcdef'
        && str_starts_with(
            bizcore_storage_new_object_key(bizcore_storage_drive((int) $first['id'], (int) $firstDrive['id']), null, 'txt'),
            'users/' . $first['username'] . '/drives/'
        ),
    'User file and drive namespaces should always be rooted under users/ in R2.'
);
$applicationCatalog = bizcore_apps_catalog((int) $first['id']);
$assert(count($applicationCatalog) === 10, 'The application catalog should include the mandatory tools and six demo apps.');
$marketplacePrefix = $database->prepare('SELECT r2_prefix FROM applications WHERE app_key = ?');
$marketplacePrefix->execute(['wordbase']);
$defaultAppPrefix = $marketplacePrefix->fetchColumn();
$marketplacePrefix->execute(['taskflow']);
$marketplaceAppPrefix = $marketplacePrefix->fetchColumn();
$assert(
    $defaultAppPrefix === null
        && $marketplaceAppPrefix === 'apps/taskflow/'
        && bizcore_storage_marketplace_app_prefix('taskflow') === 'apps/taskflow/'
        && bizcore_storage_marketplace_app_key('taskflow', 'releases/v1.0.0/package.zip')
            === 'apps/taskflow/releases/v1.0.0/package.zip',
    'Only AppZone marketplace listings should receive apps/ R2 namespaces and asset keys.'
);
$expectRuntimeMessage(
    static fn() => bizcore_storage_marketplace_app_prefix('wordbase'),
    'Only active AppZone marketplace'
);
try {
    bizcore_storage_marketplace_app_key('taskflow', '../outside.zip');
    $assert(false, 'AppZone asset paths must not escape their apps/ namespace.');
} catch (InvalidArgumentException $exception) {
    $assert(str_contains($exception->getMessage(), 'safe file and folder names'), 'Unsafe marketplace asset paths should fail validation.');
}
$expectRuntimeMessage(
    static fn() => bizcore_apps_uninstall((int) $first['id'], 'notes'),
    'Mandatory BIZCORE applications cannot be uninstalled'
);
$assert(
    bizcore_apps_install($secondUserId, 'taskflow') === 'installed',
    'Team Members may install eligible free AppZone applications.'
);
$assert(
    bizcore_apps_install($secondUserId, 'invoicepro') === 'requested',
    'Team Members should request paid applications instead of being charged.'
);
$hostApplicationNotice = $database->prepare(
    'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = "Application purchase request"'
);
$hostApplicationNotice->execute([(int) $first['id']]);
$assert((int) $hostApplicationNotice->fetchColumn() === 1, 'Hosts should be notified when a Team Member requests an application.');
$assert(count(bizcore_apps_pending_requests((int) $first['id'])) === 1, 'Hosts should see Team Member application requests.');
$paidRequest = bizcore_apps_pending_requests((int) $first['id'])[0];
$expectRuntimeMessage(
    static fn() => bizcore_apps_review_request((int) $first['id'], (int) $paidRequest['id'], 'approve'),
    'Stripe confirms'
);
$assert(
    bizcore_apps_pending_requests((int) $first['id'])[0]['request_message'] === 'Dear Alex,'
        . "\n\nTaylor Member is requesting for you to take a look at InvoicePro.",
    'The paid app request should address the Host by first name and identify the requester and listing.'
);
bizcore_apps_review_request((int) $first['id'], (int) $paidRequest['id'], 'reject');
$memberApplicationNotice = $database->prepare(
    'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = "Application request declined"'
);
$memberApplicationNotice->execute([$secondUserId]);
$assert((int) $memberApplicationNotice->fetchColumn() === 1, 'Team Members should be notified when a paid app request is rejected.');
$expectRuntimeMessage(
    static fn() => bizcore_apps_review_request((int) $first['id'], (int) $paidRequest['id'], 'reject'),
    'no longer pending'
);
$assert(
    bizcore_apps_require_installed($secondUserId, 'taskflow')['app_key'] === 'taskflow',
    'A free app installed by a Team Member should be available in the active workspace.'
);
$expectRuntimeMessage(
    static fn() => bizcore_apps_install((int) $first['id'], 'invoicepro'),
    'must be purchased'
);
$assert(bizcore_apps_install((int) $first['id'], 'taskflow') === 'installed', 'Hosts should be able to install eligible free applications.');
bizcore_apps_uninstall((int) $first['id'], 'taskflow');
$assert(
    !in_array('taskflow', array_column(bizcore_apps_catalog((int) $first['id']), 'app_key', 'installation_id'), true),
    'Hosts should be able to uninstall optional applications.'
);
bizcore_apps_save_settings((int) $first['id'], 'wordbase', '{"page_size":"A4"}');
$wordbase = array_values(array_filter(
    bizcore_apps_catalog((int) $first['id']),
    static fn(array $application): bool => $application['app_key'] === 'wordbase'
))[0];
$assert(
    json_decode((string) $wordbase['settings_json'], true)['page_size'] === 'A4',
    'Application settings should persist as workspace-scoped JSON.'
);

$noteId = bizcore_apps_create_document((int) $first['id'], 'note', 'Launch notes');
bizcore_apps_save_document(
    (int) $first['id'],
    $noteId,
    'Launch notes',
    '<h2>Plan</h2><p>Keep this <strong>private</strong>.<img src="x" onerror="alert(1)"></p>',
    'html',
    'Operations',
    true
);
$note = bizcore_apps_document((int) $first['id'], $noteId);
$assert(
    $note['content_format'] === 'html'
        && str_contains($note['content'], '<strong>private</strong>')
        && !str_contains($note['content'], 'onerror')
        && $note['category'] === 'Operations'
        && (bool) $note['is_favorite'],
    'Notes should persist rich content, categories, and favorites while removing unsafe HTML attributes.'
);
$assert(
    count(bizcore_apps_documents((int) $first['id'], 'note', 'Operations')) === 1,
    'Notes should be searchable by category.'
);
$expectRuntimeMessage(
    static fn() => bizcore_apps_document($secondUserId, $noteId),
    'That document is unavailable'
);
$spreadsheetId = bizcore_apps_create_document((int) $first['id'], 'spreadsheet', 'Quarterly plan');
$workbookJson = '{"sheets":[{"name":"Q1","cells":{"A1":"Revenue","A2":"120","A3":"=SUM(A2:A2)"},"styles":{}}]}';
bizcore_apps_save_document((int) $first['id'], $spreadsheetId, 'Quarterly plan', $workbookJson, 'json');
$spreadsheet = bizcore_apps_document((int) $first['id'], $spreadsheetId);
$xlsx = bizcore_office_export_xlsx(json_decode((string) $spreadsheet['content'], true, 32, JSON_THROW_ON_ERROR));
$docx = bizcore_office_export_docx('Launch notes', (string) $note['content']);
$assert(
    str_starts_with($xlsx, "PK\x03\x04") && str_starts_with($docx, "PK\x03\x04"),
    'Spreadsheet and Wordbase exports should be valid ZIP-based Office packages.'
);
try {
    bizcore_apps_decode_workbook('{invalid');
    $assert(false, 'Malformed legacy workbook content must fail explicitly.');
} catch (InvalidArgumentException $exception) {
    $assert($exception->getMessage() === 'Spreadsheet data is invalid.', 'Malformed workbook exports should return a clear validation error.');
}

$conversationId = bizcore_assistant_create_conversation((int) $first['id']);
$providerInput = [];
$sent = bizcore_assistant_send(
    (int) $first['id'],
    $conversationId,
    'Summarize my notes.',
    [],
    ['notes'],
    static function (array $messages) use (&$providerInput): array {
        $providerInput = $messages;
        return [
            'content' => 'The notes contain a launch plan.',
            'input_tokens' => 42,
            'output_tokens' => 9,
            'provider_cost' => 0.000123,
        ];
    }
);
$assistantHistory = bizcore_assistant_messages((int) $first['id'], $conversationId);
$usageSnapshot = bizcore_assistant_usage_snapshot((int) $first['id']);
$assert(
    count($assistantHistory) === 2
        && $assistantHistory[1]['content'] === 'The notes contain a launch plan.'
        && str_contains($providerInput[0]['content'], 'Launch notes'),
    'Assistant conversations should persist real provider responses and only include user-authorized read-only note context.'
);
bizcore_assistant_feedback((int) $first['id'], (int) $assistantHistory[1]['id'], 1);
bizcore_assistant_feedback((int) $first['id'], (int) $assistantHistory[1]['id'], 1);
$expectRuntimeMessage(
    static fn() => bizcore_assistant_feedback($secondUserId, (int) $assistantHistory[1]['id'], 1),
    'That assistant response is unavailable'
);
$assert(
    $usageSnapshot['used_bytes'] > 0
        && $usageSnapshot['history'][0]['input_tokens'] === 42
        && (float) $usageSnapshot['history'][0]['provider_cost'] === 0.000123,
    'Assistant metering should track payload bytes separately from provider tokens and reported cost.'
);
$privateAttachmentDirectory = dirname(__DIR__) . '/private/assistant-attachments';
if (!is_dir($privateAttachmentDirectory)) {
    mkdir($privateAttachmentDirectory, 0700, true);
}
$attachmentStoredName = bin2hex(random_bytes(16));
$attachmentPath = $privateAttachmentDirectory . '/' . $attachmentStoredName;
file_put_contents($attachmentPath, 'private assistant attachment');
$database->prepare(
    'INSERT INTO assistant_attachments
        (message_id, user_id, stored_name, original_name, mime_type, size_bytes, extracted_text, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    (int) $assistantHistory[0]['id'],
    (int) $first['id'],
    $attachmentStoredName,
    'private.txt',
    'text/plain',
    28,
    'private assistant attachment',
    gmdate('Y-m-d H:i:s'),
]);
$attachmentId = (int) $database->lastInsertId();
$assert(
    bizcore_assistant_attachment_path((int) $first['id'], $attachmentId)[1] === $attachmentPath,
    'The conversation owner should be able to access their private attachment.'
);
$expectRuntimeMessage(
    static fn() => bizcore_assistant_attachment_path($secondUserId, $attachmentId),
    'That attachment is unavailable'
);
$followupProviderInput = [];
bizcore_assistant_send(
    (int) $first['id'],
    $conversationId,
    'Continue the summary.',
    [],
    [],
    static function (array $messages) use (&$followupProviderInput): array {
        $followupProviderInput = $messages;
        return ['content' => 'The attachment is included in chat history.'];
    }
);
$assert(
    str_contains(json_encode($followupProviderInput, JSON_THROW_ON_ERROR), 'private assistant attachment'),
    'Previously attached text should remain available in the authorized conversation history.'
);
$expectRuntimeMessage(
    static fn() => bizcore_assistant_messages($secondUserId, $conversationId),
    'That conversation is unavailable'
);
$usageBeforeProviderError = bizcore_assistant_usage_snapshot((int) $first['id'])['used_bytes'];
try {
    bizcore_assistant_send(
        (int) $first['id'],
        $conversationId,
        'Try again.',
        [],
        [],
        static function (): array {
            throw new RuntimeException('provider unavailable');
        }
    );
    $assert(false, 'Provider errors must not be presented as assistant responses.');
} catch (RuntimeException $exception) {
    $assert($exception->getMessage() === 'provider unavailable', 'Provider failures should remain explicit for retry.');
}
$assert(
    bizcore_assistant_usage_snapshot((int) $first['id'])['used_bytes'] === $usageBeforeProviderError,
    'Failed provider calls must release reserved platform allowance.'
);
$expectRuntimeMessage(
    static fn() => bizcore_assistant_provider_response([['role' => 'user', 'content' => 'hello']]),
    'BIZCORE Assistant is not configured'
);
putenv('AI_API_KEY=test-key');
putenv('AI_API_BASE_URL=http://provider.example/v1');
putenv('AI_MODEL=test-model');
$assert(!bizcore_assistant_config()['configured'], 'Remote AI providers must use HTTPS to protect server-side credentials.');
putenv('AI_API_KEY=');
putenv('AI_API_BASE_URL=');
putenv('AI_MODEL=');
putenv('AI_USAGE_UNIT_BYTES=1');
$expectRuntimeMessage(
    static fn() => bizcore_assistant_send(
        (int) $first['id'],
        $conversationId,
        'This request must exceed the remaining allowance.',
        [],
        [],
        static fn(): array => ['content' => 'Not called']
    ),
    'monthly BIZCORE Assistant allowance'
);
putenv('AI_USAGE_UNIT_BYTES=');
bizcore_assistant_delete_conversation((int) $first['id'], $conversationId);
$assert(!is_file($attachmentPath), 'Deleting a conversation should remove its private attachment file.');

$reminderStart = $nowUtc->modify('+50 minutes');
$reminderPayload = [
    'calendar_id' => $sharedCalendarId,
    'title' => 'Reminder test event',
    'starts_at' => $reminderStart->format('Y-m-d\TH:i'),
    'ends_at' => $reminderStart->modify('+30 minutes')->format('Y-m-d\TH:i'),
    'recurrence_rule' => 'none',
    'recurrence_until' => '',
    'reminder_minutes' => '60',
    'color' => '#397CC5',
    'visibility' => 'default',
    'attendees' => '',
];
$reminderEventId = bizcore_save_calendar_event((int) $first['id'], $reminderPayload);
$assert(bizcore_process_due_calendar_reminders() >= 1, 'Due calendar reminders should be added to notification history.');
$assert(
    (int) $database->query('SELECT COUNT(*) FROM event_reminders WHERE event_id = ' . $reminderEventId . ' AND sent_at IS NOT NULL')->fetchColumn() === 1,
    'Processed event reminders should be marked as sent.'
);

$notificationCount = bizcore_unread_notification_count((int) $first['id']);
bizcore_create_notification((int) $first['id'], 'workspace', 'Workspace update', 'Saved workspace update.');
$assert(
    bizcore_unread_notification_count((int) $first['id']) === $notificationCount + 1,
    'Unread notification counts should track inserted notifications.'
);
$lastNotificationId = (int) $database->lastInsertId();
bizcore_mark_notification_read((int) $first['id'], $lastNotificationId);
$assert(
    bizcore_unread_notification_count((int) $first['id']) === $notificationCount,
    'Marking a notification read should decrement the unread count.'
);
bizcore_save_notification_preferences((int) $first['id'], ['in_app' => ['calendar' => '1'], 'email' => []]);
bizcore_create_notification((int) $first['id'], 'workspace', 'Disabled category', 'This should not be stored.');
$assert(
    (int) $database->query('SELECT COUNT(*) FROM notifications WHERE user_id = ' . (int) $first['id'] . ' AND title = "Disabled category"')->fetchColumn() === 0,
    'Disabled in-app notification categories should not produce notifications.'
);
$assert(bizcore_resend_configuration_warning() !== null, 'Unconfigured Resend must produce a clear configuration warning.');
$standardPlanId = (int) $database->query('SELECT id FROM plans WHERE plan_key = "standard"')->fetchColumn();
$database->prepare('UPDATE workspaces SET plan = "standard", trial_ends_at = NULL WHERE id = ?')->execute([$workspaceId]);
$database->prepare(
    'INSERT INTO subscriptions (workspace_id, plan_id, status, provider, starts_at, created_at, updated_at)
     VALUES (?, ?, "active", "test", ?, ?, ?)'
)->execute([$workspaceId, $standardPlanId, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$standardSnapshot = bizcore_billing_snapshot($workspaceId);
$assert(
    $standardSnapshot['plan_key'] === 'standard'
        && $standardSnapshot['team_member_seat_limit'] === 2
        && $standardSnapshot['seat_total_limit'] === 3
        && $standardSnapshot['paid_apps'],
    'Membership snapshots should honor the active plan and count the Host within its seat allowance.'
);
$externalInvitation = bizcore_invite_workspace_member((int) $first['id'], 'new-member@example.test');
$invitationQuery = [];
parse_str((string) parse_url($externalInvitation['url'], PHP_URL_QUERY), $invitationQuery);
$reservedTeamData = bizcore_workspace_team_data((int) $first['id']);
$assert(
    $reservedTeamData['occupied_seats'] === 3
        && $reservedTeamData['team_member_seats_remaining'] === 0,
    'Pending invitations should reserve team seats and appear in Host seat-usage totals.'
);
$newMember = bizcore_register_user('Morgan', 'New', 'new-member@example.test', 'correct-horse-3');
$newMemberUserId = (int) $newMember['id'];
$assert(
    !$externalInvitation['email_sent']
        && bizcore_workspace_invitation_preview($newMemberUserId, (string) ($invitationQuery['token'] ?? '')) !== null,
    'Workspace invitations should persist and remain clearly unsent when Resend is not configured.'
);
$acceptedWorkspaceId = bizcore_accept_workspace_invitation($newMemberUserId, (string) $invitationQuery['token']);
$assert(
    $acceptedWorkspaceId === $workspaceId
        && (int) bizcore_database()->query('SELECT active_workspace_id FROM users WHERE id = ' . $newMemberUserId)->fetchColumn() === $workspaceId,
    'Accepting a team invitation should join and activate the invited workspace.'
);
$purchasedRequestId = bizcore_apps_request($secondUserId, 'invoicepro');
$applicationId = (int) $database->query('SELECT id FROM applications WHERE app_key = "invoicepro"')->fetchColumn();
$purchaseEvent = [
    'id' => 'evt_bizcore_app_purchase_test',
    'type' => 'checkout.session.completed',
    'data' => ['object' => [
        'id' => 'cs_test_invoicepro',
        'mode' => 'subscription',
        'payment_status' => 'paid',
        'subscription' => 'sub_test_invoicepro',
        'customer' => 'cus_test_workspace',
        'current_period_end' => time() + 30 * 86400,
        'amount_total' => 499,
        'currency' => 'usd',
        'metadata' => [
            'workspace_id' => (string) $workspaceId,
            'initiated_by' => (string) $first['id'],
            'purchase_type' => 'app',
            'billing_interval' => 'month',
            'app_key' => 'invoicepro',
            'application_id' => (string) $applicationId,
            'request_id' => (string) $purchasedRequestId,
        ],
    ]],
];
bizcore_billing_handle_stripe_event($purchaseEvent);
bizcore_billing_handle_stripe_event($purchaseEvent);
$purchaseRequestState = $database->prepare('SELECT status FROM application_requests WHERE id = ?');
$purchaseRequestState->execute([$purchasedRequestId]);
$assert(
    $purchaseRequestState->fetchColumn() === 'approved'
        && bizcore_apps_require_installed((int) $first['id'], 'invoicepro')['app_key'] === 'invoicepro'
        && (int) $database->query('SELECT COUNT(*) FROM application_subscriptions WHERE workspace_id = ' . $workspaceId . ' AND application_id = ' . $applicationId . ' AND status = "active"')->fetchColumn() === 1,
    'A paid Stripe webhook should install the app, approve the member request, and create one active workspace subscription.'
);
$assert(
    (int) $database->query('SELECT COUNT(*) FROM notifications WHERE user_id = ' . $secondUserId . ' AND title = "App request purchased"')->fetchColumn() === 1,
    'A repeated paid checkout webhook should notify the requesting Team Member only once.'
);
$assert(
    bizcore_calendar_permission($newMemberUserId, $sharedCalendarId) === 'view'
        && count(bizcore_user_workspaces($newMemberUserId)) === 2,
    'Accepted team members should inherit shared calendar access while retaining their individual workspace.'
);
$trialWorkspaceStatement = $database->prepare(
    'INSERT INTO workspaces (name, owner_user_id, plan, trial_ends_at, created_at)
     VALUES (?, ?, "free_trial", ?, ?)'
);
$trialWorkspaceStatement->execute([
    'Expired Trial Test',
    $newMemberUserId,
    gmdate('Y-m-d H:i:s', time() - 86400),
    gmdate('Y-m-d H:i:s'),
]);
$expiredWorkspaceId = (int) $database->lastInsertId();
$assert(
    bizcore_billing_process_expired_trials() === 1
        && bizcore_billing_process_expired_trials() === 0
        && (int) $database->query('SELECT COUNT(*) FROM notifications WHERE user_id = ' . $newMemberUserId . ' AND title = "Your Free Trial has ended"')->fetchColumn() === 1,
    'Expired trials should notify the workspace owner once without deleting workspace data.'
);
$testWebhookEvent = [
    'id' => 'evt_bizcore_idempotency_test',
    'type' => 'test.event',
    'data' => ['object' => []],
];
bizcore_billing_handle_stripe_event($testWebhookEvent);
bizcore_billing_handle_stripe_event($testWebhookEvent);
$webhookRow = $database->prepare('SELECT processing_status FROM stripe_webhook_events WHERE event_id = ?');
$webhookRow->execute([$testWebhookEvent['id']]);
$assert(
    $webhookRow->fetchColumn() === 'processed'
        && (int) $database->query('SELECT COUNT(*) FROM stripe_webhook_events WHERE event_id = "evt_bizcore_idempotency_test"')->fetchColumn() === 1,
    'Repeated Stripe webhook event IDs should be processed idempotently.'
);
$signingSecret = 'whsec_bizcore_test_only_secret';
putenv('STRIPE_WEBHOOK_SECRET=' . $signingSecret);
$signedPayload = json_encode([
    'id' => 'evt_signed_test',
    'object' => 'event',
    'api_version' => '2024-06-20',
    'created' => time(),
    'data' => ['object' => []],
    'livemode' => false,
    'pending_webhooks' => 1,
    'request' => null,
    'type' => 'test.event',
], JSON_THROW_ON_ERROR);
$signatureTimestamp = time();
$signatureDigest = hash_hmac('sha256', $signatureTimestamp . '.' . $signedPayload, $signingSecret);
$signedEvent = bizcore_billing_verify_webhook(
    $signedPayload,
    't=' . $signatureTimestamp . ',v1=' . $signatureDigest
);
$assert(($signedEvent['id'] ?? '') === 'evt_signed_test', 'Stripe webhook verification should accept a valid test signature.');
try {
    bizcore_billing_verify_webhook(
        $signedPayload . ' ',
        't=' . $signatureTimestamp . ',v1=' . $signatureDigest
    );
    $assert(false, 'Stripe webhook verification should reject a payload whose signature does not match.');
} catch (InvalidArgumentException) {
    $assert(true, 'Stripe webhook verification should reject a payload whose signature does not match.');
}
putenv('STRIPE_WEBHOOK_SECRET=');
$assert(
    !bizcore_send_email_template('notification', 'alex@example.test', ['title' => 'Test', 'body' => 'No delivery']),
    'Unconfigured Resend must not report email delivery as successful.'
);
$expectRuntimeMessage(
    static fn() => bizcore_calendar_create_shared($secondUserId, 'Unauthorized calendar', 'edit'),
    'permission'
);

$verifiedAdmin = bizcore_login('admin@example.test', 'test-only-secret');
$assert((int) $verifiedAdmin['id'] === 0 && $verifiedAdmin['primary_role'] === 'admin', 'The configured administrator should use the regular login form.');

$_SERVER['REMOTE_ADDR'] = '203.0.113.17';
for ($attempt = 0; $attempt < 5; $attempt++) {
    $expectRuntimeMessage(
        static fn() => bizcore_login('rate-limit@example.test', 'invalid-password'),
        'incorrect'
    );
}
$expectRuntimeMessage(
    static fn() => bizcore_login('rate-limit@example.test', 'invalid-password'),
    'Too many unsuccessful'
);

$database->prepare('UPDATE user_preferences SET appearance = ?, updated_at = ? WHERE user_id = ?')
    ->execute(['dark', gmdate('Y-m-d H:i:s'), (int) $first['id']]);
$assert(
    $database->query('SELECT appearance FROM user_preferences WHERE user_id = ' . (int) $first['id'])->fetchColumn() === 'dark',
    'Account appearance preference should persist.'
);

$legacyDatabase = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$legacyDatabase->exec('PRAGMA foreign_keys = ON');
bizcore_initialize_database($legacyDatabase);
$legacyNow = gmdate('Y-m-d H:i:s');
$legacyDatabase->prepare(
    'INSERT INTO users (first_name, last_name, email, username, password_hash, terms_accepted_at, primary_role, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute(['Legacy', 'Member', 'legacy@example.test', 'Legacy123A', password_hash('legacy-pass-1', PASSWORD_DEFAULT), $legacyNow, 'free', $legacyNow, $legacyNow]);
$legacyUserId = (int) $legacyDatabase->lastInsertId();
$legacyDatabase->prepare(
    'INSERT INTO workspaces (name, owner_user_id, plan, created_at) VALUES (?, ?, ?, ?)'
)->execute(['Legacy Workspace', $legacyUserId, 'free_trial', $legacyNow]);
$legacyWorkspaceId = (int) $legacyDatabase->lastInsertId();
$legacyDatabase->prepare('UPDATE users SET active_workspace_id = ? WHERE id = ?')
    ->execute([$legacyWorkspaceId, $legacyUserId]);
$legacyDatabase->prepare(
    'INSERT INTO onboarding_profiles
     (user_id, company_name, company_email, personal_email, completed_at, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
)->execute([$legacyUserId, 'Legacy Company', 'company@example.test', 'legacy@example.test', $legacyNow, $legacyNow, $legacyNow]);
$legacyDatabase->prepare(
    'INSERT INTO workspace_memberships (workspace_id, user_id, role, permissions, invited_at)
     VALUES (?, ?, ?, ?, ?)'
)->execute([$legacyWorkspaceId, $legacyUserId, 'host', '{}', $legacyNow]);
$legacyDatabase->prepare(
    'INSERT INTO workspace_invites (workspace_id, email, role, token_hash, expires_at, created_at)
     VALUES (?, ?, ?, ?, ?, ?)'
)->execute([$legacyWorkspaceId, 'invite@example.test', 'team_member', hash('sha256', 'legacy-invite'), $legacyNow, $legacyNow]);
bizcore_run_migrations($legacyDatabase);
$assert(
    $legacyDatabase->query('SELECT company_name FROM profiles WHERE user_id = ' . $legacyUserId)->fetchColumn() === 'Legacy Company',
    'Existing onboarding profiles should be copied to the canonical profiles table.'
);
$assert(
    (int) $legacyDatabase->query('SELECT COUNT(*) FROM workspace_members WHERE user_id = ' . $legacyUserId)->fetchColumn() === 1,
    'Existing workspace memberships should be copied without deleting source rows.'
);
$assert(
    (int) $legacyDatabase->query("SELECT COUNT(*) FROM invitations WHERE email = 'invite@example.test'")->fetchColumn() === 1,
    'Existing invitations should be copied without deleting source rows.'
);
$assert(
    (int) $legacyDatabase->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1
        && (int) $legacyDatabase->query('SELECT COUNT(*) FROM onboarding_profiles')->fetchColumn() === 1,
    'Additive migrations must preserve legacy user and onboarding rows.'
);

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
    }
    fwrite(STDERR, count($failures) . ' of ' . $checks . ' checks failed.' . PHP_EOL);
    exit(1);
}

echo $checks . ' foundation checks passed.' . PHP_EOL;
